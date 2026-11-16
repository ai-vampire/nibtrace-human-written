<?php
/**
 * WP-CLI command that exports a user's writing record in full.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Privacy;

use WrittenByHuman\Recording\Store;
use WrittenByHuman\Recording\StoreError;
use WrittenByHuman\Settings\Preferences;

defined( 'ABSPATH' ) || exit;

/**
 * Exports a user's writing record on the current site in full, as JSON lines: the part of a
 * personal data request that is too large for WordPress's export (decision W17).
 */
final class ExportCommand {

	/**
	 * Sessions read per query.
	 */
	private const SESSIONS_PER_QUERY = 100;

	/**
	 * Constructor.
	 *
	 * @param Store       $store       Database access of the records.
	 * @param Preferences $preferences Per-user preferences.
	 */
	public function __construct(
		private readonly Store $store,
		private readonly Preferences $preferences
	) {
	}

	/**
	 * Writes a user's writing record on this site to standard output, one JSON object per
	 * line: the export itself, the user's preferences, then each session followed by its
	 * changes in order. A session's starting text is the post's content when the session
	 * started, which may hold other people's writing, so it is not included; its changes are
	 * batches 1 and up, each with the exact data the editor sent.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : The user's ID, login or email address.
	 *
	 * ## EXAMPLES
	 *
	 *     wp written-by-human export 42 > writing-record.jsonl
	 *     wp written-by-human export jane@example.com --url=example.com/blog > writing-record.jsonl
	 *
	 * @param array $args Positional arguments: the user.
	 * @phpstan-param list<string> $args
	 */
	public function __invoke( array $args ): void {
		$user = self::user( $args[0] ?? '' );
		if ( null === $user ) {
			\WP_CLI::error( 'No such user.' );
		}

		try {
			foreach ( $this->records( $user ) as $record ) {
				\WP_CLI::line( (string) wp_json_encode( $record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			}
		} catch ( StoreError $error ) {
			\WP_CLI::error( 'The export stopped: ' . $error->getMessage() );
		}
	}

	/**
	 * The lines of a user's export, one at a time, so that a large record is never held at once.
	 *
	 * @param \WP_User $user User.
	 * @return \Generator<int, array<string, mixed>>
	 * @throws StoreError When a stored change cannot be read.
	 */
	public function records( \WP_User $user ): \Generator {
		yield array(
			'type'         => 'export',
			'site'         => home_url(),
			'user'         => $user->ID,
			'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
		if ( $this->preferences->has_stored( $user->ID ) ) {
			yield array( 'type' => 'preferences' ) + $this->preferences->get( $user->ID );
		}

		$offset = 0;
		do {
			$sessions = $this->store->sessions_of_user( $user->ID, self::SESSIONS_PER_QUERY, $offset );
			foreach ( $sessions as $session ) {
				yield array(
					'type'           => 'session',
					'session'        => $session['id'],
					'post'           => $session['post_id'],
					'started_at'     => self::iso( $session['started_at'] ),
					'ended_at'       => null === $session['ended_at'] ? null : self::iso( $session['ended_at'] ),
					'active_ms'      => $session['active_ms'],
					'notice_version' => $session['notice_version'],
				);
				foreach ( $this->store->batches_after( $session['id'], 0 ) as $batch ) {
					yield array(
						'type'        => 'change',
						'session'     => $session['id'],
						'seq'         => $batch['seq'],
						'received_at' => gmdate( 'Y-m-d\TH:i:s\Z', intdiv( $batch['received_ms'], 1000 ) ),
						'data'        => json_decode( $batch['payload'] ),
					);
				}
			}
			$listed  = count( $sessions );
			$offset += $listed;
		} while ( self::SESSIONS_PER_QUERY === $listed );
	}

	/**
	 * Finds a user by ID, email address or login.
	 *
	 * @param string $name What the command was given.
	 */
	private static function user( string $name ): ?\WP_User {
		if ( ctype_digit( $name ) ) {
			$user = get_user_by( 'id', (int) $name );
		} elseif ( is_email( $name ) ) {
			$user = get_user_by( 'email', $name );
		} else {
			$user = get_user_by( 'login', $name );
		}

		return $user instanceof \WP_User ? $user : null;
	}

	/**
	 * A database time in ISO 8601, UTC.
	 *
	 * @param string $time UTC time, "Y-m-d H:i:s".
	 */
	private static function iso( string $time ): string {
		return str_replace( ' ', 'T', $time ) . 'Z';
	}
}
