<?php
/**
 * The personal data tools and the privacy policy text.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Privacy;

use WrittenByHuman\Database\Schema;
use WrittenByHuman\Feature;
use WrittenByHuman\Recording\Deletions;
use WrittenByHuman\Recording\Integrity;
use WrittenByHuman\Recording\Store;
use WrittenByHuman\Settings\Preferences;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the writing records to WordPress's personal data export and erasure and to its
 * privacy policy guide, deletes a user's records with their account, and adds the full export
 * command (PLAN.md section 4).
 */
final class PrivacyFeature implements Feature {

	/**
	 * Constructor.
	 *
	 * @param Store       $store       Database access of the records.
	 * @param Deletions   $deletions   Deletion of a user's sessions with their markers.
	 * @param Preferences $preferences Per-user preferences.
	 * @param Schema      $schema      Tables of the current site.
	 */
	public function __construct(
		private readonly Store $store,
		private readonly Deletions $deletions,
		private readonly Preferences $preferences,
		private readonly Schema $schema
	) {
	}

	/**
	 * Adds the privacy hooks.
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( new PersonalDataExporter( $this->store, $this->preferences ), 'register' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( new PersonalDataEraser( $this->store, $this->deletions, $this->preferences ), 'register' ) );
		add_action( 'admin_init', array( new PolicyText(), 'add' ) );

		$accounts = new AccountDeletion( $this->store, $this->deletions, $this->schema );
		if ( is_multisite() ) {
			add_action( 'wpmu_delete_user', array( $accounts, 'delete_records_on_every_site' ) );
		} else {
			add_action( 'deleted_user', array( $accounts, 'delete_records_of_deleted_account' ) );
		}
		// The hourly round of the recording feature also finds records whose account is gone.
		add_action( Integrity::HOOK, array( $accounts, 'delete_records_of_deleted_accounts' ), 20 );

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'written-by-human export', new ExportCommand( $this->store, $this->preferences ) );
		}
	}
}
