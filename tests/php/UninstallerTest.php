<?php
/**
 * Tests for the data removal when the plugin is deleted.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Badge\BadgeSettings;
use Nibtrace\Badge\FactsPriming;
use Nibtrace\Database\Schema;
use Nibtrace\Database\SchemaError;
use Nibtrace\Lifecycle\Uninstaller;
use Nibtrace\Plugin;
use Nibtrace\Recording\Integrity;
use Nibtrace\Settings\Preferences;
use Nibtrace\Settings\Settings;
use Nibtrace\Sharing\RateLimit;

/**
 * @covers \Nibtrace\Lifecycle\Uninstaller
 */
final class UninstallerTest extends TestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	public function tear_down(): void {
		parent::tear_down();
		// The single-site tests drop real tables, and that DDL commits the test transaction.
		// Put the site back after the rollback: no stored settings, tables installed.
		delete_option( Settings::OPTION );
		delete_option( BadgeSettings::OPTION );
		$this->schema()->install();
	}

	/**
	 * @group ms-excluded
	 */
	public function test_data_is_kept_unless_the_site_chose_deletion(): void {
		$this->use_real_tables();
		$user_id = $this->author_with_preferences();
		$this->choose_deletion( false );
		update_option( BadgeSettings::OPTION, array( 'enabled' => true ) );

		$this->uninstaller()->run();

		$this->assertTrue( ( new BadgeSettings( $this->settings() ) )->get()['enabled'], 'The badge settings stay too.' );
		$this->assertTrue( $this->table_exists( $this->schema()->table_names()['batches'] ) );
		$this->assertSame(
			array(
				'post_types'               => array( 'post' ),
				'delete_data_on_uninstall' => false,
				'welcome_dismissed'        => false,
			),
			get_option( Settings::OPTION, 'deleted' )
		);
		$this->assertTrue( $this->preferences()->get( $user_id )['recording'] );
	}

	public function test_the_scheduled_events_go_even_when_the_data_is_kept(): void {
		wp_clear_scheduled_hook( Integrity::HOOK );
		wp_schedule_event( time() + 3600, 'hourly', Integrity::HOOK );
		$this->assertIsInt( wp_next_scheduled( Integrity::HOOK ) );
		wp_schedule_single_event( time() + 10, FactsPriming::HOOK, array( 123 ) );
		$this->assertIsInt( wp_next_scheduled( FactsPriming::HOOK, array( 123 ) ) );
		$this->choose_deletion( false );

		$this->uninstaller()->uninstall_current_site();

		$this->assertFalse( wp_next_scheduled( Integrity::HOOK ) );
		$this->assertFalse( wp_next_scheduled( FactsPriming::HOOK, array( 123 ) ), 'An event of one post goes too.' );
	}

	public function test_the_plugins_transients_go_even_when_the_data_is_kept(): void {
		set_transient( RateLimit::TRANSIENT_PREFIX . 'test', array( 'count' => 1 ), 600 );
		set_transient( 'other_plugin_transient', 'kept', 600 );
		$this->choose_deletion( false );

		$this->uninstaller()->uninstall_current_site();

		$this->assertFalse( get_transient( RateLimit::TRANSIENT_PREFIX . 'test' ) );
		$this->assertSame( 'kept', get_transient( 'other_plugin_transient' ) );
	}

	/**
	 * @group ms-excluded
	 */
	public function test_a_site_that_chose_deletion_loses_tables_settings_and_preferences(): void {
		$this->use_real_tables();
		$user_id = $this->author_with_preferences();
		$post_id = self::factory()->post->create();
		update_post_meta( $post_id, Plugin::POST_META_PREFIX . 'facts', '{}' );
		update_post_meta( $post_id, 'other_plugin_key', 'kept' );
		$this->choose_deletion( true );
		update_option( BadgeSettings::OPTION, array( 'enabled' => true ) );

		$this->uninstaller()->run();

		foreach ( $this->schema()->table_names() as $table ) {
			$this->assertFalse( $this->table_exists( $table ) );
		}
		// An explicit default bypasses the default registered with the setting.
		$this->assertSame( 'deleted', get_option( Settings::OPTION, 'deleted' ) );
		$this->assertSame( 'deleted', get_option( BadgeSettings::OPTION, 'deleted' ), 'Every feature\'s option goes too.' );
		$this->assertSame( 0, $this->schema()->installed_version() );
		$this->assertFalse( $this->preferences()->get( $user_id )['recording'] );
		$this->assertSame( '', get_post_meta( $post_id, Plugin::POST_META_PREFIX . 'facts', true ), 'The plugin\'s post meta goes too.' );
		$this->assertSame( 'kept', get_post_meta( $post_id, 'other_plugin_key', true ) );
	}

	/**
	 * @group ms-excluded
	 */
	public function test_a_table_that_cannot_be_dropped_keeps_the_choice_for_a_retry(): void {
		$this->use_real_tables();
		$user_id = $this->author_with_preferences();
		$this->choose_deletion( true );
		$this->break_table_drop( $this->schema()->table_names()['sessions'] );

		$suppressed = $this->db()->suppress_errors();
		try {
			$this->uninstaller()->run();
			$this->fail( 'run() should have thrown.' );
		} catch ( SchemaError $error ) {
			$this->assertStringContainsString( $this->schema()->table_names()['sessions'], $error->getMessage() );
		} finally {
			$this->db()->suppress_errors( $suppressed );
		}

		$this->assertTrue( $this->settings()->deletes_data_on_uninstall(), 'The choice stays, so deleting the plugin again retries.' );
		$this->assertSame( Schema::VERSION, $this->schema()->installed_version() );
		$this->assertTrue( $this->preferences()->get( $user_id )['recording'] );
	}

	/**
	 * @group ms-excluded
	 */
	public function test_the_uninstall_entry_point_runs_the_uninstaller(): void {
		$this->use_real_tables();
		$this->choose_deletion( true );

		$this->assertTrue( uninstall_plugin( self::PLUGIN_BASENAME ) );

		$this->assertFalse( $this->table_exists( $this->schema()->table_names()['sessions'] ) );
		$this->assertSame( 'deleted', get_option( Settings::OPTION, 'deleted' ) );
	}

	/**
	 * @group ms-required
	 */
	public function test_every_site_of_the_network_follows_its_own_choice(): void {
		$this->activate_for_network();
		$deleting = self::factory()->blog->create();
		$keeping  = self::factory()->blog->create();
		$user_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->turn_recording_on( $user_id );

		$tables  = array();
		$choices = array(
			$deleting => true,
			$keeping  => false,
		);
		foreach ( $choices as $site_id => $delete_data ) {
			switch_to_blog( $site_id );
			$this->choose_deletion( $delete_data );
			$this->turn_recording_on( $user_id );
			$tables[ $site_id ] = $this->schema()->table_names()['sessions'];
			restore_current_blog();
		}

		$this->uninstaller()->run();

		switch_to_blog( $deleting );
		$this->assertFalse( $this->table_exists( $tables[ $deleting ] ) );
		$this->assertFalse( $this->preferences()->get( $user_id )['recording'] );
		$this->assertSame( 'deleted', get_option( Settings::OPTION, 'deleted' ) );
		restore_current_blog();

		switch_to_blog( $keeping );
		$this->assertTrue( $this->table_exists( $tables[ $keeping ] ) );
		$this->assertTrue( $this->preferences()->get( $user_id )['recording'] );
		$this->assertFalse( $this->settings()->deletes_data_on_uninstall() );
		$this->assertNotSame( 'deleted', get_option( Settings::OPTION, 'deleted' ), 'The keeping site keeps its settings.' );
		restore_current_blog();

		$this->assertTrue( $this->table_exists( $this->schema()->table_names()['sessions'] ), 'The main site made no choice and keeps its data.' );
		$this->assertTrue( $this->preferences()->get( $user_id )['recording'] );
	}

	/**
	 * @group ms-required
	 */
	public function test_every_page_of_sites_is_visited(): void {
		$this->activate_for_network();
		$tables = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$site_id = self::factory()->blog->create();
			switch_to_blog( $site_id );
			$this->choose_deletion( true );
			$tables[] = $this->schema()->table_names()['sessions'];
			restore_current_blog();
		}

		( new Uninstaller( $this->schema(), $this->settings(), $this->preferences(), 1 ) )->run();

		foreach ( $tables as $table ) {
			$this->assertFalse( $this->table_exists( $table ) );
		}
	}

	/**
	 * Stores the site's choice about its data.
	 *
	 * @param bool $delete_data Whether to delete the data on uninstall.
	 */
	private function choose_deletion( bool $delete_data ): void {
		update_option(
			Settings::OPTION,
			array(
				'post_types'               => array( 'post' ),
				'delete_data_on_uninstall' => $delete_data,
			)
		);
	}

	/**
	 * Creates an author with recording on.
	 */
	private function author_with_preferences(): int {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->turn_recording_on( $user_id );

		return $user_id;
	}

	/**
	 * Turns recording on for a user on the current site.
	 *
	 * @param int $user_id User ID.
	 */
	private function turn_recording_on( int $user_id ): void {
		$result = $this->preferences()->update(
			$user_id,
			array(
				'accept_recording_notice' => Preferences::RECORDING_NOTICE,
				'recording'               => true,
			)
		);
		$this->assertIsArray( $result );
	}

	/**
	 * Returns the uninstaller with fresh dependencies.
	 */
	private function uninstaller(): Uninstaller {
		return new Uninstaller( $this->schema(), $this->settings(), $this->preferences() );
	}
}
