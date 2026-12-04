<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

/*
 * The WP surface seo/blocks/breadcrumb/render.php touches — is_singular(),
 * get_queried_object_id(), get_the_terms(), osa_bc_state() and friends — now
 * lives in tests/stubs/wp-query-context.php, loaded by tests/bootstrap.php.
 *
 * It moved out of this file when a second SEO test needed the same query
 * context: two files declaring the same stubs behind DIFFERENT function_exists
 * guards coexisted only by PHPUnit's load order, and reversing it produced a
 * hard "Cannot redeclare is_singular()". Scenario state is unchanged — stage it
 * in $GLOBALS['osa_bc'] exactly as before.
 */

/**
 * BreadcrumbList JSON-LD emitted by osa/seo-breadcrumb (spec §4.7).
 *
 * Lives here rather than in osa-arsenal-theme by Addendum 3 ruling: the block is
 * ffl-core source, and rendering its render.php from the theme harness would
 * hard-code a cross-repo path.
 *
 * CONTEXT THIS GUARDS (measured on osa-local before the swap): the woocommerce
 * breadcrumbs block this replaced already emitted a BreadcrumbList of its own,
 * via WC_Structured_Data. So the swap was a 1→1 replacement, not new structured
 * data, and the acceptance bar is "no regression". Two shape differences make
 * this version the better-formed one, and both are asserted below: the current
 * page carries NO `item` URL (schema.org guidance — WooCommerce self-links it),
 * and positions are contiguous from 1.
 */
final class BreadcrumbJsonLdTest extends TestCase {

	private function render(): string {
		ob_start();
		include dirname( __DIR__, 3 ) . '/opengunstore/includes/seo/blocks/breadcrumb/render.php';
		return (string) ob_get_clean();
	}

	private function jsonld( string $html ): ?array {
		if ( ! preg_match( '#<script type="application/ld\+json">(.*?)</script>#s', $html, $m ) ) {
			return null;
		}
		return json_decode( $m[1], true );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['osa_bc'] );
	}

	// ─── Product page: Home → category → product ────────────────────────────

	private function stageProduct(): void {
		$term           = new WP_Term( 'Rifle', 'rifle' );
		$term->taxonomy = 'product_cat';

		$GLOBALS['osa_bc'] = array(
			'is_product'  => true,
			'is_singular' => true,
			'queried_id'  => 381,
			'terms'       => array( $term ),
			'term_link'   => 'https://example.test/product-category/rifle/',
			'title'       => 'Factory 26 Type 56 SKS rifle',
		);
	}

	public function test_product_trail_shape(): void {
		$this->stageProduct();
		$data = $this->jsonld( $this->render() );

		$this->assertNotNull( $data, 'a product page must emit one ld+json block' );
		$this->assertSame( 'https://schema.org', $data['@context'] );
		$this->assertSame( 'BreadcrumbList', $data['@type'] );

		$items = $data['itemListElement'];
		$this->assertCount( 3, $items, 'Home → category → product' );
		$this->assertSame( array( 'Home', 'Rifle', 'Factory 26 Type 56 SKS rifle' ), array_column( $items, 'name' ) );
	}

	public function test_positions_are_contiguous_from_one(): void {
		$this->stageProduct();
		$items = $this->jsonld( $this->render() )['itemListElement'];

		$this->assertSame( array( 1, 2, 3 ), array_column( $items, 'position' ) );
	}

	/**
	 * The whole point of the shape: the crumb for the page you are ON must not
	 * link to itself. WooCommerce's version emits a self-referencing @id here.
	 */
	public function test_current_page_crumb_has_no_item_url(): void {
		$this->stageProduct();
		$items = $this->jsonld( $this->render() )['itemListElement'];

		$this->assertArrayHasKey( 'item', $items[0], 'Home must link' );
		$this->assertArrayHasKey( 'item', $items[1], 'the category must link' );
		$this->assertArrayNotHasKey( 'item', $items[2], 'the current page must NOT carry an item URL' );
	}

	public function test_linked_crumbs_carry_real_urls(): void {
		$this->stageProduct();
		$items = $this->jsonld( $this->render() )['itemListElement'];

		$this->assertSame( 'https://example.test/', $items[0]['item'] );
		$this->assertSame( 'https://example.test/product-category/rifle/', $items[1]['item'] );
	}

	/** Exactly one script — a second would give Google conflicting trails. */
	public function test_exactly_one_jsonld_block(): void {
		$this->stageProduct();
		$this->assertSame( 1, substr_count( $this->render(), 'application/ld+json' ) );
	}

	// ─── Visible nav travels with the schema ────────────────────────────────

	public function test_nav_markup_is_accessible_and_matches_the_trail(): void {
		$this->stageProduct();
		$html = $this->render();

		$this->assertStringContainsString( '<nav class="osa-breadcrumb" aria-label="Breadcrumb">', $html );
		$this->assertStringContainsString( '<ol>', $html, 'an ordered list — the theme CSS styles .osa-breadcrumb ol' );
		$this->assertStringContainsString( '<span aria-current="page">Factory 26 Type 56 SKS rifle</span>', $html, 'the leaf is marked aria-current, not linked' );
		$this->assertSame( 2, substr_count( $html, '<a href=' ), 'only the two ancestors are links' );
	}

	// ─── Category archive (the taxonomy branch the category template uses) ──

	public function test_term_archive_trail(): void {
		$term           = new WP_Term( 'Rifle', 'rifle' );
		$term->taxonomy = 'product_cat';

		$GLOBALS['osa_bc'] = array(
			'is_tax'         => true,
			'queried_object' => $term,
		);

		$items = $this->jsonld( $this->render() )['itemListElement'];

		$this->assertSame( array( 'Home', 'Rifle' ), array_column( $items, 'name' ) );
		$this->assertArrayNotHasKey( 'item', $items[1], 'the term IS the current page — no self-link' );
	}

	// ─── Degenerate trails render nothing at all ────────────────────────────

	/**
	 * A one-entry trail (front page: just "Home") is not a breadcrumb. Emitting
	 * a single-item BreadcrumbList is invalid structured data, so the block must
	 * stay completely silent — no nav, no script.
	 */
	public function test_lone_home_renders_nothing(): void {
		$GLOBALS['osa_bc'] = array( 'doc_title' => '' );
		$html              = $this->render();

		$this->assertSame( '', trim( $html ) );
	}

	public function test_json_survives_titles_with_markup_characters(): void {
		$term           = new WP_Term( 'Rifle', 'rifle' );
		$term->taxonomy = 'product_cat';

		$GLOBALS['osa_bc'] = array(
			'is_product'  => true,
			'is_singular' => true,
			'queried_id'  => 7,
			'terms'       => array( $term ),
			'title'       => 'Yugo 59/66 <PAP> & "grenadier"',
		);

		$html = $this->render();
		$data = $this->jsonld( $html );

		$this->assertNotNull( $data, 'the payload must still decode' );
		$this->assertSame(
			'Yugo 59/66 <PAP> & "grenadier"',
			$data['itemListElement'][2]['name'],
			'titles round-trip verbatim through the JSON encoder, NOT HTML-escaped'
		);
		/*
		 * The visible nav is the opposite case — render.php routes the same
		 * string through esc_html() before printing it. That is deliberately
		 * NOT asserted here: tests/bootstrap.php stubs esc_html() as a
		 * pass-through, so any such assertion would be measuring the stub
		 * rather than the code, and would pass just as happily if the
		 * esc_html() call were deleted. Escaping is core's guarantee; what this
		 * suite can honestly prove is the JSON half above.
		 */
	}

	// ─── Counter-example self-check ─────────────────────────────────────────

	public function test_the_no_self_link_guard_is_meaningful(): void {
		// If the block ever started emitting `item` on the last crumb, the
		// assertion above must be capable of seeing it.
		$this->assertArrayHasKey( 'item', array( 'item' => 'x' ) );
	}
}
