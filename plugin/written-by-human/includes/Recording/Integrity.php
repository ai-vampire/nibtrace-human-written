<?php
/**
 * Integrity checks of the records, run in the background.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Recording;

defined( 'ABSPATH' ) || exit;

/**
 * Checks closed sessions again and again, never inside a request (PLAN.md sections 3.4 and 5,
 * decision W15).
 *
 * A check verifies a session's chain of hashes and replays it from batch 0 to compare with its
 * checkpoint, which costs about a second per thousand batches, so the checks run from WP-Cron
 * with a time budget: sessions never checked first, then those whose last check is the oldest
 * once it is older than RECHECK_SECONDS, so a later edit of a stored record is found within that
 * time. Open sessions wait until they close, because they still change. Each session keeps the
 * time and the result of its last check, which the evidence reads.
 *
 * @phpstan-import-type SessionRow from Store
 */
final class Integrity {

	/**
	 * WP-Cron hook of the checks.
	 */
	public const HOOK = 'written_by_human_check_integrity';

	/**
	 * A session is checked again once its last check is this old (seven days).
	 */
	public const RECHECK_SECONDS = 604800;

	/**
	 * Time one run spends at most, in seconds; a session started within it is finished.
	 */
	public const BUDGET_SECONDS = 20.0;

	/**
	 * Sessions read per query.
	 */
	private const PAGE = 20;

	/**
	 * Constructor.
	 *
	 * @param Store    $store    Database access of the records.
	 * @param Sessions $sessions Sessions, for the check itself.
	 */
	public function __construct(
		private readonly Store $store,
		private readonly Sessions $sessions
	) {
	}

	/**
	 * Checks the sessions that are due until the time budget is spent. A failed check is
	 * reported as a warning, which the site's error log keeps.
	 *
	 * @param int   $now_ms         Server time in milliseconds.
	 * @param float $budget_seconds Time to spend at most.
	 * @return int Number of sessions checked.
	 * @throws StoreError When a result cannot be stored.
	 */
	public function run( int $now_ms, float $budget_seconds = self::BUDGET_SECONDS ): int {
		$deadline   = microtime( true ) + $budget_seconds;
		$now        = intdiv( $now_ms, 1000 );
		$checked_at = gmdate( 'Y-m-d H:i:s', $now );
		$before     = gmdate( 'Y-m-d H:i:s', $now - self::RECHECK_SECONDS );
		$checked    = 0;
		do {
			$due   = $this->store->sessions_to_check( $before, self::PAGE );
			$found = count( $due );
			foreach ( $due as $session ) {
				if ( microtime( true ) >= $deadline ) {
					return $checked;
				}
				$problems = $this->check( $session, $checked_at );
				++$checked;
				if ( array() !== $problems ) {
					wp_trigger_error( __METHOD__, sprintf( 'Session %1$d of post %2$d failed its integrity check: %3$s', $session['id'], $session['post_id'], implode( '; ', $problems ) ), E_USER_WARNING );
				}
			}
		} while ( self::PAGE === $found );

		return $checked;
	}

	/**
	 * Checks one session and stores the result.
	 *
	 * @param array<mixed> $session    Session row.
	 * @param string       $checked_at UTC time of the check, "Y-m-d H:i:s".
	 * @return list<string> The problems found; empty when the session is sound.
	 * @phpstan-param SessionRow $session
	 * @throws StoreError When the result cannot be stored.
	 */
	public function check( array $session, string $checked_at ): array {
		$problems = $this->sessions->verify( $session );
		$this->store->record_check( $session['id'], $checked_at, array() === $problems );

		return $problems;
	}

	/**
	 * What the last checks of a post's closed sessions say: the oldest of those checks, so every
	 * checked session was checked at or after it; how many sessions wait for their first check;
	 * and the sessions whose last check failed.
	 *
	 * @param int $post_id Post ID.
	 * @return array{checked_at: string|null, unchecked: int, failing: list<array{session: int, started_at: string}>}
	 */
	public function of_post( int $post_id ): array {
		$oldest    = null;
		$unchecked = 0;
		$failing   = array();
		foreach ( $this->store->checks_of_post( $post_id ) as $check ) {
			if ( null === $check['checked_at'] ) {
				++$unchecked;
				continue;
			}
			$oldest = null === $oldest || $check['checked_at'] < $oldest ? $check['checked_at'] : $oldest;
			if ( false === $check['sound'] ) {
				$failing[] = array(
					'session'    => $check['id'],
					'started_at' => self::iso( $check['started_at'] ),
				);
			}
		}

		return array(
			'checked_at' => null === $oldest ? null : self::iso( $oldest ),
			'unchecked'  => $unchecked,
			'failing'    => $failing,
		);
	}

	/**
	 * Formats a UTC database time as ISO 8601.
	 *
	 * @param string $time UTC "Y-m-d H:i:s".
	 */
	private static function iso( string $time ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $time . ' UTC' ) );
	}
}
