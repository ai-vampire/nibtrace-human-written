<?php
/**
 * The wire format of batches: structural validation of what the browser sends, and the
 * server's own batch 0.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Recording;

defined( 'ABSPATH' ) || exit;

/**
 * Decodes and checks batch payloads (PLAN.md sections 3.4 and 6).
 *
 * The checks are structural: types, known keys, sizes, and origin runs that cover the
 * inserted text exactly. Whether an op fits the replayed state is the replay's concern.
 * Every decoded op has all keys, so the replay never guesses.
 *
 * @phpstan-type Run array{0: int, 1: string}
 * @phpstan-type Op array{op: string, id: string, from: string, to: string, excluded: bool, at: int, del: int, ins: string, after: string|null, text: string, runs: list<Run>, moved: bool}
 * @phpstan-type Sample array{t: int, ops: list<Op>, ev: array<string, int>}
 * @phpstan-type Batch array{seq: int, samples: list<Sample>}
 * @phpstan-type StartUnit array{id: string, text: string, excluded: bool, runs: list<Run>}
 * @phpstan-type CheckpointData array{seq: int, units: list<StartUnit>, moved: int, typed_events: int, typed_claimed: int, typed_in_state: int, typed_removed: int, active_ms: int, last_ms: int}
 */
final class Payload {

	/**
	 * Largest batch the browser may send, in bytes: what a page-hide request can carry.
	 */
	public const MAX_BATCH_BYTES = 65536;

	/**
	 * Event counts a sample may carry (src/record/model.ts, EventCounts).
	 */
	public const EVENT_COUNTS = array(
		'typedEvents',
		'typedChars',
		'maxTypedChunk',
		'unkeyedTextEvents',
		'unkeyedChars',
		'deleteEvents',
		'pasteEvents',
		'dropEvents',
		'cutEvents',
		'undoKeys',
		'compositionEvents',
	);

	/**
	 * Longest unit id accepted.
	 */
	private const MAX_ID_LENGTH = 200;

	/**
	 * Decodes a batch the browser sent.
	 *
	 * @param string $bytes Request body.
	 * @return array<mixed>|\WP_Error The batch, or why it was refused.
	 * @phpstan-return Batch|\WP_Error
	 */
	public function decode_batch( string $bytes ): array|\WP_Error {
		if ( strlen( $bytes ) > self::MAX_BATCH_BYTES ) {
			return $this->error( 'written_by_human_batch_too_large', 'The batch is larger than 64 KB.', 413 );
		}

		$data = $this->decode_json( $bytes );
		if ( ! is_array( $data ) ) {
			return $this->error( 'written_by_human_batch_invalid', 'The batch is not a JSON object with valid UTF-8 text.' );
		}
		$unknown = array_diff( array_keys( $data ), array( 'seq', 'samples', 'projection_mismatch' ) );
		if ( array() !== $unknown ) {
			return $this->error( 'written_by_human_batch_invalid', 'The batch has unknown fields.' );
		}
		if ( ! is_int( $data['seq'] ?? null ) || $data['seq'] < 1 ) {
			return $this->error( 'written_by_human_batch_invalid', 'The sequence number must be an integer from 1.' );
		}
		if ( array_key_exists( 'projection_mismatch', $data ) && ( ! is_int( $data['projection_mismatch'] ) || $data['projection_mismatch'] < 0 ) ) {
			return $this->error( 'written_by_human_batch_invalid', 'The projection mismatch count must be a non-negative integer.' );
		}
		if ( ! is_array( $data['samples'] ?? null ) || ! array_is_list( $data['samples'] ) || array() === $data['samples'] ) {
			return $this->error( 'written_by_human_batch_invalid', 'The batch needs a non-empty list of samples.' );
		}

		$samples = array();
		foreach ( $data['samples'] as $sample ) {
			$decoded = $this->decode_sample( $sample );
			if ( is_string( $decoded ) ) {
				return $this->error( 'written_by_human_batch_invalid', $decoded );
			}
			$samples[] = $decoded;
		}

		return array(
			'seq'     => $data['seq'],
			'samples' => $samples,
		);
	}

	/**
	 * Encodes the server's batch 0: the start units of a session with their origins.
	 *
	 * @param list<array<mixed>> $units Start units with runs.
	 * @return string JSON bytes.
	 * @phpstan-param list<StartUnit> $units
	 * @throws \JsonException When the units cannot be encoded, which valid UTF-8 rules out.
	 */
	public function encode_start( array $units ): string {
		return (string) wp_json_encode(
			array(
				'seq'   => 0,
				'start' => array( 'units' => $units ),
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		);
	}

	/**
	 * Decodes a session's batch 0.
	 *
	 * @param string $bytes Stored bytes.
	 * @return list<array<mixed>>|\WP_Error The start units, or why they cannot be read.
	 * @phpstan-return list<StartUnit>|\WP_Error
	 */
	public function decode_start( string $bytes ): array|\WP_Error {
		$data  = $this->decode_json( $bytes );
		$units = is_array( $data ) && 0 === ( $data['seq'] ?? null ) && is_array( $data['start'] ?? null ) ? ( $data['start']['units'] ?? null ) : null;
		$units = $this->decode_units( $units );

		return is_string( $units ) ? $this->error( 'written_by_human_start_invalid', $units ) : $units;
	}

	/**
	 * Encodes a checkpoint for storage.
	 *
	 * @param array<mixed> $data Checkpoint data.
	 * @return string JSON bytes.
	 * @phpstan-param CheckpointData $data
	 * @throws \JsonException When the data cannot be encoded, which valid UTF-8 rules out.
	 */
	public function encode_checkpoint( array $data ): string {
		return (string) wp_json_encode( array( 'v' => 1 ) + $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
	}

	/**
	 * Decodes a stored checkpoint.
	 *
	 * @param string $bytes Stored bytes.
	 * @return array<mixed>|\WP_Error The checkpoint data, or why it cannot be read.
	 * @phpstan-return CheckpointData|\WP_Error
	 */
	public function decode_checkpoint( string $bytes ): array|\WP_Error {
		$data = $this->decode_json( $bytes );
		if ( ! is_array( $data ) || 1 !== ( $data['v'] ?? null ) ) {
			return $this->error( 'written_by_human_checkpoint_invalid', 'The checkpoint is not a version 1 checkpoint.' );
		}
		$numbers = array();
		foreach ( array( 'seq', 'moved', 'typed_events', 'typed_claimed', 'typed_in_state', 'typed_removed', 'active_ms', 'last_ms' ) as $key ) {
			$value = $data[ $key ] ?? null;
			if ( ! is_int( $value ) || $value < 0 ) {
				return $this->error( 'written_by_human_checkpoint_invalid', 'A checkpoint count is missing or negative.' );
			}
			$numbers[ $key ] = $value;
		}
		$units = $this->decode_units( $data['units'] ?? null );
		if ( is_string( $units ) ) {
			return $this->error( 'written_by_human_checkpoint_invalid', $units );
		}

		return array(
			'seq'            => $numbers['seq'],
			'units'          => $units,
			'moved'          => $numbers['moved'],
			'typed_events'   => $numbers['typed_events'],
			'typed_claimed'  => $numbers['typed_claimed'],
			'typed_in_state' => $numbers['typed_in_state'],
			'typed_removed'  => $numbers['typed_removed'],
			'active_ms'      => $numbers['active_ms'],
			'last_ms'        => $numbers['last_ms'],
		);
	}

	/**
	 * Decodes units with origin runs, as batch 0 and checkpoints store them.
	 *
	 * @param mixed $units Raw units.
	 * @return list<array<mixed>>|string The units, or why they were refused.
	 * @phpstan-return list<StartUnit>|string
	 */
	private function decode_units( mixed $units ): array|string {
		if ( ! is_array( $units ) || ! array_is_list( $units ) ) {
			return 'No list of units.';
		}

		$decoded = array();
		foreach ( $units as $unit ) {
			if ( ! is_array( $unit ) || ! $this->is_id( $unit['id'] ?? null ) || ! is_string( $unit['text'] ?? null ) || ! is_bool( $unit['excluded'] ?? null ) ) {
				return 'A unit is malformed.';
			}
			$runs = $this->decode_runs( $unit['runs'] ?? null, $unit['text'] );
			if ( is_string( $runs ) ) {
				return $runs;
			}
			$decoded[] = array(
				'id'       => $unit['id'],
				'text'     => $unit['text'],
				'excluded' => $unit['excluded'],
				'runs'     => $runs,
			);
		}

		return $decoded;
	}

	/**
	 * Decodes JSON into arrays; invalid JSON, invalid UTF-8 and lone surrogates give null.
	 *
	 * @param string $bytes JSON text.
	 * @return array<mixed>|null
	 */
	private function decode_json( string $bytes ): ?array {
		try {
			$data = json_decode( $bytes, true, 32, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			return null;
		}

		return is_array( $data ) && ! array_is_list( $data ) ? $data : null;
	}

	/**
	 * Decodes one sample.
	 *
	 * @param mixed $sample Raw sample.
	 * @return array<mixed>|string The sample, or why it was refused.
	 * @phpstan-return Sample|string
	 */
	private function decode_sample( mixed $sample ): array|string {
		if ( ! is_array( $sample ) || array() !== array_diff( array_keys( $sample ), array( 't', 'ops', 'ev' ) ) ) {
			return 'A sample must be an object with t, ops and ev.';
		}
		if ( ! is_int( $sample['t'] ?? null ) || $sample['t'] < 0 ) {
			return 'A sample time must be a non-negative integer.';
		}
		if ( ! is_array( $sample['ops'] ?? null ) || ! array_is_list( $sample['ops'] ) ) {
			return 'A sample needs a list of ops.';
		}

		$ev = $sample['ev'] ?? null;
		if ( ! is_array( $ev ) || array() !== array_diff( array_keys( $ev ), self::EVENT_COUNTS ) ) {
			return 'A sample needs event counts with known names only.';
		}
		$counts = array();
		foreach ( self::EVENT_COUNTS as $name ) {
			$value = $ev[ $name ] ?? 0;
			if ( ! is_int( $value ) || $value < 0 ) {
				return 'Event counts must be non-negative integers.';
			}
			$counts[ $name ] = $value;
		}

		$ops = array();
		foreach ( $sample['ops'] as $op ) {
			$decoded = $this->decode_op( $op );
			if ( is_string( $decoded ) ) {
				return $decoded;
			}
			$ops[] = $decoded;
		}

		return array(
			't'   => $sample['t'],
			'ops' => $ops,
			'ev'  => $counts,
		);
	}

	/**
	 * Decodes one op into the full op shape.
	 *
	 * @param mixed $op Raw op.
	 * @return array<mixed>|string The op, or why it was refused.
	 * @phpstan-return Op|string
	 */
	private function decode_op( mixed $op ): array|string {
		if ( ! is_array( $op ) || ! is_string( $op['op'] ?? null ) ) {
			return 'An op must be an object with a type.';
		}

		$fields = array(
			'rename'  => array( 'op', 'from', 'to' ),
			'remove'  => array( 'op', 'id' ),
			'exclude' => array( 'op', 'id', 'excluded' ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- An op type of the batch format, not a query argument.
			'edit'    => array( 'op', 'id', 'at', 'del', 'ins', 'runs', 'moved' ),
			'insert'  => array( 'op', 'id', 'after', 'text', 'excluded', 'runs', 'moved' ),
			'move'    => array( 'op', 'id', 'after' ),
		);
		$type   = $op['op'];
		if ( ! isset( $fields[ $type ] ) ) {
			return 'Unknown op type.';
		}
		if ( array() !== array_diff( array_keys( $op ), $fields[ $type ] ) ) {
			return 'An op has unknown fields.';
		}

		$decoded = array(
			'op'       => $type,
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
		);

		if ( 'rename' === $type ) {
			if ( ! $this->is_id( $op['from'] ?? null ) || ! $this->is_id( $op['to'] ?? null ) ) {
				return 'A rename needs two unit ids.';
			}
			$decoded['from'] = $op['from'];
			$decoded['to']   = $op['to'];
			return $decoded;
		}

		if ( ! $this->is_id( $op['id'] ?? null ) ) {
			return 'An op needs a unit id.';
		}
		$decoded['id'] = $op['id'];

		if ( in_array( $type, array( 'exclude', 'insert' ), true ) ) {
			if ( ! is_bool( $op['excluded'] ?? null ) ) {
				return 'The excluded flag must be a boolean.';
			}
			$decoded['excluded'] = $op['excluded'];
		}

		if ( in_array( $type, array( 'insert', 'move' ), true ) ) {
			if ( ! array_key_exists( 'after', $op ) || ( null !== $op['after'] && ! $this->is_id( $op['after'] ) ) ) {
				return 'The anchor must be a unit id or null.';
			}
			$decoded['after'] = $op['after'];
		}

		if ( 'edit' === $type ) {
			if ( ! is_int( $op['at'] ?? null ) || ! is_int( $op['del'] ?? null ) || $op['at'] < 0 || $op['del'] < 0 ) {
				return 'An edit needs a non-negative position and length.';
			}
			if ( ! is_string( $op['ins'] ?? null ) ) {
				return 'An edit needs the inserted text.';
			}
			$decoded['at']  = $op['at'];
			$decoded['del'] = $op['del'];
			$decoded['ins'] = $op['ins'];
		}

		if ( 'insert' === $type ) {
			if ( ! is_string( $op['text'] ?? null ) ) {
				return 'An insert needs its text.';
			}
			$decoded['text'] = $op['text'];
		}

		if ( in_array( $type, array( 'edit', 'insert' ), true ) ) {
			if ( array_key_exists( 'moved', $op ) && true !== $op['moved'] ) {
				return 'The moved flag is either true or absent.';
			}
			$runs = $this->decode_runs( $op['runs'] ?? null, 'edit' === $type ? $decoded['ins'] : $decoded['text'] );
			if ( is_string( $runs ) ) {
				return $runs;
			}
			$decoded['runs']  = $runs;
			$decoded['moved'] = true === ( $op['moved'] ?? false );
		}

		return $decoded;
	}

	/**
	 * Decodes origin runs that must cover a text exactly.
	 *
	 * @param mixed  $runs Raw runs.
	 * @param string $text Text the runs describe.
	 * @return list<array{0: int, 1: string}>|string The runs, or why they were refused.
	 */
	private function decode_runs( mixed $runs, string $text ): array|string {
		if ( ! is_array( $runs ) || ! array_is_list( $runs ) ) {
			return 'Origin runs must be a list.';
		}

		$decoded = array();
		$total   = 0;
		foreach ( $runs as $run ) {
			if ( ! is_array( $run ) || 2 !== count( $run ) || ! is_int( $run[0] ?? null ) || $run[0] < 1 || ! in_array( $run[1] ?? null, Replay::ORIGINS, true ) ) {
				return 'An origin run must be a positive length and a known origin.';
			}
			$decoded[] = array( $run[0], (string) $run[1] );
			$total    += $run[0];
		}
		if ( mb_strlen( $text, 'UTF-8' ) !== $total ) {
			return 'Origin runs must cover the text exactly.';
		}

		return $decoded;
	}

	/**
	 * Tells whether a value is a usable unit id.
	 *
	 * @param mixed $value Value.
	 * @phpstan-assert-if-true non-empty-string $value
	 */
	private function is_id( mixed $value ): bool {
		return is_string( $value ) && '' !== $value && strlen( $value ) <= self::MAX_ID_LENGTH;
	}

	/**
	 * Builds a refusal.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message (English, for logs and developers).
	 * @param int    $status  HTTP status.
	 */
	private function error( string $code, string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
