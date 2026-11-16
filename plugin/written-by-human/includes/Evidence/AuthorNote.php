<?php
/**
 * The author note of a post.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Evidence;

use WrittenByHuman\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * A short plain-text note shown with a post's evidence, for example to say where text that
 * counts as pasted was drafted (decision E5, PLAN.md section 8). It is not part of the record,
 * so it stays when the record is deleted (decision W15).
 *
 * The note is kept exactly as written, apart from line endings and control characters: it is
 * text, never markup, so "<200 words" stays "<200 words" and every place that shows it escapes
 * it.
 */
final class AuthorNote {

	/**
	 * Post meta key of the note.
	 */
	public const META_KEY = Plugin::POST_META_PREFIX . 'note';

	/**
	 * Longest note, in characters.
	 */
	public const MAX_LENGTH = 500;

	/**
	 * The note of a post, or an empty string.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function of( int $post_id ): string {
		$note = get_post_meta( $post_id, self::META_KEY, true );

		return is_string( $note ) ? $note : '';
	}

	/**
	 * Stores a note as plain text; an empty note removes it.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $note    The note. Line endings become line feeds, control characters other
	 *                        than tabs and line feeds are removed, and the ends are trimmed.
	 * @return string The note as stored.
	 * @throws \InvalidArgumentException When the note is not valid UTF-8 text.
	 * @throws \LengthException When the note is longer than MAX_LENGTH characters.
	 */
	public static function save( int $post_id, string $note ): string {
		if ( ! mb_check_encoding( $note, 'UTF-8' ) ) {
			throw new \InvalidArgumentException( 'The note is not valid UTF-8 text.' );
		}
		$note = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) preg_replace( '/\r\n?/', "\n", $note ) ) );
		if ( mb_strlen( $note, 'UTF-8' ) > self::MAX_LENGTH ) {
			throw new \LengthException( 'The note is longer than ' . (int) self::MAX_LENGTH . ' characters.' );
		}
		if ( '' === $note ) {
			delete_post_meta( $post_id, self::META_KEY );
		} else {
			update_post_meta( $post_id, self::META_KEY, wp_slash( $note ) );
		}

		return $note;
	}
}
