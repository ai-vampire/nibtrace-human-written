<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite that wp-env provides, then the plugin.
 *
 * Run the tests through wp-env (npm run test:php), where WP_TESTS_DIR is set.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

$written_by_human_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( false === $written_by_human_tests_dir || '' === $written_by_human_tests_dir ) {
	fwrite( STDERR, "WP_TESTS_DIR is not set. Run the tests through wp-env: npm run test:php\n" );
	exit( 1 );
}

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' );
define( 'WP_TESTS_CONFIG_FILE_PATH', __DIR__ . '/wp-tests-config.php' );

require_once $written_by_human_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require WP_PLUGIN_DIR . '/written-by-human/written-by-human.php';
	}
);

require $written_by_human_tests_dir . '/includes/bootstrap.php';

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/WritesRecords.php';
