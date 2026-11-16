<?php
/**
 * Tests for the per-user preferences and the notice rules.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Settings\Preferences;

/**
 * @covers \WrittenByHuman\Settings\Preferences
 */
final class PreferencesTest extends TestCase {

	/**
	 * An author.
	 *
	 * @var int
	 */
	private int $user_id;

	public function set_up(): void {
		parent::set_up();
		$this->user_id = self::factory()->user->create( array( 'role' => 'author' ) );
	}

	public function test_everything_is_off_until_the_author_chooses(): void {
		$this->assertSame(
			array(
				'recording' => false,
				'rhythm'    => false,
				'notices'   => array(
					'recording' => null,
					'rhythm'    => null,
				),
			),
			$this->preferences()->get( $this->user_id )
		);
	}

	public function test_recording_cannot_be_turned_on_without_the_notice(): void {
		$result = $this->preferences()->update( $this->user_id, array( 'recording' => true ) );

		$this->assertWPError( $result );
		$this->assertSame( 'written_by_human_notice_required', $result->get_error_code() );
		$this->assertFalse( $this->preferences()->get( $this->user_id )['recording'] );
	}

	public function test_accepting_the_notice_and_turning_recording_on(): void {
		$result = $this->preferences()->update(
			$this->user_id,
			array(
				'accept_recording_notice' => Preferences::RECORDING_NOTICE,
				'recording'               => true,
			)
		);

		$this->assertIsArray( $result );
		$stored = $this->preferences()->get( $this->user_id );
		$this->assertTrue( $stored['recording'] );
		$this->assertSame( Preferences::RECORDING_NOTICE, $stored['notices']['recording']['version'] ?? null );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $stored['notices']['recording']['accepted_at'] ?? '' );
		$this->assertTrue( $this->preferences()->effective( $stored )['recording'] );
	}

	public function test_accepting_an_outdated_notice_is_refused_and_nothing_is_stored(): void {
		$result = $this->preferences()->update(
			$this->user_id,
			array(
				'accept_recording_notice' => Preferences::RECORDING_NOTICE + 1,
				'recording'               => true,
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'written_by_human_notice_outdated', $result->get_error_code() );
		$this->assertNull( $this->preferences()->get( $this->user_id )['notices']['recording'] );
	}

	public function test_rhythm_needs_recording_and_its_own_notice(): void {
		$without_recording = $this->preferences()->update(
			$this->user_id,
			array(
				'accept_rhythm_notice' => Preferences::RHYTHM_NOTICE,
				'rhythm'               => true,
			)
		);
		$this->assertWPError( $without_recording );
		$this->assertSame( 'written_by_human_recording_required', $without_recording->get_error_code() );

		$this->turn_recording_on();
		$without_notice = $this->preferences()->update( $this->user_id, array( 'rhythm' => true ) );
		$this->assertWPError( $without_notice );
		$this->assertSame( 'written_by_human_notice_required', $without_notice->get_error_code() );

		$this->preferences()->update(
			$this->user_id,
			array(
				'accept_rhythm_notice' => Preferences::RHYTHM_NOTICE,
				'rhythm'               => true,
			)
		);
		$this->assertTrue( $this->preferences()->get( $this->user_id )['rhythm'] );
	}

	public function test_turning_recording_off_turns_rhythm_off(): void {
		$this->turn_recording_on();
		$this->preferences()->update(
			$this->user_id,
			array(
				'accept_rhythm_notice' => Preferences::RHYTHM_NOTICE,
				'rhythm'               => true,
			)
		);

		$this->preferences()->update( $this->user_id, array( 'recording' => false ) );

		$stored = $this->preferences()->get( $this->user_id );
		$this->assertFalse( $stored['recording'] );
		$this->assertFalse( $stored['rhythm'] );
		$this->assertNotNull( $stored['notices']['recording'], 'The accepted notice stays on record.' );
	}

	public function test_a_feature_whose_accepted_notice_is_outdated_counts_as_off(): void {
		update_user_option(
			$this->user_id,
			Preferences::OPTION,
			array(
				'recording' => true,
				'rhythm'    => false,
				'notices'   => array(
					'recording' => array(
						'version'     => Preferences::RECORDING_NOTICE - 1,
						'accepted_at' => '2026-01-01T00:00:00Z',
					),
					'rhythm'    => null,
				),
			)
		);

		$stored = $this->preferences()->get( $this->user_id );

		$this->assertTrue( $stored['recording'] );
		$this->assertFalse( $this->preferences()->effective( $stored )['recording'] );
	}

	public function test_garbage_in_storage_reads_as_the_defaults(): void {
		update_user_option( $this->user_id, Preferences::OPTION, 'garbage' );

		$this->assertFalse( $this->preferences()->get( $this->user_id )['recording'] );
	}

	/**
	 * @group ms-required
	 */
	public function test_each_site_of_a_network_keeps_its_own_preferences(): void {
		$this->turn_recording_on();
		$site_id = self::factory()->blog->create();

		switch_to_blog( $site_id );
		$on_other_site = $this->preferences()->get( $this->user_id );
		restore_current_blog();

		$this->assertFalse( $on_other_site['recording'] );
		$this->assertTrue( $this->preferences()->get( $this->user_id )['recording'] );
	}

	/**
	 * @group ms-required
	 */
	public function test_deleting_a_sites_preferences_leaves_other_sites_alone(): void {
		$this->turn_recording_on();
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		$this->turn_recording_on();

		$this->preferences()->delete_all_on_current_site();

		$this->assertFalse( $this->preferences()->get( $this->user_id )['recording'] );
		restore_current_blog();
		$this->assertTrue( $this->preferences()->get( $this->user_id )['recording'] );
	}

	/**
	 * Accepts the recording notice and turns recording on for the test author.
	 */
	private function turn_recording_on(): void {
		$result = $this->preferences()->update(
			$this->user_id,
			array(
				'accept_recording_notice' => Preferences::RECORDING_NOTICE,
				'recording'               => true,
			)
		);
		$this->assertIsArray( $result );
	}
}
