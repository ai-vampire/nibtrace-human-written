<?php
/**
 * Tests for the facts of saved content.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Evidence\Facts;
use WrittenByHuman\Projection\Projector;
use WrittenByHuman\Recording\Deletions;
use WrittenByHuman\Recording\Payload;
use WrittenByHuman\Recording\Replay;
use WrittenByHuman\Recording\Sessions;
use WrittenByHuman\Recording\Store;

/**
 * @covers \WrittenByHuman\Evidence\Facts
 * @covers \WrittenByHuman\Evidence\EvidenceFeature::forget_facts_of
 * @covers \WrittenByHuman\Recording\RecordingFeature::delete_record_of
 * @covers \WrittenByHuman\Recording\Store::delete_post_record
 */
final class FactsTest extends TestCase {

	private const NOW = 1763200000000;

	/**
	 * Author of the post, without unfiltered_html.
	 *
	 * @var int
	 */
	private int $author;

	public function set_up(): void {
		parent::set_up();
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
	}

	public function test_saved_text_takes_the_origins_of_the_record(): void {
		$post_id = $this->post( $this->paragraph( 'Already there.' ) );
		$this->record( $post_id, 'Typed by me.' );
		$this->save( $post_id, $this->paragraph( 'Already there.' ) . "\n\n" . $this->paragraph( 'Typed by me.' ) );

		$facts = $this->facts()->of_post( $this->get( $post_id ) );

		$this->assertSame(
			array(
				'typed'        => 10,
				'pasted'       => 0,
				'unattributed' => 0,
				'unrecorded'   => 13,
			),
			$facts['counts']
		);
		$this->assertSame( 1, $facts['sessions'] );
		$this->assertSame( 1, $facts['changed_sessions'] );
		$this->assertSame( 1, $facts['contributors'] );
		$this->assertSame( 1000, $facts['active_ms'] );
		$this->assertSame( '2025-11-15T09:46:41Z', $facts['last_at'] );
	}

	public function test_a_post_without_sessions_leaves_no_cached_facts(): void {
		$post_id = $this->post( $this->paragraph( 'Already there.' ) );

		$facts = $this->facts()->of_post( $this->get( $post_id ) );

		$this->assertSame( 0, $facts['sessions'] );
		$this->assertSame( 13, $facts['counts']['unrecorded'] );
		$this->assertSame( array(), get_post_meta( $post_id, Facts::META_KEY, false ) );
	}

	public function test_text_changed_outside_the_recorder_counts_as_unrecorded(): void {
		$post_id = $this->post( $this->paragraph( 'Already there.' ) );
		$this->record( $post_id, 'Typed by me.' );
		$this->save( $post_id, $this->paragraph( 'Already there.' ) . "\n\n" . $this->paragraph( 'Typed by me. Edited outside.' ) );

		$facts = $this->facts()->of_post( $this->get( $post_id ) );

		$this->assertSame( 10, $facts['counts']['typed'], 'The shared start keeps its origin.' );
		$this->assertSame( 13 + 14, $facts['counts']['unrecorded'], '"Edited outside." adds 14 countable characters.' );
	}

	public function test_the_cache_holds_until_the_saved_content_or_the_record_changes(): void {
		$post_id  = $this->post( $this->paragraph( 'Already there.' ) );
		$sessions = $this->sessions();
		$session  = $this->record( $post_id, 'Typed by me.' );
		$this->save( $post_id, $this->paragraph( 'Already there.' ) . "\n\n" . $this->paragraph( 'Typed by me.' ) );
		$facts = $this->facts();
		$facts->of_post( $this->get( $post_id ) );

		$cached                    = json_decode( (string) get_post_meta( $post_id, Facts::META_KEY, true ), true );
		$cached['counts']['typed'] = 999;
		update_post_meta( $post_id, Facts::META_KEY, wp_slash( (string) wp_json_encode( $cached ) ) );
		$this->assertSame( 999, $facts->of_post( $this->get( $post_id ) )['counts']['typed'], 'Unchanged inputs: the cache answers.' );

		$this->save( $post_id, $this->paragraph( 'Already there.' ) . "\n\n" . $this->paragraph( 'Typed by me!' ) );
		$this->assertSame( 9, $facts->of_post( $this->get( $post_id ) )['counts']['typed'], 'A new save: computed again.' );

		$cached                    = json_decode( (string) get_post_meta( $post_id, Facts::META_KEY, true ), true );
		$cached['counts']['typed'] = 999;
		update_post_meta( $post_id, Facts::META_KEY, wp_slash( (string) wp_json_encode( $cached ) ) );
		$sessions->append( $session, $this->batch( 2, array( $this->edit( 'c1#0', 12, 0, '!', 'typed' ) ) ), self::NOW + 2000 );
		$this->assertNotSame( 999, $facts->of_post( $this->get( $post_id ) )['counts']['typed'], 'A new batch: computed again.' );
	}

	public function test_kses_on_an_authors_save_adds_no_unrecorded_text(): void {
		// Written by someone with unfiltered_html, so the markup that kses removes for an author is there.
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
		kses_init();
		$start   = '<!-- wp:paragraph -->' . "\n" . '<p>See the <a href="https://example.test/" onclick="alert(1)">source</a> first.</p>' . "\n" . '<!-- /wp:paragraph -->'
			. "\n\n" . '<!-- wp:html -->' . "\n" . '<div><script>var shown = 1;</script><form>Kept text</form></div>' . "\n" . '<!-- /wp:html -->';
		$post_id = self::factory()->post->create(
			array(
				'post_author'  => $this->author,
				'post_content' => wp_slash( $start ),
			)
		);
		$this->assertStringContainsString( 'onclick', $this->get( $post_id )->post_content );

		wp_set_current_user( $this->author );
		kses_init();
		$session = $this->session_for( $post_id, $start );
		$this->sessions()->append( $session, $this->batch( 1, array( $this->insert( 'c1#0', '0#0', 'My own words.', 'typed' ) ) ), self::NOW + 1000 );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( $start . "\n\n" . $this->paragraph( 'My own words.' ) ),
			)
		);
		$saved = $this->get( $post_id )->post_content;
		$this->assertStringNotContainsString( 'onclick', $saved, 'kses rewrote the author\'s save.' );
		$this->assertStringNotContainsString( '<script>', $saved );

		$facts = $this->facts()->of_post( $this->get( $post_id ) );

		$this->assertSame(
			array(
				'typed'        => 11,
				'pasted'       => 0,
				'unattributed' => 0,
				'unrecorded'   => 18,
			),
			$facts['counts'],
			'Only the text that was there before recording is unrecorded.'
		);
	}

	public function test_deleting_a_post_deletes_its_record(): void {
		$post_id = $this->post( $this->paragraph( 'Already there.' ) );
		$this->record( $post_id, 'Typed by me.' );

		wp_delete_post( $post_id, true );

		$this->assertSame( array(), $this->store()->sessions_of_post( $post_id ) );
	}

	public function test_text_another_contributor_inherited_keeps_its_origin_after_the_writer_deletes_their_record(): void {
		$post_id = $this->post( $this->paragraph( 'Already there.' ) );
		$this->record( $post_id, 'Typed by A.' );
		$content = $this->paragraph( 'Already there.' ) . "\n\n" . $this->paragraph( 'Typed by A.' );
		$this->save( $post_id, $content );
		$other = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertIsArray( $this->sessions()->start( $post_id, $other, $content, 1, self::NOW + 60000 ) );
		$facts = $this->facts();
		$this->assertSame( 2, $facts->of_post( $this->get( $post_id ) )['sessions'] );

		( new Deletions( $this->store() ) )->delete_user_sessions_of_post( $post_id, $this->author, self::NOW + 120000 );

		$this->assertSame( '', get_post_meta( $post_id, Facts::META_KEY, true ), 'The facts that counted the deleted sessions are dropped at once.' );
		$after = $facts->of_post( $this->get( $post_id ) );
		$this->assertSame( 1, $after['sessions'] );
		$this->assertSame( 9, $after['counts']['typed'], 'Decision W15: the later session recorded the origin in its own chain.' );
	}

	/**
	 * Creates the author's post.
	 *
	 * @param string $content Serialised blocks.
	 */
	private function post( string $content ): int {
		return self::factory()->post->create(
			array(
				'post_author'  => $this->author,
				'post_content' => $content,
			)
		);
	}

	/**
	 * Records a session that types one new paragraph after the first unit.
	 *
	 * @param int    $post_id Post.
	 * @param string $text    Typed paragraph.
	 * @return array<mixed> The session row.
	 */
	private function record( int $post_id, string $text ): array {
		$session = $this->session_for( $post_id, $this->get( $post_id )->post_content );
		$this->sessions()->append( $session, $this->batch( 1, array( $this->insert( 'c1#0', '0#0', $text, 'typed' ) ) ), self::NOW + 1000 );

		return $session;
	}

	/**
	 * Starts a session.
	 *
	 * @param int    $post_id Post.
	 * @param string $content Start content.
	 * @return array<mixed> The session row.
	 */
	private function session_for( int $post_id, string $content ): array {
		$started = $this->sessions()->start( $post_id, $this->author, $content, 1, self::NOW );
		$this->assertIsArray( $started );
		$session = $this->store()->session( $started['session'] );
		$this->assertNotNull( $session );

		return $session;
	}

	/**
	 * Saves new content.
	 *
	 * @param int    $post_id Post.
	 * @param string $content Serialised blocks.
	 */
	private function save( int $post_id, string $content ): void {
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => wp_slash( $content ),
			)
		);
	}

	/**
	 * Reads a post that must exist.
	 *
	 * @param int $post_id Post.
	 */
	private function get( int $post_id ): \WP_Post {
		$post = get_post( $post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );

		return $post;
	}

	/**
	 * Facts service.
	 */
	private function facts(): Facts {
		return new Facts( $this->store(), $this->sessions(), new Projector(), new Replay() );
	}

	/**
	 * Session service.
	 */
	private function sessions(): Sessions {
		return new Sessions( $this->store(), new Projector(), new Replay(), new Payload() );
	}

	/**
	 * Database access.
	 */
	private function store(): Store {
		return new Store( $this->db(), $this->schema() );
	}

	/**
	 * Serialised paragraph block.
	 *
	 * @param string $text Text.
	 */
	private function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>" . esc_html( $text ) . "</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * An insert op with one origin.
	 *
	 * @param string      $id     Unit id.
	 * @param string|null $after  Anchor.
	 * @param string      $text   Text.
	 * @param string      $origin Origin.
	 * @return array<string, mixed>
	 */
	private function insert( string $id, ?string $after, string $text, string $origin ): array {
		return array(
			'op'       => 'insert',
			'id'       => $id,
			'after'    => $after,
			'text'     => $text,
			'excluded' => false,
			'runs'     => array( array( mb_strlen( $text ), $origin ) ),
		);
	}

	/**
	 * An edit op with one origin.
	 *
	 * @param string $id     Unit id.
	 * @param int    $at     Position.
	 * @param int    $del    Deleted code points.
	 * @param string $ins    Inserted text.
	 * @param string $origin Origin.
	 * @return array<string, mixed>
	 */
	private function edit( string $id, int $at, int $del, string $ins, string $origin ): array {
		return array(
			'op'   => 'edit',
			'id'   => $id,
			'at'   => $at,
			'del'  => $del,
			'ins'  => $ins,
			'runs' => array( array( mb_strlen( $ins ), $origin ) ),
		);
	}

	/**
	 * Batch JSON with one sample whose typing events carry its typed text.
	 *
	 * @param int                $seq Sequence number.
	 * @param list<array<mixed>> $ops Ops.
	 */
	private function batch( int $seq, array $ops ): string {
		$typed = 0;
		foreach ( $ops as $op ) {
			$text   = (string) ( $op['ins'] ?? $op['text'] ?? '' );
			$typed += 'typed' === $op['runs'][0][1] ? mb_strlen( (string) preg_replace( '/\s/u', '', $text ) ) : 0;
		}

		return (string) wp_json_encode(
			array(
				'seq'     => $seq,
				'samples' => array(
					array(
						't'   => self::NOW,
						'ops' => $ops,
						'ev'  => array(
							'typedEvents' => 1,
							'typedChars'  => $typed,
						),
					),
				),
			)
		);
	}
}
