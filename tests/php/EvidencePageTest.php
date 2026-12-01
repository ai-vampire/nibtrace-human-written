<?php
/**
 * Tests for the evidence page that an evidence link opens.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Evidence\AuthorNote;
use Nibtrace\Evidence\Facts;
use Nibtrace\Projection\Projector;
use Nibtrace\Recording\Integrity;
use Nibtrace\Recording\Replay;
use Nibtrace\Sharing\EvidencePage;
use Nibtrace\Sharing\EvidenceView;
use Nibtrace\Sharing\Links;
use Nibtrace\Sharing\RateLimit;
use Nibtrace\Sharing\Resolver;
use Nibtrace\Sharing\TextCheck;

/**
 * @covers \Nibtrace\Sharing\EvidencePage
 * @covers \Nibtrace\Sharing\EvidenceView
 * @covers \Nibtrace\Sharing\EvidenceDocument
 * @covers \Nibtrace\Sharing\RateLimit
 */
final class EvidencePageTest extends TestCase {

	use WritesRecords;

	private const NOW = 1763200000000;

	/**
	 * Author of the post, with a session on it.
	 *
	 * @var int
	 */
	private int $author;

	/**
	 * The post.
	 *
	 * @var int
	 */
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		$this->author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->post_id = self::factory()->post->create(
			array(
				'post_author'  => $this->author,
				'post_status'  => 'draft',
				'post_content' => $this->paragraph( 'Already there.' ),
			)
		);
		$session       = $this->start_session( $this->post_id, $this->author, $this->paragraph( 'Already there.' ), self::NOW );
		$this->type_paragraph( $session, 'Typed by me and nobody else.', self::NOW + 1000 );
		wp_update_post(
			array(
				'ID'           => $this->post_id,
				'post_content' => wp_slash( $this->paragraph( 'Already there.' ) . "\n\n" . $this->paragraph( 'Typed by me and nobody else.' ) ),
			)
		);
	}

	public function test_the_address_is_read_with_plain_and_pretty_permalinks_and_a_static_front_page(): void {
		$token = $this->link()['token'];

		$this->go_to( home_url( '/?' . Links::QUERY_VAR . '=' . $token ) );
		$this->assertSame( $token, get_query_var( Links::QUERY_VAR ) );

		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		$this->go_to( home_url( '/?' . Links::QUERY_VAR . '=' . $token ) );
		$this->assertSame( $token, get_query_var( Links::QUERY_VAR ) );

		$priority = false;
		foreach ( $GLOBALS['wp_filter']['template_redirect']->callbacks as $level => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof EvidencePage ) {
					$priority = $level;
				}
			}
		}
		$this->assertSame( 1, $priority, 'It answers before redirect_canonical() at priority 10.' );
	}

	public function test_every_unavailable_link_gets_the_same_answer_and_writes_nothing(): void {
		$now      = time();
		$page     = $this->page();
		$revoked  = $this->link();
		$expired  = $this->link( 7 );
		$trashed  = $this->link();
		$no_owner = $this->link();
		$this->links()->revoke( $revoked['link']['id'], $now );

		$writes  = 0;
		$counter = static function ( string $query ) use ( &$writes ): string {
			$writes += preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query );
			return $query;
		};
		add_filter( 'query', $counter );
		$unknown = $page->respond( str_repeat( 'a', 64 ), $now, '192.0.2.1' );
		remove_filter( 'query', $counter );
		$this->assertSame( 0, $writes, 'An unknown token writes nothing, not even to the limit.' );

		$answers = array(
			$unknown,
			$page->respond( 'not a token', $now, '192.0.2.1' ),
			$page->respond( $revoked['token'], $now, '192.0.2.1' ),
			$page->respond( $expired['token'], $now + 8 * DAY_IN_SECONDS, '192.0.2.1' ),
		);
		wp_trash_post( $this->post_id );
		$answers[] = $page->respond( $trashed['token'], $now, '192.0.2.1' );
		wp_untrash_post( $this->post_id );
		$this->store()->delete_user_sessions_of_post( $this->post_id, $this->author );
		$answers[] = $page->respond( $no_owner['token'], $now, '192.0.2.1' );

		foreach ( $answers as $answer ) {
			$this->assertSame( 404, $answer['status'] );
			$this->assertSame( $unknown['headers'], $answer['headers'] );
			$this->assertSame( $this->document( $page, $unknown['view'] ), $this->document( $page, $answer['view'] ) );
		}
		$this->assertStringContainsString( 'This evidence link is not available', $this->document( $page, $unknown['view'] ) );
		$revoked_row = $this->links()->find( $revoked['link']['id'] );
		$this->assertNotNull( $revoked_row );
		$this->assertNull( $revoked_row['last_opened_at'], 'An unavailable link records no opening.' );
	}

	public function test_an_available_link_shows_the_evidence_with_the_privacy_headers_and_records_the_opening(): void {
		$created = $this->link( 30 );
		$page    = $this->page();

		$answer = $page->respond( $created['token'], time(), '192.0.2.1' );

		$this->assertSame( 200, $answer['status'] );
		$this->assertSame( 'private, no-store, max-age=0', $answer['headers']['Cache-Control'] );
		$this->assertSame( 'no-referrer', $answer['headers']['Referrer-Policy'] );
		$this->assertSame( 'noindex, nofollow', $answer['headers']['X-Robots-Tag'] );
		$evidence = $answer['view']['evidence'];
		$this->assertNotNull( $evidence );
		$this->assertSame( 'Draft, not published', $evidence['state'] );
		$this->assertSame( array( 'Words', '8' ), array_values( $evidence['fingerprint'][0] ) );
		$this->assertSame( '63% (23 characters)', $evidence['facts'][0]['value'] );
		$this->assertStringStartsWith( 'Not judged yet', $evidence['tier'] );
		$this->assertSame( '', $evidence['others'] );
		$this->assertStringStartsWith( 'This link works until ', $evidence['expiry'] );
		$this->assertNotNull( $this->links()->find( $created['link']['id'] )['last_opened_at'] ?? null );

		$html = $this->document( $page, $answer['view'] );
		$this->assertStringContainsString( '<meta name="robots" content="noindex, nofollow">', $html );
		$this->assertMatchesRegularExpression( '/<html lang="[^"]+" dir="ltr">/', $html );
		$this->assertSame( 1, substr_count( $html, '<link ' ), 'Only the plugin\'s stylesheet.' );
		$this->assertStringContainsString( "id='" . EvidencePage::STYLE . "-css'", $html );
		$this->assertSame( 2, substr_count( $html, '<script' ), 'The text check data and its script, nothing else.' );
		$this->assertStringContainsString( '<script id="nibtrace-evidence-data" type="application/json">', $html );
		$this->assertMatchesRegularExpression( '#<script id="' . EvidencePage::SCRIPT . '-js" src="[^"]+/nibtrace-human-written/build/evidence\.js\?ver=[0-9a-f]+"></script>#', $html );
	}

	public function test_the_document_escapes_what_it_shows(): void {
		$this->db()->update( $this->db()->posts, array( 'post_title' => '<script>alert(1)</script> & co' ), array( 'ID' => $this->post_id ) );
		clean_post_cache( $this->post_id );
		update_post_meta( $this->post_id, AuthorNote::META_KEY, wp_slash( "Under <200 words.\nDrafted on paper." ) );
		$page = $this->page();

		$html = $this->document( $page, $page->respond( $this->link()['token'], time(), '' )['view'] );

		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt; &amp; co', $html );
		$this->assertStringContainsString( "Under &lt;200 words.\nDrafted on paper.", $html );
	}

	public function test_the_link_to_evidence_elsewhere_is_shown_safely(): void {
		AuthorNote::save_link( $this->post_id, 'https://example.test/draft?a=1&b=<2>' );
		$page = $this->page();

		$html = $this->document( $page, $page->respond( $this->link()['token'], time(), '' )['view'] );

		$this->assertStringContainsString( '<a href="https://example.test/draft?a=1&#038;b=2" rel="noopener noreferrer nofollow">https://example.test/draft?a=1&amp;b=2</a>', $html, 'Stored without the angle brackets, escaped where shown.' );
		$this->assertStringNotContainsString( '<2>', $html );
	}

	public function test_a_post_with_other_peoples_sessions_says_that_the_facts_cover_the_whole_post(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->start_session( $this->post_id, $editor, get_post_field( 'post_content', $this->post_id ), self::NOW + 60000 );
		$page = $this->page();

		$evidence = $page->respond( $this->link()['token'], time(), '' )['view']['evidence'];

		$this->assertNotNull( $evidence );
		$this->assertSame( 'The record also holds the sessions of 1 other person. The facts and the tier cover the whole post.', $evidence['others'] );
	}

	public function test_an_address_that_asks_too_often_is_told_to_wait(): void {
		$page  = $this->page( 2 );
		$token = $this->link()['token'];
		for ( $i = 0; $i < 5; $i++ ) {
			$page->respond( str_repeat( 'b', 64 ), time(), '192.0.2.7' );
		}

		$this->assertSame( 200, $page->respond( $token, time(), '192.0.2.7' )['status'], 'Unknown tokens did not count.' );
		$this->assertSame( 200, $page->respond( $token, time(), '192.0.2.7' )['status'] );
		$limited = $page->respond( $token, time(), '192.0.2.7' );

		$this->assertSame( 429, $limited['status'] );
		$this->assertSame( '600', $limited['headers']['Retry-After'] );
		$this->assertSame( 200, $page->respond( $token, time(), '192.0.2.8' )['status'], 'Another address is not limited.' );
		$this->assertSame( 200, $page->respond( $token, time() + 600, '192.0.2.7' )['status'], 'The window ends.' );
	}

	/**
	 * Creates a link on the test post.
	 *
	 * @param int|null $expires_in_days Days until it expires.
	 * @return array<mixed>
	 */
	private function link( ?int $expires_in_days = null ): array {
		return $this->links()->create( $this->post_id, $this->author, $expires_in_days, false, time() );
	}

	/**
	 * Prints a document and returns it.
	 *
	 * @param EvidencePage         $page Page.
	 * @param array<string, mixed> $view What it shows.
	 */
	private function document( EvidencePage $page, array $view ): string {
		// A request prints one document; WordPress prints a stylesheet or script once per request.
		$GLOBALS['wp_styles']  = new \WP_Styles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh queue for each document, as each request has.
		$GLOBALS['wp_scripts'] = new \WP_Scripts(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh queue for each document, as each request has.
		ob_start();
		$page->print_document( $view );

		return (string) ob_get_clean();
	}

	/**
	 * The page.
	 *
	 * @param int $limit Pages answered per address in the window.
	 */
	private function page( int $limit = 60 ): EvidencePage {
		$sessions = $this->sessions();

		return new EvidencePage(
			new Resolver( $this->links(), $this->store() ),
			$this->links(),
			new EvidenceView(
				new Facts( $this->store(), $sessions, new Projector(), new Replay() ),
				$this->deletions(),
				new Integrity( $this->store(), $sessions ),
				new Projector(),
				new TextCheck( new Projector() )
			),
			new RateLimit( 'test-' . $limit . '-' . wp_rand(), $limit )
		);
	}

	/**
	 * Evidence links.
	 */
	private function links(): Links {
		return new Links( $this->db(), $this->schema() );
	}
}
