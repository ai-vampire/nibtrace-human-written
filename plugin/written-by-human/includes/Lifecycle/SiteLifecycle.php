<?php
/**
 * Table lifecycle per site: activation, upgrades on load, new and deleted network sites.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Lifecycle;

use WrittenByHuman\Database\Schema;
use WrittenByHuman\Database\SchemaError;
use WrittenByHuman\Settings\Preferences;

use const WrittenByHuman\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps every site's tables in step with the schema (PLAN.md section 6, Lifecycle).
 */
final class SiteLifecycle {

	/**
	 * Message of the last failed upgrade in this request, shown to administrators.
	 *
	 * @var string|null
	 */
	private ?string $schema_error = null;

	/**
	 * Constructor.
	 *
	 * @param Schema      $schema      Tables of the current site.
	 * @param Preferences $preferences Per-user preferences.
	 */
	public function __construct(
		private readonly Schema $schema,
		private readonly Preferences $preferences
	) {
	}

	/**
	 * Activation: creates the tables of the current site.
	 *
	 * On a network activation the other sites create theirs when the plugin first loads there
	 * (upgrade_schema()), so a large network is never walked in one request.
	 *
	 * @throws SchemaError When the tables cannot be created. WordPress runs the activation hook
	 *                     before it records the plugin as active, so the plugin stays inactive
	 *                     and the Plugins screen shows the error.
	 */
	public function activate(): void {
		$this->schema->install();
	}

	/**
	 * Creates or upgrades the current site's tables when the plugin loads.
	 *
	 * A failure is logged (when WP_DEBUG is on), shown to administrators on the Plugins
	 * screens and the plugin's settings, and retried on the next request, because the stored
	 * version stays unchanged.
	 */
	public function upgrade_schema(): void {
		try {
			$this->schema->maybe_upgrade();
		} catch ( SchemaError $error ) {
			$this->schema_error = $error->getMessage();
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
			add_action( 'admin_notices', array( $this, 'show_schema_error' ) );
			add_action( 'network_admin_notices', array( $this, 'show_schema_error' ) );
		}
	}

	/**
	 * Prints the upgrade failure on the Plugins screens and the plugin's settings page.
	 */
	public function show_schema_error(): void {
		$screen = get_current_screen();
		if ( null === $this->schema_error || null === $screen || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! in_array( $screen->id, array( 'plugins', 'plugins-network', 'settings_page_written-by-human' ), true ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: database error message. */
					__( 'Written by Human could not create its database tables, so nothing can be recorded on this site. %s', 'written-by-human' ),
					$this->schema_error
				)
			)
		);
	}

	/**
	 * Creates the tables of a new site when the plugin is active for that site's network.
	 *
	 * Sites can be created outside wp-admin (sign-up, REST, WP-CLI), where the admin plugin
	 * functions are not loaded, so the check reads the network option itself, from the new
	 * site's network rather than the current one. A failure here is not fatal: the new site
	 * retries on its first load and reports the error there.
	 *
	 * @param \WP_Site $site The new site.
	 */
	public function initialize_site( \WP_Site $site ): void {
		if ( ! $this->is_network_active( (int) $site->network_id ) ) {
			return;
		}

		switch_to_blog( (int) $site->blog_id );
		try {
			$this->schema->install();
		} catch ( SchemaError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Adds the plugin's tables to those core drops with a deleted site, and removes the
	 * site's per-user preferences.
	 *
	 * This happens whatever the site chose for uninstalling (decision T5): the site's posts go
	 * with it, and nobody could reach, export or erase its records afterwards. Core calls this
	 * filter while switched to the site being deleted, so the current prefix is the deleted
	 * site's.
	 *
	 * @param array<int|string, string> $tables Tables core is about to drop.
	 * @return array<int|string, string>
	 */
	public function drop_site_data( array $tables ): array {
		$this->preferences->delete_all_on_current_site();

		return array_merge( $tables, array_values( $this->schema->table_names() ) );
	}

	/**
	 * Tells whether the plugin is active for a whole network, without the admin plugin functions.
	 *
	 * @param int $network_id Network ID.
	 */
	private function is_network_active( int $network_id ): bool {
		$active = get_network_option( $network_id, 'active_sitewide_plugins', array() );

		return is_array( $active ) && isset( $active[ plugin_basename( PLUGIN_FILE ) ] );
	}
}
