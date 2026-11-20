import { describe, expect, it } from 'vitest';

import {
	byteLength,
	encodeBatch,
	MAX_BATCH_BYTES,
	packBatches,
	splitOp,
	splitSample,
} from '../../plugin/nibtrace-human-written/src/record/batches';
import type {
	Op,
	Run,
	Sample,
} from '../../plugin/nibtrace-human-written/src/record/model';
import { emptyCounts } from '../../plugin/nibtrace-human-written/src/record/model';
import type { RecordState } from '../../plugin/nibtrace-human-written/src/record/state';
import {
	applyOp,
	stateFromStart,
	toRuns,
} from '../../plugin/nibtrace-human-written/src/record/state';

function sample( ops: Op[], t = 1763200000000 ): Sample {
	return { t, ops, ev: { ...emptyCounts(), pasteEvents: 1 } };
}

function insert( id: string, text: string, runs: Run[] ): Op {
	return { op: 'insert', id, after: null, text, excluded: false, runs };
}

function insertedText( op: Op ): string {
	if ( op.op === 'insert' ) {
		return op.text;
	}
	return op.op === 'edit' ? op.ins : '';
}

function finalText( state: RecordState ): string[] {
	return state.units.map( ( unit ) => unit.chars.join( '' ) );
}

describe( 'packBatches', () => {
	it( 'numbers batches from the given sequence number and keeps the exact sample order', () => {
		const samples = [
			sample( [ insert( 'a#0', 'One', [ [ 3, 'typed' ] ] ) ] ),
			sample( [ insert( 'b#0', 'Two', [ [ 3, 'typed' ] ] ) ] ),
		];

		const batches = packBatches( samples, 7 );

		expect( batches ).toEqual( [
			{ seq: 7, body: encodeBatch( 7, samples ) },
		] );
	} );

	it( 'splits a paste of more than 64 KB into batches that each fit and replay to the same text', () => {
		const text = 'Lorem ipsum dolor sit amet. '.repeat( 4000 );
		const length = Array.from( text ).length;
		const ops: Op[] = [ insert( 'p#0', text, [ [ length, 'pasted' ] ] ) ];

		const batches = packBatches( [ sample( ops ) ], 1 );

		expect( byteLength( text ) ).toBeGreaterThan( 64 * 1024 );
		expect( batches.length ).toBeGreaterThan( 3 );
		const state = stateFromStart( [] );
		batches.forEach( ( batch, index ) => {
			expect( batch.seq ).toBe( index + 1 );
			expect( byteLength( batch.body ) ).toBeLessThanOrEqual(
				MAX_BATCH_BYTES
			);
			const parsed = JSON.parse( batch.body ) as {
				seq: number;
				samples: Sample[];
			};
			for ( const part of parsed.samples ) {
				for ( const op of part.ops ) {
					expect( applyOp( state, op ) ).toBeNull();
				}
			}
		} );
		expect( finalText( state ) ).toEqual( [ text ] );
		expect(
			state.units[ 0 ]?.origins.every( ( o ) => o === 'pasted' )
		).toBe( true );
	} );

	it( 'keeps the event counts once when a sample is split', () => {
		const text = 'x'.repeat( 100_000 );
		const parts = splitSample(
			sample( [ insert( 'p#0', text, [ [ 100_000, 'pasted' ] ] ) ] ),
			MAX_BATCH_BYTES
		);

		expect( parts.length ).toBeGreaterThan( 1 );
		expect(
			parts.reduce( ( total, part ) => total + part.ev.pasteEvents, 0 )
		).toBe( 1 );
		expect( parts.every( ( part ) => part.t === 1763200000000 ) ).toBe(
			true
		);
	} );
} );

describe( 'splitOp', () => {
	it( 'cuts an edit into consecutive edits that keep the origin of every character', () => {
		const ins = 'ab'.repeat( 3000 );
		const runs = toRuns(
			Array.from( ins, ( _char, index ) =>
				index % 2 === 0 ? 'typed' : 'pasted'
			)
		);
		const op: Op = {
			op: 'edit',
			id: 'u#0',
			at: 2,
			del: 1,
			ins,
			runs,
			moved: true,
		};

		const pieces = splitOp( op, 4_000 );

		expect( pieces.length ).toBeGreaterThan( 1 );
		const state = stateFromStart( [
			{
				id: 'u#0',
				text: 'XYZ',
				excluded: false,
				runs: [ [ 3, 'unrecorded' ] ],
			},
		] );
		for ( const piece of pieces ) {
			expect( byteLength( JSON.stringify( piece ) ) ).toBeLessThanOrEqual(
				4_000
			);
			expect( applyOp( state, piece ) ).toBeNull();
		}
		expect( finalText( state ) ).toEqual( [ 'XY' + ins ] );
		expect( state.units[ 0 ]?.origins.slice( 2 ) ).toEqual(
			Array.from( ins, ( _char, index ) =>
				index % 2 === 0 ? 'typed' : 'pasted'
			)
		);
		expect( state.moved ).toBe( 6000 );
	} );

	it( 'leaves small ops and structural ops alone', () => {
		const small = insert( 'a#0', 'Hi', [ [ 2, 'typed' ] ] );
		const move: Op = { op: 'move', id: 'a#0', after: null };

		expect( splitOp( small, 4_000 ) ).toEqual( [ small ] );
		expect( splitOp( move, 10 ) ).toEqual( [ move ] );
	} );

	it( 'never cuts inside an astral character', () => {
		const text = String.fromCodePoint( 0x1f600 ).repeat( 5000 );
		const pieces = splitOp(
			insert( 'e#0', text, [ [ 5000, 'pasted' ] ] ),
			4_000
		);

		expect( pieces.map( insertedText ).join( '' ) ).toBe( text );
	} );
} );
