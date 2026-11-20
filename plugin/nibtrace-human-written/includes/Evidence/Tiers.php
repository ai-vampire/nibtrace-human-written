<?php
/**
 * The tier of a post.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Evidence;

defined( 'ABSPATH' ) || exit;

/**
 * Judges a post's tier from its facts (PLAN.md section 3.3). Mirror of src/evidence/tiers.ts;
 * the shared vectors in tests/vectors/tiers.json keep both in step.
 */
final class Tiers {

	/**
	 * At least one recorded session with at least one change.
	 */
	public const RECORDED = 'recorded';

	/**
	 * Typed share at or above the criteria's "mostly" share.
	 */
	public const MOSTLY_HUMAN_WRITTEN = 'mostly_human_written';

	/**
	 * Typed share at or above the criteria's "human" share, and the composition signals pass.
	 */
	public const HUMAN_WRITTEN = 'human_written';

	/**
	 * Judges a tier.
	 *
	 * @param array<string, int> $counts           Countable characters per origin of the saved
	 *                                             content (excluded text is not in them).
	 * @param int                $changed_sessions Sessions with at least one recorded change.
	 * @param Criteria|null      $criteria         Criteria, or null when none are in force.
	 * @param bool|null          $signals_pass     Whether the composition signals pass, or null
	 *                                             when they were not computed.
	 * @return string|null The tier, or null when the post is not judged: no criteria, or no
	 *                     recorded change.
	 * @phpstan-param array{typed: int, pasted: int, unattributed: int, unrecorded: int} $counts
	 */
	public static function judge( array $counts, int $changed_sessions, ?Criteria $criteria, ?bool $signals_pass ): ?string {
		if ( null === $criteria || $changed_sessions < 1 ) {
			return null;
		}
		$countable = $counts['typed'] + $counts['pasted'] + $counts['unattributed'] + $counts['unrecorded'];
		if ( 0 === $countable || $countable < $criteria->min_countable ) {
			return self::RECORDED;
		}
		if ( true === $signals_pass && $counts['typed'] * 100 >= $criteria->human_percent * $countable ) {
			return self::HUMAN_WRITTEN;
		}
		if ( $counts['typed'] * 100 >= $criteria->mostly_percent * $countable ) {
			return self::MOSTLY_HUMAN_WRITTEN;
		}

		return self::RECORDED;
	}

	/**
	 * The name of a tier as people read it.
	 *
	 * @param string $tier Tier.
	 * @throws \InvalidArgumentException When the tier is not one of the three.
	 */
	public static function label( string $tier ): string {
		return match ( $tier ) {
			self::RECORDED             => __( 'Recorded', 'nibtrace-human-written' ),
			self::MOSTLY_HUMAN_WRITTEN => __( 'Mostly human-written', 'nibtrace-human-written' ),
			self::HUMAN_WRITTEN        => __( 'Human-written', 'nibtrace-human-written' ),
			default                    => throw new \InvalidArgumentException( 'Unknown tier: ' . esc_html( $tier ) ),
		};
	}
}
