<?php
/**
 * Tests that the editor script loads only where writing is recorded.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Recording\EditorAssets;
use WrittenByHuman\Settings\Settings;

use const WrittenByHuman\PLUGIN_FILE;

/**
 * @covers \WrittenByHuman\Recording\EditorAssets
 */
final class EditorAssetsTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		$this->assertFileExists( dirname( PLUGIN_FILE ) . '/build/editor.asset.php', 'Build the editor script first: npm run build.' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
	}

	public function tear_down(): void {
		wp_dequeue_script( EditorAssets::HANDLE );
		wp_deregister_script( EditorAssets::HANDLE );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_the_post_editor_of_a_recorded_type_gets_the_script_and_its_settings(): void {
		set_current_screen( 'post' );

		( new EditorAssets( new Settings() ) )->enqueue();

		$this->assertTrue( wp_script_is( EditorAssets::HANDLE, 'enqueued' ) );
		$inline = implode( '', (array) wp_scripts()->get_data( EditorAssets::HANDLE, 'before' ) );
		$this->assertStringContainsString( 'window.writtenByHuman = ', $inline );
		$this->assertStringContainsString( '"user":' . get_current_user_id(), $inline );
		$this->assertStringContainsString( 'written-by-human/v1/', $inline );
		$this->assertStringContainsString( '"nonce":"', $inline );
	}

	public function test_other_screens_and_unrecorded_types_get_nothing(): void {
		set_current_screen( 'edit-post' );
		( new EditorAssets( new Settings() ) )->enqueue();
		$this->assertFalse( wp_script_is( EditorAssets::HANDLE, 'enqueued' ), 'The posts list is not an editor.' );

		update_option( Settings::OPTION, array( 'post_types' => array( 'page' ) ) );
		set_current_screen( 'post' );
		( new EditorAssets( new Settings() ) )->enqueue();
		$this->assertFalse( wp_script_is( EditorAssets::HANDLE, 'enqueued' ), 'Posts are not recorded on this site.' );
	}
}
