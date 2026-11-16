<?php
/**
 * The plugin's settings screen under Settings, and its link on the Plugins screen.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Renders Settings > Written by Human. Saving goes through the Settings API (options.php),
 * which checks the nonce and the capability and calls Settings::sanitize(). Until an
 * administrator dismisses it, a welcome card above the form says what the plugin does; there
 * is no redirect and no notice elsewhere (PLAN.md section 4).
 */
final class SettingsPage {

	/**
	 * Menu slug of the screen.
	 */
	public const SLUG = 'written-by-human';

	/**
	 * Admin-post action and nonce action that dismiss the welcome card.
	 */
	public const DISMISS_ACTION = 'written_by_human_dismiss_welcome';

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
			__( 'Written by Human', 'written-by-human' ),
			__( 'Written by Human', 'written-by-human' ),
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
				esc_html__( 'Settings', 'written-by-human' )
			)
		);

		return $links;
	}

	/**
	 * Dismisses the welcome card (admin-post.php), then returns to the settings screen.
	 */
	public function dismiss_welcome(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot change the settings of Written by Human.', 'written-by-human' ), '', array( 'response' => 403 ) );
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
			<h1><?php esc_html_e( 'Written by Human', 'written-by-human' ); ?></h1>
			<?php if ( ! $settings['welcome_dismissed'] ) : ?>
				<div class="card">
					<h2><?php esc_html_e( 'Welcome to Written by Human', 'written-by-human' ); ?></h2>
					<p><?php esc_html_e( 'Written by Human records how posts are written in the block editor and turns that record into facts: how much of a post was typed, pasted or added by tools, how long its writing took, and whether its record is intact.', 'written-by-human' ); ?></p>
					<ul class="ul-disc">
						<li><?php esc_html_e( 'Nothing is recorded until an author turns recording on for themselves, after reading what is kept, in the editor\'s Writing record sidebar.', 'written-by-human' ); ?></li>
						<li><?php esc_html_e( 'The records stay on this site. Nothing is sent anywhere.', 'written-by-human' ); ?></li>
						<li><?php esc_html_e( 'Anyone who can edit a post sees its facts; each author can delete their own record of it. Personal data erasures delete the records; personal data exports list each writing session, and the full change log is exported with WP-CLI: wp written-by-human export.', 'written-by-human' ); ?></li>
						<li><?php esc_html_e( 'Tiers (Recorded, Mostly human-written, Human-written) arrive with their published criteria; until then posts say "Not judged yet".', 'written-by-human' ); ?></li>
					</ul>
					<p><?php esc_html_e( 'Below, choose which content types can be recorded.', 'written-by-human' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::DISMISS_ACTION ); ?>" />
						<?php wp_nonce_field( self::DISMISS_ACTION ); ?>
						<?php submit_button( __( 'Got it', 'written-by-human' ), 'secondary', 'submit', false ); ?>
					</form>
				</div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
				<?php settings_fields( Settings::GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Recorded content types', 'written-by-human' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Recorded content types', 'written-by-human' ); ?></legend>
								<input type="hidden" name="<?php echo esc_attr( $option . '[post_types][]' ); ?>" value="" />
								<?php foreach ( $this->settings->available_post_types() as $post_type ) : ?>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( $option . '[post_types][]' ); ?>" value="<?php echo esc_attr( $post_type->name ); ?>" <?php checked( in_array( $post_type->name, $settings['post_types'], true ) ); ?> />
										<?php echo esc_html( $post_type->label ); ?>
									</label><br />
								<?php endforeach; ?>
								<p class="description"><?php esc_html_e( 'Authors can record their writing in these content types after they turn recording on for themselves.', 'written-by-human' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Data on deletion', 'written-by-human' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $option . '[delete_data_on_uninstall]' ); ?>" value="1" <?php checked( $settings['delete_data_on_uninstall'] ); ?> />
								<?php esc_html_e( 'Delete all writing records when the plugin is deleted', 'written-by-human' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Off by default: the records are kept. While the plugin is not installed, WordPress cannot include them in personal data exports and erasures.', 'written-by-human' ); ?></p>
							<?php if ( is_multisite() ) : ?>
								<p class="description"><?php esc_html_e( 'Deleting this site from the network always deletes its records.', 'written-by-human' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
