<?php
declare( strict_types=1 );

use FflCore\SEO\Frontend\Redirects as FrontendRedirects;
use FflCore\SEO\Redirects;
use PHPUnit\Framework\TestCase;

/**
 * Auto-301 on product de-publish (spec §4.2).
 *
 * Why this matters, verified by reading the engine: Frontend\Redirects::
 * maybe_redirect() runs on template_redirect priority 1 — BEFORE WordPress
 * resolves a template — and Redirects::find() is an exact normalized-path
 * lookup. So a redirect row whose source equals a LIVE product's path will
 * shadow that product's page outright. The loop guard does not save us: it
 * only skips when target normalizes to the same path, and our targets are
 * hubs/categories, never the product itself. That is precisely why the
 * draft→publish revocation is load-bearing rather than tidy-up.
 *
 * Only the pure decision layer is unit-testable here (this suite runs without
 * a WordPress runtime, per tests/bootstrap.php); the wp-coupled wrappers are
 * kept thin around these functions, matching how normalize_path/
 * item_condition_uri are already split in this module.
 */
final class RedirectsAutoTransitionTest extends TestCase {

	// ─── Creation matrix ────────────────────────────────────────────────────

	public function test_publish_to_draft_on_a_product_creates(): void {
		$this->assertTrue( FrontendRedirects::should_auto_redirect( 'publish', 'draft', 'product' ) );
	}

	public function test_creation_is_limited_to_products(): void {
		foreach ( array( 'post', 'page', 'shop_order', 'attachment' ) as $type ) {
			$this->assertFalse(
				FrontendRedirects::should_auto_redirect( 'publish', 'draft', $type ),
				"{$type} must not get lifecycle redirects — §4.2 scopes this to products"
			);
		}
	}

	/**
	 * Creation is deliberately CONSERVATIVE: only the transition the spec names.
	 * The asymmetry with revocation below is intentional — see the class docblock
	 * on shadowing. Creating a redirect wrongly hides a live page; that is the
	 * expensive mistake, so anything not explicitly specified must not create.
	 */
	public function test_no_other_transition_creates(): void {
		$cases = array(
			array( 'draft', 'publish' ),   // the republish path (revokes, never creates)
			array( 'publish', 'publish' ), // ordinary save of a live product
			array( 'draft', 'draft' ),
			array( 'pending', 'draft' ),   // never was public — nothing to preserve
			array( 'auto-draft', 'draft' ),
			array( 'new', 'publish' ),
			array( 'draft', 'trash' ),
		);
		foreach ( $cases as list( $old, $new ) ) {
			$this->assertFalse(
				FrontendRedirects::should_auto_redirect( $old, $new, 'product' ),
				"{$old} → {$new} must not create a redirect"
			);
		}
	}

	// ─── Revocation matrix ──────────────────────────────────────────────────

	public function test_draft_to_publish_revokes(): void {
		$this->assertTrue( FrontendRedirects::should_revoke_auto( 'draft', 'publish', 'product' ) );
	}

	/**
	 * Revocation is deliberately LIBERAL: any transition INTO publish clears the
	 * auto row. Two reasons.
	 *
	 * 1. Risk asymmetry — revoking when we needn't merely restores the old 404
	 *    behavior (not a regression); failing to revoke shadows a live product.
	 * 2. Slug reuse — a BRAND NEW product can be created on a slug that an
	 *    older drafted product's auto redirect still points away from. That
	 *    transition is new/auto-draft → publish, not draft → publish, and
	 *    without this breadth the new product would 301 away on its first hit.
	 */
	public function test_any_entry_into_publish_revokes(): void {
		foreach ( array( 'draft', 'pending', 'private', 'trash', 'auto-draft', 'new', 'future' ) as $old ) {
			$this->assertTrue(
				FrontendRedirects::should_revoke_auto( $old, 'publish', 'product' ),
				"{$old} → publish must revoke: a live product may never be shadowed"
			);
		}
	}

	/**
	 * publish → publish is the ordinary save. Products are re-saved constantly by
	 * the Frappe sync, so revoking here would fire a DELETE on every push for no
	 * benefit: the row cannot exist, since reaching publish always revoked first.
	 */
	public function test_ordinary_save_of_a_live_product_does_not_revoke(): void {
		$this->assertFalse( FrontendRedirects::should_revoke_auto( 'publish', 'publish', 'product' ) );
	}

	public function test_revocation_is_limited_to_products(): void {
		$this->assertFalse( FrontendRedirects::should_revoke_auto( 'draft', 'publish', 'page' ) );
	}

	public function test_leaving_publish_never_revokes(): void {
		$this->assertFalse( FrontendRedirects::should_revoke_auto( 'publish', 'draft', 'product' ) );
	}

	// ─── WordPress argument order ───────────────────────────────────────────

	/**
	 * transition_post_status passes ($new_status, $old_status, $post) — new
	 * FIRST. Silently swapping those two turns "product was drafted" into
	 * "product was published" and vice versa: the hook would then create
	 * redirects that shadow live products and revoke the ones that matter,
	 * with every pure test above still green. transition_action() takes WP's
	 * order so that mistake is caught here rather than in production.
	 */
	public function test_transition_action_takes_new_status_first(): void {
		$this->assertSame(
			'create',
			FrontendRedirects::transition_action( 'draft', 'publish', 'product' ),
			'(new=draft, old=publish) is the de-publish that must CREATE'
		);
		$this->assertSame(
			'revoke',
			FrontendRedirects::transition_action( 'publish', 'draft', 'product' ),
			'(new=publish, old=draft) is the republish that must REVOKE'
		);
	}

	public function test_transition_action_is_none_for_everything_else(): void {
		$this->assertSame( 'none', FrontendRedirects::transition_action( 'publish', 'publish', 'product' ) );
		$this->assertSame( 'none', FrontendRedirects::transition_action( 'draft', 'pending', 'product' ) );
		$this->assertSame( 'none', FrontendRedirects::transition_action( 'draft', 'publish', 'page' ) );
	}

	/**
	 * Revocation is checked BEFORE creation, so the two can never both fire.
	 */
	public function test_actions_are_mutually_exclusive(): void {
		$statuses = array( 'publish', 'draft', 'pending', 'private', 'trash', 'auto-draft', 'new', 'future' );
		foreach ( $statuses as $new ) {
			foreach ( $statuses as $old ) {
				$action = FrontendRedirects::transition_action( $new, $old, 'product' );
				$this->assertContains( $action, array( 'create', 'revoke', 'none' ), "{$old} → {$new}" );
			}
		}
	}

	// ─── _osa_hub_page meta shapes (§4.5 authoring contract) ────────────────

	public function test_page_id_shapes(): void {
		$this->assertSame( 'id', FrontendRedirects::hub_meta_kind( 1420 ) );
		$this->assertSame( 'id', FrontendRedirects::hub_meta_kind( '1420' ) );
		$this->assertSame( 'id', FrontendRedirects::hub_meta_kind( ' 1420 ' ) );
	}

	public function test_url_shapes(): void {
		$this->assertSame( 'url', FrontendRedirects::hub_meta_kind( '/firearms/sks/' ) );
		$this->assertSame( 'url', FrontendRedirects::hub_meta_kind( 'https://example.test/firearms/sks/' ) );
		$this->assertSame( 'url', FrontendRedirects::hub_meta_kind( 'http://example.test/firearms/sks/' ) );
	}

	/**
	 * Anything unrecognised must fall through to the category link rather than
	 * become a broken redirect target — an empty meta box, a bare slug someone
	 * typed by hand, a zero, a stray note.
	 */
	public function test_unusable_shapes_fall_through(): void {
		foreach ( array( '', '   ', '0', 0, 'sks', 'firearms/sks', 'see the SKS page', null, array(), false ) as $value ) {
			$this->assertSame(
				'none',
				FrontendRedirects::hub_meta_kind( $value ),
				'unusable meta must not be treated as a hub: ' . var_export( $value, true )
			);
		}
	}

	// ─── Target resolution chain (§4.2) ─────────────────────────────────────

	public function test_hub_wins_when_present(): void {
		$this->assertSame(
			'https://example.test/firearms/sig-p226/',
			FrontendRedirects::pick_target(
				'https://example.test/firearms/sig-p226/',
				'https://example.test/product-category/handgun/',
				'https://example.test/shop/'
			)
		);
	}

	public function test_category_is_used_when_no_hub(): void {
		$this->assertSame(
			'https://example.test/product-category/handgun/',
			FrontendRedirects::pick_target( '', 'https://example.test/product-category/handgun/', 'https://example.test/shop/' )
		);
	}

	public function test_shop_is_the_last_resort(): void {
		$this->assertSame(
			'https://example.test/shop/',
			FrontendRedirects::pick_target( '', '', 'https://example.test/shop/' )
		);
	}

	/**
	 * Whitespace-only candidates are not targets. A blank term meta stored as
	 * " " would otherwise 301 sold guns to an empty string, i.e. to the site
	 * root by way of wp_safe_redirect — silently worse than the 404 we set out
	 * to fix.
	 */
	public function test_blank_candidates_are_skipped(): void {
		$this->assertSame(
			'https://example.test/shop/',
			FrontendRedirects::pick_target( '   ', "\n", 'https://example.test/shop/' )
		);
	}

	public function test_everything_blank_yields_empty_and_callers_must_bail(): void {
		$this->assertSame( '', FrontendRedirects::pick_target( '', '', '' ) );
	}

	// ─── Manual redirects outrank automation ────────────────────────────────

	/**
	 * Redirects::add() upserts on source, so an unguarded auto-write would
	 * silently overwrite an admin's hand-made redirect for the same path — and
	 * the later revoke would then DELETE data a human entered. An existing
	 * MANUAL row must therefore be left strictly alone.
	 */
	public function test_manual_row_is_never_touched(): void {
		$this->assertSame( 'skip', Redirects::auto_write_decision( 42, false ) );
	}

	public function test_existing_auto_row_is_refreshed(): void {
		$this->assertSame( 'update', Redirects::auto_write_decision( 42, true ) );
	}

	public function test_absent_row_is_inserted(): void {
		$this->assertSame( 'insert', Redirects::auto_write_decision( null, false ) );
		$this->assertSame( 'insert', Redirects::auto_write_decision( 0, false ) );
	}

	// ─── Source/target sanity ───────────────────────────────────────────────

	/**
	 * A redirect whose target normalizes to its own source is a loop. add() has
	 * no such guard (only the request-time resolver does, and only for exact
	 * path equality), so the lifecycle writer must refuse to store one.
	 */
	public function test_self_referential_redirect_is_refused(): void {
		$this->assertFalse( FrontendRedirects::is_storable_redirect( '/product/foo', '/product/foo' ) );
		$this->assertFalse( FrontendRedirects::is_storable_redirect( '/product/foo', 'https://example.test/product/foo/' ) );
	}

	public function test_ordinary_pair_is_storable(): void {
		$this->assertTrue( FrontendRedirects::is_storable_redirect( '/product/foo', 'https://example.test/firearms/sks/' ) );
	}

	public function test_empty_source_or_target_is_refused(): void {
		$this->assertFalse( FrontendRedirects::is_storable_redirect( '', 'https://example.test/shop/' ) );
		$this->assertFalse( FrontendRedirects::is_storable_redirect( '/product/foo', '' ) );
	}

	/**
	 * normalize_path('/') collapses bare domains to the root, and Redirects::add()
	 * already refuses a '/' source for that reason. Keep the guard here too so the
	 * lifecycle path never even attempts it.
	 */
	public function test_root_source_is_refused(): void {
		$this->assertFalse( FrontendRedirects::is_storable_redirect( '/', 'https://example.test/shop/' ) );
	}
}
