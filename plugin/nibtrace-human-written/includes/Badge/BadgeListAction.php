<?php
/**
 * Hides the reader badge on a post from the posts list, or shows it again.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Badge;

use Nibtrace\Evidence\Facts;

defined( 'ABSPATH' ) || exit;

/**
 * A row action of the posts lists that hides the badge on a post or shows it again (decision
 * W27). The editor's Writing record offers the same, but an author whose role cannot edit
 * published posts, such as a contributor, cannot open the editor once the post is published,
 * and the posts list still shows them their posts. The action shows on posts of the types the
 * badge shows on whose record gives the badge something to say, or where it is hidden, to the
 * users who may change it there.
 */
final class BadgeListAction {

	/**
	 * The admin-post.php action, also the start of each post's nonce action.
	 */
	public const ACTION = 'nibtrace_badge';

	/**
	 * Key of the row action.
	 */
	public const ROW_ACTION = 'nibtrace_badge';

	/**
	 * Query argument that tells the list, after the change, what was done.
	 */
	private const DONE = 'nibtrace_badge';

	/**
	 * Constructor.
	 *
	 * @param BadgeSettings $settings Badge settings.
	 * @param Facts         $facts    Facts of saved content, read from their cache.
	 */
	public function __construct(
		private readonly BadgeSettings $settings,
		private readonly Facts $facts
	) {
	}

	/**
	 * Adds the action to a post's row (post_row_actions, page_row_actions).
	 *
	 * @param mixed $actions Row actions by key.
	 * @param mixed $post    The row's post.
	 * @return mixed
	 */
	public function add( mixed $actions, mixed $post ): mixed {
		if ( ! is_array( $actions ) || ! $post instanceof \WP_Post || ! $this->offers( $post ) ) {
			return $actions;
		}
		$hidden = PostBadge::is_hidden( $post->ID );
		$title  = wp_strip_all_tags( get_the_title( $post ) );
		$url    = wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'post'   => $post->ID,
					'hidden' => $hidden ? '0' : '1',
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . $post->ID
		);

		$actions[ self::ROW_ACTION ] = sprintf(
			'<a href="%1$s" aria-label="%2$s">%3$s</a>',
			esc_url( $url ),
			// The name starts with the visible text, so speech input finds the link by what it shows.
			esc_attr(
				$hidden
					/* translators: %s: Post title. */
					? sprintf( __( 'Show reader badge on “%s”', 'nibtrace-human-written' ), $title )
					/* translators: %s: Post title. */
					: sprintf( __( 'Hide reader badge on “%s”', 'nibtrace-human-written' ), $title )
			),
			esc_html( $hidden ? __( 'Show reader badge', 'nibtrace-human-written' ) : __( 'Hide reader badge', 'nibtrace-human-written' ) )
		);

		return $actions;
	}

	/**
	 * Hides the badge on the post or shows it again (admin-post.php), then returns to the list.
	 */
	public function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce names the post, so it is read first and checked next.
		$post_id = isset( $_GET['post'] ) && is_string( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
		check_admin_referer( self::ACTION . '_' . $post_id );

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! $this->shows_on( $post ) || ! PostBadge::can_change( $post ) ) {
			wp_die( esc_html__( 'You cannot change the badge of this post.', 'nibtrace-human-written' ), '', array( 'response' => 403 ) );
		}
		$hidden = isset( $_GET['hidden'] ) && '1' === $_GET['hidden'];
		PostBadge::set_hidden( $post->ID, $hidden );

		$back = wp_get_referer();
		$list = false === $back ? admin_url( 'edit.php?post_type=' . $post->post_type ) : remove_query_arg( self::DONE, $back );
		wp_safe_redirect( add_query_arg( self::DONE, $hidden ? 'hidden' : 'shown', $list ) );
		exit;
	}

	/**
	 * Says on the posts list what the action did (admin_notices).
	 */
	public function notice(): void {
		$screen = get_current_screen();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which sentence to print.
		$done = isset( $_GET[ self::DONE ] ) && is_string( $_GET[ self::DONE ] ) ? sanitize_key( $_GET[ self::DONE ] ) : '';
		if ( null === $screen || 'edit' !== $screen->base || ! in_array( $done, array( 'hidden', 'shown' ), true ) ) {
			return;
		}

		wp_admin_notice(
			'hidden' === $done ? __( 'The reader badge is hidden on the post.', 'nibtrace-human-written' ) : __( 'The reader badge shows on the post again.', 'nibtrace-human-written' ),
			array(
				'type'        => 'success',
				'dismissible' => true,
			)
		);
	}

	/**
	 * Lets the list drop the argument from its address once the notice is shown
	 * (removable_query_args).
	 *
	 * @param mixed $args Query arguments the admin removes.
	 * @return mixed
	 */
	public function removable_query_args( mixed $args ): mixed {
		if ( is_array( $args ) ) {
			$args[] = self::DONE;
		}

		return $args;
	}

	/**
	 * Whether a post's row offers the action to the current user.
	 *
	 * @param \WP_Post $post Post.
	 */
	private function offers( \WP_Post $post ): bool {
		if ( 'trash' === $post->post_status || ! $this->shows_on( $post ) || ! PostBadge::can_change( $post ) ) {
			return false;
		}
		if ( PostBadge::is_hidden( $post->ID ) ) {
			return true;
		}
		$facts = $this->facts->cached( $post );

		return null !== $facts && $facts['changed_sessions'] >= 1;
	}

	/**
	 * Whether the site shows the badge on the post's content type.
	 *
	 * @param \WP_Post $post Post.
	 */
	private function shows_on( \WP_Post $post ): bool {
		return $this->settings->get()['enabled'] && in_array( $post->post_type, $this->settings->post_types(), true );
	}
}
