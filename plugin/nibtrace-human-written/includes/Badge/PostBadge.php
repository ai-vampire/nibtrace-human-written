<?php
/**
 * Whether a post's author hid the reader badge on it.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Badge;

use Nibtrace\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Once the site shows the badge, a recorded post shows it unless someone who can edit the post,
 * or its author, hid it there (decisions W24 and W27); the choice is a protected post meta
 * value that stays with the post and goes with the plugin's data.
 */
final class PostBadge {

	/**
	 * Post meta key of the choice; present only when the badge is hidden.
	 */
	public const META_KEY = Plugin::POST_META_PREFIX . 'badge_hidden';

	/**
	 * Whether the current user may hide the badge on a post or show it again: anyone who can
	 * edit the post, and its author, whose role may not let them edit it once it is published.
	 *
	 * @param \WP_Post $post Post.
	 */
	public static function can_change( \WP_Post $post ): bool {
		$user_id = get_current_user_id();

		return 0 !== $user_id && ( current_user_can( 'edit_post', $post->ID ) || (int) $post->post_author === $user_id );
	}

	/**
	 * Tells whether the badge is hidden on a post.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function is_hidden( int $post_id ): bool {
		return '1' === get_post_meta( $post_id, self::META_KEY, true );
	}

	/**
	 * Hides the badge on a post, or shows it again.
	 *
	 * @param int  $post_id Post ID.
	 * @param bool $hidden  Whether to hide it.
	 */
	public static function set_hidden( int $post_id, bool $hidden ): void {
		if ( $hidden ) {
			update_post_meta( $post_id, self::META_KEY, '1' );
		} else {
			delete_post_meta( $post_id, self::META_KEY );
		}
	}
}
