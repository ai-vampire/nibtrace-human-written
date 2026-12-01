<?php
/**
 * Tests for the routes that create, list and revoke evidence links.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Sharing\Links;
use Nibtrace\Sharing\Resolver;

/**
 * @covers \Nibtrace\Sharing\SharesController
 * @covers \Nibtrace\Sharing\Links
 */
final class SharesControllerTest extends TestCase {

	use WritesRecords;

	private const NOW = 1763200000000;

	/**
	 * Author of the post, with a session on it.
	 *
	 * @var int
	 */
	private int $author;

	/**
	 * An editor, who can edit the post.
	 *
	 * @var int
	 */
	private int $editor;

	/**
	 * The post.
	 *
	 * @var int
	 */
	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
		$this->author              = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->editor              = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->post_id             = self::factory()->post->create(
			array(
				'post_author'  => $this->author,
				'post_content' => $this->paragraph( 'Already there.' ),
			)
		);
		$this->start_session( $this->post_id, $this->author, $this->paragraph( 'Already there.' ), self::NOW );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	public function test_only_people_who_recorded_writing_in_the_post_and_can_edit_it_create_links(): void {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->create()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 403, $this->create()->get_status(), 'Another author cannot edit the post.' );

		wp_set_current_user( $this->editor );
		$response = $this->create();
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'nibtrace_no_record', $response->as_error()->get_error_code(), 'The editor recorded nothing here.' );

		wp_set_current_user( $this->author );
		$this->assertSame( 201, $this->create()->get_status() );
	}

	public function test_a_new_link_has_no_replay_and_its_address_is_only_in_the_answer(): void {
		wp_set_current_user( $this->author );

		$data = $this->create()->get_data();

		$this->assertFalse( $data['replay'] );
		$this->assertNull( $data['expires_at'] );
		$this->assertSame( 'active', $data['state'] );
		$this->assertTrue( $data['own'] );
		$this->assertSame( $this->author, $data['creator']['id'] );
		$this->assertMatchesRegularExpression( '/[?&]nibtrace_evidence=([0-9a-f]{64})$/', $data['url'] );
		preg_match( '/nibtrace_evidence=([0-9a-f]{64})/', $data['url'], $match );
		$token = $match[1];

		$stored = $this->db()->get_row( $this->db()->prepare( 'SELECT * FROM %i WHERE id = %d', $this->schema()->table_names()['shares'], $data['id'] ), ARRAY_A );
		$this->assertIsArray( $stored );
		$this->assertSame( hash( 'sha256', $token ), $stored['token_hash'] );
		$this->assertNotContains( $token, array_map( 'strval', $stored ), 'Only the hash is stored.' );
		$this->assertNotNull( $this->resolver()->resolve( $token, time() ) );

		$listed = $this->list_links()->get_data();
		$this->assertCount( 1, $listed );
		$this->assertArrayNotHasKey( 'url', $listed[0], 'The address is shown once.' );
	}

	public function test_a_link_can_expire_after_one_of_the_offered_spans(): void {
		wp_set_current_user( $this->author );

		$data = $this->create( array( 'expires_in_days' => 7 ) )->get_data();

		$this->assertSame( strtotime( $data['created_at'] ) + 7 * DAY_IN_SECONDS, strtotime( $data['expires_at'] ) );
		$this->assertSame( 400, $this->create( array( 'expires_in_days' => 5 ) )->get_status() );
		$this->assertTrue( $this->create( array( 'replay' => true ) )->get_data()['replay'] );
	}

	public function test_people_who_can_edit_the_post_see_every_link_and_a_creator_who_cannot_sees_their_own(): void {
		wp_set_current_user( $this->author );
		$this->create();
		$this->start_session( $this->post_id, $this->editor, $this->paragraph( 'Already there.' ), self::NOW + 60000 );
		wp_set_current_user( $this->editor );
		$this->create();

		$this->assertCount( 2, $this->list_links()->get_data() );
		wp_set_current_user( $this->author );
		$names = array_column( array_column( $this->list_links()->get_data(), 'creator' ), 'id' );
		$this->assertEqualsCanonicalizing( array( $this->author, $this->editor ), $names, 'The post\'s author can edit it.' );

		( new \WP_User( $this->editor ) )->set_role( 'author' );
		wp_set_current_user( $this->editor );
		$own = $this->list_links()->get_data();
		$this->assertCount( 1, $own );
		$this->assertSame( $this->editor, $own[0]['creator']['id'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->assertSame( 403, $this->list_links()->get_status() );
	}

	public function test_the_creator_and_people_who_can_edit_the_post_revoke_a_link(): void {
		wp_set_current_user( $this->author );
		$created = $this->create()->get_data();
		preg_match( '/nibtrace_evidence=([0-9a-f]{64})/', $created['url'], $match );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$forbidden = $this->revoke( $created['id'] );
		$unknown   = $this->revoke( $created['id'] + 1000 );
		$this->assertSame( 403, $forbidden->get_status() );
		$this->assertSame( array( $forbidden->get_status(), $forbidden->get_data() ), array( $unknown->get_status(), $unknown->get_data() ), 'Unknown links are answered as forbidden ones, so the IDs of other people\'s links stay hidden.' );

		wp_set_current_user( $this->editor );
		$revoked = $this->revoke( $created['id'] );
		$this->assertSame( 200, $revoked->get_status() );
		$this->assertSame( 'revoked', $revoked->get_data()['state'] );
		$this->assertNull( $this->resolver()->resolve( $match[1], time() ) );

		wp_set_current_user( $this->author );
		$again = $this->revoke( $created['id'] );
		$this->assertSame( 200, $again->get_status() );
		$this->assertSame( $revoked->get_data()['revoked_at'], $again->get_data()['revoked_at'], 'The first revocation time stays.' );
	}

	/**
	 * Creates a link on the test post.
	 *
	 * @param array<string, mixed> $params Body.
	 */
	private function create( array $params = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/nibtrace/v1/posts/' . $this->post_id . '/shares' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Lists the test post's links.
	 */
	private function list_links(): \WP_REST_Response {
		return rest_get_server()->dispatch( new \WP_REST_Request( 'GET', '/nibtrace/v1/posts/' . $this->post_id . '/shares' ) );
	}

	/**
	 * Revokes a link.
	 *
	 * @param int $id Link ID.
	 */
	private function revoke( int $id ): \WP_REST_Response {
		return rest_get_server()->dispatch( new \WP_REST_Request( 'DELETE', '/nibtrace/v1/shares/' . $id ) );
	}

	/**
	 * The resolver.
	 */
	private function resolver(): Resolver {
		return new Resolver( new Links( $this->db(), $this->schema() ), $this->store() );
	}
}
