<?php
/**
 * Test configuration for wp-env: the development database with its own table prefix.
 *
 * The configuration wp-env provides uses the development site's prefix, so every test run
 * would reinstall the development site. The credentials come from the container's
 * environment; none are stored here.
 *
 * @package WrittenByHuman
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress configuration names.

define( 'DB_NAME', (string) getenv( 'WORDPRESS_DB_NAME' ) );
define( 'DB_USER', (string) getenv( 'WORDPRESS_DB_USER' ) );
define( 'DB_PASSWORD', (string) getenv( 'WORDPRESS_DB_PASSWORD' ) );
define( 'DB_HOST', false !== getenv( 'WORDPRESS_DB_HOST' ) ? (string) getenv( 'WORDPRESS_DB_HOST' ) : 'mysql' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This file is the configuration that sets it.

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Test Blog' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WP_DEBUG', true );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/var/www/html/' );
}
