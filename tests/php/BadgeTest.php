<?php
/**
 * Tests for what the reader badge shows, where, and the facts it reads.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Badge\BadgeConsent;
use Nibtrace\Badge\BadgeData;
use Nibtrace\Badge\BadgeRenderer;
use Nibtrace\Badge\BadgeSettings;
use Nibtrace\Badge\FactsPriming;
use Nibtrace\Badge\PostBadge;
use Nibtrace\Evidence\Facts;
use Nibtrace\Projection\Projector;
use Nibtrace\Recording\Integrity;
use Nibtrace\Recording\Replay;
use Nibtrace\Settings\Preferences;

/**
 * The placement tests go through the filter and the block as WordPress runs them, with the
 * plugin's own renderer, which starts afresh on each page the tests visit.
 *
 * @covers \Nibtrace\Badge\BadgeData
 * @covers \Nibtrace\Badge\BadgeConsent
 * @covers \Nibtrace\Recording\Store::writers_of_post
 * @covers \Nibtrace\Badge\BadgeRenderer
 * @covers \Nibtrace\Badge\BadgeMarkup
 * @covers \Nibtrace\Badge\FactsPriming
 * @covers \Nibtrace\Evidence\Facts::cached
 */
final class BadgeTest extends TestCase {

	use WritesRecords;

	private const NOW = 1763200000000;

	/**
	 * What every rendered badge contains once.
	 */
	private const BADGE = '<details class="nibtrace-badge__details">';

	/**
	 * The badge block as a post or a template places it.
	 */
	private const BLOCK = '<!-- wp:nibtrace/badge /-->';

	/**
	 * Author of the test post.
	 *
	 * @var int
	 */
	private int $author;

	/**
	 * The test post.
	 *
	 * @var int
	 */
	private int $post_id;

	/**
	 * The author's session.
	 *
	 * @var array<mixed>
	 */
	private array $session;

	public function set_up(): void {
		parent::set_up();
		$this->author  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->post_id = self::factory()->post->create(
			array(
				'post_author'  => $this->author,
				'post_content' => $this->paragraph( 'Already there.' ) . "\n\n" . $this->paragraph( 'Typed by me in the editor.' ),
			)
		);
		$this->session = $this->start_session( $this->post_id, $this->author, $this->paragraph( 'Already there.' ), self::NOW );
		$this->type_paragraph( $this->session, 'Typed by me in the editor.', self::NOW + 1000 );
		// Integrity checks cover closed sessions, as the editor leaves them.
		$this->assertTrue( $this->sessions()->close( $this->session, 1, null, self::NOW + 2000 ) );
		$this->set_badge();
		$this->accept_notice( $this->author, Preferences::RECORDING_NOTICE_WITH_BADGE );
		$this->facts()->of_post( $this->post() );
	}

	public function tear_down(): void {
		wp_unschedule_hook( FactsPriming::HOOK );
		parent::tear_down();
	}

	public function test_a_post_whose_author_was_told_shows_its_facts_without_a_tier(): void {
		$view = $this->data()->of_post( $this->post() );

		$this->assertNotNull( $view );
		$this->assertSame( 'Writing record', $view['label'] );
		$this->assertSame( '', $view['tier'], 'No criteria yet, so no tier line (decision W24).' );
		$this->assertSame(
			array( 'Typed in the editor', 'Pasted', 'Added by tools or of unknown origin', 'Not recorded', 'Time spent writing', 'Writing sessions' ),
			array_column( $view['rows'], 'term' )
		);
		$this->assertSame( '61% (21 characters)', $view['rows'][0]['value'], '21 of the 34 countable characters were typed.' );
		$this->assertSame( array(), $view['notes'] );
	}

	public function test_every_rule_can_hide_the_badge(): void {
		$cases = array(
			'the badge is off'                 => fn() => $this->set_badge( array( 'enabled' => false ) ),
			'posts are not chosen'             => fn() => $this->set_badge( array( 'post_types' => array( 'page' ) ) ),
			'the badge is hidden on the post'  => fn() => PostBadge::set_hidden( $this->post_id, true ),
			'the author saw the first notice'  => fn() => $this->accept_notice( $this->author, Preferences::RECORDING_NOTICE_WITH_BADGE - 1 ),
			'the post needs a password'        => fn() => wp_update_post(
				array(
					'ID'            => $this->post_id,
					'post_password' => 'secret',
				)
			),
			'the text changed after the facts' => fn() => wp_update_post(
				array(
					'ID'           => $this->post_id,
					'post_content' => $this->paragraph( 'Rewritten elsewhere.' ),
				)
			),
			'an integrity check failed'        => fn() => $this->store()->record_check( $this->session['id'], gmdate( 'Y-m-d H:i:s' ), false ),
		);
		foreach ( $cases as $case => $change ) {
			$this->set_up_again();
			$this->assertNotNull( $this->data()->of_post( $this->post() ), $case . ': visible before the change.' );

			$change();

			$this->assertNull( $this->data()->of_post( $this->post() ), $case );
		}
	}

	public function test_by_default_everyone_who_wrote_in_the_post_must_have_accepted_the_notice(): void {
		$co_author = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->accept_notice( $co_author, Preferences::RECORDING_NOTICE_WITH_BADGE - 1 );
		$this->start_session( $this->post_id, $co_author, $this->post()->post_content, self::NOW + 60000 );
		$this->facts()->of_post( $this->post() );

		$this->assertNull( $this->data()->of_post( $this->post() ), 'A co-author accepted only the first notice.' );

		$this->set_badge( array( 'notice_from' => 'author' ) );
		$this->assertNotNull( $this->data()->of_post( $this->post() ), 'The site asks the post\'s author only.' );

		$this->set_badge();
		$this->accept_notice( $co_author, Preferences::RECORDING_NOTICE_WITH_BADGE );
		$this->assertNotNull( $this->data()->of_post( $this->post() ), 'The co-author accepted the current notice.' );

		$this->accept_notice( $this->author, Preferences::RECORDING_NOTICE_WITH_BADGE - 1 );
		$this->set_badge( array( 'notice_from' => 'author' ) );
		$this->assertNull( $this->data()->of_post( $this->post() ), 'The post\'s author is always asked.' );
	}

	public function test_a_post_without_a_changed_session_shows_nothing(): void {
		$other = self::factory()->post->create( array( 'post_author' => $this->author ) );
		$this->start_session( $other, $this->author, '', self::NOW );
		$post = get_post( $other );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$this->facts()->of_post( $post );

		$this->assertNull( $this->data()->of_post( $post ) );
	}

	public function test_what_it_shows_follows_the_settings_and_the_notes_name_nobody(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->start_session( $this->post_id, $editor, $this->post()->post_content, self::NOW + 60000 );
		$this->deletions()->delete_user_sessions_of_post( $this->post_id, $editor, self::NOW + 120000 );
		$third = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->accept_notice( $third, Preferences::RECORDING_NOTICE_WITH_BADGE );
		$this->start_session( $this->post_id, $third, $this->post()->post_content, self::NOW + 180000 );
		$this->set_badge(
			array(
				'items' => array( 'typed', 'contributors', 'deletions' ),
				'label' => 'How this was written',
			)
		);
		$this->facts()->of_post( $this->post() );

		$view = $this->data()->of_post( $this->post() );

		$this->assertNotNull( $view );
		$this->assertSame( 'How this was written', $view['label'] );
		$this->assertSame( array( 'Typed in the editor' ), array_column( $view['rows'], 'term' ) );
		$this->assertSame( array( 'Several people wrote this post.', 'Part of the record was deleted by its author.' ), $view['notes'] );
	}

	public function test_developers_can_hide_the_badge_or_change_what_it_lists_but_not_break_it(): void {
		$hide = static fn(): bool => false;
		add_filter( 'nibtrace_badge_visible', $hide );
		$this->assertNull( $this->data()->of_post( $this->post() ) );
		remove_filter( 'nibtrace_badge_visible', $hide );

		$rename = static function ( array $view ): array {
			$view['label'] = 'Composed here';
			return $view;
		};
		add_filter( 'nibtrace_badge_view', $rename );
		$this->assertSame( 'Composed here', $this->data()->of_post( $this->post() )['label'] ?? null );
		remove_filter( 'nibtrace_badge_view', $rename );

		$break = static fn(): string => 'not a view';
		add_filter( 'nibtrace_badge_view', $break );
		$this->setExpectedIncorrectUsage( 'nibtrace_badge_view' );
		$this->assertSame( 'Writing record', $this->data()->of_post( $this->post() )['label'] ?? null, 'A malformed change is ignored.' );
		remove_filter( 'nibtrace_badge_view', $break );
	}

	public function test_the_badge_goes_before_or_after_the_posts_own_content(): void {
		foreach ( array( 'after', 'before', 'block' ) as $placement ) {
			$this->set_badge( array( 'placement' => $placement ) );

			$html = $this->on_the_posts_page( static fn(): string => self::the_content( get_the_content() ) );

			if ( 'block' === $placement ) {
				$this->assertSame( 0, substr_count( $html, self::BADGE ), 'Only where the block is placed.' );
				continue;
			}
			$this->assertSame( 1, substr_count( $html, self::BADGE ), $placement );
			$this->assertStringContainsString( '<div class="nibtrace-badge nibtrace-badge--placed">', $html );
			$this->assertStringNotContainsString( '<a ', $html, 'The badge contains no link (decision W25).' );
			$this->assertStringNotContainsString( '<script', $html );
			$badge = strpos( $html, self::BADGE );
			$text  = strpos( $html, 'Typed by me in the editor.' );
			if ( 'after' === $placement ) {
				$this->assertGreaterThan( $text, $badge );
			} else {
				$this->assertLessThan( $text, $badge );
			}
		}
	}

	public function test_a_run_of_the_content_that_is_thrown_away_takes_nothing_from_the_page(): void {
		$this->set_badge( array( 'placement' => 'after' ) );
		// A theme that measures the reading time first, then prints the content.
		$twice = static fn(): string => self::the_content( get_the_content() ) . '|' . self::the_content( get_the_content() );

		list( $measured, $printed ) = explode( '|', $this->on_the_posts_page( $twice ) );

		$this->assertSame( 1, substr_count( $measured, self::BADGE ) );
		$this->assertSame( 1, substr_count( $printed, self::BADGE ), 'The printed run keeps its badge.' );

		$this->set_badge( array( 'placement' => 'block' ) );
		$this->place_block_in_the_content();

		list( $measured, $printed ) = explode( '|', $this->on_the_posts_page( $twice ) );

		$this->assertSame( 1, substr_count( $measured, self::BADGE ) );
		$this->assertSame( 1, substr_count( $printed, self::BADGE ), 'The block in the printed run keeps its badge.' );
	}

	public function test_other_text_through_the_filter_gets_no_badge_even_inside_the_posts_own_run(): void {
		$this->set_badge( array( 'placement' => 'after' ) );
		// A plugin that runs the filter over its own note while the content is filtered.
		$with_note = static function ( mixed $content ): string {
			static $inside = false;
			if ( $inside || ! is_string( $content ) ) {
				return is_string( $content ) ? $content : '';
			}
			$inside = true;
			$note   = self::the_content( 'A note from another plugin.' );
			$inside = false;

			return $content . $note;
		};
		add_filter( 'the_content', $with_note, 5 );

		$html = $this->on_the_posts_page( static fn(): string => self::the_content( '<p>Other text.</p>' ) . '|' . self::the_content( get_the_content() ) );

		remove_filter( 'the_content', $with_note, 5 );
		list( $other, $own ) = explode( '|', $html );
		$this->assertSame( 0, substr_count( $other, self::BADGE ), 'Text that is not the post\'s content.' );
		$this->assertSame( 1, substr_count( $own, self::BADGE ) );
		$this->assertGreaterThan( strpos( $own, 'A note from another plugin.' ), strpos( $own, self::BADGE ), 'The badge goes after the whole content.' );
	}

	public function test_a_post_split_into_pages_gets_the_badge_from_the_post_content_block(): void {
		wp_update_post(
			array(
				'ID'           => $this->post_id,
				'post_content' => $this->post()->post_content . "\n\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n\n" . $this->paragraph( 'On the second page.' ),
			)
		);
		$this->facts()->of_post( $this->post() );

		// What the Post Content block of a block theme hands over.
		$html = $this->on_the_posts_page( static fn(): string => self::the_content( str_replace( ']]>', ']]&gt;', get_the_content() . wp_link_pages( array( 'echo' => 0 ) ) ) ) );

		$this->assertStringContainsString( 'post-page-numbers', $html );
		$this->assertSame( 1, substr_count( $html, self::BADGE ) );
	}

	public function test_the_block_shows_the_badge_only_where_the_placement_says_so_and_once_per_page(): void {
		$template = static fn(): string => do_blocks( self::BLOCK ) . do_blocks( self::BLOCK );

		$this->assertSame( '', $this->on_the_posts_page( $template ), 'Placed after the content, the block shows nothing.' );

		$this->set_badge( array( 'placement' => 'block' ) );
		$this->go_to( home_url( '/' ) );
		$this->assertSame( '', do_blocks( self::BLOCK ), 'Not on the home page.' );

		$html = $this->on_the_posts_page( $template );

		$this->assertSame( 1, substr_count( $html, self::BADGE ), 'One badge per page.' );
		$this->assertStringContainsString( '<span class="nibtrace-badge__label">Writing record</span>', $html );
		$this->assertStringContainsString( '<dt>Typed in the editor</dt>', $html );
		$this->assertStringNotContainsString( '<a ', $html, 'The badge contains no link (decision W25).' );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertTrue( wp_style_is( BadgeRenderer::STYLE, 'enqueued' ) );
	}

	public function test_a_block_in_the_content_wins_over_one_in_the_template(): void {
		$this->set_badge( array( 'placement' => 'block' ) );
		$this->place_block_in_the_content();

		$html = $this->on_the_posts_page( static fn(): string => do_blocks( self::BLOCK ) . '|' . self::the_content( get_the_content() ) );

		list( $template, $content ) = explode( '|', $html );
		$this->assertSame( '', $template );
		$this->assertSame( 1, substr_count( $content, self::BADGE ) );
	}

	public function test_the_content_wins_only_on_the_page_that_places_the_block(): void {
		$this->set_badge( array( 'placement' => 'block' ) );
		wp_update_post(
			array(
				'ID'           => $this->post_id,
				'post_content' => $this->post()->post_content . "\n\n<!-- wp:nextpage -->\n<!--nextpage-->\n<!-- /wp:nextpage -->\n\n" . self::BLOCK,
			)
		);
		$this->facts()->of_post( $this->post() );
		$page = static fn(): string => do_blocks( self::BLOCK ) . '|' . self::the_content( get_the_content() );

		list( $template, $content ) = explode( '|', $this->on_the_posts_page( $page ) );

		$this->assertSame( 1, substr_count( $template, self::BADGE ), 'The first page does not place the block, so the template shows it.' );
		$this->assertSame( 0, substr_count( $content, self::BADGE ) );

		list( $template, $content ) = explode( '|', $this->on_the_posts_page( $page, 2 ) );

		$this->assertSame( '', $template );
		$this->assertSame( 1, substr_count( $content, self::BADGE ), 'The second page places it.' );
	}

	public function test_a_block_in_a_synced_pattern_of_the_content_counts_as_the_contents(): void {
		$this->set_badge( array( 'placement' => 'block' ) );
		$pattern = self::factory()->post->create(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:group -->\n<div class=\"wp-block-group\">" . self::BLOCK . "</div>\n<!-- /wp:group -->",
			)
		);
		wp_update_post(
			array(
				'ID'           => $this->post_id,
				'post_content' => $this->post()->post_content . "\n\n<!-- wp:block {\"ref\":" . $pattern . '} /-->',
			)
		);
		$this->facts()->of_post( $this->post() );
		wp_dequeue_style( BadgeRenderer::STYLE );
		$renderer = $this->renderer();

		$html = $this->on_the_posts_page(
			static function () use ( $renderer ): string {
				$renderer->enqueue_style();
				$head = wp_style_is( BadgeRenderer::STYLE, 'enqueued' ) ? 'in the head' : 'late';
				return $head . '|' . do_blocks( self::BLOCK ) . '|' . self::the_content( get_the_content() );
			}
		);

		list( $head, $template, $content ) = explode( '|', $html );
		$this->assertSame( 'in the head', $head, 'The stylesheet is enqueued before the page renders.' );
		$this->assertSame( '', $template );
		$this->assertSame( 1, substr_count( $content, self::BADGE ) );
	}

	public function test_the_badge_escapes_what_it_shows(): void {
		$this->set_badge(
			array(
				'placement' => 'block',
				'label'     => 'Fair & square',
			)
		);
		$hostile = static function ( array $view ): array {
			$view['notes'][] = '<img src=x onerror=alert(1)>';
			return $view;
		};
		add_filter( 'nibtrace_badge_view', $hostile );

		$html = $this->on_the_posts_page( static fn(): string => do_blocks( self::BLOCK ) );

		remove_filter( 'nibtrace_badge_view', $hostile );
		$this->assertStringContainsString( 'Fair &amp; square', $html );
		$this->assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
		$this->assertStringNotContainsString( '<img', $html );
	}

	public function test_the_content_outside_the_posts_own_page_stays_as_it_is(): void {
		$this->go_to( (string) get_permalink( $this->post_id ) );
		$this->assertSame( 0, substr_count( self::the_content( get_the_content( null, false, $this->post_id ) ), self::BADGE ), 'Outside the loop.' );

		$this->go_to( (string) get_feed_link() );
		while ( have_posts() ) {
			the_post();
			$this->assertSame( 0, substr_count( self::the_content( get_the_content() ), self::BADGE ), 'In a feed.' );
		}
	}

	public function test_a_page_works_out_the_badge_once(): void {
		$asked   = 0;
		$counter = static function ( mixed $visible ) use ( &$asked ): mixed {
			++$asked;
			return $visible;
		};
		add_filter( 'nibtrace_badge_visible', $counter );
		$renderer = $this->renderer();

		$this->on_the_posts_page(
			static function () use ( $renderer ): string {
				$renderer->enqueue_style();
				$renderer->note_content( get_the_content() );
				return (string) $renderer->filter_content( '' );
			}
		);

		remove_filter( 'nibtrace_badge_visible', $counter );
		$this->assertSame( 1, $asked, 'The head and the content share one answer.' );
	}

	public function test_the_stylesheet_is_enqueued_in_the_head_only_where_the_badge_will_show(): void {
		$renderer = $this->renderer();
		wp_dequeue_style( BadgeRenderer::STYLE );

		$renderer->enqueue_style();
		$this->assertFalse( wp_style_is( BadgeRenderer::STYLE, 'enqueued' ), 'Not on the home page.' );

		$this->go_to( (string) get_permalink( $this->post_id ) );
		$renderer->enqueue_style();
		$this->assertTrue( wp_style_is( BadgeRenderer::STYLE, 'enqueued' ) );

		wp_dequeue_style( BadgeRenderer::STYLE );
		$this->set_badge( array( 'placement' => 'block' ) );
		$renderer->enqueue_style();
		$this->assertFalse( wp_style_is( BadgeRenderer::STYLE, 'enqueued' ), 'The block is not in the post, and a template block enqueues it when it renders.' );
	}

	public function test_saves_prepare_the_facts_in_the_background_until_the_plugin_is_deactivated(): void {
		$priming = $this->priming();
		wp_update_post(
			array(
				'ID'           => $this->post_id,
				'post_content' => $this->post()->post_content . "\n\n" . $this->paragraph( 'Added by a quick edit.' ),
			)
		);
		$this->assertNull( $this->facts()->cached( $this->post() ), 'The facts no longer describe the saved text.' );
		wp_unschedule_hook( FactsPriming::HOOK );

		$priming->schedule( $this->post_id, $this->post() );
		$priming->schedule( $this->post_id, $this->post() );

		$this->assertIsInt( wp_next_scheduled( FactsPriming::HOOK, array( $this->post_id ) ) );
		$this->assertCount( 1, array_filter( (array) _get_cron_array(), static fn( mixed $event ): bool => is_array( $event ) && isset( $event[ FactsPriming::HOOK ] ) ), 'A burst of saves makes one event.' );
		$priming->prime( $this->post_id );
		$this->assertNotNull( $this->facts()->cached( $this->post() ) );

		$priming->unschedule_all();

		$this->assertFalse( wp_next_scheduled( FactsPriming::HOOK, array( $this->post_id ) ), 'Deactivation removes the events of every post.' );
	}

	public function test_the_hourly_round_prepares_recent_posts_whose_facts_are_not_ready(): void {
		wp_update_post(
			array(
				'ID'           => $this->post_id,
				'post_status'  => 'publish',
				'post_content' => $this->post()->post_content . "\n\n" . $this->paragraph( 'Changed with the REST API.' ),
			)
		);
		$this->assertNull( $this->facts()->cached( $this->post() ) );

		$this->priming()->prime_recent();

		$this->assertNotNull( $this->facts()->cached( $this->post() ) );
	}

	public function test_the_hourly_round_refreshes_facts_that_are_older_than_their_record(): void {
		$this->start_session( $this->post_id, $this->author, $this->post()->post_content, self::NOW + 60000 );
		$this->assertSame( 1, $this->facts()->cached( $this->post() )['sessions'] ?? null, 'The text did not change, so the cached facts still describe it.' );

		$this->priming()->prime_recent();

		$this->assertSame( 2, $this->facts()->cached( $this->post() )['sessions'] ?? null );
	}

	/**
	 * Puts the test post back as the set-up left it, between the cases of one test.
	 */
	private function set_up_again(): void {
		$this->set_badge();
		PostBadge::set_hidden( $this->post_id, false );
		$this->accept_notice( $this->author, Preferences::RECORDING_NOTICE_WITH_BADGE );
		wp_update_post(
			array(
				'ID'            => $this->post_id,
				'post_password' => '',
				'post_content'  => $this->paragraph( 'Already there.' ) . "\n\n" . $this->paragraph( 'Typed by me in the editor.' ),
			)
		);
		$this->store()->record_check( $this->session['id'], gmdate( 'Y-m-d H:i:s' ), true );
		$this->facts()->of_post( $this->post() );
	}

	/**
	 * Turns the badge on with changed settings.
	 *
	 * @param array<string, mixed> $changes Settings that differ from the defaults.
	 */
	private function set_badge( array $changes = array() ): void {
		update_option( BadgeSettings::OPTION, array_merge( array( 'enabled' => true ), $changes ) );
	}

	/**
	 * Adds the badge block to the end of the test post's content, with facts for the new text.
	 */
	private function place_block_in_the_content(): void {
		wp_update_post(
			array(
				'ID'           => $this->post_id,
				'post_content' => $this->post()->post_content . "\n\n" . self::BLOCK,
			)
		);
		$this->facts()->of_post( $this->post() );
	}

	/**
	 * Visits the test post's page and returns what a callback made inside its main loop.
	 *
	 * @param callable $make Makes the text, once in the loop.
	 * @param int      $page Page of a post split into pages.
	 * @phpstan-param callable(): string $make
	 */
	private function on_the_posts_page( callable $make, int $page = 1 ): string {
		$link = (string) get_permalink( $this->post_id );
		$this->go_to( 1 === $page ? $link : add_query_arg( 'page', $page, $link ) );
		$made = '';
		while ( have_posts() ) {
			the_post();
			$made = $make();
		}

		return $made;
	}

	/**
	 * Text after the content filter.
	 *
	 * @param string $content Text before it.
	 */
	private static function the_content( string $content ): string {
		$filtered = apply_filters( 'the_content', $content );

		return is_string( $filtered ) ? $filtered : '';
	}

	/**
	 * Stores an author's acceptance of a version of the recording notice.
	 *
	 * @param int $user_id User.
	 * @param int $version Notice version.
	 */
	private function accept_notice( int $user_id, int $version ): void {
		update_user_option(
			$user_id,
			Preferences::OPTION,
			array(
				'recording' => true,
				'rhythm'    => false,
				'notices'   => array(
					'recording' => array(
						'version'     => $version,
						'accepted_at' => '2026-11-16T10:00:00Z',
					),
					'rhythm'    => null,
				),
			)
		);
	}

	/**
	 * The test post as stored now.
	 */
	private function post(): \WP_Post {
		$post = get_post( $this->post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );

		return $post;
	}

	/**
	 * The facts service.
	 */
	private function facts(): Facts {
		return new Facts( $this->store(), $this->sessions(), new Projector(), new Replay() );
	}

	/**
	 * What the badge shows.
	 */
	private function data(): BadgeData {
		$settings = new BadgeSettings( $this->settings() );

		return new BadgeData( $settings, $this->facts(), new Integrity( $this->store(), $this->sessions() ), $this->deletions(), new BadgeConsent( $settings, new Preferences( $this->db() ), $this->store() ) );
	}

	/**
	 * The preparation of the facts.
	 */
	private function priming(): FactsPriming {
		return new FactsPriming( new BadgeSettings( $this->settings() ), $this->facts(), $this->store() );
	}

	/**
	 * A renderer of its own, for the tests that call it directly.
	 */
	private function renderer(): BadgeRenderer {
		return new BadgeRenderer( new BadgeSettings( $this->settings() ), $this->data() );
	}
}
