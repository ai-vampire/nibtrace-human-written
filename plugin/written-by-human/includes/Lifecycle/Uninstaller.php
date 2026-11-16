<?php
/**
 * Data removal when the plugin is deleted (decision T5).
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Lifecycle;

use WrittenByHuman\Database\Schema;
use WrittenByHuman\Database\SchemaError;
use WrittenByHuman\Plugin;
use WrittenByHuman\Settings\Preferences;
use WrittenByHuman\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the plugin's data from every site whose owner chose deletion; keeps it elsewhere.
 */
final class Uninstaller {

	/**
	 * Constructor.
	 *
	 * @param Schema      $schema         Tables of the current site.
	 * @param Settings    $settings       Site settings.
	 * @param Preferences $preferences    Per-user preferences.
	 * @param int         $sites_per_page Sites handled per query on a network.
	 */
	public function __construct(
		private readonly Schema $schema,
		private readonly Settings $settings,
		private readonly Preferences $preferences,
		private readonly int $sites_per_page = 100
	) {
	}

	/**
	 * Walks the single site, or every site of every network.
	 *
	 * On a network, a site whose tables cannot be dropped keeps its settings and the other
	 * sites are still handled; the failures are reported together at the end.
	 *
	 * @throws SchemaError When the data of a site that chose deletion could not be removed.
	 */
	public function run(): void {
		if ( ! is_multisite() ) {
			$this->uninstall_current_site();
			return;
		}

		$failures = array();
		$offset   = 0;
		do {
			$site_ids = get_sites(
				array(
					'fields'                 => 'ids',
					'number'                 => $this->sites_per_page,
					'offset'                 => $offset,
					'orderby'                => 'id',
					'update_site_meta_cache' => false,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					$this->uninstall_current_site();
				} catch ( SchemaError $error ) {
					$failures[] = sprintf( 'Site %1$d: %2$s', $site_id, $error->getMessage() );
				} finally {
					restore_current_blog();
				}
			}
			$offset += $this->sites_per_page;
			$found   = count( $site_ids );
		} while ( $this->sites_per_page === $found );

		if ( array() !== $failures ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Each part is a site ID and a message that Schema::drop() escaped when it built it.
			throw new SchemaError( 'Written by Human could not remove all the data its sites chose to delete; deleting the plugin again retries. ' . implode( ' ', $failures ) );
		}
	}

	/**
	 * Clears the current site's scheduled events, which are not data and go in every case, then
	 * deletes its tables, post meta, settings and user preferences when it chose to.
	 *
	 * The settings, which hold the choice, are deleted last, so a failed removal can be repeated.
	 *
	 * @throws SchemaError When a table cannot be dropped.
	 */
	public function uninstall_current_site(): void {
		foreach ( Plugin::CRON_HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		if ( ! $this->settings->deletes_data_on_uninstall() ) {
			return;
		}

		$this->schema->drop();
		$this->delete_post_meta();
		$this->preferences->delete_all_on_current_site();
		delete_option( Settings::OPTION );
	}

	/**
	 * Deletes every post meta key of the plugin on the current site, whichever feature wrote it.
	 */
	private function delete_post_meta(): void {
		$db = Plugin::database();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Runs once, on uninstall; the deletions below go through the metadata API and its caches.
		$keys = $db->get_col( $db->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s', $db->postmeta, $db->esc_like( Plugin::POST_META_PREFIX ) . '%' ) );
		foreach ( $keys as $key ) {
			delete_metadata( 'post', 0, (string) $key, '', true );
		}
	}
}
