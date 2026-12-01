<?php
/**
 * Projects serialised block content into plain-text units (PLAN.md section 3.2, Counting).
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Projection;

defined( 'ABSPATH' ) || exit;

/**
 * Mirror of src/projection/project.ts. Both sides read the same block HTML (the default block
 * parser's innerContent), so they produce identical units; the shared vectors in
 * tests/vectors/projection.json keep them in step.
 *
 * @phpstan-type Unit array{id: string, text: string, excluded: bool}
 */
final class Projector {

	/**
	 * Blocks whose text is reported apart and left out of the typed ratio (decision P7).
	 */
	public const EXCLUDED_BLOCKS = array(
		'core/quote',
		'core/pullquote',
		'core/code',
		'core/preformatted',
		'core/embed',
		'core/html',
		'core/shortcode',
	);

	/**
	 * Elements that start and end a line where a browser lays out text, apart from table cells.
	 */
	private const LINE_ELEMENTS = array( 'ADDRESS', 'ARTICLE', 'ASIDE', 'BLOCKQUOTE', 'CAPTION', 'DD', 'DETAILS', 'DIV', 'DL', 'DT', 'FIELDSET', 'FIGCAPTION', 'FIGURE', 'FOOTER', 'FORM', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'HEADER', 'HR', 'LI', 'MAIN', 'NAV', 'OL', 'P', 'PRE', 'SECTION', 'SUMMARY', 'TABLE', 'TBODY', 'TFOOT', 'THEAD', 'TR', 'UL' );

	/**
	 * Constructor.
	 *
	 * @param bool $reading_lines Whether elements inside a block's HTML end lines and table cells
	 *                            are separated by tabs, as a browser lays out the text a reader
	 *                            copies: a table row, a list item of a list saved before list
	 *                            items were blocks, or a paragraph of a classic block becomes a
	 *                            line of its own. The evidence page reads the text this way; the
	 *                            record never does, because the editor's projection does not.
	 */
	public function __construct( private readonly bool $reading_lines = false ) {
	}

	/**
	 * Projects serialised post content into units, in document order.
	 *
	 * @param string $content Serialised block content (post_content), valid UTF-8.
	 * @return list<array{id: string, text: string, excluded: bool}>
	 * @throws \InvalidArgumentException When the content is not valid UTF-8.
	 */
	public function project( string $content ): array {
		if ( ! mb_check_encoding( $content, 'UTF-8' ) ) {
			throw new \InvalidArgumentException( 'The content is not valid UTF-8.' );
		}

		$units = array();
		foreach ( parse_blocks( $content ) as $index => $block ) {
			$this->walk( $block, (string) $index, false, $units );
		}

		return $units;
	}

	/**
	 * Joins units into the projection text, one line feed between units.
	 *
	 * @param list<array{text: string}> $units Units.
	 */
	public static function join( array $units ): string {
		return implode( "\n", array_column( $units, 'text' ) );
	}

	/**
	 * Walks one parsed block. A block's own text is split wherever an inner block sits, so
	 * units follow document order; unit ids are "<dotted index path>#<segment>".
	 *
	 * @param array<mixed>                                          $block             Parsed block.
	 * @param string                                                $path              Dotted index path.
	 * @param bool                                                  $excluded_ancestor Whether an ancestor is excluded.
	 * @param list<array{id: string, text: string, excluded: bool}> $units             Units, appended in place.
	 */
	private function walk( array $block, string $path, bool $excluded_ancestor, array &$units ): void {
		$name     = is_string( $block['blockName'] ?? null ) ? $block['blockName'] : 'core/freeform';
		$excluded = $excluded_ancestor || in_array( $name, self::EXCLUDED_BLOCKS, true );
		$content  = is_array( $block['innerContent'] ?? null ) ? $block['innerContent'] : array();
		$children = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array();
		$buffer   = '';
		$segment  = 0;
		$inner    = 0;

		foreach ( $content as $part ) {
			if ( null === $part ) {
				$this->push_unit( $units, $path, $segment, $buffer, $excluded );
				++$segment;
				$buffer = '';
				$child  = $children[ $inner ] ?? null;
				if ( is_array( $child ) ) {
					$this->walk( $child, $path . '.' . $inner, $excluded, $units );
				}
				++$inner;
				continue;
			}
			if ( is_string( $part ) ) {
				$buffer .= $part;
			}
		}

		$this->push_unit( $units, $path, $segment, $buffer, $excluded );
	}

	/**
	 * Appends a unit when the HTML holds any text.
	 *
	 * @param list<array{id: string, text: string, excluded: bool}> $units    Units, appended in place.
	 * @param string                                                $path     Dotted index path of the block.
	 * @param int                                                   $segment  Segment within the block.
	 * @param string                                                $html     HTML of the segment.
	 * @param bool                                                  $excluded Whether the block is excluded.
	 */
	private function push_unit( array &$units, string $path, int $segment, string $html, bool $excluded ): void {
		$text = Text::normalise( $this->html_to_text( $html ) );
		if ( '' === $text ) {
			return;
		}

		$units[] = array(
			'id'       => $path . '#' . $segment,
			'text'     => $text,
			'excluded' => $excluded,
		);
	}

	/**
	 * Extracts text from an HTML fragment: decoded text nodes, and BR as a line break; when
	 * reading lines, also the line ends of LINE_ELEMENTS and a tab after each table cell.
	 *
	 * The Tag Processor returns the content of SCRIPT, STYLE, TEXTAREA, TITLE, IFRAME, NOEMBED,
	 * NOFRAMES and XMP as part of their tag, never as text; NOSCRIPT is skipped here.
	 *
	 * @param string $html HTML fragment.
	 */
	private function html_to_text( string $html ): string {
		if ( '' === $html ) {
			return '';
		}

		$processor     = new \WP_HTML_Tag_Processor( $html );
		$text          = '';
		$noscript_open = 0;

		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			if ( '#tag' === $type ) {
				$tag = $processor->get_tag();
				if ( 'NOSCRIPT' === $tag ) {
					$noscript_open = max( 0, $noscript_open + ( $processor->is_tag_closer() ? -1 : 1 ) );
				} elseif ( 0 !== $noscript_open ) {
					continue;
				} elseif ( 'BR' === $tag ) {
					// A closing "</br>" is a line break in HTML too.
					$text .= "\n";
				} elseif ( $this->reading_lines && in_array( $tag, self::LINE_ELEMENTS, true ) ) {
					$text .= "\n";
				} elseif ( $this->reading_lines && $processor->is_tag_closer() && ( 'TD' === $tag || 'TH' === $tag ) ) {
					$text .= "\t";
				}
				continue;
			}
			if ( '#text' === $type && 0 === $noscript_open ) {
				$text .= $processor->get_modifiable_text();
			}
		}

		return $text;
	}
}
