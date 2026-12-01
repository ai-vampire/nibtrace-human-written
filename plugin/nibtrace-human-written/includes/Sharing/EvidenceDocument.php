<?php
/**
 * The evidence page's document.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Sharing;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the evidence page's document (PLAN.md section 5): its own landmarks, language and
 * headings, the plugin's stylesheet and nothing else. Every value is plain text and is escaped
 * here.
 *
 * @phpstan-import-type PageView from EvidencePage
 * @phpstan-import-type CheckData from TextCheck
 */
final class EvidenceDocument {

	/**
	 * Prints a document.
	 *
	 * @param array<string, mixed> $view What the page shows.
	 * @phpstan-param PageView $view
	 */
	public static function render( array $view ): void {
		$evidence = $view['evidence'];
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( $view['lang'] ); ?>" dir="<?php echo esc_attr( $view['dir'] ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title><?php echo esc_html( $view['document_title'] ); ?></title>
		<?php wp_print_styles( array( EvidencePage::STYLE ) ); ?>
</head>
<body class="nibtrace-evidence">
<header class="nibtrace-evidence__site">
	<p><?php echo esc_html( $view['site'] ); ?></p>
</header>
<main class="nibtrace-evidence__main">
		<?php if ( null === $evidence ) : ?>
	<h1><?php echo esc_html( $view['document_title'] ); ?></h1>
			<?php if ( 'limited' === $view['kind'] ) : ?>
		<p><?php esc_html_e( 'This evidence was asked for too often from your address. Try again in a few minutes.', 'nibtrace-human-written' ); ?></p>
	<?php else : ?>
		<p><?php esc_html_e( 'The link may have been revoked, it may have expired, or the post may have been removed. Ask whoever sent it for a new one.', 'nibtrace-human-written' ); ?></p>
	<?php endif; ?>
		<?php else : ?>
	<h1><?php esc_html_e( 'Writing evidence', 'nibtrace-human-written' ); ?></h1>
	<p class="nibtrace-evidence__post">
		<span class="nibtrace-evidence__title"><?php echo esc_html( $evidence['title'] ); ?></span>
		<span class="nibtrace-evidence__state"><?php echo esc_html( $evidence['state'] ); ?></span>
	</p>
			<?php if ( '' !== $evidence['shared_by'] ) : ?>
		<p>
				<?php
				/* translators: %s: name of the person who shared the evidence. */
				printf( esc_html__( 'Shared by %s.', 'nibtrace-human-written' ), esc_html( $evidence['shared_by'] ) );
				?>
		</p>
	<?php endif; ?>
	<p><?php esc_html_e( 'This page shows the post as it is now: a later edit of the post changes what it says.', 'nibtrace-human-written' ); ?></p>

	<section aria-labelledby="nibtrace-version">
		<h2 id="nibtrace-version"><?php esc_html_e( 'The version judged', 'nibtrace-human-written' ); ?></h2>
		<dl class="nibtrace-evidence__list">
			<?php foreach ( $evidence['fingerprint'] as $row ) : ?>
				<dt><?php echo esc_html( $row['term'] ); ?></dt>
				<dd><?php echo esc_html( $row['value'] ); ?></dd>
			<?php endforeach; ?>
		</dl>
	</section>

	<section aria-labelledby="nibtrace-check">
		<h2 id="nibtrace-check"><?php esc_html_e( 'Check a text you received', 'nibtrace-human-written' ); ?></h2>
		<p><?php esc_html_e( 'Paste the text you received, with its paragraphs on separate lines. Your browser compares each paragraph with the post as judged here; the text is not sent anywhere.', 'nibtrace-human-written' ); ?></p>
		<form id="nibtrace-check-form" class="nibtrace-evidence__check" hidden>
			<label for="nibtrace-check-text"><?php esc_html_e( 'Text to check', 'nibtrace-human-written' ); ?></label>
			<textarea id="nibtrace-check-text" rows="8"></textarea>
			<button type="submit"><?php esc_html_e( 'Check the text', 'nibtrace-human-written' ); ?></button>
		</form>
		<p id="nibtrace-check-unavailable" hidden><?php esc_html_e( 'The check needs a secure (https) connection, and this page was opened without one.', 'nibtrace-human-written' ); ?></p>
		<noscript><p><?php esc_html_e( 'The check needs JavaScript.', 'nibtrace-human-written' ); ?></p></noscript>
		<div id="nibtrace-check-result" role="status"></div>
	</section>

	<section aria-labelledby="nibtrace-tier">
		<h2 id="nibtrace-tier"><?php esc_html_e( 'Tier', 'nibtrace-human-written' ); ?></h2>
		<p><?php echo esc_html( $evidence['tier'] ); ?></p>
	</section>

	<section aria-labelledby="nibtrace-facts">
		<h2 id="nibtrace-facts"><?php esc_html_e( 'Facts', 'nibtrace-human-written' ); ?></h2>
		<p><?php esc_html_e( 'The saved text:', 'nibtrace-human-written' ); ?></p>
		<dl class="nibtrace-evidence__list">
			<?php foreach ( $evidence['facts'] as $row ) : ?>
				<dt><?php echo esc_html( $row['term'] ); ?></dt>
				<dd><?php echo esc_html( $row['value'] ); ?></dd>
			<?php endforeach; ?>
		</dl>
				<?php if ( '' !== $evidence['unrecorded'] ) : ?>
			<p><?php echo esc_html( $evidence['unrecorded'] ); ?></p>
		<?php endif; ?>
		<dl class="nibtrace-evidence__list">
			<?php foreach ( $evidence['record'] as $row ) : ?>
				<dt><?php echo esc_html( $row['term'] ); ?></dt>
				<dd><?php echo esc_html( $row['value'] ); ?></dd>
			<?php endforeach; ?>
		</dl>
				<?php if ( '' !== $evidence['others'] ) : ?>
			<p><?php echo esc_html( $evidence['others'] ); ?></p>
		<?php endif; ?>
				<?php foreach ( $evidence['deletions'] as $deletion ) : ?>
			<p><?php echo esc_html( $deletion ); ?></p>
		<?php endforeach; ?>
	</section>

	<section aria-labelledby="nibtrace-integrity">
		<h2 id="nibtrace-integrity"><?php esc_html_e( 'Integrity', 'nibtrace-human-written' ); ?></h2>
				<?php foreach ( $evidence['integrity'] as $message ) : ?>
					<?php if ( $message['warning'] ) : ?>
				<p class="nibtrace-evidence__warning"><strong><?php esc_html_e( 'Warning:', 'nibtrace-human-written' ); ?></strong> <?php echo esc_html( $message['text'] ); ?></p>
			<?php else : ?>
				<p><?php echo esc_html( $message['text'] ); ?></p>
			<?php endif; ?>
		<?php endforeach; ?>
	</section>

			<?php if ( '' !== $evidence['note'] || '' !== $evidence['link'] ) : ?>
		<section aria-labelledby="nibtrace-note">
			<h2 id="nibtrace-note"><?php esc_html_e( 'Author note', 'nibtrace-human-written' ); ?></h2>
				<?php if ( '' !== $evidence['note'] ) : ?>
				<p class="nibtrace-evidence__note"><?php echo esc_html( $evidence['note'] ); ?></p>
			<?php endif; ?>
				<?php if ( '' !== $evidence['link'] ) : ?>
				<p>
					<?php esc_html_e( 'Evidence elsewhere:', 'nibtrace-human-written' ); ?>
					<a href="<?php echo esc_url( $evidence['link'], array( 'http', 'https' ) ); ?>" rel="noopener noreferrer nofollow"><?php echo esc_html( $evidence['link'] ); ?></a>
				</p>
			<?php endif; ?>
		</section>
	<?php endif; ?>
			<?php if ( null !== $evidence['replay'] ) : ?>
		<section aria-labelledby="nibtrace-replay">
			<h2 id="nibtrace-replay"><?php esc_html_e( 'Replay of the writing', 'nibtrace-human-written' ); ?></h2>
			<p><?php esc_html_e( 'The replay shows how the text came about in the editor, in the sessions of the person who shared this page, with text that was deleted later. Text that was in the post before these sessions, or that changed between them, is shown as already in the post.', 'nibtrace-human-written' ); ?></p>
			<div id="nibtrace-replay-player" class="nibtrace-replay" hidden>
				<div class="nibtrace-replay__controls">
					<button type="button" id="nibtrace-replay-play"><?php esc_html_e( 'Play', 'nibtrace-human-written' ); ?></button>
					<label for="nibtrace-replay-speed"><?php esc_html_e( 'Speed', 'nibtrace-human-written' ); ?></label>
					<select id="nibtrace-replay-speed">
						<?php foreach ( array( 1, 2, 4, 8, 16 ) as $speed ) : ?>
							<option value="<?php echo esc_attr( (string) $speed ); ?>"<?php selected( 4, $speed ); ?>>
								<?php
								/* translators: %d: how many times faster than the writing happened. */
								echo esc_html( sprintf( __( '%d×', 'nibtrace-human-written' ), $speed ) );
								?>
							</option>
						<?php endforeach; ?>
					</select>
					<label class="nibtrace-replay__skip"><input type="checkbox" id="nibtrace-replay-skip" checked> <?php esc_html_e( 'Shorten pauses', 'nibtrace-human-written' ); ?></label>
					<button type="button" id="nibtrace-replay-final"><?php esc_html_e( 'Show the final text', 'nibtrace-human-written' ); ?></button>
				</div>
				<p id="nibtrace-replay-position" class="nibtrace-replay__position"></p>
				<ul class="nibtrace-replay__legend">
					<?php foreach ( self::origins() as $origin => $label ) : ?>
						<li><span class="nibtrace-origin nibtrace-origin--<?php echo esc_attr( $origin ); ?>" aria-hidden="true">Abc</span> <?php echo esc_html( $label ); ?></li>
					<?php endforeach; ?>
				</ul>
				<div id="nibtrace-replay-text" class="nibtrace-replay__text" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Replayed text', 'nibtrace-human-written' ); ?>"></div>
			</div>
			<noscript><p><?php esc_html_e( 'The replay needs JavaScript.', 'nibtrace-human-written' ); ?></p></noscript>
		</section>
	<?php endif; ?>
		<?php endif; ?>
</main>
<footer class="nibtrace-evidence__footer">
		<?php if ( null !== $evidence ) : ?>
		<p><?php echo esc_html( $evidence['expiry'] ); ?></p>
	<?php endif; ?>
	<p><?php esc_html_e( 'Recorded with Nibtrace, a WordPress plugin. The evidence shows how the text arrived in the editor; it is not a verdict on who wrote it.', 'nibtrace-human-written' ); ?></p>
</footer>
		<?php
		if ( null !== $evidence ) {
			self::print_script( $evidence['check'], $evidence['replay'] );
		}
		?>
</body>
</html>
		<?php
	}

	/**
	 * The origins as the replay labels them; text that was in the post before the creator's
	 * sessions, or that changed between them, is shown as already there, whoever wrote it
	 * (decisions W20 and W22).
	 *
	 * @return array<string, string>
	 */
	private static function origins(): array {
		return array(
			'typed'        => __( 'Typed in the editor', 'nibtrace-human-written' ),
			'pasted'       => __( 'Pasted', 'nibtrace-human-written' ),
			'unattributed' => __( 'Added by tools or of unknown origin', 'nibtrace-human-written' ),
			'unrecorded'   => __( 'Already in the post', 'nibtrace-human-written' ),
		);
	}

	/**
	 * Prints the script's data, as JSON that is never run, and the script: the text check, and
	 * the replay when the link includes it.
	 *
	 * @param array<string, mixed>    $check  What the check needs.
	 * @param array{url: string}|null $replay Where the replay's changes are, or null.
	 * @phpstan-param CheckData $check
	 */
	private static function print_script( array $check, ?array $replay ): void {
		$minimum = $check['minimum'];
		$data    = array(
			'replay'  => null === $replay ? null : array(
				'url'     => $replay['url'],
				'origins' => self::origins(),
				'strings' => array(
					'play'            => __( 'Play', 'nibtrace-human-written' ),
					'pause'           => __( 'Pause', 'nibtrace-human-written' ),
					'final'           => __( 'Show the final text', 'nibtrace-human-written' ),
					'back'            => __( 'Back to the replay', 'nibtrace-human-written' ),
					/* translators: 1: session number, 2: number of sessions, 3: date and time it started. */
					'session'         => __( 'Session %1$s of %2$s, started on %3$s.', 'nibtrace-human-written' ),
					'loading'         => __( 'Loading the record…', 'nibtrace-human-written' ),
					'failed'          => __( 'The replay could not be loaded. Try again later.', 'nibtrace-human-written' ),
					'incomplete'      => __( 'The rest of this session could not be read.', 'nibtrace-human-written' ),
					'end'             => __( 'This is the end of the record.', 'nibtrace-human-written' ),
					'empty'           => __( 'This record holds no sessions to replay.', 'nibtrace-human-written' ),
					'finalTitle'      => __( 'The text at the end of the record', 'nibtrace-human-written' ),
					'finalIncomplete' => __( 'Part of the record could not be read, so this text may be incomplete.', 'nibtrace-human-written' ),
					/* translators: %s: where the text came from, such as "Pasted". */
					'markStart'       => __( '[%s:', 'nibtrace-human-written' ),
					'markEnd'         => __( ']', 'nibtrace-human-written' ),
				),
			),
			'check'   => $check,
			'strings' => array(
				'share'     => __( 'Share of the checked paragraphs found in the post', 'nibtrace-human-written' ),
				'checked'   => __( 'Paragraphs checked', 'nibtrace-human-written' ),
				'unmatched' => __( 'Paragraphs that match no paragraph of the post', 'nibtrace-human-written' ),
				/* translators: %d: number of characters. */
				'tooShort'  => sprintf( _n( 'Paragraphs under %d character, not checked', 'Paragraphs under %d characters, not checked', $minimum, 'nibtrace-human-written' ), $minimum ),
				/* translators: %d: number of characters. */
				'nothing'   => sprintf( _n( 'Nothing to check: paste at least one paragraph of %d or more character.', 'Nothing to check: paste at least one paragraph of %d or more characters.', $minimum, 'nibtrace-human-written' ), $minimum ),
				'working'   => __( 'Checking…', 'nibtrace-human-written' ),
				'failed'    => __( 'The check could not run in this browser.', 'nibtrace-human-written' ),
			),
		);
		wp_print_inline_script_tag(
			(string) wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ),
			array(
				'type' => 'application/json',
				'id'   => 'nibtrace-evidence-data',
			)
		);
		wp_print_scripts( array( EvidencePage::SCRIPT ) );
	}
}
