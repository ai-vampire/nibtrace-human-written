<?php
/**
 * Failure to read or write the writing record in the database.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Recording;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a session or batch cannot be stored or read back.
 */
final class StoreError extends \RuntimeException {
}
