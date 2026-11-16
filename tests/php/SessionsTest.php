<?php
/**
 * Tests for the session service: start with origins, batches in order, close.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Projection\Projector;
use WrittenByHuman\Projection\Text;
use WrittenByHuman\Recording\Chain;
use WrittenByHuman\Recording\Payload;
use WrittenByHuman\Recording\Replay;
use WrittenByHuman\Recording\Sessions;
use WrittenByHuman\Recording\Store;

/**
 * @covers \WrittenByHuman\Recording\Sessions
 * @covers \WrittenByHuman\Recording\Store
 * @covers \WrittenByHuman\Recording\Chain
 */
final class SessionsTest extends TestCase {

	private const NOW = 1763200000000;

	/**
	 * Post the sessions record.
	 *
	 * @var int
	 */
	private int $post_id;

	/**
	 * Author of the post.
	 *
	 * @var int
	 */
	private int $user_id;

	public function set_up(): void {
		parent::set_up();
		$this->user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->post_id = self::factory()->post->create( array( 'post_author' => $this->user_id ) );
	}

	public function test_a_first_session_starts_with_every_character_unrecorded_and_stores_batch_0(): void {
		$started = $this->sessions()->start( $this->post_id, $this->user_id, $this->paragraph( 'Already there.' ), 1, self::NOW );

		$this->assertSame(
			array(
				array(
					'id'       => '0#0',
					'text'     => 'Already there.',
					'excluded' => false,
					'runs'     => array( array( 14, 'unrecorded' ) ),
				),
			),
			$started['units']
		);

		$batch0  = $this->store()->batch( $started['session'], 0 );
		$session = $this->store()->session( $started['session'] );
		$this->assertNotNull( $batch0 );
		$this->assertNotNull( $session );
		$this->assertSame( Chain::start_hash( 'Already there.' ), $session['start_hash'] );
		$this->assertSame( $session['start_hash'], $batch0['previous_hash'] );
		$this->assertSame( Chain::batch_hash( $session['start_hash'], $started['session'], 0, self::NOW, $batch0['payload'] ), $batch0['hash'] );
	}

	public function test_the_next_session_starts_with_the_origins_the_last_one_ended_with(): void {
		$sessions = $this->sessions();
		$first    = $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW );
		$this->assertIsArray(
			$sessions->append(
				$this->store()->session( $first['session'] ) ?? array(),
				$this->batch( 1, array( $this->insert( 'c1#0', null, 'Typed by me.', array( array( 12, 'typed' ) ) ) ) ),
				self::NOW + 1000
			)
		);

		$second = $sessions->start( $this->post_id, $this->user_id, $this->paragraph( 'Typed by me.' ), 1, self::NOW + 60000 );

		$this->assertSame( array( array( 12, 'typed' ) ), $second['units'][0]['runs'] );
	}

	public function test_the_user_s_session_in_another_tab_stays_open_while_in_use_and_closes_once_idle(): void {
		$sessions = $this->sessions();
		$first    = $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW );
		$sessions->append( $this->session( $first['session'] ), $this->batch( 1, array( $this->insert( 'c1#0', null, 'Tab one.', array( array( 8, 'typed' ) ) ) ) ), self::NOW + 50000 );

		$second = $sessions->start( $this->post_id, $this->user_id, $this->paragraph( 'Tab one.' ), 1, self::NOW + 60000 );
		$this->assertNull( $this->session( $first['session'] )['ended_at'], 'Its last batch is recent: another tab is using it.' );

		$sessions->start( $this->post_id, $this->user_id, $this->paragraph( 'Tab one.' ), 1, self::NOW + 60000 + ( Sessions::OWN_IDLE_SECONDS + 60 ) * 1000 );
		$this->assertNotNull( $this->session( $first['session'] )['ended_at'], 'Idle long enough to be left by a crash or a lost close.' );
		$this->assertNotNull( $this->session( $second['session'] )['ended_at'] );
	}

	public function test_text_whose_batch_never_arrived_starts_the_next_session_as_unrecorded(): void {
		$sessions = $this->sessions();
		$first    = $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW );
		$sessions->append( $this->session( $first['session'] ), $this->batch( 1, array( $this->insert( 'c1#0', null, 'Sent.', array( array( 5, 'typed' ) ) ) ) ), self::NOW + 1000 );

		$second = $sessions->start( $this->post_id, $this->user_id, $this->paragraph( 'Sent.' ) . "\n\n" . $this->paragraph( 'Never sent.' ), 1, self::NOW + 60000 );

		$this->assertSame( array( array( 5, 'typed' ) ), $second['units'][0]['runs'] );
		$this->assertSame( array( array( 11, 'unrecorded' ) ), $second['units'][1]['runs'] );
	}

	public function test_batches_must_follow_in_order_and_a_repeat_gets_the_stored_answer(): void {
		$sessions = $this->sessions();
		$session  = $this->session( $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'] );
		$first    = $this->batch( 1, array( $this->insert( 'c1#0', null, 'One', array( array( 3, 'typed' ) ) ) ) );
		$second   = $this->batch( 2, array( $this->insert( 'c2#0', 'c1#0', 'Two', array( array( 3, 'typed' ) ) ) ) );

		$early = $sessions->append( $session, $second, self::NOW + 1 );
		$this->assertWPError( $early );
		$this->assertSame( 'written_by_human_batch_out_of_order', $early->get_error_code() );
		$this->assertSame( 1, $early->get_error_data()['expected'] ?? null );

		$stored = $sessions->append( $session, $first, self::NOW + 2 );
		$again  = $sessions->append( $session, $first, self::NOW + 3 );
		$this->assertIsArray( $stored );
		$this->assertIsArray( $again );
		$this->assertFalse( $stored['repeated'] );
		$this->assertTrue( $again['repeated'] );
		$this->assertSame( $stored['hash'], $again['hash'] );

		$conflict = $sessions->append( $session, $this->batch( 1, array( $this->insert( 'c9#0', null, 'Other', array( array( 5, 'typed' ) ) ) ) ), self::NOW + 4 );
		$this->assertWPError( $conflict );
		$this->assertSame( 'written_by_human_batch_conflict', $conflict->get_error_code() );

		$next = $sessions->append( $session, $second, self::NOW + 5 );
		$this->assertIsArray( $next );
		$this->assertSame( $stored['hash'], $this->store()->batch( $session['id'], 2 )['previous_hash'] ?? null, 'Each batch chains to the one before.' );
	}

	public function test_a_closed_session_takes_no_more_batches(): void {
		$sessions = $this->sessions();
		$id       = $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'];
		$this->assertTrue( $sessions->close( $this->session( $id ), 0, null, self::NOW + 1 ) );

		$result = $sessions->append( $this->session( $id ), $this->batch( 1, array( $this->insert( 'c1#0', null, 'Late', array( array( 4, 'typed' ) ) ) ) ), self::NOW + 2 );

		$this->assertWPError( $result );
		$this->assertSame( 'written_by_human_session_closed', $result->get_error_code() );
	}

	public function test_a_close_that_overtakes_a_batch_leaves_the_session_open(): void {
		$sessions = $this->sessions();
		$id       = $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'];

		$result = $sessions->close( $this->session( $id ), 1, null, self::NOW + 1 );

		$this->assertWPError( $result );
		$this->assertSame( 'written_by_human_batches_missing', $result->get_error_code() );
		$this->assertSame( 0, $result->get_error_data()['stored_last_seq'] ?? null );
		$this->assertNull( $this->session( $id )['ended_at'] );
	}

	public function test_another_user_s_session_is_closed_only_after_the_long_idle_time(): void {
		$sessions = $this->sessions();
		$other    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$theirs   = $sessions->start( $this->post_id, $other, '', 1, self::NOW )['session'];

		$sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW + ( Sessions::OWN_IDLE_SECONDS + 60 ) * 1000 );
		$this->assertNull( $this->session( $theirs )['ended_at'], 'Another user\'s session only closes after IDLE_SECONDS.' );

		$sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW + ( Sessions::IDLE_SECONDS + 120 ) * 1000 );
		$this->assertNotNull( $this->session( $theirs )['ended_at'] );
	}

	public function test_a_post_whose_record_is_full_takes_no_more_batches(): void {
		$sessions = new Sessions( $this->store(), new Projector(), new Replay(), new Payload(), 200 );
		$session  = $this->session( $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'] );

		$result = $sessions->append( $session, $this->batch( 1, array( $this->insert( 'c1#0', null, str_repeat( 'x', 300 ), array( array( 300, 'typed' ) ) ) ) ), self::NOW + 1 );

		$this->assertWPError( $result );
		$this->assertSame( 'written_by_human_record_full', $result->get_error_code() );
	}

	public function test_a_start_that_would_pass_the_record_limit_is_refused(): void {
		$sessions = new Sessions( $this->store(), new Projector(), new Replay(), new Payload(), 60 );

		$result = $sessions->start( $this->post_id, $this->user_id, $this->paragraph( str_repeat( 'Long text. ', 10 ) ), 1, self::NOW );

		$this->assertWPError( $result );
		$this->assertSame( 'written_by_human_record_full', $result->get_error_code() );
		$this->assertSame( array(), $this->store()->sessions_of_post( $this->post_id ), 'No session is created.' );
	}

	public function test_start_content_over_the_limit_is_refused(): void {
		$result = $this->sessions()->start( $this->post_id, $this->user_id, str_repeat( 'x', Sessions::MAX_CONTENT_BYTES + 1 ), 1, self::NOW );

		$this->assertWPError( $result );
		$this->assertSame( 'written_by_human_content_too_large', $result->get_error_code() );
	}

	public function test_a_batch_whose_ops_do_not_fit_the_session_is_refused_and_not_stored(): void {
		$sessions = $this->sessions();
		$id       = $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'];
		$bad      = array(
			'op'   => 'edit',
			'id'   => 'missing#0',
			'at'   => 0,
			'del'  => 0,
			'ins'  => 'x',
			'runs' => array( array( 1, 'typed' ) ),
		);

		$result = $sessions->append( $this->session( $id ), $this->batch( 1, array( $bad ) ), self::NOW + 1000 );

		$this->assertWPError( $result );
		$this->assertSame( 'written_by_human_batch_invalid', $result->get_error_code() );
		$this->assertNull( $this->store()->batch( $id, 1 ) );
	}

	public function test_a_session_never_labels_more_typed_text_than_its_typing_events_carried(): void {
		$sessions = $this->sessions();
		$id       = $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'];
		$forged   = (string) wp_json_encode(
			array(
				'seq'     => 1,
				'samples' => array(
					array(
						't'   => self::NOW,
						'ops' => array( $this->insert( 'c1#0', null, 'Claimed as typed.', array( array( 17, 'typed' ) ) ) ),
						'ev'  => array(
							'typedEvents' => 1,
							'typedChars'  => 3,
						),
					),
				),
			)
		);

		$result = $sessions->append( $this->session( $id ), $forged, self::NOW + 1000 );

		$this->assertWPError( $result );
		$this->assertSame( 'written_by_human_batch_invalid', $result->get_error_code() );
	}

	public function test_moved_text_cannot_be_typed_when_the_session_never_held_typed_text(): void {
		$sessions = $this->sessions();
		$id       = $sessions->start( $this->post_id, $this->user_id, $this->paragraph( 'Already there.' ), 1, self::NOW )['session'];
		$forged   = $this->insert( 'c1#0', '0#0', 'Words from nowhere.', array( array( 19, 'typed' ) ) ) + array( 'moved' => true );

		$result = $sessions->append( $this->session( $id ), $this->batch( 1, array( $forged ) ), self::NOW + 1000 );

		$this->assertWPError( $result );
		$this->assertStringContainsString( 'moved text labels 17 countable characters typed', $result->get_error_message() );
	}

	public function test_typed_text_split_off_or_moved_keeps_its_origin(): void {
		$sessions = $this->sessions();
		$session  = $this->session( $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'] );
		$this->assertIsArray( $sessions->append( $session, $this->batch( 1, array( $this->insert( 'c1#0', null, 'First half second half', array( array( 22, 'typed' ) ) ) ) ), self::NOW + 1000 ) );
		$split = (string) wp_json_encode(
			array(
				'seq'     => 2,
				'samples' => array(
					array(
						't'   => self::NOW,
						'ops' => array(
							array(
								'op'   => 'edit',
								'id'   => 'c1#0',
								'at'   => 10,
								'del'  => 12,
								'ins'  => '',
								'runs' => array(),
							),
							$this->insert( 'c2#0', 'c1#0', 'second half', array( array( 11, 'typed' ) ) ) + array( 'moved' => true ),
						),
						'ev'  => array(),
					),
				),
			)
		);
		$move  = (string) wp_json_encode(
			array(
				'seq'     => 3,
				'samples' => array(
					array(
						't'   => self::NOW,
						'ops' => array(
							array(
								'op' => 'remove',
								'id' => 'c2#0',
							),
							$this->insert( 'c3#0', null, 'second half', array( array( 11, 'typed' ) ) ) + array( 'moved' => true ),
						),
						'ev'  => array(),
					),
				),
			)
		);

		$this->assertIsArray( $sessions->append( $session, $split, self::NOW + 2000 ), 'Enter in the middle of typed text.' );
		$this->assertIsArray( $sessions->append( $session, $move, self::NOW + 3000 ), 'A cut and paste of typed text.' );
	}

	public function test_a_checkpoint_written_by_a_batch_stored_as_the_session_closed_is_not_used(): void {
		$sessions = $this->sessions();
		$session  = $this->session( $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'] );
		$sessions->append( $session, $this->batch( 1, array( $this->insert( 'c1#0', null, 'Before the end.', array( array( 15, 'typed' ) ) ) ) ), self::NOW + 1000 );
		$sessions->close( $session, 1, null, self::NOW + 2000 );
		$ended  = $this->session( $session['id'] )['ended_at'];
		$tables = $this->schema()->table_names();
		// The race: a batch passed the open check, the session closed, then the batch was stored.
		$this->db()->update( $tables['sessions'], array( 'ended_at' => null ), array( 'id' => $session['id'] ) );
		$sessions->append( $session, $this->batch( 2, array( $this->insert( 'c2#0', 'c1#0', 'After the end.', array( array( 14, 'typed' ) ) ) ) ), self::NOW + 9000 );
		$this->db()->update( $tables['sessions'], array( 'ended_at' => $ended ), array( 'id' => $session['id'] ) );

		$texts = array_column( $sessions->history_of_post( $this->post_id )->latest(), 'text' );

		$this->assertSame( array( 'Before the end.' ), $texts );
	}

	public function test_a_batch_stored_after_the_close_leaves_the_final_checkpoint_alone(): void {
		$sessions = $this->sessions();
		$session  = $this->session( $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'] );
		$sessions->append( $session, $this->batch( 1, array( $this->insert( 'c1#0', null, 'Before the end.', array( array( 15, 'typed' ) ) ) ) ), self::NOW + 1000 );
		$sessions->close( $this->session( $session['id'] ), 1, null, self::NOW + 2000 );
		$final = $this->store()->checkpoint( $session['id'] );

		// The race: this request read the session while it was open, and the close ran before it stored its batch.
		$stored = $sessions->append( $session, $this->batch( 2, array( $this->insert( 'c2#0', 'c1#0', 'After the end.', array( array( 14, 'typed' ) ) ) ) ), self::NOW + 9000 );

		$this->assertIsArray( $stored, 'The batch itself is kept in the chain.' );
		$this->assertNotNull( $final );
		$this->assertSame( $final, $this->store()->checkpoint( $session['id'] ) );
	}

	public function test_typing_events_of_a_split_sample_count_for_the_parts_in_later_batches(): void {
		$sessions = $this->sessions();
		$session  = $this->session( $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'] );
		$counts   = (string) wp_json_encode(
			array(
				'seq'     => 1,
				'samples' => array(
					array(
						't'   => self::NOW,
						'ops' => array( $this->insert( 'c1#0', null, 'First', array( array( 5, 'typed' ) ) ) ),
						'ev'  => array(
							'typedEvents' => 2,
							'typedChars'  => 11,
						),
					),
				),
			)
		);
		$rest     = (string) wp_json_encode(
			array(
				'seq'     => 2,
				'samples' => array(
					array(
						't'   => self::NOW,
						'ops' => array(
							array(
								'op'   => 'edit',
								'id'   => 'c1#0',
								'at'   => 5,
								'del'  => 0,
								'ins'  => ' second',
								'runs' => array( array( 7, 'typed' ) ),
							),
						),
						'ev'  => array(),
					),
				),
			)
		);

		$this->assertIsArray( $sessions->append( $session, $counts, self::NOW + 1000 ) );
		$this->assertIsArray( $sessions->append( $session, $rest, self::NOW + 2000 ), 'The second part carries no counts of its own.' );
	}

	public function test_a_stored_batch_that_does_not_fit_stops_the_replay_and_raises_no_origin(): void {
		$sessions = $this->sessions();
		$id       = $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'];
		$bad      = array(
			'op'   => 'edit',
			'id'   => 'missing#0',
			'at'   => 0,
			'del'  => 0,
			'ins'  => 'x',
			'runs' => array( array( 1, 'typed' ) ),
		);
		// Written past the checks, as a damaged or edited database would hold it.
		$this->store()->insert_batch( $id, 1, self::NOW + 1000, $this->batch( 1, array( $bad, $this->insert( 'c1#0', null, 'After the fault.', array( array( 16, 'typed' ) ) ) ) ), 'x', 'y' );

		$started  = array();
		$warnings = $this->capture_warnings(
			function () use ( $sessions, &$started ): void {
				$started = $sessions->start( $this->post_id, $this->user_id, $this->paragraph( 'After the fault.' ), 1, self::NOW + 60000 );
			}
		);

		$this->assertSame( array( array( 16, 'unrecorded' ) ), $started['units'][0]['runs'] ?? null );
		$this->assertNotEmpty( $warnings );
		$this->assertStringContainsString( 'batch 1: op 0', implode( ' ', $warnings ) );
	}

	public function test_a_broken_earlier_session_never_stops_a_start_and_never_raises_an_origin(): void {
		$sessions = $this->sessions();
		$broken   = $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'];
		$tables   = $this->schema()->table_names();
		$this->db()->update( $tables['batches'], array( 'payload' => 'not deflate data' ), array( 'session_id' => $broken ) );
		$this->db()->update( $tables['sessions'], array( 'checkpoint' => 'not deflate data' ), array( 'id' => $broken ) );

		$started  = array();
		$warnings = $this->capture_warnings(
			function () use ( $sessions, &$started ): void {
				$started = $sessions->start( $this->post_id, $this->user_id, $this->paragraph( 'Text.' ), 1, self::NOW + 60000 );
			}
		);

		$this->assertSame( array( array( 5, 'unrecorded' ) ), $started['units'][0]['runs'] ?? null );
		$this->assertNotEmpty( $warnings, 'The unreadable checkpoint and batch are reported.' );
	}

	public function test_a_checkpoint_plus_later_batches_equals_a_full_replay(): void {
		$sessions = $this->sessions();
		$session  = $this->session( $sessions->start( $this->post_id, $this->user_id, $this->paragraph( 'Already there.' ), 1, self::NOW )['session'] );
		$sessions->append( $session, $this->batch( 1, array( $this->insert( 'c1#0', '0#0', 'One more line.', array( array( 14, 'typed' ) ) ) ) ), self::NOW + 1000 );
		$sessions->append(
			$session,
			$this->batch(
				2,
				array(
					array(
						'op'   => 'edit',
						'id'   => '0#0',
						'at'   => 0,
						'del'  => 7,
						'ins'  => 'Still',
						'runs' => array( array( 5, 'typed' ) ),
					),
				)
			),
			self::NOW + 2000
		);

		$this->assertSame( array(), $sessions->verify( $session ), 'The kept checkpoint equals a replay from batch 0.' );
		$this->assertSame( "Still there.\nOne more line.", implode( "\n", array_column( $sessions->history_of_post( $this->post_id )->latest(), 'text' ) ) );
	}

	public function test_verify_finds_a_changed_batch_and_a_changed_checkpoint(): void {
		$sessions = $this->sessions();
		$session  = $this->session( $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'] );
		$sessions->append( $session, $this->batch( 1, array( $this->insert( 'c1#0', null, 'Honest text.', array( array( 12, 'typed' ) ) ) ) ), self::NOW + 1000 );
		$tables = $this->schema()->table_names();

		$this->db()->update(
			$tables['batches'],
			array( 'received_ms' => self::NOW + 999 ),
			array(
				'session_id' => $session['id'],
				'seq'        => 1,
			)
		);
		$this->assertStringContainsString( 'batch 1 was changed', implode( ' ', $sessions->verify( $session ) ) );

		$this->db()->update(
			$tables['batches'],
			array( 'received_ms' => self::NOW + 1000 ),
			array(
				'session_id' => $session['id'],
				'seq'        => 1,
			)
		);
		$this->db()->update( $tables['sessions'], array( 'checkpoint' => gzdeflate( '{"v":1}' ) ), array( 'id' => $session['id'] ) );
		$warnings = $this->capture_warnings(
			function () use ( $sessions, $session, &$problems ): void {
				$problems = $sessions->verify( $session );
			}
		);
		$this->assertContains( 'checkpoint: missing or unreadable', $problems ?? array() );
		$this->assertNotEmpty( $warnings );

		$this->assertNull( $sessions->rebuild( $session ) );
		$this->assertSame( array(), $sessions->verify( $session ), 'A rebuild restores the checkpoint from the batches.' );
	}

	public function test_active_time_counts_long_pauses_as_two_minutes(): void {
		$sessions = $this->sessions();
		$session  = $this->session( $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'] );
		$sessions->append( $session, $this->batch( 1, array( $this->insert( 'c1#0', null, 'One', array( array( 3, 'typed' ) ) ) ) ), self::NOW + 30000 );
		$sessions->append(
			$session,
			$this->batch(
				2,
				array(
					array(
						'op'   => 'edit',
						'id'   => 'c1#0',
						'at'   => 3,
						'del'  => 0,
						'ins'  => ' two',
						'runs' => array( array( 4, 'typed' ) ),
					),
				)
			),
			self::NOW + 30000 + 600000
		);

		$active = $this->db()->get_var( $this->db()->prepare( 'SELECT active_ms FROM %i WHERE id = %d', $this->schema()->table_names()['sessions'], $session['id'] ) );

		$this->assertSame( 30000 + 120000, (int) $active );
	}

	public function test_the_newest_session_by_last_batch_lends_the_shared_ends(): void {
		$sessions = $this->sessions();
		$older    = $this->session( $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'] );
		$other    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$newer    = $this->session( $sessions->start( $this->post_id, $other, '', 1, self::NOW + 1000 )['session'] );
		$sessions->append( $newer, $this->batch( 1, array( $this->insert( 'n1#0', null, 'Shared start, newer end', array( array( 23, 'unattributed' ) ) ) ) ), self::NOW + 2000 );
		// The session started first sends its batch last: it is the most recently active one.
		$sessions->append( $older, $this->batch( 1, array( $this->insert( 'o1#0', null, 'Shared start, older end', array( array( 23, 'typed' ) ) ) ) ), self::NOW + 3000 );

		$latest = $sessions->history_of_post( $this->post_id )->latest();

		$this->assertSame( 'Shared start, older end', $latest[0]['text'] ?? null );
	}

	public function test_batches_that_arrived_after_the_close_are_not_replayed(): void {
		$sessions = $this->sessions();
		$id       = $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'];
		$sessions->close( $this->session( $id ), 0, null, self::NOW + 1000 );
		$late  = $this->batch( 1, array( $this->insert( 'c1#0', null, 'Late text', array( array( 9, 'typed' ) ) ) ) );
		$bytes = $late;
		$this->store()->insert_batch( $id, 1, self::NOW + 5000, $bytes, 'x', 'y' );

		$started = $sessions->start( $this->post_id, $this->user_id, $this->paragraph( 'Late text' ), 1, self::NOW + 60000 );

		$this->assertSame( array( array( 9, 'unrecorded' ) ), $started['units'][0]['runs'] );
	}

	public function test_a_start_after_many_sessions_needs_about_the_memory_of_a_start_after_one(): void {
		if ( ! function_exists( 'memory_reset_peak_usage' ) ) {
			$this->markTestSkipped( 'Measuring the peak of one call needs PHP 8.2.' );
		}
		$sessions = $this->sessions();
		$content  = implode( "\n\n", array_map( fn( int $i ): string => $this->paragraph( str_repeat( "Paragraph $i of a long post. ", 10 ) ), range( 1, 60 ) ) );
		$peaks    = array();
		for ( $i = 1; $i <= 31; $i++ ) {
			gc_collect_cycles();
			$base = memory_get_usage();
			memory_reset_peak_usage();
			$id          = $sessions->start( $this->post_id, $this->user_id, $content, 1, self::NOW + $i * 10000 )['session'];
			$peaks[ $i ] = memory_get_peak_usage() - $base;
			$sessions->close( $this->session( $id ), 0, null, self::NOW + $i * 10000 + 1000 );
		}

		$this->assertLessThan( 1.5 * $peaks[2], $peaks[31], 'Thirty earlier sessions are read one at a time, not held together.' );
	}

	public function test_a_session_left_open_for_a_day_is_closed_at_its_last_batch(): void {
		$sessions  = $this->sessions();
		$abandoned = $this->session( $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'] );
		$sessions->append( $abandoned, $this->batch( 1, array( $this->insert( 'c1#0', null, 'Left behind.', array( array( 12, 'typed' ) ) ) ) ), self::NOW + 5000 );
		$other_post = self::factory()->post->create( array( 'post_author' => $this->user_id ) );
		$recent     = $sessions->start( $other_post, $this->user_id, '', 1, self::NOW + Sessions::ABANDONED_SECONDS * 1000 )['session'];

		$closed = $sessions->close_abandoned( self::NOW + Sessions::ABANDONED_SECONDS * 1000 + 6000 );

		$this->assertSame( 1, $closed );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', intdiv( self::NOW + 5000, 1000 ) ), $this->session( $abandoned['id'] )['ended_at'], 'It ends with its last batch.' );
		$this->assertNull( $this->session( $recent )['ended_at'], 'Six seconds idle: still open.' );
	}

	public function test_turning_recording_off_closes_every_open_session_of_the_user(): void {
		$sessions = $this->sessions();
		$id       = $sessions->start( $this->post_id, $this->user_id, '', 1, self::NOW )['session'];

		$sessions->close_all_of_user( $this->user_id, self::NOW + 1000 );

		$this->assertNotNull( $this->session( $id )['ended_at'] );
	}

	/**
	 * The service with fresh dependencies.
	 */
	private function sessions(): Sessions {
		return new Sessions( $this->store(), new Projector(), new Replay(), new Payload() );
	}

	/**
	 * Database access.
	 */
	private function store(): Store {
		return new Store( $this->db(), $this->schema() );
	}

	/**
	 * Reads a session row that must exist.
	 *
	 * @param int $id Session ID.
	 * @return array<mixed>
	 */
	private function session( int $id ): array {
		$session = $this->store()->session( $id );
		$this->assertNotNull( $session );

		return $session;
	}

	/**
	 * Serialised paragraph block.
	 *
	 * @param string $text Text.
	 */
	private function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>" . esc_html( $text ) . "</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * Batch JSON with one sample whose typing events carry exactly the typed text of its ops,
	 * as an honest browser sends it.
	 *
	 * @param int                $seq Sequence number.
	 * @param list<array<mixed>> $ops Ops.
	 */
	private function batch( int $seq, array $ops ): string {
		$typed = 0;
		foreach ( $ops as $op ) {
			$text  = Text::code_points( (string) ( $op['ins'] ?? $op['text'] ?? '' ) );
			$index = 0;
			foreach ( $op['runs'] ?? array() as $run ) {
				for ( $i = 0; $i < $run[0]; $i++, $index++ ) {
					if ( 'typed' === $run[1] && ! Text::is_whitespace( $text[ $index ] ?? ' ' ) ) {
						++$typed;
					}
				}
			}
		}

		return (string) wp_json_encode(
			array(
				'seq'     => $seq,
				'samples' => array(
					array(
						't'   => self::NOW,
						'ops' => $ops,
						'ev'  => array(
							'typedEvents' => 1,
							'typedChars'  => $typed,
						),
					),
				),
			)
		);
	}

	/**
	 * An insert op.
	 *
	 * @param string                         $id    Unit id.
	 * @param string|null                    $after Anchor.
	 * @param string                         $text  Text.
	 * @param list<array{0: int, 1: string}> $runs  Runs.
	 * @return array<string, mixed>
	 */
	private function insert( string $id, ?string $after, string $text, array $runs ): array {
		return array(
			'op'       => 'insert',
			'id'       => $id,
			'after'    => $after,
			'text'     => $text,
			'excluded' => false,
			'runs'     => $runs,
		);
	}
}
