<?php
/**
 * Loads the recorder and the Writing record panel into the post editor.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Recording;

use WrittenByHuman\Settings\Settings;

use const WrittenByHuman\PLUGIN_FILE;
use const WrittenByHuman\REST_NAMESPACE;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues the editor script on post editor screens of recorded post types only, never in the
 * site editor.
 */
final class EditorAssets {

	/**
	 * Script handle.
	 */
	public const HANDLE = 'written-by-human-editor';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Site settings, for the recorded post types.
	 */
	public function __construct( private readonly Settings $settings ) {
	}

	/**
	 * Enqueues the script (hooked to enqueue_block_editor_assets).
	 */
	public function enqueue(): void {
		$screen = get_current_screen();
		if ( null === $screen || 'post' !== $screen->base || ! in_array( $screen->post_type, $this->settings->recorded_post_types(), true ) ) {
			return;
		}

		$asset_file = dirname( PLUGIN_FILE ) . '/build/editor.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			wp_trigger_error( __METHOD__, 'The editor script has not been built; run npm run build.', E_USER_WARNING );
			return;
		}
		$asset = require $asset_file;
		if ( ! is_array( $asset ) || ! is_array( $asset['dependencies'] ?? null ) || ! is_string( $asset['version'] ?? null ) ) {
			wp_trigger_error( __METHOD__, 'The editor script\'s asset file is malformed.', E_USER_WARNING );
			return;
		}

		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'build/editor.js', PLUGIN_FILE ),
			array_values( array_filter( $asset['dependencies'], static fn( mixed $handle ): bool => is_string( $handle ) && '' !== $handle ) ),
			$asset['version'],
			array( 'in_footer' => true )
		);
		wp_set_script_translations( self::HANDLE, 'written-by-human' );
		wp_add_inline_script(
			self::HANDLE,
			'window.writtenByHuman = ' . wp_json_encode(
				array(
					'site'    => get_current_blog_id(),
					'user'    => get_current_user_id(),
					// Requests sent while the page is hidden bypass apiFetch, so they need the
					// route base and a nonce of their own (src/record/api.ts).
					'restUrl' => esc_url_raw( rest_url( REST_NAMESPACE . '/' ) ),
					'nonce'   => wp_create_nonce( 'wp_rest' ),
				),
				JSON_HEX_TAG | JSON_UNESCAPED_SLASHES
			) . ';',
			'before'
		);
	}
}
