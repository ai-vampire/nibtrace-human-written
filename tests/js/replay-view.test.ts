// @vitest-environment jsdom
/**
 * The replay's player on the evidence page, driven with its own buttons: clicks while changes
 * are loading, the static view against a replay page that arrives late, a session that cannot be
 * read to its end, and shortening a pause that is already running.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { setUpReplay } from '../../plugin/nibtrace-human-written/src/evidence-page/replay-view';
import type { ReplayConfig } from '../../plugin/nibtrace-human-written/src/evidence-page/replay-view';

const BASE = 'https://site.test/wp-json/nibtrace/v1/evidence/token';

const CONFIG: ReplayConfig = {
	url: BASE,
	origins: {
		typed: 'Typed',
		pasted: 'Pasted',
		unattributed: 'Added by tools',
		unrecorded: 'Already in the post',
	},
	strings: {
		play: 'Play',
		pause: 'Pause',
		final: 'Show the final text',
		back: 'Back to the replay',
		session: 'Session %1$s of %2$s, started on %3$s.',
		loading: 'Loading the record…',
		failed: 'The replay could not be loaded.',
		incomplete: 'The rest of this session could not be read.',
		end: 'This is the end of the record.',
		empty: 'This record holds no sessions to replay.',
		finalTitle: 'The text at the end of the record',
		finalIncomplete: 'Part of the record could not be read.',
		markStart: '[%s:',
		markEnd: ']',
	},
};

const SESSIONS = {
	sessions: [
		{
			index: 0,
			started_at: '2026-11-16T10:00:00Z',
			ended_at: null,
			active_ms: 1000,
			changes: 2,
		},
	],
};

/**
 * A sample that adds text to a unit.
 *
 * @param t    Client time.
 * @param at   Where the text goes.
 * @param text Text.
 * @param id   The unit.
 */
function append( t: number, at: number, text: string, id = 'a#0' ) {
	return {
		t,
		ops: [
			{
				op: 'edit',
				id,
				at,
				del: 0,
				ins: text,
				runs: [ [ text.length, 'typed' ] ],
			},
		],
	};
}

/**
 * A page of changes.
 *
 * @param changes            What differs from a first page that ends the session.
 * @param changes.start      Start units, or null after the first page.
 * @param changes.samples    Samples.
 * @param changes.next       Batch to continue after.
 * @param changes.incomplete Whether the record stopped being readable.
 */
function page( changes: {
	start?: unknown;
	samples?: unknown[];
	next?: number | null;
	incomplete?: boolean;
} ) {
	return {
		start: [
			{
				id: 'a#0',
				text: 'Hello',
				excluded: false,
				runs: [ [ 5, 'unrecorded' ] ],
			},
		],
		samples: [],
		next: null,
		incomplete: false,
		...changes,
	};
}

interface Request {
	readonly url: string;
	readonly answer: ( body: unknown ) => void;
}

let requests: Request[] = [];
let frames = new Map< number, FrameRequestCallback >();
let lastFrameId = 0;
let clock = 0;

/** Lets every settled promise run on. */
async function settle(): Promise< void > {
	await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
}

/**
 * Answers the oldest open request whose address contains a text.
 *
 * @param part Part of the address.
 * @param body Answer.
 */
async function answer( part: string, body: unknown ): Promise< void > {
	const index = requests.findIndex( ( request ) =>
		request.url.includes( part )
	);
	const request = requests[ index ];
	if ( ! request ) {
		throw new Error( `No open request for ${ part }.` );
	}
	requests.splice( index, 1 );
	request.answer( body );
	await settle();
}

/**
 * Runs animation frames, each a step of real time later.
 *
 * @param count How many.
 * @param step  Milliseconds between them.
 */
function runFrames( count: number, step = 250 ): void {
	for ( let index = 0; index < count; index++ ) {
		clock += step;
		const due = [ ...frames.values() ];
		frames = new Map();
		due.forEach( ( callback ) => callback( clock ) );
	}
}

function element( id: string ): HTMLElement {
	const found = document.getElementById( id );
	if ( ! found ) {
		throw new Error( `Missing #${ id }.` );
	}
	return found;
}

function click( id: string ): void {
	element( id ).dispatchEvent( new MouseEvent( 'click' ) );
}

const position = () => element( 'nibtrace-replay-position' ).textContent;
const shown = () => element( 'nibtrace-replay-text' ).textContent;
const changesRequests = () =>
	requests.filter( ( request ) => request.url.includes( '/sessions/' ) );

beforeEach( () => {
	requests = [];
	frames = new Map();
	lastFrameId = 0;
	clock = 0;
	document.body.innerHTML = `
		<div id="nibtrace-replay-player" hidden>
			<button type="button" id="nibtrace-replay-play">Play</button>
			<select id="nibtrace-replay-speed"><option value="1" selected>1</option></select>
			<input type="checkbox" id="nibtrace-replay-skip">
			<button type="button" id="nibtrace-replay-final">Show the final text</button>
			<p id="nibtrace-replay-position"></p>
			<div id="nibtrace-replay-text"></div>
		</div>`;
	vi.stubGlobal(
		'fetch',
		vi.fn(
			( url: string ) =>
				new Promise( ( resolve ) => {
					requests.push( {
						url: String( url ),
						answer: ( body ) =>
							resolve( {
								ok: true,
								status: 200,
								json: () => Promise.resolve( body ),
							} ),
					} );
				} )
		)
	);
	window.requestAnimationFrame = ( callback: FrameRequestCallback ) => {
		lastFrameId++;
		frames.set( lastFrameId, callback );
		return lastFrameId;
	};
	window.cancelAnimationFrame = ( id: number ) => {
		frames.delete( id );
	};
	setUpReplay( document, CONFIG );
} );

afterEach( () => {
	vi.unstubAllGlobals();
} );

describe( 'the replay player', () => {
	it( 'loads the first changes once, however often Play is pressed meanwhile', async () => {
		click( 'nibtrace-replay-play' );
		click( 'nibtrace-replay-play' );
		click( 'nibtrace-replay-play' );
		await settle();
		while ( requests.some( ( request ) => request.url === BASE ) ) {
			await answer( BASE, SESSIONS );
		}

		expect( changesRequests() ).toHaveLength( 1 );
		await answer(
			'/sessions/0',
			page( {
				samples: [
					append( 1000, 5, ' world' ),
					append( 601000, 11, '!' ),
				],
			} )
		);
		runFrames( 2 );

		expect( shown() ).toBe( 'Hello world' );
		expect( element( 'nibtrace-replay-play' ).textContent ).toBe( 'Pause' );
	} );

	it( 'asks for the next session once when paused and played while it loads', async () => {
		click( 'nibtrace-replay-play' );
		await answer( BASE, {
			sessions: [
				...SESSIONS.sessions,
				{ ...SESSIONS.sessions[ 0 ], index: 1 },
			],
		} );
		await answer(
			'/sessions/0',
			page( { samples: [ append( 1000, 5, ' world' ) ] } )
		);
		runFrames( 1 );
		await settle();
		expect( changesRequests() ).toHaveLength( 1 );

		click( 'nibtrace-replay-play' );
		click( 'nibtrace-replay-play' );
		await settle();

		expect( changesRequests() ).toHaveLength( 1 );
		await answer(
			'/sessions/1',
			page( {
				start: [
					{
						id: 'a#0',
						text: 'Hello world',
						excluded: false,
						runs: [ [ 11, 'unrecorded' ] ],
					},
				],
				samples: [ append( 5000, 11, ' again' ) ],
			} )
		);
		runFrames( 8 );

		expect( shown() ).toBe( 'Hello world again' );
	} );

	it( 'keeps the origins of text the session before left as it was, in the replay and the static view', async () => {
		const sessions = {
			sessions: [
				...SESSIONS.sessions,
				{ ...SESSIONS.sessions[ 0 ], index: 1 },
			],
		};
		// The next session's unit has a new ID, as the editor gives them.
		const second = page( {
			start: [
				{
					id: 'b#0',
					text: 'Hello world',
					excluded: false,
					runs: [ [ 11, 'typed' ] ],
				},
			],
			samples: [ append( 5000, 11, '!', 'b#0' ) ],
		} );

		click( 'nibtrace-replay-play' );
		await answer( BASE, sessions );
		await answer(
			'/sessions/0',
			page( { samples: [ append( 1000, 5, ' world' ) ] } )
		);
		runFrames( 1 );
		await settle();
		await answer( '/sessions/1', second );
		runFrames( 8 );
		const marks = Array.from(
			element( 'nibtrace-replay-text' ).querySelectorAll(
				'.nibtrace-origin--unrecorded'
			),
			( mark ) => mark.textContent
		);
		expect( marks ).toEqual( [ 'Hello' ] );

		click( 'nibtrace-replay-final' );
		await settle();
		await answer(
			'/sessions/0',
			page( { samples: [ append( 1000, 5, ' world' ) ] } )
		);
		await answer( '/sessions/1', second );

		expect( shown() ).toBe( '[Already in the post: Hello] world!' );
	} );

	it( 'keeps the static view when a replay page arrives after it', async () => {
		click( 'nibtrace-replay-play' );
		await answer( BASE, SESSIONS );
		await answer(
			'/sessions/0',
			page( { samples: [ append( 1000, 5, ' world' ) ], next: 1 } )
		);
		runFrames( 2 );
		await settle();
		// The replay is waiting for its next page.
		expect( changesRequests() ).toHaveLength( 1 );

		click( 'nibtrace-replay-final' );
		click( 'nibtrace-replay-play' );
		click( 'nibtrace-replay-final' );
		await settle();
		expect( element( 'nibtrace-replay-play' ).textContent ).toBe( 'Play' );
		// The static view's own first page, then the rest of the session.
		await answer(
			'after=-1',
			page( { samples: [ append( 1000, 5, ' world' ) ], next: 1 } )
		);
		await answer(
			'after=1',
			page( { start: null, samples: [ append( 2000, 11, '!' ) ] } )
		);
		expect( changesRequests() ).toHaveLength( 1 );
		await answer(
			'after=1',
			page( { start: null, samples: [ append( 2000, 11, '!' ) ] } )
		);
		runFrames( 8 );

		expect( position() ).toBe( 'The text at the end of the record' );
		expect( shown() ).toBe( '[Already in the post: Hello] world!' );
		expect( element( 'nibtrace-replay-final' ).textContent ).toBe(
			'Back to the replay'
		);
	} );

	it( 'stops where a session cannot be read and says so', async () => {
		click( 'nibtrace-replay-play' );
		await answer( BASE, SESSIONS );
		await answer(
			'/sessions/0',
			page( {
				samples: [ append( 1000, 5, ' world' ) ],
				incomplete: true,
			} )
		);
		runFrames( 3 );

		expect( shown() ).toBe( 'Hello world' );
		expect( position() ).toContain(
			'The rest of this session could not be read.'
		);
		expect( element( 'nibtrace-replay-play' ).textContent ).toBe( 'Play' );

		click( 'nibtrace-replay-play' );
		runFrames( 1 );
		expect( position() ).toBe( 'This is the end of the record.' );
	} );

	it( 'says in the static view when part of the record could not be read', async () => {
		click( 'nibtrace-replay-final' );
		await answer( BASE, SESSIONS );
		await answer(
			'/sessions/0',
			page( { start: null, samples: [], incomplete: true } )
		);

		expect( position() ).toBe(
			'The text at the end of the record Part of the record could not be read.'
		);
	} );

	it( 'shortens a pause that is already running', async () => {
		click( 'nibtrace-replay-play' );
		await answer( BASE, SESSIONS );
		await answer(
			'/sessions/0',
			page( {
				samples: [
					append( 1000, 5, ' world' ),
					append( 601000, 11, ', again' ),
				],
			} )
		);
		runFrames( 2 );
		expect( shown() ).toBe( 'Hello world' );

		const shorten = element( 'nibtrace-replay-skip' ) as HTMLInputElement;
		shorten.checked = true;
		shorten.dispatchEvent( new Event( 'change' ) );
		runFrames( 8 );

		expect( shown() ).toBe( 'Hello world, again' );
	} );
} );
