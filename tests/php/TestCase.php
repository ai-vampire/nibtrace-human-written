<?php
/**
 * Base class for the plugin's tests.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Database\Schema;
use WrittenByHuman\Plugin;
use WrittenByHuman\Settings\Preferences;
use WrittenByHuman\Settings\Settings;

/**
 * Shared helpers on top of the WordPress test case.
 */
abstract class TestCase extends \WP_UnitTestCase {

	/**
	 * Basename of the plugin, as WordPress records it in the active plugin lists.
	 */
	protected const PLUGIN_BASENAME = 'written-by-human/written-by-human.php';

	/**
	 * Returns WordPress's database object.
	 */
	protected function db(): \wpdb {
		return Plugin::database();
	}

	/**
	 * Returns a schema service bound to the current database object.
	 */
	protected function schema(): Schema {
		return new Schema( $this->db() );
	}

	/**
	 * Returns a preferences service bound to the current database object.
	 */
	protected function preferences(): Preferences {
		return new Preferences( $this->db() );
	}

	/**
	 * Returns a settings service.
	 */
	protected function settings(): Settings {
		return new Settings();
	}

	/**
	 * Lets CREATE and DROP TABLE reach the real tables.
	 *
	 * The test suite rewrites them into temporary tables, which SHOW TABLES and SHOW INDEX do
	 * not list and which DROP TEMPORARY TABLE cannot remove when the table is real. DDL also
	 * commits the test's transaction, so such tests clean up after themselves.
	 */
	protected function use_real_tables(): void {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * Tells whether a table exists, real or temporary.
	 *
	 * @param string $table Table name.
	 */
	protected function table_exists( string $table ): bool {
		$db         = $this->db();
		$suppressed = $db->suppress_errors();
		$columns    = $db->get_results( $db->prepare( 'DESCRIBE %i', $table ) );
		$db->suppress_errors( $suppressed );

		return array() !== $columns;
	}

	/**
	 * Marks the plugin as active for the whole network.
	 */
	protected function activate_for_network(): void {
		$active                          = get_site_option( 'active_sitewide_plugins', array() );
		$active                          = is_array( $active ) ? $active : array();
		$active[ self::PLUGIN_BASENAME ] = time();
		update_site_option( 'active_sitewide_plugins', $active );
	}

	/**
	 * Makes DROP TABLE fail for one table, to exercise the removal error paths.
	 *
	 * @param string $table Table whose removal fails.
	 */
	protected function break_table_drop( string $table ): void {
		add_filter(
			'query',
			static function ( string $query ) use ( $table ): string {
				return str_starts_with( $query, 'DROP' ) && str_contains( $query, '`' . $table . '`' ) ? 'DROP TABLE broken syntax' : $query;
			},
			20
		);
	}

	/**
	 * Runs a callback and returns the E_USER_WARNING and E_USER_NOTICE messages it triggered.
	 *
	 * PHPUnit turns warnings and notices into exceptions, which would stop code that reports
	 * and then carries on, as wp_trigger_error() callers do.
	 *
	 * @param callable $callback Code to run.
	 * @return list<string>
	 */
	protected function capture_warnings( callable $callback ): array {
		$warnings = array();
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Captures the warnings under test.
			static function ( int $level, string $message ) use ( &$warnings ): bool {
				if ( E_USER_WARNING === $level || E_USER_NOTICE === $level ) {
					$warnings[] = $message;
				}
				return true;
			},
			E_USER_WARNING | E_USER_NOTICE
		);
		try {
			$callback();
		} finally {
			restore_error_handler();
		}

		return $warnings;
	}

	/**
	 * Makes the schema's check after dbDelta() miss one table, without any DDL.
	 *
	 * Schema::install() describes each table with a quoted identifier; dbDelta() describes
	 * them unquoted and is left alone, so it sees the table and changes nothing.
	 *
	 * @param string $table Table to hide.
	 */
	protected function hide_table( string $table ): void {
		add_filter(
			'query',
			static function ( string $query ) use ( $table ): string {
				return 'DESCRIBE `' . $table . '`' === $query ? 'DESCRIBE `' . $table . '_hidden_by_test`' : $query;
			}
		);
	}
}
