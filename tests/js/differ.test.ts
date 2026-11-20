/**
 * The differ: renames, edits, insertions, removals and moves.
 */
import { describe, expect, it } from 'vitest';
import type { Unit } from '../../plugin/nibtrace-human-written/src/projection/project';
import {
	diffUnits,
	longestIncreasingSubsequence,
	sharedEnds,
	textEdit,
} from '../../plugin/nibtrace-human-written/src/record/differ';

const unit = ( id: string, text: string, excluded = false ): Unit => ( {
	id,
	text,
	excluded,
} );

describe( 'differ', () => {
	it( 'finds no ops when nothing changed', () => {
		const units = [ unit( 'a#0', 'One' ), unit( 'b#0', 'Two' ) ];
		expect( diffUnits( units, [ ...units ] ) ).toEqual( [] );
	} );

	it( 'edits a unit with its common prefix and suffix kept', () => {
		expect(
			diffUnits(
				[ unit( 'a#0', 'Hello world' ) ],
				[ unit( 'a#0', 'Hello brave world' ) ]
			)
		).toEqual( [
			{ op: 'edit', id: 'a#0', at: 6, del: 0, ins: 'brave ' },
		] );
	} );

	it( 'pairs the start units with the editor blocks by text, also when an edit came with it', () => {
		const ops = diffUnits(
			[
				unit( '0#0', 'Unchanged paragraph' ),
				unit( '1#0', 'Edited paragraph' ),
			],
			[
				unit( 'c1#0', 'Unchanged paragraph' ),
				unit( 'c2#0', 'Edited paragraph, now longer' ),
			]
		);

		expect( ops ).toEqual( [
			{ op: 'rename', from: '0#0', to: 'c1#0' },
			{ op: 'rename', from: '1#0', to: 'c2#0' },
			{ op: 'edit', id: 'c2#0', at: 16, del: 0, ins: ', now longer' },
		] );
	} );

	it( 'inserts new units after their predecessor and removes gone ones', () => {
		const ops = diffUnits(
			[ unit( 'a#0', 'First' ), unit( 'b#0', 'Second' ) ],
			[ unit( 'a#0', 'First' ), unit( 'n#0', 'New one entirely' ) ]
		);

		expect( ops ).toEqual( [
			{ op: 'remove', id: 'b#0' },
			{
				op: 'insert',
				id: 'n#0',
				after: 'a#0',
				text: 'New one entirely',
				excluded: false,
			},
		] );
	} );

	it( 'moves the fewest units for a reorder', () => {
		const ops = diffUnits(
			[ unit( 'a#0', 'A' ), unit( 'b#0', 'B' ), unit( 'c#0', 'C' ) ],
			[ unit( 'c#0', 'C' ), unit( 'a#0', 'A' ), unit( 'b#0', 'B' ) ]
		);

		expect( ops ).toEqual( [ { op: 'move', id: 'c#0', after: null } ] );
	} );

	it( 'reports a change of the excluded flag', () => {
		expect(
			diffUnits(
				[ unit( 'a#0', 'Quote' ) ],
				[ unit( 'a#0', 'Quote', true ) ]
			)
		).toEqual( [ { op: 'exclude', id: 'a#0', excluded: true } ] );
	} );

	it( 'counts positions in code points', () => {
		expect( textEdit( 'a#0', 'a\u{1F600}b', 'a\u{1F600}cb' ) ).toEqual( {
			op: 'edit',
			id: 'a#0',
			at: 2,
			del: 0,
			ins: 'c',
		} );
		expect( sharedEnds( 'abcXdef', 'abcYdef' ) ).toBe( 6 );
	} );

	it( 'finds a longest increasing subsequence', () => {
		expect( longestIncreasingSubsequence( [ 2, 0, 1, 3 ] ) ).toEqual( [
			0, 1, 3,
		] );
		expect( longestIncreasingSubsequence( [] ) ).toEqual( [] );
	} );
} );
