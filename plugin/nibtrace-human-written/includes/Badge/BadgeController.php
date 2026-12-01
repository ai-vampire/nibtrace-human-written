<?php
/**
 * REST route of a post's reader badge: GET and PUT /nibtrace/v1/posts/<id>/badge.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Badge;

use Nibtrace\Settings\Settings;

use const Nibtrace\REST_NAMESPACE;

defined( 'ABSPATH' ) || exit;

/**
 * Tells the Writing record sidebar whether the site shows the badge on a post and lets users
 * who can edit the post, and its author, hide it there or show it again (decisions W24 and
 * W27).
 */
final class BadgeController {

	/**
	 * Constructor.
	 *
	 * @param Settings      $settings       Site settings, for the recorded content types.
	 * @param BadgeSettings $badge_settings Badge settings.
	 * @param BadgeConsent  $consent        Whether the writers were told that readers see it.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly BadgeSettings $badge_settings,
		private readonly BadgeConsent $consent
	) {
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		$id = array(
			'description' => __( 'The post.', 'nibtrace-human-written' ),
			'type'        => 'integer',
			'minimum'     => 1,
		);
		register_rest_route(
			REST_NAMESPACE,
			'/posts/(?P<id>\d+)/badge',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array( 'id' => $id ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'     => $id,
						'hidden' => array(
							'description'       => __( 'Whether the badge is hidden on the post.', 'nibtrace-human-written' ),
							'type'              => 'boolean',
							'required'          => true,
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
				'schema' => array( $this, 'get_schema' ),
			)
		);
	}

	/**
	 * Allows users who can edit the post, and its author.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function can_edit( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'rest_not_logged_in', __( 'You need to be logged in to change the badge of a post.', 'nibtrace-human-written' ), array( 'status' => 401 ) );
		}
		$post = $this->post_of( $request );
		if ( null === $post || ! PostBadge::can_change( $post ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot change the badge of this post.', 'nibtrace-human-written' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * The badge's state on the post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = $this->recorded_post_of( $request );

		return $post instanceof \WP_Post ? new \WP_REST_Response( $this->state( $post ), 200 ) : $post;
	}

	/**
	 * Hides the badge on the post or shows it again.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = $this->recorded_post_of( $request );
		if ( ! $post instanceof \WP_Post ) {
			return $post;
		}
		PostBadge::set_hidden( $post->ID, true === $request->get_param( 'hidden' ) );

		return new \WP_REST_Response( $this->state( $post ), 200 );
	}

	/**
	 * The response schema.
	 *
	 * @return array<string, mixed>
	 */
	public function get_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'nibtrace-badge',
			'type'       => 'object',
			'properties' => array(
				'enabled'         => array(
					'description' => __( 'Whether the site shows the badge on this content type.', 'nibtrace-human-written' ),
					'type'        => 'boolean',
				),
				'hidden'          => array(
					'description' => __( 'Whether the badge is hidden on the post.', 'nibtrace-human-written' ),
					'type'        => 'boolean',
				),
				'author_informed' => array(
					'description' => __( 'Whether the post\'s author accepted a recording notice that says readers can see a summary.', 'nibtrace-human-written' ),
					'type'        => 'boolean',
				),
				'others_informed' => array(
					'description' => __( 'Whether everyone else who wrote in the post accepted that notice; null when the site asks the post\'s author only.', 'nibtrace-human-written' ),
					'type'        => array( 'boolean', 'null' ),
				),
			),
		);
	}

	/**
	 * The badge's state on a post.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{enabled: bool, hidden: bool, author_informed: bool, others_informed: bool|null}
	 */
	private function state( \WP_Post $post ): array {
		return array(
			'enabled'         => $this->badge_settings->get()['enabled'] && in_array( $post->post_type, $this->badge_settings->post_types(), true ),
			'hidden'          => PostBadge::is_hidden( $post->ID ),
			'author_informed' => $this->consent->author_informed( $post ),
			'others_informed' => $this->consent->others_informed( $post ),
		);
	}

	/**
	 * The post named in the route when its content type is recorded.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function recorded_post_of( \WP_REST_Request $request ): \WP_Post|\WP_Error {
		$post = $this->post_of( $request );
		if ( null === $post || ! in_array( $post->post_type, $this->settings->recorded_post_types(), true ) ) {
			return new \WP_Error( 'nibtrace_not_recorded', __( 'Writing is not recorded for this post.', 'nibtrace-human-written' ), array( 'status' => 404 ) );
		}

		return $post;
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
