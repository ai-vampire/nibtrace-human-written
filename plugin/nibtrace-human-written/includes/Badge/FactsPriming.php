<?php
/**
 * Prepares the facts the reader badge reads, away from readers' requests.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Badge;

use Nibtrace\Evidence\Facts;
use Nibtrace\Recording\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Public pages read the facts from their cache only (decision W25), so the cache is filled
 * elsewhere: by the editor, which asks for the facts after each save, by a background event a
 * few seconds after any save of a post that can show the badge (a quick edit or the REST API
 * changes the text without the editor), and by the hourly round for recent posts whose facts
 * are not ready, such as after the badge is turned on, or are older than their record, such as
 * when a session closed after the last save.
 */
final class FactsPriming {

	/**
	 * WP-Cron hook of the event that prepares one post's facts.
	 */
	public const HOOK = 'nibtrace_prime_facts';

	/**
	 * Seconds between a save and its event, so that a burst of saves makes one event.
	 */
	private const DELAY = 10;

	/**
	 * Recent posts the hourly round looks at.
	 */
	private const RECENT_POSTS = 100;

	/**
	 * Facts the hourly round prepares at most.
	 */
	private const PER_ROUND = 20;

	/**
	 * Constructor.
	 *
	 * @param BadgeSettings $settings Badge settings.
	 * @param Facts         $facts    Facts of saved content.
	 * @param Store         $store    Database access of the records.
	 */
	public function __construct(
		private readonly BadgeSettings $settings,
		private readonly Facts $facts,
		private readonly Store $store
	) {
	}

	/**
	 * Schedules the preparation of a saved post's facts when the post can show the badge
	 * (wp_after_insert_post).
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post.
	 */
	public function schedule( mixed $post_id, mixed $post = null ): void {
		if ( ! is_int( $post_id ) || ! $post instanceof \WP_Post || 'revision' === $post->post_type || ! $this->shows_badges_on( $post->post_type ) ) {
			return;
		}
		$args = array( $post_id );
		if ( false === wp_next_scheduled( self::HOOK, $args ) ) {
			wp_schedule_single_event( time() + self::DELAY, self::HOOK, $args );
		}
	}

	/**
	 * Prepares one post's facts (the event).
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function prime( mixed $post_id ): void {
		$post = is_int( $post_id ) ? get_post( $post_id ) : null;
		if ( $post instanceof \WP_Post && $this->shows_badges_on( $post->post_type ) ) {
			$this->facts->of_post( $post );
		}
	}

	/**
	 * Removes every scheduled preparation of the current site when the plugin is deactivated.
	 */
	public function unschedule_all(): void {
		wp_unschedule_hook( self::HOOK );
	}

	/**
	 * Prepares the facts of recently changed published posts that can show the badge and whose
	 * facts are not ready or are older than their record (the hourly round).
	 */
	public function prime_recent(): void {
		$types = $this->settings->post_types();
		if ( ! $this->settings->get()['enabled'] || array() === $types ) {
			return;
		}
		$ids = get_posts(
			array(
				'post_type'      => $types,
				'post_status'    => 'publish',
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'posts_per_page' => self::RECENT_POSTS,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		$prepared = 0;
		foreach ( $this->store->posts_with_sessions_among( array_map( 'intval', $ids ) ) as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof \WP_Post || $this->is_current( $post ) ) {
				continue;
			}
			$this->facts->of_post( $post );
			if ( ++$prepared >= self::PER_ROUND ) {
				break;
			}
		}
	}

	/**
	 * Whether a post's cached facts describe both its saved text and its record as they are now.
	 *
	 * @param \WP_Post $post Post.
	 */
	private function is_current( \WP_Post $post ): bool {
		$cached = $this->facts->cached( $post );

		return null !== $cached && $this->store->record_fingerprint( $post->ID ) === $cached['record'];
	}

	/**
	 * Whether the site shows the badge on a content type.
	 *
	 * @param string $post_type Content type.
	 */
	private function shows_badges_on( string $post_type ): bool {
		return $this->settings->get()['enabled'] && in_array( $post_type, $this->settings->post_types(), true );
	}
}
