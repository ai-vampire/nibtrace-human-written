<?php
/**
 * Plugin Name:       Written by Human
 * Description:       Records how posts are written in the block editor, so authors can show how much they typed themselves. Opt-in per author; data stays on your site.
 * Version:           0.4.0
 * Requires at least: 7.0
 * Requires PHP:      8.1
 * Author:            muzip
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       written-by-human
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman;

defined( 'ABSPATH' ) || exit;

const PLUGIN_FILE = __FILE__;

/**
 * Namespace of every REST route of the plugin.
 */
const REST_NAMESPACE = 'written-by-human/v1';

require_once __DIR__ . '/includes/autoload.php';

Plugin::boot();
