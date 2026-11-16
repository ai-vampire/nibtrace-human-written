<?php
/**
 * Tests for activation, upgrades on load, and new and deleted network sites.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Database\Schema;
use WrittenByHuman\Database\SchemaError;
use WrittenByHuman\Lifecycle\SiteLifecycle;
use WrittenByHuman\Settings\Preferences;
use WrittenByHuman\Settings\Settings;

/**
 * @covers \WrittenByHuman\Lifecycle\SiteLifecycle
 */
final class SiteLifecycleTest extends TestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
	}

	public function tear_down(): void {
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_the_plugin_registers_its_activation_hook(): void {
		$this->assertNotFalse( has_action( 'activate_' . self::PLUGIN_BASENAME ) );
	}

	public function test_activation_creates_the_missing_tables_of_the_current_site(): void {
		$this->use_real_tables();
		$schema = $this->schema();
		$schema->drop();
		$this->assertFalse( $this->table_exists( $schema->table_names()['batches'] ) );

		try {
			$this->lifecycle()->activate();

			foreach ( $schema->table_names() as $table ) {
				$this->assertTrue( $this->table_exists( $table ) );
			}
			$this->assertSame( Schema::VERSION, $schema->installed_version() );
		} finally {
			$schema->install();
		}
	}

	public function test_activation_fails_when_a_table_cannot_be_created(): void {
		$schema = $this->schema();
		delete_option( Schema::VERSION_OPTION );
		$this->hide_table( $schema->table_names()['shares'] );

		try {
			$this->lifecycle()->activate();
			$this->fail( 'activate() should have thrown, so that WordPress leaves the plugin inactive.' );
		} catch ( SchemaError $error ) {
			$this->assertStringContainsString( $schema->table_names()['shares'], $error->getMessage() );
		}

		$this->assertSame( 0, $schema->installed_version() );
	}

	public function test_a_failed_upgrade_is_logged_reported_to_administrators_and_retried(): void {
		$schema = $this->schema();
		delete_option( Schema::VERSION_OPTION );
		$this->hide_table( $schema->table_names()['sessions'] );
		$lifecycle = $this->lifecycle();

		$warnings = $this->capture_warnings( array( $lifecycle, 'upgrade_schema' ) );

		$this->assertCount( 1, $warnings );
		$this->assertStringContainsString( $schema->table_names()['sessions'], $warnings[0] );
		$this->assertSame( 0, $schema->installed_version(), 'The version stays unset so the next load retries.' );

		set_current_screen( 'plugins' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		$lifecycle->show_schema_error();
		$notice = (string) ob_get_clean();
		$this->assertStringContainsString( 'could not create its database tables', $notice );
		$this->assertStringContainsString( $schema->table_names()['sessions'], $notice );
		$this->assertStringContainsString( 'is-dismissible', $notice );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		$lifecycle->show_schema_error();
		$this->assertSame( '', ob_get_clean() );

		set_current_screen( 'dashboard' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		$lifecycle->show_schema_error();
		$this->assertSame( '', ob_get_clean(), 'The notice stays on the Plugins screens and the plugin settings.' );
	}

	/**
	 * @group ms-required
	 */
	public function test_a_new_site_gets_the_tables_when_the_plugin_is_network_active(): void {
		$this->activate_for_network();

		$site_id = self::factory()->blog->create();

		switch_to_blog( $site_id );
		$this->assertTrue( $this->table_exists( $this->schema()->table_names()['sessions'] ) );
		$this->assertSame( Schema::VERSION, $this->schema()->installed_version() );
		restore_current_blog();
	}

	/**
	 * @group ms-required
	 */
	public function test_a_new_site_gets_no_tables_while_the_plugin_is_active_elsewhere_only(): void {
		update_site_option( 'active_sitewide_plugins', array() );

		$site_id = self::factory()->blog->create();

		switch_to_blog( $site_id );
		$this->assertFalse( $this->table_exists( $this->schema()->table_names()['sessions'] ) );
		$this->assertSame( 0, $this->schema()->installed_version() );
		restore_current_blog();
	}

	/**
	 * @group ms-required
	 */
	public function test_a_new_site_follows_the_activation_of_its_own_network(): void {
		$this->activate_for_network();
		$other_network = self::factory()->network->create();

		$site_id = self::factory()->blog->create( array( 'network_id' => $other_network ) );

		switch_to_blog( $site_id );
		$this->assertFalse( $this->table_exists( $this->schema()->table_names()['sessions'] ), 'The plugin is active on the current network only.' );
		restore_current_blog();
	}

	/**
	 * The site's choice for uninstalling, which site deletion ignores.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function uninstall_choices(): array {
		return array(
			'chose deletion'   => array( true ),
			'kept the default' => array( false ),
		);
	}

	/**
	 * @group ms-required
	 * @dataProvider uninstall_choices
	 *
	 * @param bool $delete_data The site's choice for uninstalling.
	 */
	public function test_deleting_a_site_always_removes_its_data( bool $delete_data ): void {
		[ $site_id, $user_id, $tables, $meta_key ] = $this->site_with_data( $delete_data );

		wp_delete_site( $site_id );

		foreach ( $tables as $table ) {
			$this->assertFalse( $this->table_exists( $table ) );
		}
		$this->assertSame( '', get_user_meta( $user_id, $meta_key, true ) );
	}

	/**
	 * Creates a site with the plugin's tables, one user's preferences and the given choice.
	 *
	 * @param bool $delete_data Whether the site chose to delete its data.
	 * @return array{int, int, array<string, string>, string} Site ID, user ID, tables, preference meta key.
	 */
	private function site_with_data( bool $delete_data ): array {
		$this->activate_for_network();
		$site_id = self::factory()->blog->create();
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );

		switch_to_blog( $site_id );
		update_option(
			Settings::OPTION,
			array(
				'post_types'               => array( 'post' ),
				'delete_data_on_uninstall' => $delete_data,
			)
		);
		$this->preferences()->update(
			$user_id,
			array(
				'accept_recording_notice' => Preferences::RECORDING_NOTICE,
				'recording'               => true,
			)
		);
		$tables   = $this->schema()->table_names();
		$meta_key = $this->db()->get_blog_prefix() . Preferences::OPTION;
		restore_current_blog();

		$this->assertNotSame( '', get_user_meta( $user_id, $meta_key, true ) );

		return array( $site_id, $user_id, $tables, $meta_key );
	}

	/**
	 * Returns the lifecycle service with fresh dependencies.
	 */
	private function lifecycle(): SiteLifecycle {
		return new SiteLifecycle( $this->schema(), $this->preferences() );
	}
}
