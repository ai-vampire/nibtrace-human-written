<?php
/**
 * Tests for the posts list's action that hides the reader badge on a post.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Badge\BadgeListAction;
use Nibtrace\Badge\BadgeSettings;
use Nibtrace\Badge\PostBadge;
use Nibtrace\Evidence\Facts;
use Nibtrace\Projection\Projector;
use Nibtrace\Recording\Replay;

/**
 * @covers \Nibtrace\Badge\BadgeListAction
 * @covers \Nibtrace\Badge\PostBadge::can_change
 */
final class BadgeListActionTest extends TestCase {

	use WritesRecords;

	private const NOW = 1763200000000;

	/**
	 * Contributor who wrote the test post, which an editor published.
	 *
	 * @var int
	 */
	private int $contributor;

	/**
	 * The test post.
	 *
	 * @var int
	 */
	private int $post_id;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
	}

	public function set_up(): void {
		parent::set_up();
		$this->contributor = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$this->post_id     = self::factory()->post->create(
			array(
				'post_author'  => $this->contributor,
				'post_status'  => 'publish',
				'post_title'   => 'Ink and paper',
				'post_content' => $this->paragraph( 'Already there.' ) . "\n\n" . $this->paragraph( 'Typed by me in the editor.' ),
			)
		);
		$session           = $this->start_session( $this->post_id, $this->contributor, $this->paragraph( 'Already there.' ), self::NOW );
		$this->type_paragraph( $session, 'Typed by me in the editor.', self::NOW + 1000 );
		update_option( BadgeSettings::OPTION, array( 'enabled' => true ) );
		$this->facts()->of_post( $this->post( $this->post_id ) );
	}

	public function tear_down(): void {
		unset( $_GET['post'], $_GET['hidden'], $_GET['nibtrace_badge'], $_REQUEST['_wpnonce'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_the_author_and_editors_get_the_action_on_a_recorded_post_and_others_do_not(): void {
		wp_set_current_user( $this->contributor );
		$this->assertFalse( current_user_can( 'edit_post', $this->post_id ), 'A contributor cannot edit their published post.' );

		$action = $this->row( $this->post_id )[ BadgeListAction::ROW_ACTION ] ?? '';

		$this->assertStringContainsString( '>Hide reader badge</a>', $action );
		$this->assertStringContainsString( 'aria-label="Hide reader badge on “Ink and paper”"', $action );
		$this->assertStringContainsString( 'action=' . BadgeListAction::ACTION, $action );
		$this->assertStringContainsString( '_wpnonce=', $action );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertArrayHasKey( BadgeListAction::ROW_ACTION, $this->row( $this->post_id ), 'Anyone who can edit the post.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assertArrayNotHasKey( BadgeListAction::ROW_ACTION, $this->row( $this->post_id ), 'Another contributor.' );
	}

	public function test_the_action_shows_only_where_the_badge_can_show_or_was_hidden(): void {
		wp_set_current_user( $this->contributor );
		update_option( BadgeSettings::OPTION, array( 'enabled' => false ) );
		$this->assertArrayNotHasKey( BadgeListAction::ROW_ACTION, $this->row( $this->post_id ), 'The badge is off.' );

		update_option( BadgeSettings::OPTION, array( 'enabled' => true ) );
		$unrecorded = self::factory()->post->create(
			array(
				'post_author' => $this->contributor,
				'post_status' => 'publish',
			)
		);
		$this->assertArrayNotHasKey( BadgeListAction::ROW_ACTION, $this->row( $unrecorded ), 'No record, nothing to hide.' );

		PostBadge::set_hidden( $unrecorded, true );
		$this->assertStringContainsString( '>Show reader badge</a>', $this->row( $unrecorded )[ BadgeListAction::ROW_ACTION ] ?? '', 'Hidden, it can be shown again.' );

		wp_trash_post( $this->post_id );
		$this->assertArrayNotHasKey( BadgeListAction::ROW_ACTION, $this->row( $this->post_id ), 'Not in the trash.' );
	}

	public function test_a_contributor_hides_the_badge_on_their_published_post_and_shows_it_again(): void {
		wp_set_current_user( $this->contributor );

		$location = $this->handle( '1', $this->nonce( $this->post_id ) );

		$this->assertTrue( PostBadge::is_hidden( $this->post_id ) );
		$this->assertStringContainsString( 'edit.php', $location );
		$this->assertStringContainsString( 'nibtrace_badge=hidden', $location );

		$this->handle( '0', $this->nonce( $this->post_id ) );

		$this->assertFalse( PostBadge::is_hidden( $this->post_id ) );
	}

	public function test_nobody_else_and_no_forged_request_changes_the_badge(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->expect_die( fn() => $this->handle( '1', $this->nonce( $this->post_id ) ), 'Another contributor.' );

		wp_set_current_user( $this->contributor );
		$this->expect_die( fn() => $this->handle( '1', 'not a nonce' ), 'A forged request.' );
		$this->expect_die( fn() => $this->handle( '1', $this->nonce( $this->post_id + 1 ) ), 'The nonce of another post.' );

		update_option( BadgeSettings::OPTION, array( 'enabled' => false ) );
		$this->expect_die( fn() => $this->handle( '1', $this->nonce( $this->post_id ) ), 'The badge is off.' );

		$this->assertFalse( PostBadge::is_hidden( $this->post_id ) );
	}

	public function test_the_list_says_what_the_action_did_and_drops_the_argument(): void {
		set_current_screen( 'edit-post' );
		$_GET['nibtrace_badge'] = 'hidden';

		ob_start();
		$this->action()->notice();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'The reader badge is hidden on the post.', $html );
		$this->assertSame( array( 'nibtrace_badge' ), $this->action()->removable_query_args( array() ) );

		$_GET['nibtrace_badge'] = 'anything else';
		ob_start();
		$this->action()->notice();
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * The row actions of a post, as the posts list asks for them.
	 *
	 * @param int $post_id Post.
	 * @return array<mixed>
	 */
	private function row( int $post_id ): array {
		$actions = $this->action()->add( array(), $this->post( $post_id ) );
		$this->assertIsArray( $actions );

		return $actions;
	}

	/**
	 * Runs the action as admin-post.php does, and returns where it sends the browser.
	 *
	 * @param string $hidden Whether to hide the badge: '1' or '0'.
	 * @param string $nonce  Nonce sent with the request.
	 */
	private function handle( string $hidden, string $nonce ): string {
		$_GET['post']         = (string) $this->post_id;
		$_GET['hidden']       = $hidden;
		$_REQUEST['_wpnonce'] = $nonce;
		$location             = null;
		// The redirect stops the request before its exit, as the browser would leave.
		$redirect = static function ( mixed $to ) use ( &$location ): never {
			$location = is_string( $to ) ? $to : '';
			throw new \RuntimeException( 'Redirected.' );
		};
		add_filter( 'wp_redirect', $redirect );
		try {
			$this->action()->handle();
		} catch ( \RuntimeException $redirected ) {
			$this->assertIsString( $location );
			return $location;
		} finally {
			remove_filter( 'wp_redirect', $redirect );
		}
		$this->fail( 'The action did not send the browser back.' );
	}

	/**
	 * Checks that code stops with wp_die().
	 *
	 * @param callable $callback Code to run.
	 * @param string   $message  What the case is.
	 */
	private function expect_die( callable $callback, string $message ): void {
		try {
			$callback();
			$this->fail( 'wp_die() was expected: ' . $message );
		} catch ( \WPDieException $stopped ) {
			$this->assertNotSame( '', $stopped->getMessage(), $message );
		}
	}

	/**
	 * The nonce of the action on a post.
	 *
	 * @param int $post_id Post.
	 */
	private function nonce( int $post_id ): string {
		return wp_create_nonce( BadgeListAction::ACTION . '_' . $post_id );
	}

	/**
	 * A post as stored now.
	 *
	 * @param int $post_id Post.
	 */
	private function post( int $post_id ): \WP_Post {
		$post = get_post( $post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );

		return $post;
	}

	/**
	 * The action, with fresh services.
	 */
	private function action(): BadgeListAction {
		return new BadgeListAction( new BadgeSettings( $this->settings() ), $this->facts() );
	}

	/**
	 * The facts service.
	 */
	private function facts(): Facts {
		return new Facts( $this->store(), $this->sessions(), new Projector(), new Replay() );
	}
}
