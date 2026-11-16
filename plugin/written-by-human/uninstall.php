<?php
/**
 * Runs when the plugin is deleted: removes data only where a site owner chose deletion.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman;

use WrittenByHuman\Database\Schema;
use WrittenByHuman\Lifecycle\Uninstaller;
use WrittenByHuman\Settings\Preferences;
use WrittenByHuman\Settings\Settings;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/autoload.php';

$written_by_human_database = Plugin::database();
( new Uninstaller( new Schema( $written_by_human_database ), new Settings(), new Preferences( $written_by_human_database ) ) )->run();
