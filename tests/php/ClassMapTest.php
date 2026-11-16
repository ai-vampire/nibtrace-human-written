<?php
/**
 * Tests that the generated class map matches the includes directory.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Tests;

use function WrittenByHuman\Tools\build_class_map;

/**
 * @coversNothing
 */
final class ClassMapTest extends TestCase {

	public function test_the_class_map_is_up_to_date(): void {
		require_once dirname( __DIR__, 2 ) . '/bin/generate-class-map.php';
		$includes = WP_PLUGIN_DIR . '/written-by-human/includes';

		$this->assertSame(
			build_class_map( $includes ),
			file_get_contents( $includes . '/class-map.php' ),
			'The class map is out of date. Run: composer class-map'
		);
	}

	public function test_every_mapped_class_or_interface_loads(): void {
		$map = require WP_PLUGIN_DIR . '/written-by-human/includes/class-map.php';

		foreach ( array_keys( $map ) as $name ) {
			$this->assertTrue( class_exists( $name ) || interface_exists( $name ), $name );
		}
	}
}
