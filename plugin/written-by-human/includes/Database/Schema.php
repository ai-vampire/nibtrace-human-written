<?php
/**
 * The plugin's custom tables (PLAN.md section 6).
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Creates, upgrades and removes the tables of the current site.
 *
 * The tables are defined declaratively and applied with dbDelta(); the stored schema version
 * decides whether a site needs the upgrade. Table names use the database object's current
 * prefix, so every method works on whichever site is switched to.
 */
final class Schema {

	/**
	 * Version of the table definitions below. Raise it with every change to them.
	 *
	 * 2 (M4): sessions keep the time and the result of their last integrity check.
	 */
	public const VERSION = 2;

	/**
	 * Option holding the schema version installed on the current site.
	 */
	public const VERSION_OPTION = 'written_by_human_schema_version';

	/**
	 * Option that one request holds while it upgrades the tables of the current site.
	 */
	public const LOCK_OPTION = 'written_by_human_schema_lock';

	/**
	 * A lock older than this was left by a request that died, and is taken over.
	 */
	private const LOCK_SECONDS = 600;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db WordPress's database object.
	 */
	public function __construct( private readonly \wpdb $db ) {
	}

	/**
	 * Returns the table names of the current site.
	 *
	 * @return array{sessions: string, batches: string, shares: string}
	 */
	public function table_names(): array {
		return array(
			'sessions' => $this->db->prefix . 'wbhuman_sessions',
			'batches'  => $this->db->prefix . 'wbhuman_batches',
			'shares'   => $this->db->prefix . 'wbhuman_shares',
		);
	}

	/**
	 * Returns the schema version installed on the current site, 0 when none is.
	 */
	public function installed_version(): int {
		$version = get_option( self::VERSION_OPTION, 0 );

		return is_numeric( $version ) ? (int) $version : 0;
	}

	/**
	 * Creates or upgrades the tables of the current site, then records the schema version.
	 *
	 * @return array<string> Changes reported by dbDelta(); empty when nothing changed.
	 * @throws SchemaError When a table is missing afterwards; the version is then left unchanged.
	 */
	public function install(): array {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$changes = dbDelta( $this->create_statements() );
		$this->assert_tables_exist();
		update_option( self::VERSION_OPTION, self::VERSION );

		return $changes;
	}

	/**
	 * Installs the tables when the current site has an older schema version or none.
	 *
	 * A newer stored version (after a downgrade of the plugin) is left alone. Only one request
	 * upgrades at a time: after an update, requests arriving together would otherwise each run
	 * dbDelta(), and the later ones fail to add the columns the first one added. A request that
	 * finds the lock taken carries on, and a later request checks the version again.
	 *
	 * @throws SchemaError When the installation fails.
	 */
	public function maybe_upgrade(): void {
		if ( $this->installed_version() >= self::VERSION || ! $this->lock() ) {
			return;
		}
		try {
			$this->install();
		} finally {
			$this->unlock();
		}
	}

	/**
	 * Removes the tables and the schema version of the current site.
	 *
	 * Every table is attempted. The schema version is deleted only when all of them are gone,
	 * so a failed removal stays visible and can be repeated.
	 *
	 * @throws SchemaError When a table cannot be dropped.
	 * @throws \LogicException When a statement cannot be prepared, which only a WordPress
	 *                         without identifier placeholders (before 6.2) would cause.
	 */
	public function drop(): void {
		$failures = array();
		foreach ( $this->table_names() as $table ) {
			$statement = $this->db->prepare( 'DROP TABLE IF EXISTS %i', $table );
			if ( null === $statement ) {
				throw new \LogicException( 'Could not prepare a DROP TABLE statement for a plugin table.' );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- Removes the plugin's own table; prepared above.
			if ( false === $this->db->query( $statement ) ) {
				$failures[] = sprintf( '%1$s (%2$s)', $table, $this->db->last_error );
			}
		}

		if ( array() !== $failures ) {
			throw new SchemaError( sprintf( 'Could not drop the tables %s.', esc_html( implode( ', ', $failures ) ) ) );
		}
		delete_option( self::VERSION_OPTION );
	}

	/**
	 * Takes the upgrade lock of the current site. Inserting the option succeeds for one request
	 * only, as WP_Upgrader::create_lock() does it; a stale lock is taken over by the one request
	 * whose update still finds the stale value.
	 *
	 * @throws \LogicException When a statement cannot be prepared.
	 */
	private function lock(): bool {
		$now    = time();
		$insert = $this->db->prepare( "INSERT IGNORE INTO %i ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", $this->db->options, self::LOCK_OPTION, (string) $now );
		$read   = $this->db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->db->options, self::LOCK_OPTION );
		if ( null === $insert || null === $read ) {
			throw new \LogicException( 'Could not prepare the schema upgrade lock.' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- An atomic lock needs the raw insert; prepared above.
		if ( 1 === $this->db->query( $insert ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The lock is never cached; prepared above.
		$since = $this->db->get_var( $read );
		if ( ! is_numeric( $since ) || (int) $since > $now - self::LOCK_SECONDS ) {
			return false;
		}
		$take_over = $this->db->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $this->db->options, (string) $now, self::LOCK_OPTION, (string) $since );
		if ( null === $take_over ) {
			throw new \LogicException( 'Could not prepare the schema upgrade lock.' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- An atomic take-over needs the raw update; prepared above.
		return 1 === $this->db->query( $take_over );
	}

	/**
	 * Releases the upgrade lock of the current site.
	 */
	private function unlock(): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The lock is never cached.
		$this->db->delete( $this->db->options, array( 'option_name' => self::LOCK_OPTION ) );
	}

	/**
	 * Throws when one of the tables cannot be described after dbDelta().
	 *
	 * DESCRIBE also sees temporary tables, which the WordPress test suite creates instead of
	 * real ones.
	 *
	 * @throws SchemaError When a table is missing.
	 */
	private function assert_tables_exist(): void {
		$suppressed = $this->db->suppress_errors();
		try {
			foreach ( $this->table_names() as $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checks the plugin's own table right after creating it.
				$columns = $this->db->get_results( $this->db->prepare( 'DESCRIBE %i', $table ) );
				if ( array() === $columns ) {
					throw new SchemaError(
						sprintf(
							'The table %1$s does not exist after dbDelta(). Database error: %2$s',
							$table,
							'' !== $this->db->last_error ? $this->db->last_error : 'none reported'
						)
					);
				}
			}
		} finally {
			$this->db->suppress_errors( $suppressed );
		}
	}

	/**
	 * Returns the CREATE TABLE statements in the exact layout dbDelta() parses.
	 *
	 * Times are UTC. Hashes are lowercase hexadecimal SHA-256. Payloads and checkpoints are
	 * binary, with an encoding flag saying whether they are compressed. A session's sound column
	 * is null until its first integrity check, then 1 when the check passed and 0 when it failed.
	 *
	 * @return list<string>
	 */
	private function create_statements(): array {
		$tables  = $this->table_names();
		$charset = $this->db->get_charset_collate();

		return array(
			"CREATE TABLE {$tables['sessions']} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
post_id bigint(20) unsigned NOT NULL,
user_id bigint(20) unsigned NOT NULL,
editor varchar(20) NOT NULL,
previous_session_id bigint(20) unsigned DEFAULT NULL,
notice_version smallint(5) unsigned NOT NULL,
collaborative tinyint(1) unsigned NOT NULL DEFAULT 0,
started_at datetime NOT NULL,
ended_at datetime DEFAULT NULL,
active_ms bigint(20) unsigned NOT NULL DEFAULT 0,
start_hash char(64) NOT NULL,
end_hash char(64) DEFAULT NULL,
client_end_hash char(64) DEFAULT NULL,
checkpoint longblob DEFAULT NULL,
checkpoint_encoding tinyint(3) unsigned NOT NULL DEFAULT 0,
rhythm text DEFAULT NULL,
checked_at datetime DEFAULT NULL,
sound tinyint(1) unsigned DEFAULT NULL,
PRIMARY KEY  (id),
KEY post_user (post_id,user_id),
KEY user_id (user_id),
KEY open_sessions (ended_at,started_at),
KEY integrity_checks (checked_at)
) {$charset};",
			"CREATE TABLE {$tables['batches']} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
session_id bigint(20) unsigned NOT NULL,
seq int(10) unsigned NOT NULL,
received_ms bigint(20) unsigned NOT NULL,
payload longblob NOT NULL,
payload_encoding tinyint(3) unsigned NOT NULL DEFAULT 0,
previous_hash char(64) NOT NULL,
hash char(64) NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY session_seq (session_id,seq)
) {$charset};",
			"CREATE TABLE {$tables['shares']} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
post_id bigint(20) unsigned NOT NULL,
creator_id bigint(20) unsigned NOT NULL,
token_hash char(64) NOT NULL,
created_at datetime NOT NULL,
expires_at datetime DEFAULT NULL,
revoked_at datetime DEFAULT NULL,
replay tinyint(1) unsigned NOT NULL DEFAULT 0,
last_opened_at datetime DEFAULT NULL,
PRIMARY KEY  (id),
UNIQUE KEY token_hash (token_hash),
KEY post_id (post_id),
KEY creator_id (creator_id)
) {$charset};",
		);
	}
}
