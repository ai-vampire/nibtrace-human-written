<?php
/**
 * Tests for the text rules against the vectors shared with the TypeScript tests.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use WrittenByHuman\Projection\Text;

/**
 * @covers \WrittenByHuman\Projection\Text
 */
final class TextTest extends TestCase {

	/**
	 * Length cases from tests/vectors/text.json.
	 *
	 * @return array<string, array{string, int, int}>
	 */
	public static function shared_vectors(): array {
		$cases = array();
		foreach ( self::vectors()['cases'] as $case ) {
			$cases[ $case['name'] ] = array( $case['text'], $case['codePoints'], $case['countable'] );
		}

		return $cases;
	}

	/**
	 * Whitespace code points from tests/vectors/text.json, with the expected answer.
	 *
	 * @return array<string, array{int, bool}>
	 */
	public static function shared_code_points(): array {
		$code_points = array();
		foreach ( array( 'whitespace' => true, 'notWhitespace' => false ) as $list => $expected ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Two flags.
			foreach ( self::vectors()[ $list ] as $code_point ) {
				$code_points[ sprintf( 'U+%04X', $code_point ) ] = array( $code_point, $expected );
			}
		}

		return $code_points;
	}

	/**
	 * @dataProvider shared_vectors
	 *
	 * @param string $text        Text.
	 * @param int    $code_points Expected number of code points.
	 * @param int    $countable   Expected number of countable characters.
	 */
	public function test_shared_vectors( string $text, int $code_points, int $countable ): void {
		$this->assertSame( $code_points, Text::code_point_length( $text ) );
		$this->assertCount( $code_points, Text::code_points( $text ) );
		$this->assertSame( $countable, Text::countable_length( $text ) );
	}

	/**
	 * @dataProvider shared_code_points
	 *
	 * @param int  $code_point Code point.
	 * @param bool $expected   Whether it is whitespace.
	 */
	public function test_shared_whitespace_list( int $code_point, bool $expected ): void {
		$this->assertSame( $expected, Text::is_whitespace( mb_chr( $code_point, 'UTF-8' ) ) );
	}

	public function test_invalid_utf8_is_rejected_instead_of_counted(): void {
		$this->expectException( \InvalidArgumentException::class );

		Text::countable_length( "a\xC3b" );
	}

	public function test_an_encoded_lone_surrogate_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );

		Text::code_points( "\xED\xA0\x80" );
	}

	/**
	 * Reads the shared vectors.
	 *
	 * @return array{cases: list<array{name: string, text: string, codePoints: int, countable: int}>, whitespace: list<int>, notWhitespace: list<int>}
	 */
	private static function vectors(): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/vectors/text.json' ), true, 512, JSON_THROW_ON_ERROR );
	}
}
