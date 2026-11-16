<?php
/**
 * WP-CLI commands for the writing records.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Evidence;

use WrittenByHuman\Recording\Sessions;
use WrittenByHuman\Recording\Store;
use WrittenByHuman\Recording\StoreError;

defined( 'ABSPATH' ) || exit;

/**
 * Checks and rebuilds the writing records of Written by Human.
 */
final class Commands {

	/**
	 * Constructor.
	 *
	 * @param Store    $store    Database access.
	 * @param Sessions $sessions Sessions.
	 * @param Facts    $facts    Facts of saved content.
	 */
	public function __construct(
		private readonly Store $store,
		private readonly Sessions $sessions,
		private readonly Facts $facts
	) {
	}

	/**
	 * Checks every session: its chain of hashes, and whether its checkpoint equals a replay
	 * of its batches. A chain rebuilt as a whole by someone who controls the database is not
	 * detected. The results of closed sessions are stored like the background checks' results;
	 * open sessions are checked but not stored, because they still change.
	 *
	 * ## OPTIONS
	 *
	 * [--post=<id>]
	 * : Only the sessions of this post.
	 *
	 * ## EXAMPLES
	 *
	 *     wp written-by-human verify
	 *     wp written-by-human verify --post=42
	 *
	 * @param array                      $args       Positional arguments (none).
	 * @param array<string, string|bool> $assoc_args Named arguments.
	 * @phpstan-param list<string> $args
	 */
	public function verify( array $args, array $assoc_args ): void {
		$rows       = array();
		$broken     = 0;
		$checked_at = gmdate( 'Y-m-d H:i:s' );
		foreach ( $this->posts( $assoc_args ) as $post_id ) {
			foreach ( $this->store->sessions_of_post( $post_id ) as $session ) {
				$problems = $this->sessions->verify( $session );
				if ( null !== $session['ended_at'] ) {
					try {
						$this->store->record_check( $session['id'], $checked_at, array() === $problems );
					} catch ( StoreError $error ) {
						\WP_CLI::warning( sprintf( 'Post %1$d, session %2$d: the result could not be stored: %3$s', $post_id, $session['id'], $error->getMessage() ) );
					}
				}
				$broken += array() === $problems ? 0 : 1;
				$rows[]  = array(
					'post'    => $post_id,
					'session' => $session['id'],
					'result'  => array() === $problems ? 'ok' : implode( '; ', $problems ),
				);
			}
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'post', 'session', 'result' ) );
		if ( $broken > 0 ) {
			\WP_CLI::error( sprintf( '%1$d of %2$d sessions have problems.', $broken, count( $rows ) ) );
		}
		\WP_CLI::success( sprintf( 'All %d sessions are sound.', count( $rows ) ) );
	}

	/**
	 * Replays every session from its batches, stores its checkpoint again, and computes the
	 * facts of the posts again.
	 *
	 * ## OPTIONS
	 *
	 * [--post=<id>]
	 * : Only this post.
	 *
	 * ## EXAMPLES
	 *
	 *     wp written-by-human rebuild --post=42
	 *
	 * @param array                      $args       Positional arguments (none).
	 * @param array<string, string|bool> $assoc_args Named arguments.
	 * @phpstan-param list<string> $args
	 */
	public function rebuild( array $args, array $assoc_args ): void {
		$sessions = 0;
		$stopped  = 0;
		foreach ( $this->posts( $assoc_args ) as $post_id ) {
			foreach ( $this->store->sessions_of_post( $post_id ) as $session ) {
				try {
					$problem = $this->sessions->rebuild( $session );
				} catch ( StoreError $error ) {
					$problem = $error->getMessage();
				}
				++$sessions;
				if ( null !== $problem ) {
					++$stopped;
					\WP_CLI::warning( sprintf( 'Post %1$d, session %2$d: %3$s', $post_id, $session['id'], $problem ) );
				}
			}
			$post = get_post( $post_id );
			if ( $post instanceof \WP_Post ) {
				delete_post_meta( $post_id, Facts::META_KEY );
				$this->facts->of_post( $post );
			}
		}

		if ( $stopped > 0 ) {
			\WP_CLI::error( sprintf( '%1$d of %2$d sessions could not be replayed to their end; their checkpoints stop at the last batch that fits.', $stopped, $sessions ) );
		}
		\WP_CLI::success( sprintf( 'Rebuilt %d sessions.', $sessions ) );
	}

	/**
	 * The posts a command covers.
	 *
	 * @param array<string, string|bool> $assoc_args Named arguments; a flag given without a
	 *                                               value arrives as true.
	 * @return list<int>
	 */
	private function posts( array $assoc_args ): array {
		if ( ! array_key_exists( 'post', $assoc_args ) ) {
			return $this->store->posts_with_sessions();
		}
		$value = $assoc_args['post'];
		if ( ! is_string( $value ) || ! ctype_digit( $value ) || (int) $value < 1 ) {
			\WP_CLI::error( 'The --post value must be a post ID, for example --post=42.' );
		}

		return array( (int) $value );
	}
}
