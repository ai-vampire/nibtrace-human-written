<?php
/**
 * Text rules shared with the TypeScript projector (src/projection/text.ts).
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Projection;

defined( 'ABSPATH' ) || exit;

/**
 * Code points, whitespace and countable characters, identical in PHP and TypeScript
 * (PLAN.md section 3.2). The shared vectors in tests/vectors/text.json keep both in step.
 */
final class Text {

	/**
	 * The whitespace that never counts, as one explicit list: PCRE's \s (with /u) and
	 * JavaScript's \s disagree on U+0085 and U+FEFF, so neither built-in class can be used.
	 */
	public const WHITESPACE_CLASS = '[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]';

	/**
	 * Normalises extracted text as both projectors do: line endings become LF, no-break spaces
	 * become spaces, and outer whitespace goes. No NFC normalisation (M0, question 3).
	 *
	 * @param string $text UTF-8 text.
	 * @throws \InvalidArgumentException When the text is not valid UTF-8.
	 */
	public static function normalise( string $text ): string {
		self::assert_valid( $text );

		$text = str_replace( array( "\r\n", "\r", "\xC2\xA0" ), array( "\n", "\n", ' ' ), $text );

		return (string) preg_replace( '/^' . self::WHITESPACE_CLASS . '+|' . self::WHITESPACE_CLASS . '+$/u', '', $text );
	}

	/**
	 * Splits text into Unicode code points.
	 *
	 * @param string $text UTF-8 text.
	 * @return list<string>
	 * @throws \InvalidArgumentException When the text is not valid UTF-8.
	 */
	public static function code_points( string $text ): array {
		self::assert_valid( $text );

		return mb_str_split( $text, 1, 'UTF-8' );
	}

	/**
	 * Counts the Unicode code points of the text.
	 *
	 * @param string $text UTF-8 text.
	 * @throws \InvalidArgumentException When the text is not valid UTF-8.
	 */
	public static function code_point_length( string $text ): int {
		self::assert_valid( $text );

		return mb_strlen( $text, 'UTF-8' );
	}

	/**
	 * Tells whether one code point is whitespace, which never counts.
	 *
	 * @param string $code_point A single code point.
	 */
	public static function is_whitespace( string $code_point ): bool {
		return 1 === preg_match( '/^' . self::WHITESPACE_CLASS . '$/u', $code_point );
	}

	/**
	 * Counts the countable characters: code points other than whitespace.
	 *
	 * @param string $text UTF-8 text.
	 * @throws \InvalidArgumentException When the text is not valid UTF-8.
	 */
	public static function countable_length( string $text ): int {
		self::assert_valid( $text );

		$whitespace = preg_match_all( '/' . self::WHITESPACE_CLASS . '/u', $text );

		return mb_strlen( $text, 'UTF-8' ) - (int) $whitespace;
	}

	/**
	 * Throws when the text is not valid UTF-8 (which also rules out encoded lone surrogates).
	 *
	 * @param string $text Text to check.
	 * @throws \InvalidArgumentException When the text is not valid UTF-8.
	 */
	private static function assert_valid( string $text ): void {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			throw new \InvalidArgumentException( 'The text is not valid UTF-8.' );
		}
	}
}
