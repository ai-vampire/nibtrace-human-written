<?php
/**
 * REST route of a post's record: DELETE /written-by-human/v1/posts/<id>/record.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Recording;

use const WrittenByHuman\REST_NAMESPACE;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a user delete their own sessions of a post (PLAN.md sections 4 and 7, decision W15).
 *
 * Only the user's own sessions go; other contributors' sessions stay. It works whatever the
 * post types the site records now, because a user can always remove what was recorded of them.
 */
final class RecordController {

	/**
	 * Constructor.
	 *
	 * @param Deletions $deletions Deletion of sessions with their markers.
	 * @param Store     $store     Database access, to count the user's sessions.
	 */
	public function __construct(
		private readonly Deletions $deletions,
		private readonly Store $store
	) {
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			REST_NAMESPACE,
			'/posts/(?P<id>\d+)/record',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'can_delete' ),
					'args'                => array(
						'id' => array(
							'description' => __( 'The post.', 'written-by-human' ),
							'type'        => 'integer',
							'minimum'     => 1,
						),
					),
				),
				'schema' => array( $this, 'get_schema' ),
			)
		);
	}

	/**
	 * Allows users who can edit the post; what they delete is limited to their own sessions.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function can_delete( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'rest_not_logged_in', __( 'You need to be logged in to delete your writing record.', 'written-by-human' ), array( 'status' => 401 ) );
		}
		$post = $this->post_of( $request );
		if ( null === $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot delete the writing record of this post.', 'written-by-human' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Deletes the current user's sessions of the post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post    = $this->post_of( $request );
		$user_id = get_current_user_id();
		if ( null === $post || 0 === $this->store->count_user_sessions_of_post( $post->ID, $user_id ) ) {
			return new \WP_Error( 'written_by_human_no_record', __( 'You have no recorded writing on this post.', 'written-by-human' ), array( 'status' => 404 ) );
		}

		try {
			$deleted = $this->deletions->delete_user_sessions_of_post( $post->ID, $user_id, Sessions::now_ms() );
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
			return new \WP_Error( 'written_by_human_storage_failed', __( 'Your writing record could not be deleted. Try again.', 'written-by-human' ), array( 'status' => 500 ) );
		}

		return new \WP_REST_Response( array( 'deleted' => $deleted ), 200 );
	}

	/**
	 * The response schema.
	 *
	 * @return array<string, mixed>
	 */
	public function get_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'written-by-human-record-deletion',
			'type'       => 'object',
			'properties' => array(
				'deleted' => array(
					'description' => __( 'Number of your sessions that were deleted.', 'written-by-human' ),
					'type'        => 'integer',
				),
			),
		);
	}

	/**
	 * The post named in the route.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function post_of( \WP_REST_Request $request ): ?\WP_Post {
		$id = $request->get_url_params()['id'] ?? null;

		return is_numeric( $id ) ? get_post( (int) $id ) : null;
	}
}
