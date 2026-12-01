<?php
/**
 * Deleting a user's part of a record, and the marker each deletion leaves.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Recording;

use Nibtrace\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes a user's sessions of a post (PLAN.md sections 3.4 and 6, decision W15).
 *
 * Each session is its own chain, so removing one user's sessions leaves the others intact, and
 * text that another user's later session already held keeps the origin that session recorded
 * in its own chain. Every deletion leaves a marker on the post with its time and the number of
 * sessions removed, never who removed them, so the evidence can say that part of the record
 * was deleted by its author. Each marker is its own meta value, so two deletions at the same
 * moment cannot overwrite each other's marker.
 */
final class Deletions {

	/**
	 * Post meta key of the deletion markers; each deletion adds one value.
	 */
	public const MARKER_KEY = Plugin::POST_META_PREFIX . 'record_deleted';

	/**
	 * Constructor.
	 *
	 * @param Store $store Database access of the records.
	 */
	public function __construct( private readonly Store $store ) {
	}

	/**
	 * Deletes a user's sessions of a post and leaves a marker when any were deleted.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID.
	 * @param int $now_ms  Server time in milliseconds.
	 * @return int Number of sessions deleted.
	 * @throws StoreError When the sessions cannot be deleted or the marker cannot be stored.
	 */
	public function delete_user_sessions_of_post( int $post_id, int $user_id, int $now_ms ): int {
		$deleted = $this->store->delete_user_sessions_of_post( $post_id, $user_id );
		if ( 0 === $deleted ) {
			return 0;
		}

		/**
		 * Fires after part of a post's record was deleted, so derived data can be dropped. It
		 * fires before the deletion marker is written, so data derived from the deleted sessions,
		 * such as their evidence links, goes even when the marker cannot be stored.
		 *
		 * @param int $post_id Post ID.
		 * @param int $deleted Number of sessions deleted.
		 * @param int $user_id Whose sessions they were; it is never stored with the marker.
		 */
		do_action( 'nibtrace_record_deleted', $post_id, $deleted, $user_id );

		$marker = array(
			'at'       => gmdate( 'Y-m-d\TH:i:s\Z', intdiv( $now_ms, 1000 ) ),
			'sessions' => $deleted,
		);
		if ( false === add_post_meta( $post_id, self::MARKER_KEY, wp_slash( (string) wp_json_encode( $marker ) ) ) ) {
			throw new StoreError( 'The sessions of post ' . (int) $post_id . ' were deleted, but the deletion marker could not be stored.' );
		}

		return $deleted;
	}

	/**
	 * The deletion markers of a post, in the order the deletions happened. A value that cannot
	 * be read is left out.
	 *
	 * @param int $post_id Post ID.
	 * @return list<array{at: string, sessions: int}>
	 */
	public function markers( int $post_id ): array {
		$markers = array();
		$values  = get_post_meta( $post_id, self::MARKER_KEY, false );
		foreach ( is_array( $values ) ? $values : array() as $value ) {
			$data = is_string( $value ) ? json_decode( $value, true ) : null;
			if ( is_array( $data ) && is_string( $data['at'] ?? null ) && is_int( $data['sessions'] ?? null ) && $data['sessions'] > 0 ) {
				$markers[] = array(
					'at'       => $data['at'],
					'sessions' => $data['sessions'],
				);
			}
		}

		return $markers;
	}
}
