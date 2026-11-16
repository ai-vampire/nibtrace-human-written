<?php
/**
 * Tests for the writing record in WordPress's personal data erasure.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Evidence\Facts;
use WrittenByHuman\Privacy\PersonalDataEraser;
use WrittenByHuman\Projection\Projector;
use WrittenByHuman\Recording\Replay;
use WrittenByHuman\Settings\Preferences;

/**
 * @covers \WrittenByHuman\Privacy\PersonalDataEraser
 * @covers \WrittenByHuman\Recording\Store::posts_of_user
 * @covers \WrittenByHuman\Settings\Preferences::delete
 */
final class PersonalDataEraserTest extends TestCase {

	use WritesRecords;

	private const NOW = 1763200000000;

	/**
	 * The author whose data is erased.
	 *
	 * @var \WP_User
	 */
	private \WP_User $author;

	/**
	 * Another writer of the same posts.
	 *
	 * @var int
	 */
	private int $editor;

	public function set_up(): void {
		parent::set_up();
		$this->author = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
	}

	public function test_the_eraser_is_registered_with_wordpress(): void {
		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );

		$this->assertArrayHasKey( PersonalDataEraser::ID, $erasers );
		$this->assertSame( 'Written by Human writing record', $erasers[ PersonalDataEraser::ID ]['eraser_friendly_name'] );
		$this->assertIsCallable( $erasers[ PersonalDataEraser::ID ]['callback'] );
	}

	public function test_an_unknown_address_erases_nothing(): void {
		$this->assertSame(
			array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			),
			$this->eraser()->erase( 'nobody@example.test', 1 )
		);
	}

	public function test_erasing_removes_the_users_sessions_and_preferences_and_leaves_markers(): void {
		$this->turn_recording_on( $this->author->ID );
		$shared = $this->post();
		$this->start_session( $shared, $this->author->ID, $this->content(), self::NOW );
		$kept = $this->start_session( $shared, $this->editor, $this->content(), self::NOW + 60000 );
		$own  = $this->post();
		$this->start_session( $own, $this->author->ID, $this->content(), self::NOW );
		$post = get_post( $shared );
		$this->assertInstanceOf( \WP_Post::class, $post );
		( new Facts( $this->store(), $this->sessions(), new Projector(), new Replay() ) )->of_post( $post );
		$this->assertNotSame( '', get_post_meta( $shared, Facts::META_KEY, true ) );

		$result = $this->eraser()->erase( $this->author->user_email, 1 );

		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
		$this->assertCount( 1, $result['messages'], 'The note about the deletion markers.' );
		$this->assertSame( array( $kept['id'] ), array_column( $this->store()->sessions_of_post( $shared ), 'id' ), 'The other writer\'s session stays.' );
		$this->assertSame( array(), $this->store()->sessions_of_post( $own ) );
		$this->assertSame( 1, $this->deletions()->markers( $shared )[0]['sessions'] );
		$this->assertCount( 1, $this->deletions()->markers( $own ) );
		$this->assertFalse( $this->preferences()->has_stored( $this->author->ID ) );
		$this->assertFalse( $this->preferences()->effective( $this->preferences()->get( $this->author->ID ) )['recording'] );
		$this->assertSame( '', get_post_meta( $shared, Facts::META_KEY, true ), 'The post\'s facts are computed again.' );
	}

	public function test_a_large_record_is_erased_over_several_calls(): void {
		for ( $i = 0; $i <= PersonalDataEraser::POSTS_PER_PAGE; $i++ ) {
			$this->start_session( $this->post(), $this->author->ID, $this->content(), self::NOW );
		}

		$first  = $this->eraser()->erase( $this->author->user_email, 1 );
		$second = $this->eraser()->erase( $this->author->user_email, 2 );

		$this->assertFalse( $first['done'] );
		$this->assertCount( 1, $first['messages'] );
		$this->assertTrue( $second['done'] );
		$this->assertTrue( $second['items_removed'] );
		$this->assertSame( array(), $second['messages'], 'The note comes once.' );
		$this->assertSame( array(), $this->store()->posts_of_user( $this->author->ID, 100 ) );
	}

	public function test_a_database_failure_is_reported_and_the_rest_retained(): void {
		$this->start_session( $this->post(), $this->author->ID, $this->content(), self::NOW );
		add_filter(
			'query',
			static function ( string $query ): string {
				return str_starts_with( $query, 'DELETE b FROM' ) ? 'DELETE broken syntax' : $query;
			}
		);

		$result     = null;
		$suppressed = $this->db()->suppress_errors();
		try {
			$warnings = $this->capture_warnings(
				function () use ( &$result ): void {
					$result = $this->eraser()->erase( $this->author->user_email, 1 );
				}
			);
		} finally {
			$this->db()->suppress_errors( $suppressed );
		}

		$this->assertIsArray( $result );

		$this->assertTrue( $result['items_retained'] );
		$this->assertTrue( $result['done'], 'WordPress would call a failing eraser forever.' );
		$this->assertStringContainsString( 'database error', $result['messages'][0] );
		$this->assertCount( 1, $warnings );
		$this->assertCount( 1, $this->store()->posts_of_user( $this->author->ID, 100 ) );
	}

	/**
	 * Turns recording on for a user on the current site.
	 *
	 * @param int $user_id User ID.
	 */
	private function turn_recording_on( int $user_id ): void {
		$this->assertIsArray(
			$this->preferences()->update(
				$user_id,
				array(
					'accept_recording_notice' => Preferences::RECORDING_NOTICE,
					'recording'               => true,
				)
			)
		);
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

	/**
	 * The eraser.
	 */
	private function eraser(): PersonalDataEraser {
		return new PersonalDataEraser( $this->store(), $this->deletions(), $this->preferences() );
	}
}
