<?php
/**
 * Tests for the public routes of the replay.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Recording\Chain;
use Nibtrace\Recording\Payload;
use Nibtrace\Sharing\Links;
use Nibtrace\Sharing\RateLimit;
use Nibtrace\Sharing\ReplayController;
use Nibtrace\Sharing\Resolver;

/**
 * @covers \Nibtrace\Sharing\ReplayController
 * @covers \Nibtrace\Recording\Store::sessions_of_user_on_post
 * @covers \Nibtrace\Recording\Store::batches_page
 */
final class ReplayControllerTest extends TestCase {

	use WritesRecords;

	private const NOW = 1763200000000;

	/**
	 * Author of the post, who shares it.
	 *
	 * @var int
	 */
	private int $author;

	/**
	 * The post.
	 *
	 * @var int
	 */
	private int $post_id;

	/**
	 * The author's session.
	 *
	 * @var array<mixed>
	 */
	private array $session;

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
		$this->author              = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->post_id             = self::factory()->post->create(
			array(
				'post_author'  => $this->author,
				'post_content' => $this->paragraph( 'Already there.' ),
			)
		);
		$this->session             = $this->start_session( $this->post_id, $this->author, $this->paragraph( 'Already there.' ), self::NOW );
		$this->type_paragraph( $this->session, 'Typed by me.', self::NOW + 1000 );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	public function test_a_link_with_the_replay_lists_its_creators_sessions_only(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->start_session( $this->post_id, $editor, $this->paragraph( 'Already there.' ), self::NOW + 60000 );
		$token = $this->token( true );

		$response = $this->get( '/nibtrace/v1/evidence/' . $token );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				array(
					'index'      => 0,
					'started_at' => '2025-11-15T09:46:40Z',
					'ended_at'   => null,
					'active_ms'  => 1000,
					'changes'    => 1,
				),
			),
			$response->get_data()['sessions']
		);
	}

	public function test_unknown_links_and_links_without_the_replay_get_the_same_404(): void {
		$answers = array(
			$this->get( '/nibtrace/v1/evidence/' . $this->token( false ) ),
			$this->get( '/nibtrace/v1/evidence/' . str_repeat( 'a', 64 ) ),
			$this->get( '/nibtrace/v1/evidence/not-a-token' ),
			$this->get( '/nibtrace/v1/evidence/' . $this->token( false ) . '/sessions/0' ),
			$this->get( '/nibtrace/v1/evidence/' . $this->token( true ) . '/sessions/5' ),
		);

		foreach ( $answers as $answer ) {
			$this->assertSame( 404, $answer->get_status() );
			$this->assertSame( 'nibtrace_not_available', $answer->as_error()->get_error_code() );
		}
	}

	public function test_the_first_page_holds_the_start_state_and_the_samples_without_event_counts(): void {
		$data = $this->get( '/nibtrace/v1/evidence/' . $this->token( true ) . '/sessions/0' )->get_data();

		$this->assertSame( 'Already there.', $data['start'][0]['text'] );
		$this->assertSame( array( array( 14, 'unrecorded' ) ), $data['start'][0]['runs'] );
		$this->assertCount( 1, $data['samples'] );
		$this->assertSame( array( 't', 'ops' ), array_keys( $data['samples'][0] ), 'The counts of input events stay on the server.' );
		$this->assertSame( 'Typed by me.', $data['samples'][0]['ops'][0]['text'] );
		$this->assertNull( $data['next'] );
		$this->assertFalse( $data['incomplete'] );
	}

	public function test_changes_come_in_pages_and_end_with_the_session(): void {
		$this->assertIsArray( $this->sessions()->append( $this->session, $this->edit_batch( 2, self::NOW + 2000 ), self::NOW + 2000 ) );
		$this->assertIsArray( $this->sessions()->append( $this->session, $this->edit_batch( 3, self::NOW + 3000 ), self::NOW + 3000 ) );
		$this->assertTrue( $this->sessions()->close( $this->session, 3, null, self::NOW + 4000 ) );
		// A batch that arrived after the session ended is not part of it.
		$late = $this->edit_batch( 4, self::NOW + 9000 );
		$this->store()->insert_batch( $this->session['id'], 4, self::NOW + 9000, $late, 'x', Chain::batch_hash( 'x', $this->session['id'], 4, self::NOW + 9000, $late ) );
		$token      = $this->token( true );
		$controller = $this->controller( 2 );

		$first  = $controller->get_changes( $this->request( $token, 0, -1 ) );
		$second = $controller->get_changes( $this->request( $token, 0, 2 ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $first );
		$this->assertInstanceOf( \WP_REST_Response::class, $second );
		$this->assertCount( 2, $first->get_data()['samples'] );
		$this->assertSame( 2, $first->get_data()['next'] );
		$this->assertNull( $second->get_data()['start'] );
		$this->assertCount( 1, $second->get_data()['samples'], 'Batch 3; batch 4 came after the end.' );
		$this->assertNull( $second->get_data()['next'] );
	}

	public function test_a_first_batch_that_cannot_be_read_gives_an_incomplete_page(): void {
		$token = $this->token( true );
		$this->damage_batch( 0 );
		$response = null;

		$warnings = $this->capture_warnings(
			function () use ( $token, &$response ): void {
				$response = $this->controller()->get_changes( $this->request( $token, 0, -1 ) );
			}
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame(
			array(
				'start'      => null,
				'samples'    => array(),
				'next'       => null,
				'incomplete' => true,
			),
			$response->get_data()
		);
		$this->assertCount( 1, $warnings );
	}

	public function test_a_batch_that_cannot_be_read_ends_the_page_with_the_samples_before_it(): void {
		$this->assertIsArray( $this->sessions()->append( $this->session, $this->edit_batch( 2, self::NOW + 2000 ), self::NOW + 2000 ) );
		$this->assertIsArray( $this->sessions()->append( $this->session, $this->edit_batch( 3, self::NOW + 3000 ), self::NOW + 3000 ) );
		$token = $this->token( true );
		$this->damage_batch( 3 );

		$whole    = null;
		$warnings = $this->capture_warnings(
			function () use ( $token, &$whole ): void {
				$whole = $this->controller()->get_changes( $this->request( $token, 0, -1 ) );
			}
		);
		$first    = $this->controller( 2 )->get_changes( $this->request( $token, 0, -1 ) );

		$this->assertInstanceOf( \WP_REST_Response::class, $whole );
		$this->assertCount( 2, $whole->get_data()['samples'], 'Batches 1 and 2.' );
		$this->assertNull( $whole->get_data()['next'] );
		$this->assertTrue( $whole->get_data()['incomplete'] );
		$this->assertCount( 1, $warnings );
		$this->assertInstanceOf( \WP_REST_Response::class, $first );
		$this->assertSame( 2, $first->get_data()['next'] );
		$this->assertFalse( $first->get_data()['incomplete'], 'Batch 3 lies after the page and is not read.' );
	}

	public function test_batches_that_cannot_be_queried_give_an_incomplete_page(): void {
		$token    = $this->token( true );
		$table    = $this->schema()->table_names()['batches'];
		$break    = static fn( string $query ): string => str_contains( $query, $table ) && str_contains( $query, 'ORDER BY seq LIMIT' ) ? 'SELECT broken syntax' : $query;
		$response = null;
		$warnings = array();

		add_filter( 'query', $break );
		$suppressed = $this->db()->suppress_errors();
		try {
			$warnings = $this->capture_warnings(
				function () use ( $token, &$response ): void {
					$response = $this->controller()->get_changes( $this->request( $token, 0, 0 ) );
				}
			);
		} finally {
			$this->db()->suppress_errors( $suppressed );
			remove_filter( 'query', $break );
		}

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertTrue( $response->get_data()['incomplete'], 'A failed query must not look like the end of the session.' );
		$this->assertNull( $response->get_data()['next'] );
		$this->assertCount( 1, $warnings );
	}

	public function test_the_answers_carry_the_privacy_headers(): void {
		$request  = new \WP_REST_Request( 'GET', '/nibtrace/v1/evidence/' . str_repeat( 'a', 64 ) );
		$response = apply_filters( 'rest_post_dispatch', new \WP_REST_Response( array( 'code' => 'nibtrace_not_available' ), 404 ), rest_get_server(), $request );

		$this->assertInstanceOf( \WP_HTTP_Response::class, $response );
		$headers = $response->get_headers();
		$this->assertSame( 'private, no-store, max-age=0', $headers['Cache-Control'] );
		$this->assertSame( 'no-referrer', $headers['Referrer-Policy'] );
		$this->assertSame( 'noindex, nofollow', $headers['X-Robots-Tag'] );

		$other = apply_filters( 'rest_post_dispatch', new \WP_REST_Response( array() ), rest_get_server(), new \WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertInstanceOf( \WP_HTTP_Response::class, $other );
		$this->assertArrayNotHasKey( 'Referrer-Policy', $other->get_headers() );
	}

	public function test_an_address_that_asks_too_often_is_told_to_wait(): void {
		$controller             = new ReplayController( $this->resolver(), $this->store(), new Payload(), new RateLimit( 'replay-test-' . wp_rand(), 1 ) );
		$_SERVER['REMOTE_ADDR'] = '192.0.2.9';
		$token                  = $this->token( true );

		$this->assertInstanceOf( \WP_REST_Response::class, $controller->get_sessions( $this->request( $token ) ) );
		$limited = $controller->get_sessions( $this->request( $token ) );

		$this->assertInstanceOf( \WP_Error::class, $limited );
		$this->assertSame( 429, $limited->get_error_data()['status'] ?? null );
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	/**
	 * A batch of the test session that types an "x" at the start of the typed paragraph.
	 *
	 * @param int $seq Sequence number.
	 * @param int $at  Client time of its sample.
	 */
	private function edit_batch( int $seq, int $at ): string {
		return (string) wp_json_encode(
			array(
				'seq'     => $seq,
				'samples' => array(
					array(
						't'   => $at,
						'ops' => array(
							array(
								'op'   => 'edit',
								'id'   => 'c1#0',
								'at'   => 0,
								'del'  => 0,
								'ins'  => 'x',
								'runs' => array( array( 1, 'typed' ) ),
							),
						),
						'ev'  => array(
							'typedEvents' => 1,
							'typedChars'  => 1,
						),
					),
				),
			)
		);
	}

	/**
	 * Replaces a stored batch of the test session with bytes that cannot be decompressed, as a
	 * damaged database would hold them.
	 *
	 * @param int $seq Sequence number.
	 */
	private function damage_batch( int $seq ): void {
		$this->db()->update(
			$this->schema()->table_names()['batches'],
			array(
				'payload'          => 'not a deflate stream',
				'payload_encoding' => 1,
			),
			array(
				'session_id' => $this->session['id'],
				'seq'        => $seq,
			)
		);
	}

	/**
	 * A token of a new link on the test post.
	 *
	 * @param bool $replay Whether the link includes the replay.
	 */
	private function token( bool $replay ): string {
		return ( new Links( $this->db(), $this->schema() ) )->create( $this->post_id, $this->author, null, $replay, time() )['token'];
	}

	/**
	 * Dispatches a GET request.
	 *
	 * @param string $route Route.
	 */
	private function get( string $route ): \WP_REST_Response {
		return rest_get_server()->dispatch( new \WP_REST_Request( 'GET', $route ) );
	}

	/**
	 * A request with the routes' parameters, for calling the controller directly.
	 *
	 * @param string   $token Token.
	 * @param int|null $index Session index.
	 * @param int      $after Last batch read.
	 * @return \WP_REST_Request<array<string, mixed>>
	 */
	private function request( string $token, ?int $index = null, int $after = -1 ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', '/nibtrace/v1/evidence/' . $token );
		$params  = array( 'token' => $token );
		if ( null !== $index ) {
			$params['index'] = (string) $index;
		}
		$request->set_url_params( $params );
		$request->set_param( 'after', $after );

		return $request;
	}

	/**
	 * The controller.
	 *
	 * @param int $page Most batches in a page.
	 */
	private function controller( int $page = ReplayController::PAGE_BATCHES ): ReplayController {
		return new ReplayController( $this->resolver(), $this->store(), new Payload(), new RateLimit( 'replay-test-' . wp_rand(), 1000 ), $page );
	}

	/**
	 * The resolver.
	 */
	private function resolver(): Resolver {
		return new Resolver( new Links( $this->db(), $this->schema() ), $this->store() );
	}
}
