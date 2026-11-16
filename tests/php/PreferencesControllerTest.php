<?php
/**
 * Tests for GET and PUT /written-by-human/v1/me/preferences.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Settings\Preferences;
use WrittenByHuman\Settings\Settings;

/**
 * @covers \WrittenByHuman\Settings\PreferencesController
 */
final class PreferencesControllerTest extends TestCase {

	private const ROUTE = '/written-by-human/v1/me/preferences';

	public function set_up(): void {
		parent::set_up();
		// A fresh server per test runs rest_api_init again; the hooks it adds (OPTIONS handling
		// among them) are removed when each test restores the hooks.
		$GLOBALS['wp_rest_server'] = null;
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	public function test_anonymous_requests_are_refused(): void {
		wp_set_current_user( 0 );

		$response = $this->dispatch( 'GET' );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( 'rest_not_logged_in', $response->as_error()->get_error_code() );
	}

	public function test_users_who_cannot_edit_recorded_content_are_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( 403, $this->dispatch( 'GET' )->get_status() );
		$this->assertSame( 403, $this->dispatch( 'PUT', array( 'recording' => false ) )->get_status() );
	}

	public function test_an_author_reads_the_defaults_and_the_current_notice_versions(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$response = $this->dispatch( 'GET' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'recording'       => false,
				'rhythm'          => false,
				'notices'         => array(
					'recording' => null,
					'rhythm'    => null,
				),
				'current_notices' => array(
					'recording' => Preferences::RECORDING_NOTICE,
					'rhythm'    => Preferences::RHYTHM_NOTICE,
				),
			),
			$response->get_data()
		);
	}

	public function test_turning_recording_on_needs_the_current_notice(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$refused = $this->dispatch( 'PUT', array( 'recording' => true ) );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'written_by_human_notice_required', $refused->as_error()->get_error_code() );

		$outdated = $this->dispatch(
			'PUT',
			array(
				'recording'               => true,
				'accept_recording_notice' => Preferences::RECORDING_NOTICE + 1,
			)
		);
		$this->assertSame( 409, $outdated->get_status() );

		$accepted = $this->dispatch(
			'PUT',
			array(
				'recording'               => true,
				'accept_recording_notice' => Preferences::RECORDING_NOTICE,
			)
		);
		$this->assertSame( 200, $accepted->get_status() );
		$this->assertTrue( $accepted->get_data()['recording'] );
		$this->assertSame( Preferences::RECORDING_NOTICE, $accepted->get_data()['notices']['recording']['version'] );
	}

	public function test_invalid_values_are_rejected_by_the_schema(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$response = $this->dispatch( 'PUT', array( 'recording' => 'maybe' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->as_error()->get_error_code() );
	}

	public function test_an_author_of_a_custom_post_type_with_its_own_capabilities_qualifies(): void {
		register_post_type(
			'wbh_story',
			array(
				'show_ui'         => true,
				'show_in_rest'    => true,
				'supports'        => array( 'title', 'editor' ),
				'capability_type' => array( 'wbh_story', 'wbh_stories' ),
				'map_meta_cap'    => true,
			)
		);
		add_role( 'wbh_story_writer', 'Story writer', array( 'read' => true, 'edit_wbh_stories' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short role definition.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'wbh_story_writer' ) ) );

		update_option( Settings::OPTION, array( 'post_types' => array( 'wbh_story' ) ) );
		$this->assertSame( 200, $this->dispatch( 'GET' )->get_status() );

		update_option( Settings::OPTION, array( 'post_types' => array( 'post' ) ) );
		$this->assertSame( 403, $this->dispatch( 'GET' )->get_status() );

		remove_role( 'wbh_story_writer' );
		_unregister_post_type( 'wbh_story' );
	}

	public function test_the_route_publishes_its_schema(): void {
		$response = $this->dispatch( 'OPTIONS' );

		$properties = $response->get_data()['schema']['properties'] ?? array();
		$this->assertSame( array( 'recording', 'rhythm', 'notices', 'current_notices' ), array_keys( $properties ) );
	}

	/**
	 * Sends a request to the preferences route.
	 *
	 * @param string               $method HTTP method.
	 * @param array<string, mixed> $body   JSON body.
	 */
	private function dispatch( string $method, array $body = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, self::ROUTE );
		if ( array() !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}

		return rest_get_server()->dispatch( $request );
	}
}
