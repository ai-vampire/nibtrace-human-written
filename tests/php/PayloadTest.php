<?php
/**
 * Tests for the structural checks of batch payloads.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Recording\Payload;

/**
 * @covers \WrittenByHuman\Recording\Payload
 */
final class PayloadTest extends TestCase {

	public function test_a_well_formed_batch_decodes_with_every_op_key(): void {
		$batch = ( new Payload() )->decode_batch( (string) wp_json_encode( $this->batch() ) );

		$this->assertIsArray( $batch );
		$this->assertSame( 1, $batch['seq'] );
		$op = $batch['samples'][0]['ops'][0];
		$this->assertSame( 'edit', $op['op'] );
		$this->assertSame( array( array( 5, 'typed' ) ), $op['runs'] );
		$this->assertFalse( $op['moved'] );
		$this->assertSame( 5, $batch['samples'][0]['ev']['typedChars'] );
		$this->assertSame( 0, $batch['samples'][0]['ev']['pasteEvents'], 'Missing counts read as zero.' );
	}

	/**
	 * Malformed batches and the reason each is refused.
	 *
	 * @return array<string, array{string}>
	 */
	public static function malformed(): array {
		$batch = static function ( callable $change ): string {
			$data = array(
				'seq'     => 1,
				'samples' => array(
					array(
						't'   => 1763200000000,
						'ops' => array(
							array(
								'op'   => 'edit',
								'id'   => 'c1#0',
								'at'   => 0,
								'del'  => 0,
								'ins'  => 'Hello',
								'runs' => array( array( 5, 'typed' ) ),
							),
						),
						'ev'  => array( 'typedEvents' => 5 ),
					),
				),
			);
			return (string) wp_json_encode( $change( $data ) );
		};

		return array(
			'not JSON'                        => array( '{"seq": 1,' ),
			'a list instead of an object'     => array( '[1, 2]' ),
			'invalid UTF-8'                   => array( "{\"seq\": 1, \"samples\": [], \"x\": \"\xC3\"}" ),
			'a lone surrogate'                => array( '{"seq": 1, "samples": [{"t": 1, "ops": [{"op": "edit", "id": "a#0", "at": 0, "del": 0, "ins": "\ud800", "runs": [[1, "typed"]]}], "ev": {}}]}' ),
			'an unknown top-level field'      => array( $batch( static fn( array $d ): array => $d + array( 'hash' => 'x' ) ) ),
			'sequence number zero'            => array( $batch( static fn( array $d ): array => array_merge( $d, array( 'seq' => 0 ) ) ) ),
			'no samples'                      => array( $batch( static fn( array $d ): array => array_merge( $d, array( 'samples' => array() ) ) ) ),
			'a fractional time'               => array( str_replace( '1763200000000', '1.5', $batch( static fn( array $d ): array => $d ) ) ),
			'an unknown event count'          => array( $batch( static fn( array $d ): array => array_replace_recursive( $d, array( 'samples' => array( array( 'ev' => array( 'keyTimes' => 3 ) ) ) ) ) ) ),
			'a negative event count'          => array( $batch( static fn( array $d ): array => array_replace_recursive( $d, array( 'samples' => array( array( 'ev' => array( 'typedEvents' => -1 ) ) ) ) ) ) ),
			'an unknown op type'              => array( $batch( static fn( array $d ): array => array_replace_recursive( $d, array( 'samples' => array( array( 'ops' => array( array( 'op' => 'paste' ) ) ) ) ) ) ) ),
			'an unknown op field'             => array( $batch( static fn( array $d ): array => array_replace_recursive( $d, array( 'samples' => array( array( 'ops' => array( array( 'source' => 'clipboard' ) ) ) ) ) ) ) ),
			'runs that do not cover the text' => array( $batch( static fn( array $d ): array => array_replace_recursive( $d, array( 'samples' => array( array( 'ops' => array( array( 'runs' => array( array( 4, 'typed' ) ) ) ) ) ) ) ) ) ),
			'an unknown origin'               => array( $batch( static fn( array $d ): array => array_replace_recursive( $d, array( 'samples' => array( array( 'ops' => array( array( 'runs' => array( array( 5, 'human' ) ) ) ) ) ) ) ) ) ),
			'a moved flag set to false'       => array( $batch( static fn( array $d ): array => array_replace_recursive( $d, array( 'samples' => array( array( 'ops' => array( array( 'moved' => false ) ) ) ) ) ) ) ),
			'an empty unit id'                => array( $batch( static fn( array $d ): array => array_replace_recursive( $d, array( 'samples' => array( array( 'ops' => array( array( 'id' => '' ) ) ) ) ) ) ) ),
			'a negative position'             => array( $batch( static fn( array $d ): array => array_replace_recursive( $d, array( 'samples' => array( array( 'ops' => array( array( 'at' => -1 ) ) ) ) ) ) ) ),
		);
	}

	/**
	 * @dataProvider malformed
	 *
	 * @param string $bytes Request body.
	 */
	public function test_a_malformed_batch_is_refused( string $bytes ): void {
		$result = ( new Payload() )->decode_batch( $bytes );

		$this->assertWPError( $result );
		$this->assertSame( 'written_by_human_batch_invalid', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] ?? null );
	}

	public function test_a_batch_over_64_kb_is_refused_before_decoding(): void {
		$result = ( new Payload() )->decode_batch( str_repeat( ' ', Payload::MAX_BATCH_BYTES + 1 ) );

		$this->assertWPError( $result );
		$this->assertSame( 'written_by_human_batch_too_large', $result->get_error_code() );
		$this->assertSame( 413, $result->get_error_data()['status'] ?? null );
	}

	public function test_the_start_payload_round_trips(): void {
		$payload = new Payload();
		$units   = array(
			array(
				'id'       => '0#0',
				'text'     => "Caf\u{00E9} \u{1F600}",
				'excluded' => false,
				'runs'     => array( array( 4, 'typed' ), array( 2, 'unrecorded' ) ),
			),
		);

		$bytes = $payload->encode_start( $units );

		$this->assertStringContainsString( "Caf\u{00E9}", $bytes, 'Batch 0 keeps text as UTF-8, not escapes.' );
		$this->assertSame( $units, $payload->decode_start( $bytes ) );
		$this->assertWPError( $payload->decode_start( '{"seq": 1, "samples": []}' ) );
	}

	/**
	 * A well-formed batch.
	 *
	 * @return array<string, mixed>
	 */
	private function batch(): array {
		return array(
			'seq'     => 1,
			'samples' => array(
				array(
					't'   => 1763200000000,
					'ops' => array(
						array(
							'op'   => 'edit',
							'id'   => 'c1#0',
							'at'   => 0,
							'del'  => 0,
							'ins'  => 'Hello',
							'runs' => array( array( 5, 'typed' ) ),
						),
					),
					'ev'  => array(
						'typedEvents' => 5,
						'typedChars'  => 5,
					),
				),
			),
		);
	}
}
