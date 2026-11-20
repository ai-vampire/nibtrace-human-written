/**
 * Applying ops to the state, against the vectors shared with the PHP replay.
 */
import { describe, expect, it } from 'vitest';
import type {
	Op,
	Run,
	StartUnit,
} from '../../plugin/nibtrace-human-written/src/record/model';
import {
	applyOp,
	stateFromStart,
	toRuns,
} from '../../plugin/nibtrace-human-written/src/record/state';
import vectors from '../vectors/replay.json';

describe( 'state', () => {
	it.each( vectors.cases )( '$name', ( testCase ) => {
		// JSON gives runs as plain arrays; the vectors file holds well-formed ones.
		const state = stateFromStart(
			testCase.start as unknown as StartUnit[]
		);
		let errors = 0;
		for ( const op of testCase.ops as unknown as Op[] ) {
			if ( applyOp( state, op ) !== null ) {
				errors++;
			}
		}

		expect(
			state.units.map( ( unit ) => ( {
				id: unit.id,
				text: unit.chars.join( '' ),
				excluded: unit.excluded,
				runs: toRuns( unit.origins ),
			} ) )
		).toEqual( testCase.final );
		expect( state.moved ).toBe( testCase.moved );
		expect( errors ).toBe( testCase.errors );
	} );

	it( 'run-length encodes origins', () => {
		const runs: Run[] = [
			[ 2, 'typed' ],
			[ 1, 'pasted' ],
		];
		expect( toRuns( [ 'typed', 'typed', 'pasted' ] ) ).toEqual( runs );
		expect( toRuns( [] ) ).toEqual( [] );
	} );

	it( 'starts unattributed when the start runs do not cover a unit', () => {
		const state = stateFromStart( [
			{
				id: 'a#0',
				text: 'abc',
				excluded: false,
				runs: [ [ 1, 'typed' ] ],
			},
		] );

		expect( state.units[ 0 ]?.origins ).toEqual( [
			'unattributed',
			'unattributed',
			'unattributed',
		] );
	} );
} );
