<?php
/**
 * The reader badge's markup.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Badge;

defined( 'ABSPATH' ) || exit;

/**
 * Prints what the badge shows as a native disclosure (decision W25): the label is the summary,
 * which the keyboard and screen readers open without any script, and the panel holds the tier
 * sentence, the facts as a list of terms and values, and the notes. Every value is escaped
 * here; the badge contains no link.
 *
 * @phpstan-import-type BadgeView from BadgeData
 */
final class BadgeMarkup {

	/**
	 * The badge's HTML.
	 *
	 * @param array<string, mixed> $view               What the badge shows.
	 * @param string               $wrapper_attributes Attributes of the outer element, already escaped.
	 * @phpstan-param BadgeView $view
	 */
	public static function render( array $view, string $wrapper_attributes ): string {
		$html  = '<div ' . $wrapper_attributes . '>';
		$html .= '<details class="nibtrace-badge__details">';
		$html .= '<summary class="nibtrace-badge__summary">';
		$html .= '<svg class="nibtrace-badge__mark" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 3 4.5 6v5.6c0 4.4 3.1 8.5 7.5 9.4 4.4-.9 7.5-5 7.5-9.4V6L12 3Zm0 1.6 6 2.4v4.6c0 3.6-2.5 7-6 7.9-3.5-.9-6-4.3-6-7.9V7l6-2.4Zm-1 9.7-2.3-2.3-1.1 1.1 3.4 3.4 5.6-5.6-1.1-1.1-4.5 4.5Z"/></svg>';
		$html .= '<span class="nibtrace-badge__label">' . esc_html( $view['label'] ) . '</span>';
		$html .= '</summary>';
		$html .= '<div class="nibtrace-badge__panel">';
		if ( '' !== $view['tier'] ) {
			$html .= '<p class="nibtrace-badge__tier">' . esc_html( $view['tier'] ) . '</p>';
		}
		if ( array() !== $view['rows'] ) {
			$html .= '<dl class="nibtrace-badge__facts">';
			foreach ( $view['rows'] as $row ) {
				$html .= '<div class="nibtrace-badge__fact"><dt>' . esc_html( $row['term'] ) . '</dt><dd>' . esc_html( $row['value'] ) . '</dd></div>';
			}
			$html .= '</dl>';
		}
		foreach ( $view['notes'] as $note ) {
			$html .= '<p class="nibtrace-badge__note">' . esc_html( $note ) . '</p>';
		}
		$html .= '<p class="nibtrace-badge__about">' . esc_html__( 'From the writing record of this post: how its text came about in the editor.', 'nibtrace-human-written' ) . '</p>';
		$html .= '</div></details></div>';

		return $html;
	}
}
