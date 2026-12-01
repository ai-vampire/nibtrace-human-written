<?php
/**
 * The facts of a post's saved content.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Evidence;

use Nibtrace\Plugin;
use Nibtrace\Projection\Projector;
use Nibtrace\Projection\Text;
use Nibtrace\Recording\Replay;
use Nibtrace\Recording\Sessions;
use Nibtrace\Recording\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Computes what the evidence says about a post (PLAN.md sections 3.3 and 5).
 *
 * Facts describe the saved content. Its characters take their origins from the record by
 * the same matching as a session start, so text changed outside the recorder (another
 * editor, the REST API, a save that never reached the record) counts as unrecorded. The
 * result is cached in protected post meta together with what it was computed from: the hash
 * of the saved content and the record's fingerprint. When either differs, the facts are
 * computed again, so nothing has to run inside a save.
 *
 * @phpstan-type Counts array{typed: int, pasted: int, unattributed: int, unrecorded: int}
 * @phpstan-type FactsData array{version: int, saved_hash: string, record: string, counts: Counts, excluded: int, moved: int, sessions: int, changed_sessions: int, contributors: int, active_ms: int, first_at: string|null, last_at: string|null}
 */
final class Facts {

	/**
	 * Post meta key of the cached facts.
	 */
	public const META_KEY = Plugin::POST_META_PREFIX . 'facts';

	/**
	 * Version of the cached shape; a different version is computed again.
	 */
	public const VERSION = 1;

	/**
	 * Constructor.
	 *
	 * @param Store     $store     Database access, for the record's fingerprint.
	 * @param Sessions  $sessions  Sessions, for their checkpoints.
	 * @param Projector $projector PHP projector.
	 * @param Replay    $replay    Origin replay core, for the matching.
	 */
	public function __construct(
		private readonly Store $store,
		private readonly Sessions $sessions,
		private readonly Projector $projector,
		private readonly Replay $replay
	) {
	}

	/**
	 * The facts of a post, from the cache while it is current. A post without sessions is not
	 * cached: its facts are cheap, and opening a post in the editor must not leave a meta row.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<mixed>
	 * @phpstan-return FactsData
	 */
	public function of_post( \WP_Post $post ): array {
		$saved_hash = hash( 'sha256', $post->post_content );
		$record     = $this->store->record_fingerprint( $post->ID );
		$cached     = self::decode( get_post_meta( $post->ID, self::META_KEY, true ) );
		if ( null !== $cached && $saved_hash === $cached['saved_hash'] && $record === $cached['record'] ) {
			return $cached;
		}

		$facts = $this->compute( $post, $saved_hash, $record );
		if ( $facts['sessions'] > 0 ) {
			update_post_meta( $post->ID, self::META_KEY, wp_slash( (string) wp_json_encode( $facts ) ) );
		} elseif ( null !== $cached ) {
			delete_post_meta( $post->ID, self::META_KEY );
		}

		return $facts;
	}

	/**
	 * The cached facts of a post while they describe its saved content, without computing or
	 * writing anything: what public pages read, where a miss shows nothing (decision W25). The
	 * record's fingerprint is not compared, so a session that has not changed the text yet does
	 * not take the facts away; they are prepared again after the next save.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<mixed>|null
	 * @phpstan-return FactsData|null
	 */
	public function cached( \WP_Post $post ): ?array {
		$cached = self::decode( get_post_meta( $post->ID, self::META_KEY, true ) );

		return null !== $cached && hash( 'sha256', $post->post_content ) === $cached['saved_hash'] ? $cached : null;
	}

	/**
	 * Computes the facts without the cache.
	 *
	 * @param \WP_Post $post       Post.
	 * @param string   $saved_hash Hash of its saved content.
	 * @param string   $record     Fingerprint of its record.
	 * @return array<mixed>
	 * @phpstan-return FactsData
	 */
	public function compute( \WP_Post $post, string $saved_hash, string $record ): array {
		$history = $this->sessions->history_of_post( $post->ID );
		$units   = $this->projector->project( wp_check_invalid_utf8( $post->post_content, true ) );
		$state   = $this->replay->start_state( $units, $history );

		list( $counts, $excluded ) = self::count( $this->replay->unit_runs( $state ) );

		$summaries = $history->summaries();
		$moved     = 0;
		$changed   = 0;
		$active    = 0;
		$users     = array();
		$first     = null;
		$last      = null;
		foreach ( $summaries as $summary ) {
			$moved                                  += $summary['moved'];
			$changed                                += $summary['seq'] >= 1 ? 1 : 0;
			$active                                 += $summary['active_ms'];
			$users[ $summary['session']['user_id'] ] = true;
			$started                                 = $summary['session']['started_at'];
			$first                                   = null === $first || $started < $first ? $started : $first;
			$last                                    = max( $last ?? 0, $summary['last_ms'] );
		}

		return array(
			'version'          => self::VERSION,
			'saved_hash'       => $saved_hash,
			'record'           => $record,
			'counts'           => $counts,
			'excluded'         => $excluded,
			'moved'            => $moved,
			'sessions'         => count( $summaries ),
			'changed_sessions' => $changed,
			'contributors'     => count( $users ),
			'active_ms'        => $active,
			'first_at'         => null === $first ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $first . ' UTC' ) ),
			'last_at'          => null === $last ? null : gmdate( 'Y-m-d\TH:i:s\Z', intdiv( $last, 1000 ) ),
		);
	}

	/**
	 * Countable characters per origin of the counted units, and the countable characters of
	 * the excluded ones. Mirror of countOrigins() in src/evidence/tiers.ts.
	 *
	 * @param list<array<mixed>> $units Units with runs that cover their text.
	 * @return array{0: array{typed: int, pasted: int, unattributed: int, unrecorded: int}, 1: int}
	 * @phpstan-param list<array{text: string, excluded: bool, runs: list<array{0: int, 1: string}>}> $units
	 */
	public static function count( array $units ): array {
		$counts   = array(
			'typed'        => 0,
			'pasted'       => 0,
			'unattributed' => 0,
			'unrecorded'   => 0,
		);
		$excluded = 0;
		foreach ( $units as $unit ) {
			$chars = Text::code_points( $unit['text'] );
			$index = 0;
			foreach ( $unit['runs'] as $run ) {
				for ( $i = 0; $i < $run[0]; $i++, $index++ ) {
					if ( Text::is_whitespace( $chars[ $index ] ?? ' ' ) ) {
						continue;
					}
					if ( $unit['excluded'] ) {
						++$excluded;
					} elseif ( isset( $counts[ $run[1] ] ) ) {
						++$counts[ $run[1] ];
					}
				}
			}
		}

		return array( $counts, $excluded );
	}

	/**
	 * Reads cached facts, or null when they are missing, malformed or of another version.
	 *
	 * @param mixed $value Meta value.
	 * @return array<mixed>|null
	 * @phpstan-return FactsData|null
	 */
	private static function decode( mixed $value ): ?array {
		$data = is_string( $value ) ? json_decode( $value, true ) : null;
		if ( ! is_array( $data ) || self::VERSION !== ( $data['version'] ?? null ) || ! is_string( $data['saved_hash'] ?? null ) || ! is_string( $data['record'] ?? null ) ) {
			return null;
		}
		$counts = $data['counts'] ?? null;
		if ( ! is_array( $counts ) ) {
			return null;
		}
		$numbers = array();
		foreach ( array( 'typed', 'pasted', 'unattributed', 'unrecorded' ) as $origin ) {
			if ( ! is_int( $counts[ $origin ] ?? null ) ) {
				return null;
			}
			$numbers[ $origin ] = $counts[ $origin ];
		}
		$totals = array();
		foreach ( array( 'excluded', 'moved', 'sessions', 'changed_sessions', 'contributors', 'active_ms' ) as $key ) {
			if ( ! is_int( $data[ $key ] ?? null ) ) {
				return null;
			}
			$totals[ $key ] = $data[ $key ];
		}
		$first = $data['first_at'] ?? null;
		$last  = $data['last_at'] ?? null;
		if ( ( null !== $first && ! is_string( $first ) ) || ( null !== $last && ! is_string( $last ) ) ) {
			return null;
		}

		return array(
			'version'          => self::VERSION,
			'saved_hash'       => $data['saved_hash'],
			'record'           => $data['record'],
			'counts'           => $numbers,
			'excluded'         => $totals['excluded'],
			'moved'            => $totals['moved'],
			'sessions'         => $totals['sessions'],
			'changed_sessions' => $totals['changed_sessions'],
			'contributors'     => $totals['contributors'],
			'active_ms'        => $totals['active_ms'],
			'first_at'         => $first,
			'last_at'          => $last,
		);
	}
}
