<?php
/**
 * The evidence page that an evidence link opens.
 *
 * @package Nibtrace
 */

declare( strict_types=1 );

namespace Nibtrace\Sharing;

use const Nibtrace\PLUGIN_FILE;

defined( 'ABSPATH' ) || exit;

/**
 * Serves `?nibtrace_evidence=<token>` (PLAN.md sections 5 and 8).
 *
 * The page is a document of its own: it never runs the theme, wp_head() or wp_footer(), so no
 * other plugin's script sees the token in the address, and it prints only the plugin's own
 * stylesheet. It answers before redirect_canonical(), so the address stays as it was given,
 * with plain and pretty permalinks alike. Every unavailable link gets the same 404 document
 * and headers; an answered page counts against a per-address limit and records that the link
 * was opened, at most once an hour.
 *
 * @phpstan-import-type EvidenceData from EvidenceView
 * @phpstan-type PageView array{kind: 'evidence'|'unavailable'|'limited', lang: string, dir: string, site: string, document_title: string, evidence: EvidenceData|null}
 * @phpstan-type PageResponse array{status: int, headers: array<string, string>, view: PageView}
 */
final class EvidencePage {

	/**
	 * Handle of the page's stylesheet.
	 */
	public const STYLE = 'nibtrace-evidence';

	/**
	 * Handle of the page's script, the text check.
	 */
	public const SCRIPT = 'nibtrace-evidence';

	/**
	 * Constructor.
	 *
	 * @param Resolver     $resolver The one resolver of links.
	 * @param Links        $links    Evidence links, to record openings.
	 * @param EvidenceView $view     The page's content.
	 * @param RateLimit    $limit    Per-address limit of answered pages.
	 */
	public function __construct(
		private readonly Resolver $resolver,
		private readonly Links $links,
		private readonly EvidenceView $view,
		private readonly RateLimit $limit
	) {
	}

	/**
	 * Adds the query variable WordPress reads from the address.
	 *
	 * @param mixed $vars Public query variables.
	 * @return array<mixed>
	 */
	public function add_query_var( mixed $vars ): array {
		$vars   = is_array( $vars ) ? $vars : array();
		$vars[] = Links::QUERY_VAR;

		return $vars;
	}

	/**
	 * Answers a request that carries the query variable, before the theme and before
	 * redirect_canonical() (template_redirect, priority 1), and ends the request.
	 */
	public function maybe_serve(): void {
		$token = get_query_var( Links::QUERY_VAR );
		if ( ! is_string( $token ) || '' === $token ) {
			return;
		}

		$response = $this->respond( $token, time(), RateLimit::address() );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The constant page caching plugins read to leave a page out.
		}
		status_header( $response['status'] );
		foreach ( $response['headers'] as $name => $value ) {
			header( $name . ': ' . $value );
		}
		$this->print_document( $response['view'] );
		exit;
	}

	/**
	 * Decides the answer to a token without sending it.
	 *
	 * @param string $token   Token from the address.
	 * @param int    $now     Current time, seconds since the epoch.
	 * @param string $address Client address, for the limit.
	 * @return array<string, mixed>
	 * @phpstan-return PageResponse
	 */
	public function respond( string $token, int $now, string $address ): array {
		$resolved = $this->resolver->resolve( $token, $now );
		if ( null === $resolved ) {
			return array(
				'status'  => 404,
				'headers' => self::headers(),
				'view'    => self::page_view( 'unavailable', __( 'This evidence link is not available', 'nibtrace-human-written' ), null ),
			);
		}
		if ( ! $this->limit->allow( $address, $now ) ) {
			return array(
				'status'  => 429,
				'headers' => self::headers() + array( 'Retry-After' => '600' ),
				'view'    => self::page_view( 'limited', __( 'Too many requests', 'nibtrace-human-written' ), null ),
			);
		}

		$this->links->touch( $resolved['link'], $now );
		$evidence = $this->view->build( $resolved['link'], $resolved['post'], $token );

		/* translators: %s: post title. */
		$title = sprintf( __( 'Writing evidence: %s', 'nibtrace-human-written' ), $evidence['title'] );

		return array(
			'status'  => 200,
			'headers' => self::headers(),
			'view'    => self::page_view( 'evidence', $title, $evidence ),
		);
	}

	/**
	 * Prints the page's document.
	 *
	 * @param array<string, mixed> $view What the page shows.
	 * @phpstan-param PageView $view
	 */
	public function print_document( array $view ): void {
		if ( ! wp_style_is( self::STYLE, 'registered' ) ) {
			$path = dirname( PLUGIN_FILE ) . '/assets/evidence.css';
			wp_register_style( self::STYLE, plugins_url( 'assets/evidence.css', PLUGIN_FILE ), array(), (string) filemtime( $path ) );
		}
		self::register_script();
		EvidenceDocument::render( $view );
	}

	/**
	 * Registers the text check's script from its build, when it has been built.
	 */
	private static function register_script(): void {
		$asset_file = dirname( PLUGIN_FILE ) . '/build/evidence.asset.php';
		if ( wp_script_is( self::SCRIPT, 'registered' ) || ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;
		$src   = plugins_url( 'build/evidence.js', PLUGIN_FILE );
		if ( '' === $src || ! is_array( $asset ) || ! is_array( $asset['dependencies'] ?? null ) || ! is_string( $asset['version'] ?? null ) ) {
			return;
		}
		wp_register_script(
			self::SCRIPT,
			$src,
			array_values( array_filter( $asset['dependencies'], static fn( mixed $handle ): bool => is_string( $handle ) && '' !== $handle ) ),
			$asset['version'],
			array( 'in_footer' => true )
		);
	}

	/**
	 * The headers of every answer (PLAN.md section 8).
	 *
	 * @return array<string, string>
	 */
	private static function headers(): array {
		return array(
			'Content-Type'           => 'text/html; charset=UTF-8',
			'Cache-Control'          => 'private, no-store, max-age=0',
			'Referrer-Policy'        => 'no-referrer',
			'X-Robots-Tag'           => 'noindex, nofollow',
			'X-Content-Type-Options' => 'nosniff',
		);
	}

	/**
	 * What a document shows.
	 *
	 * @param string            $kind           Which document.
	 * @param string            $document_title The document's title.
	 * @param array<mixed>|null $evidence       The evidence, for an available link.
	 * @return array<string, mixed>
	 * @phpstan-param 'evidence'|'unavailable'|'limited' $kind
	 * @phpstan-param EvidenceData|null $evidence
	 * @phpstan-return PageView
	 */
	private static function page_view( string $kind, string $document_title, ?array $evidence ): array {
		return array(
			'kind'           => $kind,
			'lang'           => get_bloginfo( 'language' ),
			'dir'            => is_rtl() ? 'rtl' : 'ltr',
			'site'           => get_bloginfo( 'name' ),
			'document_title' => $document_title,
			'evidence'       => $evidence,
		);
	}
}
