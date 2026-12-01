<?php
/**
 * Plugin Name:       Nibtrace – Human-Written Proof of Authorship
 * Description:       Records how posts are written in the block editor, so authors can show how much was written by a human. Opt-in per author; data stays on your site.
 * Version:           0.5.0
 * Requires at least: 7.0
 * Requires PHP:      8.1
 * Author:            muzip
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nibtrace-human-written
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace;

defined( 'ABSPATH' ) || exit;

const PLUGIN_FILE = __FILE__;

/**
 * Namespace of every REST route of the plugin.
 */
const REST_NAMESPACE = 'nibtrace/v1';

require_once __DIR__ . '/includes/autoload.php';

Plugin::boot();
