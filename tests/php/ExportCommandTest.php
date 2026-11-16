<?php
/**
 * Tests for the full export of a user's writing record.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Privacy\ExportCommand;
use WrittenByHuman\Settings\Preferences;

/**
 * @covers \WrittenByHuman\Privacy\ExportCommand::records
 */
final class ExportCommandTest extends TestCase {

	use WritesRecords;

	private const NOW = 1763200000000;

	public function test_the_full_export_holds_every_change_of_the_users_own_sessions_in_order(): void {
		$author = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->preferences()->update(
			$author->ID,
			array(
				'accept_recording_notice' => Preferences::RECORDING_NOTICE,
				'recording'               => true,
			)
		);
		$content = $this->paragraph( 'Already there.' );
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => $editor,
				'post_content' => $content,
			)
		);
		$session = $this->start_session( $post_id, $author->ID, $content, self::NOW );
		$this->type_paragraph( $session, 'Typed <200 & "quoted".', self::NOW + 1000 );
		$this->start_session( $post_id, $editor, $content, self::NOW + 60000 );

		$lines = iterator_to_array( ( new ExportCommand( $this->store(), $this->preferences() ) )->records( $author ), false );

		$this->assertSame( array( 'export', 'preferences', 'session', 'change' ), array_column( $lines, 'type' ), 'Only the author\'s session, and no starting text.' );
		$this->assertSame( $author->ID, $lines[0]['user'] );
		$this->assertTrue( $lines[1]['recording'] );
		$this->assertSame( $session['id'], $lines[2]['session'] );
		$this->assertSame( '2025-11-15T09:46:40Z', $lines[2]['started_at'] );
		$this->assertNull( $lines[2]['ended_at'] );
		$this->assertSame( 1, $lines[3]['seq'] );
		$this->assertSame( '2025-11-15T09:46:41Z', $lines[3]['received_at'] );
		$this->assertSame( 'Typed <200 & "quoted".', $lines[3]['data']->samples[0]->ops[0]->text, 'The change as the editor sent it.' );
		foreach ( $lines as $line ) {
			$this->assertIsString( wp_json_encode( $line ) );
		}
	}
}
