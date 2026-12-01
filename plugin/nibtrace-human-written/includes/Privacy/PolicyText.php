<?php
/**
 * Suggested wording for the site's privacy policy.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the plugin's section to the privacy policy guide (Settings > Privacy > Policy guide),
 * from which a site owner copies what applies (PLAN.md section 4). It describes what this
 * version does; a later version that changes it updates the text, and WordPress then tells the
 * site owner that the suggested text changed.
 */
final class PolicyText {

	/**
	 * Adds the section. Runs on admin_init, where the policy guide's function exists.
	 */
	public function add(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( __( 'Nibtrace', 'nibtrace-human-written' ), $this->content() );
		}
	}

	/**
	 * The section as HTML: guidance for the site owner, then the suggested text.
	 */
	public function content(): string {
		$guidance  = array(
			__( 'Nibtrace records how posts are written in the block editor, but only for authors who turn recording on for themselves after reading a notice. Adapt the text below to how your site uses it. If you ask employees or contractors to turn recording on, check the local rules on employee monitoring first.', 'nibtrace-human-written' ),
		);
		$suggested = array(
			__( 'When you turn on the writing record for yourself in the post editor, this site records how you write posts there: the text you add and remove, and when, in short intervals, including text you delete later, and whether text was typed, pasted or dropped in. It does not record the timing of individual key presses. It also keeps when each writing session started and ended, your active writing time, and when you accepted the recording notice. Until the site confirms that it received them, your latest changes wait in your browser\'s storage on that device.', 'nibtrace-human-written' ),
			__( 'People who can edit a post see a summary of its record: the shares of typed, pasted and unrecorded text, the writing time, the number of sessions and the author note. The record stays on this site; the plugin does not send it to other services.', 'nibtrace-human-written' ),
			__( 'The record of a post is kept until you delete it from the post editor, the post is deleted, your account is deleted, or the record is erased at your request. When part of a record is deleted, the post keeps a note of when that happened and how many sessions were removed, without whose they were.', 'nibtrace-human-written' ),
			__( 'If you share the evidence of a post with a secret link, anyone who holds the link can open a page with the post\'s title and state, your name, the facts of the post\'s record, the author note and its link, and, if you include it, a replay of your writing sessions on the post, which shows text you deleted later and, while the post is not public, text the public cannot see. The site keeps when each link was created, expires, was revoked and was last opened. You can revoke a link at any time; it is deleted with your record of the post.', 'nibtrace-human-written' ),
			__( 'If this site shows the writing record badge, readers of the posts you write in see a summary of their record under them: the time spent writing, the sessions, how much of the text was typed and pasted, and notes when several people wrote a post or part of its record was deleted. You can hide the badge on any post.', 'nibtrace-human-written' ),
			__( 'When someone opens an evidence page, the site counts their requests under a keyed hash of their IP address, to limit how often the page can be asked for. The count expires after ten minutes and is then removed in WordPress\'s regular cleanup of expired data. The address itself is not stored.', 'nibtrace-human-written' ),
			__( 'You can ask for an export or the erasure of your writing record through this site\'s personal data requests. The export lists your recording preferences, a summary of each writing session and your evidence links; the full change log of your sessions is provided on request.', 'nibtrace-human-written' ),
		);

		$html = '';
		foreach ( $guidance as $paragraph ) {
			$html .= '<p class="privacy-policy-tutorial">' . esc_html( $paragraph ) . "</p>\n";
		}
		foreach ( $suggested as $index => $paragraph ) {
			$label = 0 === $index ? '<strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'nibtrace-human-written' ) . '</strong> ' : '';
			$html .= '<p>' . $label . esc_html( $paragraph ) . "</p>\n";
		}

		return $html;
	}
}
