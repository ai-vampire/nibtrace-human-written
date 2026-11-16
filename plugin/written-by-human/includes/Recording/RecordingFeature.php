<?php
/**
 * Recording in the block editor.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Recording;

use WrittenByHuman\Feature;
use WrittenByHuman\Settings\Preferences;
use WrittenByHuman\Settings\Settings;

use const WrittenByHuman\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the recorder into the post editor, serves the session and record routes, closes a
 * user's sessions when they turn recording off, deletes a post's record with the post, and
 * checks the integrity of the records in the background.
 */
final class RecordingFeature implements Feature {

	/**
	 * Constructor.
	 *
	 * @param Store       $store       Database access of the recording tables.
	 * @param Sessions    $sessions    Session service.
	 * @param Deletions   $deletions   Deletion of a user's sessions with their markers.
	 * @param Integrity   $integrity   Background integrity checks.
	 * @param Settings    $settings    Site settings, for the recorded post types.
	 * @param Preferences $preferences Per-user preferences, for the recording switch.
	 */
	public function __construct(
		private readonly Store $store,
		private readonly Sessions $sessions,
		private readonly Deletions $deletions,
		private readonly Integrity $integrity,
		private readonly Settings $settings,
		private readonly Preferences $preferences
	) {
	}

	/**
	 * Adds the recording hooks.
	 */
	public function register(): void {
		$controller = new SessionsController( $this->sessions, $this->store, $this->preferences, $this->settings );
		add_action( 'rest_api_init', array( $controller, 'register_routes' ) );
		add_action( 'rest_api_init', array( new RecordController( $this->deletions, $this->store ), 'register_routes' ) );
		add_action( 'enqueue_block_editor_assets', array( new EditorAssets( $this->settings ), 'enqueue' ) );
		add_action( 'written_by_human_recording_turned_off', array( $this, 'close_sessions_of' ) );
		add_action( 'deleted_post', array( $this, 'delete_record_of' ), 10, 2 );
		add_action( 'init', array( $this, 'schedule_integrity_checks' ) );
		add_action( Integrity::HOOK, array( $this, 'check_integrity' ) );
		register_deactivation_hook( PLUGIN_FILE, array( $this, 'unschedule_integrity_checks' ) );
	}

	/**
	 * Schedules the hourly integrity checks of the current site when they are not scheduled;
	 * each site of a network schedules its own on its first load.
	 */
	public function schedule_integrity_checks(): void {
		if ( false === wp_next_scheduled( Integrity::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', Integrity::HOOK );
		}
	}

	/**
	 * Runs one hourly round: closes abandoned sessions, so their integrity is checked too, then
	 * checks the sessions that are due. A failure is reported and retried in the next round.
	 */
	public function check_integrity(): void {
		$now_ms = Sessions::now_ms();
		try {
			$this->sessions->close_abandoned( $now_ms );
			$this->integrity->run( $now_ms );
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
		}
	}

	/**
	 * Removes the scheduled checks of the current site when the plugin is deactivated.
	 */
	public function unschedule_integrity_checks(): void {
		wp_clear_scheduled_hook( Integrity::HOOK );
	}

	/**
	 * Deletes a post's sessions and batches once the post itself is deleted (PLAN.md section
	 * 6, lifecycle). Revisions never have a record and are skipped. A failure is reported; the
	 * rows then wait for an uninstall that deletes data.
	 *
	 * @param mixed $post_id The deleted post.
	 * @param mixed $post    The deleted post object.
	 */
	public function delete_record_of( mixed $post_id, mixed $post = null ): void {
		if ( ! is_int( $post_id ) || $post_id < 1 || ( $post instanceof \WP_Post && 'revision' === $post->post_type ) ) {
			return;
		}

		try {
			$this->store->delete_post_record( $post_id );
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
		}
	}

	/**
	 * Closes a user's open sessions after they turn recording off (PLAN.md section 4). The editor
	 * closes its own session first; this covers tabs that are gone. A failure leaves those
	 * sessions to the idle rule, so it is reported and the user's choice still stands.
	 *
	 * @param mixed $user_id The user who turned recording off.
	 */
	public function close_sessions_of( mixed $user_id ): void {
		if ( ! is_int( $user_id ) || $user_id < 1 ) {
			return;
		}

		try {
			$this->sessions->close_all_of_user( $user_id, Sessions::now_ms() );
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
		}
	}
}
