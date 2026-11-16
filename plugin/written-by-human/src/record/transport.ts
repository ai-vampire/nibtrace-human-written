/**
 * Sends a session's batches in order and decides what each server answer means (PLAN.md
 * sections 3.4 and 5): retry later, resend, start a new session, or stop recording.
 */
import type { BatchBody } from './batches';
import { byteLength, packBatches } from './batches';
import type { Sample } from './model';
import type { Leftover, Outbox } from './outbox';

/** The server calls the transport needs; api.ts implements them. */
export interface SessionApi {
	/** Sends a batch; rejects with the REST error ({ code, data: { status } }) on failure. */
	sendBatch: ( session: number, body: string ) => Promise< void >;
	/** Closes a session; rejects with the REST error on failure. */
	close: (
		session: number,
		lastSeq: number,
		finalHash: string | null
	) => Promise< void >;
	/** Sends a batch while the page is being hidden; resolves true when the server stored it. */
	sendBatchOnHide: ( session: number, body: string ) => Promise< boolean >;
	/** Closes a session while the page is being hidden, without waiting for an answer. */
	closeOnHide: (
		session: number,
		lastSeq: number,
		finalHash: string | null
	) => void;
}

/** Why recording has to stop. */
export type StopReason = 'record-full' | 'recording-off' | 'forbidden';

/** What to do after a failed request. */
export type Verdict =
	| { readonly kind: 'retry' }
	| { readonly kind: 'resend'; readonly from: number }
	| { readonly kind: 'session-over' }
	| { readonly kind: 'stop'; readonly reason: StopReason };

const RETRY: Verdict = { kind: 'retry' };
const SESSION_OVER: Verdict = { kind: 'session-over' };

/**
 * Maps a failed request to what the recorder does next. Network failures, server errors and
 * an expired login are retried; answers that a resend cannot change end the session or stop
 * recording, so nothing loops.
 *
 * @param error What apiFetch rejected with.
 */
export function verdictOf( error: unknown ): Verdict {
	const { code, status, expected } = describeError( error );
	switch ( code ) {
		case 'written_by_human_batch_out_of_order':
			return expected === null
				? SESSION_OVER
				: { kind: 'resend', from: expected };
		case 'written_by_human_session_closed':
		case 'written_by_human_session_broken':
		case 'written_by_human_no_session':
		case 'written_by_human_batch_conflict':
		case 'written_by_human_batch_invalid':
		case 'written_by_human_batch_too_large':
			return SESSION_OVER;
		case 'written_by_human_record_full':
		case 'written_by_human_content_too_large':
			return { kind: 'stop', reason: 'record-full' };
		case 'written_by_human_recording_off':
			return { kind: 'stop', reason: 'recording-off' };
		case 'written_by_human_not_recorded':
		case 'rest_forbidden':
			return { kind: 'stop', reason: 'forbidden' };
		case 'rest_cookie_invalid_nonce':
		case 'rest_not_logged_in':
		case 'fetch_error':
		case 'offline_error':
		case 'invalid_json':
			return RETRY;
	}
	if (
		status === null ||
		status >= 500 ||
		status === 401 ||
		status === 408 ||
		status === 429
	) {
		return RETRY;
	}
	return status >= 400 ? SESSION_OVER : RETRY;
}

function describeError( error: unknown ): {
	code: string | null;
	status: number | null;
	expected: number | null;
} {
	if ( typeof error !== 'object' || error === null ) {
		return { code: null, status: null, expected: null };
	}
	const { code, data } = error as { code?: unknown; data?: unknown };
	const details =
		typeof data === 'object' && data !== null
			? ( data as { status?: unknown; expected?: unknown } )
			: {};
	return {
		code: typeof code === 'string' ? code : null,
		status: Number.isInteger( details.status )
			? ( details.status as number )
			: null,
		expected:
			Number.isInteger( details.expected ) &&
			( details.expected as number ) >= 1
				? ( details.expected as number )
				: null,
	};
}

/** What the transport reports to the recorder. */
export interface TransportEvents {
	/** Sending works, or failed and will be retried. */
	sending: ( state: 'ok' | 'retrying' ) => void;
	/** The session takes no more batches: the recorder starts a new one. */
	sessionOver: () => void;
	/** Recording has to stop. */
	stop: ( reason: StopReason ) => void;
	/** Whether the queue is kept in browser storage. */
	storage: ( kept: boolean ) => void;
}

const FIRST_RETRY_MS = 1_000;
const MAX_RETRY_MS = 30_000;

/**
 * The send queue of one session. Batches are sent one at a time in sequence order and leave
 * the queue only when the server has stored them; the queue is mirrored in browser storage.
 */
export class SessionTransport {
	private queue: BatchBody[] = [];
	private nextSeq = 1;
	private draining: Promise< boolean > | null = null;
	private retryTimer: ReturnType< typeof setTimeout > | null = null;
	private retryDelay = FIRST_RETRY_MS;
	private ended = false;
	/** Bytes of each batch sent on page hide whose answer has not come back. */
	private readonly inFlightOnHide = new Map< number, number >();

	/**
	 * @param session Session ID.
	 * @param api     Server calls.
	 * @param outbox  Browser storage of the queue.
	 * @param events  Reports to the recorder.
	 */
	constructor(
		readonly session: number,
		private readonly api: SessionApi,
		private readonly outbox: Outbox,
		private readonly events: TransportEvents
	) {}

	/** Sequence number of the last batch made, 0 before the first. */
	get lastSeq(): number {
		return this.nextSeq - 1;
	}

	/** Number of batches the server has not stored yet. */
	get pending(): number {
		return this.queue.length;
	}

	/** True once the session takes no more batches. */
	get isEnded(): boolean {
		return this.ended;
	}

	/**
	 * Packs samples into batches, queues them and starts sending.
	 *
	 * @param samples Samples, in order.
	 */
	add( samples: readonly Sample[] ): void {
		if ( this.ended || samples.length === 0 ) {
			return;
		}
		const batches = packBatches( samples, this.nextSeq );
		this.nextSeq += batches.length;
		this.queue.push( ...batches );
		this.persist();
		void this.send();
	}

	/**
	 * Sends the queue; one drain runs at a time.
	 *
	 * @return True when the queue is empty afterwards.
	 */
	send(): Promise< boolean > {
		if ( ! this.draining ) {
			this.draining = this.drain().finally( () => {
				this.draining = null;
			} );
		}
		return this.draining;
	}

	/**
	 * Sends the queue and waits at most `timeoutMs` for the server to store it.
	 *
	 * @param timeoutMs Longest wait.
	 * @return True when everything was stored in time.
	 */
	async flush( timeoutMs: number ): Promise< boolean > {
		let timer: ReturnType< typeof setTimeout > | undefined;
		const timeout = new Promise< boolean >( ( resolve ) => {
			timer = setTimeout( () => resolve( false ), timeoutMs );
		} );
		try {
			return await Promise.race( [ this.send(), timeout ] );
		} finally {
			clearTimeout( timer );
		}
	}

	/**
	 * Sends what fits into a page-hide budget with requests that outlive the page. The batches
	 * stay queued until the server answers, so whatever is not stored is sent on the next load.
	 * Closing a tab fires visibilitychange and then pagehide: requests of the first that are
	 * still in flight are not sent again and count against the budget of the second, because
	 * browsers allow about 64 KB in flight per page.
	 *
	 * @param budget    Bytes the requests may carry together.
	 * @param close     Also close the session when every queued batch is on its way.
	 * @param finalHash SHA-256 of the browser's projection, or null.
	 */
	hide( budget: number, close: boolean, finalHash: string | null ): void {
		if ( this.ended ) {
			return;
		}
		let left = budget;
		for ( const bytes of this.inFlightOnHide.values() ) {
			left -= bytes;
		}
		let all = true;
		for ( const batch of [ ...this.queue ] ) {
			if ( this.inFlightOnHide.has( batch.seq ) ) {
				continue;
			}
			const bytes = byteLength( batch.body );
			if ( bytes > left ) {
				all = false;
				break;
			}
			left -= bytes;
			this.inFlightOnHide.set( batch.seq, bytes );
			void this.api
				.sendBatchOnHide( this.session, batch.body )
				.then( ( stored ) => {
					this.inFlightOnHide.delete( batch.seq );
					if ( stored ) {
						this.acknowledge( batch.seq );
					}
				} );
		}
		if ( close && all ) {
			this.api.closeOnHide( this.session, this.lastSeq, finalHash );
		}
	}

	/**
	 * Closes the session on the server after sending the queue.
	 *
	 * @param finalHash SHA-256 of the browser's projection, or null.
	 * @param timeoutMs Longest wait for the queue.
	 * @return True when the server closed the session.
	 */
	async close(
		finalHash: string | null,
		timeoutMs: number
	): Promise< boolean > {
		if ( this.ended ) {
			return false;
		}
		const sent = await this.flush( timeoutMs );
		this.end();
		if ( ! sent ) {
			return false;
		}
		try {
			await this.api.close( this.session, this.lastSeq, finalHash );
			return true;
		} catch {
			// The server closes the session itself on the next start or after the idle time.
			return false;
		}
	}

	/**
	 * Stops sending. The queue stays in browser storage for the next load.
	 */
	end(): void {
		this.ended = true;
		this.clearRetry();
	}

	/**
	 * Ends the session and drops its queue, in memory and in browser storage, without sending
	 * it: the user deleted the record it belongs to.
	 */
	discard(): void {
		this.end();
		this.queue = [];
		this.outbox.remove( this.session );
	}

	private async drain(): Promise< boolean > {
		this.clearRetry();
		while ( ! this.ended ) {
			const batch = this.queue[ 0 ];
			if ( ! batch ) {
				break;
			}
			try {
				await this.api.sendBatch( this.session, batch.body );
			} catch ( error ) {
				if ( this.ended ) {
					return false;
				}
				const verdict = verdictOf( error );
				if ( verdict.kind === 'retry' ) {
					this.scheduleRetry();
					this.events.sending( 'retrying' );
					return false;
				}
				if (
					verdict.kind === 'resend' &&
					this.resendFrom( verdict.from )
				) {
					continue;
				}
				this.finish( verdict );
				return false;
			}
			this.acknowledge( batch.seq );
		}
		if ( this.ended ) {
			return false;
		}
		this.retryDelay = FIRST_RETRY_MS;
		this.events.sending( 'ok' );
		return this.queue.length === 0;
	}

	/**
	 * Drops batches the server already has; true when the one it expects is next.
	 *
	 * @param from Sequence number the server expects.
	 */
	private resendFrom( from: number ): boolean {
		this.queue = this.queue.filter( ( batch ) => batch.seq >= from );
		this.persist();
		return this.queue[ 0 ]?.seq === from;
	}

	private acknowledge( seq: number ): void {
		const before = this.queue.length;
		this.queue = this.queue.filter( ( batch ) => batch.seq !== seq );
		if ( this.queue.length !== before ) {
			this.persist();
		}
	}

	private finish( verdict: Verdict ): void {
		this.end();
		this.queue = [];
		this.outbox.remove( this.session );
		if ( verdict.kind === 'stop' ) {
			this.events.stop( verdict.reason );
		} else {
			this.events.sessionOver();
		}
	}

	private scheduleRetry(): void {
		this.clearRetry();
		this.retryTimer = setTimeout( () => {
			this.retryTimer = null;
			void this.send();
		}, this.retryDelay );
		this.retryDelay = Math.min( this.retryDelay * 2, MAX_RETRY_MS );
	}

	private clearRetry(): void {
		if ( this.retryTimer !== null ) {
			clearTimeout( this.retryTimer );
			this.retryTimer = null;
		}
	}

	private persist(): void {
		this.events.storage( this.outbox.save( this.session, this.queue ) );
	}
}

/**
 * Sends the batches found in browser storage for a session of this post. Usually an earlier
 * page load left them; they can also belong to a session another tab is still recording, so
 * the session is never closed here (resending a stored batch is harmless, closing a live
 * session is not); the server closes it once it is idle. Batches the server can no longer
 * take are dropped: their text counts as unrecorded at the next session start, which the
 * server computes from what it stored.
 *
 * @param leftover Session and its queued batches.
 * @param api      Server calls.
 * @param outbox   Browser storage of the queue.
 * @return 'retry' when the network or the server failed and the batches were kept.
 */
export async function sendLeftover(
	leftover: Leftover,
	api: SessionApi,
	outbox: Outbox
): Promise< 'done' | 'retry' > {
	let queue = [ ...leftover.batches ];
	for ( let batch = queue[ 0 ]; batch; batch = queue[ 0 ] ) {
		try {
			await api.sendBatch( leftover.session, batch.body );
		} catch ( error ) {
			const verdict = verdictOf( error );
			if ( verdict.kind === 'retry' ) {
				return 'retry';
			}
			if ( verdict.kind === 'resend' ) {
				const from = verdict.from;
				const stored = queue.filter( ( queued ) => queued.seq < from );
				outbox.forget(
					leftover.session,
					stored.map( ( queued ) => queued.seq )
				);
				queue = queue.filter( ( queued ) => queued.seq >= from );
				if ( queue[ 0 ]?.seq === from ) {
					continue;
				}
			}
			outbox.forget(
				leftover.session,
				queue.map( ( queued ) => queued.seq )
			);
			return 'done';
		}
		outbox.forget( leftover.session, [ batch.seq ] );
		queue = queue.slice( 1 );
	}
	return 'done';
}
