<?php
/**
 * Tests for the server side of the evidence page's text check.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Tests;

use Nibtrace\Projection\Projector;
use Nibtrace\Sharing\Links;
use Nibtrace\Sharing\TextCheck;

/**
 * @covers \Nibtrace\Sharing\TextCheck
 */
final class TextCheckTest extends TestCase {

	use WritesRecords;

	/**
	 * The shared vectors (tests/vectors/text-check.json).
	 *
	 * @var array<string, mixed>
	 */
	private static array $vectors;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		$vectors = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/vectors/text-check.json' ), true );
		self::assertIsArray( $vectors );
		self::$vectors = $vectors;
	}

	public function test_the_normal_form_matches_the_shared_vectors(): void {
		$this->assertTrue( TextCheck::nfc_available(), 'The test environment has intl, so NFC cases run.' );
		foreach ( self::$vectors['normalise'] as $case ) {
			$this->assertSame( $case['expected'], TextCheck::normalise( $case['text'], $case['nfc'] ), $case['name'] );
		}
		foreach ( self::$vectors['paragraphs'] as $case ) {
			$this->assertSame( $case['expected'], TextCheck::paragraphs( $case['text'], $case['nfc'] ), $case['name'] );
		}
		foreach ( self::$vectors['hashes'] as $case ) {
			$this->assertSame( $case['hash'], TextCheck::hash( $case['paragraph'], self::$vectors['salt'] ) );
		}
	}

	public function test_the_page_gets_sorted_hashes_of_the_long_paragraphs_of_counted_blocks_only(): void {
		$long    = 'A paragraph of the post with well over thirty countable characters.';
		$second  = 'Another long line of the same paragraph, after a line break here.';
		$quoted  = 'A quotation that is long enough but sits in an excluded block.';
		$post_id = self::factory()->post->create(
			array(
				'post_content' => $this->paragraph( 'Short one.' ) . "\n\n"
					. "<!-- wp:paragraph -->\n<p>" . $long . '<br>' . $second . "</p>\n<!-- /wp:paragraph -->\n\n"
					. "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><!-- wp:paragraph -->\n<p>" . $quoted . "</p>\n<!-- /wp:paragraph --></blockquote>\n<!-- /wp:quote -->\n\n"
					. $this->paragraph( $long ),
			)
		);
		$post    = get_post( $post_id );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$link = $this->link( $post_id );

		$data = ( new TextCheck( new Projector() ) )->data( $link, $post );

		$salt = TextCheck::salt( $link['token_hash'] );
		$this->assertSame( $salt, $data['salt'] );
		$this->assertSame( 30, $data['minimum'] );
		$this->assertTrue( $data['nfc'] );
		$expected = array( TextCheck::hash( $long, $salt ), TextCheck::hash( $second, $salt ) );
		sort( $expected, SORT_STRING );
		$this->assertSame( $expected, $data['hashes'], 'Each long line once; short and excluded paragraphs left out.' );
		$this->assertNotContains( TextCheck::hash( $quoted, $salt ), $data['hashes'] );
	}

	public function test_tables_older_lists_and_classic_blocks_give_the_lines_a_reader_copies(): void {
		$cells   = array( 'The harbour master kept the ledger', 'from the spring of that year' );
		$item    = 'The first item of an older list, long enough to check.';
		$first   = 'A classic block keeps its first paragraph in plain HTML.';
		$second  = 'Its second paragraph follows, as the old editor saved it.';
		$content = "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody><tr><td>" . $cells[0] . '</td><td>' . $cells[1] . "</td></tr></tbody></table></figure>\n<!-- /wp:table -->\n\n"
			. "<!-- wp:list -->\n<ul><li>" . $item . '</li><li>' . $item . " Again.</li></ul>\n<!-- /wp:list -->\n\n"
			. '<p>' . $first . '</p><p>' . $second . '</p>';
		$post    = get_post( self::factory()->post->create( array( 'post_content' => $content ) ) );
		$this->assertInstanceOf( \WP_Post::class, $post );
		$link = $this->link( $post->ID );
		$salt = TextCheck::salt( $link['token_hash'] );

		$data = ( new TextCheck( new Projector( true ) ) )->data( $link, $post );

		$expected = array_map(
			static fn( string $line ): string => TextCheck::hash( $line, $salt ),
			array( $cells[0] . ' ' . $cells[1], $item, $item . ' Again.', $first, $second )
		);
		sort( $expected, SORT_STRING );
		$this->assertSame( $expected, $data['hashes'], 'A table row is one line with its cells apart; an item or a paragraph is a line.' );
		$this->assertSame(
			array( $cells[0] . $cells[1], $item . $item . ' Again.', $first . $second ),
			array_column( ( new Projector() )->project( $content ), 'text' ),
			'The record reads these blocks as it always did, as the editor does.'
		);
	}

	public function test_every_link_has_its_own_salt(): void {
		$post_id = self::factory()->post->create();

		$this->assertNotSame( TextCheck::salt( $this->link( $post_id )['token_hash'] ), TextCheck::salt( $this->link( $post_id )['token_hash'] ) );
	}

	/**
	 * A link on a post.
	 *
	 * @param int $post_id Post.
	 * @return array<mixed>
	 */
	private function link( int $post_id ): array {
		return ( new Links( $this->db(), $this->schema() ) )->create( $post_id, 1, null, false, time() )['link'];
	}
}
