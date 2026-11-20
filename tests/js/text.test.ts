/**
 * Text rules against the vectors shared with the PHP tests.
 */
import { describe, expect, it } from 'vitest';
import {
	codePointLength,
	codePoints,
	countableLength,
	isWhitespace,
	normaliseText,
} from '../../plugin/nibtrace-human-written/src/projection/text';
import vectors from '../vectors/text.json';

describe( 'text rules', () => {
	it.each( vectors.cases )(
		'$name',
		( { text, codePoints: expectedCodePoints, countable } ) => {
			expect( codePointLength( text ) ).toBe( expectedCodePoints );
			expect( codePoints( text ) ).toHaveLength( expectedCodePoints );
			expect( countableLength( text ) ).toBe( countable );
		}
	);

	it.each( vectors.whitespace )( 'U+%s is whitespace', ( codePoint ) => {
		expect( isWhitespace( String.fromCodePoint( codePoint ) ) ).toBe(
			true
		);
	} );

	it.each( vectors.notWhitespace )(
		'U+%s is not whitespace',
		( codePoint ) => {
			expect( isWhitespace( String.fromCodePoint( codePoint ) ) ).toBe(
				false
			);
		}
	);

	it.each( vectors.normalise )(
		'normalises: $name',
		( { text, expected } ) => {
			expect( normaliseText( text ) ).toBe( expected );
		}
	);

	it( 'rejects text with a lone surrogate instead of counting it', () => {
		const loneHigh = String.fromCharCode( 0xd800 );
		const loneLow = String.fromCharCode( 0xdc00 );
		expect( () => countableLength( `a${ loneHigh }b` ) ).toThrow(
			RangeError
		);
		expect( () => codePoints( loneLow ) ).toThrow( RangeError );
	} );
} );
