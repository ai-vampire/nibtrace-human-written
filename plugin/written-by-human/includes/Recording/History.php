<?php
/**
 * What the earlier sessions of a post hold for a new start and for the facts.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Recording;

defined( 'ABSPATH' ) || exit;

/**
 * The texts the sessions of a post hold, folded in one session at a time (PLAN.md section 3.4).
 *
 * A session start and the facts need two things from the earlier sessions: for every text a
 * unit had, its origins in the most recently active session that holds it, and the units of
 * the most recently active session. Both are maxima, so sessions can be added in any order and
 * each session's checkpoint can be dropped once it is added: the memory this takes grows with
 * the distinct texts of a post, not with the number of its sessions. Origins stay as runs here
 * and are expanded only for the units a start uses.
 *
 * @phpstan-import-type Run from Replay
 * @phpstan-import-type UnitRuns from Replay
 * @phpstan-import-type SessionRow from Store
 * @phpstan-import-type CheckpointData from Payload
 * @phpstan-type Summary array{session: SessionRow, seq: int, moved: int, active_ms: int, last_ms: int}
 */
final class History {

	/**
	 * For each text with its kind: the rank of the most recently active session holding it,
	 * and the origin runs of each of that session's units with the text, in order.
	 *
	 * @var array<string, array{rank: array{0: int, 1: int}, runs: list<list<array{0: int, 1: string}>>}>
	 */
	private array $texts = array();

	/**
	 * Units of the most recently active session.
	 *
	 * @var list<array<mixed>>
	 * @phpstan-var list<UnitRuns>
	 */
	private array $latest = array();

	/**
	 * Rank of the most recently active session, null until a session is added.
	 *
	 * @var array{0: int, 1: int}|null
	 */
	private ?array $latest_rank = null;

	/**
	 * The numbers of each session the facts report, in the order the sessions were added.
	 *
	 * @var list<array<mixed>>
	 * @phpstan-var list<Summary>
	 */
	private array $summaries = array();

	/**
	 * Adds a session with its checkpoint data, brought up to its last batch or its end.
	 *
	 * @param array<mixed> $session Session row.
	 * @param array<mixed> $data    Checkpoint data.
	 * @phpstan-param SessionRow $session
	 * @phpstan-param CheckpointData $data
	 */
	public function add( array $session, array $data ): void {
		// The last batch decides which session is the most recent: two tabs can record at once.
		$rank = array( $data['last_ms'], $session['id'] );
		foreach ( $data['units'] as $unit ) {
			$key   = self::key( $unit['excluded'], $unit['text'] );
			$known = $this->texts[ $key ]['rank'] ?? null;
			if ( null === $known || self::newer( $rank, $known ) ) {
				$this->texts[ $key ] = array(
					'rank' => $rank,
					'runs' => array( $unit['runs'] ),
				);
			} elseif ( $rank === $known ) {
				$this->texts[ $key ]['runs'][] = $unit['runs'];
			}
		}
		if ( null === $this->latest_rank || self::newer( $rank, $this->latest_rank ) ) {
			$this->latest      = $data['units'];
			$this->latest_rank = $rank;
		}

		$this->summaries[] = array(
			'session'   => $session,
			'seq'       => $data['seq'],
			'moved'     => $data['moved'],
			'active_ms' => $data['active_ms'],
			'last_ms'   => $data['last_ms'],
		);
	}

	/**
	 * For each text with its kind (see key()), the origin runs that units with that text can
	 * take, one entry per unit of the most recently active session holding it.
	 *
	 * @return array<string, list<list<array{0: int, 1: string}>>>
	 */
	public function runs_by_text(): array {
		return array_map( static fn( array $entry ): array => $entry['runs'], $this->texts );
	}

	/**
	 * Units of the most recently active session, empty without sessions.
	 *
	 * @return list<array<mixed>>
	 * @phpstan-return list<UnitRuns>
	 */
	public function latest(): array {
		return $this->latest;
	}

	/**
	 * The numbers of each session the facts report, in the order the sessions were added.
	 *
	 * @return list<array<mixed>>
	 * @phpstan-return list<Summary>
	 */
	public function summaries(): array {
		return $this->summaries;
	}

	/**
	 * Key of a unit for the identical-text match: its kind and its text. Counted and excluded
	 * units never match each other.
	 *
	 * @param bool   $excluded Whether the unit is excluded from the counts.
	 * @param string $text     Its text.
	 */
	public static function key( bool $excluded, string $text ): string {
		return ( $excluded ? 'excluded:' : 'counted:' ) . $text;
	}

	/**
	 * Whether a session rank (time of its last batch, then id) is newer than another.
	 *
	 * @param array{0: int, 1: int} $rank  Rank.
	 * @param array{0: int, 1: int} $other Rank to compare with.
	 */
	private static function newer( array $rank, array $other ): bool {
		return ( $rank <=> $other ) > 0;
	}
}
