<?php
/**
 * The server side of the text check on the evidence page.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Sharing;

use Nibtrace\Projection\Projector;
use Nibtrace\Projection\Text;

defined( 'ABSPATH' ) || exit;

/**
 * Hashes the paragraphs of the judged text, so a client can check in the browser how much of a
 * text they received is in it (PLAN.md section 5, decision E6), without the page holding the
 * text itself.
 *
 * The judged text is the post's saved content as the projector reads it, without excluded
 * blocks; its paragraphs are the lines of the projection's blocks. Both sides bring a
 * paragraph to one normal form (normalise(), mirrored in src/evidence-page/check.ts and kept
 * in step by tests/vectors/text-check.json) and hash it with HMAC-SHA-256 under a salt derived
 * from the link's token hash and a site secret, so no salt is stored and a hash list is of no
 * use for another link. Paragraphs with fewer than MINIMUM countable characters are left out:
 * short phrases could be guessed by anyone holding the link, and they match by chance
 * (decision W20).
 *
 * @phpstan-import-type LinkRow from Links
 * @phpstan-type CheckData array{salt: string, nfc: bool, minimum: int, hashes: list<string>}
 */
final class TextCheck {

	/**
	 * Countable characters a paragraph needs to be checked (decision W20).
	 */
	public const MINIMUM = 30;

	/**
	 * Characters that change on the way to a reader and their common form: WordPress's
	 * wptexturize() and word processors turn quotes, dashes and three dots into typographic
	 * ones, and copied text can carry invisible characters.
	 */
	private const REPLACEMENTS = array(
		"\u{00AD}" => '',
		"\u{200B}" => '',
		"\u{200C}" => '',
		"\u{200D}" => '',
		"\u{2060}" => '',
		"\u{FEFF}" => '',
		"\u{2018}" => "'",
		"\u{2019}" => "'",
		"\u{201A}" => "'",
		"\u{201B}" => "'",
		"\u{2032}" => "'",
		"\u{201C}" => '"',
		"\u{201D}" => '"',
		"\u{201E}" => '"',
		"\u{201F}" => '"',
		"\u{2033}" => '"',
		"\u{2010}" => '-',
		"\u{2011}" => '-',
		"\u{2012}" => '-',
		"\u{2013}" => '-',
		"\u{2014}" => '-',
		"\u{2015}" => '-',
		"\u{2212}" => '-',
		"\u{2026}" => '...',
	);

	/**
	 * Constructor.
	 *
	 * @param Projector $projector PHP projector.
	 */
	public function __construct( private readonly Projector $projector ) {
	}

	/**
	 * What the page gives the browser for a link: the salt, whether paragraphs are NFC
	 * normalised, the minimum length and the paragraph hashes, sorted so their order tells
	 * nothing about the text.
	 *
	 * @param array<mixed> $link Link.
	 * @param \WP_Post     $post Its post.
	 * @return array<string, mixed>
	 * @phpstan-param LinkRow $link
	 * @phpstan-return CheckData
	 */
	public function data( array $link, \WP_Post $post ): array {
		$nfc    = self::nfc_available();
		$salt   = self::salt( $link['token_hash'] );
		$hashes = array();
		foreach ( $this->projector->project( wp_check_invalid_utf8( $post->post_content, true ) ) as $unit ) {
			if ( $unit['excluded'] ) {
				continue;
			}
			foreach ( self::paragraphs( $unit['text'], $nfc ) as $paragraph ) {
				if ( Text::countable_length( $paragraph ) >= self::MINIMUM ) {
					$hashes[ self::hash( $paragraph, $salt ) ] = true;
				}
			}
		}
		$hashes = array_keys( $hashes );
		sort( $hashes, SORT_STRING );

		return array(
			'salt'    => $salt,
			'nfc'     => $nfc,
			'minimum' => self::MINIMUM,
			'hashes'  => $hashes,
		);
	}

	/**
	 * Splits a text into its lines, each in the normal form, empty ones left out.
	 *
	 * @param string $text Text.
	 * @param bool   $nfc  Whether to normalise to NFC.
	 * @return list<string>
	 */
	public static function paragraphs( string $text, bool $nfc ): array {
		$paragraphs = array();
		foreach ( (array) preg_split( '/\r\n|[\r\n\x{2028}\x{2029}]/u', $text ) as $line ) {
			$paragraph = self::normalise( (string) $line, $nfc );
			if ( '' !== $paragraph ) {
				$paragraphs[] = $paragraph;
			}
		}

		return $paragraphs;
	}

	/**
	 * The normal form of a paragraph: NFC when asked, invisible characters removed, typographic
	 * quotes, dashes and three dots made plain, runs of hyphens and of whitespace made one, and
	 * the ends trimmed.
	 *
	 * @param string $text Paragraph, valid UTF-8.
	 * @param bool   $nfc  Whether to normalise to NFC.
	 */
	public static function normalise( string $text, bool $nfc ): string {
		if ( $nfc ) {
			$composed = \Normalizer::normalize( $text, \Normalizer::FORM_C );
			$text     = is_string( $composed ) ? $composed : $text;
		}
		$text = strtr( $text, self::REPLACEMENTS );
		$text = (string) preg_replace( '/-{2,}/', '-', $text );
		$text = (string) preg_replace( '/' . Text::WHITESPACE_CLASS . '+/u', ' ', $text );

		return trim( $text, ' ' );
	}

	/**
	 * The salt of a link: a keyed hash of its token hash, so it is never stored and differs for
	 * every link.
	 *
	 * @param string $token_hash The link's token hash.
	 */
	public static function salt( string $token_hash ): string {
		return hash_hmac( 'sha256', $token_hash, wp_salt( 'auth' ) );
	}

	/**
	 * The hash of a paragraph in the normal form; the browser computes the same with
	 * crypto.subtle, keyed by the salt's characters.
	 *
	 * @param string $paragraph Paragraph in the normal form.
	 * @param string $salt      Salt.
	 */
	public static function hash( string $paragraph, string $salt ): string {
		return hash_hmac( 'sha256', $paragraph, $salt );
	}

	/**
	 * Whether this server can normalise to NFC: PHP's intl extension is optional. The browser
	 * normalises when the server does, so both sides always agree.
	 */
	public static function nfc_available(): bool {
		return class_exists( \Normalizer::class );
	}
}
