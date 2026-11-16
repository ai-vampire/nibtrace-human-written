<?php
/**
 * Tests for the site settings.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Settings\Settings;

/**
 * @covers \WrittenByHuman\Settings\Settings
 */
final class SettingsTest extends TestCase {

	public function test_a_new_site_records_posts_and_pages_and_keeps_data(): void {
		delete_option( Settings::OPTION );

		$this->assertSame(
			array(
				'post_types'               => array( 'post', 'page' ),
				'delete_data_on_uninstall' => false,
				'welcome_dismissed'        => false,
			),
			$this->settings()->get()
		);
	}

	public function test_a_malformed_stored_value_falls_back_to_valid_settings(): void {
		remove_all_filters( 'sanitize_option_' . Settings::OPTION );
		update_option(
			Settings::OPTION,
			array(
				'post_types'               => array( 'post', 7, 'Bad Type', '', 'post' ),
				'delete_data_on_uninstall' => 'yes',
				'unknown'                  => true,
			)
		);

		$this->assertSame(
			array(
				'post_types'               => array( 'post' ),
				'delete_data_on_uninstall' => false,
				'welcome_dismissed'        => false,
			),
			$this->settings()->get()
		);

		update_option( Settings::OPTION, 'not an array' );
		$this->assertSame( $this->settings()->defaults(), $this->settings()->get() );
	}

	public function test_sanitize_keeps_only_post_types_that_can_be_recorded(): void {
		$sanitized = $this->settings()->sanitize(
			array(
				'post_types'               => array( '', 'post', 'attachment', 'no_such_type', 'Post', 'page', 'post' ),
				'delete_data_on_uninstall' => '1',
				'extra'                    => 'dropped',
			)
		);

		$this->assertSame(
			array(
				'post_types'               => array( 'post', 'page' ),
				'delete_data_on_uninstall' => true,
				'welcome_dismissed'        => false,
			),
			$sanitized
		);
	}

	public function test_saving_the_form_keeps_a_dismissed_welcome_card_away(): void {
		$settings = $this->settings();
		$settings->dismiss_welcome();

		update_option(
			Settings::OPTION,
			array(
				'post_types'               => array( 'page' ),
				'delete_data_on_uninstall' => true,
			)
		);

		$this->assertTrue( $settings->get()['welcome_dismissed'], 'The form never sends the key.' );
		$this->assertSame( array( 'page' ), $settings->get()['post_types'] );
	}

	public function test_dismissing_the_welcome_card_changes_no_other_setting(): void {
		update_option(
			Settings::OPTION,
			array(
				'post_types'               => array( 'page' ),
				'delete_data_on_uninstall' => true,
			)
		);

		$this->settings()->dismiss_welcome();

		$this->assertSame(
			array(
				'post_types'               => array( 'page' ),
				'delete_data_on_uninstall' => true,
				'welcome_dismissed'        => true,
			),
			get_option( Settings::OPTION )
		);
	}

	public function test_a_form_with_every_box_cleared_saves_an_empty_list(): void {
		$sanitized = $this->settings()->sanitize( array( 'post_types' => array( '' ) ) );

		$this->assertSame( array(), $sanitized['post_types'] );
		$this->assertFalse( $sanitized['delete_data_on_uninstall'] );
	}

	public function test_update_option_goes_through_the_registered_sanitiser(): void {
		update_option(
			Settings::OPTION,
			array(
				'post_types'               => array( 'page', 'no_such_type' ),
				'delete_data_on_uninstall' => true,
			)
		);

		$this->assertSame(
			array(
				'post_types'               => array( 'page' ),
				'delete_data_on_uninstall' => true,
				'welcome_dismissed'        => false,
			),
			get_option( Settings::OPTION )
		);
	}

	public function test_recorded_post_types_skips_types_that_are_no_longer_registered(): void {
		remove_all_filters( 'sanitize_option_' . Settings::OPTION );
		update_option( Settings::OPTION, array( 'post_types' => array( 'post', 'removed_type' ) ) );

		$this->assertSame( array( 'post' ), $this->settings()->recorded_post_types() );
	}

	public function test_custom_post_types_need_editor_support_and_a_rest_route(): void {
		register_post_type(
			'wbh_story',
			array(
				'show_ui'      => true,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor' ),
			)
		);
		register_post_type(
			'wbh_classic',
			array(
				'show_ui'      => true,
				'show_in_rest' => false,
				'supports'     => array( 'title', 'editor' ),
			)
		);

		$names = wp_list_pluck( $this->settings()->available_post_types(), 'name' );

		$this->assertContains( 'wbh_story', $names );
		$this->assertContains( 'post', $names );
		$this->assertNotContains( 'wbh_classic', $names );
		$this->assertNotContains( 'attachment', $names );
		$this->assertNotContains( 'wp_block', $names, 'Patterns hold no writing to record.' );
		$this->assertNotContains( 'wp_navigation', $names );

		_unregister_post_type( 'wbh_story' );
		_unregister_post_type( 'wbh_classic' );
	}
}
