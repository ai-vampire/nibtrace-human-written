<?php
/**
 * Whether the people whose writing the reader badge sums up were told that readers see it.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Badge;

use Nibtrace\Recording\Store;
use Nibtrace\Settings\Preferences;

defined( 'ABSPATH' ) || exit;

/**
 * The badge shows only on posts whose writers accepted version 2 of the recording notice, which
 * says that readers can see a summary under the posts (decisions W24 and W28). The post's author
 * is always asked; by default everyone else who wrote in the post is asked too, and the site
 * owner can choose to ask the author only.
 */
final class BadgeConsent {

	/**
	 * Constructor.
	 *
	 * @param BadgeSettings $settings    Badge settings, for whom to ask.
	 * @param Preferences   $preferences Per-user preferences, for the notices they accepted.
	 * @param Store         $store       Database access of the records, for who wrote in a post.
	 */
	public function __construct(
		private readonly BadgeSettings $settings,
		private readonly Preferences $preferences,
		private readonly Store $store
	) {
	}

	/**
	 * Whether the badge may show on a post as far as the notice goes.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function allows( \WP_Post $post ): bool {
		return $this->author_informed( $post ) && false !== $this->others_informed( $post );
	}

	/**
	 * Whether the post's author accepted the notice.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function author_informed( \WP_Post $post ): bool {
		return $this->informed( (int) $post->post_author );
	}

	/**
	 * Whether everyone else who wrote in the post accepted the notice, or null when the site asks
	 * the post's author only.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function others_informed( \WP_Post $post ): ?bool {
		if ( 'author' === $this->settings->get()['notice_from'] ) {
			return null;
		}
		foreach ( $this->store->writers_of_post( $post->ID ) as $user_id ) {
			if ( (int) $post->post_author !== $user_id && ! $this->informed( $user_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a user accepted the notice that says readers can see a summary.
	 *
	 * @param int $user_id User ID.
	 */
	private function informed( int $user_id ): bool {
		return $this->preferences->accepted_notice_version( $user_id, 'recording' ) >= Preferences::RECORDING_NOTICE_WITH_BADGE;
	}
}
