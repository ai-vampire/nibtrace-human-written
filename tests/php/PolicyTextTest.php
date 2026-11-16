<?php
/**
 * Tests for the suggested privacy policy text.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Privacy\PolicyText;

/**
 * @covers \WrittenByHuman\Privacy\PolicyText
 */
final class PolicyTextTest extends TestCase {

	public function test_the_text_follows_the_policy_guide_conventions(): void {
		$html = ( new PolicyText() )->content();

		$this->assertStringStartsWith( '<p class="privacy-policy-tutorial">', $html );
		$this->assertStringContainsString( '<strong class="privacy-policy-tutorial">Suggested text:</strong>', $html );
		$this->assertStringContainsString( 'employee monitoring', $html );
		$this->assertStringContainsString( 'the full change log of your sessions is provided on request', $html );
		$this->assertSame( $html, wp_kses_post( $html ), 'Nothing but plain paragraphs.' );
	}

	public function test_the_text_is_offered_when_the_admin_starts(): void {
		$offered = false;
		foreach ( $GLOBALS['wp_filter']['admin_init']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$offered = $offered || ( is_array( $callback['function'] ) && $callback['function'][0] instanceof PolicyText && 'add' === $callback['function'][1] );
			}
		}

		$this->assertTrue( $offered );
	}
}
