<?php
/**
 * The plugin's settings screen under Settings, and its link on the Plugins screen.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Renders Settings > Nibtrace. Saving goes through the Settings API (options.php),
 * which checks the nonce and the capability and calls Settings::sanitize(). Until an
 * administrator dismisses it, a welcome card above the form says what the plugin does; there
 * is no redirect and no notice elsewhere (PLAN.md section 4).
 */
final class SettingsPage {

	/**
	 * Menu slug of the screen.
	 */
	public const SLUG = 'nibtrace';

	/**
	 * Admin-post action and nonce action that dismiss the welcome card.
	 */
	public const DISMISS_ACTION = 'nibtrace_dismiss_welcome';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Site settings.
	 */
	public function __construct( private readonly Settings $settings ) {
	}

	/**
	 * Adds the screen to the Settings menu.
	 */
	public function add_page(): void {
		add_options_page(
			__( 'Nibtrace', 'nibtrace-human-written' ),
			__( 'Nibtrace', 'nibtrace-human-written' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Adds a Settings link to the plugin's row on the Plugins screen.
	 *
	 * @param array<int|string, string> $links Action links.
	 * @return array<int|string, string>
	 */
	public function add_action_link( array $links ): array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $links;
		}

		array_unshift(
			$links,
			sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( admin_url( 'options-general.php?page=' . self::SLUG ) ),
				esc_html__( 'Settings', 'nibtrace-human-written' )
			)
		);

		return $links;
	}

	/**
	 * Dismisses the welcome card (admin-post.php), then returns to the settings screen.
	 */
	public function dismiss_welcome(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot change the settings of Nibtrace.', 'nibtrace-human-written' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::DISMISS_ACTION );

		$this->settings->dismiss_welcome();
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Prints the settings form.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = $this->settings->get();
		$option   = Settings::OPTION;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Nibtrace', 'nibtrace-human-written' ); ?></h1>
			<?php if ( ! $settings['welcome_dismissed'] ) : ?>
				<div class="card">
					<h2><?php esc_html_e( 'Welcome to Nibtrace', 'nibtrace-human-written' ); ?></h2>
					<p><?php esc_html_e( 'Nibtrace records how posts are written in the block editor and turns that record into facts: how much of a post was typed, pasted or added by tools, how long its writing took, and whether its record is intact.', 'nibtrace-human-written' ); ?></p>
					<ul class="ul-disc">
						<li><?php esc_html_e( 'Nothing is recorded until an author turns recording on for themselves, after reading what is kept, in the editor\'s Writing record sidebar.', 'nibtrace-human-written' ); ?></li>
						<li><?php esc_html_e( 'The records stay on this site; the plugin sends nothing to other services.', 'nibtrace-human-written' ); ?></li>
						<li><?php esc_html_e( 'Anyone who can edit a post sees its facts; each author can delete their own record of it. Personal data erasures delete the records; personal data exports list each writing session, and the full change log is exported with WP-CLI: wp nibtrace export.', 'nibtrace-human-written' ); ?></li>
						<li><?php esc_html_e( 'Authors can share the evidence of a post with a secret link that works without a login, and revoke it at any time. The replay of their writing is shown only if they include it.', 'nibtrace-human-written' ); ?></li>
						<li><?php esc_html_e( 'Tiers (Recorded, Mostly human-written, Human-written) arrive with their published criteria; until then posts say "Not judged yet".', 'nibtrace-human-written' ); ?></li>
						<?php
						/**
						 * Prints further lines of the welcome card, as list items, for the features
						 * that have settings on this screen.
						 */
						do_action( 'nibtrace_welcome_card_items' );
						?>
					</ul>
					<p><?php esc_html_e( 'Below, choose which content types can be recorded.', 'nibtrace-human-written' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::DISMISS_ACTION ); ?>" />
						<?php wp_nonce_field( self::DISMISS_ACTION ); ?>
						<?php submit_button( __( 'Got it', 'nibtrace-human-written' ), 'secondary', 'submit', false ); ?>
					</form>
				</div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( Settings::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Recorded content types', 'nibtrace-human-written' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Recorded content types', 'nibtrace-human-written' ); ?></legend>
								<input type="hidden" name="<?php echo esc_attr( $option . '[post_types][]' ); ?>" value="" />
								<?php foreach ( $this->settings->available_post_types() as $post_type ) : ?>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( $option . '[post_types][]' ); ?>" value="<?php echo esc_attr( $post_type->name ); ?>" <?php checked( in_array( $post_type->name, $settings['post_types'], true ) ); ?> />
										<?php echo esc_html( $post_type->label ); ?>
									</label><br />
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'Authors can record their writing in these content types after they turn recording on for themselves.', 'nibtrace-human-written' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Data on deletion', 'nibtrace-human-written' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $option . '[delete_data_on_uninstall]' ); ?>" value="1" <?php checked( $settings['delete_data_on_uninstall'] ); ?> />
								<?php esc_html_e( 'Delete all writing records when the plugin is deleted', 'nibtrace-human-written' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Off by default: the records are kept. While the plugin is not installed, WordPress cannot include them in personal data exports and erasures.', 'nibtrace-human-written' ); ?></p>
							<?php if ( is_multisite() ) : ?>
								<p class="description"><?php esc_html_e( 'Deleting this site from the network always deletes its records.', 'nibtrace-human-written' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				<?php do_settings_sections( self::SLUG ); ?>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
