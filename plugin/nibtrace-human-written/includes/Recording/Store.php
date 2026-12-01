<?php
/**
 * Database access for sessions and batches.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Recording;

use Nibtrace\Database\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the session and batch tables of the current site (PLAN.md section 6).
 *
 * Batch payloads are the exact bytes that were hashed, stored compressed when zlib is there,
 * with an encoding flag. Every query goes through $wpdb->prepare() or $wpdb->insert().
 *
 * @phpstan-type SessionRow array{id: int, post_id: int, user_id: int, started_at: string, ended_at: string|null, start_hash: string}
 * @phpstan-type BatchRow array{seq: int, received_ms: int, payload: string, previous_hash: string, hash: string}
 */
final class Store {

	/**
	 * Encoding flag of an uncompressed payload.
	 */
	private const RAW = 0;

	/**
	 * Encoding flag of a payload compressed with gzdeflate().
	 */
	private const DEFLATE = 1;

	/**
	 * Constructor.
	 *
	 * @param \wpdb  $db     WordPress's database object.
	 * @param Schema $schema Table names.
	 */
	public function __construct( private readonly \wpdb $db, private readonly Schema $schema ) {
	}

	/**
	 * Creates a session row.
	 *
	 * @param int      $post_id        Post ID.
	 * @param int      $user_id        User ID.
	 * @param int|null $previous_id    The post's latest earlier session, if any.
	 * @param int      $notice_version Recording notice version the user accepted.
	 * @param string   $start_hash     Hash of the start projection, the anchor of the chain.
	 * @param string   $started_at     Start time, UTC "Y-m-d H:i:s".
	 * @throws StoreError When the row cannot be written.
	 */
	public function create_session( int $post_id, int $user_id, ?int $previous_id, int $notice_version, string $start_hash, string $started_at ): int {
		$row = array(
			'post_id'        => $post_id,
			'user_id'        => $user_id,
			'editor'         => 'block',
			'notice_version' => $notice_version,
			'started_at'     => $started_at,
			'start_hash'     => $start_hash,
		);
		if ( null !== $previous_id ) {
			$row['previous_session_id'] = $previous_id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table.
		if ( false === $this->db->insert( $this->table( 'sessions' ), $row ) ) {
			throw new StoreError( 'Could not create a session: ' . esc_html( $this->db->last_error ) );
		}

		return (int) $this->db->insert_id;
	}

	/**
	 * Reads a session.
	 *
	 * @param int $session_id Session ID.
	 * @return array<mixed>|null
	 * @phpstan-return SessionRow|null
	 */
	public function session( int $session_id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; sessions change on every request.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT id, post_id, user_id, started_at, ended_at, start_hash FROM %i WHERE id = %d', $this->table( 'sessions' ), $session_id ), ARRAY_A );

		return is_array( $row ) ? $this->session_row( $row ) : null;
	}

	/**
	 * Lists the sessions of a post, oldest first.
	 *
	 * @param int $post_id Post ID.
	 * @return list<array<mixed>>
	 * @phpstan-return list<SessionRow>
	 */
	public function sessions_of_post( int $post_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT id, post_id, user_id, started_at, ended_at, start_hash FROM %i WHERE post_id = %d ORDER BY started_at, id', $this->table( 'sessions' ), $post_id ), ARRAY_A );

		$sessions = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$sessions[] = $this->session_row( $row );
		}

		return $sessions;
	}

	/**
	 * Lists the open sessions of a user on the current site.
	 *
	 * @param int $user_id User ID.
	 * @return list<array<mixed>>
	 * @phpstan-return list<SessionRow>
	 */
	public function open_sessions_of_user( int $user_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT id, post_id, user_id, started_at, ended_at, start_hash FROM %i WHERE user_id = %d AND ended_at IS NULL', $this->table( 'sessions' ), $user_id ), ARRAY_A );

		$sessions = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$sessions[] = $this->session_row( $row );
		}

		return $sessions;
	}

	/**
	 * Lists open sessions of the current site, oldest first.
	 *
	 * @param int $limit Most sessions returned.
	 * @return list<array<mixed>>
	 * @phpstan-return list<SessionRow>
	 */
	public function open_sessions( int $limit ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT id, post_id, user_id, started_at, ended_at, start_hash FROM %i WHERE ended_at IS NULL ORDER BY started_at, id LIMIT %d', $this->table( 'sessions' ), $limit ), ARRAY_A );

		$sessions = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$sessions[] = $this->session_row( $row );
		}

		return $sessions;
	}

	/**
	 * Closes a session.
	 *
	 * @param int         $session_id Session ID.
	 * @param string      $ended_at   End time, UTC "Y-m-d H:i:s".
	 * @param string|null $client_end The browser's final projection hash, a cross-check.
	 * @param string|null $end_hash   Hash of the final projection, when the final state is known.
	 * @throws StoreError When the row cannot be written.
	 */
	public function close_session( int $session_id, string $ended_at, ?string $client_end, ?string $end_hash ): void {
		$fields = array( 'ended_at' => $ended_at );
		if ( null !== $client_end ) {
			$fields['client_end_hash'] = $client_end;
		}
		if ( null !== $end_hash ) {
			$fields['end_hash'] = $end_hash;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		if ( false === $this->db->update( $this->table( 'sessions' ), $fields, array( 'id' => $session_id ) ) ) {
			throw new StoreError( 'Could not close a session: ' . esc_html( $this->db->last_error ) );
		}
	}

	/**
	 * Reads a session's checkpoint bytes.
	 *
	 * @param int $session_id Session ID.
	 * @return string|null The checkpoint, or null when the session has none yet.
	 * @throws StoreError When the stored checkpoint cannot be decompressed.
	 */
	public function checkpoint( int $session_id ): ?string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; the checkpoint changes with every batch.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT checkpoint, checkpoint_encoding FROM %i WHERE id = %d', $this->table( 'sessions' ), $session_id ), ARRAY_A );
		if ( ! is_array( $row ) || null === $row['checkpoint'] ) {
			return null;
		}

		return $this->unpack( self::to_string( $row['checkpoint'] ), self::to_int( $row['checkpoint_encoding'] ), 'checkpoint' );
	}

	/**
	 * Stores a session's checkpoint with the active time it holds.
	 *
	 * @param int    $session_id Session ID.
	 * @param string $bytes      Checkpoint bytes.
	 * @param int    $active_ms  Active time of the session so far.
	 * @param bool   $only_open  Write only while the session is open, so a batch stored at the
	 *                           moment the session was closed cannot move its final checkpoint.
	 * @throws StoreError When the row cannot be written.
	 */
	public function save_checkpoint( int $session_id, string $bytes, int $active_ms, bool $only_open = false ): void {
		list( $packed, $encoding ) = $this->pack( $bytes );
		$where                     = array( 'id' => $session_id );
		$where_formats             = array( '%d' );
		if ( $only_open ) {
			// wpdb turns a null condition into IS NULL.
			$where['ended_at'] = null;
			$where_formats[]   = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$updated = $this->db->update(
			$this->table( 'sessions' ),
			array(
				'checkpoint'          => $packed,
				'checkpoint_encoding' => $encoding,
				'active_ms'           => $active_ms,
			),
			$where,
			array( '%s', '%d', '%d' ),
			$where_formats
		);
		if ( false === $updated ) {
			throw new StoreError( 'Could not store a checkpoint: ' . esc_html( $this->db->last_error ) );
		}
	}

	/**
	 * Lists the batches of a session after a sequence number, in order, with their bytes.
	 *
	 * @param int $session_id Session ID.
	 * @param int $after_seq  Sequence number the list starts after.
	 * @return list<array<mixed>>
	 * @phpstan-return list<BatchRow>
	 * @throws StoreError When a stored payload cannot be decompressed.
	 */
	public function batches_after( int $session_id, int $after_seq ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT seq, received_ms, payload, payload_encoding, previous_hash, hash FROM %i WHERE session_id = %d AND seq > %d ORDER BY seq', $this->table( 'batches' ), $session_id, $after_seq ), ARRAY_A );

		$batches = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$batches[] = $this->batch_row( $row );
		}

		return $batches;
	}

	/**
	 * Lists the posts that have sessions on the current site.
	 *
	 * @return list<int>
	 */
	public function posts_with_sessions(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT DISTINCT post_id FROM %i ORDER BY post_id', $this->table( 'sessions' ) ) );

		return array_map( array( self::class, 'to_int' ), $ids );
	}

	/**
	 * Finds, in one query, which of some posts have sessions on the current site.
	 *
	 * @param array<int> $post_ids Post IDs.
	 * @return list<int> The ones with sessions.
	 */
	public function posts_with_sessions_among( array $post_ids ): array {
		$post_ids = array_values( array_unique( array_filter( $post_ids, static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $post_ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; sessions change on every request.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT DISTINCT post_id FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $post_ids ), '%d' ) ) . ')', $this->table( 'sessions' ), ...$post_ids ) );

		return array_map( array( self::class, 'to_int' ), $ids );
	}

	/**
	 * Lists a user's sessions on the current site, oldest first, with what an export of them
	 * shows: the number of recorded changes is the number of batches after the start.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Most sessions returned.
	 * @param int $offset  Sessions skipped.
	 * @return list<array{id: int, post_id: int, started_at: string, ended_at: string|null, active_ms: int, notice_version: int, changes: int}>
	 */
	public function sessions_of_user( int $user_id, int $limit, int $offset ): array {
		$tables = $this->schema->table_names();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables; sessions change on every request.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT s.id, s.post_id, s.started_at, s.ended_at, s.active_ms, s.notice_version, ( SELECT COUNT(*) FROM %i b WHERE b.session_id = s.id AND b.seq > 0 ) AS changes FROM %i s WHERE s.user_id = %d ORDER BY s.started_at, s.id LIMIT %d OFFSET %d', $tables['batches'], $tables['sessions'], $user_id, $limit, $offset ), ARRAY_A );

		$sessions = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$sessions[] = array(
				'id'             => self::to_int( $row['id'] ),
				'post_id'        => self::to_int( $row['post_id'] ),
				'started_at'     => self::to_string( $row['started_at'] ),
				'ended_at'       => null === $row['ended_at'] ? null : self::to_string( $row['ended_at'] ),
				'active_ms'      => self::to_int( $row['active_ms'] ),
				'notice_version' => self::to_int( $row['notice_version'] ),
				'changes'        => self::to_int( $row['changes'] ),
			);
		}

		return $sessions;
	}

	/**
	 * Lists a user's sessions of one post, oldest first, with their active time and number of
	 * recorded changes: what a replay goes through.
	 *
	 * @param int $user_id User ID.
	 * @param int $post_id Post ID.
	 * @return list<array{id: int, started_at: string, ended_at: string|null, active_ms: int, changes: int}>
	 */
	public function sessions_of_user_on_post( int $user_id, int $post_id ): array {
		$tables = $this->schema->table_names();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables; sessions change on every request.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT s.id, s.started_at, s.ended_at, s.active_ms, ( SELECT COUNT(*) FROM %i b WHERE b.session_id = s.id AND b.seq > 0 ) AS changes FROM %i s WHERE s.user_id = %d AND s.post_id = %d ORDER BY s.started_at, s.id', $tables['batches'], $tables['sessions'], $user_id, $post_id ), ARRAY_A );

		$sessions = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$sessions[] = array(
				'id'         => self::to_int( $row['id'] ),
				'started_at' => self::to_string( $row['started_at'] ),
				'ended_at'   => null === $row['ended_at'] ? null : self::to_string( $row['ended_at'] ),
				'active_ms'  => self::to_int( $row['active_ms'] ),
				'changes'    => self::to_int( $row['changes'] ),
			);
		}

		return $sessions;
	}

	/**
	 * Goes through at most a number of a session's batches after a sequence number, in order.
	 * The rows are read at once, but a payload is restored only when its batch is taken, so a
	 * reader that stops early restores no more than it uses.
	 *
	 * @param int $session_id Session ID.
	 * @param int $after_seq  Sequence number the list starts after.
	 * @param int $limit      Most batches returned.
	 * @return \Generator<int, array<mixed>>
	 * @phpstan-return \Generator<int, BatchRow, mixed, void>
	 * @throws StoreError When the batches cannot be read, or the payload of a taken batch cannot
	 *                    be decompressed; a failed query must not look like the session's end.
	 */
	public function batches_page( int $session_id, int $after_seq, int $limit ): \Generator {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT seq, received_ms, payload, payload_encoding, previous_hash, hash FROM %i WHERE session_id = %d AND seq > %d ORDER BY seq LIMIT %d', $this->table( 'batches' ), $session_id, $after_seq, $limit ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $this->db->last_error ) {
			throw new StoreError( 'The batches of session ' . (int) $session_id . ' could not be read: ' . esc_html( $this->db->last_error ) );
		}

		foreach ( $rows as $row ) {
			yield $this->batch_row( $row );
		}
	}

	/**
	 * Lists the posts a user has sessions on, on the current site.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Most posts returned.
	 * @return list<int>
	 */
	public function posts_of_user( int $user_id, int $limit ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; sessions change on every request.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT DISTINCT post_id FROM %i WHERE user_id = %d ORDER BY post_id LIMIT %d', $this->table( 'sessions' ), $user_id, $limit ) );

		return array_map( array( self::class, 'to_int' ), $ids );
	}

	/**
	 * Lists the users who have sessions on the current site but whose account no longer
	 * exists: it was deleted while the plugin was not loaded, or on a network site the user
	 * had been removed from before.
	 *
	 * @param int $limit Most users returned.
	 * @return list<int>
	 */
	public function users_without_account( int $limit ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table joined with the users table; both change at any time.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT DISTINCT s.user_id FROM %i s LEFT JOIN %i u ON u.ID = s.user_id WHERE u.ID IS NULL ORDER BY s.user_id LIMIT %d', $this->table( 'sessions' ), $this->db->users, $limit ) );

		return array_map( array( self::class, 'to_int' ), $ids );
	}

	/**
	 * Deletes the record of a post: its sessions and their batches.
	 *
	 * @param int $post_id Post ID.
	 * @return int Number of sessions deleted.
	 * @throws StoreError When the rows cannot be deleted.
	 */
	public function delete_post_record( int $post_id ): int {
		$tables = $this->schema->table_names();

		return $this->delete_sessions(
			$this->db->prepare( 'DELETE b FROM %i b INNER JOIN %i s ON s.id = b.session_id WHERE s.post_id = %d', $tables['batches'], $tables['sessions'], $post_id ),
			$this->db->prepare( 'DELETE FROM %i WHERE post_id = %d', $tables['sessions'], $post_id ),
			'the record of a post'
		);
	}

	/**
	 * Deletes one user's sessions of a post and their batches. The other users' sessions are
	 * separate chains and stay intact.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID.
	 * @return int Number of sessions deleted.
	 * @throws StoreError When the rows cannot be deleted.
	 */
	public function delete_user_sessions_of_post( int $post_id, int $user_id ): int {
		$tables = $this->schema->table_names();

		return $this->delete_sessions(
			$this->db->prepare( 'DELETE b FROM %i b INNER JOIN %i s ON s.id = b.session_id WHERE s.post_id = %d AND s.user_id = %d', $tables['batches'], $tables['sessions'], $post_id, $user_id ),
			$this->db->prepare( 'DELETE FROM %i WHERE post_id = %d AND user_id = %d', $tables['sessions'], $post_id, $user_id ),
			'a user\'s record of a post'
		);
	}

	/**
	 * Closed sessions whose integrity was never checked or was last checked before a time: the
	 * ones never checked first (the database sorts nulls first), then the longest unchecked.
	 *
	 * @param string $before UTC time, "Y-m-d H:i:s".
	 * @param int    $limit  Most sessions returned.
	 * @return list<array<mixed>>
	 * @phpstan-return list<SessionRow>
	 */
	public function sessions_to_check( string $before, int $limit ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; checks change it.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT id, post_id, user_id, started_at, ended_at, start_hash FROM %i WHERE ended_at IS NOT NULL AND ( checked_at IS NULL OR checked_at < %s ) ORDER BY checked_at, id LIMIT %d', $this->table( 'sessions' ), $before, $limit ), ARRAY_A );

		$sessions = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$sessions[] = $this->session_row( $row );
		}

		return $sessions;
	}

	/**
	 * Stores the result of a session's integrity check.
	 *
	 * @param int    $session_id Session ID.
	 * @param string $checked_at UTC time of the check, "Y-m-d H:i:s".
	 * @param bool   $sound      Whether the check passed.
	 * @throws StoreError When the row cannot be written.
	 */
	public function record_check( int $session_id, string $checked_at, bool $sound ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$updated = $this->db->update(
			$this->table( 'sessions' ),
			array(
				'checked_at' => $checked_at,
				'sound'      => $sound ? 1 : 0,
			),
			array( 'id' => $session_id ),
			array( '%s', '%d' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			throw new StoreError( 'Could not store an integrity check: ' . esc_html( $this->db->last_error ) );
		}
	}

	/**
	 * The last integrity checks of a post's closed sessions, oldest session first.
	 *
	 * @param int $post_id Post ID.
	 * @return list<array{id: int, started_at: string, checked_at: string|null, sound: bool|null}>
	 */
	public function checks_of_post( int $post_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; checks change it.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT id, started_at, checked_at, sound FROM %i WHERE post_id = %d AND ended_at IS NOT NULL ORDER BY started_at, id', $this->table( 'sessions' ), $post_id ), ARRAY_A );

		$checks = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$checks[] = array(
				'id'         => self::to_int( $row['id'] ),
				'started_at' => self::to_string( $row['started_at'] ),
				'checked_at' => null === $row['checked_at'] ? null : self::to_string( $row['checked_at'] ),
				'sound'      => null === $row['sound'] ? null : 1 === self::to_int( $row['sound'] ),
			);
		}

		return $checks;
	}

	/**
	 * Lists the users who have sessions of a post on the current site.
	 *
	 * @param int $post_id Post ID.
	 * @return list<int>
	 */
	public function writers_of_post( int $post_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; sessions change on every request.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT DISTINCT user_id FROM %i WHERE post_id = %d', $this->table( 'sessions' ), $post_id ) );

		return array_map( array( self::class, 'to_int' ), $ids );
	}

	/**
	 * Counts one user's sessions of a post.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID.
	 */
	public function count_user_sessions_of_post( int $post_id, int $user_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; sessions change on every request.
		return self::to_int( $this->db->get_var( $this->db->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d AND user_id = %d', $this->table( 'sessions' ), $post_id, $user_id ) ) );
	}

	/**
	 * Whether one user has a session of a post that started at or before a time.
	 *
	 * @param int    $post_id Post ID.
	 * @param int    $user_id User ID.
	 * @param string $time    UTC time, "Y-m-d H:i:s".
	 */
	public function has_user_session_of_post_started_by( int $post_id, int $user_id, string $time ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; sessions change on every request.
		return null !== $this->db->get_var( $this->db->prepare( 'SELECT id FROM %i WHERE post_id = %d AND user_id = %d AND started_at <= %s LIMIT 1', $this->table( 'sessions' ), $post_id, $user_id, $time ) );
	}

	/**
	 * A value that changes whenever the record of a post changes: a batch is stored, or a
	 * session or batch is removed. Derived facts are stale when it differs.
	 *
	 * @param int $post_id Post ID.
	 */
	public function record_fingerprint( int $post_id ): string {
		$tables = $this->schema->table_names();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables; the record changes with every batch.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT COUNT(DISTINCT s.id) AS sessions, COUNT(b.id) AS batches, COALESCE(MAX(b.id), 0) AS last_batch, COUNT(s.ended_at) AS closed FROM %i s LEFT JOIN %i b ON b.session_id = s.id WHERE s.post_id = %d', $tables['sessions'], $tables['batches'], $post_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return '0:0:0:0';
		}

		return sprintf( '%d:%d:%d:%d', self::to_int( $row['sessions'] ), self::to_int( $row['batches'] ), self::to_int( $row['last_batch'] ), self::to_int( $row['closed'] ) );
	}

	/**
	 * Reads the last batch of a session.
	 *
	 * @param int $session_id Session ID.
	 * @return array{seq: int, hash: string, received_ms: int}|null
	 */
	public function last_batch( int $session_id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT seq, hash, received_ms FROM %i WHERE session_id = %d ORDER BY seq DESC LIMIT 1', $this->table( 'batches' ), $session_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'seq'         => self::to_int( $row['seq'] ),
			'hash'        => self::to_string( $row['hash'] ),
			'received_ms' => self::to_int( $row['received_ms'] ),
		);
	}

	/**
	 * Reads one batch with its payload bytes.
	 *
	 * @param int $session_id Session ID.
	 * @param int $seq        Sequence number.
	 * @return array<mixed>|null
	 * @phpstan-return BatchRow|null
	 * @throws StoreError When a stored payload cannot be decompressed.
	 */
	public function batch( int $session_id, int $seq ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT seq, received_ms, payload, payload_encoding, previous_hash, hash FROM %i WHERE session_id = %d AND seq = %d', $this->table( 'batches' ), $session_id, $seq ), ARRAY_A );

		return is_array( $row ) ? $this->batch_row( $row ) : null;
	}

	/**
	 * Lists the batches of a session in sequence order, with their payload bytes.
	 *
	 * @param int $session_id Session ID.
	 * @return list<array<mixed>>
	 * @phpstan-return list<BatchRow>
	 * @throws StoreError When a stored payload cannot be decompressed.
	 */
	public function batches( int $session_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT seq, received_ms, payload, payload_encoding, previous_hash, hash FROM %i WHERE session_id = %d ORDER BY seq', $this->table( 'batches' ), $session_id ), ARRAY_A );

		$batches = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$batches[] = $this->batch_row( $row );
		}

		return $batches;
	}

	/**
	 * Inserts a batch. A batch with the same session and sequence number already there makes
	 * the insert fail, which the unique key decides even for simultaneous requests.
	 *
	 * @param int    $session_id    Session ID.
	 * @param int    $seq           Sequence number.
	 * @param int    $received_ms   Server time of arrival, in milliseconds.
	 * @param string $bytes         Exact payload bytes.
	 * @param string $previous_hash Hash the batch follows.
	 * @param string $hash          Hash of the batch.
	 * @return bool False when the sequence number is taken.
	 * @throws StoreError When the row cannot be written for another reason.
	 */
	public function insert_batch( int $session_id, int $seq, int $received_ms, string $bytes, string $previous_hash, string $hash ): bool {
		list( $packed, $encoding ) = $this->pack( $bytes );

		$suppressed = $this->db->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table.
		$inserted = $this->db->insert(
			$this->table( 'batches' ),
			array(
				'session_id'       => $session_id,
				'seq'              => $seq,
				'received_ms'      => $received_ms,
				'payload'          => $packed,
				'payload_encoding' => $encoding,
				'previous_hash'    => $previous_hash,
				'hash'             => $hash,
			),
			array( '%d', '%d', '%d', '%s', '%d', '%s', '%s' )
		);
		$this->db->suppress_errors( $suppressed );

		if ( false !== $inserted ) {
			return true;
		}
		if ( null !== $this->batch( $session_id, $seq ) ) {
			return false;
		}

		throw new StoreError( 'Could not store a batch: ' . esc_html( $this->db->last_error ) );
	}

	/**
	 * Bytes stored for a post, compressed as stored: the measure of the per-post ceiling.
	 *
	 * @param int $post_id Post ID.
	 */
	public function stored_bytes( int $post_id ): int {
		$tables = $this->schema->table_names();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables; the total changes with every batch.
		$total = $this->db->get_var( $this->db->prepare( 'SELECT COALESCE(SUM(LENGTH(b.payload)), 0) FROM %i b JOIN %i s ON s.id = b.session_id WHERE s.post_id = %d', $tables['batches'], $tables['sessions'], $post_id ) );

		return is_numeric( $total ) ? (int) $total : 0;
	}

	/**
	 * Runs the two deletions of a set of sessions: their batches first, then the sessions. When
	 * the batches cannot be deleted, the sessions are left too, so the record stays whole and
	 * the deletion can be tried again.
	 *
	 * @param string|null $delete_batches  Prepared deletion of the batches.
	 * @param string|null $delete_sessions Prepared deletion of the sessions.
	 * @param string      $what            What is deleted, for the error message.
	 * @return int Number of sessions deleted.
	 * @throws StoreError When a query cannot be prepared or the rows cannot be deleted.
	 */
	private function delete_sessions( ?string $delete_batches, ?string $delete_sessions, string $what ): int {
		if ( null === $delete_batches || null === $delete_sessions ) {
			throw new StoreError( 'Could not prepare the deletion of ' . esc_html( $what ) . '.' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own tables; the caller prepared the query.
		if ( false === $this->db->query( $delete_batches ) ) {
			throw new StoreError( 'Could not delete the changes of ' . esc_html( $what ) . ': ' . esc_html( $this->db->last_error ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- The plugin's own table; the caller prepared the query.
		$sessions = $this->db->query( $delete_sessions );
		if ( false === $sessions ) {
			throw new StoreError( 'Could not delete ' . esc_html( $what ) . ': ' . esc_html( $this->db->last_error ) );
		}

		return (int) $sessions;
	}

	/**
	 * Name of one of the plugin's tables on the current site.
	 *
	 * @param 'sessions'|'batches'|'shares' $name Table key.
	 */
	private function table( string $name ): string {
		return $this->schema->table_names()[ $name ];
	}

	/**
	 * Types a session row.
	 *
	 * @param array<mixed> $row Raw row.
	 * @return array<mixed>
	 * @phpstan-return SessionRow
	 */
	private function session_row( array $row ): array {
		return array(
			'id'         => self::to_int( $row['id'] ),
			'post_id'    => self::to_int( $row['post_id'] ),
			'user_id'    => self::to_int( $row['user_id'] ),
			'started_at' => self::to_string( $row['started_at'] ),
			'ended_at'   => null === $row['ended_at'] ? null : self::to_string( $row['ended_at'] ),
			'start_hash' => self::to_string( $row['start_hash'] ),
		);
	}

	/**
	 * Types a batch row and restores its exact payload bytes.
	 *
	 * @param array<mixed> $row Raw row.
	 * @return array<mixed>
	 * @phpstan-return BatchRow
	 * @throws StoreError When the payload cannot be decompressed.
	 */
	private function batch_row( array $row ): array {
		return array(
			'seq'           => self::to_int( $row['seq'] ),
			'received_ms'   => self::to_int( $row['received_ms'] ),
			'payload'       => $this->unpack( self::to_string( $row['payload'] ), self::to_int( $row['payload_encoding'] ), 'batch' ),
			'previous_hash' => self::to_string( $row['previous_hash'] ),
			'hash'          => self::to_string( $row['hash'] ),
		);
	}

	/**
	 * Compresses bytes for storage when zlib is there.
	 *
	 * @param string $bytes Bytes.
	 * @return array{0: string, 1: int} The stored bytes and their encoding flag.
	 */
	private function pack( string $bytes ): array {
		$compressed = function_exists( 'gzdeflate' ) ? gzdeflate( $bytes, 6 ) : false;

		return false === $compressed ? array( $bytes, self::RAW ) : array( $compressed, self::DEFLATE );
	}

	/**
	 * Restores stored bytes.
	 *
	 * @param string $stored   Stored bytes.
	 * @param int    $encoding Encoding flag.
	 * @param string $what     What the bytes are, for the error message.
	 * @throws StoreError When the bytes cannot be decompressed.
	 */
	private function unpack( string $stored, int $encoding, string $what ): string {
		if ( self::DEFLATE !== $encoding ) {
			return $stored;
		}
		// A damaged stream makes gzinflate() warn and return false; the false is handled below.
		$inflated = function_exists( 'gzinflate' ) ? @gzinflate( $stored ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failure is reported as a StoreError.
		if ( false === $inflated ) {
			throw new StoreError( sprintf( 'A stored %s cannot be decompressed.', esc_html( $what ) ) );
		}

		return $inflated;
	}

	/**
	 * Reads an integer column; the database returns numbers as strings.
	 *
	 * @param mixed $value Column value.
	 */
	private static function to_int( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Reads a text or binary column.
	 *
	 * @param mixed $value Column value.
	 */
	private static function to_string( mixed $value ): string {
		return is_string( $value ) ? $value : ( is_numeric( $value ) ? (string) $value : '' );
	}
}
