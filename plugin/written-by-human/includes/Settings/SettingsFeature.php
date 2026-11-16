<?php
/**
 * Site settings, their screen, and each user's recording preferences.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Settings;

use WrittenByHuman\Feature;

use const WrittenByHuman\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the site settings, the Settings > Written by Human screen and the preferences route.
 */
final class SettingsFeature implements Feature {

	/**
	 * Constructor.
	 *
	 * @param Settings    $settings    Site settings.
	 * @param Preferences $preferences Per-user preferences.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Preferences $preferences
	) {
	}

	/**
	 * Adds the settings hooks.
	 */
	public function register(): void {
		add_action( 'init', array( $this->settings, 'register' ) );

		$preferences_controller = new PreferencesController( $this->preferences, $this->settings );
		add_action( 'rest_api_init', array( $preferences_controller, 'register_routes' ) );

		if ( is_admin() ) {
			$page = new SettingsPage( $this->settings );
			add_action( 'admin_menu', array( $page, 'add_page' ) );
			add_action( 'admin_post_' . SettingsPage::DISMISS_ACTION, array( $page, 'dismiss_welcome' ) );
			add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $page, 'add_action_link' ) );
		}
	}
}
