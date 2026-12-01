<?php
/**
 * Tests for evidence links: when a token answers, and how links follow their record.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Privacy\PersonalDataEraser;
use Nibtrace\Recording\Integrity;
use Nibtrace\Recording\StoreError;
use Nibtrace\Sharing\Links;
use Nibtrace\Sharing\LinksExporter;
use Nibtrace\Sharing\Resolver;

/**
 * @covers \Nibtrace\Sharing\Resolver
 * @covers \Nibtrace\Sharing\Links
 * @covers \Nibtrace\Sharing\SharingFeature
 * @covers \Nibtrace\Sharing\LinksExporter
 */
final class LinksTest extends TestCase {

	use WritesRecords;

	private const NOW = 1763200000000;

	/**
	 * Author of the post, with a session on it.
	 *
	 * @var \WP_User
	 */
	private \WP_User $author;

	/**
	 * The post.
	 *
	 * @var int
	 */
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		$this->author  = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$this->post_id = $this->recorded_post( $this->author->ID, 'publish' );
	}

	public function test_a_token_answers_until_its_link_is_revoked(): void {
		$created = $this->links()->create( $this->post_id, $this->author->ID, null, false, time() );

		$resolved = $this->resolver()->resolve( $created['token'], time() );

		$this->assertNotNull( $resolved );
		$this->assertSame( $this->post_id, $resolved['post']->ID );
		$this->links()->revoke( $created['link']['id'], time() );
		$this->assertNull( $this->resolver()->resolve( $created['token'], time() ) );
	}

	public function test_a_token_of_the_wrong_shape_is_refused_without_a_query(): void {
		$queries = 0;
		$counter = static function ( string $query ) use ( &$queries ): string {
			++$queries;
			return $query;
		};
		add_filter( 'query', $counter );

		$this->assertNull( $this->resolver()->resolve( 'not-a-token', time() ) );
		$this->assertNull( $this->resolver()->resolve( str_repeat( 'A', 64 ), time() ), 'Upper case is not how tokens are written.' );

		remove_filter( 'query', $counter );
		$this->assertSame( 0, $queries );
		$this->assertNull( $this->resolver()->resolve( str_repeat( 'a', 64 ), time() ), 'A well-formed unknown token answers nothing.' );
	}

	public function test_an_expired_link_answers_nothing(): void {
		$now     = time();
		$created = $this->links()->create( $this->post_id, $this->author->ID, 7, false, $now );

		$this->assertNotNull( $this->resolver()->resolve( $created['token'], $now + 6 * DAY_IN_SECONDS ) );
		$this->assertNull( $this->resolver()->resolve( $created['token'], $now + 7 * DAY_IN_SECONDS ) );
	}

	public function test_trashing_the_post_hides_its_links_and_restoring_it_brings_them_back(): void {
		$created = $this->links()->create( $this->post_id, $this->author->ID, null, false, time() );

		wp_trash_post( $this->post_id );
		$this->assertNull( $this->resolver()->resolve( $created['token'], time() ) );

		wp_untrash_post( $this->post_id );
		$this->assertNotNull( $this->resolver()->resolve( $created['token'], time() ) );
	}

	public function test_a_draft_answers(): void {
		$draft   = $this->recorded_post( $this->author->ID, 'draft' );
		$created = $this->links()->create( $draft, $this->author->ID, null, false, time() );

		$this->assertNotNull( $this->resolver()->resolve( $created['token'], time() ) );
	}

	public function test_a_creator_without_sessions_left_on_the_post_answers_nothing(): void {
		$created = $this->links()->create( $this->post_id, $this->author->ID, null, false, time() );

		// Sessions removed past the deletions service, so the link is still there.
		$this->store()->delete_user_sessions_of_post( $this->post_id, $this->author->ID );

		$this->assertNotNull( $this->links()->find( $created['link']['id'] ) );
		$this->assertNull( $this->resolver()->resolve( $created['token'], time() ) );
	}

	public function test_deleting_ones_record_of_a_post_deletes_ones_links_on_that_post_only(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->start_session( $this->post_id, $editor, $this->paragraph( 'Already there.' ), self::NOW + 60000 );
		$other     = $this->recorded_post( $this->author->ID, 'publish' );
		$mine      = $this->links()->create( $this->post_id, $this->author->ID, null, false, time() );
		$theirs    = $this->links()->create( $this->post_id, $editor, null, false, time() );
		$elsewhere = $this->links()->create( $other, $this->author->ID, null, false, time() );

		$this->deletions()->delete_user_sessions_of_post( $this->post_id, $this->author->ID, self::NOW + 120000 );

		$this->assertNull( $this->links()->find( $mine['link']['id'] ) );
		$this->assertNotNull( $this->links()->find( $theirs['link']['id'] ) );
		$this->assertNotNull( $this->links()->find( $elsewhere['link']['id'] ) );
	}

	public function test_links_go_with_their_record_even_when_the_deletion_marker_cannot_be_stored(): void {
		$created = $this->links()->create( $this->post_id, $this->author->ID, null, false, time() );
		$thrown  = null;

		add_filter( 'add_post_metadata', '__return_false' );
		try {
			$this->deletions()->delete_user_sessions_of_post( $this->post_id, $this->author->ID, self::NOW + 120000 );
		} catch ( StoreError $error ) {
			$thrown = $error;
		}
		remove_filter( 'add_post_metadata', '__return_false' );

		$this->assertInstanceOf( StoreError::class, $thrown, 'The missing marker is still reported.' );
		$this->assertNull( $this->links()->find( $created['link']['id'] ) );
	}

	public function test_a_link_left_behind_stays_unavailable_when_its_creator_records_the_post_again(): void {
		$now     = time();
		$created = $this->links()->create( $this->post_id, $this->author->ID, null, false, $now );
		// Sessions removed past the deletions service, as when deleting the links failed.
		$this->store()->delete_user_sessions_of_post( $this->post_id, $this->author->ID );

		$this->start_session( $this->post_id, $this->author->ID, $this->paragraph( 'Already there.' ), ( $now + 60 ) * 1000 );

		$this->assertNull( $this->resolver()->resolve( $created['token'], $now + 120 ) );
	}

	public function test_the_hourly_round_deletes_links_left_behind(): void {
		$without_record = $this->recorded_post( $this->author->ID, 'publish' );
		$without_post   = $this->recorded_post( $this->author->ID, 'publish' );
		$kept           = $this->links()->create( $this->post_id, $this->author->ID, null, false, time() );
		$orphans        = array(
			$this->links()->create( $without_record, $this->author->ID, null, false, time() ),
			$this->links()->create( $without_post, $this->author->ID, null, false, time() ),
		);
		// Both removed past the plugin's hooks, as a failed deletion would leave them.
		$this->store()->delete_user_sessions_of_post( $without_record, $this->author->ID );
		$this->db()->delete( $this->db()->posts, array( 'ID' => $without_post ) );

		do_action( Integrity::HOOK );

		$this->assertNotNull( $this->links()->find( $kept['link']['id'] ) );
		foreach ( $orphans as $orphan ) {
			$this->assertNull( $this->links()->find( $orphan['link']['id'] ) );
		}
	}

	public function test_the_hourly_round_keeps_a_link_made_with_its_record_and_deletes_one_recorded_only_after(): void {
		$now   = time();
		$same  = self::factory()->post->create( array( 'post_author' => $this->author->ID ) );
		$later = self::factory()->post->create( array( 'post_author' => $this->author->ID ) );
		$this->start_session( $same, $this->author->ID, $this->paragraph( 'Already there.' ), $now * 1000 );
		$this->start_session( $later, $this->author->ID, $this->paragraph( 'Already there.' ), ( $now + 60 ) * 1000 );
		$kept    = $this->links()->create( $same, $this->author->ID, null, false, $now );
		$deleted = $this->links()->create( $later, $this->author->ID, null, false, $now );

		do_action( Integrity::HOOK );

		$this->assertNotNull( $this->links()->find( $kept['link']['id'] ), 'A session that started in the second the link was made counts.' );
		$this->assertNotNull( $this->resolver()->resolve( $kept['token'], $now ) );
		$this->assertNull( $this->links()->find( $deleted['link']['id'] ), 'A session recorded only after the link does not.' );
	}

	public function test_deleting_the_post_deletes_its_links(): void {
		$created = $this->links()->create( $this->post_id, $this->author->ID, null, false, time() );

		wp_delete_post( $this->post_id, true );

		$this->assertNull( $this->links()->find( $created['link']['id'] ) );
	}

	public function test_erasing_a_users_data_deletes_their_links(): void {
		$created = $this->links()->create( $this->post_id, $this->author->ID, null, false, time() );

		( new PersonalDataEraser( $this->store(), $this->deletions(), $this->preferences() ) )->erase( $this->author->user_email, 1 );

		$this->assertNull( $this->links()->find( $created['link']['id'] ) );
	}

	public function test_an_opening_is_recorded_at_most_once_an_hour(): void {
		$now     = time();
		$created = $this->links()->create( $this->post_id, $this->author->ID, null, false, $now );

		$this->links()->touch( $created['link'], $now );
		$first = $this->links()->find( $created['link']['id'] );
		$this->assertNotNull( $first );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $now ), $first['last_opened_at'] );

		$this->links()->touch( $first, $now + 30 * MINUTE_IN_SECONDS );
		$this->assertSame( $first['last_opened_at'], $this->links()->find( $created['link']['id'] )['last_opened_at'] ?? null );

		$this->links()->touch( $first, $now + HOUR_IN_SECONDS );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', $now + HOUR_IN_SECONDS ), $this->links()->find( $created['link']['id'] )['last_opened_at'] ?? null );
	}

	public function test_a_users_links_are_in_their_personal_data_export(): void {
		$this->links()->create( $this->post_id, $this->author->ID, 30, true, time() );
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$this->assertArrayHasKey( LinksExporter::ID, $exporters );

		$result = ( new LinksExporter( $this->links() ) )->export( $this->author->user_email, 1 );

		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['data'] );
		$values = array_column( $result['data'][0]['data'], 'value', 'name' );
		$this->assertSame( 'Yes', $values['Includes the replay'] );
		$this->assertSame( 'Never', $values['Last opened'] );
		$this->assertStringEndsWith( ' UTC', $values['Expires'] );
	}

	/**
	 * Creates a post of a user with a session of theirs.
	 *
	 * @param int    $user_id User.
	 * @param string $status  Post status.
	 */
	private function recorded_post( int $user_id, string $status ): int {
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => $user_id,
				'post_status'  => $status,
				'post_content' => $this->paragraph( 'Already there.' ),
			)
		);
		$this->start_session( $post_id, $user_id, $this->paragraph( 'Already there.' ), self::NOW );

		return $post_id;
	}

	/**
	 * Evidence links.
	 */
	private function links(): Links {
		return new Links( $this->db(), $this->schema() );
	}

	/**
	 * The resolver.
	 */
	private function resolver(): Resolver {
		return new Resolver( $this->links(), $this->store() );
	}
}
