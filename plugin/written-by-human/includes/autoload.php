<?php
/**
 * Class autoloader backed by the generated class map (bin/generate-class-map.php).
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman;

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $class_name ): void {
		static $class_map = null;
		if ( ! is_array( $class_map ) ) {
			$loaded    = require __DIR__ . '/class-map.php';
			$class_map = is_array( $loaded ) ? $loaded : array();
		}
		$path = $class_map[ $class_name ] ?? null;
		if ( is_string( $path ) ) {
			require __DIR__ . '/' . $path;
		}
	}
);
