<?php
/**
 * What the evidence page says, as plain text for its template.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Sharing;

use Nibtrace\Evidence\AuthorNote;
use Nibtrace\Evidence\Criteria;
use Nibtrace\Evidence\Facts;
use Nibtrace\Evidence\FactsText;
use Nibtrace\Evidence\Tiers;
use Nibtrace\Projection\Projector;
use Nibtrace\Recording\Deletions;
use Nibtrace\Recording\Integrity;

use const Nibtrace\REST_NAMESPACE;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the evidence page's content (PLAN.md sections 2 and 5): the post and its state, the
 * fingerprint of the judged version, the facts and tier of the whole post, the note about other
 * people's sessions (decision W20), deletions, integrity and the author note. It uses the words
 * of the Writing record sidebar (src/evidence/display.ts), in the site's language and time zone.
 * Every value is plain text; the template escapes it.
 *
 * @phpstan-import-type LinkRow from Links
 * @phpstan-import-type CheckData from TextCheck
 * @phpstan-type Row array{term: string, value: string}
 * @phpstan-type Message array{text: string, warning: bool}
 * @phpstan-type EvidenceData array{title: string, state: string, shared_by: string, expiry: string, fingerprint: list<Row>, facts: list<Row>, unrecorded: string, record: list<Row>, others: string, deletions: list<string>, tier: string, integrity: list<Message>, note: string, link: string, check: CheckData, replay: array{url: string}|null}
 */
final class EvidenceView {

	/**
	 * Constructor.
	 *
	 * @param Facts     $facts     Facts of saved content.
	 * @param Deletions $deletions Deletion markers of the records.
	 * @param Integrity $integrity Integrity checks of the records.
	 * @param Projector $projector PHP projector, for the word count.
	 * @param TextCheck $check     The text check's paragraph hashes.
	 */
	public function __construct(
		private readonly Facts $facts,
		private readonly Deletions $deletions,
		private readonly Integrity $integrity,
		private readonly Projector $projector,
		private readonly TextCheck $check
	) {
	}

	/**
	 * The page's content for an available link.
	 *
	 * @param array<mixed> $link  Link.
	 * @param \WP_Post     $post  Its post.
	 * @param string       $token The link's token, for the replay's routes.
	 * @return array<string, mixed>
	 * @phpstan-param LinkRow $link
	 * @phpstan-return EvidenceData
	 */
	public function build( array $link, \WP_Post $post, string $token ): array {
		$facts    = $this->facts->of_post( $post );
		$counts   = $facts['counts'];
		$whole    = $counts['typed'] + $counts['pasted'] + $counts['unattributed'] + $counts['unrecorded'];
		$criteria = Criteria::current();
		$tier     = Tiers::judge( $counts, $facts['changed_sessions'], $criteria, null );
		$creator  = get_userdata( $link['creator_id'] );

		$labels = FactsText::labels();

		$rows = array(
			self::row( $labels['typed'], FactsText::share( $counts['typed'], $whole ) ),
			self::row( $labels['pasted'], FactsText::share( $counts['pasted'], $whole ) ),
			self::row( $labels['unattributed'], FactsText::share( $counts['unattributed'], $whole ) ),
			self::row( $labels['unrecorded'], FactsText::share( $counts['unrecorded'], $whole ) ),
		);
		if ( $facts['excluded'] > 0 ) {
			$rows[] = self::row( $labels['excluded'], FactsText::characters( $facts['excluded'] ) );
		}

		$record = array(
			self::row( $labels['time'], FactsText::duration( $facts['active_ms'] ) ),
			self::row( $labels['sessions'], number_format_i18n( $facts['sessions'] ) ),
		);
		if ( $facts['contributors'] > 1 ) {
			$record[] = self::row( $labels['people'], number_format_i18n( $facts['contributors'] ) );
		}

		return array(
			'title'       => '' !== $post->post_title ? $post->post_title : __( '(no title)', 'nibtrace-human-written' ),
			'state'       => self::state( $post->post_status ),
			'shared_by'   => $creator instanceof \WP_User ? $creator->display_name : '',
			'expiry'      => null === $link['expires_at']
				? __( 'This link does not expire.', 'nibtrace-human-written' )
				/* translators: %s: date and time. */
				: sprintf( __( 'This link works until %s.', 'nibtrace-human-written' ), FactsText::time( $link['expires_at'] . ' UTC' ) ),
			'fingerprint' => array(
				self::row( __( 'Words', 'nibtrace-human-written' ), number_format_i18n( $this->words( $post ) ) ),
				self::row( __( 'Last recorded change', 'nibtrace-human-written' ), null === $facts['last_at'] ? __( 'None yet', 'nibtrace-human-written' ) : FactsText::time( $facts['last_at'] ) ),
			),
			'facts'       => $rows,
			'unrecorded'  => $counts['unrecorded'] > 0
				/* translators: %s: number of characters. */
				? sprintf( _n( '%s character is not recorded. Text counts as not recorded when it was in the post before recording started, changed outside the editor, or came after the record reached its size limit; the record cannot tell these apart.', '%s characters are not recorded. Text counts as not recorded when it was in the post before recording started, changed outside the editor, or came after the record reached its size limit; the record cannot tell these apart.', $counts['unrecorded'], 'nibtrace-human-written' ), number_format_i18n( $counts['unrecorded'] ) )
				: '',
			'record'      => $record,
			'others'      => $facts['contributors'] > 1
				/* translators: %s: number of people. */
				? sprintf( _n( 'The record also holds the sessions of %s other person. The facts and the tier cover the whole post.', 'The record also holds the sessions of %s other people. The facts and the tier cover the whole post.', $facts['contributors'] - 1, 'nibtrace-human-written' ), number_format_i18n( $facts['contributors'] - 1 ) )
				: '',
			'deletions'   => array_map(
				static fn( array $marker ): string => sprintf(
					/* translators: 1: date and time; 2: number of sessions. */
					_n( 'Part of the record was deleted by its author on %1$s (%2$s session).', 'Part of the record was deleted by its author on %1$s (%2$s sessions).', $marker['sessions'], 'nibtrace-human-written' ),
					FactsText::time( $marker['at'] ),
					number_format_i18n( $marker['sessions'] )
				),
				$this->deletions->markers( $post->ID )
			),
			'tier'        => FactsText::tier( $tier, $criteria, $facts['changed_sessions'] ),
			'integrity'   => $this->integrity_messages( $post->ID ),
			'note'        => AuthorNote::of( $post->ID ),
			'link'        => AuthorNote::link_of( $post->ID ),
			'check'       => $this->check->data( $link, $post ),
			'replay'      => $link['replay'] ? array( 'url' => rest_url( REST_NAMESPACE . '/evidence/' . $token ) ) : null,
		);
	}

	/**
	 * Words of the saved text, excluded blocks left out: half of the fingerprint.
	 *
	 * @param \WP_Post $post Post.
	 */
	private function words( \WP_Post $post ): int {
		$words = 0;
		foreach ( $this->projector->project( wp_check_invalid_utf8( $post->post_content, true ) ) as $unit ) {
			if ( ! $unit['excluded'] ) {
				$words += count( (array) preg_split( '/[\s\x{00A0}]+/u', $unit['text'], -1, PREG_SPLIT_NO_EMPTY ) );
			}
		}

		return $words;
	}

	/**
	 * What the integrity checks found, as the sidebar says it.
	 *
	 * @param int $post_id Post ID.
	 * @return list<array{text: string, warning: bool}>
	 */
	private function integrity_messages( int $post_id ): array {
		$integrity = $this->integrity->of_post( $post_id );
		$messages  = array();
		foreach ( $integrity['failing'] as $failing ) {
			$messages[] = array(
				/* translators: %s: date and time the session started. */
				'text'    => sprintf( __( 'This record failed its integrity check: the session started on %s was changed after it was written.', 'nibtrace-human-written' ), FactsText::time( $failing['started_at'] ) ),
				'warning' => true,
			);
		}
		if ( array() === $integrity['failing'] ) {
			$messages[] = array(
				'text'    => null === $integrity['checked_at']
					? __( 'No finished session has been checked yet. Finished sessions are checked in the background every hour.', 'nibtrace-human-written' )
					/* translators: %s: date and time. */
					: sprintf( __( 'Every checked session passed its last integrity check; the oldest of these checks ran on %s.', 'nibtrace-human-written' ), FactsText::time( $integrity['checked_at'] ) ),
				'warning' => false,
			);
		}
		if ( $integrity['unchecked'] > 0 ) {
			$messages[] = array(
				/* translators: %s: number of sessions. */
				'text'    => sprintf( _n( '%s finished session waits for its first check.', '%s finished sessions wait for their first check.', $integrity['unchecked'], 'nibtrace-human-written' ), number_format_i18n( $integrity['unchecked'] ) ),
				'warning' => false,
			);
		}

		return $messages;
	}

	/**
	 * A post state in words.
	 *
	 * @param string $status Post status.
	 */
	private static function state( string $status ): string {
		return match ( $status ) {
			'publish' => __( 'Published', 'nibtrace-human-written' ),
			'future'  => __( 'Scheduled', 'nibtrace-human-written' ),
			'pending' => __( 'Pending review', 'nibtrace-human-written' ),
			'private' => __( 'Private', 'nibtrace-human-written' ),
			default   => __( 'Draft, not published', 'nibtrace-human-written' ),
		};
	}

	/**
	 * One term and value.
	 *
	 * @param string $term  Term.
	 * @param string $value Value.
	 * @return array{term: string, value: string}
	 */
	private static function row( string $term, string $value ): array {
		return array(
			'term'  => $term,
			'value' => $value,
		);
	}
}
