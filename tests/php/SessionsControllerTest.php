<?php
/**
 * Tests for the session routes and their permissions.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Recording\Payload;
use WrittenByHuman\Settings\Preferences;
use WrittenByHuman\Settings\Settings;

/**
 * @covers \WrittenByHuman\Recording\SessionsController
 * @covers \WrittenByHuman\Settings\PreferencesController::update_item
 * @covers \WrittenByHuman\Recording\RecordingFeature::close_sessions_of
 */
final class SessionsControllerTest extends TestCase {

	/**
	 * Author of the test post.
	 *
	 * @var int
	 */
	private int $author;

	/**
	 * Post the sessions record.
	 *
	 * @var int
	 */
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
		$this->author              = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->post_id             = self::factory()->post->create( array( 'post_author' => $this->author ) );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	public function test_starting_needs_a_login_edit_rights_a_recorded_type_and_recording_on(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->start()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->turn_recording_on();
		$this->assertSame( 403, $this->start()->get_status(), 'Another author cannot edit this post.' );

		wp_set_current_user( $this->author );
		$off = $this->start();
		$this->assertSame( 403, $off->get_status() );
		$this->assertSame( 'written_by_human_recording_off', $off->as_error()->get_error_code() );

		$this->turn_recording_on();
		update_option( Settings::OPTION, array( 'post_types' => array( 'page' ) ) );
		$this->assertSame( 'written_by_human_not_recorded', $this->start()->as_error()->get_error_code() );

		update_option( Settings::OPTION, array( 'post_types' => array( 'post' ) ) );
		$started = $this->start();
		$this->assertSame( 201, $started->get_status() );
		$this->assertIsInt( $started->get_data()['session'] );
		$this->assertSame( array( array( 7, 'unrecorded' ) ), $started->get_data()['units'][0]['runs'] );
	}

	public function test_batches_and_close_follow_the_protocol(): void {
		wp_set_current_user( $this->author );
		$this->turn_recording_on();
		$session = (int) $this->start()->get_data()['session'];
		$batch   = $this->batch_json();

		$this->assertSame( 201, $this->post_raw( "/sessions/{$session}/batches", $batch )->get_status() );
		$this->assertSame( 200, $this->post_raw( "/sessions/{$session}/batches", $batch )->get_status(), 'A resend is answered as before.' );

		$invalid = $this->post_raw( "/sessions/{$session}/batches", '{"seq": 2}' );
		$this->assertSame( 400, $invalid->get_status() );

		$large = $this->post_raw( "/sessions/{$session}/batches", $this->batch_json( 2, str_repeat( 'x', Payload::MAX_BATCH_BYTES ) ) );
		$this->assertSame( 413, $large->get_status() );

		$missing = $this->dispatch( 'POST', "/sessions/{$session}/close", array( 'last_seq' => 2 ) );
		$this->assertSame( 409, $missing->get_status() );

		$closed = $this->dispatch( 'POST', "/sessions/{$session}/close", array( 'last_seq' => 1 ) );
		$this->assertSame( 200, $closed->get_status() );
		$this->assertSame( 409, $this->post_raw( "/sessions/{$session}/batches", $this->batch_json( 2 ) )->get_status() );
	}

	public function test_only_the_session_owner_can_send_batches(): void {
		wp_set_current_user( $this->author );
		$this->turn_recording_on();
		$session = (int) $this->start()->get_data()['session'];

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 403, $this->post_raw( "/sessions/{$session}/batches", $this->batch_json() )->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->post_raw( "/sessions/{$session}/batches", $this->batch_json() )->get_status() );

		wp_set_current_user( $this->author );
		$this->assertSame( 404, $this->post_raw( '/sessions/999999/batches', $this->batch_json() )->get_status() );
	}

	public function test_turning_recording_off_closes_the_open_session(): void {
		wp_set_current_user( $this->author );
		$this->turn_recording_on();
		$session = (int) $this->start()->get_data()['session'];

		$this->dispatch( 'PUT', '/me/preferences', array( 'recording' => false ) );

		$this->assertSame( 409, $this->post_raw( "/sessions/{$session}/batches", $this->batch_json() )->get_status() );
	}

	/**
	 * Accepts the notice and turns recording on for the current user.
	 */
	private function turn_recording_on(): void {
		( new Preferences( $this->db() ) )->update(
			get_current_user_id(),
			array(
				'accept_recording_notice' => Preferences::RECORDING_NOTICE,
				'recording'               => true,
			)
		);
	}

	/**
	 * Starts a session on the test post.
	 */
	private function start(): \WP_REST_Response {
		return $this->dispatch(
			'POST',
			'/sessions',
			array(
				'post'    => $this->post_id,
				'content' => "<!-- wp:paragraph -->\n<p>Present</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * A batch body that appends text to the start unit.
	 *
	 * @param int    $seq  Sequence number.
	 * @param string $text Appended text.
	 */
	private function batch_json( int $seq = 1, string $text = '!' ): string {
		return (string) wp_json_encode(
			array(
				'seq'     => $seq,
				'samples' => array(
					array(
						't'   => 1763200000000,
						'ops' => array(
							array(
								'op'   => 'edit',
								'id'   => '0#0',
								'at'   => 7,
								'del'  => 0,
								'ins'  => $text,
								'runs' => array( array( mb_strlen( $text ), 'typed' ) ),
							),
						),
						'ev'  => array(
							'typedEvents' => 1,
							'typedChars'  => mb_strlen( $text ),
						),
					),
				),
			)
		);
	}

	/**
	 * Sends a JSON request.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route below the namespace.
	 * @param array<string, mixed> $body   Body.
	 */
	private function dispatch( string $method, string $route, array $body ): \WP_REST_Response {
		return $this->post_raw( $route, (string) wp_json_encode( $body ), $method );
	}

	/**
	 * Sends a raw body.
	 *
	 * @param string $route  Route below the namespace.
	 * @param string $body   Raw body.
	 * @param string $method HTTP method.
	 */
	private function post_raw( string $route, string $body, string $method = 'POST' ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, '/written-by-human/v1' . $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( $body );

		return rest_get_server()->dispatch( $request );
	}
}
