<?php
/**
 * Failure to create or upgrade the plugin's tables.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a table is missing after an installation attempt.
 */
final class SchemaError extends \RuntimeException {
}
