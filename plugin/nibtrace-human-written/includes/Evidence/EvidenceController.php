<?php
/**
 * REST route for a post's evidence: GET /nibtrace/v1/posts/<id>/evidence.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Evidence;

use Nibtrace\Recording\Deletions;
use Nibtrace\Recording\Integrity;
use Nibtrace\Recording\Store;
use Nibtrace\Settings\Settings;

use const Nibtrace\REST_NAMESPACE;

defined( 'ABSPATH' ) || exit;

/**
 * Gives users who can edit a post its facts and tier, the criteria behind the tier, the
 * deletions its record went through, what the last integrity checks found, its author note,
 * and how many of its sessions are the current user's own (PLAN.md section 7).
 *
 * @phpstan-import-type FactsData from Facts
 */
final class EvidenceController {

	/**
	 * Constructor.
	 *
	 * @param Facts     $facts     Facts of saved content.
	 * @param Deletions $deletions Deletion markers of a record.
	 * @param Integrity $integrity Integrity checks of a record.
	 * @param Store     $store     Database access of the records, for the user's own sessions.
	 * @param Settings  $settings  Site settings, for the recorded post types.
	 */
	public function __construct(
		private readonly Facts $facts,
		private readonly Deletions $deletions,
		private readonly Integrity $integrity,
		private readonly Store $store,
		private readonly Settings $settings
	) {
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			REST_NAMESPACE,
			'/posts/(?P<id>\d+)/evidence',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'can_read' ),
					'args'                => array(
						'id' => array(
							'description' => __( 'The post.', 'nibtrace-human-written' ),
							'type'        => 'integer',
							'minimum'     => 1,
						),
					),
				),
				'schema' => array( $this, 'get_schema' ),
			)
		);
	}

	/**
	 * Allows users who can edit the post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 * @return true|\WP_Error
	 */
	public function can_read( \WP_REST_Request $request ): bool|\WP_Error {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'rest_not_logged_in', __( 'You need to be logged in to see the evidence of a post.', 'nibtrace-human-written' ), array( 'status' => 401 ) );
		}
		$post = $this->post_of( $request );
		if ( null === $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'You cannot see the evidence of this post.', 'nibtrace-human-written' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Returns the facts and tier of a post.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$post = $this->post_of( $request );
		if ( null === $post || ! in_array( $post->post_type, $this->settings->recorded_post_types(), true ) ) {
			return new \WP_Error( 'nibtrace_not_recorded', __( 'Writing is not recorded for this post.', 'nibtrace-human-written' ), array( 'status' => 404 ) );
		}

		$facts    = $this->facts->of_post( $post );
		$criteria = Criteria::current();

		return new \WP_REST_Response(
			array(
				'post'             => $post->ID,
				'counts'           => $facts['counts'],
				'excluded'         => $facts['excluded'],
				'moved'            => $facts['moved'],
				'sessions'         => $facts['sessions'],
				'changed_sessions' => $facts['changed_sessions'],
				'contributors'     => $facts['contributors'],
				'active_ms'        => $facts['active_ms'],
				'first_at'         => $facts['first_at'],
				'last_at'          => $facts['last_at'],
				'tier'             => Tiers::judge( $facts['counts'], $facts['changed_sessions'], $criteria, null ),
				'criteria'         => self::criteria_data( $criteria ),
				'deletions'        => $this->deletions->markers( $post->ID ),
				'integrity'        => $this->integrity->of_post( $post->ID ),
				'own_sessions'     => $this->store->count_user_sessions_of_post( $post->ID, get_current_user_id() ),
				'note'             => AuthorNote::of( $post->ID ),
				'link'             => AuthorNote::link_of( $post->ID ),
			)
		);
	}

	/**
	 * The criteria in force as the response gives them, or null while none are published.
	 *
	 * @param Criteria|null $criteria Criteria in force.
	 * @return array{version: int, min_countable: int, mostly_percent: int, human_percent: int}|null
	 */
	public static function criteria_data( ?Criteria $criteria ): ?array {
		if ( null === $criteria ) {
			return null;
		}

		return array(
			'version'        => $criteria->version,
			'min_countable'  => $criteria->min_countable,
			'mostly_percent' => $criteria->mostly_percent,
			'human_percent'  => $criteria->human_percent,
		);
	}

	/**
	 * The response schema.
	 *
	 * @return array<string, mixed>
	 */
	public function get_schema(): array {
		$count = array( 'type' => 'integer' );

		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'nibtrace-evidence',
			'type'       => 'object',
			'properties' => array(
				'post'             => array(
					'description' => __( 'The post.', 'nibtrace-human-written' ),
					'type'        => 'integer',
				),
				'counts'           => array(
					'description' => __( 'Countable characters of the saved content per origin; excluded blocks are not in them.', 'nibtrace-human-written' ),
					'type'        => 'object',
					'properties'  => array(
						'typed'        => $count,
						'pasted'       => $count,
						'unattributed' => $count,
						'unrecorded'   => $count,
					),
				),
				'excluded'         => array(
					'description' => __( 'Countable characters in excluded blocks (quotes, code, embeds and the like).', 'nibtrace-human-written' ),
					'type'        => 'integer',
				),
				'moved'            => array(
					'description' => __( 'Characters moved inside the post while it was recorded; they keep their origin.', 'nibtrace-human-written' ),
					'type'        => 'integer',
				),
				'sessions'         => array(
					'description' => __( 'Recorded writing sessions.', 'nibtrace-human-written' ),
					'type'        => 'integer',
				),
				'changed_sessions' => array(
					'description' => __( 'Sessions with at least one recorded change.', 'nibtrace-human-written' ),
					'type'        => 'integer',
				),
				'contributors'     => array(
					'description' => __( 'People whose sessions are in the record.', 'nibtrace-human-written' ),
					'type'        => 'integer',
				),
				'active_ms'        => array(
					'description' => __( 'Active writing time in milliseconds; a pause counts up to two minutes.', 'nibtrace-human-written' ),
					'type'        => 'integer',
				),
				'first_at'         => array(
					'description' => __( 'Start of the first session, UTC.', 'nibtrace-human-written' ),
					'type'        => array( 'string', 'null' ),
					'format'      => 'date-time',
				),
				'last_at'          => array(
					'description' => __( 'Time of the last recorded change, UTC.', 'nibtrace-human-written' ),
					'type'        => array( 'string', 'null' ),
					'format'      => 'date-time',
				),
				'tier'             => array(
					'description' => __( 'The tier, or null while the post is not judged (no criteria in force, or no recorded change).', 'nibtrace-human-written' ),
					'type'        => array( 'string', 'null' ),
					'enum'        => array( Tiers::RECORDED, Tiers::MOSTLY_HUMAN_WRITTEN, Tiers::HUMAN_WRITTEN, null ),
				),
				'criteria'         => array(
					'description' => __( 'The criteria the tier was judged by, or null while no criteria are in force.', 'nibtrace-human-written' ),
					'type'        => array( 'object', 'null' ),
					'properties'  => array(
						'version'        => $count,
						'min_countable'  => array(
							'description' => __( 'Countable characters a post needs before it can get more than Recorded.', 'nibtrace-human-written' ),
							'type'        => 'integer',
						),
						'mostly_percent' => array(
							'description' => __( 'Typed share in percent for Mostly human-written.', 'nibtrace-human-written' ),
							'type'        => 'integer',
						),
						'human_percent'  => array(
							'description' => __( 'Typed share in percent for Human-written, with the composition signals.', 'nibtrace-human-written' ),
							'type'        => 'integer',
						),
					),
				),
				'deletions'        => array(
					'description' => __( 'Each time part of the record was deleted by its author, oldest first; who deleted is not kept.', 'nibtrace-human-written' ),
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'at'       => array(
								'type'   => 'string',
								'format' => 'date-time',
							),
							'sessions' => $count,
						),
					),
				),
				'integrity'        => array(
					'description' => __( 'What the last integrity checks of the closed sessions found; they run in the background, never inside a request.', 'nibtrace-human-written' ),
					'type'        => 'object',
					'properties'  => array(
						'checked_at' => array(
							'description' => __( 'The oldest of the checked sessions\' last checks, UTC, so each was checked at or after it; null before the first check.', 'nibtrace-human-written' ),
							'type'        => array( 'string', 'null' ),
							'format'      => 'date-time',
						),
						'unchecked'  => array(
							'description' => __( 'Closed sessions that wait for their first check.', 'nibtrace-human-written' ),
							'type'        => 'integer',
						),
						'failing'    => array(
							'description' => __( 'Sessions whose last check failed, with their start time.', 'nibtrace-human-written' ),
							'type'        => 'array',
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'session'    => $count,
									'started_at' => array(
										'type'   => 'string',
										'format' => 'date-time',
									),
								),
							),
						),
					),
				),
				'own_sessions'     => array(
					'description' => __( 'Sessions of the current user in the record, which only they can delete.', 'nibtrace-human-written' ),
					'type'        => 'integer',
				),
				'note'             => array(
					'description' => __( 'The author note, plain text; empty when there is none.', 'nibtrace-human-written' ),
					'type'        => 'string',
				),
				'link'             => array(
					'description' => __( 'The link to evidence elsewhere, an http or https address; empty when there is none.', 'nibtrace-human-written' ),
					'type'        => 'string',
				),
			),
		);
	}

	/**
	 * The post named in the route.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	private function post_of( \WP_REST_Request $request ): ?\WP_Post {
		$id = $request->get_url_params()['id'] ?? null;

		return is_numeric( $id ) ? get_post( (int) $id ) : null;
	}
}
