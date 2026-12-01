<?php
/**
 * The reader badge: a block and an automatic placement that show readers how a post was
 * written.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Badge;

use Nibtrace\Evidence\Facts;
use Nibtrace\Feature;
use Nibtrace\Recording\Deletions;
use Nibtrace\Recording\Integrity;
use Nibtrace\Recording\Store;
use Nibtrace\Settings\Preferences;
use Nibtrace\Settings\Settings;

use const Nibtrace\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the badge's block, settings, route, rendering and the preparation of its facts
 * (PLAN.md section 9, M6; decisions W24 and W25). Readers load no script: the badge is
 * server-rendered markup with a small stylesheet.
 */
final class BadgeFeature implements Feature {

	/**
	 * Name of the block.
	 */
	public const BLOCK = 'nibtrace/badge';

	/**
	 * Handle of the block's editor script, named in blocks/badge/block.json.
	 */
	public const EDITOR_SCRIPT = 'nibtrace-badge-editor';

	/**
	 * The badge's settings.
	 *
	 * @var BadgeSettings
	 */
	private readonly BadgeSettings $badge_settings;

	/**
	 * Whether the writers of a post were told that readers see the badge.
	 *
	 * @var BadgeConsent
	 */
	private readonly BadgeConsent $consent;

	/**
	 * Puts the badge on the page.
	 *
	 * @var BadgeRenderer
	 */
	private readonly BadgeRenderer $renderer;

	/**
	 * Constructor.
	 *
	 * @param Settings    $settings    Site settings, for the recorded content types.
	 * @param Preferences $preferences Per-user preferences, for the writers' notices.
	 * @param Facts       $facts       Facts of saved content.
	 * @param Integrity   $integrity   Integrity checks of the records.
	 * @param Deletions   $deletions   Deletion markers of the records.
	 * @param Store       $store       Database access of the records.
	 */
	public function __construct(
		private readonly Settings $settings,
		Preferences $preferences,
		private readonly Facts $facts,
		Integrity $integrity,
		Deletions $deletions,
		private readonly Store $store
	) {
		$this->badge_settings = new BadgeSettings( $settings );
		$this->consent        = new BadgeConsent( $this->badge_settings, $preferences, $store );
		$this->renderer       = new BadgeRenderer( $this->badge_settings, new BadgeData( $this->badge_settings, $facts, $integrity, $deletions, $this->consent ) );
	}

	/**
	 * Adds the badge hooks.
	 */
	public function register(): void {
		add_action( 'init', array( $this->badge_settings, 'register' ) );
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'rest_api_init', array( new BadgeController( $this->settings, $this->badge_settings, $this->consent ), 'register_routes' ) );

		add_action( 'wp', array( $this->renderer, 'start_page' ) );
		add_action( 'wp_enqueue_scripts', array( $this->renderer, 'enqueue_style' ) );
		// Before every other filter, to see the content as the template hands it over.
		add_filter( 'the_content', array( $this->renderer, 'note_content' ), PHP_INT_MIN );
		// After the filters that build the content's HTML (blocks at 9, paragraphs at 10).
		add_filter( 'the_content', array( $this->renderer, 'filter_content' ), 20 );

		$priming = new FactsPriming( $this->badge_settings, $this->facts, $this->store );
		add_action( 'wp_after_insert_post', array( $priming, 'schedule' ), 10, 2 );
		add_action( FactsPriming::HOOK, array( $priming, 'prime' ) );
		// After the round's own work: integrity checks first, so a failing record shows nothing.
		add_action( Integrity::HOOK, array( $priming, 'prime_recent' ), 40 );
		register_deactivation_hook( PLUGIN_FILE, array( $priming, 'unschedule_all' ) );

		if ( is_admin() ) {
			$section = new BadgeSettingsSection( $this->badge_settings );
			add_action( 'admin_init', array( $section, 'add' ) );
			add_action( 'nibtrace_welcome_card_items', array( $section, 'render_welcome_item' ) );

			$list_action = new BadgeListAction( $this->badge_settings, $this->facts );
			add_filter( 'post_row_actions', array( $list_action, 'add' ), 10, 2 );
			add_filter( 'page_row_actions', array( $list_action, 'add' ), 10, 2 );
			add_action( 'admin_post_' . BadgeListAction::ACTION, array( $list_action, 'handle' ) );
			add_action( 'admin_notices', array( $list_action, 'notice' ) );
			add_filter( 'removable_query_args', array( $list_action, 'removable_query_args' ) );
		}
	}

	/**
	 * Registers the stylesheet and the editor script, then the block that names them (init).
	 */
	public function register_block(): void {
		$this->renderer->register_style();
		$this->register_editor_script();
		register_block_type(
			dirname( PLUGIN_FILE ) . '/blocks/badge',
			array( 'render_callback' => array( $this->renderer, 'render_block' ) )
		);
	}

	/**
	 * Registers the block's editor script from its build, so WordPress loads it in every block
	 * editor that offers the block.
	 */
	private function register_editor_script(): void {
		$asset_file = dirname( PLUGIN_FILE ) . '/build/badge-editor.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			wp_trigger_error( __METHOD__, 'The badge block\'s editor script has not been built; run npm run build.', E_USER_WARNING );
			return;
		}
		$asset = require $asset_file;
		if ( ! is_array( $asset ) || ! is_array( $asset['dependencies'] ?? null ) || ! is_string( $asset['version'] ?? null ) ) {
			wp_trigger_error( __METHOD__, 'The badge block\'s editor script asset file is malformed.', E_USER_WARNING );
			return;
		}
		$source = plugins_url( 'build/badge-editor.js', PLUGIN_FILE );
		if ( '' === $source ) {
			wp_trigger_error( __METHOD__, 'The badge block\'s editor script has no address.', E_USER_WARNING );
			return;
		}

		wp_register_script(
			self::EDITOR_SCRIPT,
			$source,
			array_values( array_filter( $asset['dependencies'], static fn( mixed $handle ): bool => is_string( $handle ) && '' !== $handle ) ),
			$asset['version'],
			array( 'in_footer' => true )
		);
		wp_set_script_translations( self::EDITOR_SCRIPT, 'nibtrace-human-written' );
	}
}
