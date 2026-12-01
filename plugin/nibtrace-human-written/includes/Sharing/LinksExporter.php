<?php
/**
 * Evidence links in WordPress's personal data export.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Sharing;

defined( 'ABSPATH' ) || exit;

/**
 * Exports the evidence links a user created on the current site (PLAN.md section 4): the post,
 * when the link was created, expires, was revoked and was last opened, and whether it includes
 * the replay. A link's address is not stored, so it cannot be exported. Values are escaped,
 * because WordPress shows them as HTML filtered through wp_kses().
 *
 * @phpstan-import-type LinkRow from Links
 */
final class LinksExporter {

	/**
	 * Key of the exporter among WordPress's exporters.
	 */
	public const ID = 'nibtrace-links';

	/**
	 * Links exported per page.
	 */
	public const LINKS_PER_PAGE = 100;

	/**
	 * Constructor.
	 *
	 * @param Links $links Evidence links.
	 */
	public function __construct( private readonly Links $links ) {
	}

	/**
	 * Adds the exporter to WordPress's list.
	 *
	 * @param mixed $exporters Registered exporters.
	 * @return array<mixed>
	 */
	public function register( mixed $exporters ): array {
		$exporters             = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Nibtrace evidence links', 'nibtrace-human-written' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Exports one page of a user's links.
	 *
	 * @param mixed $email_address Email address of the user.
	 * @param mixed $page          Page, from 1.
	 * @return array{data: list<array<mixed>>, done: bool}
	 */
	public function export( mixed $email_address, mixed $page = 1 ): array {
		$user = is_string( $email_address ) ? get_user_by( 'email', $email_address ) : false;
		if ( ! $user instanceof \WP_User ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$page  = is_numeric( $page ) ? max( 1, (int) $page ) : 1;
		$links = $this->links->of_creator( $user->ID, self::LINKS_PER_PAGE, ( $page - 1 ) * self::LINKS_PER_PAGE );

		return array(
			'data' => array_map( array( $this, 'item' ), $links ),
			'done' => count( $links ) < self::LINKS_PER_PAGE,
		);
	}

	/**
	 * One exported link.
	 *
	 * @param array<mixed> $link Link.
	 * @return array<mixed>
	 * @phpstan-param LinkRow $link
	 */
	private function item( array $link ): array {
		$post  = get_post( $link['post_id'] );
		$title = $post instanceof \WP_Post && '' !== $post->post_title ? $post->post_title : __( '(no title)', 'nibtrace-human-written' );
		$never = __( 'Never', 'nibtrace-human-written' );

		return array(
			'group_id'          => 'nibtrace-links',
			'group_label'       => __( 'Evidence links', 'nibtrace-human-written' ),
			'group_description' => __( 'Secret links you created to show the evidence of your writing to someone else.', 'nibtrace-human-written' ),
			'item_id'           => 'nibtrace-link-' . $link['id'],
			'data'              => array(
				self::datum(
					__( 'Post', 'nibtrace-human-written' ),
					/* translators: 1: post title, 2: post ID. */
					sprintf( __( '%1$s (post %2$d)', 'nibtrace-human-written' ), $title, $link['post_id'] )
				),
				self::datum( __( 'Created', 'nibtrace-human-written' ), self::utc( $link['created_at'] ) ),
				self::datum( __( 'Expires', 'nibtrace-human-written' ), null === $link['expires_at'] ? $never : self::utc( $link['expires_at'] ) ),
				self::datum( __( 'Revoked', 'nibtrace-human-written' ), null === $link['revoked_at'] ? __( 'No', 'nibtrace-human-written' ) : self::utc( $link['revoked_at'] ) ),
				self::datum( __( 'Last opened', 'nibtrace-human-written' ), null === $link['last_opened_at'] ? $never : self::utc( $link['last_opened_at'] ) ),
				self::datum( __( 'Includes the replay', 'nibtrace-human-written' ), $link['replay'] ? __( 'Yes', 'nibtrace-human-written' ) : __( 'No', 'nibtrace-human-written' ) ),
			),
		);
	}

	/**
	 * One name and value; the value is escaped, the name WordPress escapes itself.
	 *
	 * @param string $name  Name.
	 * @param string $value Plain text.
	 * @return array{name: string, value: string}
	 */
	private static function datum( string $name, string $value ): array {
		return array(
			'name'  => $name,
			'value' => esc_html( $value ),
		);
	}

	/**
	 * A database time as UTC text.
	 *
	 * @param string $time UTC time, "Y-m-d H:i:s".
	 */
	private static function utc( string $time ): string {
		/* translators: %s: date and time. */
		return sprintf( __( '%s UTC', 'nibtrace-human-written' ), $time );
	}
}
