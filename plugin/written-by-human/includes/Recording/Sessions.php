<?php
/**
 * Writing sessions: start with origins, append batches in order, close.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Recording;

use WrittenByHuman\Projection\Projector;

defined( 'ABSPATH' ) || exit;

/**
 * The server side of recording (PLAN.md sections 3.4 and 5).
 *
 * A session starts from the content the editor loaded. Its start units take their origins
 * from the states of the earlier sessions of the post; the result is stored as the session's
 * batch 0 and returned to the browser. The browser's batches then follow in sequence. Each one
 * is checked against the session's checkpoint before it is stored, and the checkpoint moves
 * forward with it; a repeat of a stored batch is answered as before, so resending is harmless.
 * Every way a session ends goes through finalise().
 *
 * @phpstan-import-type SessionRow from Store
 * @phpstan-import-type UnitRuns from Replay
 */
final class Sessions {

	/**
	 * A session with no batch for this long is closed when another session starts on its post
	 * (30 minutes proposed in M0; checked against the calibration sessions).
	 */
	public const IDLE_SECONDS = 1800;

	/**
	 * A user's own session with no batch for this long is closed when the same user starts
	 * another session on the post: a session left by a crash or a lost page-hide request. A
	 * session that sent a batch more recently belongs to another tab still in use, so it stays
	 * open; closing it would end that tab's session at its next batch (PLAN.md section 3.4).
	 */
	public const OWN_IDLE_SECONDS = 120;

	/**
	 * Stored bytes per post after which recording stops for the post (PLAN.md section 6).
	 */
	public const MAX_POST_BYTES = 10485760;

	/**
	 * Largest start content accepted, in bytes: far above any post written in the editor, low
	 * enough that a start cannot be used to make the server project arbitrary amounts of text.
	 */
	public const MAX_CONTENT_BYTES = 5242880;

	/**
	 * An open session with no batch for this long (a day) is closed by the hourly background
	 * job: a crash or a lost page-hide request left it, and no later start on its post closed
	 * it. A day, not IDLE_SECONDS, so an author who comes back to an open tab after a break
	 * rarely finds the session closed and the first text typed after the break unrecorded.
	 */
	public const ABANDONED_SECONDS = 86400;

	/**
	 * Constructor.
	 *
	 * @param Store     $store          Database access.
	 * @param Projector $projector      PHP projector.
	 * @param Replay    $replay         Origin replay core.
	 * @param Payload   $payload        Wire and storage formats.
	 * @param int       $max_post_bytes Stored bytes per post after which recording stops.
	 */
	public function __construct(
		private readonly Store $store,
		private readonly Projector $projector,
		private readonly Replay $replay,
		private readonly Payload $payload,
		private readonly int $max_post_bytes = self::MAX_POST_BYTES
	) {
	}

	/**
	 * Starts a session on a post.
	 *
	 * Closes the idle open sessions on the post (see close_stale()), projects the start
	 * content, gives its units their origins from the earlier sessions and stores them as
	 * batch 0 with the session's first checkpoint. The projector rejects content that is not
	 * valid UTF-8 with an InvalidArgumentException, so callers check the encoding first.
	 *
	 * @param int    $post_id        Post ID.
	 * @param int    $user_id        User ID.
	 * @param string $content        Content the editor loaded (serialised blocks).
	 * @param int    $notice_version Recording notice version the user accepted.
	 * @param int    $now_ms         Server time in milliseconds.
	 * @return array{session: int, units: list<array<mixed>>}|\WP_Error The session, or why it
	 *                                                                  cannot start.
	 * @phpstan-return array{session: int, units: list<UnitRuns>}|\WP_Error
	 * @throws StoreError When the session cannot be stored.
	 */
	public function start( int $post_id, int $user_id, string $content, int $notice_version, int $now_ms ): array|\WP_Error {
		if ( strlen( $content ) > self::MAX_CONTENT_BYTES ) {
			return new \WP_Error( 'written_by_human_content_too_large', 'The post is too large to record.', array( 'status' => 413 ) );
		}
		$units = $this->projector->project( $content );
		$this->close_stale( $post_id, $user_id, $now_ms );

		$earlier    = $this->store->sessions_of_post( $post_id );
		$start      = $this->replay->start_state( $units, $this->history( $earlier ) );
		$start_runs = $this->replay->unit_runs( $start );
		$bytes      = $this->payload->encode_start( $start_runs );
		if ( $this->store->stored_bytes( $post_id ) + strlen( $bytes ) > $this->max_post_bytes ) {
			return new \WP_Error( 'written_by_human_record_full', 'The record of this post has reached its size limit.', array( 'status' => 409 ) );
		}

		$start_hash = Chain::start_hash( Projector::join( $units ) );
		$previous   = array() === $earlier ? null : $earlier[ count( $earlier ) - 1 ]['id'];
		$session_id = $this->store->create_session( $post_id, $user_id, $previous, $notice_version, $start_hash, self::utc( $now_ms ) );

		$hash = Chain::batch_hash( $start_hash, $session_id, 0, $now_ms, $bytes );
		if ( ! $this->store->insert_batch( $session_id, 0, $now_ms, $bytes, $start_hash, $hash ) ) {
			throw new StoreError( 'Batch 0 of a new session already exists.' );
		}
		$this->save( $session_id, Checkpoint::start( $start, $now_ms ) );

		return array(
			'session' => $session_id,
			'units'   => $start_runs,
		);
	}

	/**
	 * Appends a batch the browser sent, after checking it against the session's checkpoint.
	 *
	 * @param array<mixed> $session Session row.
	 * @param string       $bytes   Exact request body.
	 * @param int          $now_ms  Server time in milliseconds.
	 * @return array{seq: int, hash: string, repeated: bool}|\WP_Error
	 * @phpstan-param SessionRow $session
	 * @throws StoreError When the batch cannot be stored.
	 */
	public function append( array $session, string $bytes, int $now_ms ): array|\WP_Error {
		if ( null !== $session['ended_at'] ) {
			return new \WP_Error( 'written_by_human_session_closed', 'The session is closed; start a new one.', array( 'status' => 409 ) );
		}

		$batch = $this->payload->decode_batch( $bytes );
		if ( $batch instanceof \WP_Error ) {
			return $batch;
		}
		$seq = $batch['seq'];

		$stored = $this->store->batch( $session['id'], $seq );
		if ( null !== $stored ) {
			return $this->repeat( $stored, $bytes );
		}

		$last     = $this->store->last_batch( $session['id'] );
		$expected = null === $last ? 0 : $last['seq'] + 1;
		if ( null === $last || $seq !== $expected ) {
			return new \WP_Error(
				'written_by_human_batch_out_of_order',
				'The batch does not follow the last stored batch.',
				array(
					'status'   => 409,
					'expected' => $expected,
				)
			);
		}

		if ( $this->store->stored_bytes( $session['post_id'] ) + strlen( $bytes ) > $this->max_post_bytes ) {
			return new \WP_Error( 'written_by_human_record_full', 'The record of this post has reached its size limit.', array( 'status' => 409 ) );
		}

		list( $current, $problem ) = $this->caught_up( $session, false );
		if ( null === $current || null !== $problem ) {
			// The stored record cannot be continued: the session ends, the browser starts anew.
			wp_trigger_error( __METHOD__, sprintf( 'Session %1$d: %2$s', $session['id'], $problem ?? 'no checkpoint' ), E_USER_NOTICE );
			$this->finalise( $session, $this->end_time( $session, $now_ms ), null );
			return new \WP_Error( 'written_by_human_session_broken', 'The stored record of this session cannot be continued; start a new session.', array( 'status' => 409 ) );
		}

		$next = $current->advance( $this->replay, $batch, $now_ms );
		if ( is_string( $next ) ) {
			return new \WP_Error( 'written_by_human_batch_invalid', 'The batch does not fit the session: ' . $next, array( 'status' => 400 ) );
		}

		$hash = Chain::batch_hash( $last['hash'], $session['id'], $seq, $now_ms, $bytes );
		if ( ! $this->store->insert_batch( $session['id'], $seq, $now_ms, $bytes, $last['hash'], $hash ) ) {
			// A simultaneous request stored this sequence number first; it moves the checkpoint.
			$stored = $this->store->batch( $session['id'], $seq );
			return null === $stored ? new \WP_Error( 'written_by_human_batch_conflict', 'The batch could not be stored.', array( 'status' => 409 ) ) : $this->repeat( $stored, $bytes );
		}
		$this->save( $session['id'], $next, true );

		return array(
			'seq'      => $seq,
			'hash'     => $hash,
			'repeated' => false,
		);
	}

	/**
	 * Closes a session once every batch the browser sent has arrived.
	 *
	 * @param array<mixed> $session    Session row.
	 * @param int          $last_seq   Last sequence number the browser sent.
	 * @param string|null  $client_end The browser's final projection hash, a cross-check.
	 * @param int          $now_ms     Server time in milliseconds.
	 * @return true|\WP_Error
	 * @phpstan-param SessionRow $session
	 * @throws StoreError When the session cannot be updated.
	 */
	public function close( array $session, int $last_seq, ?string $client_end, int $now_ms ): bool|\WP_Error {
		if ( null !== $session['ended_at'] ) {
			return true;
		}

		$last = $this->store->last_batch( $session['id'] );
		if ( null === $last || $last['seq'] !== $last_seq ) {
			return new \WP_Error(
				'written_by_human_batches_missing',
				'Batches the browser sent have not all arrived; the session stays open.',
				array(
					'status'          => 409,
					'stored_last_seq' => null === $last ? -1 : $last['seq'],
				)
			);
		}

		$this->finalise( $session, self::utc( $now_ms ), $client_end );

		return true;
	}

	/**
	 * Closes every open session of a user on the current site, when recording is turned off.
	 *
	 * @param int $user_id User ID.
	 * @param int $now_ms  Server time in milliseconds.
	 * @throws StoreError When a session cannot be updated.
	 */
	public function close_all_of_user( int $user_id, int $now_ms ): void {
		foreach ( $this->store->open_sessions_of_user( $user_id ) as $session ) {
			$this->finalise( $session, $this->end_time( $session, $now_ms ), null );
		}
	}

	/**
	 * Closes the open sessions of the current site that had no batch for ABANDONED_SECONDS,
	 * looking at the oldest open sessions first; each ends at the time of its last batch.
	 *
	 * @param int $now_ms Server time in milliseconds.
	 * @param int $limit  Most open sessions looked at.
	 * @return int Number of sessions closed.
	 * @throws StoreError When a session cannot be updated.
	 */
	public function close_abandoned( int $now_ms, int $limit = 50 ): int {
		$closed = 0;
		foreach ( $this->store->open_sessions( $limit ) as $session ) {
			$end = $this->end_time( $session, $now_ms );
			if ( $now_ms - (int) strtotime( $end . ' UTC' ) * 1000 >= self::ABANDONED_SECONDS * 1000 ) {
				$this->finalise( $session, $end, null );
				++$closed;
			}
		}

		return $closed;
	}

	/**
	 * The history of a post's sessions, with each session as it ended or as it is now when it
	 * is open: what a session start and the facts of the saved content take origins from.
	 *
	 * @param int $post_id Post ID.
	 */
	public function history_of_post( int $post_id ): History {
		return $this->history( $this->store->sessions_of_post( $post_id ) );
	}

	/**
	 * Checks one session: its chain, and whether its stored checkpoint equals a replay of its
	 * batches from batch 0.
	 *
	 * @param array<mixed> $session Session row.
	 * @return list<string> The problems found; empty when the session is sound.
	 * @phpstan-param SessionRow $session
	 */
	public function verify( array $session ): array {
		$problems = array();
		try {
			$chain = Chain::verify( $session['id'], $session['start_hash'], $this->store->batches( $session['id'] ) );
			if ( null !== $chain ) {
				$problems[] = 'chain: ' . $chain;
			}
		} catch ( StoreError $error ) {
			$problems[] = 'chain: ' . $error->getMessage();
		}

		list( $replayed, $problem ) = $this->caught_up( $session, true );
		if ( null !== $problem ) {
			$problems[] = 'replay: ' . $problem;
		}
		$stored = $this->load( $session['id'] );
		if ( null === $stored ) {
			$problems[] = 'checkpoint: missing or unreadable';
		} elseif ( null !== $replayed && $stored->data( $this->replay ) !== $replayed->data( $this->replay ) ) {
			$problems[] = sprintf( 'checkpoint: differs from the replay of the batches (checkpoint at batch %1$d, replay at batch %2$d)', $stored->seq, $replayed->seq );
		}

		return $problems;
	}

	/**
	 * Rebuilds a session's checkpoint by replaying its batches from batch 0.
	 *
	 * @param array<mixed> $session Session row.
	 * @return string|null Why the replay stopped early, or null.
	 * @phpstan-param SessionRow $session
	 * @throws StoreError When the checkpoint cannot be stored.
	 */
	public function rebuild( array $session ): ?string {
		list( $replayed, $problem ) = $this->caught_up( $session, true );
		if ( null !== $replayed ) {
			$this->save( $session['id'], $replayed );
		}

		return $problem;
	}

	/**
	 * Server time in milliseconds since the epoch.
	 */
	public static function now_ms(): int {
		return (int) floor( microtime( true ) * 1000 );
	}

	/**
	 * Ends a session: its checkpoint is brought up to its last batch received before the end
	 * (batches that arrived later are not part of it), and the hash of its final text is kept.
	 *
	 * @param array<mixed> $session    Session row.
	 * @param string       $ended_at   End time, UTC "Y-m-d H:i:s".
	 * @param string|null  $client_end The browser's final projection hash, a cross-check.
	 * @phpstan-param SessionRow $session
	 * @throws StoreError When the session cannot be updated.
	 */
	private function finalise( array $session, string $ended_at, ?string $client_end ): void {
		$session['ended_at']     = $ended_at;
		list( $final, $problem ) = $this->caught_up( $session, false );
		$end_hash                = null;
		if ( null !== $problem ) {
			wp_trigger_error( __METHOD__, sprintf( 'Session %1$d: %2$s; it ends at the last batch that fits.', $session['id'], $problem ), E_USER_NOTICE );
		}
		if ( null !== $final ) {
			$this->save( $session['id'], $final );
			$end_hash = Chain::start_hash( Projector::join( $final->units( $this->replay ) ) );
		}
		$this->store->close_session( $session['id'], $ended_at, $client_end, $end_hash );
	}

	/**
	 * Brings a session's checkpoint up to its last stored batch, or up to its end when it is
	 * closed. It fails closed: it stops at a missing, unreadable or late batch and at the first
	 * batch that does not fit, so a broken record never gives text a better origin.
	 *
	 * @param array<mixed> $session      Session row.
	 * @param bool         $from_batch_0 Ignore the stored checkpoint and replay from batch 0.
	 * @return array{0: Checkpoint|null, 1: string|null} The furthest checkpoint reached (null
	 *                                                   without a usable batch 0), and why it
	 *                                                   stopped early.
	 * @phpstan-param SessionRow $session
	 */
	private function caught_up( array $session, bool $from_batch_0 ): array {
		$checkpoint = $from_batch_0 ? null : $this->load( $session['id'] );
		$ended      = null === $session['ended_at'] ? null : (int) strtotime( $session['ended_at'] . ' UTC' );
		if ( null !== $checkpoint && null !== $ended && intdiv( $checkpoint->last_ms, 1000 ) > $ended ) {
			// Written by a batch stored as the session was closed: that batch is not part of it.
			$checkpoint = null;
		}
		try {
			if ( null === $checkpoint ) {
				$first = $this->store->batch( $session['id'], 0 );
				$units = null === $first ? null : $this->payload->decode_start( $first['payload'] );
				if ( null === $first || ! is_array( $units ) ) {
					return array( null, 'batch 0 is missing or unreadable' );
				}
				$checkpoint = Checkpoint::start( $this->replay->state_from_runs( $units ), $first['received_ms'] );
			}

			foreach ( $this->store->batches_after( $session['id'], $checkpoint->seq ) as $batch ) {
				if ( null !== $ended && intdiv( $batch['received_ms'], 1000 ) > $ended ) {
					break;
				}
				$decoded = $this->payload->decode_batch( $batch['payload'] );
				if ( $decoded instanceof \WP_Error ) {
					return array( $checkpoint, sprintf( 'batch %d cannot be decoded', $batch['seq'] ) );
				}
				$next = $checkpoint->advance( $this->replay, $decoded, $batch['received_ms'] );
				if ( is_string( $next ) ) {
					return array( $checkpoint, sprintf( 'batch %1$d: %2$s', $batch['seq'], $next ) );
				}
				$checkpoint = $next;
			}
		} catch ( StoreError $error ) {
			return array( $checkpoint, $error->getMessage() );
		}

		return array( $checkpoint, null );
	}

	/**
	 * Folds sessions into a history one at a time, with their checkpoints brought up to date,
	 * so only one session's checkpoint is held at once. A session without a usable batch 0 is
	 * left out; one whose record breaks keeps the state up to there.
	 *
	 * @param list<array<mixed>> $sessions Session rows.
	 * @phpstan-param list<SessionRow> $sessions
	 */
	private function history( array $sessions ): History {
		$history = new History();
		foreach ( $sessions as $session ) {
			list( $checkpoint, $problem ) = $this->caught_up( $session, false );
			if ( null !== $problem ) {
				wp_trigger_error( __METHOD__, sprintf( 'Session %1$d: %2$s; its text keeps the origins up to there.', $session['id'], $problem ), E_USER_NOTICE );
			}
			if ( null !== $checkpoint ) {
				$history->add( $session, $checkpoint->data( $this->replay ) );
			}
		}

		return $history;
	}

	/**
	 * Reads a session's checkpoint.
	 *
	 * @param int $session_id Session ID.
	 * @return Checkpoint|null Null when there is none or it cannot be read (it is a cache: the
	 *                         caller replays the batches instead).
	 */
	private function load( int $session_id ): ?Checkpoint {
		try {
			$bytes = $this->store->checkpoint( $session_id );
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_NOTICE );
			return null;
		}
		if ( null === $bytes ) {
			return null;
		}
		$data = $this->payload->decode_checkpoint( $bytes );
		if ( $data instanceof \WP_Error ) {
			wp_trigger_error( __METHOD__, sprintf( 'Session %1$d: %2$s', $session_id, $data->get_error_message() ), E_USER_NOTICE );
			return null;
		}

		return Checkpoint::from_data( $data );
	}

	/**
	 * Stores a session's checkpoint.
	 *
	 * @param int        $session_id Session ID.
	 * @param Checkpoint $checkpoint Checkpoint.
	 * @param bool       $only_open  Write only while the session is open (a new batch).
	 * @throws StoreError When it cannot be stored.
	 */
	private function save( int $session_id, Checkpoint $checkpoint, bool $only_open = false ): void {
		$this->store->save_checkpoint( $session_id, $this->payload->encode_checkpoint( $checkpoint->data( $this->replay ) ), $checkpoint->active_ms, $only_open );
	}

	/**
	 * Answers a repeated batch: the same bytes get the stored result, other bytes a conflict.
	 *
	 * @param array{seq: int, hash: string, payload: string} $stored Stored batch.
	 * @param string                                         $bytes  Bytes sent now.
	 * @return array{seq: int, hash: string, repeated: bool}|\WP_Error
	 */
	private function repeat( array $stored, string $bytes ): array|\WP_Error {
		if ( $stored['payload'] !== $bytes ) {
			return new \WP_Error( 'written_by_human_batch_conflict', 'A different batch with this sequence number is stored.', array( 'status' => 409 ) );
		}

		return array(
			'seq'      => $stored['seq'],
			'hash'     => $stored['hash'],
			'repeated' => true,
		);
	}

	/**
	 * Closes the open sessions on the post that are idle: the user's own after OWN_IDLE_SECONDS,
	 * anyone else's after IDLE_SECONDS.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID starting a session.
	 * @param int $now_ms  Server time in milliseconds.
	 * @throws StoreError When a session cannot be updated.
	 */
	private function close_stale( int $post_id, int $user_id, int $now_ms ): void {
		foreach ( $this->store->sessions_of_post( $post_id ) as $session ) {
			if ( null !== $session['ended_at'] ) {
				continue;
			}
			$end     = $this->end_time( $session, $now_ms );
			$idle_ms = $now_ms - (int) strtotime( $end . ' UTC' ) * 1000;
			$limit   = $session['user_id'] === $user_id ? self::OWN_IDLE_SECONDS : self::IDLE_SECONDS;
			if ( $idle_ms >= $limit * 1000 ) {
				$this->finalise( $session, $end, null );
			}
		}
	}

	/**
	 * End time of a session the server closes: the time of its last batch.
	 *
	 * @param array<mixed> $session Session row.
	 * @param int          $now_ms  Server time in milliseconds, when nothing else is known.
	 * @phpstan-param SessionRow $session
	 */
	private function end_time( array $session, int $now_ms ): string {
		$last = $this->store->last_batch( $session['id'] );

		return null === $last ? $session['started_at'] : self::utc( min( $last['received_ms'], $now_ms ) );
	}

	/**
	 * Formats milliseconds since the epoch as a UTC database time.
	 *
	 * @param int $ms Milliseconds since the epoch.
	 */
	private static function utc( int $ms ): string {
		return gmdate( 'Y-m-d H:i:s', intdiv( $ms, 1000 ) );
	}
}
