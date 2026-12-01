/**
 * Text rules shared with the PHP projector (includes/Projection/Text.php): code points,
 * whitespace and countable characters (PLAN.md section 3.2). The shared vectors in
 * tests/vectors/text.json keep both languages in step.
 */

/*
 * One explicit whitespace list for both languages: JavaScript's \s includes U+FEFF and
 * PCRE's \s (with /u) includes U+0085, so neither built-in class can be used.
 */
export const WHITESPACE_CLASS =
	'[\\u0009-\\u000D\\u0020\\u00A0\\u1680\\u2000-\\u200A\\u2028\\u2029\\u202F\\u205F\\u3000]';

const WHITESPACE = new RegExp( `^${ WHITESPACE_CLASS }$`, 'u' );
const OUTER_WHITESPACE = new RegExp(
	`^${ WHITESPACE_CLASS }+|${ WHITESPACE_CLASS }+$`,
	'gu'
);
const NO_BREAK_SPACE = new RegExp( '\\u00A0', 'gu' );

/**
 * Normalises extracted text as both projectors do: line endings become LF, no-break spaces
 * become spaces, and outer whitespace goes. No NFC normalisation (M0, question 3).
 *
 * @param text Extracted text.
 */
export function normaliseText( text: string ): string {
	return text
		.replace( /\r\n?/g, '\n' )
		.replace( NO_BREAK_SPACE, ' ' )
		.replace( OUTER_WHITESPACE, '' );
}

/**
 * Throws when the text holds a lone surrogate, which has no code point of its own.
 *
 * @param text Text to check.
 */
export function assertWellFormed( text: string ): void {
	if ( ! text.isWellFormed() ) {
		throw new RangeError( 'The text contains a lone surrogate.' );
	}
}

/**
 * Splits text into Unicode code points.
 *
 * @param text Well-formed text.
 */
export function codePoints( text: string ): string[] {
	assertWellFormed( text );
	return Array.from( text );
}

/**
 * Counts the Unicode code points of the text.
 *
 * @param text Well-formed text.
 */
export function codePointLength( text: string ): number {
	return codePoints( text ).length;
}

/**
 * Tells whether one code point is whitespace, which never counts.
 *
 * @param codePoint A single code point.
 */
export function isWhitespace( codePoint: string ): boolean {
	return WHITESPACE.test( codePoint );
}

/**
 * Counts the countable characters: code points other than whitespace.
 *
 * @param text Well-formed text.
 */
export function countableLength( text: string ): number {
	return codePoints( text ).filter(
		( codePoint ) => ! isWhitespace( codePoint )
	).length;
}
