<?php
/**
 * Tests for the writing record column of the posts lists.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Evidence\Criteria;
use WrittenByHuman\Evidence\Facts;
use WrittenByHuman\Evidence\TierColumn;
use WrittenByHuman\Projection\Projector;
use WrittenByHuman\Recording\Replay;
use WrittenByHuman\Settings\Settings;

/**
 * @covers \WrittenByHuman\Evidence\TierColumn
 * @covers \WrittenByHuman\Evidence\Tiers::label
 * @covers \WrittenByHuman\Recording\Store::posts_with_sessions_among
 */
final class TierColumnTest extends TestCase {

	use WritesRecords;

	private const NOW = 1763200000000;

	/**
	 * Author of the test posts.
	 *
	 * @var int
	 */
	private int $author;

	public function set_up(): void {
		parent::set_up();
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $this->author );
	}

	public function test_the_column_goes_before_the_date_in_the_lists_of_recorded_post_types_only(): void {
		register_post_type(
			'wbh_story',
			array(
				'show_ui'      => true,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor' ),
			)
		);
		update_option( Settings::OPTION, array( 'post_types' => array( 'post', 'page' ) ) );
		$column = $this->column();

		$column->register();

		$columns = apply_filters(
			'manage_post_posts_columns',
			array(
				'cb'    => '<input type="checkbox" />',
				'title' => 'Title',
				'date'  => 'Date',
			)
		);
		$this->assertSame( array( 'cb', 'title', TierColumn::COLUMN, 'date' ), array_keys( $columns ) );
		$this->assertSame( 'Writing record', $columns[ TierColumn::COLUMN ] );
		$this->assertSame( 10, has_action( 'manage_page_posts_custom_column', array( $column, 'render' ) ) );
		$this->assertFalse( has_filter( 'manage_wbh_story_posts_columns', array( $column, 'add_column' ) ), 'Not a recorded type.' );

		_unregister_post_type( 'wbh_story' );
	}

	public function test_a_list_without_a_date_column_gets_the_column_last(): void {
		$columns = $this->column()->add_column( array( 'title' => 'Title' ) );

		$this->assertSame( array( 'title', TierColumn::COLUMN ), array_keys( $columns ) );
	}

	public function test_a_post_without_a_record_says_so_to_screen_readers_only(): void {
		$post_id = $this->post();

		$html = $this->render( $this->column(), $post_id );

		$this->assertSame( '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">No writing record</span>', $html );
	}

	public function test_while_no_criteria_are_in_force_a_record_is_not_judged_yet_and_no_facts_are_computed(): void {
		$post_id = $this->post();
		$this->start_session( $post_id, $this->author, $this->content(), self::NOW );

		$this->assertSame( 'Not judged yet', $this->render( $this->column(), $post_id ) );
		$this->assertSame( array(), get_post_meta( $post_id, Facts::META_KEY, false ) );
	}

	public function test_with_criteria_the_tier_comes_from_the_facts_which_are_cached(): void {
		$post_id = $this->post();
		$session = $this->start_session( $post_id, $this->author, $this->content(), self::NOW );
		$this->type_paragraph( $session, 'Typed by me and nobody else.', self::NOW + 1000 );
		$this->save( $post_id, $this->content() . "\n\n" . $this->paragraph( 'Typed by me and nobody else.' ) );
		$untouched = $this->post();
		$this->start_session( $untouched, $this->author, $this->content(), self::NOW );
		$column = $this->column( new Criteria( 1, 10, 50, 90 ) );

		// 23 typed and 13 unrecorded countable characters: 63 percent typed.
		$this->assertSame( 'Mostly human-written', $this->render( $column, $post_id ) );
		$this->assertNotSame( '', get_post_meta( $post_id, Facts::META_KEY, true ), 'The facts are cached for the next read.' );
		$this->assertSame( 'Not judged', $this->render( $column, $untouched ), 'A record without a change is not judged.' );
	}

	public function test_posts_the_user_cannot_edit_get_an_empty_cell(): void {
		$post_id = $this->post();
		$this->start_session( $post_id, $this->author, $this->content(), self::NOW );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertSame( '', $this->render( $this->column(), $post_id ) );
	}

	public function test_other_columns_print_nothing(): void {
		$this->assertSame( '', $this->render( $this->column(), $this->post(), 'title' ) );
	}

	public function test_one_query_finds_which_listed_posts_have_a_record(): void {
		$posts = array( $this->post(), $this->post(), $this->post() );
		$this->start_session( $posts[1], $this->author, $this->content(), self::NOW );
		$this->list_posts(
			new \WP_Query(
				array(
					'post__in' => $posts,
					'orderby'  => 'post__in',
				)
			)
		);
		$column = $this->column();

		$cells = $this->count_record_queries( fn() => array_map( fn( int $id ): string => $this->render( $column, $id ), $posts ), $queries );

		$this->assertSame( 1, $queries );
		$this->assertStringContainsString( 'No writing record', $cells[0] );
		$this->assertSame( 'Not judged yet', $cells[1] );
		$this->assertStringContainsString( 'No writing record', $cells[2] );
	}

	public function test_the_list_of_a_hierarchical_type_is_found_in_one_query_too(): void {
		// Authors cannot edit pages.
		$this->author = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $this->author );
		$pages = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$pages[] = $this->post( 'page' );
		}
		$this->start_session( $pages[2], $this->author, $this->content(), self::NOW );
		// What the Pages list queries: every page, as objects with only the ID and the parent.
		$this->list_posts(
			new \WP_Query(
				array(
					'post_type'      => 'page',
					'fields'         => 'id=>parent',
					'posts_per_page' => -1,
				)
			)
		);
		$column = $this->column();

		$cells = $this->count_record_queries( fn() => array_map( fn( int $id ): string => $this->render( $column, $id ), $pages ), $queries );

		$this->assertSame( 1, $queries );
		$this->assertSame( 'Not judged yet', $cells[2] );
		$this->assertStringContainsString( 'No writing record', $cells[0] );
	}

	public function test_a_row_printed_on_its_own_asks_for_itself(): void {
		$post_id = $this->post();
		$this->start_session( $post_id, $this->author, $this->content(), self::NOW );
		// Quick Edit prints the edited row outside any list query.
		$this->list_posts( new \WP_Query() );

		$this->assertSame( 'Not judged yet', $this->render( $this->column(), $post_id ) );
	}

	/**
	 * Makes a query the main query, as the list screens do.
	 *
	 * @param \WP_Query $query Query.
	 */
	private function list_posts( \WP_Query $query ): void {
		$GLOBALS['wp_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The list's main query, which the test suite resets after each test.
	}

	/**
	 * Runs code and counts the queries that look for posts with records.
	 *
	 * @param callable $callback Code to run.
	 * @param int|null $queries  Receives the number of such queries.
	 * @return mixed What the code returned.
	 */
	private function count_record_queries( callable $callback, ?int &$queries ): mixed {
		$queries = 0;
		$counter = static function ( string $query ) use ( &$queries ): string {
			if ( str_starts_with( $query, 'SELECT DISTINCT post_id FROM' ) ) {
				++$queries;
			}
			return $query;
		};
		add_filter( 'query', $counter );
		try {
			return $callback();
		} finally {
			remove_filter( 'query', $counter );
		}
	}

	/**
	 * Prints a cell and returns its HTML.
	 *
	 * @param TierColumn $column  Column.
	 * @param int        $post_id Post.
	 * @param string     $key     Column key.
	 */
	private function render( TierColumn $column, int $post_id, string $key = TierColumn::COLUMN ): string {
		ob_start();
		$column->render( $key, $post_id );

		return (string) ob_get_clean();
	}

	/**
	 * The column, with the criteria in force.
	 *
	 * @param Criteria|null $criteria Criteria, or null while none are published.
	 */
	private function column( ?Criteria $criteria = null ): TierColumn {
		return new TierColumn(
			new Facts( $this->store(), $this->sessions(), new Projector(), new Replay() ),
			$this->store(),
			$this->settings(),
			static fn(): ?Criteria => $criteria
		);
	}

	/**
	 * Creates a post of the author with the start content.
	 *
	 * @param string $post_type Post type.
	 */
	private function post( string $post_type = 'post' ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => $post_type,
				'post_author'  => $this->author,
				'post_content' => $this->content(),
			)
		);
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
	 * The content every test post starts with.
	 */
	private function content(): string {
		return $this->paragraph( 'Already there.' );
	}
}
