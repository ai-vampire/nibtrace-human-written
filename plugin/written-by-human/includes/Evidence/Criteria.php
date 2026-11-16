<?php
/**
 * The criteria a post's tier is judged by.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Evidence;

defined( 'ABSPATH' ) || exit;

/**
 * One version of the criteria (PLAN.md section 3.3). Shares are whole percentages, so both
 * languages compare integers. The values of a version never change once it is published;
 * every judgement records the version it used.
 */
final class Criteria {

	/**
	 * Constructor.
	 *
	 * @param int $version        Criteria version.
	 * @param int $min_countable  Countable characters a post needs before it can get more than
	 *                            "Recorded" (decision P12).
	 * @param int $mostly_percent Typed share, in percent, for "Mostly human-written".
	 * @param int $human_percent  Typed share, in percent, for "Human-written" (with the
	 *                            composition signals).
	 */
	public function __construct(
		public readonly int $version,
		public readonly int $min_countable,
		public readonly int $mostly_percent,
		public readonly int $human_percent
	) {
	}

	/**
	 * The criteria in force: the latest version published in criteria.json. The list is empty
	 * until version 1 is frozen from the calibration samples (decision W13); until then no
	 * post is judged.
	 */
	public static function current(): ?self {
		$versions = self::published( wp_json_file_decode( __DIR__ . '/criteria.json', array( 'associative' => true ) ) );

		return array() === $versions ? null : $versions[ count( $versions ) - 1 ];
	}

	/**
	 * Reads the published versions, oldest first. A malformed file publishes nothing, so no
	 * post is judged by criteria nobody can read.
	 *
	 * @param mixed $data Decoded criteria.json.
	 * @return list<self>
	 */
	public static function published( mixed $data ): array {
		$entries = is_array( $data ) ? ( $data['versions'] ?? null ) : null;
		if ( ! is_array( $entries ) || ! array_is_list( $entries ) ) {
			return array();
		}

		$versions = array();
		foreach ( $entries as $entry ) {
			$values = array();
			foreach ( array( 'version', 'min_countable', 'mostly_percent', 'human_percent' ) as $key ) {
				$value = is_array( $entry ) ? ( $entry[ $key ] ?? null ) : null;
				if ( ! is_int( $value ) || $value < 0 ) {
					return array();
				}
				$values[ $key ] = $value;
			}
			$versions[] = new self( $values['version'], $values['min_countable'], $values['mostly_percent'], $values['human_percent'] );
		}

		return $versions;
	}
}
