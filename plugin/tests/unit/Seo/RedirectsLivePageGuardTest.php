<?php
declare( strict_types=1 );

use FflCore\SEO\Frontend\Redirects as FrontendRedirects;
use PHPUnit\Framework\TestCase;

/*
 * The WP query context this drives — is_singular(), get_queried_object_id(),
 * get_post_type(), get_post_status() — comes from
 * tests/stubs/wp-query-context.php via tests/bootstrap.php. Staging happens
 * through $GLOBALS['osa_bc'], shared with BreadcrumbJsonLdTest; setUp/tearDown
 * below clear it so neither suite can leak into the other.
 */

/**
 * A live product outranks a redirect row sitting on its own slug.
 *
 * THE INCIDENT THIS ENCODES (2026-08-06, production):
 * 38 hand-written redirect rows were imported on 2026-06-18. Products created
 * in the days after were handed, by WordPress, the very slugs some of those
 * rows sat on — /product/type-53, /product/m39-7-62x54r,
 * /product/hi-power-9mm-para and two K98k variants. Because maybe_redirect()
 * runs at template_redirect priority 1, those products' pages never rendered:
 * clicking the card on the shop grid 301'd the visitor to a DIFFERENT gun, at
 * a different price, in some cases already sold. Five in-stock guns totalling
 * ~$5,000 were unreachable, and had been since the day they were listed.
 *
 * RedirectsAutoTransitionTest's docblock already names this shadowing hazard
 * and calls the draft→publish revocation "load-bearing" because of it. The gap
 * is that revocation only deletes rows this module wrote (auto=1); every row
 * in the incident was auto=0. No transition ever fires for a hand-written row,
 * so no tightening of should_revoke_auto() could have helped — hence a second,
 * independent line of defence at resolution time.
 */
final class RedirectsLivePageGuardTest extends TestCase {

	protected function setUp(): void {
		unset( $GLOBALS['osa_bc'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['osa_bc'] );
	}

	/** Stage a resolved singular object. */
	private function query( string $type, string $status, int $id = 937 ): void {
		$GLOBALS['osa_bc'] = array(
			'is_singular' => true,
			'queried_id'  => $id,
			'post_type'   => $type,
			'post_status' => $status,
		);
	}

	// ─── The composition, end to end (this is the part that must not rot) ────

	public function test_published_product_suppresses_the_redirect(): void {
		$this->query( 'product', 'publish' );
		list( $type, $status ) = FrontendRedirects::queried_singular();
		$this->assertTrue(
			FrontendRedirects::yields_to_live_page( $type, $status ),
			'a published product must never be shadowed by a redirect row on its own slug'
		);
	}

	/**
	 * §4.2's whole purpose: a DRAFTED product's URL must 301 rather than 404.
	 *
	 * This is the guarantee the guard could silently kill, and it is a property
	 * of queried_singular(), not of the pure predicate — WP::handle_404() →
	 * WP_Query::set_404() → init_query_flags() resets is_singular to false
	 * before template_redirect, so nothing resolves and the guard stands aside.
	 * Asserting it on the predicate alone would be a tautology; it is asserted
	 * here through the same call chain maybe_redirect() uses.
	 */
	public function test_404_request_still_redirects(): void {
		// No $GLOBALS['osa_bc'] at all — is_singular() false, as on a 404.
		list( $type, $status, $id ) = FrontendRedirects::queried_singular();
		$this->assertSame( array( '', '', 0 ), array( $type, $status, $id ), 'a 404 must resolve to no singular object' );
		$this->assertFalse(
			FrontendRedirects::yields_to_live_page( $type, $status ),
			'a 404 request must still redirect — that is the entire auto-301 feature'
		);
	}

	public function test_drafted_product_does_not_suppress_the_redirect(): void {
		$this->query( 'product', 'draft' );
		list( $type, $status ) = FrontendRedirects::queried_singular();
		$this->assertFalse(
			FrontendRedirects::yields_to_live_page( $type, $status ),
			'a drafted product is exactly the §4.2 case — its URL must keep redirecting'
		);
	}

	// ─── queried_singular() edge cases ──────────────────────────────────────

	public function test_singular_without_a_resolved_id_is_treated_as_nothing(): void {
		$GLOBALS['osa_bc'] = array( 'is_singular' => true, 'queried_id' => 0, 'post_type' => 'product', 'post_status' => 'publish' );
		$this->assertSame(
			array( '', '', 0 ),
			FrontendRedirects::queried_singular(),
			'without a real object id there is no page to protect; fall through to the redirect'
		);
	}

	public function test_missing_post_meta_degrades_to_empty_strings(): void {
		$GLOBALS['osa_bc'] = array( 'is_singular' => true, 'queried_id' => 937 );
		$this->assertSame(
			array( '', '', 937 ),
			FrontendRedirects::queried_singular(),
			'get_post_type()/get_post_status() returning false must not leak "1"/"" mixtures into the predicate; the id itself did resolve and is reported as-is'
		);
		$this->assertFalse(
			FrontendRedirects::yields_to_live_page( '', '', 937 ),
			'a resolved id with no type/status must not be treated as a live product'
		);
	}

	// ─── The pure predicate ─────────────────────────────────────────────────

	public function test_private_products_count_as_live(): void {
		$this->assertTrue(
			FrontendRedirects::yields_to_live_page( 'product', 'private' ),
			'a private product renders 200 for a shop manager; an unauthorized visitor 404s, where the guard is off anyway'
		);
	}

	public function test_other_non_live_statuses_do_not_trigger_the_guard(): void {
		foreach ( array( 'draft', 'pending', 'trash', 'auto-draft', 'future', '' ) as $status ) {
			$this->assertFalse(
				FrontendRedirects::yields_to_live_page( 'product', $status ),
				"status '{$status}' is not live, so the redirect must still fire"
			);
		}
	}

	/**
	 * Scoped to products, mirroring should_auto_redirect(). Variable products
	 * are covered because WordPress resolves them to the PARENT `product` post
	 * — asserting on 'product_variation' would be theatre, since variations are
	 * not publicly queryable and never surface as is_singular()'s type.
	 */
	public function test_other_post_types_keep_the_previous_behaviour(): void {
		foreach ( array( 'post', 'page', 'shop_order', 'attachment' ) as $type ) {
			$this->assertFalse(
				FrontendRedirects::yields_to_live_page( $type, 'publish' ),
				"{$type} must not gain the guard — it is scoped to products like the rest of §4.2"
			);
		}
	}

	public function test_variable_product_parent_is_protected(): void {
		$this->query( 'product', 'publish', 1407 );
		list( $type, $status ) = FrontendRedirects::queried_singular();
		$this->assertTrue( FrontendRedirects::yields_to_live_page( $type, $status ) );
	}

	public function test_empty_type_with_published_status_does_not_fire(): void {
		$this->assertFalse( FrontendRedirects::yields_to_live_page( '', 'publish' ) );
	}

	// ─── is_shadowing_row(): the predicate R2 caught being wrong ─────────────
	//
	// It used to compare the source's TRAILING SEGMENT to a product slug in SQL,
	// so `/old-shop/type-53` — a plain migration redirect owning no product URL
	// — was reported as shadowing product `type-53`, and the admin screen told
	// the owner to delete it. These pin the corrected rule: full-path equality
	// against the product's own permalink, nothing less.

	public function test_row_on_the_products_own_url_is_shadowing(): void {
		$this->assertTrue(
			FrontendRedirects::is_shadowing_row( '/product/type-53', '/product/type-53', 'product', 'publish', 937 )
		);
	}

	public function test_migration_redirect_ending_in_the_same_slug_is_not_shadowing(): void {
		$this->assertFalse(
			FrontendRedirects::is_shadowing_row( '/old-shop/type-53', '/product/type-53', 'product', 'publish', 937 ),
			'THE R2 REGRESSION: a redirect that merely ends with the product slug owns no product URL and must never be flagged'
		);
	}

	public function test_deeper_path_sharing_the_slug_is_not_shadowing(): void {
		foreach ( array( '/shop/rifles/type-53', '/archive/2024/type-53', '/type-53' ) as $source ) {
			$this->assertFalse(
				FrontendRedirects::is_shadowing_row( $source, '/product/type-53', 'product', 'publish', 937 ),
				"{$source} is not the product's URL"
			);
		}
	}

	public function test_empty_paths_never_report(): void {
		$this->assertFalse( FrontendRedirects::is_shadowing_row( '', '', 'product', 'publish', 937 ), 'normalize_path() yields "" for a root/malformed source; "" === "" must not report every such row' );
		$this->assertFalse( FrontendRedirects::is_shadowing_row( '', '/product/type-53', 'product', 'publish', 937 ) );
		$this->assertFalse( FrontendRedirects::is_shadowing_row( '/product/type-53', '', 'product', 'publish', 937 ) );
	}

	/**
	 * The reporter must reach its "is this live?" verdict through exactly the
	 * predicate the guard uses — that is why this function delegates rather than
	 * re-testing status itself. A drafted product resolves to a real permalink
	 * but is not live, so nothing is being shadowed.
	 */
	public function test_matching_path_on_a_non_live_product_is_not_shadowing(): void {
		$this->assertFalse(
			FrontendRedirects::is_shadowing_row( '/product/type-53', '/product/type-53', 'product', 'draft', 937 )
		);
	}

	public function test_matching_path_on_another_post_type_is_not_shadowing(): void {
		$this->assertFalse(
			FrontendRedirects::is_shadowing_row( '/about', '/about', 'page', 'publish', 12 )
		);
	}

	public function test_private_product_on_its_own_url_is_shadowing(): void {
		$this->assertTrue(
			FrontendRedirects::is_shadowing_row( '/product/type-53', '/product/type-53', 'product', 'private', 937 )
		);
	}
}
