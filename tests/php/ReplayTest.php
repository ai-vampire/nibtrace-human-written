<?php
/**
 * Tests for the origin replay core.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Recording\History;
use WrittenByHuman\Recording\Payload;
use WrittenByHuman\Recording\Replay;

/**
 * @covers \WrittenByHuman\Recording\Replay
 * @covers \WrittenByHuman\Recording\History
 * @covers \WrittenByHuman\Recording\Payload::decode_batch
 */
final class ReplayTest extends TestCase {

	/**
	 * Cases from tests/vectors/replay.json.
	 *
	 * @return array<string, array{list<array<mixed>>, list<array<mixed>>, list<array<mixed>>, int, int}>
	 */
	public static function shared_vectors(): array {
		$data  = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/vectors/replay.json' ), true, 512, JSON_THROW_ON_ERROR );
		$cases = array();
		foreach ( $data['cases'] as $case ) {
			$cases[ $case['name'] ] = array( $case['start'], $case['ops'], $case['final'], $case['moved'], $case['errors'] );
		}

		return $cases;
	}

	/**
	 * @dataProvider shared_vectors
	 *
	 * @param list<array<mixed>> $start  Start units with runs.
	 * @param list<array<mixed>> $ops    Ops in the browser's format.
	 * @param list<array<mixed>> $expected Expected units with runs.
	 * @param int                $moved    Expected moved count.
	 * @param int                $errors   Expected number of ops that did not fit.
	 */
	public function test_shared_vectors( array $start, array $ops, array $expected, int $moved, int $errors ): void {
		$replay = new Replay();
		$state  = $replay->state_from_runs( $start );
		$count  = 0;
		foreach ( $ops as $op ) {
			if ( null !== $replay->apply_op( $state, $this->full_op( $op ) ) ) {
				++$count;
			}
		}

		$this->assertSame( $expected, $replay->unit_runs( $state ) );
		$this->assertSame( $moved, $state['moved'] );
		$this->assertSame( $errors, $count );
	}

	/**
	 * The error-free cases of tests/vectors/replay.json.
	 *
	 * @return array<string, array{list<array<mixed>>, list<array<mixed>>, list<array<mixed>>, int, int}>
	 */
	public static function wire_vectors(): array {
		return array_filter( self::shared_vectors(), static fn( array $data_set ): bool => 0 === $data_set[4] );
	}

	/**
	 * The browser's ops pass the server's structural checks and replay the same after decoding.
	 *
	 * @dataProvider wire_vectors
	 *
	 * @param list<array<mixed>> $start    Start units with runs.
	 * @param list<array<mixed>> $ops      Ops in the browser's format.
	 * @param list<array<mixed>> $expected Expected units with runs.
	 * @param int                $moved    Expected moved count.
	 */
	public function test_shared_vectors_pass_the_wire_format( array $start, array $ops, array $expected, int $moved ): void {
		$bytes = (string) wp_json_encode(
			array(
				'seq'     => 1,
				'samples' => array(
					array(
						't'   => 1763200000000,
						'ops' => $ops,
						'ev'  => array( 'typedEvents' => 1 ),
					),
				),
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		$batch = ( new Payload() )->decode_batch( $bytes );

		$this->assertIsArray( $batch, 'The batch passes the structural checks.' );
		$replay = new Replay();
		$state  = $replay->state_from_runs( $start );
		foreach ( $batch['samples'][0]['ops'] as $op ) {
			$this->assertNull( $replay->apply_op( $state, $op ) );
		}
		$this->assertSame( $expected, $replay->unit_runs( $state ) );
		$this->assertSame( $moved, $state['moved'] );
	}

	public function test_without_history_every_start_character_is_unrecorded(): void {
		$state = ( new Replay() )->start_state( array( $this->unit( '0#0', 'Some text' ) ), new History() );

		$this->assertSame( array( array( 9, 'unrecorded' ) ), ( new Replay() )->unit_runs( $state )[0]['runs'] );
	}

	public function test_an_identical_unit_keeps_its_origins_from_any_earlier_session(): void {
		$replay  = new Replay();
		$history = $this->history(
			array(
				array( $this->unit( 'x#0', 'Restored paragraph', array( array( 18, 'typed' ) ) ) ),
				array( $this->unit( 'y#0', 'Something else now', array( array( 18, 'pasted' ) ) ) ),
			)
		);

		$state = $replay->start_state( array( $this->unit( '0#0', 'Restored paragraph' ) ), $history );

		$this->assertSame( array( array( 18, 'typed' ) ), $replay->unit_runs( $state )[0]['runs'] );
	}

	public function test_the_most_recently_active_session_lends_whatever_order_sessions_join_in(): void {
		$replay  = new Replay();
		$history = new History();
		$this->add_session( $history, 2, 2000, array( $this->unit( 'y#0', 'Same paragraph', array( array( 14, 'typed' ) ) ) ) );
		$this->add_session(
			$history,
			1,
			1000,
			array(
				$this->unit( 'x#0', 'Same paragraph', array( array( 14, 'pasted' ) ) ),
				$this->unit( 'x#1', 'Only the older one has this', array( array( 27, 'typed' ) ) ),
			)
		);

		$state = $replay->start_state( array( $this->unit( '0#0', 'Same paragraph' ), $this->unit( '1#0', 'Only the older one has this' ) ), $history );

		$this->assertSame(
			array( array( array( 14, 'typed' ) ), array( array( 27, 'typed' ) ) ),
			array_column( $replay->unit_runs( $state ), 'runs' )
		);
		$this->assertSame( array( 'Same paragraph' ), array_column( $history->latest(), 'text' ) );
	}

	public function test_a_changed_unit_keeps_the_origins_of_its_shared_start_and_end(): void {
		$replay = new Replay();
		$latest = $this->history( array( array( $this->unit( 'x#0', 'Typed start, typed end', array( array( 22, 'typed' ) ) ) ) ) );

		$state = $replay->start_state( array( $this->unit( '0#0', 'Typed start, OTHER, typed end' ) ), $latest );

		$this->assertSame(
			array( array( 13, 'typed' ), array( 7, 'unrecorded' ), array( 9, 'typed' ) ),
			$replay->unit_runs( $state )[0]['runs']
		);
	}

	public function test_each_earlier_unit_lends_its_origins_once(): void {
		$replay = new Replay();
		$latest = $this->history( array( array( $this->unit( 'x#0', 'Typed paragraph.', array( array( 16, 'typed' ) ) ) ) ) );

		$state = $replay->start_state(
			array( $this->unit( '0#0', 'Typed paragraph.' ), $this->unit( '1#0', 'Typed paragraph.' ) ),
			$latest
		);

		$runs = array_column( $replay->unit_runs( $state ), 'runs' );
		$this->assertSame( array( array( array( 16, 'typed' ) ), array( array( 16, 'unrecorded' ) ) ), $runs );
	}

	public function test_a_unit_that_kept_its_text_lends_nothing_to_a_changed_unit(): void {
		$replay = new Replay();
		$latest = $this->history( array( array( $this->unit( 'x#0', 'Sent.', array( array( 5, 'typed' ) ) ) ) ) );

		$state = $replay->start_state(
			array( $this->unit( '0#0', 'Never sent.' ), $this->unit( '1#0', 'Sent.' ) ),
			$latest
		);

		$runs = array_column( $replay->unit_runs( $state ), 'runs' );
		$this->assertSame( array( array( array( 11, 'unrecorded' ) ), array( array( 5, 'typed' ) ) ), $runs );
	}

	public function test_excluded_and_counted_units_never_lend_each_other_origins(): void {
		$replay = new Replay();
		$latest = $this->history(
			array(
				array(
					array(
						'id'       => 'x#0',
						'text'     => 'hello world again',
						'excluded' => true,
						'runs'     => array( array( 17, 'typed' ) ),
					),
					$this->unit( 'y#0', 'Typed and counted.', array( array( 18, 'typed' ) ) ),
				),
			)
		);

		$state = $replay->start_state(
			array(
				$this->unit( '0#0', 'hello world again' ),
				array(
					'id'       => '1#0',
					'text'     => 'Typed and counted.',
					'excluded' => true,
				),
				$this->unit( '2#0', 'Typed and counted.' ),
			),
			$latest
		);

		$this->assertSame(
			array( array( array( 17, 'unrecorded' ) ), array( array( 18, 'unrecorded' ) ), array( array( 18, 'typed' ) ) ),
			array_column( $replay->unit_runs( $state ), 'runs' )
		);
	}

	public function test_a_unit_that_shares_too_little_is_unrecorded(): void {
		$replay = new Replay();
		$latest = $this->history( array( array( $this->unit( 'x#0', 'abcdefghij', array( array( 10, 'typed' ) ) ) ) ) );

		$state = $replay->start_state( array( $this->unit( '0#0', 'abcXXXXXXXXXXXXj' ) ), $latest );

		$this->assertSame( array( array( 16, 'unrecorded' ) ), $replay->unit_runs( $state )[0]['runs'] );
	}

	/**
	 * The history of sessions that ended with the given units, least recently active first.
	 *
	 * @param list<list<array{id: string, text: string, excluded: bool, runs: list<array{0: int, 1: string}>}>> $sessions Units each session ended with.
	 */
	private function history( array $sessions ): History {
		$history = new History();
		foreach ( $sessions as $index => $units ) {
			$this->add_session( $history, $index + 1, ( $index + 1 ) * 1000, $units );
		}

		return $history;
	}

	/**
	 * Adds a session that ended with the given units to a history.
	 *
	 * @param History                                                                                     $history History.
	 * @param int                                                                                         $id      Session ID.
	 * @param int                                                                                         $last_ms Time of its last batch.
	 * @param list<array{id: string, text: string, excluded: bool, runs: list<array{0: int, 1: string}>}> $units   Units it ended with.
	 */
	private function add_session( History $history, int $id, int $last_ms, array $units ): void {
		$history->add(
			array(
				'id'         => $id,
				'post_id'    => 1,
				'user_id'    => 1,
				'started_at' => '2026-11-16 00:00:00',
				'ended_at'   => null,
				'start_hash' => '',
			),
			array(
				'seq'            => 1,
				'units'          => $units,
				'moved'          => 0,
				'typed_events'   => 0,
				'typed_claimed'  => 0,
				'typed_in_state' => 0,
				'typed_removed'  => 0,
				'active_ms'      => 0,
				'last_ms'        => $last_ms,
			)
		);
	}

	/**
	 * Builds a unit with runs.
	 *
	 * @param string                         $id   Unit id.
	 * @param string                         $text Text.
	 * @param list<array{0: int, 1: string}> $runs Runs.
	 * @return array{id: string, text: string, excluded: bool, runs: list<array{0: int, 1: string}>}
	 */
	private function unit( string $id, string $text, array $runs = array() ): array {
		return array(
			'id'       => $id,
			'text'     => $text,
			'excluded' => false,
			'runs'     => $runs,
		);
	}

	/**
	 * Fills in every key of an op, as Payload does when it decodes one.
	 *
	 * @param array<mixed> $op Op in the browser's format.
	 * @return array<mixed>
	 */
	private function full_op( array $op ): array {
		return array_merge(
			array(
				'id'       => '',
				'from'     => '',
				'to'       => '',
				'excluded' => false,
				'at'       => 0,
				'del'      => 0,
				'ins'      => '',
				'after'    => null,
				'text'     => '',
				'runs'     => array(),
				'moved'    => false,
			),
			$op
		);
	}
}
