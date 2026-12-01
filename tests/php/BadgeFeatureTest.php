<?php
/**
 * Tests for the reader badge's block registration.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Badge\BadgeFeature;

/**
 * @covers \Nibtrace\Badge\BadgeFeature
 */
final class BadgeFeatureTest extends TestCase {

	public function test_the_block_is_registered_with_its_own_editor_script(): void {
		$block = \WP_Block_Type_Registry::get_instance()->get_registered( BadgeFeature::BLOCK );

		$this->assertInstanceOf( \WP_Block_Type::class, $block );
		$this->assertSame( 3, $block->api_version );
		$this->assertSame( array( BadgeFeature::EDITOR_SCRIPT ), $block->editor_script_handles );
		$this->assertSame( array(), $block->view_script_handles, 'Readers load no script (decision W25).' );
		$this->assertSame( array(), $block->view_script_module_ids );
		$this->assertTrue( is_callable( $block->render_callback ) );

		$script = wp_scripts()->query( BadgeFeature::EDITOR_SCRIPT, 'registered' );
		$this->assertInstanceOf( \_WP_Dependency::class, $script );
		$this->assertStringEndsWith( '/build/badge-editor.js', (string) $script->src );
		$this->assertContains( 'wp-block-editor', $script->deps );
	}

	public function test_site_owners_can_style_one_badge_per_post(): void {
		$block = \WP_Block_Type_Registry::get_instance()->get_registered( BadgeFeature::BLOCK );
		$this->assertInstanceOf( \WP_Block_Type::class, $block );

		$this->assertFalse( $block->supports['multiple'] ?? true );
		$this->assertFalse( $block->supports['html'] ?? true );
		$this->assertTrue( $block->supports['color']['background'] ?? false );
		$this->assertTrue( $block->supports['spacing']['padding'] ?? false );
		$this->assertTrue( $block->supports['typography']['fontSize'] ?? false );
	}
}
