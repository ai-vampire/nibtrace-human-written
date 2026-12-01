<?php
/**
 * Tests for the author note of a post.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Evidence\AuthorNote;
use Nibtrace\Projection\Projector;
use Nibtrace\Recording\Deletions;
use Nibtrace\Recording\Payload;
use Nibtrace\Recording\Replay;
use Nibtrace\Recording\Sessions;
use Nibtrace\Recording\Store;
use Nibtrace\Settings\Settings;

/**
 * @covers \Nibtrace\Evidence\NoteController
 * @covers \Nibtrace\Evidence\AuthorNote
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
		$this->assertSame(
			array(
				'note' => $expected,
				'link' => '',
			),
			$response->get_data(),
			'Text, never markup: every place that shows it escapes it.'
		);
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
		$this->assertSame( 'nibtrace_not_recorded', $response->as_error()->get_error_code() );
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

	public function test_a_link_to_evidence_elsewhere_must_be_an_http_or_https_address(): void {
		wp_set_current_user( $this->author );

		$saved = $this->put( 'A note.', 'https://example.test/draft?a=1&b=2' );

		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( 'https://example.test/draft?a=1&b=2', $saved->get_data()['link'] );
		foreach ( array( 'javascript:alert(1)', 'data:text/html,hi', 'ftp://example.test/x', 'not a link' ) as $refused ) {
			$response = $this->put( 'A note.', $refused );
			$this->assertSame( 400, $response->get_status(), $refused );
			$this->assertSame( 'nibtrace_invalid_link', $response->as_error()->get_error_code() );
		}
		$this->assertSame( 'https://example.test/draft?a=1&b=2', AuthorNote::link_of( $this->post_id ), 'A refused link changes nothing.' );

		$this->assertSame( 'https://example.test/draft?a=1&b=2', $this->put( 'Another note.' )->get_data()['link'], 'Leaving the link out keeps it.' );
		$this->assertSame( '', $this->put( 'A note.', '' )->get_data()['link'], 'An empty link removes it.' );
		$this->assertSame( array(), get_post_meta( $this->post_id, AuthorNote::LINK_META_KEY, false ) );
	}

	public function test_a_refused_request_stores_neither_the_note_nor_the_link(): void {
		wp_set_current_user( $this->author );
		$this->put( 'Kept note.', 'https://example.test/kept' );
		// The route's schema refuses a note that is too long; this one passes it and fails later.
		$broken = "Broken \xC3\x28 text";

		$this->assertSame( 400, $this->put( $broken, 'https://example.test/new' )->get_status() );
		$this->assertSame( 400, $this->put( $broken, '' )->get_status() );
		$this->assertSame( 400, $this->put( 'New note.', 'javascript:alert(1)' )->get_status() );

		$this->assertSame( 'Kept note.', AuthorNote::of( $this->post_id ) );
		$this->assertSame( 'https://example.test/kept', AuthorNote::link_of( $this->post_id ) );
	}

	public function test_spaces_around_a_copied_link_are_dropped_and_broken_text_is_refused(): void {
		wp_set_current_user( $this->author );

		// A plain space before, a no-break space and a zero-width space after.
		$saved   = $this->put( 'A note.', " https://example.test/evidence\xC2\xA0\xE2\x80\x8B" );
		$refused = $this->put( 'A note.', "https://example.test/\xC3\x28" );

		$this->assertSame( 'https://example.test/evidence', $saved->get_data()['link'] );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'https://example.test/evidence', AuthorNote::link_of( $this->post_id ), 'A refused link changes nothing.' );
	}

	public function test_a_link_with_characters_outside_ascii_is_stored_encoded(): void {
		wp_set_current_user( $this->author );

		$saved = $this->put( 'A note.', 'https://example.test/yazı-taslağı?söz=1' );

		$this->assertSame( 200, $saved->get_status() );
		$this->assertSame( 'https://example.test/yaz%C4%B1-tasla%C4%9F%C4%B1?s%C3%B6z=1', $saved->get_data()['link'] );
		$this->assertSame( 400, $this->put( 'A note.', 'https://münchen.example/draft' )->get_status(), 'A host outside ASCII needs its punycode form.' );
	}

	/**
	 * Writes the note of the test post.
	 *
	 * @param string      $note Note.
	 * @param string|null $link Link to evidence elsewhere, or null to leave it out.
	 */
	private function put( string $note, ?string $link = null ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'PUT', '/nibtrace/v1/posts/' . $this->post_id . '/note' );
		$request->set_param( 'note', $note );
		if ( null !== $link ) {
			$request->set_param( 'link', $link );
		}

		return rest_get_server()->dispatch( $request );
	}
}
