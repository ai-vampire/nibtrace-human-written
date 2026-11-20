<?php
/**
 * Composition root: creates the shared services and registers the plugin's features.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace;

use Nibtrace\Database\Schema;
use Nibtrace\Evidence\EvidenceFeature;
use Nibtrace\Lifecycle\LifecycleFeature;
use Nibtrace\Privacy\PrivacyFeature;
use Nibtrace\Projection\Projector;
use Nibtrace\Recording\Deletions;
use Nibtrace\Recording\Integrity;
use Nibtrace\Recording\Payload;
use Nibtrace\Recording\RecordingFeature;
use Nibtrace\Recording\Replay;
use Nibtrace\Recording\Sessions;
use Nibtrace\Recording\Store;
use Nibtrace\Settings\Preferences;
use Nibtrace\Settings\Settings;
use Nibtrace\Settings\SettingsFeature;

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
	public const POST_META_PREFIX = '_nibtrace_';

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
