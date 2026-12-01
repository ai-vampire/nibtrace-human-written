<?php
/**
 * The reader badge's settings: whether readers see it, where, on which content types, what it
 * shows and what it is called.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Badge;

use Nibtrace\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, validates and registers the badge's own option (PLAN.md section 6; decisions V5, W24
 * and W28). The badge is off until the site owner turns it on; every item it can show is on by
 * default and can be switched off, and by default everyone who wrote in a post must have accepted
 * the notice that says readers can see a summary. The option belongs to the settings form's
 * group, so the one form saves it, and to the badge feature, so removing the feature removes its
 * settings too.
 *
 * @phpstan-type BadgeSettingsData array{enabled: bool, placement: string, post_types: list<string>, notice_from: string, items: list<string>, label: string}
 */
final class BadgeSettings {

	/**
	 * Option holding the badge settings of the current site.
	 */
	public const OPTION = 'nibtrace_badge';

	/**
	 * Where the badge goes: after the content, before it, or only where the block is placed.
	 */
	public const PLACEMENTS = array( 'after', 'before', 'block' );

	/**
	 * Whose acceptance of the notice a post needs: everyone who wrote in it, or its author.
	 */
	public const NOTICE_FROM = array( 'writers', 'author' );

	/**
	 * What the badge can show, in the order it shows them.
	 */
	public const ITEMS = array( 'tier', 'typed', 'pasted', 'unattributed', 'unrecorded', 'excluded', 'time', 'sessions', 'contributors', 'deletions' );

	/**
	 * Longest label, in characters.
	 */
	public const MAX_LABEL_LENGTH = 60;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Site settings, for the recorded content types.
	 */
	public function __construct( private readonly Settings $settings ) {
	}

	/**
	 * The settings a new site starts with: no badge (decision V5), and when it is turned on,
	 * after the content of posts whose writers all accepted the notice, with everything it can
	 * show (decisions W24 and W28).
	 *
	 * @return BadgeSettingsData
	 */
	public function defaults(): array {
		return array(
			'enabled'     => false,
			'placement'   => 'after',
			'post_types'  => array( 'post' ),
			'notice_from' => 'writers',
			'items'       => self::ITEMS,
			'label'       => '',
		);
	}

	/**
	 * The current site's badge settings, with defaults for anything missing or malformed.
	 *
	 * @return BadgeSettingsData
	 */
	public function get(): array {
		return $this->normalise( get_option( self::OPTION, array() ) );
	}

	/**
	 * The content types whose posts can show the badge: chosen for it and recorded. Call it
	 * after `init`.
	 *
	 * @return list<string>
	 */
	public function post_types(): array {
		return array_values( array_intersect( $this->get()['post_types'], $this->settings->recorded_post_types() ) );
	}

	/**
	 * The content types the badge can be chosen for: the recorded ones. Call it after `init`.
	 *
	 * @return list<\WP_Post_Type>
	 */
	public function available_post_types(): array {
		$types = array();
		foreach ( $this->settings->recorded_post_types() as $name ) {
			$type = get_post_type_object( $name );
			if ( null !== $type ) {
				$types[] = $type;
			}
		}

		return $types;
	}

	/**
	 * Registers the option in the settings form's group, so that the form and update_option()
	 * sanitise it.
	 */
	public function register(): void {
		register_setting(
			Settings::GROUP,
			self::OPTION,
			array(
				'type'              => 'object',
				'description'       => __( 'Nibtrace reader badge settings.', 'nibtrace-human-written' ),
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => $this->defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Sanitises a submitted value. Unknown keys and values are dropped, and only recordable
	 * content types are kept. The form always sends `post_types` and `items` with an empty first
	 * value, so clearing every box saves an empty list instead of the defaults.
	 *
	 * @param mixed $value Submitted value.
	 * @return BadgeSettingsData
	 */
	public function sanitize( mixed $value ): array {
		$settings               = $this->normalise( $value );
		$settings['post_types'] = array_values( array_filter( $settings['post_types'], array( $this->settings, 'is_recordable_post_type' ) ) );

		return $settings;
	}

	/**
	 * Coerces a stored or submitted value into the settings' shape without consulting the
	 * registered content types, so it is safe before `init`.
	 *
	 * @param mixed $value Raw value.
	 * @return BadgeSettingsData
	 */
	private function normalise( mixed $value ): array {
		$settings = $this->defaults();
		if ( ! is_array( $value ) ) {
			return $settings;
		}

		$settings['enabled'] = isset( $value['enabled'] ) && in_array( $value['enabled'], array( true, 1, '1' ), true );
		if ( isset( $value['placement'] ) && in_array( $value['placement'], self::PLACEMENTS, true ) ) {
			$settings['placement'] = $value['placement'];
		}
		if ( isset( $value['post_types'] ) && is_array( $value['post_types'] ) ) {
			$post_types = array();
			foreach ( $value['post_types'] as $post_type ) {
				if ( is_string( $post_type ) && '' !== $post_type && sanitize_key( $post_type ) === $post_type ) {
					$post_types[] = $post_type;
				}
			}
			$settings['post_types'] = array_values( array_unique( $post_types ) );
		}
		if ( isset( $value['notice_from'] ) && in_array( $value['notice_from'], self::NOTICE_FROM, true ) ) {
			$settings['notice_from'] = $value['notice_from'];
		}
		if ( isset( $value['items'] ) && is_array( $value['items'] ) ) {
			// Kept in the order the badge shows them, whatever order they came in.
			$settings['items'] = array_values( array_intersect( self::ITEMS, array_filter( $value['items'], 'is_string' ) ) );
		}
		if ( isset( $value['label'] ) && is_string( $value['label'] ) ) {
			$settings['label'] = mb_substr( sanitize_text_field( $value['label'] ), 0, self::MAX_LABEL_LENGTH );
		}

		return $settings;
	}
}
