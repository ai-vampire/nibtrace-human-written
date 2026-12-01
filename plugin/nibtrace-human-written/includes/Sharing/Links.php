<?php
/**
 * Database access for evidence links.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Sharing;

use Nibtrace\Database\Schema;
use Nibtrace\Recording\StoreError;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the evidence links of the current site (PLAN.md sections 6 and 8).
 *
 * A link's token is 32 random bytes, written as 64 hexadecimal characters. Only its SHA-256
 * is stored, so a link can be shown once, when it is created, and a lookup finds it through the
 * unique index on the hash. Times are UTC, "Y-m-d H:i:s".
 *
 * @phpstan-type LinkRow array{id: int, post_id: int, creator_id: int, token_hash: string, created_at: string, expires_at: string|null, revoked_at: string|null, replay: bool, last_opened_at: string|null}
 */
final class Links {

	/**
	 * Random bytes in a token.
	 */
	public const TOKEN_BYTES = 32;

	/**
	 * Query variable of the evidence page.
	 */
	public const QUERY_VAR = 'nibtrace_evidence';

	/**
	 * Columns read for a link.
	 */
	private const COLUMNS = 'id, post_id, creator_id, token_hash, created_at, expires_at, revoked_at, replay, last_opened_at';

	/**
	 * Constructor.
	 *
	 * @param \wpdb  $db     WordPress's database object.
	 * @param Schema $schema Table names.
	 */
	public function __construct( private readonly \wpdb $db, private readonly Schema $schema ) {
	}

	/**
	 * Creates a link. The token is returned here only; the table keeps its hash.
	 *
	 * @param int      $post_id         Post ID.
	 * @param int      $creator_id      User who creates the link.
	 * @param int|null $expires_in_days Days until the link expires, or null for no expiry.
	 * @param bool     $replay          Whether the link includes the replay.
	 * @param int      $now             Current time, seconds since the epoch.
	 * @return array{link: array<mixed>, token: string}
	 * @phpstan-return array{link: LinkRow, token: string}
	 * @throws StoreError When the link cannot be stored.
	 */
	public function create( int $post_id, int $creator_id, ?int $expires_in_days, bool $replay, int $now ): array {
		$token = bin2hex( random_bytes( self::TOKEN_BYTES ) );
		$row   = array(
			'post_id'    => $post_id,
			'creator_id' => $creator_id,
			'token_hash' => self::hash( $token ),
			'created_at' => gmdate( 'Y-m-d H:i:s', $now ),
			'replay'     => $replay ? 1 : 0,
		);
		if ( null !== $expires_in_days ) {
			$row['expires_at'] = gmdate( 'Y-m-d H:i:s', $now + $expires_in_days * DAY_IN_SECONDS );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The plugin's own table.
		if ( false === $this->db->insert( $this->table(), $row ) ) {
			throw new StoreError( 'Could not create an evidence link: ' . esc_html( $this->db->last_error ) );
		}
		$link = $this->find( (int) $this->db->insert_id );
		if ( null === $link ) {
			throw new StoreError( 'A new evidence link could not be read back.' );
		}

		return array(
			'link'  => $link,
			'token' => $token,
		);
	}

	/**
	 * Finds the link of a token. A token of the wrong shape is refused without a query.
	 *
	 * @param string $token Token from a URL.
	 * @return array<mixed>|null
	 * @phpstan-return LinkRow|null
	 */
	public function find_by_token( string $token ): ?array {
		if ( 1 !== preg_match( '/^[0-9a-f]{64}$/', $token ) ) {
			return null;
		}
		$hash = self::hash( $token );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; links are revoked at any time.
		$row  = $this->db->get_row( $this->db->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE token_hash = %s', $this->table(), $hash ), ARRAY_A );
		$link = is_array( $row ) ? self::link_row( $row ) : null;

		return null !== $link && hash_equals( $link['token_hash'], $hash ) ? $link : null;
	}

	/**
	 * Finds a link by its ID.
	 *
	 * @param int $id Link ID.
	 * @return array<mixed>|null
	 * @phpstan-return LinkRow|null
	 */
	public function find( int $id ): ?array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; links are revoked at any time.
		$row = $this->db->get_row( $this->db->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE id = %d', $this->table(), $id ), ARRAY_A );

		return is_array( $row ) ? self::link_row( $row ) : null;
	}

	/**
	 * Lists the links of a post, newest first.
	 *
	 * @param int $post_id Post ID.
	 * @return list<array<mixed>>
	 * @phpstan-return list<LinkRow>
	 */
	public function of_post( int $post_id ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; links change at any time.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE post_id = %d ORDER BY created_at DESC, id DESC', $this->table(), $post_id ), ARRAY_A );

		return self::link_rows( $rows );
	}

	/**
	 * Lists the links a user created on the current site, oldest first.
	 *
	 * @param int $creator_id User ID.
	 * @param int $limit      Most links returned.
	 * @param int $offset     Links skipped.
	 * @return list<array<mixed>>
	 * @phpstan-return list<LinkRow>
	 */
	public function of_creator( int $creator_id, int $limit, int $offset ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table; links change at any time.
		$rows = $this->db->get_results( $this->db->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE creator_id = %d ORDER BY created_at, id LIMIT %d OFFSET %d', $this->table(), $creator_id, $limit, $offset ), ARRAY_A );

		return self::link_rows( $rows );
	}

	/**
	 * Revokes a link.
	 *
	 * @param int $id  Link ID.
	 * @param int $now Current time, seconds since the epoch.
	 * @return bool Whether the link was active until now.
	 * @throws StoreError When the row cannot be written.
	 */
	public function revoke( int $id, int $now ): bool {
		// wpdb turns the null condition into IS NULL, so a revoked link keeps its first revocation time.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$updated = $this->db->update(
			$this->table(),
			array( 'revoked_at' => gmdate( 'Y-m-d H:i:s', $now ) ),
			array(
				'id'         => $id,
				'revoked_at' => null,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
		if ( false === $updated ) {
			throw new StoreError( 'Could not revoke an evidence link: ' . esc_html( $this->db->last_error ) );
		}

		return $updated > 0;
	}

	/**
	 * Records that a link was opened, at most once an hour, so a busy link writes rarely.
	 *
	 * @param array<mixed> $link Link.
	 * @param int          $now  Current time, seconds since the epoch.
	 * @phpstan-param LinkRow $link
	 */
	public function touch( array $link, int $now ): void {
		$opened = null === $link['last_opened_at'] ? 0 : (int) strtotime( $link['last_opened_at'] . ' UTC' );
		if ( $now - $opened < HOUR_IN_SECONDS ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$this->db->update( $this->table(), array( 'last_opened_at' => gmdate( 'Y-m-d H:i:s', $now ) ), array( 'id' => $link['id'] ), array( '%s' ), array( '%d' ) );
	}

	/**
	 * Deletes the links a user created on a post.
	 *
	 * @param int $creator_id User ID.
	 * @param int $post_id    Post ID.
	 * @return int Number of links deleted.
	 * @throws StoreError When the rows cannot be deleted.
	 */
	public function delete_of_creator_on_post( int $creator_id, int $post_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$deleted = $this->db->delete(
			$this->table(),
			array(
				'creator_id' => $creator_id,
				'post_id'    => $post_id,
			),
			array( '%d', '%d' )
		);
		if ( false === $deleted ) {
			throw new StoreError( 'Could not delete evidence links: ' . esc_html( $this->db->last_error ) );
		}

		return (int) $deleted;
	}

	/**
	 * Deletes the links of a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int Number of links deleted.
	 * @throws StoreError When the rows cannot be deleted.
	 */
	public function delete_of_post( int $post_id ): int {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
		$deleted = $this->db->delete( $this->table(), array( 'post_id' => $post_id ), array( '%d' ) );
		if ( false === $deleted ) {
			throw new StoreError( 'Could not delete evidence links: ' . esc_html( $this->db->last_error ) );
		}

		return (int) $deleted;
	}

	/**
	 * Deletes links that should already be gone: their post no longer exists, or their creator's
	 * record of the post from when the link was created was deleted. A failed deletion leaves
	 * such links behind; the resolver never answers for them.
	 *
	 * @param int $limit Most links deleted.
	 * @return int Number of links deleted.
	 * @throws StoreError When the links cannot be found or deleted.
	 */
	public function delete_orphans( int $limit ): int {
		$tables = $this->schema->table_names();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own tables.
		$ids = $this->db->get_col( $this->db->prepare( 'SELECT l.id FROM %i l LEFT JOIN %i p ON p.ID = l.post_id WHERE p.ID IS NULL OR NOT EXISTS ( SELECT 1 FROM %i s WHERE s.post_id = l.post_id AND s.user_id = l.creator_id AND s.started_at <= l.created_at ) ORDER BY l.id LIMIT %d', $tables['shares'], $this->db->posts, $tables['sessions'], $limit ) );
		if ( '' !== $this->db->last_error ) {
			throw new StoreError( 'Could not find orphaned evidence links: ' . esc_html( $this->db->last_error ) );
		}

		$deleted = 0;
		foreach ( $ids as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin's own table.
			$count = $this->db->delete( $tables['shares'], array( 'id' => self::to_int( $id ) ), array( '%d' ) );
			if ( false === $count ) {
				throw new StoreError( 'Could not delete an orphaned evidence link: ' . esc_html( $this->db->last_error ) );
			}
			$deleted += (int) $count;
		}

		return $deleted;
	}

	/**
	 * The address of the evidence page of a token. A query variable works with every permalink
	 * setting and needs no rewrite rule (PLAN.md section 5).
	 *
	 * @param string $token Token.
	 */
	public static function url( string $token ): string {
		return add_query_arg( self::QUERY_VAR, $token, home_url( '/' ) );
	}

	/**
	 * The stored form of a token.
	 *
	 * @param string $token Token.
	 */
	private static function hash( string $token ): string {
		return hash( 'sha256', $token );
	}

	/**
	 * Name of the links table on the current site.
	 */
	private function table(): string {
		return $this->schema->table_names()['shares'];
	}

	/**
	 * Types rows.
	 *
	 * @param mixed $rows Raw rows.
	 * @return list<array<mixed>>
	 * @phpstan-return list<LinkRow>
	 */
	private static function link_rows( mixed $rows ): array {
		$links = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$links[] = self::link_row( $row );
			}
		}

		return $links;
	}

	/**
	 * Types a row.
	 *
	 * @param array<mixed> $row Raw row.
	 * @return array<mixed>
	 * @phpstan-return LinkRow
	 */
	private static function link_row( array $row ): array {
		return array(
			'id'             => self::to_int( $row['id'] ?? null ),
			'post_id'        => self::to_int( $row['post_id'] ?? null ),
			'creator_id'     => self::to_int( $row['creator_id'] ?? null ),
			'token_hash'     => is_string( $row['token_hash'] ?? null ) ? $row['token_hash'] : '',
			'created_at'     => is_string( $row['created_at'] ?? null ) ? $row['created_at'] : '',
			'expires_at'     => is_string( $row['expires_at'] ?? null ) ? $row['expires_at'] : null,
			'revoked_at'     => is_string( $row['revoked_at'] ?? null ) ? $row['revoked_at'] : null,
			'replay'         => 1 === self::to_int( $row['replay'] ?? null ),
			'last_opened_at' => is_string( $row['last_opened_at'] ?? null ) ? $row['last_opened_at'] : null,
		);
	}

	/**
	 * Reads an integer column; the database returns numbers as strings.
	 *
	 * @param mixed $value Column value.
	 */
	private static function to_int( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
