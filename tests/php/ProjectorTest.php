<?php
/**
 * Tests for the PHP projector against the vectors shared with the TypeScript projector.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Projection\Projector;
use WrittenByHuman\Projection\Text;

/**
 * @covers \WrittenByHuman\Projection\Projector
 * @covers \WrittenByHuman\Projection\Text::normalise
 */
final class ProjectorTest extends TestCase {

	/**
	 * Cases from tests/vectors/projection.json.
	 *
	 * @return array<string, array{string, list<array{id: string, text: string, excluded: bool}>}>
	 */
	public static function shared_vectors(): array {
		$data  = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/vectors/projection.json' ), true, 512, JSON_THROW_ON_ERROR );
		$cases = array();
		foreach ( $data['cases'] as $case ) {
			$cases[ $case['name'] ] = array( $case['html'], $case['units'] );
		}

		return $cases;
	}

	/**
	 * Normalisation cases from tests/vectors/text.json.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function normalise_vectors(): array {
		$data  = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/vectors/text.json' ), true, 512, JSON_THROW_ON_ERROR );
		$cases = array();
		foreach ( $data['normalise'] as $case ) {
			$cases[ $case['name'] ] = array( $case['text'], $case['expected'] );
		}

		return $cases;
	}

	/**
	 * @dataProvider shared_vectors
	 *
	 * @param string                                                $html  Serialised blocks.
	 * @param list<array{id: string, text: string, excluded: bool}> $units Expected units.
	 */
	public function test_shared_vectors( string $html, array $units ): void {
		$this->assertSame( $units, ( new Projector() )->project( $html ) );
	}

	/**
	 * @dataProvider normalise_vectors
	 *
	 * @param string $text     Text.
	 * @param string $expected Normalised text.
	 */
	public function test_shared_normalisation( string $text, string $expected ): void {
		$this->assertSame( $expected, Text::normalise( $text ) );
	}

	public function test_content_that_is_not_utf8_is_refused(): void {
		$this->expectException( \InvalidArgumentException::class );

		( new Projector() )->project( "<!-- wp:paragraph --><p>a\xC3b</p><!-- /wp:paragraph -->" );
	}

	public function test_units_join_with_line_feeds(): void {
		$this->assertSame(
			"One\nTwo",
			Projector::join(
				array(
					array( 'text' => 'One' ),
					array( 'text' => 'Two' ),
				)
			)
		);
	}
}
