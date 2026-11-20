<?php
/**
 * Failure to read or write the writing record in the database.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Recording;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a session or batch cannot be stored or read back.
 */
final class StoreError extends \RuntimeException {
}
