<?php
/**
 * Site settings: which content types are recorded and what happens to the data on deletion.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, validates and registers the site settings (PLAN.md section 6, Options).
 *
 * Settings for the reader badge arrive with the badge itself (milestone M6, decision W16).
 *
 * @phpstan-type SettingsData array{post_types: list<string>, delete_data_on_uninstall: bool, welcome_dismissed: bool}
 */
final class Settings {

	/**
	 * Option holding the settings of the current site.
	 */
	public const OPTION = 'written_by_human_settings';

	/**
	 * Settings group used by the settings form.
	 */
	public const GROUP = 'written_by_human_settings';

	/**
	 * Returns the settings a new site starts with (decisions T4 and T5).
	 *
	 * @return SettingsData
	 */
	public function defaults(): array {
		return array(
			'post_types'               => array( 'post', 'page' ),
			'delete_data_on_uninstall' => false,
			'welcome_dismissed'        => false,
		);
	}

	/**
	 * Returns the current site's settings, with defaults for anything missing or malformed.
	 *
	 * @return SettingsData
	 */
	public function get(): array {
		return $this->normalise( get_option( self::OPTION, array() ) );
	}

	/**
	 * Returns the recorded post types that are registered. Call it after `init`.
	 *
	 * @return list<string>
	 */
	public function recorded_post_types(): array {
		return array_values( array_filter( $this->get()['post_types'], 'post_type_exists' ) );
	}

	/**
	 * Tells whether the site chose to delete its records when the plugin is deleted.
	 */
	public function deletes_data_on_uninstall(): bool {
		return $this->get()['delete_data_on_uninstall'];
	}

	/**
	 * Hides the welcome card of the settings screen for good, leaving every other setting as it
	 * is.
	 */
	public function dismiss_welcome(): void {
		update_option( self::OPTION, array( 'welcome_dismissed' => true ) + $this->get() );
	}

	/**
	 * Returns the post types the settings form offers: edited in the block editor, with an
	 * admin screen and editor support.
	 *
	 * @return list<\WP_Post_Type>
	 */
	public function available_post_types(): array {
		$types = get_post_types( array( 'show_ui' => true ), 'objects' );

		return array_values(
			array_filter(
				$types,
				fn( \WP_Post_Type $type ): bool => $this->is_recordable_post_type( $type->name )
			)
		);
	}

	/**
	 * Registers the setting so that the settings form and update_option() sanitise it.
	 */
	public function register(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'object',
				'description'       => __( 'Written by Human site settings.', 'written-by-human' ),
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => $this->defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Sanitises a submitted value (the settings form or any update_option() call).
	 *
	 * Unknown keys are dropped, and only post types that can be recorded are kept. The form
	 * always sends `post_types` (with an empty first value), so clearing every box saves an
	 * empty list instead of the defaults. The form never sends `welcome_dismissed`, so a value
	 * without it keeps the stored one: saving the form does not bring the welcome card back.
	 *
	 * @param mixed $value Submitted value.
	 * @return SettingsData
	 */
	public function sanitize( mixed $value ): array {
		$settings               = $this->normalise( $value );
		$settings['post_types'] = array_values( array_filter( $settings['post_types'], array( $this, 'is_recordable_post_type' ) ) );
		if ( ! is_array( $value ) || ! array_key_exists( 'welcome_dismissed', $value ) ) {
			$settings['welcome_dismissed'] = $this->get()['welcome_dismissed'];
		}

		return $settings;
	}

	/**
	 * Tells whether a post type can be recorded: posts, pages, and custom post types with an
	 * admin screen, editor support and a REST route, which the block editor needs. Other
	 * built-in types (patterns, navigation menus, templates) hold no writing to record.
	 *
	 * @param string $post_type Post type name.
	 */
	public function is_recordable_post_type( string $post_type ): bool {
		$type = get_post_type_object( $post_type );
		if ( null === $type || ( $type->_builtin && ! in_array( $post_type, array( 'post', 'page' ), true ) ) ) {
			return false;
		}

		return $type->show_ui && $type->show_in_rest && post_type_supports( $post_type, 'editor' );
	}

	/**
	 * Coerces a stored or submitted value into the settings shape without consulting the
	 * registered post types, so it is safe before `init`.
	 *
	 * @param mixed $value Raw value.
	 * @return SettingsData
	 */
	private function normalise( mixed $value ): array {
		$settings = $this->defaults();
		if ( ! is_array( $value ) ) {
			return $settings;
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

		$settings['delete_data_on_uninstall'] = isset( $value['delete_data_on_uninstall'] )
			&& in_array( $value['delete_data_on_uninstall'], array( true, 1, '1' ), true );
		$settings['welcome_dismissed']        = isset( $value['welcome_dismissed'] )
			&& in_array( $value['welcome_dismissed'], array( true, 1, '1' ), true );

		return $settings;
	}
}
