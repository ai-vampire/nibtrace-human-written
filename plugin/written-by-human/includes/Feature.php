<?php
/**
 * The contract every feature of the plugin follows.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman;

defined( 'ABSPATH' ) || exit;

/**
 * A feature hooks itself into WordPress: its actions, filters, routes and assets. Each feature
 * lives in its own folder and is listed once in Plugin::boot(), so taking it out of that list
 * removes all of it. Features talk to each other through the services they are given and
 * through the plugin's own actions, never by reaching into each other's classes.
 */
interface Feature {

	/**
	 * Adds the feature's hooks. Runs once, when the plugin file loads.
	 */
	public function register(): void;
}
