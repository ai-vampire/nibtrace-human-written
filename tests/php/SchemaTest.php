<?php
/**
 * Tests for the plugin's tables on the database the environment runs (MariaDB in wp-env).
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Database\Schema;
use WrittenByHuman\Database\SchemaError;

/**
 * @covers \WrittenByHuman\Database\Schema
 */
final class SchemaTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		$this->use_real_tables();
	}

	public function tear_down(): void {
		// DDL commits the test transaction: leave the tables installed and empty for the next
		// test. The query filters of the test (a hidden table) must not reach this install.
		remove_all_filters( 'query' );
		$this->db()->delete( $this->db()->options, array( 'option_name' => Schema::LOCK_OPTION ) );
		$schema = $this->schema();
		$schema->install();
		foreach ( $schema->table_names() as $table ) {
			$this->db()->query( $this->db()->prepare( 'TRUNCATE TABLE %i', $table ) );
		}
		parent::tear_down();
	}

	public function test_install_creates_the_tables_with_their_keys(): void {
		$schema = $this->schema();
		$schema->drop();

		$schema->install();

		$tables = $schema->table_names();
		foreach ( $tables as $table ) {
			$this->assertSame( $table, $this->db()->get_var( $this->db()->prepare( 'SHOW TABLES LIKE %s', $this->db()->esc_like( $table ) ) ) );
		}
		$this->assertSame( array( 'session_id', 'seq' ), $this->index_columns( $tables['batches'], 'session_seq', true ) );
		$this->assertSame( array( 'token_hash' ), $this->index_columns( $tables['shares'], 'token_hash', true ) );
		$this->assertSame( array( 'post_id', 'user_id' ), $this->index_columns( $tables['sessions'], 'post_user', false ) );
		$this->assertSame( array( 'ended_at', 'started_at' ), $this->index_columns( $tables['sessions'], 'open_sessions', false ) );
		$this->assertSame( array( 'checked_at' ), $this->index_columns( $tables['sessions'], 'integrity_checks', false ) );
		$this->assertSame( 'longblob', $this->column_type( $tables['batches'], 'payload' ) );
		$this->assertSame( 'longblob', $this->column_type( $tables['sessions'], 'checkpoint' ) );
		$this->assertSame( Schema::VERSION, $schema->installed_version() );
	}

	public function test_a_second_install_reports_no_changes(): void {
		$schema = $this->schema();
		$schema->install();

		$this->assertSame( array(), $schema->install(), 'dbDelta() found a difference, so a definition does not match what the database reports.' );
	}

	public function test_a_session_cannot_hold_two_batches_with_the_same_sequence_number(): void {
		$table = $this->schema()->table_names()['batches'];
		$row   = array(
			'session_id'    => 7,
			'seq'           => 1,
			'received_ms'   => 1763200000000,
			'payload'       => '{}',
			'previous_hash' => str_repeat( 'a', 64 ),
			'hash'          => str_repeat( 'b', 64 ),
		);

		$this->assertSame( 1, $this->db()->insert( $table, $row ) );
		$suppressed = $this->db()->suppress_errors();
		$duplicate  = $this->db()->insert( $table, array( 'hash' => str_repeat( 'c', 64 ) ) + $row );
		$this->db()->suppress_errors( $suppressed );

		$this->assertFalse( $duplicate );
		$this->assertSame( 1, $this->db()->insert( $table, array( 'seq' => 2 ) + $row ) );
	}

	public function test_a_payload_keeps_arbitrary_bytes(): void {
		$table   = $this->schema()->table_names()['batches'];
		$payload = "\x00\xff\xfe\xc3\x28\xed\xa0\x80" . random_bytes( 256 ) . gzdeflate( str_repeat( 'Written by Human. ', 50 ) );

		$inserted = $this->db()->insert(
			$table,
			array(
				'session_id'       => 9,
				'seq'              => 1,
				'received_ms'      => 1763200000000,
				'payload'          => $payload,
				'payload_encoding' => 1,
				'previous_hash'    => str_repeat( 'a', 64 ),
				'hash'             => str_repeat( 'b', 64 ),
			)
		);

		$this->assertSame( 1, $inserted, $this->db()->last_error );
		$stored = $this->db()->get_var( $this->db()->prepare( 'SELECT payload FROM %i WHERE session_id = %d AND seq = %d', $table, 9, 1 ) );
		$this->assertSame( bin2hex( $payload ), bin2hex( (string) $stored ) );
	}

	public function test_maybe_upgrade_installs_when_no_version_is_stored(): void {
		$schema = $this->schema();
		$schema->drop();

		$schema->maybe_upgrade();

		$this->assertTrue( $this->table_exists( $schema->table_names()['sessions'] ) );
		$this->assertSame( Schema::VERSION, $schema->installed_version() );
	}

	public function test_an_upgrade_from_version_1_adds_the_integrity_check_columns(): void {
		$schema = $this->schema();
		$table  = $schema->table_names()['sessions'];
		$this->db()->query( $this->db()->prepare( 'ALTER TABLE %i DROP INDEX integrity_checks, DROP COLUMN checked_at, DROP COLUMN sound', $table ) );
		$this->assertSame( '', $this->column_type( $table, 'checked_at' ) );
		update_option( Schema::VERSION_OPTION, 1 );

		$schema->maybe_upgrade();

		$this->assertSame( 'datetime', $this->column_type( $table, 'checked_at' ) );
		$this->assertStringStartsWith( 'tinyint', $this->column_type( $table, 'sound' ) );
		$this->assertSame( array( 'checked_at' ), $this->index_columns( $table, 'integrity_checks', false ) );
		$this->assertSame( Schema::VERSION, $schema->installed_version() );
	}

	public function test_a_request_that_finds_the_upgrade_locked_leaves_it_to_the_holder(): void {
		$schema = $this->schema();
		update_option( Schema::VERSION_OPTION, 1 );
		$this->lock_upgrade( time() );

		$schema->maybe_upgrade();

		$this->assertSame( 1, $schema->installed_version(), 'Another request is upgrading; a later request checks again.' );
	}

	public function test_a_lock_left_by_a_request_that_died_is_taken_over_and_released(): void {
		$schema = $this->schema();
		update_option( Schema::VERSION_OPTION, 1 );
		$this->lock_upgrade( time() - 3600 );

		$schema->maybe_upgrade();

		$this->assertSame( Schema::VERSION, $schema->installed_version() );
		$this->assertNull( $this->db()->get_var( $this->db()->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->db()->options, Schema::LOCK_OPTION ) ) );
	}

	public function test_maybe_upgrade_leaves_a_current_site_alone(): void {
		$schema = $this->schema();
		$schema->drop();
		update_option( Schema::VERSION_OPTION, Schema::VERSION );

		$schema->maybe_upgrade();

		$this->assertFalse( $this->table_exists( $schema->table_names()['sessions'] ) );
	}

	public function test_drop_removes_the_tables_and_the_version(): void {
		$schema = $this->schema();

		$schema->drop();

		foreach ( $schema->table_names() as $table ) {
			$this->assertFalse( $this->table_exists( $table ) );
		}
		$this->assertSame( 0, $schema->installed_version() );
	}

	public function test_drop_reports_a_table_it_cannot_remove_and_keeps_the_version(): void {
		$schema = $this->schema();
		$this->break_table_drop( $schema->table_names()['sessions'] );

		$suppressed = $this->db()->suppress_errors();
		try {
			$schema->drop();
			$this->fail( 'drop() should have thrown.' );
		} catch ( SchemaError $error ) {
			$this->assertStringContainsString( $schema->table_names()['sessions'], $error->getMessage() );
		} finally {
			$this->db()->suppress_errors( $suppressed );
		}

		$this->assertSame( Schema::VERSION, $schema->installed_version(), 'The version stays while a table is left.' );
		$this->assertTrue( $this->table_exists( $schema->table_names()['sessions'] ) );
		$this->assertFalse( $this->table_exists( $schema->table_names()['batches'] ), 'The other tables are still removed.' );
	}

	public function test_install_throws_and_keeps_the_version_when_a_table_is_missing(): void {
		$schema = $this->schema();
		delete_option( Schema::VERSION_OPTION );
		$this->hide_table( $schema->table_names()['shares'] );

		try {
			$schema->install();
			$this->fail( 'install() should have thrown.' );
		} catch ( SchemaError $error ) {
			$this->assertStringContainsString( $schema->table_names()['shares'], $error->getMessage() );
		}

		$this->assertSame( 0, $schema->installed_version() );
	}

	/**
	 * Returns the columns of an index, in order, after checking whether it is unique.
	 *
	 * @param string $table  Table name.
	 * @param string $index  Index name.
	 * @param bool   $unique Expected uniqueness.
	 * @return list<string>
	 */
	private function index_columns( string $table, string $index, bool $unique ): array {
		$rows = $this->db()->get_results( $this->db()->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, $index ) );
		$this->assertNotEmpty( $rows, "Index {$index} is missing on {$table}." );

		$columns = array();
		foreach ( $rows as $row ) {
			$this->assertSame( $unique ? '0' : '1', (string) $row->Non_unique ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column name.
			$columns[ (int) $row->Seq_in_index ] = (string) $row->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column names.
		}
		ksort( $columns );

		return array_values( $columns );
	}

	/**
	 * Returns the type the database reports for a column.
	 *
	 * @param string $table  Table name.
	 * @param string $column Column name.
	 */
	private function column_type( string $table, string $column ): string {
		$row = $this->db()->get_row( $this->db()->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ) );

		return null === $row ? '' : strtolower( (string) $row->Type ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column name.
	}

	/**
	 * Stores the upgrade lock as a request that took it at the given time would.
	 *
	 * @param int $since Time the lock was taken.
	 */
	private function lock_upgrade( int $since ): void {
		$this->db()->insert(
			$this->db()->options,
			array(
				'option_name'  => Schema::LOCK_OPTION,
				'option_value' => (string) $since,
				'autoload'     => 'off',
			)
		);
	}
}
