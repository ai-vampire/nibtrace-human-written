<?php
/**
 * Tests for the writing record in WordPress's personal data export.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Privacy\PersonalDataExporter;
use WrittenByHuman\Settings\Preferences;

/**
 * @covers \WrittenByHuman\Privacy\PersonalDataExporter
 * @covers \WrittenByHuman\Recording\Store::sessions_of_user
 * @covers \WrittenByHuman\Settings\Preferences::has_stored
 */
final class PersonalDataExporterTest extends TestCase {

	use WritesRecords;

	private const NOW = 1763200000000;

	/**
	 * The author whose data is exported.
	 *
	 * @var \WP_User
	 */
	private \WP_User $author;

	public function set_up(): void {
		parent::set_up();
		$this->author = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
	}

	public function test_the_exporter_is_registered_with_wordpress(): void {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );

		$this->assertArrayHasKey( PersonalDataExporter::ID, $exporters );
		$this->assertSame( 'Written by Human writing record', $exporters[ PersonalDataExporter::ID ]['exporter_friendly_name'] );
		$this->assertIsCallable( $exporters[ PersonalDataExporter::ID ]['callback'] );
	}

	public function test_an_unknown_address_exports_nothing(): void {
		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			$this->exporter()->export( 'nobody@example.test', 1 )
		);
	}

	public function test_the_first_page_holds_the_preferences_and_a_summary_of_each_session(): void {
		$this->preferences()->update(
			$this->author->ID,
			array(
				'accept_recording_notice' => Preferences::RECORDING_NOTICE,
				'recording'               => true,
			)
		);
		$titled  = $this->post( 'Notes <200 & "more" %ab' );
		$session = $this->start_session( $titled, $this->author->ID, $this->paragraph( 'Already there.' ), self::NOW );
		$this->type_paragraph( $session, 'Typed.', self::NOW + 1000 );
		$this->assertTrue( $this->sessions()->close( $session, 1, null, self::NOW + 2000 ) );
		$untitled = $this->post( '' );
		$this->start_session( $untitled, $this->author->ID, $this->paragraph( 'Already there.' ), self::NOW + 60000 );

		$result = $this->exporter()->export( $this->author->user_email, 1 );

		$this->assertTrue( $result['done'] );
		$this->assertSame( array( 'written-by-human-preferences', 'written-by-human-sessions', 'written-by-human-sessions' ), array_column( $result['data'], 'group_id' ), 'No change log is exported.' );

		$preferences = $this->shown( $result['data'][0] );
		$this->assertSame( 'On', $preferences['Recording'] );
		$this->assertMatchesRegularExpression( '/^Version 1, accepted \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $preferences['Recording notice'] );
		$this->assertSame( 'Not accepted', $preferences['Rhythm notice'] );

		$this->assertSame( 'written-by-human-session-' . $session['id'], $result['data'][1]['item_id'] );
		$this->assertSame(
			array(
				'Post'                     => 'Notes <200 & "more" %ab (post ' . $titled . ')',
				'Started'                  => '2025-11-15 09:46:40 UTC',
				'Ended'                    => '2025-11-15 09:46:42 UTC',
				'Active writing time'      => '1 s',
				'Recorded changes'         => '1',
				'Recording notice version' => '1',
			),
			$this->shown( $result['data'][1] ),
			'The title survives the HTML export as written.'
		);

		$open = $this->shown( $result['data'][2] );
		$this->assertSame( '(no title) (post ' . $untitled . ')', $open['Post'] );
		$this->assertSame( 'Still open', $open['Ended'] );
		$this->assertSame( '0', $open['Recorded changes'] );
	}

	public function test_sessions_come_in_pages_without_the_preferences_when_none_are_stored(): void {
		$post_id = $this->post( 'Many sessions' );
		for ( $i = 0; $i <= PersonalDataExporter::SESSIONS_PER_PAGE; $i++ ) {
			$this->store()->create_session( $post_id, $this->author->ID, null, 1, str_repeat( '0', 64 ), gmdate( 'Y-m-d H:i:s', 1763200000 + $i ) );
		}

		$first  = $this->exporter()->export( $this->author->user_email, 1 );
		$second = $this->exporter()->export( $this->author->user_email, 2 );

		$this->assertFalse( $first['done'] );
		$this->assertCount( PersonalDataExporter::SESSIONS_PER_PAGE, $first['data'] );
		$this->assertTrue( $second['done'] );
		$this->assertCount( 1, $second['data'] );
		$this->assertSame( array( 'written-by-human-sessions' ), array_unique( array_column( $first['data'], 'group_id' ) ) );
	}

	public function test_durations_read_in_hours_minutes_and_seconds(): void {
		$post_id = $this->post( 'Long' );
		$session = $this->store()->create_session( $post_id, $this->author->ID, null, 1, str_repeat( '0', 64 ), '2026-11-16 10:00:00' );
		$this->store()->save_checkpoint( $session, '{}', 3723000 );
		$minutes = $this->store()->create_session( $post_id, $this->author->ID, null, 1, str_repeat( '0', 64 ), '2026-11-16 12:00:00' );
		$this->store()->save_checkpoint( $minutes, '{}', 125000 );

		$data = $this->exporter()->export( $this->author->user_email, 1 )['data'];

		$this->assertSame( '1 h 2 min', $this->shown( $data[0] )['Active writing time'] );
		$this->assertSame( '2 min 5 s', $this->shown( $data[1] )['Active writing time'] );
	}

	/**
	 * What the export file shows for an item: each value as WordPress filters it into the HTML
	 * report, read back as text.
	 *
	 * @param array<mixed> $item Exported item.
	 * @return array<string, string>
	 */
	private function shown( array $item ): array {
		$shown = array();
		foreach ( $item['data'] as $datum ) {
			$shown[ $datum['name'] ] = html_entity_decode( wp_kses( $datum['value'], 'personal_data_export' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		return $shown;
	}

	/**
	 * Creates a post of the author with a title stored as given, past the title filters.
	 *
	 * @param string $title Title.
	 */
	private function post( string $title ): int {
		$post_id = self::factory()->post->create( array( 'post_author' => $this->author->ID ) );
		$this->db()->update( $this->db()->posts, array( 'post_title' => $title ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );

		return $post_id;
	}

	/**
	 * The exporter.
	 */
	private function exporter(): PersonalDataExporter {
		return new PersonalDataExporter( $this->store(), $this->preferences() );
	}
}
