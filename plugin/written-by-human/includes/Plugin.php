<?php
/**
 * Composition root: creates the shared services and registers the plugin's features.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman;

use WrittenByHuman\Database\Schema;
use WrittenByHuman\Evidence\EvidenceFeature;
use WrittenByHuman\Lifecycle\LifecycleFeature;
use WrittenByHuman\Privacy\PrivacyFeature;
use WrittenByHuman\Projection\Projector;
use WrittenByHuman\Recording\Deletions;
use WrittenByHuman\Recording\Integrity;
use WrittenByHuman\Recording\Payload;
use WrittenByHuman\Recording\RecordingFeature;
use WrittenByHuman\Recording\Replay;
use WrittenByHuman\Recording\Sessions;
use WrittenByHuman\Recording\Store;
use WrittenByHuman\Settings\Preferences;
use WrittenByHuman\Settings\Settings;
use WrittenByHuman\Settings\SettingsFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the plugin's features. A new feature is a folder with a class implementing Feature,
 * added to the list below; removing that line removes the feature's hooks, routes and assets.
 */
final class Plugin {

	/**
	 * Every post meta key of the plugin starts with this, so removing the plugin's data can find
	 * them all without knowing each feature (keys starting with an underscore are protected).
	 */
	public const POST_META_PREFIX = '_wbhuman_';

	/**
	 * Every WP-Cron hook the plugin schedules, so an uninstall can clear them on every site.
	 */
	public const CRON_HOOKS = array( Integrity::HOOK );

	/**
	 * Creates the services the features share and registers every feature. Called once from
	 * the main plugin file.
	 */
	public static function boot(): void {
		$database    = self::database();
		$schema      = new Schema( $database );
		$settings    = new Settings();
		$preferences = new Preferences( $database );
		$store       = new Store( $database, $schema );
		$sessions    = new Sessions( $store, new Projector(), new Replay(), new Payload() );
		$deletions   = new Deletions( $store );
		$integrity   = new Integrity( $store, $sessions );

		$features = array(
			new LifecycleFeature( $schema, $preferences ),
			new SettingsFeature( $settings, $preferences ),
			new RecordingFeature( $store, $sessions, $deletions, $integrity, $settings, $preferences ),
			new EvidenceFeature( $store, $sessions, $deletions, $integrity, $settings ),
			new PrivacyFeature( $store, $deletions, $preferences, $schema ),
		);
		foreach ( $features as $feature ) {
			$feature->register();
		}
	}

	/**
	 * Returns WordPress's database object, which the services receive instead of reading
	 * the global themselves.
	 *
	 * @throws \LogicException When WordPress has not set the database object up.
	 */
	public static function database(): \wpdb {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb ) {
			throw new \LogicException( 'The WordPress database object is not available.' );
		}

		return $wpdb;
	}
}
