<?php
/**
 * Tests for the settings screen and its link on the Plugins screen.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Badge\BadgeSettings;
use Nibtrace\Badge\BadgeSettingsSection;
use Nibtrace\Settings\SettingsPage;
use Nibtrace\Settings\Settings;

/**
 * @covers \Nibtrace\Settings\SettingsPage
 */
final class SettingsPageTest extends TestCase {

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/template.php';
	}

	public function test_administrators_get_the_form_with_its_nonce_and_current_values(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option(
			Settings::OPTION,
			array(
				'post_types'               => array( 'page' ),
				'delete_data_on_uninstall' => true,
			)
		);

		$html = $this->render();

		$this->assertMatchesRegularExpression( '/name=["\']option_page["\'] value=["\']' . Settings::GROUP . '["\']/', $html );
		$this->assertMatchesRegularExpression( '/name=["\']_wpnonce["\']/', $html );
		$this->assertStringNotContainsString( 'value="wp_block"', $html );
		$this->assertMatchesRegularExpression( '/value="page"\s+checked=\'checked\'/', $html );
		$this->assertDoesNotMatchRegularExpression( '/value="post"\s+checked=/', $html );
		$this->assertMatchesRegularExpression( '/\[delete_data_on_uninstall\]" value="1"\s+checked=\'checked\'/', $html );
	}

	/**
	 * @group ms-required
	 */
	public function test_on_a_network_the_form_says_that_deleting_the_site_deletes_its_records(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertStringContainsString( 'Deleting this site from the network always deletes its records.', $this->render() );
	}

	public function test_the_welcome_card_shows_until_it_is_dismissed(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$html = $this->render();

		$this->assertStringContainsString( 'Welcome to Nibtrace', $html );
		$this->assertStringContainsString( 'value="' . SettingsPage::DISMISS_ACTION . '"', $html );

		$this->settings()->dismiss_welcome();

		$this->assertStringNotContainsString( 'Welcome to Nibtrace', $this->render() );
	}

	public function test_the_badge_asks_in_the_welcome_card_and_has_its_section_in_the_form(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$section = new BadgeSettingsSection( new BadgeSettings( $this->settings() ) );
		$section->add();
		add_action( 'nibtrace_welcome_card_items', array( $section, 'render_welcome_item' ) );

		$html = $this->render();

		remove_action( 'nibtrace_welcome_card_items', array( $section, 'render_welcome_item' ) );
		$this->assertStringContainsString( 'Readers can see a writing record badge under posts once you turn it on below', $html );
		$this->assertStringContainsString( 'name="' . BadgeSettings::OPTION . '[enabled]" value="1"', $html );
		$this->assertDoesNotMatchRegularExpression( '/\[enabled\]" value="1"\s+checked=/', $html, 'Off by default (decision V5).' );
		$this->assertMatchesRegularExpression( '/\[placement\]" value="after"\s+checked=/', $html );
		$this->assertMatchesRegularExpression( '/\[items\]\[\]" value="deletions"\s+checked=/', $html, 'Every item is on by default (decision W24).' );
		$this->assertStringContainsString( 'id="nibtrace-badge-label"', $html );
	}

	public function test_only_administrators_with_a_valid_nonce_dismiss_the_welcome_card(): void {
		$page = new SettingsPage( $this->settings() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( SettingsPage::DISMISS_ACTION );
		$this->expect_die( fn() => $page->dismiss_welcome() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = 'not a nonce';
		$this->expect_die( fn() => $page->dismiss_welcome() );

		$this->assertFalse( $this->settings()->get()['welcome_dismissed'] );
		unset( $_REQUEST['_wpnonce'] );
	}

	public function test_other_users_get_nothing(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( '', $this->render() );
	}

	public function test_the_settings_link_is_offered_to_administrators_only(): void {
		$page = new SettingsPage( $this->settings() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$links = $page->add_action_link( array( 'deactivate' => 'Deactivate' ) );
		$this->assertCount( 2, $links );
		$this->assertStringContainsString( 'options-general.php?page=' . SettingsPage::SLUG, (string) reset( $links ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( array( 'deactivate' => 'Deactivate' ), $page->add_action_link( array( 'deactivate' => 'Deactivate' ) ) );
	}

	/**
	 * Runs code that must stop with wp_die().
	 *
	 * @param callable $callback Code to run.
	 */
	private function expect_die( callable $callback ): void {
		try {
			$callback();
			$this->fail( 'wp_die() was expected.' );
		} catch ( \WPDieException $stopped ) {
			$this->assertNotSame( '', $stopped->getMessage() );
		}
	}

	/**
	 * Renders the screen and returns its HTML.
	 */
	private function render(): string {
		ob_start();
		( new SettingsPage( $this->settings() ) )->render();

		return (string) ob_get_clean();
	}
}
