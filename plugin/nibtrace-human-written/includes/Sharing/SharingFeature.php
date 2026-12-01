<?php
/**
 * Evidence links: sharing a record's evidence with someone outside the site.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Sharing;

use Nibtrace\Evidence\Facts;
use Nibtrace\Feature;
use Nibtrace\Projection\Projector;
use Nibtrace\Recording\Deletions;
use Nibtrace\Recording\Integrity;
use Nibtrace\Recording\Payload;
use Nibtrace\Recording\Store;
use Nibtrace\Recording\StoreError;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the evidence page and the routes that create, list and revoke evidence links, lists a
 * user's links in personal data exports, and deletes links with what they show: a creator's
 * links on a post go when that creator's sessions of the post are deleted, and a post's links go
 * with the post (PLAN.md section 6, lifecycle).
 */
final class SharingFeature implements Feature {

	/**
	 * Evidence pages answered per address in ten minutes.
	 */
	public const PAGE_LIMIT = 60;

	/**
	 * Replay requests answered per address in ten minutes; a long record takes many pages.
	 */
	public const REPLAY_LIMIT = 600;

	/**
	 * Orphaned links one hourly round deletes.
	 */
	public const ORPHANS_PER_ROUND = 200;

	/**
	 * Constructor.
	 *
	 * @param Links     $links     Evidence links.
	 * @param Store     $store     Database access of the records.
	 * @param Facts     $facts     Facts of saved content.
	 * @param Deletions $deletions Deletion markers of the records.
	 * @param Integrity $integrity Integrity checks of the records.
	 */
	public function __construct(
		private readonly Links $links,
		private readonly Store $store,
		private readonly Facts $facts,
		private readonly Deletions $deletions,
		private readonly Integrity $integrity
	) {
	}

	/**
	 * Adds the sharing hooks.
	 */
	public function register(): void {
		$page = new EvidencePage(
			new Resolver( $this->links, $this->store ),
			$this->links,
			// The page counts words and checks text in the lines a reader sees and copies.
			new EvidenceView( $this->facts, $this->deletions, $this->integrity, new Projector( true ), new TextCheck( new Projector( true ) ) ),
			new RateLimit( 'page', self::PAGE_LIMIT )
		);
		add_filter( 'query_vars', array( $page, 'add_query_var' ) );
		// Before redirect_canonical() (priority 10), which must not touch the address.
		add_action( 'template_redirect', array( $page, 'maybe_serve' ), 1 );

		add_action( 'rest_api_init', array( new SharesController( $this->links, $this->store ), 'register_routes' ) );
		$replay = new ReplayController( new Resolver( $this->links, $this->store ), $this->store, new Payload(), new RateLimit( 'replay', self::REPLAY_LIMIT ) );
		add_action( 'rest_api_init', array( $replay, 'register_routes' ) );
		add_filter( 'rest_post_dispatch', array( $replay, 'add_headers' ), 10, 3 );
		add_filter( 'wp_privacy_personal_data_exporters', array( new LinksExporter( $this->links ), 'register' ) );
		add_action( 'nibtrace_record_deleted', array( $this, 'delete_links_of_deleted_sessions' ), 10, 3 );
		add_action( 'deleted_post', array( $this, 'delete_links_of_post' ), 10, 2 );
		// After the round has deleted the records of deleted accounts (priority 20).
		add_action( Integrity::HOOK, array( $this, 'delete_orphaned_links' ), 30 );
	}

	/**
	 * Deletes, in the hourly round, links a failed deletion left behind.
	 */
	public function delete_orphaned_links(): void {
		try {
			$this->links->delete_orphans( self::ORPHANS_PER_ROUND );
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
		}
	}

	/**
	 * Deletes the links a user created on a post once that user's sessions of it are deleted:
	 * by the user, the eraser, the deletion of their account or the hourly round.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $deleted Number of sessions deleted.
	 * @param mixed $user_id Whose sessions they were.
	 */
	public function delete_links_of_deleted_sessions( mixed $post_id, mixed $deleted, mixed $user_id = null ): void {
		if ( ! is_int( $post_id ) || ! is_int( $user_id ) || $user_id < 1 ) {
			return;
		}
		try {
			$this->links->delete_of_creator_on_post( $user_id, $post_id );
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
		}
	}

	/**
	 * Deletes a post's links with the post. Revisions have none.
	 *
	 * @param mixed $post_id The deleted post.
	 * @param mixed $post    The deleted post object.
	 */
	public function delete_links_of_post( mixed $post_id, mixed $post = null ): void {
		if ( ! is_int( $post_id ) || $post_id < 1 || ( $post instanceof \WP_Post && 'revision' === $post->post_type ) ) {
			return;
		}
		try {
			$this->links->delete_of_post( $post_id );
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
		}
	}
}
