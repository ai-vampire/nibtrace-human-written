<?php
/**
 * REST route of a post's author note: PUT /nibtrace/v1/posts/<id>/note.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Evidence;

use Nibtrace\Settings\Settings;

use const Nibtrace\REST_NAMESPACE;

defined( 'ABSPATH' ) || exit;

/**
 * Lets users who can edit a post write its author note (PLAN.md section 8, decision W15).
 */
final class NoteController {

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Site settings, for the recorded post types.
	 */
	public function __construct( private readonly Settings $settings ) {
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			REST_NAMESPACE,
			'/posts/(?P<id>\d+)/note',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'can_edit' ),
					'args'                => array(
						'id'   => array(
							'description' => __( 'The post.', 'nibtrace-human-written' ),
							'type'        => 'integer',
							'minimum'     => 1,
						),
						'note' => array(
							'description'       => __( 'The note, plain text; an empty note removes it.', 'nibtrace-human-written' ),
							'type'              => 'string',
							'maxLength'         => AuthorNote::MAX_LENGTH,
							'required'          => true,
							'validate_callback' => 'rest_validate_request_arg',
						),
						'link' => array(
							'description'       => __( 'A link to evidence elsewhere, an http or https address; an empty link removes it, and leaving it out keeps it.', 'nibtrace-human-written' ),
							'type'              => 'string',
							'maxLength'         => AuthorNote::MAX_LINK_LENGTH,
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
				'schema' => array( $this, 'get_schema' ),
			)
		);
	}

	/**
	 * Allows users who can edit the post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function can_edit( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'rest_not_logged_in', __( 'You need to be logged in to write the note of a post.', 'nibtrace-human-written' ), array( 'status' => 401 ) );
		}
		$post = $this->post_of( $request );
		if ( null === $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot write the note of this post.', 'nibtrace-human-written' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Stores the note.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = $this->post_of( $request );
		$note = $request->get_param( 'note' );
		$link = $request->get_param( 'link' );
		if ( null === $post || ! in_array( $post->post_type, $this->settings->recorded_post_types(), true ) ) {
			return new \WP_Error( 'nibtrace_not_recorded', __( 'Writing is not recorded for this post.', 'nibtrace-human-written' ), array( 'status' => 404 ) );
		}
		if ( ! is_string( $note ) || ( null !== $link && ! is_string( $link ) ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'The note must be text.', 'nibtrace-human-written' ), array( 'status' => 400 ) );
		}

		// Both are checked before either is stored, so a refused request changes nothing.
		try {
			$note = AuthorNote::clean( $note );
		} catch ( \LengthException $error ) {
			return new \WP_Error( 'rest_invalid_param', __( 'The note is too long.', 'nibtrace-human-written' ), array( 'status' => 400 ) );
		} catch ( \InvalidArgumentException $error ) {
			return new \WP_Error( 'rest_invalid_param', __( 'The note must be valid UTF-8 text.', 'nibtrace-human-written' ), array( 'status' => 400 ) );
		}
		if ( is_string( $link ) ) {
			try {
				$link = AuthorNote::clean_link( $link );
			} catch ( \InvalidArgumentException $error ) {
				return new \WP_Error( 'nibtrace_invalid_link', __( 'The link must be a web address that starts with http:// or https://.', 'nibtrace-human-written' ), array( 'status' => 400 ) );
			}
			AuthorNote::save_link( $post->ID, $link );
		}
		$stored = AuthorNote::save( $post->ID, $note );

		return new \WP_REST_Response(
			array(
				'note' => $stored,
				'link' => AuthorNote::link_of( $post->ID ),
			),
			200
		);
	}

	/**
	 * The response schema.
	 *
	 * @return array<string, mixed>
	 */
	public function get_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'nibtrace-note',
			'type'       => 'object',
			'properties' => array(
				'note' => array(
					'description' => __( 'The note as stored: plain text, empty when there is none.', 'nibtrace-human-written' ),
					'type'        => 'string',
				),
				'link' => array(
					'description' => __( 'The link to evidence elsewhere as stored, empty when there is none.', 'nibtrace-human-written' ),
					'type'        => 'string',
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
