/**
 * The replay on the evidence page (PLAN.md section 5): it starts paused, plays the creator's
 * sessions one after another at the chosen speed, loads their changes in pages as it goes, and
 * offers the text at the end of the record as a static view in which origins are marked for
 * screen readers too. It announces nothing live and scrolls without animation, so reduced
 * motion is respected; origins are shown by pattern as well as colour (assets/evidence.css).
 * Where the record cannot be read to its end, the replay stops and says so, and so does the
 * static view.
 */
import type { Origin } from '../record/model';
import type { RecordState } from '../record/state';
import {
	SHORT_PAUSE_MS,
	applySample,
	parseChanges,
	parseSessions,
	pauseBefore,
	renderState,
	replayStart,
} from './replay';
import type { ReplaySample, ReplaySession, RenderedUnit } from './replay';

/** Words of the replay, translated by the page. */
export interface ReplayStrings {
	readonly play: string;
	readonly pause: string;
	readonly final: string;
	readonly back: string;
	readonly session: string;
	readonly loading: string;
	readonly failed: string;
	readonly incomplete: string;
	readonly end: string;
	readonly empty: string;
	readonly finalTitle: string;
	readonly finalIncomplete: string;
	readonly markStart: string;
	readonly markEnd: string;
}

/** What the page gives the replay. */
export interface ReplayConfig {
	readonly url: string;
	readonly origins: Readonly< Record< Origin, string > >;
	readonly strings: ReplayStrings;
}

/** Virtual milliseconds between two sessions. */
const SESSION_BREAK_MS = 1_000;

/** Longest stretch of real time one frame may cover, so a hidden tab does not jump ahead. */
const MAX_FRAME_MS = 250;

/** The replay's own position in the record. */
interface Cursor {
	session: number;
	/** The text at the end of the session before, whose unchanged units keep their origins. */
	previous: RecordState | null;
	state: RecordState | null;
	queue: ReplaySample[];
	next: number | null;
	incomplete: boolean;
	/** Whether the replay already stopped to say that this session ends unread. */
	reported: boolean;
	previousT: number | null;
	waitMs: number;
}

/** The player's elements on the page. */
interface PlayerElements {
	readonly player: HTMLElement;
	readonly play: HTMLButtonElement;
	readonly speed: HTMLSelectElement;
	readonly shorten: HTMLInputElement;
	readonly final: HTMLButtonElement;
	readonly position: HTMLElement;
	readonly text: HTMLElement;
}

/**
 * Finds the player's elements, or null when the page lacks one.
 *
 * @param doc Document.
 */
function findElements( doc: Document ): PlayerElements | null {
	const player = doc.getElementById( 'nibtrace-replay-player' );
	const play = doc.getElementById( 'nibtrace-replay-play' );
	const speed = doc.getElementById( 'nibtrace-replay-speed' );
	const shorten = doc.getElementById( 'nibtrace-replay-skip' );
	const final = doc.getElementById( 'nibtrace-replay-final' );
	const position = doc.getElementById( 'nibtrace-replay-position' );
	const text = doc.getElementById( 'nibtrace-replay-text' );
	if (
		! player ||
		! ( play instanceof HTMLButtonElement ) ||
		! ( speed instanceof HTMLSelectElement ) ||
		! ( shorten instanceof HTMLInputElement ) ||
		! ( final instanceof HTMLButtonElement ) ||
		! position ||
		! text
	) {
		return null;
	}
	return { player, play, speed, shorten, final, position, text };
}

/**
 * Sets up the replay on a document.
 *
 * @param doc    Document.
 * @param config What the page gives the replay.
 */
export function setUpReplay( doc: Document, config: ReplayConfig ): void {
	const elements = findElements( doc );
	if ( elements === null ) {
		return;
	}
	const { player, play, speed, shorten, final, position, text } = elements;
	player.removeAttribute( 'hidden' );

	const view = doc.defaultView;
	let sessions: ReplaySession[] | null = null;
	let cursor: Cursor = newCursor( 0 );
	// Whether the reader wants the replay to run; it runs once nothing is loading.
	let playing = false;
	// Whether the cursor's changes are loading, its first page included; Play then waits for
	// them instead of asking again.
	let busy = false;
	// Whether the static view is loading; Play and the view's button wait for it.
	let finalLoading = false;
	let showingFinal = false;
	let lastFrame: number | null = null;
	// At most one frame is pending, so pausing and playing again never runs two loops.
	let pendingFrame: number | null = null;
	let changed: string[] = [];

	const setPosition = ( message: string ) => {
		position.textContent = message;
	};
	const scheduleFrame = () => {
		if ( pendingFrame !== null ) {
			view?.cancelAnimationFrame( pendingFrame );
		}
		pendingFrame = view?.requestAnimationFrame( frame ) ?? null;
	};
	const setPlaying = ( value: boolean ) => {
		playing = value;
		play.textContent = value ? config.strings.pause : config.strings.play;
		lastFrame = null;
		if ( value ) {
			scheduleFrame();
		}
	};

	async function loadSessions(): Promise< ReplaySession[] > {
		if ( sessions === null ) {
			sessions = parseSessions( await getJson( config.url ) );
			if ( sessions === null ) {
				throw new Error( 'Malformed sessions.' );
			}
		}
		return sessions;
	}

	/**
	 * Loads the cursor's next page of changes, starting its session when it has none yet.
	 *
	 * @param target Cursor to fill.
	 */
	async function loadPage( target: Cursor ): Promise< void > {
		const list = await loadSessions();
		const session = list[ target.session ];
		if ( ! session ) {
			return;
		}
		const page = parseChanges(
			await getJson(
				routeUrl( config.url, `/sessions/${ session.index }`, {
					after: String(
						target.state === null ? -1 : ( target.next ?? -1 )
					),
				} )
			)
		);
		if ( page === null ) {
			throw new Error( 'Malformed changes.' );
		}
		if ( target.state === null ) {
			target.state = replayStart( page.start ?? [], target.previous );
		}
		target.queue.push( ...page.samples );
		target.next = page.next;
		target.incomplete = page.incomplete;
	}

	/**
	 * Shows the cursor's text, and the session it is in, unless the static view is shown or on
	 * its way.
	 *
	 * @param target Cursor.
	 */
	function showCursor( target: Cursor ): void {
		if ( showingFinal || finalLoading ) {
			return;
		}
		const list = sessions ?? [];
		const session = list[ target.session ];
		if ( session ) {
			setPosition(
				format(
					config.strings.session,
					String( target.session + 1 ),
					String( list.length ),
					formatTime( doc, session.startedAt )
				) +
					( target.incomplete &&
					target.queue.length === 0 &&
					target.next === null
						? ` ${ config.strings.incomplete }`
						: '' )
			);
		}
		if ( target.state ) {
			renderUnits(
				doc,
				text,
				renderState( target.state ),
				config,
				false
			);
			scrollTo( text, changed );
		}
		changed = [];
	}

	/**
	 * Moves the replay on by one frame's worth of virtual time.
	 *
	 * @param now Frame time.
	 */
	function frame( now: number ): void {
		pendingFrame = null;
		if ( ! playing || busy ) {
			return;
		}
		const elapsed =
			lastFrame === null ? 0 : Math.min( now - lastFrame, MAX_FRAME_MS );
		lastFrame = now;
		let budget = elapsed * Number( speed.value || '1' );
		let moved = false;
		while (
			cursor.state !== null &&
			cursor.queue.length > 0 &&
			budget >= cursor.waitMs
		) {
			budget -= cursor.waitMs;
			const sample = cursor.queue.shift();
			if ( ! sample ) {
				break;
			}
			const units = applySample( cursor.state, sample );
			if ( units === null ) {
				cursor.queue = [];
				cursor.next = null;
				cursor.incomplete = true;
				break;
			}
			changed.push( ...units );
			moved = true;
			const following = cursor.queue[ 0 ];
			cursor.previousT = sample.t;
			cursor.waitMs = following
				? pauseBefore( sample.t, following.t, shorten.checked )
				: 0;
		}
		cursor.waitMs = Math.max( 0, cursor.waitMs - budget );
		if ( moved ) {
			showCursor( cursor );
		}
		if ( cursor.queue.length === 0 ) {
			if (
				cursor.incomplete &&
				cursor.next === null &&
				! cursor.reported
			) {
				// Stop where the record cannot be read, so the reader sees that it ends there.
				cursor.reported = true;
				setPlaying( false );
				showCursor( cursor );
				return;
			}
			advance();
			return;
		}
		scheduleFrame();
	}

	/**
	 * Loads more of the session, or the next session, or ends the replay.
	 */
	function advance(): void {
		busy = true;
		const list = sessions ?? [];
		let step: Promise< void >;
		if ( cursor.state !== null && cursor.next !== null ) {
			step = loadPage( cursor );
		} else if ( cursor.session + 1 < list.length ) {
			cursor = newCursor( cursor.session + 1, cursor.state );
			cursor.waitMs = SESSION_BREAK_MS;
			step = loadPage( cursor ).then( () => showCursor( cursor ) );
		} else {
			busy = false;
			setPlaying( false );
			setPosition(
				list.length === 0 ? config.strings.empty : config.strings.end
			);
			cursor = newCursor( 0 );
			return;
		}
		step.then( () => {
			busy = false;
			if ( cursor.queue.length > 0 && cursor.waitMs === 0 ) {
				cursor.waitMs = pauseBefore(
					cursor.previousT,
					cursor.queue[ 0 ]?.t ?? 0,
					shorten.checked
				);
			}
			if ( playing ) {
				lastFrame = null;
				scheduleFrame();
			}
		} ).catch( () => fail() );
	}

	function fail(): void {
		busy = false;
		setPlaying( false );
		setPosition( config.strings.failed );
	}

	play.addEventListener( 'click', () => {
		if ( playing ) {
			setPlaying( false );
			return;
		}
		if ( finalLoading ) {
			return;
		}
		if ( showingFinal ) {
			toggleFinal();
		}
		// The replay runs as soon as nothing is loading any more.
		setPlaying( true );
		if ( cursor.state !== null || busy ) {
			return;
		}
		busy = true;
		setPosition( config.strings.loading );
		loadSessions()
			.then( ( list ) => {
				if ( list.length === 0 ) {
					busy = false;
					setPlaying( false );
					setPosition( config.strings.empty );
					return;
				}
				return loadPage( cursor ).then( () => {
					busy = false;
					showCursor( cursor );
					if ( playing ) {
						lastFrame = null;
						scheduleFrame();
					}
				} );
			} )
			.catch( () => fail() );
	} );

	// A pause in progress is shortened at once; turning shortening off applies from the next one.
	shorten.addEventListener( 'change', () => {
		if ( shorten.checked ) {
			cursor.waitMs = Math.min( cursor.waitMs, SHORT_PAUSE_MS );
		}
	} );

	/**
	 * Switches between the replay and the static view of the text at the end of the record.
	 */
	function toggleFinal(): void {
		if ( finalLoading ) {
			return;
		}
		if ( showingFinal ) {
			showingFinal = false;
			final.textContent = config.strings.final;
			text.replaceChildren();
			showCursor( cursor );
			return;
		}
		setPlaying( false );
		finalLoading = true;
		setPosition( config.strings.loading );
		finalUnits()
			.then( ( { units, incomplete } ) => {
				finalLoading = false;
				showingFinal = true;
				final.textContent = config.strings.back;
				setPosition(
					incomplete
						? `${ config.strings.finalTitle } ${ config.strings.finalIncomplete }`
						: config.strings.finalTitle
				);
				renderUnits( doc, text, units, config, true );
			} )
			.catch( () => {
				// Only the static view failed; a replay page that is loading keeps its own state.
				finalLoading = false;
				setPosition( config.strings.failed );
			} );
	}
	final.addEventListener( 'click', toggleFinal );

	/**
	 * The text at the end of the record: every session applied in full, without pauses, and
	 * whether any of them could not be read to its end.
	 */
	async function finalUnits(): Promise< {
		units: RenderedUnit[];
		incomplete: boolean;
	} > {
		const list = await loadSessions();
		let last: RecordState | null = null;
		let incomplete = false;
		for ( let index = 0; index < list.length; index++ ) {
			const whole = newCursor( index, last );
			do {
				await loadPage( whole );
			} while ( whole.next !== null );
			for ( const sample of whole.queue ) {
				if (
					whole.state === null ||
					applySample( whole.state, sample ) === null
				) {
					whole.incomplete = true;
					break;
				}
			}
			incomplete = incomplete || whole.incomplete;
			last = whole.state;
		}
		return {
			units: last === null ? [] : renderState( last ),
			incomplete,
		};
	}
}

/**
 * A cursor at the start of a session.
 *
 * @param session  Session index.
 * @param previous The text at the end of the session before, if any.
 */
function newCursor(
	session: number,
	previous: RecordState | null = null
): Cursor {
	return {
		session,
		previous,
		state: null,
		queue: [],
		next: null,
		incomplete: false,
		reported: false,
		previousT: null,
		waitMs: 0,
	};
}

/**
 * Shows units of runs in the text area. In the static view the origins of runs that were not
 * typed are written out for screen readers as well.
 *
 * @param doc       Document.
 * @param container The text area.
 * @param units     Units of runs.
 * @param config    What the page gives the replay.
 * @param marked    Whether to write the origins out.
 */
function renderUnits(
	doc: Document,
	container: HTMLElement,
	units: readonly RenderedUnit[],
	config: ReplayConfig,
	marked: boolean
): void {
	const paragraphs = units.map( ( unit ) => {
		const paragraph = doc.createElement( 'p' );
		paragraph.dataset.unit = unit.id;
		for ( const run of unit.runs ) {
			if ( run.origin === 'typed' ) {
				paragraph.append( run.text );
				continue;
			}
			const span = doc.createElement( 'span' );
			span.className = `nibtrace-origin nibtrace-origin--${ run.origin }`;
			if ( marked ) {
				span.append(
					hidden(
						doc,
						format(
							config.strings.markStart,
							config.origins[ run.origin ]
						) + ' '
					),
					run.text,
					hidden( doc, config.strings.markEnd )
				);
			} else {
				span.textContent = run.text;
			}
			paragraph.append( span );
		}
		return paragraph;
	} );
	container.replaceChildren( ...paragraphs );
}

/**
 * Text only screen readers read.
 *
 * @param doc  Document.
 * @param text Text.
 */
function hidden( doc: Document, text: string ): HTMLElement {
	const span = doc.createElement( 'span' );
	span.className = 'nibtrace-visually-hidden';
	span.textContent = text;
	return span;
}

/**
 * Keeps the last changed unit in view, scrolling the text area only and without animation.
 *
 * @param container The text area.
 * @param units     Units changed since the last view.
 */
function scrollTo( container: HTMLElement, units: readonly string[] ): void {
	const id = units[ units.length - 1 ];
	if ( id === undefined ) {
		return;
	}
	const element = Array.from( container.children ).find(
		( child ) => child instanceof HTMLElement && child.dataset.unit === id
	);
	if ( ! ( element instanceof HTMLElement ) ) {
		return;
	}
	const top = element.offsetTop - container.offsetTop;
	const bottom = top + element.offsetHeight;
	if (
		top < container.scrollTop ||
		bottom > container.scrollTop + container.clientHeight
	) {
		container.scrollTop = Math.max(
			0,
			bottom - container.clientHeight + 16
		);
	}
}

/**
 * Fetches JSON from one of the evidence routes; they need no login, so no cookie is sent.
 *
 * @param url Address.
 */
async function getJson( url: string ): Promise< unknown > {
	const response = await fetch( url, {
		credentials: 'omit',
		headers: { Accept: 'application/json' },
	} );
	if ( ! response.ok ) {
		throw new Error( `HTTP ${ response.status }` );
	}
	return response.json();
}

/**
 * The address of a route below a base route, with plain permalinks (?rest_route=) as well as
 * pretty ones.
 *
 * @param base   Address of the base route.
 * @param suffix Path to add.
 * @param query  Query parameters.
 */
export function routeUrl(
	base: string,
	suffix: string,
	query: Readonly< Record< string, string > >
): string {
	const url = new URL( base );
	const route = url.searchParams.get( 'rest_route' );
	if ( route !== null ) {
		url.searchParams.set( 'rest_route', route + suffix );
	} else {
		url.pathname = url.pathname.replace( /\/$/, '' ) + suffix;
	}
	for ( const [ key, value ] of Object.entries( query ) ) {
		url.searchParams.set( key, value );
	}
	return url.toString();
}

/**
 * Fills %1$s-style placeholders.
 *
 * @param template Template.
 * @param values   Values, in order.
 */
export function format( template: string, ...values: string[] ): string {
	let next = 0;
	return template.replace(
		/%(?:(\d+)\$)?s/g,
		( _match, position?: string ) => {
			const index =
				position === undefined ? next++ : Number( position ) - 1;
			return values[ index ] ?? '';
		}
	);
}

/**
 * A time in the page's language, in the reader's time zone.
 *
 * @param doc Document.
 * @param iso ISO 8601 time.
 */
function formatTime( doc: Document, iso: string ): string {
	return new Intl.DateTimeFormat( doc.documentElement.lang || undefined, {
		dateStyle: 'medium',
		timeStyle: 'short',
	} ).format( new Date( iso ) );
}
