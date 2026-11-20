<?php
/**
 * REST route for the current user's preferences: GET and PUT /nibtrace/v1/me/preferences.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Settings;

use const Nibtrace\REST_NAMESPACE;

defined( 'ABSPATH' ) || exit;

/**
 * Lets an author read and change their own recording preferences (PLAN.md section 7).
 *
 * @phpstan-import-type PreferencesData from Preferences
 * @phpstan-import-type PreferencesChange from Preferences
 */
final class PreferencesController extends \WP_REST_Controller {

	/**
	 * Constructor.
	 *
	 * @param Preferences $preferences Preference storage.
	 * @param Settings    $settings    Site settings, for the recorded post types.
	 */
	public function __construct(
		private readonly Preferences $preferences,
		private readonly Settings $settings
	) {
		$this->namespace = REST_NAMESPACE;
		$this->rest_base = 'me/preferences';
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			REST_NAMESPACE,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $this->update_args(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Allows logged-in users who can edit at least one recorded post type.
	 *
	 * The capability comes from each post type, so an author of a custom post type with its
	 * own capabilities qualifies even without `edit_posts`.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function get_item_permissions_check( $request ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_not_logged_in',
				__( 'You need to be logged in to manage your writing record preferences.', 'nibtrace-human-written' ),
				array( 'status' => 401 )
			);
		}

		foreach ( $this->settings->recorded_post_types() as $post_type ) {
			$object     = get_post_type_object( $post_type );
			$capability = null === $object ? null : ( $object->cap->edit_posts ?? null );
			if ( is_string( $capability ) && current_user_can( $capability ) ) {
				return true;
			}
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'You cannot edit any content type that is recorded on this site.', 'nibtrace-human-written' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Same rule as reading.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function update_item_permissions_check( $request ): bool|\WP_Error {
		return $this->get_item_permissions_check( $request );
	}

	/**
	 * Returns the current user's preferences.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ): \WP_REST_Response {
		return $this->response( $this->preferences->get( get_current_user_id() ) );
	}

	/**
	 * Applies a change to the current user's preferences.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( $request ): \WP_REST_Response|\WP_Error {
		$change = array();
		foreach ( array( 'recording', 'rhythm' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_bool( $value ) ) {
				$change[ $key ] = $value;
			}
		}
		foreach ( array( 'accept_recording_notice', 'accept_rhythm_notice' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_int( $value ) ) {
				$change[ $key ] = $value;
			}
		}

		$user_id = get_current_user_id();
		$was_on  = $this->preferences->effective( $this->preferences->get( $user_id ) )['recording'];

		/**
		 * The loops above only copy the four known keys with their checked types.
		 *
		 * @var PreferencesChange $change
		 */
		$result = $this->preferences->update( $user_id, $change );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( $was_on && ! $this->preferences->effective( $result )['recording'] ) {
			/**
			 * Fires when a user turns recording off, after the preference is saved. The recording
			 * feature closes the user's open sessions on it (PLAN.md section 4).
			 *
			 * @since 0.1.0
			 *
			 * @param int $user_id The user who turned recording off.
			 */
			do_action( 'nibtrace_recording_turned_off', $user_id );
		}

		return $this->response( $result );
	}

	/**
	 * Returns the JSON schema of the preferences resource.
	 *
	 * @return array<mixed>
	 */
	public function get_item_schema(): array {
		if ( $this->schema ) {
			return $this->add_additional_fields_schema( $this->schema );
		}

		$notice = array(
			'type'       => array( 'object', 'null' ),
			'readonly'   => true,
			'properties' => array(
				'version'     => array( 'type' => 'integer' ),
				'accepted_at' => array(
					'type'   => 'string',
					'format' => 'date-time',
				),
			),
		);

		$this->schema = array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'nibtrace-preferences',
			'type'       => 'object',
			'properties' => array(
				'recording'       => array(
					'description' => __( 'Whether the writing in the editor is recorded. Off until the current recording notice is accepted.', 'nibtrace-human-written' ),
					'type'        => 'boolean',
					'readonly'    => true,
				),
				'rhythm'          => array(
					'description' => __( 'Whether typing rhythm summaries are recorded. Needs recording and its own notice.', 'nibtrace-human-written' ),
					'type'        => 'boolean',
					'readonly'    => true,
				),
				'notices'         => array(
					'description' => __( 'The notice versions the user accepted, with the time of acceptance (UTC).', 'nibtrace-human-written' ),
					'type'        => 'object',
					'readonly'    => true,
					'properties'  => array(
						'recording' => $notice,
						'rhythm'    => $notice,
					),
				),
				'current_notices' => array(
					'description' => __( 'The current notice versions; a feature is off while an older version is accepted.', 'nibtrace-human-written' ),
					'type'        => 'object',
					'readonly'    => true,
					'properties'  => array(
						'recording' => array( 'type' => 'integer' ),
						'rhythm'    => array( 'type' => 'integer' ),
					),
				),
			),
		);

		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Arguments accepted when changing preferences.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_args(): array {
		$common = array(
			'validate_callback' => 'rest_validate_request_arg',
			'sanitize_callback' => 'rest_sanitize_request_arg',
		);

		return array(
			'recording'               => $common + array(
				'description' => __( 'Turns recording on or off. Turning it on needs the current recording notice accepted.', 'nibtrace-human-written' ),
				'type'        => 'boolean',
			),
			'rhythm'                  => $common + array(
				'description' => __( 'Turns rhythm summaries on or off. Turning them on needs recording and the current rhythm notice.', 'nibtrace-human-written' ),
				'type'        => 'boolean',
			),
			'accept_recording_notice' => $common + array(
				'description' => __( 'Version of the recording notice the user accepts; must be the current one.', 'nibtrace-human-written' ),
				'type'        => 'integer',
				'minimum'     => 1,
			),
			'accept_rhythm_notice'    => $common + array(
				'description' => __( 'Version of the rhythm notice the user accepts; must be the current one.', 'nibtrace-human-written' ),
				'type'        => 'integer',
				'minimum'     => 1,
			),
		);
	}

	/**
	 * Builds the response for stored preferences.
	 *
	 * @param array $stored Stored preferences.
	 * @phpstan-param PreferencesData $stored
	 */
	private function response( array $stored ): \WP_REST_Response {
		$effective = $this->preferences->effective( $stored );

		return new \WP_REST_Response(
			array(
				'recording'       => $effective['recording'],
				'rhythm'          => $effective['rhythm'],
				'notices'         => $stored['notices'],
				'current_notices' => array(
					'recording' => Preferences::RECORDING_NOTICE,
					'rhythm'    => Preferences::RHYTHM_NOTICE,
				),
			)
		);
	}
}
