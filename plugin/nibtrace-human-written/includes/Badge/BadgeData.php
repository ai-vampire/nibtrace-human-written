<?php
/**
 * What the reader badge says about a post, or that it says nothing.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Badge;

use Nibtrace\Evidence\Criteria;
use Nibtrace\Evidence\Facts;
use Nibtrace\Evidence\FactsText;
use Nibtrace\Evidence\Tiers;
use Nibtrace\Recording\Deletions;
use Nibtrace\Recording\Integrity;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether a post shows the badge and what it shows (PLAN.md sections 2 and 2.1;
 * decisions V5, W24, W25 and W28). It reads only what is stored: the badge settings, the post's
 * switch, its writers' notices, the cached facts and the integrity checks. Nothing is computed
 * from the record and nothing is written, so a public page cannot start heavy work.
 *
 * The badge shows nothing when the site does not show it on the post's content type, the post
 * needs a password, the badge is hidden on the post, the facts are not ready for the saved text,
 * no session changed the text, the writers the site asks have not accepted the notice that says
 * readers can see a summary, or an integrity check failed. Developers can hide it on more posts
 * with the `nibtrace_badge_visible` filter and change what it lists with
 * `nibtrace_badge_view`; neither can show it where the rules above hide it.
 *
 * @phpstan-import-type BadgeSettingsData from BadgeSettings
 * @phpstan-import-type FactsData from Facts
 * @phpstan-type Row array{term: string, value: string}
 * @phpstan-type BadgeView array{label: string, tier: string, rows: list<Row>, notes: list<string>}
 */
final class BadgeData {

	/**
	 * Constructor.
	 *
	 * @param BadgeSettings $settings  Badge settings.
	 * @param Facts         $facts     Facts of saved content, read from their cache.
	 * @param Integrity     $integrity Integrity checks of the records.
	 * @param Deletions     $deletions Deletion markers of the records.
	 * @param BadgeConsent  $consent   Whether the writers were told that readers see the badge.
	 */
	public function __construct(
		private readonly BadgeSettings $settings,
		private readonly Facts $facts,
		private readonly Integrity $integrity,
		private readonly Deletions $deletions,
		private readonly BadgeConsent $consent
	) {
	}

	/**
	 * What the badge shows on a post, or null when it shows nothing there.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, mixed>|null
	 * @phpstan-return BadgeView|null
	 */
	public function of_post( \WP_Post $post ): ?array {
		$settings = $this->settings->get();
		if ( ! $settings['enabled'] || ! in_array( $post->post_type, $this->settings->post_types(), true ) ) {
			return null;
		}
		if ( post_password_required( $post ) || PostBadge::is_hidden( $post->ID ) ) {
			return null;
		}
		$facts = $this->facts->cached( $post );
		if ( null === $facts || $facts['changed_sessions'] < 1 ) {
			return null;
		}
		if ( ! $this->consent->allows( $post ) || array() !== $this->integrity->of_post( $post->ID )['failing'] ) {
			return null;
		}

		/**
		 * Filters whether the reader badge shows on a post that may show it. Returning false
		 * hides it; nothing here can show it where the plugin's rules hide it.
		 *
		 * @param bool     $visible Whether the badge shows.
		 * @param \WP_Post $post    Post.
		 */
		if ( true !== apply_filters( 'nibtrace_badge_visible', true, $post ) ) {
			return null;
		}

		$view = $this->view( $post, $facts, $settings );

		/**
		 * Filters what the reader badge shows on a post: its label, the tier sentence (empty
		 * for none), the facts as terms with values, and the notes. Values are plain text, which
		 * the badge escapes. A value of another shape is ignored.
		 *
		 * @param array    $view What the badge shows.
		 * @param \WP_Post $post Post.
		 */
		$filtered = self::valid( apply_filters( 'nibtrace_badge_view', $view, $post ) );
		if ( null === $filtered ) {
			_doing_it_wrong( 'nibtrace_badge_view', esc_html__( 'The filter must return an array with a label, a tier, rows of terms and values, and notes, all plain text.', 'nibtrace-human-written' ), '0.5.0' );
			return $view;
		}

		return $filtered;
	}

	/**
	 * What the badge shows, from the facts and the settings.
	 *
	 * @param \WP_Post     $post     Post.
	 * @param array<mixed> $facts    Cached facts of its saved text.
	 * @param array<mixed> $settings Badge settings.
	 * @return array<string, mixed>
	 * @phpstan-param FactsData $facts
	 * @phpstan-param BadgeSettingsData $settings
	 * @phpstan-return BadgeView
	 */
	private function view( \WP_Post $post, array $facts, array $settings ): array {
		$items    = $settings['items'];
		$counts   = $facts['counts'];
		$whole    = $counts['typed'] + $counts['pasted'] + $counts['unattributed'] + $counts['unrecorded'];
		$labels   = FactsText::labels();
		$criteria = Criteria::current();
		$tier     = Tiers::judge( $counts, $facts['changed_sessions'], $criteria, null );

		$rows = array();
		foreach ( array( 'typed', 'pasted', 'unattributed', 'unrecorded' ) as $origin ) {
			if ( in_array( $origin, $items, true ) ) {
				$rows[] = self::row( $labels[ $origin ], FactsText::share( $counts[ $origin ], $whole ) );
			}
		}
		if ( in_array( 'excluded', $items, true ) && $facts['excluded'] > 0 ) {
			$rows[] = self::row( $labels['excluded'], FactsText::characters( $facts['excluded'] ) );
		}
		if ( in_array( 'time', $items, true ) ) {
			$rows[] = self::row( $labels['time'], FactsText::duration( $facts['active_ms'] ) );
		}
		if ( in_array( 'sessions', $items, true ) ) {
			$rows[] = self::row( $labels['sessions'], number_format_i18n( $facts['sessions'] ) );
		}

		$notes = array();
		if ( in_array( 'contributors', $items, true ) && $facts['contributors'] > 1 ) {
			$notes[] = __( 'Several people wrote this post.', 'nibtrace-human-written' );
		}
		if ( in_array( 'deletions', $items, true ) && array() !== $this->deletions->markers( $post->ID ) ) {
			$notes[] = __( 'Part of the record was deleted by its author.', 'nibtrace-human-written' );
		}

		$label = $settings['label'];
		if ( '' === $label ) {
			$label = null === $tier ? __( 'Writing record', 'nibtrace-human-written' ) : Tiers::label( $tier );
		}

		return array(
			'label' => $label,
			// Until criteria exist there is no tier to name, and the badge says nothing about it.
			'tier'  => null !== $tier && in_array( 'tier', $items, true ) ? FactsText::tier( $tier, $criteria, $facts['changed_sessions'] ) : '',
			'rows'  => $rows,
			'notes' => $notes,
		);
	}

	/**
	 * A filtered view when it has the expected shape, or null.
	 *
	 * @param mixed $view Filtered value.
	 * @return array<string, mixed>|null
	 * @phpstan-return BadgeView|null
	 */
	private static function valid( mixed $view ): ?array {
		if ( ! is_array( $view ) || ! is_string( $view['label'] ?? null ) || '' === $view['label'] || ! is_string( $view['tier'] ?? null ) || ! is_array( $view['rows'] ?? null ) || ! is_array( $view['notes'] ?? null ) ) {
			return null;
		}
		$rows = array();
		foreach ( $view['rows'] as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['term'] ?? null ) || ! is_string( $row['value'] ?? null ) ) {
				return null;
			}
			$rows[] = self::row( $row['term'], $row['value'] );
		}
		$notes = array();
		foreach ( $view['notes'] as $note ) {
			if ( ! is_string( $note ) ) {
				return null;
			}
			$notes[] = $note;
		}

		return array(
			'label' => $view['label'],
			'tier'  => $view['tier'],
			'rows'  => $rows,
			'notes' => $notes,
		);
	}

	/**
	 * One term and value.
	 *
	 * @param string $term  Term.
	 * @param string $value Value.
	 * @return array{term: string, value: string}
	 */
	private static function row( string $term, string $value ): array {
		return array(
			'term'  => $term,
			'value' => $value,
		);
	}
}
