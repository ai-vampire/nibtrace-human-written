/**
 * The replay's model on the evidence page: the start text, applied changes, pauses, the
 * routes' answers and their addresses.
 */
import { describe, expect, it } from 'vitest';

import {
	applySample,
	parseChanges,
	parseSessions,
	pauseBefore,
	renderState,
	replayStart,
	SHORT_PAUSE_MS,
} from '../../plugin/nibtrace-human-written/src/evidence-page/replay';
import {
	format,
	routeUrl,
} from '../../plugin/nibtrace-human-written/src/evidence-page/replay-view';

const START = [
	{
		id: 'a',
		text: 'Written by someone else.',
		excluded: false,
		runs: [ [ 24, 'typed' ] as const ],
	},
];

describe( 'the replay of a session', () => {
	it( 'shows all of the start text as already there, whoever wrote it', () => {
		expect( renderState( replayStart( START ) ) ).toEqual( [
			{
				id: 'a',
				runs: [
					{ text: 'Written by someone else.', origin: 'unrecorded' },
				],
			},
		] );
	} );

	it( 'keeps the origins of text the session before left as it was, and only those', () => {
		const before = replayStart( START );
		applySample( before, {
			t: 1,
			ops: [
				{
					op: 'insert',
					id: 'b',
					after: 'a',
					text: 'Mine, typed.',
					excluded: false,
					runs: [ [ 12, 'typed' ] ],
				},
				{
					op: 'insert',
					id: 'c',
					after: 'b',
					text: 'Mine, typed.',
					excluded: false,
					runs: [
						[ 6, 'pasted' ],
						[ 6, 'typed' ],
					],
				},
			],
		} );
		// The next session starts with new unit IDs; someone else changed one unit in between.
		const unit = ( id: string, text: string ) => ( {
			id,
			text,
			excluded: false,
			runs: [ [ [ ...text ].length, 'typed' ] as const ],
		} );

		const next = replayStart(
			[
				unit( 'x', 'Written by someone else.' ),
				unit( 'y', 'Mine, typed.' ),
				unit( 'z', 'Mine, changed by someone else.' ),
				unit( 'w', 'Mine, typed.' ),
			],
			before
		);

		expect( renderState( next ) ).toEqual( [
			{
				id: 'x',
				runs: [
					{ text: 'Written by someone else.', origin: 'unrecorded' },
				],
			},
			{ id: 'y', runs: [ { text: 'Mine, typed.', origin: 'typed' } ] },
			{
				id: 'z',
				runs: [
					{
						text: 'Mine, changed by someone else.',
						origin: 'unrecorded',
					},
				],
			},
			{
				id: 'w',
				runs: [
					{ text: 'Mine, ', origin: 'pasted' },
					{ text: 'typed.', origin: 'typed' },
				],
			},
		] );
	} );

	it( 'applies the changes of a sample with their origins', () => {
		const state = replayStart( START );

		const changed = applySample( state, {
			t: 1,
			ops: [
				{
					op: 'edit',
					id: 'a',
					at: 24,
					del: 0,
					ins: ' Mine.',
					runs: [ [ 6, 'typed' ] ],
				},
				{
					op: 'insert',
					id: 'b',
					after: 'a',
					text: 'Pasted here.',
					excluded: false,
					runs: [ [ 12, 'pasted' ] ],
				},
			],
		} );

		expect( changed ).toEqual( [ 'a', 'b' ] );
		expect( renderState( state ) ).toEqual( [
			{
				id: 'a',
				runs: [
					{ text: 'Written by someone else.', origin: 'unrecorded' },
					{ text: ' Mine.', origin: 'typed' },
				],
			},
			{ id: 'b', runs: [ { text: 'Pasted here.', origin: 'pasted' } ] },
		] );
	} );

	it( 'stops at a change that does not fit', () => {
		const state = replayStart( START );

		expect(
			applySample( state, {
				t: 1,
				ops: [
					{
						op: 'edit',
						id: 'a',
						at: 99,
						del: 0,
						ins: 'x',
						runs: [ [ 1, 'typed' ] ],
					},
				],
			} )
		).toBeNull();
	} );

	it( 'keeps real pauses or shortens long ones', () => {
		expect( pauseBefore( null, 5_000, true ) ).toBe( 0 );
		expect( pauseBefore( 1_000, 1_400, true ) ).toBe( 400 );
		expect( pauseBefore( 1_000, 61_000, true ) ).toBe( SHORT_PAUSE_MS );
		expect( pauseBefore( 1_000, 61_000, false ) ).toBe( 60_000 );
		expect( pauseBefore( 5_000, 4_000, false ) ).toBe( 0 );
	} );
} );

describe( 'the answers of the replay routes', () => {
	it( 'reads a list of sessions and refuses a malformed one', () => {
		expect(
			parseSessions( {
				sessions: [ { index: 0, started_at: '2026-11-16T10:00:00Z' } ],
			} )
		).toEqual( [ { index: 0, startedAt: '2026-11-16T10:00:00Z' } ] );
		expect( parseSessions( { sessions: [ { index: '0' } ] } ) ).toBeNull();
		expect( parseSessions( null ) ).toBeNull();
	} );

	it( 'reads a page of changes and refuses a malformed one', () => {
		const page = {
			start: START,
			samples: [ { t: 5, ops: [ { op: 'remove', id: 'a' } ] } ],
			next: null,
			incomplete: false,
		};

		expect( parseChanges( page ) ).toEqual( page );
		expect(
			parseChanges( { ...page, start: [ { id: 'a', text: 'x' } ] } )
		).toBeNull();
		expect(
			parseChanges( { ...page, samples: [ { t: 'soon', ops: [] } ] } )
		).toBeNull();
		expect(
			parseChanges( {
				...page,
				start: [ { ...START[ 0 ], runs: [ [ 3, 'invented' ] ] } ],
			} )
		).toBeNull();
	} );

	it( 'builds the addresses with pretty and plain permalinks', () => {
		expect(
			routeUrl(
				'https://example.test/wp-json/nibtrace/v1/evidence/abc',
				'/sessions/2',
				{ after: '-1' }
			)
		).toBe(
			'https://example.test/wp-json/nibtrace/v1/evidence/abc/sessions/2?after=-1'
		);
		expect(
			routeUrl(
				'https://example.test/?rest_route=/nibtrace/v1/evidence/abc',
				'/sessions/2',
				{ after: '7' }
			)
		).toBe(
			'https://example.test/?rest_route=%2Fnibtrace%2Fv1%2Fevidence%2Fabc%2Fsessions%2F2&after=7'
		);
	} );

	it( 'fills numbered and plain placeholders', () => {
		expect(
			format( 'Session %1$s of %2$s, %3$s.', '1', '3', 'today' )
		).toBe( 'Session 1 of 3, today.' );
		expect( format( '[%s:', 'Pasted' ) ).toBe( '[Pasted:' );
	} );
} );
