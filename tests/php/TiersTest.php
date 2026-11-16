<?php
/**
 * Tests for counting and judging tiers, with the vectors the TypeScript side shares.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Evidence\Criteria;
use WrittenByHuman\Evidence\Facts;
use WrittenByHuman\Evidence\Tiers;

/**
 * @covers \WrittenByHuman\Evidence\Tiers
 * @covers \WrittenByHuman\Evidence\Criteria
 * @covers \WrittenByHuman\Evidence\Facts::count
 */
final class TiersTest extends TestCase {

	/**
	 * The shared vectors.
	 *
	 * @return array<string, mixed>
	 */
	private static function vectors(): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/vectors/tiers.json' ), true, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * Counting cases.
	 *
	 * @return array<string, array{list<array<mixed>>, array<string, int>, int}>
	 */
	public static function count_vectors(): array {
		$cases = array();
		foreach ( self::vectors()['counts'] as $case ) {
			$cases[ $case['name'] ] = array( $case['units'], $case['counts'], $case['excluded'] );
		}

		return $cases;
	}

	/**
	 * Tier cases.
	 *
	 * @return array<string, array{array<string, int>, int, array<string, int>|null, bool|null, string|null}>
	 */
	public static function tier_vectors(): array {
		$cases = array();
		foreach ( self::vectors()['tiers'] as $case ) {
			$cases[ $case['name'] ] = array( $case['counts'], $case['changed'], $case['criteria'], $case['signals'], $case['tier'] );
		}

		return $cases;
	}

	/**
	 * @dataProvider count_vectors
	 *
	 * @param list<array<mixed>> $units    Units with runs.
	 * @param array<string, int> $counts   Expected counts.
	 * @param int                $excluded Expected excluded characters.
	 */
	public function test_counts_match_the_shared_vectors( array $units, array $counts, int $excluded ): void {
		$this->assertSame( array( $counts, $excluded ), Facts::count( $units ) );
	}

	/**
	 * @dataProvider tier_vectors
	 *
	 * @param array<string, int>      $counts   Counts.
	 * @param int                     $changed  Sessions with a change.
	 * @param array<string, int>|null $criteria Fixture criteria.
	 * @param bool|null               $signals  Composition signals.
	 * @param string|null             $tier     Expected tier.
	 */
	public function test_tiers_match_the_shared_vectors( array $counts, int $changed, ?array $criteria, ?bool $signals, ?string $tier ): void {
		$fixture = null === $criteria ? null : new Criteria( $criteria['version'], $criteria['minCountable'], $criteria['mostlyPercent'], $criteria['humanPercent'] );

		$this->assertSame( $tier, Tiers::judge( $counts, $changed, $fixture, $signals ) );
	}

	public function test_no_criteria_are_published_yet_so_no_post_is_judged(): void {
		$this->assertNull( Criteria::current() );
	}

	public function test_published_criteria_are_read_oldest_first_and_a_malformed_list_publishes_nothing(): void {
		$versions = Criteria::published(
			array(
				'versions' => array(
					array(
						'version'        => 1,
						'min_countable'  => 300,
						'mostly_percent' => 80,
						'human_percent'  => 98,
					),
					array(
						'version'        => 2,
						'min_countable'  => 250,
						'mostly_percent' => 80,
						'human_percent'  => 97,
					),
				),
			)
		);

		$this->assertSame( array( 1, 2 ), array_map( static fn( Criteria $c ): int => $c->version, $versions ) );
		$this->assertSame( array(), Criteria::published( array( 'versions' => array( array( 'version' => 1 ) ) ) ) );
		$this->assertSame( array(), Criteria::published( 'not an object' ) );
	}
}
