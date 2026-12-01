<?php
/**
 * Tests for the suggested privacy policy text.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Privacy\PolicyText;

/**
 * @covers \Nibtrace\Privacy\PolicyText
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

	public function test_the_text_names_what_evidence_links_show_and_what_their_visitors_leave(): void {
		$html = ( new PolicyText() )->content();

		$this->assertStringContainsString( 'anyone who holds the link can open a page', $html );
		$this->assertStringContainsString( 'shows text you deleted later and, while the post is not public, text the public cannot see', $html );
		$this->assertStringContainsString( 'a keyed hash of their IP address', $html );
		$this->assertStringContainsString( 'If this site shows the writing record badge, readers of the posts you write in see a summary of their record', $html );
		$this->assertStringContainsString( 'You can hide the badge on any post.', $html );
		$this->assertStringContainsString( 'The address itself is not stored.', $html );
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
