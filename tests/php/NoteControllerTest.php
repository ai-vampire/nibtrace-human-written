<?php
/**
 * Tests for the author note of a post.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Evidence\AuthorNote;
use WrittenByHuman\Projection\Projector;
use WrittenByHuman\Recording\Deletions;
use WrittenByHuman\Recording\Payload;
use WrittenByHuman\Recording\Replay;
use WrittenByHuman\Recording\Sessions;
use WrittenByHuman\Recording\Store;
use WrittenByHuman\Settings\Settings;

/**
 * @covers \WrittenByHuman\Evidence\NoteController
 * @covers \WrittenByHuman\Evidence\AuthorNote
 */
final class NoteControllerTest extends TestCase {

	/**
	 * Author of the test post.
	 *
	 * @var int
	 */
	private int $author;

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
		$this->post_id             = self::factory()->post->create( array( 'post_author' => $this->author ) );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	public function test_only_users_who_can_edit_the_post_write_its_note(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->put( 'A note.' )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 403, $this->put( 'A note.' )->get_status() );
		$this->assertSame( '', AuthorNote::of( $this->post_id ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 200, $this->put( 'A note.' )->get_status(), 'Anyone who can edit the post (decision W15).' );
	}

	public function test_the_note_is_kept_as_written_plain_text(): void {
		wp_set_current_user( $this->author );

		$response = $this->put( "  Under <200 words, 50%ab of it <b>typed</b>.\r\nThe rest\x07 drafted on paper.  " );

		$this->assertSame( 200, $response->get_status() );
		$expected = "Under <200 words, 50%ab of it <b>typed</b>.\nThe rest drafted on paper.";
		$this->assertSame( array( 'note' => $expected ), $response->get_data(), 'Text, never markup: every place that shows it escapes it.' );
		$this->assertSame( $expected, AuthorNote::of( $this->post_id ) );
	}

	public function test_a_note_that_is_not_utf8_text_is_refused(): void {
		wp_set_current_user( $this->author );

		$this->assertSame( 400, $this->put( "Broken \xC3\x28 text" )->get_status() );
		$this->assertSame( '', AuthorNote::of( $this->post_id ) );
	}

	public function test_a_note_over_the_limit_is_refused(): void {
		wp_set_current_user( $this->author );
		$this->put( 'Kept.' );

		$response = $this->put( str_repeat( 'é', AuthorNote::MAX_LENGTH + 1 ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'Kept.', AuthorNote::of( $this->post_id ) );
		$this->assertSame( 200, $this->put( str_repeat( 'é', AuthorNote::MAX_LENGTH ) )->get_status(), 'The limit counts characters, not bytes.' );
	}

	public function test_an_empty_note_removes_it(): void {
		wp_set_current_user( $this->author );
		$this->put( 'Soon gone.' );

		$this->put( '' );

		$this->assertSame( array(), get_post_meta( $this->post_id, AuthorNote::META_KEY, false ) );
	}

	public function test_a_post_type_that_is_not_recorded_has_no_note(): void {
		wp_set_current_user( $this->author );
		update_option( Settings::OPTION, array( 'post_types' => array( 'page' ) ) );

		$response = $this->put( 'A note.' );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'written_by_human_not_recorded', $response->as_error()->get_error_code() );
	}

	public function test_the_note_stays_when_the_record_is_deleted(): void {
		wp_set_current_user( $this->author );
		$this->put( 'Drafted on paper first.' );
		$store    = new Store( $this->db(), $this->schema() );
		$sessions = new Sessions( $store, new Projector(), new Replay(), new Payload() );
		$this->assertIsArray( $sessions->start( $this->post_id, $this->author, '', 1, 1763200000000 ) );

		( new Deletions( $store ) )->delete_user_sessions_of_post( $this->post_id, $this->author, 1763200001000 );

		$this->assertSame( 'Drafted on paper first.', AuthorNote::of( $this->post_id ) );
	}

	/**
	 * Writes the note of the test post.
	 *
	 * @param string $note Note.
	 */
	private function put( string $note ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'PUT', '/written-by-human/v1/posts/' . $this->post_id . '/note' );
		$request->set_param( 'note', $note );

		return rest_get_server()->dispatch( $request );
	}
}
