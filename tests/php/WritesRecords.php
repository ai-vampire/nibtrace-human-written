<?php
/**
 * Records written the way the editor writes them, for the tests that need a record to exist.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Projection\Projector;
use WrittenByHuman\Recording\Deletions;
use WrittenByHuman\Recording\Payload;
use WrittenByHuman\Recording\Replay;
use WrittenByHuman\Recording\Sessions;
use WrittenByHuman\Recording\Store;

/**
 * Starts sessions and types paragraphs into them through the session service.
 */
trait WritesRecords {

	/**
	 * Serialised paragraph block.
	 *
	 * @param string $text Text.
	 */
	protected function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>" . esc_html( $text ) . "</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * Starts a session on a post from content the editor loaded.
	 *
	 * @param int    $post_id Post.
	 * @param int    $user_id Writer.
	 * @param string $content Start content.
	 * @param int    $now_ms  Server time in milliseconds.
	 * @return array<mixed> The session row.
	 * @phpstan-return array{id: int, post_id: int, user_id: int, started_at: string, ended_at: string|null, start_hash: string}
	 */
	protected function start_session( int $post_id, int $user_id, string $content, int $now_ms ): array {
		$started = $this->sessions()->start( $post_id, $user_id, $content, 1, $now_ms );
		$this->assertIsArray( $started );
		$session = $this->store()->session( $started['session'] );
		$this->assertNotNull( $session );

		return $session;
	}

	/**
	 * Types a new paragraph after the first unit of the start content, as batch 1.
	 *
	 * @param array<mixed> $session Session row.
	 * @param string       $text    Typed text.
	 * @param int          $now_ms  Server time in milliseconds.
	 * @phpstan-param array{id: int, post_id: int, user_id: int, started_at: string, ended_at: string|null, start_hash: string} $session
	 */
	protected function type_paragraph( array $session, string $text, int $now_ms ): void {
		$batch = (string) wp_json_encode(
			array(
				'seq'     => 1,
				'samples' => array(
					array(
						't'   => $now_ms,
						'ops' => array(
							array(
								'op'       => 'insert',
								'id'       => 'c1#0',
								'after'    => '0#0',
								'text'     => $text,
								'excluded' => false,
								'runs'     => array( array( mb_strlen( $text ), 'typed' ) ),
							),
						),
						'ev'  => array(
							'typedEvents' => 1,
							'typedChars'  => mb_strlen( (string) preg_replace( '/\s/u', '', $text ) ),
						),
					),
				),
			)
		);
		$this->assertIsArray( $this->sessions()->append( $session, $batch, $now_ms ) );
	}

	/**
	 * Session service.
	 */
	protected function sessions(): Sessions {
		return new Sessions( $this->store(), new Projector(), new Replay(), new Payload() );
	}

	/**
	 * Deletion service.
	 */
	protected function deletions(): Deletions {
		return new Deletions( $this->store() );
	}

	/**
	 * Database access.
	 */
	protected function store(): Store {
		return new Store( $this->db(), $this->schema() );
	}
}
