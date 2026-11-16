<?php
/**
 * The origin replay core: start states and op handling (PLAN.md sections 3.2 and 3.4).
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Recording;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the origin of every character of a session's text.
 *
 * The op handling mirrors src/record/state.ts; the shared vectors in tests/vectors/replay.json
 * keep both in step. A state is a list of units, each with its code points and one origin per
 * code point.
 *
 * @phpstan-type Run array{0: int, 1: string}
 * @phpstan-type StateUnit array{id: string, chars: list<string>, origins: list<string>, excluded: bool}
 * @phpstan-type State array{units: list<StateUnit>, moved: int}
 * @phpstan-type UnitRuns array{id: string, text: string, excluded: bool, runs: list<Run>}
 * @phpstan-type Candidate array{text: string, chars: list<string>, origins: list<string>, excluded: bool}
 * @phpstan-import-type Op from Payload
 */
final class Replay {

	/**
	 * The origins a character can have.
	 */
	public const ORIGINS = array( 'typed', 'pasted', 'unattributed', 'unrecorded' );

	/**
	 * Builds the start state of a session from its projected units and the history of the
	 * earlier sessions of the post (PLAN.md section 3.4).
	 *
	 * A unit equal to a unit of an earlier session keeps that unit's origins, taken from the
	 * most recent session that has the text, so text brought back by restoring a revision
	 * keeps its origins. Otherwise the start and end it shares with the most similar unit of
	 * the latest session keep their origins and only the rest is unrecorded. Each earlier unit
	 * lends its origins once, first to a start unit with the same text, then to one changed
	 * unit, so text copied outside the recorder never doubles the origins it came from.
	 * Counted and excluded units only match units of their own kind: excluded text neither
	 * lends origins to counted text nor takes them.
	 *
	 * @param list<array{id: string, text: string, excluded: bool}> $units   Projected units.
	 * @param History                                               $history Earlier sessions.
	 * @return array<mixed>
	 * @phpstan-return State
	 */
	public function start_state( array $units, History $history ): array {
		$exact = $history->runs_by_text();
		$free  = array();
		foreach ( $history->latest() as $unit ) {
			$chars  = self::code_points( $unit['text'] );
			$free[] = array(
				'text'     => $unit['text'],
				'chars'    => $chars,
				'origins'  => $this->fit_runs( $unit['runs'], count( $chars ) )['origins'],
				'excluded' => $unit['excluded'],
			);
		}

		$chars   = array();
		$origins = array();
		foreach ( $units as $index => $unit ) {
			$chars[ $index ] = self::code_points( $unit['text'] );
			$key             = History::key( $unit['excluded'], $unit['text'] );
			$lent            = isset( $exact[ $key ] ) ? array_shift( $exact[ $key ] ) : null;
			if ( null !== $lent ) {
				$origins[ $index ] = $this->fit_runs( $lent, count( $chars[ $index ] ) )['origins'];
				$free              = $this->without( $free, $unit['excluded'], $unit['text'] );
			}
		}

		$state_units = array();
		foreach ( $units as $index => $unit ) {
			if ( ! isset( $origins[ $index ] ) ) {
				list( $origins[ $index ], $used ) = $this->carry_ends( $chars[ $index ], $unit['excluded'], $free );
				if ( $used >= 0 ) {
					array_splice( $free, $used, 1 );
				}
			}
			$state_units[] = array(
				'id'       => $unit['id'],
				'chars'    => $chars[ $index ],
				'origins'  => $origins[ $index ],
				'excluded' => $unit['excluded'],
			);
		}

		return array(
			'units' => $state_units,
			'moved' => 0,
		);
	}

	/**
	 * Builds a state from units with origin runs, as a session's batch 0 stores them.
	 *
	 * @param list<array<mixed>> $units Units with runs.
	 * @return array<mixed>
	 * @phpstan-param list<UnitRuns> $units
	 * @phpstan-return State
	 */
	public function state_from_runs( array $units ): array {
		$state_units = array();
		foreach ( $units as $unit ) {
			$chars         = self::code_points( $unit['text'] );
			$state_units[] = array(
				'id'       => $unit['id'],
				'chars'    => $chars,
				'origins'  => $this->fit_runs( $unit['runs'], count( $chars ) )['origins'],
				'excluded' => $unit['excluded'],
			);
		}

		return array(
			'units' => $state_units,
			'moved' => 0,
		);
	}

	/**
	 * Applies one op to the state.
	 *
	 * @param array<mixed> $state State, changed in place.
	 * @param array<mixed> $op    Op, as Payload decodes it.
	 * @return string|null An error message when the op does not fit the state, or null.
	 * @phpstan-param State $state
	 * @phpstan-param Op $op
	 */
	public function apply_op( array &$state, array $op ): ?string {
		switch ( $op['op'] ) {
			case 'rename':
				$index = $this->find_index( $state, $op['from'] );
				if ( $index < 0 ) {
					return 'rename: unknown unit ' . $op['from'];
				}
				$unit       = $state['units'][ $index ];
				$unit['id'] = $op['to'];

				$state['units'][ $index ] = $unit;
				return null;

			case 'remove':
				$index = $this->find_index( $state, $op['id'] );
				if ( $index < 0 ) {
					return 'remove: unknown unit ' . $op['id'];
				}
				array_splice( $state['units'], $index, 1 );
				return null;

			case 'exclude':
				$index = $this->find_index( $state, $op['id'] );
				if ( $index < 0 ) {
					return 'exclude: unknown unit ' . $op['id'];
				}
				$unit             = $state['units'][ $index ];
				$unit['excluded'] = $op['excluded'];

				$state['units'][ $index ] = $unit;
				return null;

			case 'edit':
				$index = $this->find_index( $state, $op['id'] );
				if ( $index < 0 ) {
					return 'edit: unknown unit ' . $op['id'];
				}
				$unit = $state['units'][ $index ];
				if ( $op['at'] < 0 || $op['del'] < 0 || $op['at'] + $op['del'] > count( $unit['chars'] ) ) {
					return 'edit: range outside unit ' . $op['id'];
				}
				$chars = self::code_points( $op['ins'] );
				$fit   = $this->fit_runs( $op['runs'], count( $chars ) );
				array_splice( $unit['chars'], $op['at'], $op['del'], $chars );
				array_splice( $unit['origins'], $op['at'], $op['del'], $fit['origins'] );
				$state['units'][ $index ] = $unit;
				if ( $op['moved'] ) {
					$state['moved'] += count( $chars );
				}
				return $fit['ok'] ? null : 'edit: runs do not match the inserted text in ' . $op['id'];

			case 'insert':
				$chars = self::code_points( $op['text'] );
				$fit   = $this->fit_runs( $op['runs'], count( $chars ) );
				if ( $op['moved'] ) {
					$state['moved'] += count( $chars );
				}
				$error = $this->place_unit(
					$state,
					array(
						'id'       => $op['id'],
						'chars'    => $chars,
						'origins'  => $fit['origins'],
						'excluded' => $op['excluded'],
					),
					$op['after']
				);
				if ( null !== $error ) {
					return 'insert: ' . $error;
				}
				return $fit['ok'] ? null : 'insert: runs do not match the text of ' . $op['id'];

			case 'move':
				$index = $this->find_index( $state, $op['id'] );
				if ( $index < 0 ) {
					return 'move: unknown unit ' . $op['id'];
				}
				$unit = $state['units'][ $index ];
				array_splice( $state['units'], $index, 1 );
				$error = $this->place_unit( $state, $unit, $op['after'] );
				return null === $error ? null : 'move: ' . $error;
		}

		return 'unknown op ' . $op['op'];
	}

	/**
	 * Lists each unit with its text and origin runs.
	 *
	 * @param array<mixed> $state State.
	 * @return list<array<mixed>>
	 * @phpstan-param State $state
	 * @phpstan-return list<UnitRuns>
	 */
	public function unit_runs( array $state ): array {
		$list = array();
		foreach ( $state['units'] as $unit ) {
			$list[] = array(
				'id'       => $unit['id'],
				'text'     => implode( '', $unit['chars'] ),
				'excluded' => $unit['excluded'],
				'runs'     => self::to_runs( $unit['origins'] ),
			);
		}

		return $list;
	}

	/**
	 * Run-length encodes per-character origins.
	 *
	 * @param string[] $origins Origins, one per code point.
	 * @phpstan-param list<string> $origins
	 * @return list<array{0: int, 1: string}>
	 */
	public static function to_runs( array $origins ): array {
		$runs = array();
		foreach ( $origins as $origin ) {
			$last = count( $runs ) - 1;
			if ( $last >= 0 && $runs[ $last ][1] === $origin ) {
				++$runs[ $last ][0];
			} else {
				$runs[] = array( 1, $origin );
			}
		}

		return $runs;
	}

	/**
	 * Splits text into code points.
	 *
	 * @param string $text Valid UTF-8 text.
	 * @return list<string>
	 */
	private static function code_points( string $text ): array {
		return mb_str_split( $text, 1, 'UTF-8' );
	}

	/**
	 * Removes the first unit of the given kind and text from a list of candidates.
	 *
	 * @param list<array<mixed>> $candidates Units.
	 * @param bool               $excluded   Kind of the unit to remove.
	 * @param string             $text       Text of the unit to remove.
	 * @return list<array<mixed>>
	 * @phpstan-param list<Candidate> $candidates
	 * @phpstan-return list<Candidate>
	 */
	private function without( array $candidates, bool $excluded, string $text ): array {
		foreach ( $candidates as $index => $candidate ) {
			if ( $candidate['excluded'] === $excluded && $candidate['text'] === $text ) {
				array_splice( $candidates, $index, 1 );
				break;
			}
		}

		return $candidates;
	}

	/**
	 * Origins for a unit that changed outside the recorder: the start and end it shares with
	 * the most similar candidate of its kind keep that candidate's origins.
	 *
	 * @param string[]           $chars      Code points of the unit.
	 * @param bool               $excluded   Kind of the unit.
	 * @param list<array<mixed>> $candidates Units of the latest state not lent yet.
	 * @return array{0: list<string>, 1: int} The origins, and the index of the candidate used or -1.
	 * @phpstan-param list<string> $chars
	 * @phpstan-param list<Candidate> $candidates
	 */
	private function carry_ends( array $chars, bool $excluded, array $candidates ): array {
		$origins     = array_fill( 0, count( $chars ), 'unrecorded' );
		$best        = null;
		$best_index  = -1;
		$best_prefix = 0;
		$best_suffix = 0;
		foreach ( $candidates as $index => $candidate ) {
			if ( $candidate['excluded'] !== $excluded ) {
				continue;
			}
			list( $prefix, $suffix ) = $this->shared_end_lengths( $candidate['chars'], $chars );
			if ( $prefix + $suffix > $best_prefix + $best_suffix ) {
				$best        = $candidate;
				$best_index  = $index;
				$best_prefix = $prefix;
				$best_suffix = $suffix;
			}
		}
		if ( null === $best || $best_prefix + $best_suffix < max( 4, (int) ceil( 0.5 * min( count( $best['chars'] ), count( $chars ) ) ) ) ) {
			return array( $origins, -1 );
		}
		for ( $i = 0; $i < $best_prefix; $i++ ) {
			$origins[ $i ] = $best['origins'][ $i ] ?? 'unrecorded';
		}
		$last      = count( $chars ) - 1;
		$best_last = count( $best['chars'] ) - 1;
		for ( $i = 0; $i < $best_suffix; $i++ ) {
			$origins[ $last - $i ] = $best['origins'][ $best_last - $i ] ?? 'unrecorded';
		}

		return array( array_values( $origins ), $best_index );
	}

	/**
	 * Prefix and suffix lengths two code-point lists share, without overlap.
	 *
	 * @param string[] $a First.
	 * @param string[] $b Second.
	 * @return array{0: int, 1: int}
	 * @phpstan-param list<string> $a
	 * @phpstan-param list<string> $b
	 */
	private function shared_end_lengths( array $a, array $b ): array {
		$limit  = min( count( $a ), count( $b ) );
		$a_last = count( $a ) - 1;
		$b_last = count( $b ) - 1;
		$prefix = 0;
		while ( $prefix < $limit && $a[ $prefix ] === $b[ $prefix ] ) {
			++$prefix;
		}
		$suffix = 0;
		while ( $suffix < $limit - $prefix && $a[ $a_last - $suffix ] === $b[ $b_last - $suffix ] ) {
			++$suffix;
		}

		return array( $prefix, $suffix );
	}

	/**
	 * Expands runs to per-character origins. A length mismatch is a recorder fault: the text
	 * is then labelled unattributed, never typed.
	 *
	 * @param list<array{0: int, 1: string}> $runs   Runs.
	 * @param int                            $length Expected number of code points.
	 * @return array{origins: list<string>, ok: bool}
	 */
	private function fit_runs( array $runs, int $length ): array {
		$origins = array();
		foreach ( $runs as $run ) {
			$origin = in_array( $run[1], self::ORIGINS, true ) ? $run[1] : 'unattributed';
			for ( $i = 0; $i < $run[0]; $i++ ) {
				$origins[] = $origin;
			}
		}
		if ( count( $origins ) === $length ) {
			return array(
				'origins' => $origins,
				'ok'      => true,
			);
		}

		return array(
			'origins' => array_fill( 0, $length, 'unattributed' ),
			'ok'      => false,
		);
	}

	/**
	 * Puts a unit after an anchor, or first when the anchor is null.
	 *
	 * @param array<mixed> $state  State, changed in place.
	 * @param array<mixed> $unit   Unit.
	 * @param string|null  $after  Id of the unit before it, or null.
	 * @return string|null An error message when the anchor is unknown (the unit then goes last).
	 * @phpstan-param State $state
	 * @phpstan-param StateUnit $unit
	 */
	private function place_unit( array &$state, array $unit, ?string $after ): ?string {
		if ( null === $after ) {
			array_unshift( $state['units'], $unit );
			return null;
		}
		$anchor = $this->find_index( $state, $after );
		if ( $anchor < 0 ) {
			$state['units'][] = $unit;
			return 'unknown anchor ' . $after;
		}
		array_splice( $state['units'], $anchor + 1, 0, array( $unit ) );

		return null;
	}

	/**
	 * Index of a unit, or -1.
	 *
	 * @param array<mixed> $state State.
	 * @param string       $id    Unit id.
	 * @phpstan-param State $state
	 */
	private function find_index( array $state, string $id ): int {
		foreach ( $state['units'] as $index => $unit ) {
			if ( $unit['id'] === $id ) {
				return $index;
			}
		}

		return -1;
	}
}
