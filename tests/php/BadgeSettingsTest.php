<?php
/**
 * Tests for the reader badge's settings.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Badge\BadgeSettings;
use Nibtrace\Settings\Settings;

/**
 * @covers \Nibtrace\Badge\BadgeSettings
 */
final class BadgeSettingsTest extends TestCase {

	public function test_a_new_site_shows_no_badge_and_would_show_everything_after_posts(): void {
		$this->assertSame(
			array(
				'enabled'     => false,
				'placement'   => 'after',
				'post_types'  => array( 'post' ),
				'notice_from' => 'writers',
				'items'       => BadgeSettings::ITEMS,
				'label'       => '',
			),
			$this->badge_settings()->get(),
			'Everyone who wrote in a post must have accepted the notice (decision W28).'
		);
	}

	public function test_update_option_keeps_only_known_values(): void {
		update_option(
			BadgeSettings::OPTION,
			array(
				'enabled'     => '1',
				'placement'   => 'sideways',
				'post_types'  => array( 'post', 'attachment', 'no_such_type', 'Bad Type' ),
				'notice_from' => 'nobody',
				'items'       => array( 'deletions', 'typed', 'secret', array( 'nested' ) ),
				'label'       => '<b>How</b> this was written ' . str_repeat( 'x', 80 ),
				'extra'       => 'dropped',
			)
		);

		$stored = get_option( BadgeSettings::OPTION );

		$this->assertIsArray( $stored );
		$this->assertTrue( $stored['enabled'] );
		$this->assertSame( 'after', $stored['placement'] );
		$this->assertSame( 'writers', $stored['notice_from'] );
		$this->assertSame( array( 'post' ), $stored['post_types'] );
		$this->assertSame( array( 'typed', 'deletions' ), $stored['items'], 'Known items only, in the order the badge shows them.' );
		$this->assertSame( BadgeSettings::MAX_LABEL_LENGTH, mb_strlen( $stored['label'] ) );
		$this->assertStringStartsWith( 'How this was written', $stored['label'] );
		$this->assertArrayNotHasKey( 'extra', $stored );
	}

	public function test_a_form_with_every_box_cleared_saves_empty_lists(): void {
		update_option(
			BadgeSettings::OPTION,
			array(
				'post_types' => array( '' ),
				'items'      => array( '' ),
			)
		);

		$this->assertSame( array(), $this->badge_settings()->get()['post_types'] );
		$this->assertSame( array(), $this->badge_settings()->get()['items'] );
	}

	public function test_only_recorded_content_types_can_show_the_badge(): void {
		update_option( Settings::OPTION, array( 'post_types' => array( 'page' ) ) );
		update_option( BadgeSettings::OPTION, array( 'post_types' => array( 'post', 'page' ) ) );

		$this->assertSame( array( 'page' ), $this->badge_settings()->post_types() );
	}

	public function test_the_site_settings_and_the_badge_settings_do_not_reset_each_other(): void {
		update_option( BadgeSettings::OPTION, array( 'enabled' => true ) );

		$this->settings()->dismiss_welcome();
		update_option( Settings::OPTION, array( 'post_types' => array( 'post' ) ) + $this->settings()->get() );

		$this->assertTrue( $this->badge_settings()->get()['enabled'] );
	}

	/**
	 * The badge settings of the test site.
	 */
	private function badge_settings(): BadgeSettings {
		return new BadgeSettings( $this->settings() );
	}
}
