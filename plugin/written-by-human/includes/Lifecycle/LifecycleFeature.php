<?php
/**
 * Activation, schema upgrades and the multisite site lifecycle.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Lifecycle;

use WrittenByHuman\Database\Schema;
use WrittenByHuman\Feature;
use WrittenByHuman\Settings\Preferences;

use const WrittenByHuman\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the tables of each site and removes them when a site is deleted.
 * Uninstalling is handled by uninstall.php with the Uninstaller.
 */
final class LifecycleFeature implements Feature {

	/**
	 * Constructor.
	 *
	 * @param Schema      $schema      Database schema.
	 * @param Preferences $preferences Per-user preferences, removed with a site's data.
	 */
	public function __construct(
		private readonly Schema $schema,
		private readonly Preferences $preferences
	) {
	}

	/**
	 * Adds the lifecycle hooks.
	 */
	public function register(): void {
		$lifecycle = new SiteLifecycle( $this->schema, $this->preferences );

		register_activation_hook( PLUGIN_FILE, array( $lifecycle, 'activate' ) );
		add_action( 'plugins_loaded', array( $lifecycle, 'upgrade_schema' ) );
		add_action( 'wp_initialize_site', array( $lifecycle, 'initialize_site' ), 20 );
		add_filter( 'wpmu_drop_tables', array( $lifecycle, 'drop_site_data' ) );
	}
}
