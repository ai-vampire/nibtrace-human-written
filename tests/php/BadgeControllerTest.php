<?php
/**
 * Tests for the route of a post's reader badge.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Badge\BadgeSettings;
use Nibtrace\Badge\PostBadge;
use Nibtrace\Projection\Projector;
use Nibtrace\Recording\Payload;
use Nibtrace\Recording\Replay;
use Nibtrace\Recording\Sessions;
use Nibtrace\Recording\Store;
use Nibtrace\Settings\Preferences;
use Nibtrace\Settings\Settings;

/**
 * @covers \Nibtrace\Badge\BadgeController
 * @covers \Nibtrace\Badge\BadgeConsent
 * @covers \Nibtrace\Badge\PostBadge
 * @covers \Nibtrace\Settings\Preferences::accepted_notice_version
 */
final class BadgeControllerTest extends TestCase {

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

	public function test_only_users_who_can_edit_the_post_see_or_change_its_badge(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->get()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 403, $this->get()->get_status() );
		$this->assertSame( 403, $this->put( true )->get_status() );
		$this->assertFalse( PostBadge::is_hidden( $this->post_id ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 200, $this->put( true )->get_status(), 'Anyone who can edit the post, as with the note (decision W25).' );
	}

	public function test_a_contributor_still_changes_the_badge_of_their_post_once_it_is_published(): void {
		$contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$post_id     = self::factory()->post->create(
			array(
				'post_author' => $contributor,
				'post_status' => 'publish',
			)
		);
		wp_set_current_user( $contributor );
		$this->assertFalse( current_user_can( 'edit_post', $post_id ), 'A contributor cannot edit a published post.' );

		$request = new \WP_REST_Request( 'PUT', '/nibtrace/v1/posts/' . $post_id . '/badge' );
		$request->set_param( 'hidden', true );

		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status(), 'Its author still can (decision W27).' );
		$this->assertTrue( PostBadge::is_hidden( $post_id ) );
	}

	public function test_the_state_says_whether_the_site_shows_the_badge_and_whether_the_author_was_told(): void {
		wp_set_current_user( $this->author );

		$this->assertSame(
			array(
				'enabled'         => false,
				'hidden'          => false,
				'author_informed' => false,
				'others_informed' => true,
			),
			$this->get()->get_data(),
			'The badge is off on a new site (decision V5), and nobody else wrote in the post.'
		);

		update_option( BadgeSettings::OPTION, array( 'enabled' => true ) );
		$this->accept_notice( Preferences::RECORDING_NOTICE_WITH_BADGE - 1 );
		$this->assertTrue( $this->get()->get_data()['enabled'] );
		$this->assertFalse( $this->get()->get_data()['author_informed'], 'The first notice did not mention the badge.' );

		$this->accept_notice( Preferences::RECORDING_NOTICE_WITH_BADGE );
		$this->assertTrue( $this->get()->get_data()['author_informed'] );

		update_option(
			BadgeSettings::OPTION,
			array(
				'enabled'    => true,
				'post_types' => array( 'page' ),
			)
		);
		$this->assertFalse( $this->get()->get_data()['enabled'], 'Posts are not among the chosen content types.' );
	}

	public function test_the_state_says_whether_the_others_who_wrote_in_the_post_were_told(): void {
		wp_set_current_user( $this->author );
		$co_author = self::factory()->user->create( array( 'role' => 'editor' ) );
		$started   = ( new Sessions( new Store( $this->db(), $this->schema() ), new Projector(), new Replay(), new Payload() ) )->start( $this->post_id, $co_author, '', 1, 1763200000000 );
		$this->assertIsArray( $started );

		$this->assertFalse( $this->get()->get_data()['others_informed'], 'The co-author accepted no notice.' );

		update_option(
			BadgeSettings::OPTION,
			array(
				'enabled'     => true,
				'notice_from' => 'author',
			)
		);
		$this->assertNull( $this->get()->get_data()['others_informed'], 'The site asks the post\'s author only.' );
	}

	public function test_the_badge_is_hidden_on_one_post_and_shown_again(): void {
		wp_set_current_user( $this->author );
		$other = self::factory()->post->create( array( 'post_author' => $this->author ) );

		$hidden = $this->put( true );

		$this->assertSame( 200, $hidden->get_status() );
		$this->assertTrue( $hidden->get_data()['hidden'] );
		$this->assertTrue( PostBadge::is_hidden( $this->post_id ) );
		$this->assertFalse( PostBadge::is_hidden( $other ) );

		$this->assertFalse( $this->put( false )->get_data()['hidden'] );
		$this->assertSame( array(), get_post_meta( $this->post_id, PostBadge::META_KEY, false ), 'Showing it again leaves no meta behind.' );
	}

	public function test_a_post_type_that_is_not_recorded_has_no_badge(): void {
		wp_set_current_user( $this->author );
		update_option( Settings::OPTION, array( 'post_types' => array( 'page' ) ) );

		$response = $this->get();

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'nibtrace_not_recorded', $response->as_error()->get_error_code() );
	}

	public function test_hidden_must_be_a_boolean(): void {
		wp_set_current_user( $this->author );
		$request = new \WP_REST_Request( 'PUT', '/nibtrace/v1/posts/' . $this->post_id . '/badge' );
		$request->set_param( 'hidden', 'perhaps' );

		$this->assertSame( 400, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertFalse( PostBadge::is_hidden( $this->post_id ) );
	}

	/**
	 * Stores the author's acceptance of a version of the recording notice, as the editor would.
	 *
	 * @param int $version Notice version.
	 */
	private function accept_notice( int $version ): void {
		update_user_option(
			$this->author,
			Preferences::OPTION,
			array(
				'recording' => true,
				'rhythm'    => false,
				'notices'   => array(
					'recording' => array(
						'version'     => $version,
						'accepted_at' => '2026-11-16T10:00:00Z',
					),
					'rhythm'    => null,
				),
			)
		);
	}

	/**
	 * Reads the badge state of the test post.
	 */
	private function get(): \WP_REST_Response {
		return rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/nibtrace/v1/posts/' . $this->post_id . '/badge' ) );
	}

	/**
	 * Hides or shows the badge of the test post.
	 *
	 * @param bool $hidden Whether to hide it.
	 */
	private function put( bool $hidden ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'PUT', '/nibtrace/v1/posts/' . $this->post_id . '/badge' );
		$request->set_param( 'hidden', $hidden );

		return rest_get_server()->dispatch( $request );
	}
}
