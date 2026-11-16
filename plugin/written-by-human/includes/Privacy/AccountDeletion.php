<?php
/**
 * Deleting a user's writing records with their account.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Privacy;

use WrittenByHuman\Database\Schema;
use WrittenByHuman\Recording\Deletions;
use WrittenByHuman\Recording\Sessions;
use WrittenByHuman\Recording\Store;
use WrittenByHuman\Recording\StoreError;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes a user's sessions when their account is deleted, on every site (PLAN.md section 6,
 * lifecycle); removing a user from one site of a network keeps them. Each post keeps a
 * deletion marker, as when an author deletes their own record.
 *
 * On a single site the account is gone once deleted_user fires. On a network deleted_user
 * also fires when a user is only removed from a site, so the network's own wpmu_delete_user
 * is used instead, while the user's sites are still known. A record left behind, because the
 * plugin was not loaded when the account was deleted or because the user had been removed from
 * that site before, is deleted by the hourly round of the site it is on.
 */
final class AccountDeletion {

	/**
	 * Users without an account whose records one hourly round deletes.
	 */
	public const USERS_PER_ROUND = 10;

	/**
	 * Posts whose sessions one query lists.
	 */
	private const POSTS_PER_QUERY = 100;

	/**
	 * Constructor.
	 *
	 * @param Store     $store     Database access of the records.
	 * @param Deletions $deletions Deletion of a user's sessions with their markers.
	 * @param Schema    $schema    Tables of the current site, to skip sites without them.
	 */
	public function __construct(
		private readonly Store $store,
		private readonly Deletions $deletions,
		private readonly Schema $schema
	) {
	}

	/**
	 * Deletes the records of an account deleted from a single site (deleted_user).
	 *
	 * @param mixed $user_id The deleted user.
	 */
	public function delete_records_of_deleted_account( mixed $user_id ): void {
		if ( is_numeric( $user_id ) && (int) $user_id > 0 ) {
			$this->delete_records_here( (int) $user_id );
		}
	}

	/**
	 * Deletes the records of an account about to be deleted from a network, on each of its sites
	 * that has the plugin's tables (wpmu_delete_user).
	 *
	 * @param mixed $user_id The user being deleted.
	 */
	public function delete_records_on_every_site( mixed $user_id ): void {
		if ( ! is_numeric( $user_id ) || (int) $user_id < 1 ) {
			return;
		}

		foreach ( array_keys( get_blogs_of_user( (int) $user_id, true ) ) as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				if ( $this->schema->installed_version() > 0 ) {
					$this->delete_records_here( (int) $user_id );
				}
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Deletes, on the current site, the records of users whose account no longer exists; part
	 * of the hourly round.
	 */
	public function delete_records_of_deleted_accounts(): void {
		foreach ( $this->store->users_without_account( self::USERS_PER_ROUND ) as $user_id ) {
			$this->delete_records_here( $user_id );
		}
	}

	/**
	 * Deletes a user's sessions on the current site, post by post. A failure is reported and
	 * left to the next hourly round, because an account deletion cannot wait for it.
	 *
	 * @param int $user_id User ID.
	 */
	private function delete_records_here( int $user_id ): void {
		try {
			do {
				$posts   = $this->store->posts_of_user( $user_id, self::POSTS_PER_QUERY );
				$listed  = count( $posts );
				$deleted = 0;
				foreach ( $posts as $post_id ) {
					$deleted += $this->deletions->delete_user_sessions_of_post( $post_id, $user_id, Sessions::now_ms() );
				}
				// A round that deleted nothing would find the same posts again.
			} while ( self::POSTS_PER_QUERY === $listed && $deleted > 0 );
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
		}
	}
}
