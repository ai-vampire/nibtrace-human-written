<?php
/**
 * Per-user, per-site preferences: recording, rhythm summaries and the notices accepted.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Stores each author's choices (decisions V1 and V3, PLAN.md section 4).
 *
 * Recording is off until the author accepts the current recording notice and turns it on.
 * Rhythm summaries need recording on and their own notice. When a notice changes, its version
 * goes up and the feature counts as off until the new version is accepted. Preferences are
 * user options, so on a network each site keeps its own.
 *
 * @phpstan-type Feature 'recording'|'rhythm'
 * @phpstan-type Notice array{version: int, accepted_at: string}
 * @phpstan-type PreferencesData array{recording: bool, rhythm: bool, notices: array{recording: Notice|null, rhythm: Notice|null}}
 * @phpstan-type PreferencesChange array{recording?: bool, rhythm?: bool, accept_recording_notice?: int, accept_rhythm_notice?: int}
 */
final class Preferences {

	/**
	 * User option holding the preferences.
	 */
	public const OPTION = 'nibtrace_preferences';

	/**
	 * Current version of the notice shown before recording is turned on. Version 2 adds that
	 * readers can see a summary of the record under the author's posts, which the author can hide
	 * on each post (decision W24); authors who accepted version 1 accept it once more.
	 */
	public const RECORDING_NOTICE = 2;

	/**
	 * The first version of the recording notice that tells authors readers may see a summary of
	 * the record; the reader badge shows only on posts whose writers accepted it or a later one,
	 * as the badge's settings choose (decision W28).
	 */
	public const RECORDING_NOTICE_WITH_BADGE = 2;

	/**
	 * Current version of the notice shown before rhythm summaries are turned on.
	 */
	public const RHYTHM_NOTICE = 1;

	/**
	 * Current notice version of each feature.
	 */
	private const NOTICE_VERSIONS = array(
		'recording' => self::RECORDING_NOTICE,
		'rhythm'    => self::RHYTHM_NOTICE,
	);

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db WordPress's database object, for the current site's prefix.
	 */
	public function __construct( private readonly \wpdb $db ) {
	}

	/**
	 * Returns the stored preferences of a user on the current site.
	 *
	 * @param int $user_id User ID.
	 * @return array Stored preferences.
	 * @phpstan-return PreferencesData
	 */
	public function get( int $user_id ): array {
		return $this->normalise( get_user_option( self::OPTION, $user_id ) );
	}

	/**
	 * Returns the preferences as they apply now: a feature whose notice is outdated is off.
	 *
	 * @param array $preferences Stored preferences.
	 * @phpstan-param PreferencesData $preferences
	 * @return array Effective preferences.
	 * @phpstan-return PreferencesData
	 */
	public function effective( array $preferences ): array {
		$recording = $preferences['recording'] && $this->has_current_notice( $preferences, 'recording' );

		$preferences['recording'] = $recording;
		$preferences['rhythm']    = $recording && $preferences['rhythm'] && $this->has_current_notice( $preferences, 'rhythm' );

		return $preferences;
	}

	/**
	 * Applies a change the user asked for and stores the result.
	 *
	 * Accepting a notice must name its current version. Turning recording off also turns
	 * rhythm summaries off.
	 *
	 * @param int   $user_id User ID.
	 * @param array $change  Requested change.
	 * @phpstan-param PreferencesChange $change
	 * @return array|\WP_Error The stored preferences, or why the change was refused.
	 * @phpstan-return PreferencesData|\WP_Error
	 */
	public function update( int $user_id, array $change ): array|\WP_Error {
		$stored      = $this->get( $user_id );
		$preferences = $stored;
		$accepted_at = gmdate( 'Y-m-d\TH:i:s\Z' );

		foreach ( self::NOTICE_VERSIONS as $feature => $current_version ) {
			$key = 'accept_' . $feature . '_notice';
			if ( ! isset( $change[ $key ] ) ) {
				continue;
			}
			if ( $current_version !== $change[ $key ] ) {
				return new \WP_Error(
					'nibtrace_notice_outdated',
					__( 'The notice you accepted has been updated. Read the current notice and accept it again.', 'nibtrace-human-written' ),
					array(
						'status'          => 409,
						'current_version' => $current_version,
					)
				);
			}
			$preferences['notices'][ $feature ] = array(
				'version'     => $current_version,
				'accepted_at' => $accepted_at,
			);
		}

		if ( isset( $change['recording'] ) ) {
			if ( $change['recording'] && ! $this->has_current_notice( $preferences, 'recording' ) ) {
				return $this->notice_required( 'recording' );
			}
			$preferences['recording'] = $change['recording'];
			if ( ! $change['recording'] ) {
				$preferences['rhythm'] = false;
			}
		}

		if ( isset( $change['rhythm'] ) ) {
			if ( $change['rhythm'] ) {
				if ( ! $this->effective( $preferences )['recording'] ) {
					return new \WP_Error(
						'nibtrace_recording_required',
						__( 'Turn recording on before turning on rhythm summaries.', 'nibtrace-human-written' ),
						array( 'status' => 400 )
					);
				}
				if ( ! $this->has_current_notice( $preferences, 'rhythm' ) ) {
					return $this->notice_required( 'rhythm' );
				}
			}
			$preferences['rhythm'] = $change['rhythm'];
		}

		if ( $preferences !== $stored && false === update_user_option( $user_id, self::OPTION, $preferences ) ) {
			return new \WP_Error(
				'nibtrace_preferences_not_saved',
				__( 'Your preferences could not be saved. Please try again.', 'nibtrace-human-written' ),
				array( 'status' => 500 )
			);
		}

		return $preferences;
	}

	/**
	 * The version of a feature's notice a user accepted on the current site, or 0 when none.
	 *
	 * @param int    $user_id User ID.
	 * @param string $feature Feature.
	 * @phpstan-param Feature $feature
	 */
	public function accepted_notice_version( int $user_id, string $feature ): int {
		$notice = $this->get( $user_id )['notices'][ $feature ];

		return null === $notice ? 0 : $notice['version'];
	}

	/**
	 * Tells whether a user has stored preferences on the current site.
	 *
	 * @param int $user_id User ID.
	 */
	public function has_stored( int $user_id ): bool {
		return false !== get_user_option( self::OPTION, $user_id );
	}

	/**
	 * Deletes a user's preferences and notice acceptances on the current site, which turns
	 * recording off for them there.
	 *
	 * @param int $user_id User ID.
	 * @return bool Whether there were preferences to delete.
	 */
	public function delete( int $user_id ): bool {
		return delete_user_option( $user_id, self::OPTION );
	}

	/**
	 * Deletes every user's preferences on the current site.
	 */
	public function delete_all_on_current_site(): void {
		delete_metadata( 'user', 0, $this->db->get_blog_prefix() . self::OPTION, '', true );
	}

	/**
	 * Tells whether the current version of a feature's notice was accepted.
	 *
	 * @param array  $preferences Preferences.
	 * @param string $feature     Feature.
	 * @phpstan-param PreferencesData $preferences
	 * @phpstan-param Feature $feature
	 */
	private function has_current_notice( array $preferences, string $feature ): bool {
		$notice = $preferences['notices'][ $feature ];

		return null !== $notice && self::NOTICE_VERSIONS[ $feature ] === $notice['version'];
	}

	/**
	 * Returns the error for turning a feature on without accepting its current notice.
	 *
	 * @param string $feature Feature.
	 * @phpstan-param Feature $feature
	 */
	private function notice_required( string $feature ): \WP_Error {
		return new \WP_Error(
			'nibtrace_notice_required',
			'recording' === $feature
				? __( 'Read and accept the recording notice before turning recording on.', 'nibtrace-human-written' )
				: __( 'Read and accept the rhythm notice before turning rhythm summaries on.', 'nibtrace-human-written' ),
			array(
				'status'          => 400,
				'current_version' => self::NOTICE_VERSIONS[ $feature ],
			)
		);
	}

	/**
	 * Coerces a stored value into the preferences shape.
	 *
	 * @param mixed $value Stored value.
	 * @return array Preferences.
	 * @phpstan-return PreferencesData
	 */
	private function normalise( mixed $value ): array {
		$preferences = array(
			'recording' => false,
			'rhythm'    => false,
			'notices'   => array(
				'recording' => null,
				'rhythm'    => null,
			),
		);
		if ( ! is_array( $value ) ) {
			return $preferences;
		}

		$preferences['recording'] = true === ( $value['recording'] ?? null );
		$preferences['rhythm']    = true === ( $value['rhythm'] ?? null );

		$notices = isset( $value['notices'] ) && is_array( $value['notices'] ) ? $value['notices'] : array();
		foreach ( array_keys( self::NOTICE_VERSIONS ) as $feature ) {
			$notice = $notices[ $feature ] ?? null;
			if ( is_array( $notice ) && is_int( $notice['version'] ?? null ) && is_string( $notice['accepted_at'] ?? null ) ) {
				$preferences['notices'][ $feature ] = array(
					'version'     => $notice['version'],
					'accepted_at' => $notice['accepted_at'],
				);
			}
		}

		return $preferences;
	}
}
