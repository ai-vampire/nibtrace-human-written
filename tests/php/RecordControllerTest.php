<?php
/**
 * Tests for deleting one's own record of a post.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Projection\Projector;
use WrittenByHuman\Recording\Deletions;
use WrittenByHuman\Recording\Payload;
use WrittenByHuman\Recording\Replay;
use WrittenByHuman\Recording\Sessions;
use WrittenByHuman\Recording\Store;
use WrittenByHuman\Settings\Settings;

/**
 * @covers \WrittenByHuman\Recording\RecordController
 * @covers \WrittenByHuman\Recording\Deletions
 * @covers \WrittenByHuman\Recording\Store::delete_user_sessions_of_post
 * @covers \WrittenByHuman\Recording\Store::count_user_sessions_of_post
 */
final class RecordControllerTest extends TestCase {

	private const NOW = 1763200000000;

	private const CONTENT = "<!-- wp:paragraph -->\n<p>Already there.</p>\n<!-- /wp:paragraph -->";

	/**
	 * Author of the test post.
	 *
	 * @var int
	 */
	private int $author;

	/**
	 * An editor, who can edit the post too.
	 *
	 * @var int
	 */
	private int $editor;

	/**
	 * The test post.
	 *
	 * @var int
	 */
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
		$this->author              = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->editor              = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->post_id             = self::factory()->post->create(
			array(
				'post_author'  => $this->author,
				'post_content' => self::CONTENT,
			)
		);
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	public function test_only_users_who_can_edit_the_post_reach_the_route(): void {
		$this->start( $this->author );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->delete()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 403, $this->delete()->get_status(), 'Another author cannot edit this post.' );
		$this->assertCount( 1, $this->store()->sessions_of_post( $this->post_id ) );
	}

	public function test_a_user_without_sessions_on_the_post_has_nothing_to_delete(): void {
		$this->start( $this->author );
		wp_set_current_user( $this->editor );

		$response = $this->delete();

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'written_by_human_no_record', $response->as_error()->get_error_code() );
		$this->assertCount( 1, $this->store()->sessions_of_post( $this->post_id ), 'Someone else\'s session is never deleted.' );
	}

	public function test_a_user_deletes_only_their_own_sessions_and_leaves_a_marker(): void {
		$this->start( $this->author );
		$this->start( $this->author, 60000 );
		$theirs = $this->start( $this->editor, 120000 );
		wp_set_current_user( $this->author );

		$response = $this->delete();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'deleted' => 2 ), $response->get_data() );
		$this->assertSame( array( $theirs ), array_column( $this->store()->sessions_of_post( $this->post_id ), 'id' ) );
		$this->assertSame( array(), $this->sessions()->verify( $this->session( $theirs ) ), 'The other chain is intact.' );

		$markers = $this->deletions()->markers( $this->post_id );
		$this->assertCount( 1, $markers );
		$this->assertSame( 2, $markers[0]['sessions'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $markers[0]['at'] );
		$stored = json_decode( (string) get_post_meta( $this->post_id, Deletions::MARKER_KEY, true ), true );
		$this->assertIsArray( $stored );
		$this->assertSame( array( 'at', 'sessions' ), array_keys( $stored ), 'A marker never names who deleted.' );
	}

	public function test_each_deletion_leaves_its_own_marker_and_a_deletion_of_nothing_leaves_none(): void {
		$this->start( $this->author );
		$this->start( $this->editor, 60000 );
		$deletions = $this->deletions();

		$this->assertSame( 1, $deletions->delete_user_sessions_of_post( $this->post_id, $this->author, self::NOW + 1000 ) );
		$this->assertSame( 0, $deletions->delete_user_sessions_of_post( $this->post_id, $this->author, self::NOW + 2000 ) );
		$this->assertSame( 1, $deletions->delete_user_sessions_of_post( $this->post_id, $this->editor, self::NOW + 3000 ) );

		$this->assertSame(
			array(
				array(
					'at'       => '2025-11-15T09:46:41Z',
					'sessions' => 1,
				),
				array(
					'at'       => '2025-11-15T09:46:43Z',
					'sessions' => 1,
				),
			),
			$deletions->markers( $this->post_id )
		);
	}

	public function test_a_marker_that_cannot_be_read_is_left_out(): void {
		add_post_meta( $this->post_id, Deletions::MARKER_KEY, 'not json' );
		add_post_meta( $this->post_id, Deletions::MARKER_KEY, wp_slash( (string) wp_json_encode( array( 'at' => '2026-11-16T10:00:00Z' ) ) ) );
		add_post_meta(
			$this->post_id,
			Deletions::MARKER_KEY,
			wp_slash(
				(string) wp_json_encode(
					array(
						'at'       => '2026-11-16T11:00:00Z',
						'sessions' => 3,
					)
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'at'       => '2026-11-16T11:00:00Z',
					'sessions' => 3,
				),
			),
			$this->deletions()->markers( $this->post_id )
		);
	}

	public function test_a_deleted_open_session_takes_no_more_batches(): void {
		$session = $this->start( $this->author );
		wp_set_current_user( $this->author );
		$this->delete();

		$request = new \WP_REST_Request( 'POST', '/written-by-human/v1/sessions/' . $session . '/batches' );
		$request->set_body( '{"seq":1,"samples":[]}' );
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'written_by_human_no_session', $response->as_error()->get_error_code(), 'The recorder starts a new session on this answer.' );
	}

	public function test_a_record_stays_deletable_after_its_post_type_stops_being_recorded(): void {
		$this->start( $this->author );
		update_option( Settings::OPTION, array( 'post_types' => array( 'page' ) ) );
		wp_set_current_user( $this->author );

		$this->assertSame( 200, $this->delete()->get_status() );
		$this->assertSame( array(), $this->store()->sessions_of_post( $this->post_id ) );
	}

	/**
	 * Starts a session on the test post.
	 *
	 * @param int $user_id User.
	 * @param int $offset  Milliseconds after NOW.
	 * @return int Session ID.
	 */
	private function start( int $user_id, int $offset = 0 ): int {
		$started = $this->sessions()->start( $this->post_id, $user_id, self::CONTENT, 1, self::NOW + $offset );
		$this->assertIsArray( $started );

		return $started['session'];
	}

	/**
	 * Asks to delete the current user's record of the test post.
	 */
	private function delete(): \WP_REST_Response {
		return rest_get_server()->dispatch( new \WP_REST_Request( 'DELETE', '/written-by-human/v1/posts/' . $this->post_id . '/record' ) );
	}

	/**
	 * Reads a session row that must exist.
	 *
	 * @param int $id Session ID.
	 * @return array<mixed>
	 */
	private function session( int $id ): array {
		$session = $this->store()->session( $id );
		$this->assertNotNull( $session );

		return $session;
	}

	/**
	 * Deletion service.
	 */
	private function deletions(): Deletions {
		return new Deletions( $this->store() );
	}

	/**
	 * Session service.
	 */
	private function sessions(): Sessions {
		return new Sessions( $this->store(), new Projector(), new Replay(), new Payload() );
	}

	/**
	 * Database access.
	 */
	private function store(): Store {
		return new Store( $this->db(), $this->schema() );
	}
}
