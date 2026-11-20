/**
 * The classifier: typing budgets, pastes, and text that keeps its origin when it moves.
 */
import { describe, expect, it } from 'vitest';
import type { RawOp } from '../../plugin/nibtrace-human-written/src/record/differ';
import {
	blockKey,
	classify,
	SourceRecord,
} from '../../plugin/nibtrace-human-written/src/record/classify';
import type { EventCounts } from '../../plugin/nibtrace-human-written/src/record/model';
import { emptyCounts } from '../../plugin/nibtrace-human-written/src/record/model';
import type { RecordState } from '../../plugin/nibtrace-human-written/src/record/state';
import { stateFromStart } from '../../plugin/nibtrace-human-written/src/record/state';

const typed = ( chars: number ): EventCounts => ( {
	...emptyCounts(),
	typedEvents: chars,
	typedChars: chars,
	maxTypedChunk: 1,
} );

const startState = (): RecordState =>
	stateFromStart( [
		{
			id: 'c1#0',
			text: 'Written by hand here.',
			excluded: false,
			runs: [ [ 21, 'typed' ] ],
		},
		{
			id: 'c2#0',
			text: 'Pasted in.',
			excluded: false,
			runs: [ [ 10, 'pasted' ] ],
		},
	] );

const edit = ( id: string, at: number, ins: string ): RawOp => ( {
	op: 'edit',
	id,
	at,
	del: 0,
	ins,
} );

describe( 'classify', () => {
	it( 'labels text typed into its block as typed', () => {
		const ops = classify(
			[ edit( 'c1#0', 21, ' More' ) ],
			startState(),
			new SourceRecord(),
			typed( 5 ),
			{
				internalTransfer: false,
				typedByBlock: new Map( [ [ 'c1', 4 ] ] ),
			}
		);

		expect( ops ).toEqual( [
			{
				op: 'edit',
				id: 'c1#0',
				at: 21,
				del: 0,
				ins: ' More',
				runs: [ [ 5, 'typed' ] ],
			},
		] );
	} );

	it( 'does not let typing in one block cover text appearing in another', () => {
		const ops = classify(
			[ edit( 'c1#0', 21, ' Tool text' ) ],
			startState(),
			new SourceRecord(),
			typed( 9 ),
			{
				internalTransfer: false,
				typedByBlock: new Map( [ [ 'c2', 9 ] ] ),
			}
		);

		expect( ops[ 0 ] ).toMatchObject( {
			runs: [ [ 10, 'unattributed' ] ],
		} );
	} );

	it( 'treats an oversized text-input event as not typed', () => {
		const ops = classify(
			[ edit( 'c1#0', 21, ' x' ) ],
			startState(),
			new SourceRecord(),
			{ ...typed( 1 ), maxTypedChunk: 65 },
			{
				internalTransfer: false,
				typedByBlock: new Map( [ [ 'c1', 1 ] ] ),
			}
		);

		expect( ops[ 0 ] ).toMatchObject( { runs: [ [ 2, 'unattributed' ] ] } );
	} );

	it( 'labels a paste from outside as pasted, even when the words are in the post', () => {
		const ops = classify(
			[ edit( 'c2#0', 10, ' Written by hand' ) ],
			startState(),
			new SourceRecord(),
			{ ...emptyCounts(), pasteEvents: 1 },
			{ internalTransfer: false, typedByBlock: new Map() }
		);

		expect( ops[ 0 ] ).toMatchObject( { runs: [ [ 16, 'pasted' ] ] } );
		expect( ops[ 0 ] ).not.toHaveProperty( 'moved' );
	} );

	it( 'keeps the origin of text copied inside the post and pasted back', () => {
		const ops = classify(
			[ edit( 'c2#0', 10, ' by hand' ) ],
			startState(),
			new SourceRecord(),
			{ ...emptyCounts(), pasteEvents: 1 },
			{ internalTransfer: true, typedByBlock: new Map() }
		);

		expect( ops[ 0 ] ).toMatchObject( {
			runs: [ [ 8, 'typed' ] ],
			moved: true,
		} );
	} );

	it( 'gives text removed and brought back (undo) the origin it had', () => {
		const state = startState();
		const record = new SourceRecord();
		classify(
			[ { op: 'edit', id: 'c2#0', at: 0, del: 6, ins: '' } ],
			state,
			record,
			{ ...emptyCounts(), deleteEvents: 1 },
			{ internalTransfer: false, typedByBlock: new Map() }
		);

		const ops = classify(
			[ edit( 'c1#0', 0, 'Pasted' ) ],
			state,
			record,
			{ ...emptyCounts(), undoKeys: 1 },
			{ internalTransfer: false, typedByBlock: new Map() }
		);

		expect( ops[ 0 ] ).toMatchObject( {
			runs: [ [ 6, 'pasted' ] ],
			moved: true,
		} );
	} );

	it( 'labels text with no event and no source as unattributed', () => {
		const ops = classify(
			[
				{
					op: 'insert',
					id: 'c3#0',
					after: 'c2#0',
					text: 'Generated sentence.',
					excluded: false,
				},
			],
			startState(),
			new SourceRecord(),
			emptyCounts(),
			{ internalTransfer: false, typedByBlock: new Map() }
		);

		expect( ops[ 0 ] ).toMatchObject( {
			runs: [ [ 19, 'unattributed' ] ],
		} );
	} );

	it( 'does not match short text against the post without an event', () => {
		const ops = classify(
			[ edit( 'c2#0', 10, ' by' ) ],
			startState(),
			new SourceRecord(),
			emptyCounts(),
			{ internalTransfer: false, typedByBlock: new Map() }
		);

		expect( ops[ 0 ] ).toMatchObject( { runs: [ [ 3, 'unattributed' ] ] } );
	} );

	it( 'keeps the oldest removed text within its limit', () => {
		const record = new SourceRecord( 5 );
		record.add( [ ...'abc' ], [ 'typed', 'typed', 'typed' ] );
		record.add(
			[ ...'defgh' ],
			[ 'pasted', 'pasted', 'pasted', 'pasted', 'pasted' ]
		);

		expect( record.find( 'abc' ) ).toBeNull();
		expect( record.find( 'efg' ) ).toEqual( [
			'pasted',
			'pasted',
			'pasted',
		] );
	} );

	it( 'reads the block from a unit id', () => {
		expect( blockKey( 'c1#0' ) ).toBe( 'c1' );
		expect( blockKey( 'c1/0.1#2' ) ).toBe( 'c1' );
	} );
} );
