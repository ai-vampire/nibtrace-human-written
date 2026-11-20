/**
 * The recorder (PLAN.md sections 3 and 5): watches the editor, turns each change into ops with
 * origins, and hands them to the session's transport.
 */
import type { Unit } from '../projection/project';
import { createDomExtractor, joinUnits } from '../projection/project';
import type { EditedPost, EditorBlock } from './adapter';
import { BlockEditorAdapter } from './adapter';
import type { RecordingApi, StartedSession } from './api';
import { InvalidResponseError } from './api';
import { CanvasWatcher } from './canvas';
import { classify, DEFAULT_LIMITS, SourceRecord } from './classify';
import { diffUnits } from './differ';
import type { SampleWindow } from './input';
import { InputTracker } from './input';
import type { LiveText } from './live';
import type { Op, Sample, StartUnit } from './model';
import type { KeyValueStorage } from './outbox';
import { installKey, Outbox } from './outbox';
import type { RecordingSettings } from './settings';
import type { RecordState } from './state';
import { applyOp, stateFromStart, toRuns } from './state';
import type { StopReason, TransportEvents } from './transport';
import { SessionTransport, sendLeftover, verdictOf } from './transport';

/** What the panel shows about the recorder. */
export interface RecorderStatus {
	readonly phase: 'starting' | 'recording' | 'stopped';
	/** Paused: requests fail and are retried. */
	readonly sending: 'ok' | 'paused';
	/** Not working: the text keeps changing while the recorder sees no input at all. */
	readonly canvas: 'ok' | 'not-working';
	/** Failed: unsent batches cannot be kept in browser storage. */
	readonly storage: 'ok' | 'failed';
	/** Why the recorder stopped by itself, if it did. */
	readonly stopReason: StopReason | 'error' | null;
}

/** Samples are taken at most this often while the text changes (M0). */
const SAMPLE_DELAY_MS = 300;
/** Samples are batched and sent this often while there are any. */
const BATCH_INTERVAL_MS = 3_000;
/** Requests sent while the page is hidden carry at most this much together (M0, question 8). */
const PAGE_HIDE_BYTES = 48_000;
/** A save waits at most this long for the record to be sent (M0, question 8). */
const SAVE_FLUSH_TIMEOUT_MS = 5_000;
/** Turning recording off waits at most this long for the record to be sent. */
const CLOSE_TIMEOUT_MS = 5_000;
/** Text changes in a row with no input seen before the panel says recording is not working. */
const SILENT_CHANGES_BEFORE_WARNING = 5;
/** The editor has this long to show a post before the recorder gives up. */
const READY_TIMEOUT_MS = 30_000;
const FIRST_RESTART_MS = 1_000;
const MAX_RESTART_MS = 60_000;

/**
 * Records one post in one tab. A session starts on load and again whenever the server ends
 * one; the recorder stops when recording is turned off or the server says it must.
 */
export class Recorder {
	private readonly adapter: BlockEditorAdapter;
	private readonly tracker: InputTracker;
	private readonly canvas: CanvasWatcher;
	private readonly listeners = new Set< () => void >();
	private statusValue: RecorderStatus = {
		phase: 'starting',
		sending: 'ok',
		canvas: 'ok',
		storage: 'ok',
		stopReason: null,
	};

	private post: EditedPost | null = null;
	private outbox: Outbox | null = null;
	private transport: SessionTransport | null = null;
	private units: Unit[] = [];
	private state: RecordState = { units: [], moved: 0 };
	private record = new SourceRecord();
	private pending: Sample[] = [];
	/** Blocks of the last sample; null forces the next sample to compare. */
	private lastBlocks: readonly EditorBlock[] | undefined | null = null;
	private hashed: { units: Unit[]; hash: string } | null = null;
	private silentChanges = 0;
	private stopping = false;
	private restartDelay = FIRST_RESTART_MS;
	private sampleTimer: ReturnType< typeof setTimeout > | null = null;
	private restartTimer: ReturnType< typeof setTimeout > | null = null;
	private batchTimer: ReturnType< typeof setInterval > | null = null;
	private unsubscribe: ( () => void ) | null = null;

	/**
	 * @param settings Recording settings from the server.
	 * @param api      Server calls.
	 * @param storage  Browser storage for unsent batches, or null when it is unavailable.
	 * @param page     The editor page's document.
	 * @param live     Where the current text with its origins is published.
	 */
	constructor(
		private readonly settings: RecordingSettings,
		private readonly api: RecordingApi,
		private readonly storage: KeyValueStorage | null,
		private readonly page: Document,
		private readonly live: LiveText
	) {
		this.adapter = new BlockEditorAdapter( createDomExtractor( page ) );
		this.tracker = new InputTracker( { sample: () => this.takeSample() } );
		this.canvas = new CanvasWatcher( page, this.tracker );
	}

	/** Current status. */
	get status(): RecorderStatus {
		return this.statusValue;
	}

	/**
	 * Calls the listener whenever the status changes.
	 *
	 * @param listener Listener.
	 * @return Unsubscribe function.
	 */
	subscribe( listener: () => void ): () => void {
		this.listeners.add( listener );
		return () => this.listeners.delete( listener );
	}

	/**
	 * Waits for the editor, attaches to it and starts the first session.
	 */
	async start(): Promise< void > {
		const post = await this.waitForPost();
		if ( ! post || this.stopping ) {
			if ( ! this.stopping ) {
				this.halt( 'error' );
			}
			return;
		}
		this.post = post;
		this.outbox = new Outbox(
			this.storage,
			installKey( this.settings.restUrl ),
			this.settings.site,
			this.settings.user,
			post.id
		);
		// Input is counted from here on, so edits made while the session starts are covered.
		this.canvas.start();
		this.unsubscribe = this.adapter.subscribe( this.onStoreChange );
		this.page.addEventListener(
			'visibilitychange',
			this.onVisibilityChange
		);
		this.page.defaultView?.addEventListener( 'pagehide', this.onPageHide );
		this.page.defaultView?.addEventListener( 'pageshow', this.onPageShow );
		this.page.defaultView?.addEventListener( 'online', this.onOnline );
		this.batchTimer = setInterval(
			() => this.cutBatch(),
			BATCH_INTERVAL_MS
		);
		await this.startSession();
	}

	/**
	 * Sends the record before a save, so a save never overtakes it. Waits at most five seconds.
	 */
	async beforeSave(): Promise< void > {
		this.takeSample();
		this.cutBatch();
		await this.transport?.flush( SAVE_FLUSH_TIMEOUT_MS );
	}

	/**
	 * Sends what is left, closes the session and detaches from the editor.
	 */
	async stop(): Promise< void > {
		if ( this.stopping ) {
			return;
		}
		this.takeSample();
		this.cutBatch();
		this.stopping = true;
		this.clearTimers();
		const transport = this.transport;
		if ( transport ) {
			await this.updateHash();
			await transport.close( this.currentHash(), CLOSE_TIMEOUT_MS );
		}
		this.detach();
		this.live.detach();
		this.setStatus( { phase: 'stopped', stopReason: null } );
	}

	/**
	 * Stops at once without sending anything more, after the user deleted their record of the
	 * post: what the session has not sent goes with the record.
	 */
	discard(): void {
		this.stopping = true;
		this.clearTimers();
		this.transport?.discard();
		this.transport = null;
		this.pending = [];
		this.detach();
		this.live.detach();
		this.setStatus( { phase: 'stopped', stopReason: null } );
	}

	// Sessions -------------------------------------------------------------------------------

	private async startSession(): Promise< void > {
		const post = this.post;
		const outbox = this.outbox;
		if ( this.stopping || ! post || ! outbox ) {
			return;
		}
		this.setStatus( { phase: 'starting' } );

		// What earlier loads left goes first, so the server's start state includes it.
		for ( const leftover of outbox.leftovers() ) {
			const result = await sendLeftover( leftover, this.api, outbox );
			if ( this.stopping ) {
				return;
			}
			if ( result === 'retry' ) {
				this.scheduleRestart( true );
				return;
			}
		}

		// The snapshot and a fresh event window belong together: edits made while the request
		// is in flight land in the first sample, and earlier key presses cannot pay for them.
		const content = this.adapter.startContent(
			post,
			this.adapter.blocks( post )
		);
		this.pending = [];
		this.tracker.takeWindow();

		let started: StartedSession;
		try {
			started = await this.api.start( post.id, content );
		} catch ( error ) {
			this.startFailed( error );
			return;
		}
		if ( this.stopping ) {
			// Turned off while starting: the server closes this session on the next start.
			return;
		}

		this.units = started.units.map( ( { id, text, excluded } ) => ( {
			id,
			text,
			excluded,
		} ) );
		this.state = stateFromStart( started.units );
		this.record = new SourceRecord();
		this.lastBlocks = null;
		this.silentChanges = 0;
		this.transport = new SessionTransport(
			started.session,
			this.api,
			outbox,
			this.eventsFor( started.session )
		);
		this.live.attach( () => this.liveUnits() );
		this.setStatus( {
			phase: 'recording',
			canvas: 'ok',
			stopReason: null,
		} );
		this.takeSample();
	}

	/**
	 * What a session's transport reports. Reports of a session the recorder has left behind
	 * change nothing but the storage state.
	 *
	 * @param session Session ID.
	 */
	private eventsFor( session: number ): TransportEvents {
		const current = (): boolean => this.transport?.session === session;
		return {
			sending: ( state ) => {
				if ( ! current() ) {
					return;
				}
				if ( state === 'ok' ) {
					this.restartDelay = FIRST_RESTART_MS;
				}
				this.setStatus( { sending: state === 'ok' ? 'ok' : 'paused' } );
			},
			sessionOver: () => {
				if ( current() ) {
					this.scheduleRestart( false );
				}
			},
			stop: ( reason ) => {
				if ( current() ) {
					this.halt( reason );
				}
			},
			storage: ( kept ) =>
				this.setStatus( { storage: kept ? 'ok' : 'failed' } ),
		};
	}

	/**
	 * An op did not fit the recorder's own state, which only a fault in the recorder causes.
	 * The session is sent, closed and replaced by one that starts from the server's record;
	 * the server's replay reports the op that did not fit.
	 */
	/**
	 * The current text with origin runs, as LiveText publishes it.
	 */
	private liveUnits(): StartUnit[] {
		return this.state.units.map( ( unit ) => ( {
			id: unit.id,
			text: unit.chars.join( '' ),
			excluded: unit.excluded,
			runs: toRuns( unit.origins ),
		} ) );
	}

	private async recoverFromFault(): Promise< void > {
		const transport = this.transport;
		if ( ! transport ) {
			return;
		}
		this.cutBatch();
		this.transport = null;
		this.live.detach();
		await transport.close( null, CLOSE_TIMEOUT_MS );
		await this.startSession();
	}

	private startFailed( error: unknown ): void {
		if ( this.stopping ) {
			return;
		}
		if ( error instanceof InvalidResponseError ) {
			this.halt( 'error' );
			return;
		}
		const verdict = verdictOf( error );
		if ( verdict.kind === 'stop' ) {
			this.halt( verdict.reason );
		} else if ( verdict.kind === 'retry' ) {
			this.scheduleRestart( true );
		} else {
			// A start that the server refuses for good cannot be sent again.
			this.halt( 'error' );
		}
	}

	/**
	 * Starts a new session after a delay that doubles while restarts keep failing or keep
	 * being ended (two tabs on one post end each other's sessions; see PLAN.md section 3.4).
	 *
	 * @param failed True when the server could not be reached.
	 */
	private scheduleRestart( failed: boolean ): void {
		if ( this.stopping || this.restartTimer !== null ) {
			return;
		}
		this.transport?.end();
		this.transport = null;
		this.pending = [];
		this.live.detach();
		this.setStatus(
			failed
				? { phase: 'starting', sending: 'paused' }
				: { phase: 'starting' }
		);
		const delay = this.restartDelay;
		this.restartDelay = Math.min( this.restartDelay * 2, MAX_RESTART_MS );
		this.restartTimer = setTimeout( () => {
			this.restartTimer = null;
			void this.startSession();
		}, delay );
	}

	/**
	 * Stops for good after an answer that recording cannot continue past.
	 *
	 * @param reason Why.
	 */
	private halt( reason: StopReason | 'error' ): void {
		this.stopping = true;
		this.clearTimers();
		this.transport?.end();
		this.detach();
		this.live.detach();
		this.setStatus( { phase: 'stopped', stopReason: reason } );
	}

	// Sampling -------------------------------------------------------------------------------

	private readonly onStoreChange = (): void => {
		const post = this.post;
		if ( ! post || ! this.transport || this.sampleTimer !== null ) {
			return;
		}
		const blocks = this.adapter.blocks( post );
		if ( blocks !== undefined && blocks !== this.lastBlocks ) {
			this.sampleTimer = setTimeout(
				() => this.takeSample(),
				SAMPLE_DELAY_MS
			);
		}
	};

	private takeSample(): void {
		if ( this.sampleTimer !== null ) {
			clearTimeout( this.sampleTimer );
			this.sampleTimer = null;
		}
		const post = this.post;
		// Without a session the window keeps counting: it belongs to the next session's first
		// sample.
		if ( ! post || ! this.transport || this.transport.isEnded ) {
			return;
		}
		const blocks = this.adapter.blocks( post );
		const next =
			blocks && blocks !== this.lastBlocks
				? this.adapter.project( blocks )
				: null;
		if ( blocks ) {
			this.lastBlocks = blocks;
		}
		const raw = next ? diffUnits( this.units, next ) : [];
		if ( ! next || raw.length === 0 ) {
			// Input that changed no text: the window closes with nothing to classify.
			this.tracker.takeWindow();
			return;
		}
		const inputs = this.tracker.takeWindow();
		const ops = classify(
			raw,
			this.state,
			this.record,
			inputs.counts,
			{
				internalTransfer: inputs.internalTransfer,
				typedByBlock: inputs.typedByBlock,
			},
			DEFAULT_LIMITS
		);
		const faults = ops.filter(
			( op ) => applyOp( this.state, op ) !== null
		).length;
		this.units = next;
		this.live.changed();
		this.pending.push( { t: Date.now(), ops, ev: inputs.counts } );
		this.checkSilence( ops, inputs );
		if ( faults > 0 ) {
			void this.recoverFromFault();
		}
	}

	/**
	 * Text that changes again and again while no input is seen means the listeners are not
	 * attached to the canvas. Samples with only renames, moves or removals do not count.
	 *
	 * @param ops    Ops of the sample.
	 * @param window Its event window.
	 */
	private checkSilence( ops: readonly Op[], window: SampleWindow ): void {
		if ( ! ops.some( ( op ) => op.op === 'edit' || op.op === 'insert' ) ) {
			return;
		}
		const counts = window.counts;
		const seen =
			window.activity +
				counts.typedEvents +
				counts.unkeyedTextEvents +
				counts.deleteEvents +
				counts.pasteEvents +
				counts.dropEvents +
				counts.cutEvents +
				counts.undoKeys +
				counts.compositionEvents >
			0;
		this.silentChanges = seen ? 0 : this.silentChanges + 1;
		this.setStatus( {
			canvas:
				this.silentChanges >= SILENT_CHANGES_BEFORE_WARNING
					? 'not-working'
					: 'ok',
		} );
	}

	private cutBatch(): void {
		if ( ! this.transport || this.pending.length === 0 ) {
			return;
		}
		this.transport.add( this.pending );
		this.pending = [];
		void this.updateHash();
	}

	// Page lifecycle -------------------------------------------------------------------------

	private readonly onVisibilityChange = (): void => {
		if ( this.page.visibilityState === 'hidden' ) {
			this.sendOnHide( false );
		}
	};

	private readonly onPageHide = ( event: PageTransitionEvent ): void => {
		// A page kept in the back-forward cache may come back and go on with its session.
		this.sendOnHide( ! event.persisted );
	};

	private readonly onPageShow = ( event: PageTransitionEvent ): void => {
		if ( event.persisted ) {
			void this.transport?.send();
		}
	};

	private readonly onOnline = (): void => {
		if ( this.restartTimer !== null ) {
			clearTimeout( this.restartTimer );
			this.restartTimer = null;
			void this.startSession();
			return;
		}
		void this.transport?.send();
	};

	private sendOnHide( close: boolean ): void {
		this.takeSample();
		this.cutBatch();
		this.transport?.hide( PAGE_HIDE_BYTES, close, this.currentHash() );
	}

	// Helpers --------------------------------------------------------------------------------

	private async waitForPost(): Promise< EditedPost | null > {
		const deadline = performance.now() + READY_TIMEOUT_MS;
		for (
			let post = this.adapter.post();
			! this.stopping;
			post = this.adapter.post()
		) {
			if ( post ) {
				return post;
			}
			if ( performance.now() > deadline ) {
				return null;
			}
			await new Promise( ( resolve ) => setTimeout( resolve, 100 ) );
		}
		return null;
	}

	/**
	 * Hashes the current projection for the cross-check sent at close (PLAN.md section 3.4).
	 */
	private async updateHash(): Promise< void > {
		const units = this.units;
		const subtle = globalThis.crypto?.subtle;
		if ( ! subtle ) {
			return;
		}
		const digest = await subtle.digest(
			'SHA-256',
			new TextEncoder().encode( joinUnits( units ) )
		);
		const hash = Array.from( new Uint8Array( digest ), ( byte ) =>
			byte.toString( 16 ).padStart( 2, '0' )
		).join( '' );
		this.hashed = { units, hash };
	}

	/**
	 * The hash of the current projection, or null when it has not been computed for it yet.
	 */
	private currentHash(): string | null {
		return this.hashed?.units === this.units ? this.hashed.hash : null;
	}

	private clearTimers(): void {
		for ( const timer of [ this.sampleTimer, this.restartTimer ] ) {
			if ( timer !== null ) {
				clearTimeout( timer );
			}
		}
		if ( this.batchTimer !== null ) {
			clearInterval( this.batchTimer );
		}
		this.sampleTimer = null;
		this.restartTimer = null;
		this.batchTimer = null;
	}

	private detach(): void {
		this.canvas.stop();
		this.unsubscribe?.();
		this.unsubscribe = null;
		this.page.removeEventListener(
			'visibilitychange',
			this.onVisibilityChange
		);
		this.page.defaultView?.removeEventListener(
			'pagehide',
			this.onPageHide
		);
		this.page.defaultView?.removeEventListener(
			'pageshow',
			this.onPageShow
		);
		this.page.defaultView?.removeEventListener( 'online', this.onOnline );
	}

	private setStatus( change: Partial< RecorderStatus > ): void {
		const next = { ...this.statusValue, ...change };
		if (
			next.phase === this.statusValue.phase &&
			next.sending === this.statusValue.sending &&
			next.canvas === this.statusValue.canvas &&
			next.storage === this.statusValue.storage &&
			next.stopReason === this.statusValue.stopReason
		) {
			return;
		}
		this.statusValue = next;
		for ( const listener of this.listeners ) {
			listener();
		}
	}
}
