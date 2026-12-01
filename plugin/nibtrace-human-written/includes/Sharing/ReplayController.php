<?php
/**
 * Public REST routes of the replay: /evidence/<token> and /evidence/<token>/sessions/<n>.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Sharing;

use Nibtrace\Recording\Payload;
use Nibtrace\Recording\Store;
use Nibtrace\Recording\StoreError;

use const Nibtrace\REST_NAMESPACE;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the change log of a link's replay to anyone holding the link (PLAN.md sections 7 and
 * 8, decisions E7, V6 and W20).
 *
 * Only links that include the replay answer, and only with their creator's sessions of the
 * post. A session's changes come in pages, never as a whole record, each with the samples'
 * times and ops; the counts of input events are left out, since a replay does not need them.
 * Every unavailable link, and a link without the replay, gets the same 404; answered requests
 * count against a per-address limit. The answers carry the evidence page's privacy headers.
 *
 * @phpstan-import-type LinkRow from Links
 */
final class ReplayController {

	/**
	 * Most batches in one page of changes.
	 */
	public const PAGE_BATCHES = 200;

	/**
	 * Stored bytes after which a page of changes ends.
	 */
	public const PAGE_BYTES = 524288;

	/**
	 * Constructor.
	 *
	 * @param Resolver  $resolver The one resolver of links.
	 * @param Store     $store    Database access of the records.
	 * @param Payload   $payload  Wire and storage formats, to read batches.
	 * @param RateLimit $limit    Per-address limit of answered requests.
	 * @param int       $page     Most batches in one page of changes.
	 */
	public function __construct(
		private readonly Resolver $resolver,
		private readonly Store $store,
		private readonly Payload $payload,
		private readonly RateLimit $limit,
		private readonly int $page = self::PAGE_BATCHES
	) {
	}

	/**
	 * Registers the routes. The token is matched loosely, so a malformed one gets the same
	 * answer as an unknown one.
	 */
	public function register_routes(): void {
		$token = array(
			'description' => __( 'The token of the evidence link.', 'nibtrace-human-written' ),
			'type'        => 'string',
		);
		register_rest_route(
			REST_NAMESPACE,
			'/evidence/(?P<token>[^/]+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_sessions' ),
					// Anyone holding the link may read it; the resolver decides.
					'permission_callback' => '__return_true',
					'args'                => array( 'token' => $token ),
				),
			)
		);
		register_rest_route(
			REST_NAMESPACE,
			'/evidence/(?P<token>[^/]+)/sessions/(?P<index>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_changes' ),
					// Anyone holding the link may read it; the resolver decides.
					'permission_callback' => '__return_true',
					'args'                => array(
						'token' => $token,
						'index' => array(
							'description' => __( 'The session, counted from 0 in the order the sessions started.', 'nibtrace-human-written' ),
							'type'        => 'integer',
							'minimum'     => 0,
						),
						'after' => array(
							'description' => __( 'The last batch already read; -1 starts with the session\'s start state.', 'nibtrace-human-written' ),
							'type'        => 'integer',
							'minimum'     => -1,
							'default'     => -1,
						),
					),
				),
			)
		);
	}

	/**
	 * Lists the creator's sessions of the post, oldest first.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_sessions( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$link = $this->available( $request );
		if ( $link instanceof \WP_Error ) {
			return $link;
		}
		$sessions = array();
		foreach ( $this->store->sessions_of_user_on_post( $link['creator_id'], $link['post_id'] ) as $index => $session ) {
			$sessions[] = array(
				'index'      => $index,
				'started_at' => self::iso( $session['started_at'] ),
				'ended_at'   => null === $session['ended_at'] ? null : self::iso( $session['ended_at'] ),
				'active_ms'  => $session['active_ms'],
				'changes'    => $session['changes'],
			);
		}

		return new \WP_REST_Response( array( 'sessions' => $sessions ), 200 );
	}

	/**
	 * One page of a session's changes: its start state on the first page, then the samples of
	 * its batches in order, up to a page of batches or PAGE_BYTES payload bytes. Batches that
	 * arrived after the session ended are not part of it. A batch that cannot be read ends the
	 * page as incomplete, with the samples read before it; batches after the page are not read,
	 * so a page that ends exactly with the session is followed by an empty one.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_changes( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$link = $this->available( $request );
		if ( $link instanceof \WP_Error ) {
			return $link;
		}
		$index    = $request->get_url_params()['index'] ?? null;
		$sessions = $this->store->sessions_of_user_on_post( $link['creator_id'], $link['post_id'] );
		$session  = is_numeric( $index ) ? ( $sessions[ (int) $index ] ?? null ) : null;
		if ( null === $session ) {
			return self::not_available();
		}

		$after      = $request->get_param( 'after' );
		$after      = is_numeric( $after ) ? (int) $after : -1;
		$ended      = null === $session['ended_at'] ? null : (int) strtotime( $session['ended_at'] . ' UTC' );
		$start      = null;
		$samples    = array();
		$taken      = 0;
		$bytes      = 0;
		$last       = max( 0, $after );
		$more       = false;
		$incomplete = false;
		try {
			if ( $after < 0 ) {
				$first = $this->store->batch( $session['id'], 0 );
				$start = null === $first ? null : $this->payload->decode_start( $first['payload'] );
				if ( ! is_array( $start ) ) {
					return new \WP_REST_Response( self::page( null, array(), null, true ), 200 );
				}
			}
			foreach ( $this->store->batches_page( $session['id'], $last, $this->page ) as $batch ) {
				if ( null !== $ended && intdiv( $batch['received_ms'], 1000 ) > $ended ) {
					break;
				}
				$decoded = $this->payload->decode_batch( $batch['payload'] );
				if ( $decoded instanceof \WP_Error ) {
					$incomplete = true;
					break;
				}
				foreach ( $decoded['samples'] as $sample ) {
					$samples[] = array(
						't'   => $sample['t'],
						'ops' => $sample['ops'],
					);
				}
				$bytes += strlen( $batch['payload'] );
				$last   = $batch['seq'];
				++$taken;
				// Stop before the next batch is read, so nothing past the page is restored.
				if ( $this->page === $taken || $bytes >= self::PAGE_BYTES ) {
					$more = true;
					break;
				}
			}
		} catch ( StoreError $error ) {
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );
			$more       = false;
			$incomplete = true;
		}

		return new \WP_REST_Response( self::page( $start, $samples, $more ? $last : null, $incomplete ), 200 );
	}

	/**
	 * Adds the evidence page's privacy headers to the answers of these routes, available or
	 * not (rest_post_dispatch).
	 *
	 * @param mixed            $response Response.
	 * @param mixed            $server   REST server.
	 * @param \WP_REST_Request $request  Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return mixed
	 */
	public function add_headers( mixed $response, mixed $server, \WP_REST_Request $request ): mixed {
		if ( $response instanceof \WP_HTTP_Response && str_starts_with( $request->get_route(), '/' . REST_NAMESPACE . '/evidence/' ) ) {
			$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
			$response->header( 'Referrer-Policy', 'no-referrer' );
			$response->header( 'X-Robots-Tag', 'noindex, nofollow' );
		}

		return $response;
	}

	/**
	 * The link of the request when it answers and includes the replay, within the limit.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return array<mixed>|\WP_Error
	 * @phpstan-return LinkRow|\WP_Error
	 */
	private function available( \WP_REST_Request $request ): array|\WP_Error {
		$token    = $request->get_url_params()['token'] ?? null;
		$now      = time();
		$resolved = is_string( $token ) ? $this->resolver->resolve( $token, $now ) : null;
		if ( null === $resolved || ! $resolved['link']['replay'] ) {
			return self::not_available();
		}
		if ( ! $this->limit->allow( RateLimit::address(), $now ) ) {
			return new \WP_Error( 'nibtrace_too_many_requests', __( 'This evidence was asked for too often from your address. Try again in a few minutes.', 'nibtrace-human-written' ), array( 'status' => 429 ) );
		}

		return $resolved['link'];
	}

	/**
	 * A page of changes.
	 *
	 * @param array<mixed>|null  $start      Start units, on the first page.
	 * @param list<array<mixed>> $samples   Samples with their times and ops.
	 * @param int|null           $next       Batch to continue after, or null at the end.
	 * @param bool               $incomplete Whether the stored record stopped being readable.
	 * @return array<string, mixed>
	 */
	private static function page( ?array $start, array $samples, ?int $next, bool $incomplete ): array {
		return array(
			'start'      => $start,
			'samples'    => $samples,
			'next'       => $next,
			'incomplete' => $incomplete,
		);
	}

	/**
	 * The answer for every unavailable link, and for a link without the replay.
	 */
	private static function not_available(): \WP_Error {
		return new \WP_Error( 'nibtrace_not_available', __( 'This evidence link is not available.', 'nibtrace-human-written' ), array( 'status' => 404 ) );
	}

	/**
	 * A database time in ISO 8601, UTC.
	 *
	 * @param string $time UTC time, "Y-m-d H:i:s".
	 */
	private static function iso( string $time ): string {
		return str_replace( ' ', 'T', $time ) . 'Z';
	}
}
