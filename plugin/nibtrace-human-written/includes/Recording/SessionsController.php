<?php
/**
 * REST routes of a writing session: start, batches, close (PLAN.md section 7).
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Recording;

use Nibtrace\Settings\Preferences;
use Nibtrace\Settings\Settings;

use const Nibtrace\REST_NAMESPACE;

defined( 'ABSPATH' ) || exit;

/**
 * POST /sessions, POST /sessions/<id>/batches and POST /sessions/<id>/close.
 *
 * @phpstan-import-type SessionRow from Store
 */
final class SessionsController {

	/**
	 * Constructor.
	 *
	 * @param Sessions    $sessions    Session service.
	 * @param Store       $store       Database access, to read sessions for permission checks.
	 * @param Preferences $preferences Per-user preferences.
	 * @param Settings    $settings    Site settings.
	 */
	public function __construct(
		private readonly Sessions $sessions,
		private readonly Store $store,
		private readonly Preferences $preferences,
		private readonly Settings $settings
	) {
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			REST_NAMESPACE,
			'/sessions',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'start' ),
				'permission_callback' => array( $this, 'can_start' ),
				'args'                => array(
					'post'    => array(
						'description'       => __( 'The post being written.', 'nibtrace-human-written' ),
						'type'              => 'integer',
						'minimum'           => 1,
						'required'          => true,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'rest_sanitize_request_arg',
					),
					'content' => array(
						'description'       => __( 'The content the editor loaded, as serialised blocks.', 'nibtrace-human-written' ),
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);

		register_rest_route(
			REST_NAMESPACE,
			'/sessions/(?P<id>\d+)/batches',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'append' ),
				'permission_callback' => array( $this, 'owns_session' ),
				'args'                => array(),
			)
		);

		register_rest_route(
			REST_NAMESPACE,
			'/sessions/(?P<id>\d+)/close',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'close' ),
				'permission_callback' => array( $this, 'owns_session' ),
				'args'                => array(
					'last_seq'   => array(
						'description'       => __( 'The last sequence number the browser sent.', 'nibtrace-human-written' ),
						'type'              => 'integer',
						'minimum'           => 0,
						'required'          => true,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'rest_sanitize_request_arg',
					),
					'final_hash' => array(
						'description'       => __( 'SHA-256 of the browser\'s final projection, a cross-check.', 'nibtrace-human-written' ),
						'type'              => 'string',
						'pattern'           => '^[0-9a-f]{64}$',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
	}

	/**
	 * Allows a start for a user who can edit the post, on a recorded post type, with recording on.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function can_start( \WP_REST_Request $request ): bool|\WP_Error {
		$post_id = $request->get_param( 'post' );
		$post    = is_int( $post_id ) ? get_post( $post_id ) : null;
		if ( ! is_user_logged_in() || null === $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot record writing on this post.', 'nibtrace-human-written' ), array( 'status' => rest_authorization_required_code() ) );
		}
		if ( ! in_array( $post->post_type, $this->settings->recorded_post_types(), true ) ) {
			return new \WP_Error( 'nibtrace_not_recorded', __( 'Writing is not recorded for this content type.', 'nibtrace-human-written' ), array( 'status' => 403 ) );
		}
		if ( ! $this->preferences->effective( $this->preferences->get( get_current_user_id() ) )['recording'] ) {
			return new \WP_Error( 'nibtrace_recording_off', __( 'Recording is off. Turn it on in the Writing record panel first.', 'nibtrace-human-written' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Starts a session.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function start( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$content = $request->get_param( 'content' );
		$post_id = $request->get_param( 'post' );
		if ( ! is_string( $content ) || ! is_int( $post_id ) || ! mb_check_encoding( $content, 'UTF-8' ) ) {
			return new \WP_Error( 'nibtrace_content_invalid', __( 'The content is not valid UTF-8 text.', 'nibtrace-human-written' ), array( 'status' => 400 ) );
		}

		$user_id = get_current_user_id();
		$notice  = $this->preferences->get( $user_id )['notices']['recording'];

		try {
			$started = $this->sessions->start( $post_id, $user_id, $content, null === $notice ? 0 : $notice['version'], Sessions::now_ms() );
		} catch ( StoreError $error ) {
			return $this->storage_error( $error );
		}
		if ( $started instanceof \WP_Error ) {
			return $started;
		}

		return new \WP_REST_Response( $started, 201 );
	}

	/**
	 * Appends a batch; the raw request body is what is stored and hashed.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function append( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$session = $this->session_of( $request );
		if ( null === $session ) {
			return $this->no_session();
		}

		try {
			$result = $this->sessions->append( $session, $request->get_body(), Sessions::now_ms() );
		} catch ( StoreError $error ) {
			return $this->storage_error( $error );
		}
		if ( $result instanceof \WP_Error ) {
			return $result;
		}

		return new \WP_REST_Response(
			array(
				'seq'  => $result['seq'],
				'hash' => $result['hash'],
			),
			$result['repeated'] ? 200 : 201
		);
	}

	/**
	 * Closes a session.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function close( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$session  = $this->session_of( $request );
		$last_seq = $request->get_param( 'last_seq' );
		$final    = $request->get_param( 'final_hash' );
		if ( null === $session ) {
			return $this->no_session();
		}
		if ( ! is_int( $last_seq ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'The last sequence number is missing.', 'nibtrace-human-written' ), array( 'status' => 400 ) );
		}

		try {
			$closed = $this->sessions->close( $session, $last_seq, is_string( $final ) ? $final : null, Sessions::now_ms() );
		} catch ( StoreError $error ) {
			return $this->storage_error( $error );
		}
		if ( $closed instanceof \WP_Error ) {
			return $closed;
		}

		return new \WP_REST_Response( array( 'closed' => true ), 200 );
	}

	/**
	 * Allows only the user who started the session, while they can still edit its post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function owns_session( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'rest_not_logged_in', __( 'You need to be logged in to record writing.', 'nibtrace-human-written' ), array( 'status' => 401 ) );
		}
		$session = $this->session_of( $request );
		if ( null === $session ) {
			return $this->no_session();
		}
		if ( get_current_user_id() !== $session['user_id'] || ! current_user_can( 'edit_post', $session['post_id'] ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'This writing session belongs to someone else.', 'nibtrace-human-written' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Reads the session named in the route.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return array<mixed>|null
	 * @phpstan-return SessionRow|null
	 */
	private function session_of( \WP_REST_Request $request ): ?array {
		$id = $request->get_url_params()['id'] ?? null;

		return is_numeric( $id ) ? $this->store->session( (int) $id ) : null;
	}

	/**
	 * The answer for an unknown session.
	 */
	private function no_session(): \WP_Error {
		return new \WP_Error( 'nibtrace_no_session', __( 'The writing session does not exist.', 'nibtrace-human-written' ), array( 'status' => 404 ) );
	}

	/**
	 * The answer for a database failure; the browser keeps the batch and retries.
	 *
	 * @param StoreError $error Failure.
	 */
	private function storage_error( StoreError $error ): \WP_Error {
		wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );

		return new \WP_Error( 'nibtrace_storage_failed', __( 'The writing record could not be saved. It stays in your browser and will be sent again.', 'nibtrace-human-written' ), array( 'status' => 500 ) );
	}
}
