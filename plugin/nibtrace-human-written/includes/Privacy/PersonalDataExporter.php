<?php
/**
 * The writing record in WordPress's personal data export.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Privacy;

use Nibtrace\Recording\Store;
use Nibtrace\Settings\Preferences;

defined( 'ABSPATH' ) || exit;

/**
 * Exports a user's recording preferences, the notices they accepted, and a summary of each of
 * their writing sessions on the current site (PLAN.md section 4, decision W17).
 *
 * The change logs are left out: WordPress collects every page of an export in one database
 * value, and a change log grows by about 1.5 MB per hour of writing, so an export holding
 * them would fail without a word for a prolific author. The site's administrator exports a
 * change log in full with `wp nibtrace export`; the export says so.
 *
 * Values are HTML-escaped: WordPress shows each value as HTML filtered through wp_kses(),
 * which would drop text such as "<200" from a post title.
 *
 * @phpstan-type ExportItem array{group_id: string, group_label: string, group_description: string, item_id: string, data: list<array{name: string, value: string}>}
 */
final class PersonalDataExporter {

	/**
	 * Key of the exporter among WordPress's exporters.
	 */
	public const ID = 'nibtrace';

	/**
	 * Sessions exported per page.
	 */
	public const SESSIONS_PER_PAGE = 100;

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
	 * Adds the exporter to WordPress's list.
	 *
	 * @param mixed $exporters Registered exporters.
	 * @return array<mixed>
	 */
	public function register( mixed $exporters ): array {
		$exporters             = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Nibtrace writing record', 'nibtrace-human-written' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Exports one page: the preferences on the first page, then the sessions in pages.
	 *
	 * @param mixed $email_address Email address of the user.
	 * @param mixed $page          Page, from 1.
	 * @return array{data: list<array<mixed>>, done: bool}
	 * @phpstan-return array{data: list<ExportItem>, done: bool}
	 */
	public function export( mixed $email_address, mixed $page = 1 ): array {
		$user = is_string( $email_address ) ? get_user_by( 'email', $email_address ) : false;
		if ( ! $user instanceof \WP_User ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$page  = is_numeric( $page ) ? max( 1, (int) $page ) : 1;
		$items = array();
		if ( 1 === $page && $this->preferences->has_stored( $user->ID ) ) {
			$items[] = $this->preferences_item( $user->ID );
		}
		$sessions = $this->store->sessions_of_user( $user->ID, self::SESSIONS_PER_PAGE, ( $page - 1 ) * self::SESSIONS_PER_PAGE );
		foreach ( $sessions as $session ) {
			$items[] = $this->session_item( $session );
		}

		return array(
			'data' => $items,
			'done' => count( $sessions ) < self::SESSIONS_PER_PAGE,
		);
	}

	/**
	 * The preferences and the notices accepted.
	 *
	 * @param int $user_id User ID.
	 * @phpstan-return ExportItem
	 */
	private function preferences_item( int $user_id ): array {
		$preferences = $this->preferences->get( $user_id );
		$data        = array(
			$this->datum( __( 'Recording', 'nibtrace-human-written' ), $preferences['recording'] ? __( 'On', 'nibtrace-human-written' ) : __( 'Off', 'nibtrace-human-written' ) ),
			$this->datum( __( 'Recording notice', 'nibtrace-human-written' ), self::notice_text( $preferences['notices']['recording'] ) ),
			$this->datum( __( 'Rhythm summaries', 'nibtrace-human-written' ), $preferences['rhythm'] ? __( 'On', 'nibtrace-human-written' ) : __( 'Off', 'nibtrace-human-written' ) ),
			$this->datum( __( 'Rhythm notice', 'nibtrace-human-written' ), self::notice_text( $preferences['notices']['rhythm'] ) ),
		);

		return array(
			'group_id'          => 'nibtrace-preferences',
			'group_label'       => __( 'Writing record preferences', 'nibtrace-human-written' ),
			'group_description' => __( 'Whether your writing is recorded on this site, and the notices you accepted.', 'nibtrace-human-written' ),
			'item_id'           => 'nibtrace-preferences',
			'data'              => $data,
		);
	}

	/**
	 * The summary of one session.
	 *
	 * @param array{id: int, post_id: int, started_at: string, ended_at: string|null, active_ms: int, notice_version: int, changes: int} $session Session.
	 * @phpstan-return ExportItem
	 */
	private function session_item( array $session ): array {
		$post  = get_post( $session['post_id'] );
		$title = $post instanceof \WP_Post && '' !== $post->post_title ? $post->post_title : __( '(no title)', 'nibtrace-human-written' );

		return array(
			'group_id'          => 'nibtrace-sessions',
			'group_label'       => __( 'Writing sessions', 'nibtrace-human-written' ),
			'group_description' => __( 'Each session is a period of writing one post with recording on. The change log of these sessions, with the text added and removed and when, is too large for this export; the site\'s administrator can export it in full.', 'nibtrace-human-written' ),
			'item_id'           => 'nibtrace-session-' . $session['id'],
			'data'              => array(
				$this->datum(
					__( 'Post', 'nibtrace-human-written' ),
					/* translators: 1: post title, 2: post ID. */
					sprintf( __( '%1$s (post %2$d)', 'nibtrace-human-written' ), $title, $session['post_id'] )
				),
				$this->datum( __( 'Started', 'nibtrace-human-written' ), self::utc( $session['started_at'] ) ),
				$this->datum( __( 'Ended', 'nibtrace-human-written' ), null === $session['ended_at'] ? __( 'Still open', 'nibtrace-human-written' ) : self::utc( $session['ended_at'] ) ),
				$this->datum( __( 'Active writing time', 'nibtrace-human-written' ), self::duration( $session['active_ms'] ) ),
				$this->datum( __( 'Recorded changes', 'nibtrace-human-written' ), (string) $session['changes'] ),
				$this->datum( __( 'Recording notice version', 'nibtrace-human-written' ), (string) $session['notice_version'] ),
			),
		);
	}

	/**
	 * One name and value of an item; the value is escaped, the name WordPress escapes itself.
	 *
	 * @param string $name  Name.
	 * @param string $value Plain text.
	 * @return array{name: string, value: string}
	 */
	private function datum( string $name, string $value ): array {
		return array(
			'name'  => $name,
			'value' => esc_html( $value ),
		);
	}

	/**
	 * A notice's version and the time it was accepted.
	 *
	 * @param array{version: int, accepted_at: string}|null $notice Accepted notice, or null.
	 */
	private static function notice_text( ?array $notice ): string {
		if ( null === $notice ) {
			return __( 'Not accepted', 'nibtrace-human-written' );
		}

		/* translators: 1: notice version, 2: date and time, UTC. */
		return sprintf( __( 'Version %1$d, accepted %2$s', 'nibtrace-human-written' ), $notice['version'], $notice['accepted_at'] );
	}

	/**
	 * A database time as UTC text.
	 *
	 * @param string $time UTC time, "Y-m-d H:i:s".
	 */
	private static function utc( string $time ): string {
		/* translators: %s: date and time. */
		return sprintf( __( '%s UTC', 'nibtrace-human-written' ), $time );
	}

	/**
	 * A duration in hours, minutes and seconds.
	 *
	 * @param int $ms Milliseconds.
	 */
	private static function duration( int $ms ): string {
		$seconds = intdiv( $ms, 1000 );
		if ( $seconds >= HOUR_IN_SECONDS ) {
			/* translators: 1: hours, 2: minutes. */
			return sprintf( __( '%1$d h %2$d min', 'nibtrace-human-written' ), intdiv( $seconds, HOUR_IN_SECONDS ), intdiv( $seconds % HOUR_IN_SECONDS, MINUTE_IN_SECONDS ) );
		}
		if ( $seconds >= MINUTE_IN_SECONDS ) {
			/* translators: 1: minutes, 2: seconds. */
			return sprintf( __( '%1$d min %2$d s', 'nibtrace-human-written' ), intdiv( $seconds, MINUTE_IN_SECONDS ), $seconds % MINUTE_IN_SECONDS );
		}

		/* translators: %d: seconds. */
		return sprintf( __( '%d s', 'nibtrace-human-written' ), $seconds );
	}
}
