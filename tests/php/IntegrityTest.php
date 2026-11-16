<?php
/**
 * Tests for the background integrity checks.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Projection\Projector;
use WrittenByHuman\Recording\Deletions;
use WrittenByHuman\Recording\Integrity;
use WrittenByHuman\Recording\Payload;
use WrittenByHuman\Recording\RecordingFeature;
use WrittenByHuman\Recording\Replay;
use WrittenByHuman\Recording\Sessions;
use WrittenByHuman\Recording\Store;

/**
 * @covers \WrittenByHuman\Recording\Integrity
 * @covers \WrittenByHuman\Recording\Store::sessions_to_check
 * @covers \WrittenByHuman\Recording\Store::record_check
 * @covers \WrittenByHuman\Recording\Store::checks_of_post
 * @covers \WrittenByHuman\Recording\RecordingFeature::schedule_integrity_checks
 * @covers \WrittenByHuman\Recording\RecordingFeature::unschedule_integrity_checks
 */
final class IntegrityTest extends TestCase {

	private const NOW = 1763200000000;

	private const DAY_MS = 86400000;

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
		$this->author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->post_id = self::factory()->post->create( array( 'post_author' => $this->author ) );
	}

	public function test_closed_sessions_are_checked_and_open_ones_wait_until_they_close(): void {
		$closed = $this->session( 0, true );
		$open   = $this->session( 60000, false );

		$checked = $this->integrity()->run( self::NOW + 120000 );

		$this->assertSame( 1, $checked );
		$this->assertSame(
			array(
				'checked_at' => '2025-11-15T09:48:40Z',
				'unchecked'  => 0,
				'failing'    => array(),
			),
			$this->integrity()->of_post( $this->post_id )
		);
		$checks = array_column( $this->store()->checks_of_post( $this->post_id ), 'sound', 'id' );
		$this->assertSame( array( $closed => true ), $checks, 'The open session is not among the closed ones.' );
		$this->assertNotContains( $open, array_column( $this->store()->sessions_to_check( '2030-01-01 00:00:00', 10 ), 'id' ) );
	}

	public function test_a_changed_record_is_kept_as_failing_and_reported(): void {
		$session = $this->session( 0, true );
		$tables  = $this->schema()->table_names();
		$this->db()->update(
			$tables['batches'],
			array( 'hash' => str_repeat( '0', 64 ) ),
			array(
				'session_id' => $session,
				'seq'        => 0,
			)
		);

		$warnings = $this->capture_warnings( fn() => $this->integrity()->run( self::NOW + 120000 ) );

		$this->assertSame(
			array(
				array(
					'session'    => $session,
					'started_at' => '2025-11-15T09:46:40Z',
				),
			),
			$this->integrity()->of_post( $this->post_id )['failing']
		);
		$this->assertCount( 1, $warnings );
		$this->assertStringContainsString( 'failed its integrity check', $warnings[0] );
	}

	public function test_a_session_is_checked_again_once_its_last_check_is_a_week_old(): void {
		$this->session( 0, true );
		$integrity = $this->integrity();

		$this->assertSame( 1, $integrity->run( self::NOW + 120000 ) );
		$this->assertSame( 0, $integrity->run( self::NOW + self::DAY_MS ), 'Checked a day ago: not due.' );
		$this->assertSame( 1, $integrity->run( self::NOW + 8 * self::DAY_MS ), 'Checked eight days ago: due again.' );
		$this->assertSame( '2025-11-23T09:46:40Z', $integrity->of_post( $this->post_id )['checked_at'] );
	}

	public function test_the_record_is_as_checked_as_its_least_recently_checked_session(): void {
		$this->session( 0, true );
		$integrity = $this->integrity();
		$integrity->run( self::NOW + 120000 );
		$this->session( 8 * self::DAY_MS, true );

		$integrity->run( self::NOW + 9 * self::DAY_MS );

		$this->assertSame( '2025-11-24T09:46:40Z', $integrity->of_post( $this->post_id )['checked_at'], 'Both sessions were checked again on day nine.' );
		$this->store()->record_check( $this->store()->sessions_of_post( $this->post_id )[0]['id'], '2025-11-20 00:00:00', true );
		$this->assertSame( '2025-11-20T00:00:00Z', $integrity->of_post( $this->post_id )['checked_at'], 'The oldest check speaks for the whole record.' );
	}

	public function test_a_run_stops_once_its_time_is_spent_and_the_next_run_goes_on(): void {
		$this->session( 0, true );
		$this->session( 60000, true );
		$integrity = $this->integrity();

		$this->assertSame( 0, $integrity->run( self::NOW + 120000, 0.0 ) );
		$this->assertSame( 2, $integrity->of_post( $this->post_id )['unchecked'] );
		$this->assertSame( 2, $integrity->run( self::NOW + 120000 ) );
		$this->assertSame( 0, $integrity->of_post( $this->post_id )['unchecked'] );
	}

	public function test_the_checks_run_hourly_until_the_plugin_is_deactivated(): void {
		$store    = $this->store();
		$sessions = $this->sessions();
		$feature  = new RecordingFeature( $store, $sessions, new Deletions( $store ), new Integrity( $store, $sessions ), $this->settings(), $this->preferences() );
		wp_clear_scheduled_hook( Integrity::HOOK );

		$feature->schedule_integrity_checks();

		$this->assertIsInt( wp_next_scheduled( Integrity::HOOK ) );
		$this->assertSame( 'hourly', wp_get_schedule( Integrity::HOOK ) );

		$feature->unschedule_integrity_checks();

		$this->assertFalse( wp_next_scheduled( Integrity::HOOK ) );
	}

	/**
	 * Starts a session on the test post, and closes it if asked.
	 *
	 * @param int  $offset Milliseconds after NOW.
	 * @param bool $close  Whether to close it.
	 * @return int Session ID.
	 */
	private function session( int $offset, bool $close ): int {
		$started = $this->sessions()->start( $this->post_id, $this->author, '', 1, self::NOW + $offset );
		$this->assertIsArray( $started );
		if ( $close ) {
			$row = $this->store()->session( $started['session'] );
			$this->assertNotNull( $row );
			$this->assertTrue( $this->sessions()->close( $row, 0, null, self::NOW + $offset + 1000 ) );
		}

		return $started['session'];
	}

	/**
	 * Integrity service.
	 */
	private function integrity(): Integrity {
		return new Integrity( $this->store(), $this->sessions() );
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
