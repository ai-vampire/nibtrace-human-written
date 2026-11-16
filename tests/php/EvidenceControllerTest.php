<?php
/**
 * Tests for the evidence route.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Evidence\AuthorNote;
use WrittenByHuman\Evidence\Criteria;
use WrittenByHuman\Evidence\EvidenceController;
use WrittenByHuman\Projection\Projector;
use WrittenByHuman\Recording\Deletions;
use WrittenByHuman\Recording\Payload;
use WrittenByHuman\Recording\Replay;
use WrittenByHuman\Recording\Sessions;
use WrittenByHuman\Recording\Store;
use WrittenByHuman\Settings\Settings;

/**
 * @covers \WrittenByHuman\Evidence\EvidenceController
 */
final class EvidenceControllerTest extends TestCase {

	private const NOW = 1763200000000;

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
		$this->post_id             = self::factory()->post->create(
			array(
				'post_author'  => $this->author,
				'post_content' => "<!-- wp:paragraph -->\n<p>Already there.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	public function test_only_users_who_can_edit_the_post_see_its_evidence(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 200, $this->get()->get_status(), 'Editors can edit other people\'s posts.' );
	}

	public function test_the_evidence_holds_the_facts_and_no_tier_while_no_criteria_are_in_force(): void {
		wp_set_current_user( $this->author );

		$data = $this->get()->get_data();

		$this->assertSame( $this->post_id, $data['post'] );
		$this->assertSame(
			array(
				'typed'        => 0,
				'pasted'       => 0,
				'unattributed' => 0,
				'unrecorded'   => 13,
			),
			$data['counts']
		);
		$this->assertSame( 0, $data['sessions'] );
		$this->assertNull( $data['tier'] );
		$this->assertNull( $data['criteria'] );
		$this->assertSame( array(), $data['deletions'] );
		$this->assertSame(
			array(
				'checked_at' => null,
				'unchecked'  => 0,
				'failing'    => array(),
			),
			$data['integrity']
		);
		$this->assertSame( 0, $data['own_sessions'] );
		$this->assertSame( '', $data['note'] );
		$this->assertArrayNotHasKey( 'saved_hash', $data, 'Cache keys stay internal.' );
	}

	public function test_the_evidence_gives_the_deletions_the_user_s_own_sessions_and_the_note(): void {
		$sessions = new Sessions( $this->store(), new Projector(), new Replay(), new Payload() );
		$editor   = self::factory()->user->create( array( 'role' => 'editor' ) );
		$content  = "<!-- wp:paragraph -->\n<p>Already there.</p>\n<!-- /wp:paragraph -->";
		$this->assertIsArray( $sessions->start( $this->post_id, $this->author, $content, 1, self::NOW ) );
		$this->assertIsArray( $sessions->start( $this->post_id, $editor, $content, 1, self::NOW + 1000 ) );
		( new Deletions( $this->store() ) )->delete_user_sessions_of_post( $this->post_id, $editor, self::NOW + 2000 );
		AuthorNote::save( $this->post_id, 'Drafted on paper first.' );

		wp_set_current_user( $this->author );
		$data = $this->get()->get_data();

		$this->assertSame(
			array(
				array(
					'at'       => '2025-11-15T09:46:42Z',
					'sessions' => 1,
				),
			),
			$data['deletions']
		);
		$this->assertSame( 1, $data['own_sessions'] );
		$this->assertSame( 'Drafted on paper first.', $data['note'] );

		wp_set_current_user( $editor );
		$this->assertSame( 0, $this->get()->get_data()['own_sessions'], 'The editor\'s own sessions are gone.' );
	}

	public function test_criteria_in_force_are_given_with_their_thresholds(): void {
		$this->assertSame(
			array(
				'version'        => 1,
				'min_countable'  => 400,
				'mostly_percent' => 80,
				'human_percent'  => 98,
			),
			EvidenceController::criteria_data( new Criteria( 1, 400, 80, 98 ) )
		);
	}

	public function test_a_post_type_that_is_not_recorded_has_no_evidence(): void {
		wp_set_current_user( $this->author );
		update_option( Settings::OPTION, array( 'post_types' => array( 'page' ) ) );

		$response = $this->get();

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'written_by_human_not_recorded', $response->as_error()->get_error_code() );
	}

	/**
	 * Requests the evidence of the test post.
	 */
	private function get(): \WP_REST_Response {
		return rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/written-by-human/v1/posts/' . $this->post_id . '/evidence' ) );
	}

	/**
	 * Database access.
	 */
	private function store(): Store {
		return new Store( $this->db(), $this->schema() );
	}
}
