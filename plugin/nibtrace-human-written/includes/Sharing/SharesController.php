<?php
/**
 * REST routes of evidence links: /posts/<id>/shares and /shares/<id>.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Sharing;

use Nibtrace\Recording\Store;
use Nibtrace\Recording\StoreError;

use const Nibtrace\REST_NAMESPACE;

defined( 'ABSPATH' ) || exit;

/**
 * Creates, lists and revokes evidence links (PLAN.md section 7, decisions E2, E7 and V6).
 *
 * A link is created by someone who recorded writing in the post and can edit it, and covers
 * that person's sessions only. Its token is in the answer to the creation and nowhere else.
 * Users who can edit the post see and revoke all its links; a creator who no longer can sees
 * and revokes their own.
 *
 * @phpstan-import-type LinkRow from Links
 */
final class SharesController {

	/**
	 * Expiry choices, in days; no value means the link does not expire.
	 */
	public const EXPIRY_DAYS = array( 7, 30, 90 );

	/**
	 * Constructor.
	 *
	 * @param Links $links Evidence links.
	 * @param Store $store Database access of the records, for the user's own sessions.
	 */
	public function __construct(
		private readonly Links $links,
		private readonly Store $store
	) {
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$post_id = array(
			'description' => __( 'The post.', 'nibtrace-human-written' ),
			'type'        => 'integer',
			'minimum'     => 1,
		);
		register_rest_route(
			REST_NAMESPACE,
			'/posts/(?P<id>\d+)/shares',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'can_list' ),
					'args'                => array( 'id' => $post_id ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'can_create' ),
					'args'                => array(
						'id'              => $post_id,
						'expires_in_days' => array(
							'description' => __( 'Days until the link stops working; leave it out for a link that does not expire.', 'nibtrace-human-written' ),
							'type'        => 'integer',
							'enum'        => self::EXPIRY_DAYS,
						),
						'replay'          => array(
							'description' => __( 'Whether the link includes the replay of the writing.', 'nibtrace-human-written' ),
							'type'        => 'boolean',
							'default'     => false,
						),
					),
				),
				'schema' => array( $this, 'get_schema' ),
			)
		);
		register_rest_route(
			REST_NAMESPACE,
			'/shares/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'can_revoke' ),
					'args'                => array(
						'id' => array(
							'description' => __( 'The link.', 'nibtrace-human-written' ),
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
	 * Allows users who can edit the post, and creators of its links.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function can_list( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return self::not_logged_in();
		}
		$post = $this->post_of( $request );
		if ( null === $post || ( ! current_user_can( 'edit_post', $post->ID ) && array() === $this->own_links( $post->ID ) ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot see the evidence links of this post.', 'nibtrace-human-written' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Allows users who can edit the post and have recorded writing in it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function can_create( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return self::not_logged_in();
		}
		$post = $this->post_of( $request );
		if ( null === $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot share the evidence of this post.', 'nibtrace-human-written' ), array( 'status' => 403 ) );
		}
		if ( 0 === $this->store->count_user_sessions_of_post( $post->ID, get_current_user_id() ) ) {
			return new \WP_Error( 'nibtrace_no_record', __( 'Only someone who recorded writing in this post can share its evidence.', 'nibtrace-human-written' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Allows the link's creator and users who can edit its post. An unknown link gets the same
	 * answer as one the user may not revoke, so the answers tell nothing about other people's
	 * links.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function can_revoke( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return self::not_logged_in();
		}
		$link = $this->link_of( $request );
		if ( null === $link || ( get_current_user_id() !== $link['creator_id'] && ! current_user_can( 'edit_post', $link['post_id'] ) ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot revoke this evidence link.', 'nibtrace-human-written' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Lists the post's links the user may see, newest first.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = $this->post_of( $request );
		if ( null === $post ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot see the evidence links of this post.', 'nibtrace-human-written' ), array( 'status' => 403 ) );
		}
		$links = current_user_can( 'edit_post', $post->ID ) ? $this->links->of_post( $post->ID ) : $this->own_links( $post->ID );
		$now   = time();

		return new \WP_REST_Response( array_map( fn( array $link ): array => $this->item( $link, $now ), $links ), 200 );
	}

	/**
	 * Creates a link; the answer holds its address, which is never shown again.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = $this->post_of( $request );
		if ( null === $post ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot share the evidence of this post.', 'nibtrace-human-written' ), array( 'status' => 403 ) );
		}
		$days = $request->get_param( 'expires_in_days' );
		$now  = time();
		try {
			$created = $this->links->create( $post->ID, get_current_user_id(), is_numeric( $days ) ? (int) $days : null, true === $request->get_param( 'replay' ), $now );
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
			return new \WP_Error( 'nibtrace_storage_failed', __( 'The evidence link could not be created. Try again.', 'nibtrace-human-written' ), array( 'status' => 500 ) );
		}

		return new \WP_REST_Response( $this->item( $created['link'], $now ) + array( 'url' => Links::url( $created['token'] ) ), 201 );
	}

	/**
	 * Revokes a link; revoking it again changes nothing.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$link = $this->link_of( $request );
		if ( null === $link ) {
			return new \WP_Error( 'nibtrace_no_link', __( 'There is no such evidence link.', 'nibtrace-human-written' ), array( 'status' => 404 ) );
		}
		$now = time();
		try {
			$this->links->revoke( $link['id'], $now );
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
			return new \WP_Error( 'nibtrace_storage_failed', __( 'The evidence link could not be revoked. Try again.', 'nibtrace-human-written' ), array( 'status' => 500 ) );
		}
		$revoked = $this->links->find( $link['id'] ) ?? $link;

		return new \WP_REST_Response( $this->item( $revoked, $now ), 200 );
	}

	/**
	 * The response schema of one link.
	 *
	 * @return array<string, mixed>
	 */
	public function get_schema(): array {
		$time = array(
			'type'   => array( 'string', 'null' ),
			'format' => 'date-time',
		);

		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'nibtrace-evidence-link',
			'type'       => 'object',
			'properties' => array(
				'id'             => array(
					'description' => __( 'The link.', 'nibtrace-human-written' ),
					'type'        => 'integer',
				),
				'post'           => array(
					'description' => __( 'The post whose evidence the link shows.', 'nibtrace-human-written' ),
					'type'        => 'integer',
				),
				'creator'        => array(
					'description' => __( 'Who created the link; it covers their sessions only.', 'nibtrace-human-written' ),
					'type'        => 'object',
					'properties'  => array(
						'id'   => array( 'type' => 'integer' ),
						'name' => array( 'type' => 'string' ),
					),
				),
				'own'            => array(
					'description' => __( 'Whether the current user created the link.', 'nibtrace-human-written' ),
					'type'        => 'boolean',
				),
				'created_at'     => array( 'description' => __( 'When the link was created, UTC.', 'nibtrace-human-written' ) ) + $time,
				'expires_at'     => array( 'description' => __( 'When the link stops working, UTC; null when it does not expire.', 'nibtrace-human-written' ) ) + $time,
				'revoked_at'     => array( 'description' => __( 'When the link was revoked, UTC.', 'nibtrace-human-written' ) ) + $time,
				'last_opened_at' => array( 'description' => __( 'When the link was last opened, UTC, to the hour.', 'nibtrace-human-written' ) ) + $time,
				'replay'         => array(
					'description' => __( 'Whether the link includes the replay of the writing.', 'nibtrace-human-written' ),
					'type'        => 'boolean',
				),
				'state'          => array(
					'description' => __( 'Whether the link works: active, expired or revoked.', 'nibtrace-human-written' ),
					'type'        => 'string',
					'enum'        => array( 'active', 'expired', 'revoked' ),
				),
				'url'            => array(
					'description' => __( 'The address of the evidence page; only in the answer that creates the link.', 'nibtrace-human-written' ),
					'type'        => 'string',
					'format'      => 'uri',
				),
			),
		);
	}

	/**
	 * A link as the routes give it.
	 *
	 * @param array<mixed> $link Link.
	 * @param int          $now  Current time, seconds since the epoch.
	 * @return array<string, mixed>
	 * @phpstan-param LinkRow $link
	 */
	private function item( array $link, int $now ): array {
		$creator = get_userdata( $link['creator_id'] );
		if ( null !== $link['revoked_at'] ) {
			$state = 'revoked';
		} elseif ( null !== $link['expires_at'] && $link['expires_at'] <= gmdate( 'Y-m-d H:i:s', $now ) ) {
			$state = 'expired';
		} else {
			$state = 'active';
		}

		return array(
			'id'             => $link['id'],
			'post'           => $link['post_id'],
			'creator'        => array(
				'id'   => $link['creator_id'],
				'name' => $creator instanceof \WP_User ? $creator->display_name : '',
			),
			'own'            => get_current_user_id() === $link['creator_id'],
			'created_at'     => self::iso( $link['created_at'] ),
			'expires_at'     => null === $link['expires_at'] ? null : self::iso( $link['expires_at'] ),
			'revoked_at'     => null === $link['revoked_at'] ? null : self::iso( $link['revoked_at'] ),
			'last_opened_at' => null === $link['last_opened_at'] ? null : self::iso( $link['last_opened_at'] ),
			'replay'         => $link['replay'],
			'state'          => $state,
		);
	}

	/**
	 * The current user's links of a post.
	 *
	 * @param int $post_id Post ID.
	 * @return list<array<mixed>>
	 * @phpstan-return list<LinkRow>
	 */
	private function own_links( int $post_id ): array {
		$user_id = get_current_user_id();

		return array_values( array_filter( $this->links->of_post( $post_id ), static fn( array $link ): bool => $user_id === $link['creator_id'] ) );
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

	/**
	 * The link named in the route.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return array<mixed>|null
	 * @phpstan-return LinkRow|null
	 */
	private function link_of( \WP_REST_Request $request ): ?array {
		$id = $request->get_url_params()['id'] ?? null;

		return is_numeric( $id ) ? $this->links->find( (int) $id ) : null;
	}

	/**
	 * A database time in ISO 8601, UTC.
	 *
	 * @param string $time UTC time, "Y-m-d H:i:s".
	 */
	private static function iso( string $time ): string {
		return str_replace( ' ', 'T', $time ) . 'Z';
	}

	/**
	 * The answer for a request without a logged-in user.
	 */
	private static function not_logged_in(): \WP_Error {
		return new \WP_Error( 'rest_not_logged_in', __( 'You need to be logged in to manage evidence links.', 'nibtrace-human-written' ), array( 'status' => 401 ) );
	}
}
