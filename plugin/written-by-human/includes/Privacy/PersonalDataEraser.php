<?php
/**
 * The writing record in WordPress's personal data erasure.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Privacy;

use WrittenByHuman\Recording\Deletions;
use WrittenByHuman\Recording\Sessions;
use WrittenByHuman\Recording\Store;
use WrittenByHuman\Recording\StoreError;
use WrittenByHuman\Settings\Preferences;

defined( 'ABSPATH' ) || exit;

/**
 * Erases a user's writing record on the current site (PLAN.md section 4): first their
 * preferences and notice acceptances, which turns recording off for them so that no new
 * session starts meanwhile, then their sessions, post by post. Each post keeps a deletion
 * marker with the time and the number of sessions removed, never whose they were, and its
 * facts are computed again on the next read.
 *
 * Each call erases a limited number of posts, and WordPress calls again while the answer is
 * not done. The page number is not used: what one call erased is gone, so every call starts
 * from what is left.
 */
final class PersonalDataEraser {

	/**
	 * Key of the eraser among WordPress's erasers.
	 */
	public const ID = 'written-by-human';

	/**
	 * Posts whose sessions are erased per call.
	 */
	public const POSTS_PER_PAGE = 20;

	/**
	 * Constructor.
	 *
	 * @param Store       $store       Database access of the records.
	 * @param Deletions   $deletions   Deletion of a user's sessions with their markers.
	 * @param Preferences $preferences Per-user preferences.
	 */
	public function __construct(
		private readonly Store $store,
		private readonly Deletions $deletions,
		private readonly Preferences $preferences
	) {
	}

	/**
	 * Adds the eraser to WordPress's list.
	 *
	 * @param mixed $erasers Registered erasers.
	 * @return array<mixed>
	 */
	public function register( mixed $erasers ): array {
		$erasers             = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Written by Human writing record', 'written-by-human' ),
			'callback'             => array( $this, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Erases the next part of a user's writing record.
	 *
	 * @param mixed $email_address Email address of the user.
	 * @param mixed $page          Page, from 1; only the first page adds the note about the
	 *                             deletion markers.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase( mixed $email_address, mixed $page = 1 ): array {
		$user = is_string( $email_address ) ? get_user_by( 'email', $email_address ) : false;
		if ( ! $user instanceof \WP_User ) {
			return self::result( false, false, array(), true );
		}

		$removed  = $this->preferences->delete( $user->ID );
		$sessions = 0;
		try {
			$posts = $this->store->posts_of_user( $user->ID, self::POSTS_PER_PAGE );
			foreach ( $posts as $post_id ) {
				$sessions += $this->deletions->delete_user_sessions_of_post( $post_id, $user->ID, Sessions::now_ms() );
			}
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
			return self::result(
				$removed || $sessions > 0,
				true,
				array( __( 'Some writing sessions could not be erased because of a database error. Run the erasure again; if it fails again, the site\'s error log has the details.', 'written-by-human' ) ),
				true
			);
		}

		$messages = is_numeric( $page ) && 1 === (int) $page && $sessions > 0
			? array( __( 'Each post whose writing record was erased keeps a note of when part of its record was deleted and how many sessions that was, without whose they were.', 'written-by-human' ) )
			: array();

		return self::result( $removed || $sessions > 0, false, $messages, count( $posts ) < self::POSTS_PER_PAGE );
	}

	/**
	 * The answer WordPress expects from an eraser.
	 *
	 * @param bool     $removed  Whether anything was erased.
	 * @param bool     $retained Whether anything had to be kept.
	 * @param string[] $messages Messages for the administrator.
	 * @param bool     $done     Whether nothing is left to erase.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 * @phpstan-param list<string> $messages
	 */
	private static function result( bool $removed, bool $retained, array $messages, bool $done ): array {
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => $done,
		);
	}
}
