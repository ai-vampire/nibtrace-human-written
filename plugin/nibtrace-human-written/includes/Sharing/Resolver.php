<?php
/**
 * The one place that decides whether an evidence link answers.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Sharing;

use Nibtrace\Recording\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a token into its link and post, or into nothing (PLAN.md section 8).
 *
 * The evidence page and the public routes ask only this, so every way a link can be unavailable
 * gets the same answer: an unknown token, a revoked or expired link, a post that is gone or in
 * the trash (restoring it brings its links back), and a creator whose record of the post from
 * when the link was created is gone. A link whose deletion failed therefore stays unavailable
 * even after its creator records the post again, until the hourly round deletes it. Nothing is
 * written here.
 *
 * @phpstan-import-type LinkRow from Links
 */
final class Resolver {

	/**
	 * Post states whose evidence is never shown.
	 */
	private const HIDDEN_STATES = array( 'trash', 'auto-draft', 'inherit' );

	/**
	 * Constructor.
	 *
	 * @param Links $links Evidence links.
	 * @param Store $store Database access of the records, for the creator's sessions.
	 */
	public function __construct(
		private readonly Links $links,
		private readonly Store $store
	) {
	}

	/**
	 * The link and post of a token while the link is available.
	 *
	 * @param string $token Token from a URL.
	 * @param int    $now   Current time, seconds since the epoch.
	 * @return array{link: array<mixed>, post: \WP_Post}|null
	 * @phpstan-return array{link: LinkRow, post: \WP_Post}|null
	 */
	public function resolve( string $token, int $now ): ?array {
		$link = $this->links->find_by_token( $token );
		if ( null === $link || null !== $link['revoked_at'] ) {
			return null;
		}
		if ( null !== $link['expires_at'] && $link['expires_at'] <= gmdate( 'Y-m-d H:i:s', $now ) ) {
			return null;
		}
		$post = get_post( $link['post_id'] );
		if ( ! $post instanceof \WP_Post || in_array( $post->post_status, self::HIDDEN_STATES, true ) ) {
			return null;
		}
		if ( ! $this->store->has_user_session_of_post_started_by( $post->ID, $link['creator_id'], $link['created_at'] ) ) {
			return null;
		}

		return array(
			'link' => $link,
			'post' => $post,
		);
	}
}
