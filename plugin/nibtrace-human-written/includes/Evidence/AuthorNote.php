<?php
/**
 * The author note of a post.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Evidence;

use Nibtrace\Plugin;
use Nibtrace\Projection\Text;

defined( 'ABSPATH' ) || exit;

/**
 * A short plain-text note shown with a post's evidence, for example to say where text that
 * counts as pasted was drafted (decision E5, PLAN.md section 8). It is not part of the record,
 * so it stays when the record is deleted (decision W15).
 *
 * The note is kept exactly as written, apart from line endings and control characters: it is
 * text, never markup, so "<200 words" stays "<200 words" and every place that shows it escapes
 * it. Next to it the author can give one link to evidence elsewhere (decision E5), which must
 * be an http or https address and is shown with rel="noopener noreferrer nofollow".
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
	 * Post meta key of the link to evidence elsewhere.
	 */
	public const LINK_META_KEY = Plugin::POST_META_PREFIX . 'note_link';

	/**
	 * Longest link, in characters.
	 */
	public const MAX_LINK_LENGTH = 2000;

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
	 * The link to evidence elsewhere of a post, or an empty string.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function link_of( int $post_id ): string {
		$link = get_post_meta( $post_id, self::LINK_META_KEY, true );

		return is_string( $link ) ? $link : '';
	}

	/**
	 * The link to evidence elsewhere as it is stored, without storing it: an http or https
	 * address without the spaces around it, its characters outside ASCII percent-encoded, or an
	 * empty string for no link.
	 *
	 * @param string $link Link as given.
	 * @throws \InvalidArgumentException When the link is not valid UTF-8 text or not an http or
	 *                                   https address of at most MAX_LINK_LENGTH characters.
	 */
	public static function clean_link( string $link ): string {
		if ( ! mb_check_encoding( $link, 'UTF-8' ) ) {
			throw new \InvalidArgumentException( 'The link is not valid UTF-8 text.' );
		}
		// A copied address often ends in a no-break or zero-width space, which is no part of it.
		$link = (string) preg_replace( '/^(?:' . Text::WHITESPACE_CLASS . '|[\x{200B}\x{FEFF}])+|(?:' . Text::WHITESPACE_CLASS . '|[\x{200B}\x{FEFF}])+$/u', '', $link );
		if ( '' === $link ) {
			return '';
		}
		// An address copied in its readable form, such as https://example.com/yazı, is valid once
		// encoded. A host outside ASCII still fails below: it would need its punycode form.
		$encoded = (string) preg_replace_callback( '/[^\x00-\x7F]+/', static fn( array $bytes ): string => rawurlencode( $bytes[0] ), $link );
		$clean   = esc_url_raw( $encoded, array( 'http', 'https' ) );
		if ( '' === $clean || strlen( $clean ) > self::MAX_LINK_LENGTH || false === filter_var( $clean, FILTER_VALIDATE_URL ) ) {
			throw new \InvalidArgumentException( 'The link is not an http or https address.' );
		}

		return $clean;
	}

	/**
	 * Stores the link to evidence elsewhere; an empty link removes it.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $link    An http or https address.
	 * @return string The link as stored.
	 * @throws \InvalidArgumentException When the link is not an http or https address of at most
	 *                                   MAX_LINK_LENGTH characters.
	 */
	public static function save_link( int $post_id, string $link ): string {
		$clean = self::clean_link( $link );
		if ( '' === $clean ) {
			delete_post_meta( $post_id, self::LINK_META_KEY );
		} else {
			update_post_meta( $post_id, self::LINK_META_KEY, wp_slash( $clean ) );
		}

		return $clean;
	}

	/**
	 * A note as it is stored, without storing it: line endings become line feeds, control
	 * characters other than tabs and line feeds are removed, and the ends are trimmed.
	 *
	 * @param string $note The note.
	 * @throws \InvalidArgumentException When the note is not valid UTF-8 text.
	 * @throws \LengthException When the note is longer than MAX_LENGTH characters.
	 */
	public static function clean( string $note ): string {
		if ( ! mb_check_encoding( $note, 'UTF-8' ) ) {
			throw new \InvalidArgumentException( 'The note is not valid UTF-8 text.' );
		}
		$note = trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) preg_replace( '/\r\n?/', "\n", $note ) ) );
		if ( mb_strlen( $note, 'UTF-8' ) > self::MAX_LENGTH ) {
			throw new \LengthException( 'The note is longer than ' . (int) self::MAX_LENGTH . ' characters.' );
		}

		return $note;
	}

	/**
	 * Stores a note as plain text; an empty note removes it.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $note    The note, cleaned as clean() does.
	 * @return string The note as stored.
	 * @throws \InvalidArgumentException When the note is not valid UTF-8 text.
	 * @throws \LengthException When the note is longer than MAX_LENGTH characters.
	 */
	public static function save( int $post_id, string $note ): string {
		$note = self::clean( $note );
		if ( '' === $note ) {
			delete_post_meta( $post_id, self::META_KEY );
		} else {
			update_post_meta( $post_id, self::META_KEY, wp_slash( $note ) );
		}

		return $note;
	}
}
