<?php
/**
 * Runs when the plugin is deleted: removes data only where a site owner chose deletion.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace;

use Nibtrace\Database\Schema;
use Nibtrace\Lifecycle\Uninstaller;
use Nibtrace\Settings\Preferences;
use Nibtrace\Settings\Settings;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/autoload.php';

$nibtrace_database = Plugin::database();
( new Uninstaller( new Schema( $nibtrace_database ), new Settings(), new Preferences( $nibtrace_database ) ) )->run();
