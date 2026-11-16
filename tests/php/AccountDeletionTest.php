<?php
/**
 * Tests for deleting a user's writing records with their account.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Privacy\AccountDeletion;

/**
 * @covers \WrittenByHuman\Privacy\AccountDeletion
 * @covers \WrittenByHuman\Privacy\PrivacyFeature
 * @covers \WrittenByHuman\Recording\Store::users_without_account
 */
final class AccountDeletionTest extends TestCase {

	use WritesRecords;

	private const NOW = 1763200000000;

	/**
	 * The author whose account is deleted.
	 *
	 * @var int
	 */
	private int $author;

	/**
	 * Another writer, who owns the posts.
	 *
	 * @var int
	 */
	private int $editor;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
		}
	}

	public function set_up(): void {
		parent::set_up();
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
	}

	/**
	 * @group ms-excluded
	 */
	public function test_deleting_an_account_deletes_its_sessions_and_leaves_markers(): void {
		$post_id = $this->post();
		$this->start_session( $post_id, $this->author, $this->content(), self::NOW );
		$kept = $this->start_session( $post_id, $this->editor, $this->content(), self::NOW + 60000 );

		$this->assertTrue( wp_delete_user( $this->author ) );

		$this->assertSame( array( $kept['id'] ), array_column( $this->store()->sessions_of_post( $post_id ), 'id' ) );
		$this->assertSame( 1, $this->deletions()->markers( $post_id )[0]['sessions'] );
	}

	/**
	 * @group ms-required
	 */
	public function test_deleting_an_account_from_the_network_deletes_its_records_on_every_site(): void {
		$this->activate_for_network();
		$site_id = self::factory()->blog->create();
		add_user_to_blog( $site_id, $this->author, 'author' );
		$here = $this->post();
		$this->start_session( $here, $this->author, $this->content(), self::NOW );
		switch_to_blog( $site_id );
		$there = $this->post();
		$this->start_session( $there, $this->author, $this->content(), self::NOW );
		restore_current_blog();

		$this->assertTrue( wpmu_delete_user( $this->author ) );

		$this->assertSame( array(), $this->store()->sessions_of_post( $here ) );
		$this->assertCount( 1, $this->deletions()->markers( $here ) );
		switch_to_blog( $site_id );
		$this->assertSame( array(), $this->store()->sessions_of_post( $there ) );
		$this->assertCount( 1, $this->deletions()->markers( $there ) );
		restore_current_blog();
	}

	/**
	 * @group ms-required
	 */
	public function test_removing_a_user_from_one_site_keeps_their_records(): void {
		$post_id = $this->post();
		$this->start_session( $post_id, $this->author, $this->content(), self::NOW );

		// On a network, the site's Users screen removes a user with wp_delete_user().
		$this->assertTrue( wp_delete_user( $this->author ) );
		remove_user_from_blog( $this->author, get_current_blog_id() );

		$this->assertCount( 1, $this->store()->sessions_of_post( $post_id ) );
		$this->assertSame( array(), $this->deletions()->markers( $post_id ) );
	}

	public function test_the_hourly_round_deletes_records_whose_account_is_gone(): void {
		$post_id = $this->post();
		$this->start_session( $post_id, $this->author, $this->content(), self::NOW );
		$kept = $this->start_session( $post_id, $this->editor, $this->content(), self::NOW + 60000 );
		// An account deleted while the plugin was not loaded: no hook ran.
		$this->db()->delete( $this->db()->users, array( 'ID' => $this->author ) );
		clean_user_cache( $this->author );

		( new AccountDeletion( $this->store(), $this->deletions(), $this->schema() ) )->delete_records_of_deleted_accounts();

		$this->assertSame( array( $kept['id'] ), array_column( $this->store()->sessions_of_post( $post_id ), 'id' ) );
		$this->assertCount( 1, $this->deletions()->markers( $post_id ) );
		$this->assertSame( array(), $this->store()->users_without_account( 10 ) );
	}

	/**
	 * Creates a post of the editor with the start content.
	 */
	private function post(): int {
		return self::factory()->post->create(
			array(
				'post_author'  => $this->editor,
				'post_content' => $this->content(),
			)
		);
	}

	/**
	 * The content every test post starts with.
	 */
	private function content(): string {
		return $this->paragraph( 'Already there.' );
	}
}
