<?php
/**
 * A best-effort limit on how often one address is answered.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Sharing;

use Nibtrace\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Counts the answered requests of an address in a fixed window (PLAN.md section 8).
 *
 * Only answered requests are counted, so a request with an unknown token writes nothing. The
 * address is kept as a keyed hash in a transient that expires with its window, never in plain
 * text. Behind a proxy every visitor may share one address; the limit is set for that.
 */
final class RateLimit {

	/**
	 * Prefix of the transients; an uninstall removes them with the plugin's other transients.
	 */
	public const TRANSIENT_PREFIX = Plugin::TRANSIENT_PREFIX . 'rate_';

	/**
	 * Constructor.
	 *
	 * @param string $bucket What is counted, so pages and replay requests have their own limits.
	 * @param int    $limit  Answered requests allowed per window.
	 * @param int    $window Length of the window, in seconds.
	 */
	public function __construct(
		private readonly string $bucket,
		private readonly int $limit,
		private readonly int $window = 600
	) {
	}

	/**
	 * Counts an answered request of an address and tells whether it is within the limit.
	 *
	 * @param string $address Client address; an empty one is never limited.
	 * @param int    $now     Current time, seconds since the epoch.
	 */
	public function allow( string $address, int $now ): bool {
		if ( '' === $address ) {
			return true;
		}
		$key   = self::TRANSIENT_PREFIX . substr( hash_hmac( 'sha256', $this->bucket . '|' . $address, wp_salt( 'nonce' ) ), 0, 32 );
		$entry = get_transient( $key );
		$start = is_array( $entry ) && is_int( $entry['start'] ?? null ) ? $entry['start'] : $now;
		$count = is_array( $entry ) && is_int( $entry['count'] ?? null ) ? $entry['count'] : 0;
		if ( $now - $start >= $this->window ) {
			$start = $now;
			$count = 0;
		}
		if ( $count >= $this->limit ) {
			return false;
		}
		set_transient(
			$key,
			array(
				'start' => $start,
				'count' => $count + 1,
			),
			max( 1, $this->window - ( $now - $start ) )
		);

		return true;
	}

	/**
	 * The client address of the current request, or an empty string when it is not a valid one.
	 */
	public static function address(): string {
		$address = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		return false === filter_var( $address, FILTER_VALIDATE_IP ) ? '' : $address;
	}
}
