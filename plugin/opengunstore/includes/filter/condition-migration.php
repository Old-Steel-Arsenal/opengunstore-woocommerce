<?php
/**
 * One-shot migration: remap live products from pa_nra-grade → pa_condition.
 *
 * ─── WHAT THIS DOES ────────────────────────────────────────────────────────
 * Reads every product's current pa_nra-grade term assignment, maps each NRA
 * code to the matching 5-tier condition term (New / Excellent / Very Good /
 * Good / Fair), writes the new assignment to pa_condition via
 * wp_set_object_terms(), removes pa_nra-grade from the product's
 * _product_attributes meta, then permanently deletes the pa_nra-grade
 * taxonomy rows and WC attribute entry.
 *
 * ─── WHAT THIS DOES NOT DO ─────────────────────────────────────────────────
 * This is NOT fcpf_run_migration() (which read from the legacy nra_grade
 * CUSTOM taxonomy that is already empty on production). This migration reads
 * from the pa_nra-grade WC ATTRIBUTE taxonomy that currently holds live
 * product term assignments.
 *
 * ─── ENTRY POINTS ──────────────────────────────────────────────────────────
 * 1. WP-CLI: `wp ffl-filter migrate-condition [--force] [--dry-run]`
 *    Run --dry-run FIRST on production to verify counts before committing.
 * 2. Plugin activation hook (activation.php → fcpf_on_activate), gated by the
 *    `fcpf_condition_migrated_v1` option flag — runs once, idempotent.
 *    The activation path never runs dry-run mode.
 *
 * ─── PRODUCTION RUNBOOK ────────────────────────────────────────────────────
 * 1. Database backup (mandatory before any destructive migration).
 * 2. wp ffl-filter migrate-condition --dry-run   # inspect counts, no writes
 * 3. wp ffl-filter migrate-condition             # live run
 * 4. Verify: wp term list pa_condition --fields=term_id,name,count
 * 5. Verify: wp term list pa_nra-grade --fields=term_id,name,count  (should be empty)
 *
 * ─── PRODUCTION SAFETY ─────────────────────────────────────────────────────
 * ⚠  This migration is IRREVERSIBLE once it deletes pa_nra-grade rows.
 * The option flag `fcpf_condition_migrated_v1` prevents accidental re-runs.
 * Use --force only in a dev/staging environment.
 *
 * @package FFL_Core_Product_Filter
 */
defined( 'ABSPATH' ) || exit;

// ---------------------------------------------------------------------------
// Pure data — no WP calls, unit-testable without a WordPress runtime.
// ---------------------------------------------------------------------------

/**
 * Map of legacy NRA grade codes (uppercase) to condition term names.
 *
 * Used by fcpf_condition_resolve_nra_term() and unit-tested independently.
 * The "collapsed" entries reflect the 5-tier standard having fewer tiers:
 *   VG+ collapses up to Excellent (same band as EXC).
 *   G+  collapses up to Very Good (same band as VG).
 *   P   collapses up to Fair (lowest tier; no "Poor" equivalent).
 *
 * Live data snapshot (as of feat/condition-redesign baseline):
 *   FN(1 product), EXC(4), VG(4), G(3) — VG+/G+/F/P are currently empty.
 *
 * @return array<string,string>  NRA code (uppercase) => term name
 */
function fcpf_condition_nra_code_map(): array {
	return [
		'FN'  => 'New',        // Factory New
		'EXC' => 'Excellent',  // Excellent
		'VG+' => 'Excellent',  // Very Good Plus — collapses up to Excellent
		'VG'  => 'Very Good',  // Very Good
		'G+'  => 'Very Good',  // Good Plus — collapses up to Very Good
		'G'   => 'Good',       // Good
		'F'   => 'Fair',       // Fair
		'P'   => 'Fair',       // Poor — collapses up to Fair (no lower tier)
	];
}

/**
 * Resolve a pa_nra-grade WP_Term to the condition term name it maps to.
 *
 * Matching strategy (first hit wins):
 *   1. strtoupper($term->name) looked up directly in the code map.
 *   2. Slug normalised to a code key: uppercase + replace '-plus' → '+'.
 *      Handles WP-slugified variants: 'vg-plus' → 'VG+', 'g-plus' → 'G+'.
 *
 * Returns null when neither strategy yields a match; the caller should log
 * unmapped terms for manual review rather than silently skipping products.
 *
 * @param WP_Term $term  A term from the pa_nra-grade taxonomy.
 * @return string|null   condition term name, or null if unmapped.
 */
function fcpf_condition_resolve_nra_term( WP_Term $term ): ?string {
	$map = fcpf_condition_nra_code_map();

	$name_key = strtoupper( trim( (string) $term->name ) );
	if ( isset( $map[ $name_key ] ) ) {
		return $map[ $name_key ];
	}

	// Normalise slug: 'vg-plus' → 'VG+', 'g-plus' → 'G+', etc.
	$slug_key = strtoupper( str_replace( '-plus', '+', (string) $term->slug ) );
	if ( isset( $map[ $slug_key ] ) ) {
		return $map[ $slug_key ];
	}

	return null;
}

// ---------------------------------------------------------------------------
// WP-dependent migration functions
// ---------------------------------------------------------------------------

/**
 * Main entry point — remap products and clean up pa_nra-grade.
 *
 * When $dry_run is true: counts products that WOULD be remapped and terms
 * that WOULD be deleted, but makes zero writes to the database. This is the
 * recommended first pass on production before committing the live run.
 *
 * Returns a structured report array suitable for WP-CLI output.
 *
 * @param bool $force    When true, ignore the fcpf_condition_migrated_v1 flag.
 * @param bool $dry_run  When true, report only — no DB writes whatsoever.
 *                       The pa_condition seeder is SKIPPED in dry-run mode
 *                       (it writes term-meta and option flags); term-id
 *                       resolution is only needed on the live path anyway.
 * @return array{
 *   dry_run: bool,
 *   error?: string,
 *   skipped?: string,
 *   seeder_ran: bool,
 *   products_seen: int,
 *   products_with_nra_grade: int,
 *   products_to_set: int,
 *   per_code: array<string, array{osa_name: string, products: int}>,
 *   unmapped: array<string, int>,
 *   errors: list<string>,
 *   attrs_meta_updated: int,
 *   nra_grade_attr_exists: bool,
 *   nra_grade_attr_deleted: bool,
 *   visible_sections_updated: bool,
 *   cache_refreshed: bool,
 * }
 */
function fcpf_run_condition_migration( bool $force = false, bool $dry_run = false ): array {
	if ( ! function_exists( 'WC' ) ) {
		return [ 'dry_run' => $dry_run, 'error' => 'WooCommerce not active.' ];
	}
	if ( ! $dry_run && ! $force && (int) get_option( 'fcpf_condition_migrated_v1' ) === 1 ) {
		return [ 'dry_run' => $dry_run, 'skipped' => 'fcpf_condition_migrated_v1 already set; pass --force to re-run.' ];
	}

	$report = [
		'dry_run'                  => $dry_run,
		'seeder_ran'               => false,
		'products_seen'            => 0,
		'products_with_nra_grade'  => 0,
		'products_to_set'          => 0,
		'per_code'                 => [],    // [ 'FN' => ['osa_name' => 'New', 'products' => 1], ... ]
		'unmapped'                 => [],    // [ nra_term_name => count_of_products ]
		'errors'                   => [],    // [ 'pid=42: wp_set_object_terms error message' ]
		'attrs_meta_updated'       => 0,
		'nra_grade_attr_exists'    => false,
		'nra_grade_attr_deleted'   => false,
		'nra_grade_attr_preserved' => false,
		'visible_sections_updated' => false,
		'cache_refreshed'          => false,
	];

	// ── Step 1: Ensure pa_condition taxonomy + its terms exist ────────────
	// seed() writes term-meta, an option flag, busts a transient, and calls
	// flush_rewrite_rules — it must NOT run in dry-run mode (zero-writes
	// guarantee). On the live path it's idempotent; safe to re-run.
	require_once FFL_CORE_DIR . 'includes/catalog/class-condition.php';
	if ( ! $dry_run ) {
		\FflCore\Catalog\Condition::seed( false );
		$report['seeder_ran'] = true;
	}

	// Register pa_nra-grade for this request so term lookups work even though
	// the plugin no longer registers it at init.
	if ( function_exists( 'fcpf_register_pa_taxonomy_for_this_request' ) ) {
		fcpf_register_pa_taxonomy_for_this_request( 'pa_nra-grade' );
	}

	// ── Step 2: Audit / remap products ────────────────────────────────────
	// Query every product regardless of status so drafts / private listings
	// are counted (and migrated on the live run).
	$pids = get_posts( [
		'post_type'      => 'product',
		'posts_per_page' => -1,
		'post_status'    => [ 'publish', 'draft', 'pending', 'private', 'trash' ],
		'fields'         => 'ids',
	] );

	// Cap peak memory on large catalogs: raise the admin memory limit and stop
	// the object cache from growing unboundedly across the per-product writes
	// below. For very large catalogs run the WP-CLI command instead — it has no
	// web-request time limit (see this file's runbook).
	if ( ! $dry_run ) {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		wp_suspend_cache_addition( true );
	}

	foreach ( $pids as $pid ) {
		$report['products_seen']++;

		$nra_terms = get_the_terms( $pid, 'pa_nra-grade' );
		if ( ! $nra_terms || is_wp_error( $nra_terms ) ) {
			continue; // Product has no pa_nra-grade assignment — skip.
		}

		$report['products_with_nra_grade']++;
		$condition_term_ids  = [];
		$this_product_mapped = false; // tracks whether ≥1 term resolved (for dry-run counter)

		foreach ( $nra_terms as $nra_term ) {
			$osa_name = fcpf_condition_resolve_nra_term( $nra_term );
			$nra_code = strtoupper( trim( $nra_term->name ) );

			if ( null === $osa_name ) {
				$report['unmapped'][ $nra_term->name ] =
					( $report['unmapped'][ $nra_term->name ] ?? 0 ) + 1;
				continue;
			}

			// Accumulate per-code counts (for --dry-run report).
			if ( ! isset( $report['per_code'][ $nra_code ] ) ) {
				$report['per_code'][ $nra_code ] = [ 'osa_name' => $osa_name, 'products' => 0 ];
			}
			$report['per_code'][ $nra_code ]['products']++;
			$this_product_mapped = true;

			if ( $dry_run ) {
				continue; // Don't resolve term IDs — just counting.
			}

			$osa_term = get_term_by( 'name', $osa_name, \FflCore\Catalog\Condition::TAXONOMY );
			if ( $osa_term && ! is_wp_error( $osa_term ) ) {
				$condition_term_ids[] = (int) $osa_term->term_id;
			}
		}

		if ( $dry_run ) {
			// Count this product only if at least one of its NRA terms mapped.
			if ( $this_product_mapped ) {
				$report['products_to_set']++;
			}
			continue;
		}

		// ── Live run: write term assignments ──────────────────────────────
		$condition_term_ids = array_values( array_unique( $condition_term_ids ) );

		if ( $condition_term_ids ) {
			$result = wp_set_object_terms( $pid, $condition_term_ids, \FflCore\Catalog\Condition::TAXONOMY, false );
			if ( is_wp_error( $result ) ) {
				$report['errors'][] = sprintf( 'pid=%d: %s', $pid, $result->get_error_message() );
				continue; // Don't update attrs-meta — term assignment failed.
			}
			$report['products_to_set']++;
		}

		// Only rewrite _product_attributes for products that actually received a
		// pa_condition assignment. A product whose NRA term was unmapped keeps its
		// pa_nra-grade entry, so Step 3 (below) can preserve the whole attribute
		// without leaving that product's grade data half-stripped.
		if ( $condition_term_ids && fcpf_condition_remap_product_attrs_meta( $pid, $condition_term_ids ) ) {
			$report['attrs_meta_updated']++;
		}
	}

	if ( ! $dry_run ) {
		wp_suspend_cache_addition( false );
	}

	// ── Step 3: Check / delete the pa_nra-grade WC attribute ──────────────
	global $wpdb;
	$nra_attr_id = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT attribute_id FROM {$wpdb->prefix}woocommerce_attribute_taxonomies
			 WHERE attribute_name = %s LIMIT 1",
			'nra-grade'
		)
	);
	$report['nra_grade_attr_exists'] = $nra_attr_id > 0;

	// Deleting pa_nra-grade (its terms + every product relationship) is
	// IRREVERSIBLE, so only do it when EVERY product was safely remapped. If any
	// NRA term was unmapped or any assignment errored, preserve the attribute and
	// its data and leave the migrated flag unset (Step 5) so the run can be
	// repeated after the code map is extended — no grade data is ever lost.
	$clean = empty( $report['unmapped'] ) && empty( $report['errors'] );

	if ( ! $dry_run && $clean ) {
		$report['nra_grade_attr_deleted'] = fcpf_condition_delete_nra_grade_attribute( $nra_attr_id );
	} elseif ( ! $dry_run ) {
		$report['nra_grade_attr_preserved'] = true;
		$report['preserved_reason']         = 'Unmapped NRA terms or assignment errors — pa_nra-grade kept intact to avoid grade-data loss. Extend fcpf_condition_nra_code_map() and re-run with --force.';
	}

	// ── Step 4: Check fcpf_visible_sections for stale 'pa_nra-grade' ──────
	// The option stores AXIS KEYS (e.g. 'filter_nra-grade'), not taxonomy slugs.
	// 'pa_nra-grade' is never stored there; no rename is needed. Confirmed
	// safe to leave as-is: 'filter_nra-grade' → 'pa_condition' mapping is
	// handled in code by fcpf_axes() and requires no DB option update.
	$report['visible_sections_updated'] = false; // no-op: confirmed by inspection.

	// ── Step 5: Refresh WC cache + set flag (live run only) ───────────────
	if ( ! $dry_run ) {
		delete_transient( 'wc_attribute_taxonomies' );
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients();
		}
		$report['cache_refreshed'] = true;

		// Only mark the migration complete on a clean, fully-remapped run. An
		// incomplete run leaves the flag unset so activation / CLI re-runs it once
		// the map covers the remaining terms.
		if ( $clean ) {
			update_option( 'fcpf_condition_migrated_v1', 1, false );
		}
		flush_rewrite_rules( false );
	}

	return $report;
}

/**
 * Update a single product's _product_attributes meta:
 *   - Remove the 'pa_nra-grade' entry (preserving is_taxonomy/visible/variation flags).
 *   - Insert a 'pa_condition' entry if the product received condition term(s).
 *
 * Only called on the live (non-dry-run) path.
 * Returns true when the meta was written, false when nothing changed.
 *
 * @param int   $post_id            WC product post ID.
 * @param int[] $condition_term_ids condition term IDs assigned to this product.
 */
function fcpf_condition_remap_product_attrs_meta( int $post_id, array $condition_term_ids ): bool {
	$attrs = (array) get_post_meta( $post_id, '_product_attributes', true );
	$dirty = false;

	// Remove the legacy pa_nra-grade entry; preserve the old flags in case
	// we need to restore them (captured before unset for reference).
	if ( isset( $attrs['pa_nra-grade'] ) ) {
		unset( $attrs['pa_nra-grade'] );
		$dirty = true;
	}

	// Add pa_condition entry if the product has condition terms AND it's not
	// already registered there (may have been added by a previous partial run).
	if ( $condition_term_ids && ! isset( $attrs[ \FflCore\Catalog\Condition::TAXONOMY ] ) ) {
		$attrs[ \FflCore\Catalog\Condition::TAXONOMY ] = [
			'name'         => \FflCore\Catalog\Condition::TAXONOMY,
			'value'        => '',
			'position'     => count( $attrs ),
			'is_visible'   => 1,
			'is_variation' => 0,
			'is_taxonomy'  => 1,
		];
		$dirty = true;
	}

	if ( $dirty ) {
		update_post_meta( $post_id, '_product_attributes', $attrs );
		return true;
	}
	return false;
}

/**
 * Delete the pa_nra-grade WC attribute and all its term data.
 *
 * Prefers the WC high-level API (wc_delete_attribute) which handles terms,
 * term_taxonomy, relationships, the attribute row, and cache in one call.
 * Falls back to manual DB cleanup if the function is unavailable.
 *
 * @param int $attr_id  The woocommerce_attribute_taxonomies.attribute_id for
 *                      pa_nra-grade (0 = look it up, -1 = already deleted).
 * @return bool  True if the attribute was deleted; false if it didn't exist.
 */
function fcpf_condition_delete_nra_grade_attribute( int $attr_id = 0 ): bool {
	global $wpdb;

	if ( $attr_id <= 0 ) {
		$attr_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT attribute_id FROM {$wpdb->prefix}woocommerce_attribute_taxonomies
				 WHERE attribute_name = %s LIMIT 1",
				'nra-grade'
			)
		);
	}

	if ( ! $attr_id ) {
		return false; // Already deleted or never existed.
	}

	// Prefer WC's own delete function — it handles term/relationship cleanup,
	// fires do_action('woocommerce_attribute_deleted'), and busts the cache.
	if ( function_exists( 'wc_delete_attribute' ) ) {
		return (bool) wc_delete_attribute( $attr_id );
	}

	// Fallback: manual cleanup (WC function unavailable e.g. during install).
	if ( function_exists( 'fcpf_drop_legacy_taxonomy_rows' ) ) {
		fcpf_drop_legacy_taxonomy_rows( 'pa_nra-grade' );
	}
	$deleted = (int) $wpdb->delete(
		"{$wpdb->prefix}woocommerce_attribute_taxonomies",
		[ 'attribute_id' => $attr_id ],
		[ '%d' ]
	);
	delete_transient( 'wc_attribute_taxonomies' );
	if ( function_exists( 'wc_attribute_taxonomies' ) ) {
		wc_attribute_taxonomies();
	}
	return $deleted > 0;
}
