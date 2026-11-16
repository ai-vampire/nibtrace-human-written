<?php
/**
 * Hashes that chain the batches of a session (PLAN.md section 3.4, Chains).
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Recording;

defined( 'ABSPATH' ) || exit;

/**
 * The server computes every hash; the browser never supplies one.
 *
 * A session's chain starts at the hash of its start projection. Each batch's hash covers the
 * previous hash, the session id, the sequence number, the server's arrival time and the exact
 * stored bytes, joined by line feeds in that order. Lowercase hexadecimal SHA-256.
 */
final class Chain {

	/**
	 * The anchor of a session's chain: the hash of its start projection text.
	 *
	 * @param string $projection_text Units joined by line feeds.
	 */
	public static function start_hash( string $projection_text ): string {
		return hash( 'sha256', $projection_text );
	}

	/**
	 * The hash of one batch.
	 *
	 * @param string $previous_hash Hash the batch follows.
	 * @param int    $session_id    Session ID.
	 * @param int    $seq           Sequence number.
	 * @param int    $received_ms   Server time of arrival, in milliseconds since the epoch.
	 * @param string $bytes         Exact payload bytes.
	 */
	public static function batch_hash( string $previous_hash, int $session_id, int $seq, int $received_ms, string $bytes ): string {
		return hash( 'sha256', $previous_hash . "\n" . $session_id . "\n" . $seq . "\n" . $received_ms . "\n" . $bytes );
	}

	/**
	 * Checks a session's chain from its anchor: batches numbered from 0 without a gap, each one
	 * following the hash before it, and each hash recomputed from the stored bytes. This
	 * detects changed, removed or reordered batches; it cannot detect a chain rebuilt as a
	 * whole by someone who controls the database (PLAN.md section 3.4).
	 *
	 * @param int                $session_id Session ID.
	 * @param string             $start_hash The session's anchor.
	 * @param list<array<mixed>> $batches    The session's batches in sequence order.
	 * @return string|null Where the chain breaks, or null when it is intact.
	 * @phpstan-param list<array{seq: int, received_ms: int, payload: string, previous_hash: string, hash: string}> $batches
	 */
	public static function verify( int $session_id, string $start_hash, array $batches ): ?string {
		$previous = $start_hash;
		foreach ( $batches as $expected => $batch ) {
			if ( $batch['seq'] !== $expected ) {
				return sprintf( 'batch %d is missing', $expected );
			}
			if ( ! hash_equals( $previous, $batch['previous_hash'] ) ) {
				return sprintf( 'batch %d does not follow the batch before it', $batch['seq'] );
			}
			if ( ! hash_equals( self::batch_hash( $previous, $session_id, $batch['seq'], $batch['received_ms'], $batch['payload'] ), $batch['hash'] ) ) {
				return sprintf( 'batch %d was changed after it was stored', $batch['seq'] );
			}
			$previous = $batch['hash'];
		}

		return array() === $batches ? 'batch 0 is missing' : null;
	}
}
