<?php
/**
 * A session's state after one of its batches.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Recording;

use WrittenByHuman\Projection\Text;

defined( 'ABSPATH' ) || exit;

/**
 * The text of a session with the origin of every character, after a given batch, and the
 * running counts that batch validation needs (PLAN.md section 5, Evidence engine).
 *
 * It is kept with the session and moved forward with every batch, so a session start and the
 * facts read checkpoints instead of replaying records. It is a cache outside the chain: the
 * batches stay the record, and the verify command checks the two against each other. Every
 * path that moves a session forward (a new batch, catching up, closing, rebuilding,
 * verifying) goes through advance(), so they cannot disagree.
 *
 * The text comes in two forms: units with origin runs, as stored, and the per-character state
 * that applying a batch needs. A checkpoint read from storage keeps the stored form and builds
 * the per-character one only when a batch is applied to it, because a start and the facts read
 * the checkpoints of every session of a post, and the per-character form takes about a hundred
 * bytes per character.
 *
 * @phpstan-import-type State from Replay
 * @phpstan-import-type StateUnit from Replay
 * @phpstan-import-type UnitRuns from Replay
 * @phpstan-import-type Batch from Payload
 * @phpstan-import-type Op from Payload
 * @phpstan-import-type CheckpointData from Payload
 */
final class Checkpoint {

	/**
	 * A gap between two batches counts as active time up to this long: a pause to think counts,
	 * a lunch break does not (PLAN.md section 3.1).
	 */
	public const ACTIVE_GAP_MS = 120000;

	/**
	 * Constructor.
	 *
	 * @param int                     $seq            Sequence number of the last batch applied.
	 * @param array<mixed>|null       $state          Per-character text and origins, or null when
	 *                                                only the units are known.
	 * @param list<array<mixed>>|null $units          Units with origin runs, or null when only
	 *                                                the state is known.
	 * @param int                     $moved          Code points the session inserted as moved.
	 * @param int                     $typed_events   Countable characters the session's typing
	 *                                                events carried.
	 * @param int                     $typed_claimed  Countable characters the session's ops
	 *                                                labelled typed as new text (moved text keeps
	 *                                                an origin it already had).
	 * @param int                     $typed_in_state Countable typed characters in the text now.
	 * @param int                     $typed_removed  Countable typed characters the session
	 *                                                removed from it.
	 * @param int                     $active_ms      Active time so far.
	 * @param int                     $last_ms        Server arrival time of the last batch applied.
	 * @phpstan-param State|null $state
	 * @phpstan-param list<UnitRuns>|null $units
	 */
	private function __construct(
		public readonly int $seq,
		private ?array $state,
		private ?array $units,
		public readonly int $moved,
		public readonly int $typed_events,
		public readonly int $typed_claimed,
		public readonly int $typed_in_state,
		public readonly int $typed_removed,
		public readonly int $active_ms,
		public readonly int $last_ms
	) {
	}

	/**
	 * Restores a checkpoint from its stored data, keeping its units as they are.
	 *
	 * @param array<mixed> $data Data from Payload::decode_checkpoint().
	 * @phpstan-param CheckpointData $data
	 */
	public static function from_data( array $data ): self {
		return new self( $data['seq'], null, $data['units'], $data['moved'], $data['typed_events'], $data['typed_claimed'], $data['typed_in_state'], $data['typed_removed'], $data['active_ms'], $data['last_ms'] );
	}

	/**
	 * The data to store, for Payload::encode_checkpoint().
	 *
	 * @param Replay $replay Origin replay core.
	 * @return array<mixed>
	 * @phpstan-return CheckpointData
	 */
	public function data( Replay $replay ): array {
		return array(
			'seq'            => $this->seq,
			'units'          => $this->units( $replay ),
			'moved'          => $this->moved,
			'typed_events'   => $this->typed_events,
			'typed_claimed'  => $this->typed_claimed,
			'typed_in_state' => $this->typed_in_state,
			'typed_removed'  => $this->typed_removed,
			'active_ms'      => $this->active_ms,
			'last_ms'        => $this->last_ms,
		);
	}

	/**
	 * The text as units with origin runs.
	 *
	 * @param Replay $replay Origin replay core.
	 * @return list<array<mixed>>
	 * @phpstan-return list<UnitRuns>
	 */
	public function units( Replay $replay ): array {
		if ( null === $this->units ) {
			$this->units = $replay->unit_runs( $this->state( $replay ) );
		}

		return $this->units;
	}

	/**
	 * The checkpoint of a session's batch 0.
	 *
	 * @param array<mixed> $state  Start state.
	 * @param int          $now_ms Server time of the start.
	 * @phpstan-param State $state
	 */
	public static function start( array $state, int $now_ms ): self {
		$typed = 0;
		foreach ( $state['units'] as $unit ) {
			$typed += self::typed_in_unit( $unit, 0, count( $unit['chars'] ) );
		}

		return new self( 0, $state, null, $state['moved'], 0, 0, $typed, 0, 0, $now_ms );
	}

	/**
	 * Applies the next batch. Every op must fit the text, and two counts must hold, so a batch
	 * cannot create typed text out of nothing:
	 *
	 * - New text labelled typed may not exceed the countable characters the session's typing
	 *   events carried. The sum is kept over the whole session, because the browser splits a
	 *   long sample across batches and keeps its event counts with the first part.
	 * - Moved text (cut and pasted, split, restored by undo) labelled typed may not exceed the
	 *   typed characters that were in the session's text or removed from it, which is where
	 *   the browser takes moved text from (PLAN.md section 3.2, decision P11).
	 *
	 * @param Replay       $replay      Origin replay core.
	 * @param array<mixed> $batch       Decoded batch (Payload::decode_batch()).
	 * @param int          $received_ms Server arrival time of the batch.
	 * @return self|string The next checkpoint, or why the batch does not fit.
	 * @phpstan-param Batch $batch
	 */
	public function advance( Replay $replay, array $batch, int $received_ms ): self|string {
		if ( $batch['seq'] !== $this->seq + 1 ) {
			return sprintf( 'batch %1$d does not follow batch %2$d', $batch['seq'], $this->seq );
		}

		$state    = $this->state( $replay );
		$events   = $this->typed_events;
		$claimed  = $this->typed_claimed;
		$in_state = $this->typed_in_state;
		$removed  = $this->typed_removed;
		foreach ( $batch['samples'] as $sample ) {
			$events += $sample['ev']['typedChars'] ?? 0;
			foreach ( $sample['ops'] as $index => $op ) {
				$leaving   = self::typed_leaving( $state, $op );
				$in_state -= $leaving;
				$removed  += $leaving;

				$arriving = in_array( $op['op'], array( 'edit', 'insert' ), true )
					? self::typed_in_text( 'edit' === $op['op'] ? $op['ins'] : $op['text'], $op['runs'] )
					: 0;
				if ( $op['moved'] && $arriving > $in_state + $removed ) {
					return sprintf( 'op %1$d: moved text labels %2$d countable characters typed, but the session only ever held %3$d', $index, $arriving, $in_state + $removed );
				}

				$error = $replay->apply_op( $state, $op );
				if ( null !== $error ) {
					return sprintf( 'op %1$d: %2$s', $index, $error );
				}
				$in_state += $arriving;
				if ( ! $op['moved'] ) {
					$claimed += $arriving;
				}
			}
			if ( $claimed > $events ) {
				return sprintf( 'the session labels %1$d countable characters typed, but its typing events carried %2$d', $claimed, $events );
			}
		}

		return new self(
			$batch['seq'],
			$state,
			null,
			$state['moved'],
			$events,
			$claimed,
			$in_state,
			$removed,
			$this->active_ms + min( max( 0, $received_ms - $this->last_ms ), self::ACTIVE_GAP_MS ),
			max( $this->last_ms, $received_ms )
		);
	}

	/**
	 * The text as a per-character state, built from the units on first use.
	 *
	 * @param Replay $replay Origin replay core.
	 * @return array<mixed>
	 * @phpstan-return State
	 */
	private function state( Replay $replay ): array {
		if ( null === $this->state ) {
			$state          = $replay->state_from_runs( $this->units ?? array() );
			$state['moved'] = $this->moved;
			$this->state    = $state;
		}

		return $this->state;
	}

	/**
	 * Typed countable characters an op takes out of the text: a removed unit, or the deleted
	 * range of an edit.
	 *
	 * @param array<mixed> $state State before the op.
	 * @param array<mixed> $op    Op.
	 * @phpstan-param State $state
	 * @phpstan-param Op $op
	 */
	private static function typed_leaving( array $state, array $op ): int {
		if ( 'remove' !== $op['op'] && ( 'edit' !== $op['op'] || $op['del'] < 1 ) ) {
			return 0;
		}
		foreach ( $state['units'] as $unit ) {
			if ( $unit['id'] === $op['id'] ) {
				return 'remove' === $op['op']
					? self::typed_in_unit( $unit, 0, count( $unit['chars'] ) )
					: self::typed_in_unit( $unit, $op['at'], $op['del'] );
			}
		}

		return 0;
	}

	/**
	 * Typed countable characters in a range of a unit.
	 *
	 * @param array<mixed> $unit   Unit.
	 * @param int          $from   First code point.
	 * @param int          $length Number of code points.
	 * @phpstan-param StateUnit $unit
	 */
	private static function typed_in_unit( array $unit, int $from, int $length ): int {
		$count = 0;
		for ( $i = $from; $i < $from + $length; $i++ ) {
			if ( 'typed' === ( $unit['origins'][ $i ] ?? null ) && ! Text::is_whitespace( $unit['chars'][ $i ] ?? ' ' ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Countable characters of a text that its runs label typed.
	 *
	 * @param string                         $text Inserted text.
	 * @param list<array{0: int, 1: string}> $runs Its origin runs (they cover it exactly).
	 */
	private static function typed_in_text( string $text, array $runs ): int {
		$chars = Text::code_points( $text );
		$index = 0;
		$count = 0;
		foreach ( $runs as $run ) {
			for ( $i = 0; $i < $run[0]; $i++, $index++ ) {
				if ( 'typed' === $run[1] && ! Text::is_whitespace( $chars[ $index ] ?? ' ' ) ) {
					++$count;
				}
			}
		}

		return $count;
	}
}
