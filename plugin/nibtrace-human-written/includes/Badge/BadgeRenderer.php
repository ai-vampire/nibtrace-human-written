<?php
/**
 * Puts the reader badge on the page: before or after the post's content, or where the block is
 * placed.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Badge;

use const Nibtrace\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the badge for the post a singular front-end page shows, and only there (decision
 * W25): never in archives, loops of other posts, feeds, embeds, excerpts, the REST API or the
 * admin. The placement setting decides the one way the badge reaches the page (decision W26):
 *
 * - Before or after the content: each run of `the_content` over the post's own content, as the
 *   template tag or the Post Content block hands it over, gets the badge. A theme or plugin that
 *   runs the filter over other text gets none, and one that runs it over the content to measure
 *   it and throws the result away takes nothing from the run the page prints. The block shows
 *   nothing.
 * - Only where the block is placed: a block in the post's content shows the badge once per run of
 *   the content, for the same reason. A block outside the content, as in a template or a widget
 *   area, shows it once per page, and not at all when the post's text on the page shown places
 *   the block itself, also inside a synced pattern.
 *
 * The stylesheet is printed in the head wherever the badge will show, so the closed badge has
 * its size from the first paint; readers load no script.
 *
 * @phpstan-import-type BadgeView from BadgeData
 */
final class BadgeRenderer {

	/**
	 * Handle of the badge's stylesheet.
	 */
	public const STYLE = 'nibtrace-badge';

	/**
	 * What the badge shows on the posts asked about on this page, by post ID; null where it
	 * shows nothing.
	 *
	 * @var array<int, array<string, mixed>|null>
	 * @phpstan-var array<int, BadgeView|null>
	 */
	private array $views = array();

	/**
	 * The runs of `the_content` in progress, innermost last: whether each filters the page's
	 * post's own content for a placement before or after it, and whether a block in it showed
	 * the badge.
	 *
	 * @var array<int, array{own: bool, shown: bool}>
	 */
	private array $runs = array();

	/**
	 * Whether a block outside the post's content showed the badge on this page.
	 *
	 * @var bool
	 */
	private bool $shown_outside_content = false;

	/**
	 * Whether the post's text on this page places the block, once known.
	 *
	 * @var bool|null
	 */
	private ?bool $content_places_block = null;

	/**
	 * Constructor.
	 *
	 * @param BadgeSettings $settings Badge settings.
	 * @param BadgeData     $data     What the badge shows on a post.
	 */
	public function __construct(
		private readonly BadgeSettings $settings,
		private readonly BadgeData $data
	) {
	}

	/**
	 * Starts a page afresh once its main query ran (wp), so nothing worked out or shown for an
	 * earlier page in the same PHP process carries over.
	 */
	public function start_page(): void {
		$this->views                 = array();
		$this->runs                  = array();
		$this->shown_outside_content = false;
		$this->content_places_block  = null;
	}

	/**
	 * Registers the stylesheet (init).
	 */
	public function register_style(): void {
		$path = dirname( PLUGIN_FILE ) . '/assets/badge.css';
		wp_register_style( self::STYLE, plugins_url( 'assets/badge.css', PLUGIN_FILE ), array(), is_readable( $path ) ? (string) filemtime( $path ) : false );
	}

	/**
	 * Enqueues the stylesheet in the head when the page's post will show the badge before or
	 * after its content, or has the block in its content (wp_enqueue_scripts). A block in a
	 * block theme's template is rendered before the head is printed, so it enqueues it itself.
	 */
	public function enqueue_style(): void {
		$post = self::queried_post();
		if ( null === $post ) {
			return;
		}
		if ( ( $this->placed_automatically() || $this->content_places_block( $post ) ) && null !== $this->view( $post ) ) {
			wp_enqueue_style( self::STYLE );
		}
	}

	/**
	 * Renders the block: the badge when the placement is "only where the block is placed".
	 *
	 * @param mixed $attributes Block attributes.
	 * @param mixed $content    Saved inner content; the block saves none.
	 * @param mixed $block      Block instance.
	 */
	public function render_block( mixed $attributes = array(), mixed $content = '', mixed $block = null ): string {
		$post = self::queried_post();
		if ( null === $post || $this->placed_automatically() ) {
			return '';
		}
		// Inside a list of other posts, such as a Query Loop on the page, the block shows nothing.
		$context_post = $block instanceof \WP_Block ? ( $block->context['postId'] ?? null ) : null;
		if ( is_numeric( $context_post ) && (int) $context_post !== $post->ID ) {
			return '';
		}
		$view = $this->view( $post );
		if ( null === $view || ! $this->take_block_place( $post ) ) {
			return '';
		}
		wp_enqueue_style( self::STYLE );

		return BadgeMarkup::render( $view, get_block_wrapper_attributes( array( 'class' => 'nibtrace-badge' ) ) );
	}

	/**
	 * Notes, as a run of `the_content` starts, whether it filters the page's post's own content
	 * (the_content, before every other filter).
	 *
	 * @param mixed $content Content as the run starts.
	 * @return mixed
	 */
	public function note_content( mixed $content ): mixed {
		$this->runs[] = array(
			'own'   => is_string( $content ) && $this->is_own_content( $content ),
			'shown' => false,
		);

		return $content;
	}

	/**
	 * Places the badge before or after the post's own content when the run's start noted it
	 * (the_content, after the filters that build the content's HTML).
	 *
	 * @param mixed $content The filtered content.
	 * @return mixed
	 */
	public function filter_content( mixed $content ): mixed {
		$run  = array_pop( $this->runs );
		$post = self::queried_post();
		if ( null === $run || ! $run['own'] || ! is_string( $content ) || null === $post ) {
			return $content;
		}
		$view = $this->view( $post );
		if ( null === $view ) {
			return $content;
		}
		wp_enqueue_style( self::STYLE );
		$badge = BadgeMarkup::render( $view, 'class="nibtrace-badge nibtrace-badge--placed"' );

		return 'before' === $this->settings->get()['placement'] ? $badge . $content : $content . $badge;
	}

	/**
	 * Takes the one place a block shows the badge in: once per run of the content, or once per
	 * page outside the content when the content places no block itself.
	 *
	 * @param \WP_Post $post The page's post.
	 */
	private function take_block_place( \WP_Post $post ): bool {
		$run = array_key_last( $this->runs );
		if ( null !== $run ) {
			if ( $this->runs[ $run ]['shown'] ) {
				return false;
			}
			$this->runs[ $run ]['shown'] = true;

			return true;
		}
		if ( $this->shown_outside_content || $this->content_places_block( $post ) ) {
			return false;
		}
		$this->shown_outside_content = true;

		return true;
	}

	/**
	 * Whether the post's text on this page places the block, itself or in a synced pattern. A
	 * post split into pages is looked at on the page shown.
	 *
	 * @param \WP_Post $post The page's post.
	 */
	private function content_places_block( \WP_Post $post ): bool {
		// Only text that names the block or a synced pattern is worth parsing.
		$this->content_places_block ??= ( has_block( BadgeFeature::BLOCK, $post ) || has_block( 'core/block', $post ) )
			&& self::places_block( parse_blocks( get_the_content( null, false, $post ) ), array() );

		return $this->content_places_block;
	}

	/**
	 * Whether blocks hold the badge block, also inside the synced patterns among them.
	 *
	 * @param array<mixed>     $blocks   Parsed blocks.
	 * @param array<int, true> $patterns Synced patterns already looked into, by ID.
	 */
	private static function places_block( array $blocks, array $patterns ): bool {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$name = $block['blockName'] ?? null;
			if ( BadgeFeature::BLOCK === $name ) {
				return true;
			}
			$ref = 'core/block' === $name && is_array( $block['attrs'] ?? null ) ? ( $block['attrs']['ref'] ?? null ) : null;
			if ( is_numeric( $ref ) && ! isset( $patterns[ (int) $ref ] ) ) {
				$pattern = get_post( (int) $ref );
				if ( $pattern instanceof \WP_Post && 'wp_block' === $pattern->post_type && self::places_block( parse_blocks( $pattern->post_content ), $patterns + array( (int) $ref => true ) ) ) {
					return true;
				}
			}
			if ( is_array( $block['innerBlocks'] ?? null ) && self::places_block( $block['innerBlocks'], $patterns ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a run of `the_content` filters the page's post's own content in the main loop, for
	 * a placement before or after it.
	 *
	 * @param string $content Content as the run starts.
	 */
	private function is_own_content( string $content ): bool {
		if ( ! $this->placed_automatically() || ! in_the_loop() || ! is_main_query() || doing_filter( 'get_the_excerpt' ) ) {
			return false;
		}
		$post = self::queried_post();
		if ( null === $post || get_the_ID() !== $post->ID ) {
			return false;
		}
		$own = get_the_content();
		if ( '' === $own ) {
			return '' === $content;
		}

		// The Post Content block adds the page links of a post split into pages after it.
		return str_starts_with( $content, $own ) || str_starts_with( $content, str_replace( ']]>', ']]&gt;', $own ) );
	}

	/**
	 * Whether the badge goes before or after the content, rather than where the block is placed.
	 */
	private function placed_automatically(): bool {
		return 'block' !== $this->settings->get()['placement'];
	}

	/**
	 * What the badge shows on a post, worked out once per page.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, mixed>|null
	 * @phpstan-return BadgeView|null
	 */
	private function view( \WP_Post $post ): ?array {
		if ( ! array_key_exists( $post->ID, $this->views ) ) {
			$this->views[ $post->ID ] = $this->data->of_post( $post );
		}

		return $this->views[ $post->ID ];
	}

	/**
	 * The post of a singular front-end page, or null on any other request. While a network
	 * switches to another site, that site's settings and records are not the post's.
	 */
	private static function queried_post(): ?\WP_Post {
		if ( is_admin() || ! is_singular() || is_feed() || is_embed() || wp_is_serving_rest_request() || ( is_multisite() && ms_is_switched() ) ) {
			return null;
		}
		$post = get_queried_object();

		return $post instanceof \WP_Post ? $post : null;
	}
}
