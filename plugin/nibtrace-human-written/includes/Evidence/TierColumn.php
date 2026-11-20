<?php
/**
 * The writing record column of the posts lists.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Evidence;

use Nibtrace\Recording\Store;
use Nibtrace\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Writing record" column with each post's tier to the lists of the recorded post
 * types (PLAN.md section 9, M4 step 8).
 *
 * One query finds which of the listed posts have a record, so a post without one costs
 * nothing more. The tier of a post with a record comes from its facts, which are computed when
 * they are read and cached in post meta (Facts::of_post()); while no criteria are in force no
 * post is judged, so the facts are not computed at all. A row shows no more than the evidence
 * route would give the current user: posts they cannot edit get an empty cell.
 */
final class TierColumn {

	/**
	 * Key of the column; the list gives its cells the class "column-nibtrace_record".
	 */
	public const COLUMN = 'nibtrace_record';

	/**
	 * Whether each post seen so far has a record, by post ID.
	 *
	 * @var array<int, bool>
	 */
	private array $has_record = array();

	/**
	 * The criteria in force, read once per request.
	 *
	 * @var Criteria|null|false False until read.
	 */
	private Criteria|null|false $criteria = false;

	/**
	 * Constructor.
	 *
	 * @param Facts    $facts           Facts of saved content.
	 * @param Store    $store           Database access of the records.
	 * @param Settings $settings        Site settings, for the recorded post types.
	 * @param \Closure $criteria_source Returns the criteria in force, or null while none are
	 *                                  published (Criteria::current() outside the tests).
	 * @phpstan-param \Closure(): ?Criteria $criteria_source
	 */
	public function __construct(
		private readonly Facts $facts,
		private readonly Store $store,
		private readonly Settings $settings,
		private readonly \Closure $criteria_source
	) {
	}

	/**
	 * Adds the column to the list of every recorded post type. Runs on admin_init, after the
	 * post types are registered; admin_init also runs for the Quick Edit request, whose
	 * answer is a row of the list.
	 */
	public function register(): void {
		foreach ( $this->settings->recorded_post_types() as $post_type ) {
			add_filter( 'manage_' . $post_type . '_posts_columns', array( $this, 'add_column' ) );
			add_action( 'manage_' . $post_type . '_posts_custom_column', array( $this, 'render' ), 10, 2 );
		}
	}

	/**
	 * Puts the column before the date, or last when the list has no date column.
	 *
	 * @param mixed $columns Column titles by key.
	 * @return array<string, string>
	 */
	public function add_column( mixed $columns ): array {
		$columns = is_array( $columns ) ? $columns : array();
		$title   = __( 'Writing record', 'nibtrace-human-written' );
		$added   = array();
		foreach ( $columns as $key => $label ) {
			if ( 'date' === $key ) {
				$added[ self::COLUMN ] = $title;
			}
			$added[ (string) $key ] = is_string( $label ) ? $label : '';
		}
		$added[ self::COLUMN ] ??= $title;

		return $added;
	}

	/**
	 * Prints the cell of a post.
	 *
	 * @param mixed $column  Column key.
	 * @param mixed $post_id Post ID.
	 */
	public function render( mixed $column, mixed $post_id ): void {
		if ( self::COLUMN !== $column || ! is_numeric( $post_id ) ) {
			return;
		}
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		if ( ! $this->has_record( $post->ID ) ) {
			printf(
				'<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">%s</span>',
				esc_html__( 'No writing record', 'nibtrace-human-written' )
			);
			return;
		}

		echo esc_html( $this->tier_text( $post ) );
	}

	/**
	 * The tier of a post with a record, as the cell says it.
	 *
	 * @param \WP_Post $post Post with a record.
	 */
	private function tier_text( \WP_Post $post ): string {
		if ( false === $this->criteria ) {
			$this->criteria = ( $this->criteria_source )();
		}
		if ( null === $this->criteria ) {
			return __( 'Not judged yet', 'nibtrace-human-written' );
		}

		$facts = $this->facts->of_post( $post );
		$tier  = Tiers::judge( $facts['counts'], $facts['changed_sessions'], $this->criteria, null );

		return null === $tier ? __( 'Not judged', 'nibtrace-human-written' ) : Tiers::label( $tier );
	}

	/**
	 * Whether a post has a record. The first post asked about brings the answer for every
	 * post of the list in one query; a row printed on its own, such as after Quick Edit, asks
	 * for itself.
	 *
	 * @param int $post_id Post ID.
	 */
	private function has_record( int $post_id ): bool {
		if ( ! isset( $this->has_record[ $post_id ] ) ) {
			$unknown = array();
			foreach ( array_merge( array( $post_id ), self::listed_post_ids() ) as $id ) {
				if ( ! isset( $this->has_record[ $id ] ) ) {
					$unknown[ $id ] = $id;
				}
			}
			$recorded = array_flip( $this->store->posts_with_sessions_among( array_values( $unknown ) ) );
			foreach ( $unknown as $id ) {
				$this->has_record[ $id ] = isset( $recorded[ $id ] );
			}
		}

		return $this->has_record[ $post_id ];
	}

	/**
	 * The posts of the list: the main query's posts. The list of a hierarchical type holds
	 * every post of the type there as an object with only its ID and parent, and prints one
	 * page of them.
	 *
	 * @return list<int>
	 */
	private static function listed_post_ids(): array {
		global $wp_query;

		$ids = array();
		// A query that has not run has no list of posts.
		if ( $wp_query instanceof \WP_Query && is_array( $wp_query->posts ) ) {
			foreach ( $wp_query->posts as $listed ) {
				$id = is_object( $listed ) ? ( get_object_vars( $listed )['ID'] ?? null ) : $listed;
				if ( is_numeric( $id ) && (int) $id > 0 ) {
					$ids[] = (int) $id;
				}
			}
		}

		return $ids;
	}
}
