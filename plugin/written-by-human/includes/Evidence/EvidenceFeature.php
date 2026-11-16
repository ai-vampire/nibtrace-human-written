<?php
/**
 * The evidence of a post: facts, tier and the commands that check the records.
 *
 * @package WrittenByHuman
 */

declare( strict_types=1 );

namespace WrittenByHuman\Evidence;

use WrittenByHuman\Feature;
use WrittenByHuman\Projection\Projector;
use WrittenByHuman\Recording\Deletions;
use WrittenByHuman\Recording\Integrity;
use WrittenByHuman\Recording\Replay;
use WrittenByHuman\Recording\Sessions;
use WrittenByHuman\Recording\Store;
use WrittenByHuman\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the evidence route and registers the WP-CLI commands. It reads the records the
 * recording feature keeps and never writes them, except when the rebuild command is run.
 */
final class EvidenceFeature implements Feature {

	/**
	 * Facts of saved content.
	 *
	 * @var Facts
	 */
	private readonly Facts $facts;

	/**
	 * Constructor.
	 *
	 * @param Store     $store     Database access of the records.
	 * @param Sessions  $sessions  Sessions.
	 * @param Deletions $deletions Deletion markers of the records.
	 * @param Integrity $integrity Integrity checks of the records.
	 * @param Settings  $settings  Site settings, for the recorded post types.
	 */
	public function __construct(
		private readonly Store $store,
		private readonly Sessions $sessions,
		private readonly Deletions $deletions,
		private readonly Integrity $integrity,
		private readonly Settings $settings
	) {
		$this->facts = new Facts( $store, $sessions, new Projector(), new Replay() );
	}

	/**
	 * Adds the evidence hooks.
	 */
	public function register(): void {
		$controller = new EvidenceController( $this->facts, $this->deletions, $this->integrity, $this->store, $this->settings );
		add_action( 'rest_api_init', array( $controller, 'register_routes' ) );
		add_action( 'rest_api_init', array( new NoteController( $this->settings ), 'register_routes' ) );
		add_action( 'written_by_human_record_deleted', array( $this, 'forget_facts_of' ) );

		if ( is_admin() ) {
			$column = new TierColumn( $this->facts, $this->store, $this->settings, Criteria::current( ... ) );
			add_action( 'admin_init', array( $column, 'register' ) );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'written-by-human', new Commands( $this->store, $this->sessions, $this->facts ) );
		}
	}

	/**
	 * Drops a post's cached facts once part of its record is deleted, so the deleted sessions'
	 * time and counts are not kept until the next read.
	 *
	 * @param mixed $post_id The post whose record changed.
	 */
	public function forget_facts_of( mixed $post_id ): void {
		if ( is_int( $post_id ) && $post_id > 0 ) {
			delete_post_meta( $post_id, Facts::META_KEY );
		}
	}
}
