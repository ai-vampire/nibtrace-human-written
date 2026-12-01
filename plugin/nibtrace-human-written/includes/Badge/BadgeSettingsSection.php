<?php
/**
 * The reader badge's part of the settings screen.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Badge;

use Nibtrace\Evidence\FactsText;
use Nibtrace\Settings\SettingsPage;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the badge's section to Settings > Nibtrace through the Settings API, and its
 * line to the welcome card (decisions V5 and W24): whether readers see the badge, where, on
 * which content types, what it shows and what it is called.
 */
final class BadgeSettingsSection {

	/**
	 * Identifier of the section.
	 */
	private const SECTION = 'nibtrace_badge';

	/**
	 * Constructor.
	 *
	 * @param BadgeSettings $settings Badge settings.
	 */
	public function __construct( private readonly BadgeSettings $settings ) {
	}

	/**
	 * Adds the section and its fields (admin_init).
	 */
	public function add(): void {
		add_settings_section( self::SECTION, __( 'Reader badge', 'nibtrace-human-written' ), array( $this, 'render_intro' ), SettingsPage::SLUG );
		add_settings_field( 'nibtrace_badge_enabled', __( 'Reader badge', 'nibtrace-human-written' ), array( $this, 'render_enabled' ), SettingsPage::SLUG, self::SECTION );
		add_settings_field( 'nibtrace_badge_placement', __( 'Placement', 'nibtrace-human-written' ), array( $this, 'render_placement' ), SettingsPage::SLUG, self::SECTION );
		add_settings_field( 'nibtrace_badge_post_types', __( 'Content types', 'nibtrace-human-written' ), array( $this, 'render_post_types' ), SettingsPage::SLUG, self::SECTION );
		add_settings_field( 'nibtrace_badge_notice_from', __( 'Who must have been told', 'nibtrace-human-written' ), array( $this, 'render_notice_from' ), SettingsPage::SLUG, self::SECTION );
		add_settings_field( 'nibtrace_badge_items', __( 'What it shows', 'nibtrace-human-written' ), array( $this, 'render_items' ), SettingsPage::SLUG, self::SECTION );
		add_settings_field( 'nibtrace_badge_label', __( 'Label', 'nibtrace-human-written' ), array( $this, 'render_label' ), SettingsPage::SLUG, self::SECTION, array( 'label_for' => 'nibtrace-badge-label' ) );
	}

	/**
	 * Prints the badge's line in the welcome card.
	 */
	public function render_welcome_item(): void {
		?>
		<li><?php esc_html_e( 'Readers can see a writing record badge under posts once you turn it on below; it is off until then, and each author can hide it on their posts.', 'nibtrace-human-written' ); ?></li>
		<?php
	}

	/**
	 * Prints what the section is about.
	 */
	public function render_intro(): void {
		?>
		<p><?php esc_html_e( 'The badge shows readers how a post was written, from its writing record: a label that opens to the facts. It shows only on posts whose writers accepted the current recording notice, as chosen below, and where nobody hid it, and never when the record failed its integrity check. It contains no link and loads no script.', 'nibtrace-human-written' ); ?></p>
		<?php
	}

	/**
	 * Prints the switch that turns the badge on.
	 */
	public function render_enabled(): void {
		$settings = $this->settings->get();
		?>
		<label>
			<input type="checkbox" name="<?php echo esc_attr( BadgeSettings::OPTION . '[enabled]' ); ?>" value="1" <?php checked( $settings['enabled'] ); ?> />
			<?php esc_html_e( 'Show readers the writing record badge', 'nibtrace-human-written' ); ?>
		</label>
		<p class="description"><?php esc_html_e( 'Off by default. Pages saved by a page cache keep the badge as it was until the cache is renewed.', 'nibtrace-human-written' ); ?></p>
		<?php
	}

	/**
	 * Prints where the badge goes.
	 */
	public function render_placement(): void {
		$settings = $this->settings->get();
		$choices  = array(
			'after'  => __( 'After the content', 'nibtrace-human-written' ),
			'before' => __( 'Before the content', 'nibtrace-human-written' ),
			'block'  => __( 'Only where the Writing record badge block is placed', 'nibtrace-human-written' ),
		);
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Placement', 'nibtrace-human-written' ); ?></legend>
			<?php foreach ( $choices as $value => $label ) : ?>
				<label>
					<input type="radio" name="<?php echo esc_attr( BadgeSettings::OPTION . '[placement]' ); ?>" value="<?php echo esc_attr( $value ); ?>" <?php checked( $settings['placement'], $value ); ?> />
					<?php echo esc_html( $label ); ?>
				</label><br />
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'The Writing record badge block shows the badge only with the last choice; with the others it stays empty. Placed both in a post and in a template, the block in the post shows the badge.', 'nibtrace-human-written' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * Prints the content types that can show the badge.
	 */
	public function render_post_types(): void {
		$settings = $this->settings->get();
		$recorded = $this->settings->available_post_types();
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Content types', 'nibtrace-human-written' ); ?></legend>
			<input type="hidden" name="<?php echo esc_attr( BadgeSettings::OPTION . '[post_types][]' ); ?>" value="" />
			<?php foreach ( $recorded as $post_type ) : ?>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( BadgeSettings::OPTION . '[post_types][]' ); ?>" value="<?php echo esc_attr( $post_type->name ); ?>" <?php checked( in_array( $post_type->name, $settings['post_types'], true ) ); ?> />
					<?php echo esc_html( $post_type->label ); ?>
				</label><br />
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'Only recorded content types can show the badge.', 'nibtrace-human-written' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * Prints whose acceptance of the recording notice a post needs.
	 */
	public function render_notice_from(): void {
		$settings = $this->settings->get();
		$choices  = array(
			'writers' => __( 'Everyone who wrote in the post accepted the current recording notice', 'nibtrace-human-written' ),
			'author'  => __( 'The post\'s author accepted it, whichever notice the others accepted', 'nibtrace-human-written' ),
		);
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'Who must have been told', 'nibtrace-human-written' ); ?></legend>
			<?php foreach ( $choices as $value => $label ) : ?>
				<label>
					<input type="radio" name="<?php echo esc_attr( BadgeSettings::OPTION . '[notice_from]' ); ?>" value="<?php echo esc_attr( $value ); ?>" <?php checked( $settings['notice_from'], $value ); ?> />
					<?php echo esc_html( $label ); ?>
				</label><br />
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'The current notice tells writers that readers can see a summary of the record. Writers who accepted only the earlier notice see the new one the next time they open the editor\'s Writing record.', 'nibtrace-human-written' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * Prints what the badge can show.
	 */
	public function render_items(): void {
		$settings = $this->settings->get();
		$labels   = FactsText::labels();
		$items    = array(
			'tier'         => __( 'The tier, once tiers are judged', 'nibtrace-human-written' ),
			'typed'        => $labels['typed'],
			'pasted'       => $labels['pasted'],
			'unattributed' => $labels['unattributed'],
			'unrecorded'   => $labels['unrecorded'],
			'excluded'     => $labels['excluded'],
			'time'         => $labels['time'],
			'sessions'     => $labels['sessions'],
			'contributors' => __( 'A note when several people wrote the post', 'nibtrace-human-written' ),
			'deletions'    => __( 'A note when part of the record was deleted by its author', 'nibtrace-human-written' ),
		);
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'What it shows', 'nibtrace-human-written' ); ?></legend>
			<input type="hidden" name="<?php echo esc_attr( BadgeSettings::OPTION . '[items][]' ); ?>" value="" />
			<?php foreach ( $items as $item => $label ) : ?>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( BadgeSettings::OPTION . '[items][]' ); ?>" value="<?php echo esc_attr( $item ); ?>" <?php checked( in_array( $item, $settings['items'], true ) ); ?> />
					<?php echo esc_html( $label ); ?>
				</label><br />
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'Shares are of the countable characters of the post, as the evidence page shows them; the notes name nobody and count nothing.', 'nibtrace-human-written' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * Prints the label field.
	 */
	public function render_label(): void {
		$settings = $this->settings->get();
		?>
		<input type="text" class="regular-text" id="nibtrace-badge-label" name="<?php echo esc_attr( BadgeSettings::OPTION . '[label]' ); ?>" value="<?php echo esc_attr( $settings['label'] ); ?>" maxlength="<?php echo esc_attr( (string) BadgeSettings::MAX_LABEL_LENGTH ); ?>" placeholder="<?php esc_attr_e( 'Writing record', 'nibtrace-human-written' ); ?>" />
		<p class="description"><?php esc_html_e( 'What the closed badge says. Empty for the default: the tier once tiers are judged, "Writing record" until then.', 'nibtrace-human-written' ); ?></p>
		<?php
	}
}
