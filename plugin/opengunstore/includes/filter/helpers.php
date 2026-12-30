<?php
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only catalogue filters and list views.
/**
 * Helpers shared between the sidebar and toolbar blocks.
 *
 * @package FflCore
 */
defined( 'ABSPATH' ) || exit;

/**
 * Axis key (and URL param) of the non-taxonomy "In Stock" axis. Stored in the
 * `fcpf_axes` option with taxonomy null — same shape as `price` — and carries
 * the admin "source" sentinel `in_stock`.
 */
const FCPF_AXIS_IN_STOCK = 'filter_instock';

/**
 * Canonical built-in axis list. Also the fallback when no `fcpf_axes`
 * option is stored. Ordered; each entry has key/taxonomy/label/enabled.
 * `price` is the lone non-taxonomy axis (taxonomy null).
 *
 * @return array<int, array{key:string, taxonomy:?string, label:string, enabled:bool}>
 */
function fcpf_default_axes(): array {
	return [
		[ 'key' => 'filter_cat',       'taxonomy' => 'product_cat',   'label' => __( 'Category',  'opengunstore' ), 'enabled' => true ],
		[ 'key' => 'filter_brand',     'taxonomy' => 'product_brand', 'label' => __( 'Brand',     'opengunstore' ), 'enabled' => true ],
		[ 'key' => 'filter_caliber',   'taxonomy' => FCPF_PA_CALIBER, 'label' => __( 'Caliber',   'opengunstore' ), 'enabled' => true ],
		[ 'key' => 'filter_action',    'taxonomy' => FCPF_PA_ACTION,  'label' => __( 'Action',    'opengunstore' ), 'enabled' => true ],
		[ 'key' => 'filter_era',       'taxonomy' => FCPF_PA_ERA,     'label' => __( 'Era',       'opengunstore' ), 'enabled' => true ],
		[ 'key' => 'filter_nra-grade', 'taxonomy' => FCPF_PA_GRADE,   'label' => __( 'Condition', 'opengunstore' ), 'enabled' => true ],
		fcpf_instock_axis_entry(),
		[ 'key' => 'price',            'taxonomy' => null,            'label' => __( 'Price',     'opengunstore' ), 'enabled' => true ],
	];
}

/**
 * The In Stock axis entry. Shared by the defaults and by the one-time backfill
 * that adds the axis to sites whose stored `fcpf_axes` predates it.
 *
 * @return array{key:string, taxonomy:null, label:string, enabled:bool}
 */
function fcpf_instock_axis_entry(): array {
	return [
		'key'      => FCPF_AXIS_IN_STOCK,
		'taxonomy' => null,
		'label'    => __( 'Availability', 'opengunstore' ),
		'enabled'  => true,
	];
}

/**
 * Insert the In Stock axis into a stored list that lacks it, just above Price
 * (appended when there is no price row). Pure; idempotent.
 *
 * @param array $axes  Stored axis list.
 * @param array $entry Entry to insert (fcpf_instock_axis_entry()).
 */
function fcpf_insert_instock_axis( array $axes, array $entry ): array {
	foreach ( $axes as $a ) {
		if ( is_array( $a ) && FCPF_AXIS_IN_STOCK === ( $a['key'] ?? '' ) ) {
			return $axes;
		}
	}
	$out      = [];
	$inserted = false;
	foreach ( $axes as $a ) {
		if ( ! $inserted && is_array( $a ) && 'price' === ( $a['key'] ?? '' ) ) {
			$out[]    = $entry;
			$inserted = true;
		}
		$out[] = $a;
	}
	if ( ! $inserted ) {
		$out[] = $entry;
	}
	return $out;
}

/**
 * One-time backfill of the In Stock axis for installs that already stored an
 * `fcpf_axes` option (where fcpf_default_axes() no longer applies). Runs from
 * activation AND admin_init so a file-only deploy — no re-activation — still
 * picks it up. No-op once the flag is set, so an admin who deletes the row
 * keeps it deleted.
 */
function fcpf_ensure_instock_axis(): void {
	if ( 1 === (int) get_option( 'fcpf_instock_axis_v1' ) ) {
		return;
	}
	$stored = get_option( 'fcpf_axes', null );
	if ( is_array( $stored ) && $stored ) {
		update_option( 'fcpf_axes', fcpf_insert_instock_axis( $stored, fcpf_instock_axis_entry() ), false );
	}
	update_option( 'fcpf_instock_axis_v1', 1, false );
}

/**
 * Is a filter param's raw value an "on" flag? Pure — accepts the array shape a
 * checkbox named `filter_instock[]` posts as well as a bare scalar.
 *
 * @param mixed $raw
 */
function fcpf_is_flag_on( $raw ): bool {
	if ( is_array( $raw ) ) {
		$raw = reset( $raw );
	}
	$val = strtolower( trim( (string) $raw ) );
	return '' !== $val && ! in_array( $val, [ '0', 'no', 'false', 'off' ], true );
}

/**
 * Is the In Stock filter on? On by default (owner ruling 2026-09-25: the catalog
 * opens on what can be bought); `?filter_instock=0` — what the sidebar posts when
 * the box is unticked — shows everything. Pure.
 *
 * @param bool  $present Whether the param is on the request at all.
 * @param mixed $raw     Its value.
 */
function fcpf_instock_on( bool $present, $raw ): bool {
	return ! $present || fcpf_is_flag_on( $raw );
}

/** Is the In Stock filter on for this request? */
function fcpf_instock_requested(): bool {
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- fcpf_is_flag_on() compares against known values.
	return fcpf_instock_on( isset( $_GET[ FCPF_AXIS_IN_STOCK ] ), wp_unslash( $_GET[ FCPF_AXIS_IN_STOCK ] ?? '' ) );
}

/**
 * Is the In Stock axis usable on this site? False when the admin deleted the
 * axis row, or when WooCommerce is already hiding out-of-stock products
 * catalog-wide — in which case the checkbox would be a control that does
 * nothing, so we render neither it nor its chip.
 */
function fcpf_instock_axis_available(): bool {
	$axes = fcpf_axes();
	if ( ! isset( $axes[ FCPF_AXIS_IN_STOCK ] ) ) {
		return false;
	}
	return 'yes' !== get_option( 'woocommerce_hide_out_of_stock_items' );
}

/**
 * Sidebar row for the In Stock axis, in the same shape fcpf_term_filter_items()
 * returns so the section renders through the shared row template. Empty list =
 * section hidden (fcpf_instock_axis_available() said no).
 *
 * The count is published products minus those carrying the `outofstock`
 * visibility term — the same catalog-wide (not filter-intersected) basis the
 * taxonomy rows use.
 *
 * @return array<int, array{value:string, label:string, count:int}>
 */
function fcpf_instock_items(): array {
	if ( ! fcpf_instock_axis_available() ) {
		return [];
	}
	return [
		[
			'value' => '1',
			'label' => __( 'In Stock', 'opengunstore' ),
			'count' => fcpf_instock_count(),
		],
	];
}

/** Published products that are not flagged out of stock. */
function fcpf_instock_count(): int {
	$counts = wp_count_posts( 'product' );
	$total  = $counts ? (int) $counts->publish : 0;
	$ids    = function_exists( 'wc_get_product_visibility_term_ids' ) ? wc_get_product_visibility_term_ids() : [];
	$term   = empty( $ids['outofstock'] ) ? null : get_term_by( 'term_taxonomy_id', (int) $ids['outofstock'] );
	$oos    = ( $term && ! is_wp_error( $term ) ) ? (int) $term->count : 0;
	return max( 0, $total - $oos );
}

/**
 * Validate + clean a raw axis list. Pure: taxonomy existence is injected so
 * the function is unit-testable without a WP runtime.
 *
 * @param array    $raw        Stored / default list.
 * @param callable $tax_exists fn(string $taxonomy): bool
 * @return array<int, array{key:string, taxonomy:?string, label:string, enabled:bool}>
 */
function fcpf_normalize_axes( array $raw, callable $tax_exists ): array {
	$out  = [];
	$seen = [];
	foreach ( $raw as $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		$key = isset( $entry['key'] ) ? (string) $entry['key'] : '';
		if ( '' === $key || isset( $seen[ $key ] ) ) {
			continue;
		}
		$taxonomy = ( array_key_exists( 'taxonomy', $entry ) && null !== $entry['taxonomy'] )
			? (string) $entry['taxonomy']
			: null;
		if ( null !== $taxonomy && ! $tax_exists( $taxonomy ) ) {
			continue;
		}
		$label = isset( $entry['label'] ) ? trim( (string) $entry['label'] ) : '';
		if ( '' === $label ) {
			$label = $key;
		}
		$out[]        = [
			'key'      => $key,
			'taxonomy' => $taxonomy,
			'label'    => $label,
			'enabled'  => ! empty( $entry['enabled'] ),
		];
		$seen[ $key ] = true;
	}
	return $out;
}

/**
 * Resolved, validated axis list from the `fcpf_axes` option (defaults when
 * unset/empty). NOT statically cached: taxonomy registration changes during a
 * request, so caching an early call could permanently drop pa_* axes.
 *
 * @return array<int, array{key:string, taxonomy:?string, label:string, enabled:bool}>
 */
function fcpf_axes_list(): array {
	$raw = get_option( 'fcpf_axes', null );
	if ( ! is_array( $raw ) || ! $raw ) {
		$raw = fcpf_default_axes();
	}
	return fcpf_normalize_axes( $raw, 'taxonomy_exists' );
}

/**
 * Map view consumed by query.php, chips, and the sidebar render.
 *
 * @return array<string, array{label:string, taxonomy:?string}>
 */
function fcpf_axes(): array {
	$map = [];
	foreach ( fcpf_axes_list() as $a ) {
		$map[ $a['key'] ] = [ 'label' => $a['label'], 'taxonomy' => $a['taxonomy'] ];
	}
	return $map;
}

/**
 * Build sidebar filter items from a taxonomy's terms, dropping empties.
 *
 * Terms whose product count is 0 are excluded so the filter never lists a
 * caliber nobody can select (stale re-synced shells like `9mm`/`.30`) or a
 * 0-count category (`Handgun`/`Uncategorized`/`Other Firearm`). The count we
 * test is the same value the row renders, so "shown" and "selectable" can
 * never disagree. Applies to every taxonomy axis (caliber + category alike);
 * the price axis renders separately and is untouched.
 *
 * Pure: accepts any array of term-like objects exposing slug/name/count
 * (WP_Term or a stub), so it is unit-testable without a WP runtime. A
 * WP_Error or non-array (e.g. a failed get_terms) coerces to an empty list.
 *
 * @param mixed $terms WP_Term[] on success; WP_Error / non-array on failure.
 * @return array<int, array{value:string, label:string, count:int}>
 */
function fcpf_term_filter_items( $terms ): array {
	if ( ! is_array( $terms ) ) {
		return [];
	}
	$items = [];
	foreach ( $terms as $t ) {
		$count = (int) ( $t->count ?? 0 );
		if ( $count < 1 ) {
			continue; // Hide empty terms — empty caliber shells / 0-count categories.
		}
		$items[] = [
			'value' => (string) ( $t->slug ?? '' ),
			'label' => (string) ( $t->name ?? '' ),
			'count' => $count,
		];
	}
	return $items;
}

/**
 * Category-axis items as an indented tree, optionally scoped to one subtree.
 *
 * Same visibility rule and item shape as fcpf_term_filter_items() (count < 1
 * hidden) plus a `depth` key. Terms come in get_terms() order, which for
 * product_cat is WooCommerce's menu_order — the category-tree order — so
 * siblings keep that order and each child lands directly under its parent.
 *
 * $root_id > 0 (a product_cat archive): only that term's descendants, its
 * direct children at depth 0; the root itself is not listed (filtering the
 * Parts page by Parts is a no-op). $root_id 0: the whole tree.
 *
 * $keep: slugs the request has checked. They are always listed — even when
 * empty or outside the subtree — so a selection can always be seen and
 * unticked. Ones the walk did not reach are listed first, at depth 0.
 *
 * The count on a front-end product_cat term already includes descendants
 * (WooCommerce swaps in product_count_product_cat — wc_change_term_counts),
 * so an empty parent never hides a non-empty child.
 *
 * Pure (term-like objects with term_id/parent/slug/name/count).
 *
 * @param mixed    $terms   WP_Term[]; anything else yields [].
 * @param int      $root_id Subtree root term_id, 0 for all.
 * @param string[] $keep    Checked slugs.
 * @return array<int, array{value:string, label:string, count:int, depth:int}>
 */
function fcpf_term_tree_items( $terms, int $root_id = 0, array $keep = [] ): array {
	if ( ! is_array( $terms ) ) {
		return [];
	}
	$by_parent = [];
	$ids       = [];
	foreach ( $terms as $t ) {
		$by_parent[ (int) ( $t->parent ?? 0 ) ][] = $t;
		$ids[ (int) ( $t->term_id ?? 0 ) ]       = true;
	}
	$item = static fn( $t, int $depth ): array => [
		'value' => (string) ( $t->slug ?? '' ),
		'label' => (string) ( $t->name ?? '' ),
		'count' => (int) ( $t->count ?? 0 ),
		'depth' => $depth,
	];

	$tree    = [];
	$emitted = [];
	$walk    = static function ( int $parent, int $depth ) use ( &$walk, &$tree, &$emitted, $by_parent, $keep, $item ): void {
		foreach ( $by_parent[ $parent ] ?? [] as $t ) {
			$slug  = (string) ( $t->slug ?? '' );
			$kept  = in_array( $slug, $keep, true );
			if ( (int) ( $t->count ?? 0 ) < 1 && ! $kept ) {
				continue; // Empty — and so is every descendant (counts include them).
			}
			$tree[]           = $item( $t, $depth );
			$emitted[ $slug ] = true;
			$walk( (int) $t->term_id, $depth + 1 );
		}
	};
	// A term whose parent is not in the list (orphaned by a deleted parent) is
	// a root too in the full view, same as a flat list would have shown it.
	$walk( $root_id, 0 );
	if ( 0 === $root_id ) {
		foreach ( $by_parent as $parent => $children ) {
			if ( 0 !== $parent && ! isset( $ids[ $parent ] ) ) {
				$walk( $parent, 0 );
			}
		}
	}

	$extra = [];
	foreach ( $terms as $t ) {
		$slug = (string) ( $t->slug ?? '' );
		if ( in_array( $slug, $keep, true ) && ! isset( $emitted[ $slug ] ) ) {
			$extra[]          = $item( $t, 0 );
			$emitted[ $slug ] = true;
		}
	}
	return array_merge( $extra, $tree );
}

/**
 * Which part of the category tree the CATEGORY axis shows on a category page.
 *
 * Normally the current category's subtree. On a leaf (no descendant with
 * products) the subtree is empty, so show the siblings instead — the parent's
 * subtree — with the current category pre-checked (`implied`); the sidebar
 * then submits to the parent's page, so ticking a sibling ORs it with the
 * current one instead of intersecting to nothing. Pure.
 *
 * A TOP-LEVEL leaf has no parent page to submit to (its "siblings" would be
 * the whole top level on /shop/), so it keeps its own scope: root = itself,
 * nothing implied — the form stays on its own page and CATEGORY lists nothing
 * but checked values. The rule holds for any tree, flat ones included.
 *
 * @param mixed $terms      product_cat terms (see fcpf_term_tree_items()).
 * @param int   $current_id Current product_cat term_id, 0 when not on one.
 * @return array{root:int, implied:string}
 */
function fcpf_cat_scope( $terms, int $current_id ): array {
	if ( $current_id < 1 || ! is_array( $terms ) || fcpf_term_tree_items( $terms, $current_id ) ) {
		return [ 'root' => max( 0, $current_id ), 'implied' => '' ];
	}
	foreach ( $terms as $t ) {
		if ( (int) ( $t->term_id ?? 0 ) === $current_id ) {
			$parent = (int) ( $t->parent ?? 0 );
			return $parent > 0
				? [ 'root' => $parent, 'implied' => (string) ( $t->slug ?? '' ) ]
				: [ 'root' => $current_id, 'implied' => '' ];
		}
	}
	return [ 'root' => $current_id, 'implied' => '' ];
}

/**
 * Base URL every filter link submits to: the product_cat archive being viewed
 * (so filtering keeps the visitor on /product-category/…/), else the shop.
 * Pass a term_id to get that category's URL instead (0 = the shop).
 */
function fcpf_archive_base_url( ?int $term_id = null ): string {
	if ( null === $term_id ) {
		$term_id = is_tax( 'product_cat' ) ? (int) get_queried_object_id() : 0;
	}
	if ( $term_id > 0 ) {
		$link = get_term_link( $term_id, 'product_cat' );
		if ( is_string( $link ) && '' !== $link ) {
			return trailingslashit( $link );
		}
	}
	return trailingslashit( get_post_type_archive_link( 'product' ) ?: home_url( '/shop/' ) );
}

function fcpf_is_enabled(): bool {
	static $cache = null;
	if ( null === $cache ) {
		$cache = (bool) get_option( 'fcpf_enabled', 1 );
	}
	return $cache;
}

/** @return array<int,string> Keys of enabled axes, in order. */
function fcpf_visible_sections(): array {
	$keys = [];
	foreach ( fcpf_axes_list() as $a ) {
		if ( $a['enabled'] ) {
			$keys[] = $a['key'];
		}
	}
	return $keys;
}

/**
 * Coerce a $_GET filter param into a clean array of slugs.
 * Accepts array OR comma-separated string.
 *
 * @return string[]
 */
function fcpf_normalize_param_values( $raw ) {
	if ( is_array( $raw ) ) {
		$vals = $raw;
	} else {
		$vals = explode( ',', (string) $raw );
	}
	$vals = array_map(
		static fn( $v ) => sanitize_text_field( wp_unslash( $v ) ),
		$vals
	);
	return array_values( array_unique( array_filter( $vals, 'strlen' ) ) );
}

/**
 * Min + max price across published products (rounded outward to integers).
 *
 * @return array{min:int,max:int}
 */
function fcpf_price_bounds() {
	static $cache = null;
	if ( null !== $cache ) {
		return $cache;
	}
	// The aggregate reads every product's price; filtered archive URLs mostly
	// miss the page cache, so it is kept for an hour.
	$kept = get_transient( 'fcpf_price_bounds' );
	if ( is_array( $kept ) && isset( $kept['min'], $kept['max'] ) ) {
		$cache = $kept;
		return $cache;
	}
	global $wpdb;
	$row = null;
	if ( \FflCore\Plugin::on( 'map' ) && class_exists( '\FflCore\Catalog\MapPriceQuery' ) ) {
		// A price hidden for MAP counts at its advertised price.
		$range = \FflCore\Catalog\MapPriceQuery::range( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish'" );
		$row   = $range ? [ 'min_p' => $range['min_price'], 'max_p' => $range['max_price'] ] : null;
	}
	$row = $row ?? $wpdb->get_row(
		"SELECT MIN(CAST(pm.meta_value AS DECIMAL(12,2))) AS min_p,
				MAX(CAST(pm.meta_value AS DECIMAL(12,2))) AS max_p
		   FROM {$wpdb->postmeta} pm
	 INNER JOIN {$wpdb->posts}    p  ON p.ID = pm.post_id
		  WHERE pm.meta_key = '_price'
			AND pm.meta_value <> ''
			AND p.post_type   = 'product'
			AND p.post_status = 'publish'",
		ARRAY_A
	);
	$cache = [
		'min' => isset( $row['min_p'] ) ? (int) floor( (float) $row['min_p'] ) : 0,
		'max' => isset( $row['max_p'] ) ? (int) ceil(  (float) $row['max_p'] ) : 0,
	];
	set_transient( 'fcpf_price_bounds', $cache, HOUR_IN_SECONDS );
	return $cache;
}

/** A price may have changed: the kept bounds are read again on the next filtered page. */
function fcpf_forget_price_bounds() {
	delete_transient( 'fcpf_price_bounds' );
}
foreach ( array( 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_update_product_variation', 'woocommerce_delete_product', 'woocommerce_trash_product' ) as $fcpf_hook ) {
	add_action( $fcpf_hook, 'fcpf_forget_price_bounds', 10, 0 );
}
unset( $fcpf_hook );

/**
 * Active-filter chips for the toolbar. Each chip carries a remove URL that
 * drops just that one value (other filters preserved).
 *
 * @return array<int, array{label:string, remove_url:string}>
 */
function fcpf_active_chips() {
	$chips = [];
	$base  = fcpf_archive_base_url();
	$qs    = $_GET;

	foreach ( fcpf_axes() as $param => $axis ) {
		if ( null === $axis['taxonomy'] ) {
			continue;
		}
		foreach ( fcpf_normalize_param_values( $qs[ $param ] ?? '' ) as $slug ) {
			$term = get_term_by( 'slug', $slug, $axis['taxonomy'] );
			if ( ! $term ) {
				continue;
			}
			$chips[] = [
				'label'      => $axis['label'] . ' · ' . $term->name,
				'remove_url' => fcpf_remove_value_url( $base, $qs, $param, $slug ),
			];
		}
	}

	if ( fcpf_instock_requested() && fcpf_instock_axis_available() ) {
		$axes    = fcpf_axes();
		$chips[] = [
			'label'      => $axes[ FCPF_AXIS_IN_STOCK ]['label'] . ' · ' . __( 'In Stock', 'opengunstore' ),
			// Off is an explicit 0: without the param the filter is on by default.
			'remove_url' => add_query_arg( FCPF_AXIS_IN_STOCK, '0', fcpf_remove_value_url( $base, $qs, FCPF_AXIS_IN_STOCK, '1' ) ),
		];
	}

	if ( isset( $qs['min_price'] ) || isset( $qs['max_price'] ) ) {
		$min = isset( $qs['min_price'] ) ? (int) $qs['min_price'] : null;
		$max = isset( $qs['max_price'] ) ? (int) $qs['max_price'] : null;
		if ( null !== $min && null !== $max ) {
			$label = sprintf( 'Price · $%s–$%s', number_format( $min ), number_format( $max ) );
		} elseif ( null !== $min ) {
			$label = sprintf( 'Price · $%s+', number_format( $min ) );
		} else {
			$label = sprintf( 'Price · up to $%s', number_format( $max ) );
		}
		$new = $qs;
		unset( $new['min_price'], $new['max_price'] );
		$chips[] = [
			'label'      => $label,
			'remove_url' => $new ? add_query_arg( $new, $base ) : $base,
		];
	}

	return $chips;
}

/**
 * Build the seed axis list from the defaults, applying a legacy
 * `fcpf_visible_sections` value (array of keys) to each entry's enabled flag.
 * Pure.
 *
 * @param array $defaults       Output of fcpf_default_axes().
 * @param mixed $legacy_visible array<int,string> of visible keys, or null.
 * @return array<int, array{key:string, taxonomy:?string, label:string, enabled:bool}>
 */
function fcpf_build_seed_axes( array $defaults, $legacy_visible ): array {
	$has_legacy = is_array( $legacy_visible );
	$list       = [];
	foreach ( $defaults as $entry ) {
		$enabled = $has_legacy
			? in_array( $entry['key'], $legacy_visible, true )
			: ! empty( $entry['enabled'] );
		$list[]  = [
			'key'      => (string) $entry['key'],
			'taxonomy' => $entry['taxonomy'] ?? null,
			'label'    => (string) ( $entry['label'] ?? $entry['key'] ),
			'enabled'  => (bool) $enabled,
		];
	}
	return $list;
}

/**
 * One-time seed of the `fcpf_axes` option. No-op once a non-empty list exists.
 * Carries forward the retired `fcpf_visible_sections` option.
 */
function fcpf_seed_axes(): void {
	$existing = get_option( 'fcpf_axes', null );
	if ( is_array( $existing ) && $existing ) {
		return;
	}
	$legacy = get_option( 'fcpf_visible_sections', null );
	update_option( 'fcpf_axes', fcpf_build_seed_axes( fcpf_default_axes(), $legacy ), false );
}

/**
 * Build a URL with one value removed from a multi-value filter param. The
 * original input shape (array vs comma string) is preserved on output.
 */
function fcpf_remove_value_url( $base, array $qs, $param, $value ) {
	$new = $qs;
	if ( ! isset( $new[ $param ] ) ) {
		return $new ? add_query_arg( $new, $base ) : $base;
	}
	$current = fcpf_normalize_param_values( $new[ $param ] );
	$kept    = array_values( array_diff( $current, [ $value ] ) );
	if ( $kept ) {
		$new[ $param ] = is_array( $qs[ $param ] ) ? $kept : implode( ',', $kept );
	} else {
		unset( $new[ $param ] );
	}
	return $new ? add_query_arg( $new, $base ) : $base;
}

/**
 * Derive a unique, URL-safe filter param key for a newly added axis. Pure.
 *
 * @param string   $taxonomy      Source taxonomy slug, or the 'price' sentinel.
 * @param string[] $existing_keys Keys already in use (collisions get -2, -3, …).
 */
function fcpf_derive_axis_key( string $taxonomy, array $existing_keys ): string {
	if ( 'price' === $taxonomy ) {
		$base = 'price';
	} elseif ( 'in_stock' === $taxonomy ) {
		$base = FCPF_AXIS_IN_STOCK;
	} elseif ( 'product_cat' === $taxonomy ) {
		$base = 'filter_cat';
	} elseif ( 'product_brand' === $taxonomy ) {
		$base = 'filter_brand';
	} elseif ( 'pa_condition' === $taxonomy ) {
		$base = 'filter_nra-grade';
	} elseif ( 0 === strpos( $taxonomy, 'pa_' ) ) {
		$base = 'filter_' . substr( $taxonomy, 3 );
	} else {
		$base = 'filter_' . $taxonomy;
	}
	$base = strtolower( (string) preg_replace( '/[^a-z0-9_\-]+/i', '-', $base ) );
	$base = trim( $base, '-' );
	if ( '' === $base ) {
		$base = 'filter';
	}
	$key = $base;
	$n   = 2;
	while ( in_array( $key, $existing_keys, true ) ) {
		$key = $base . '-' . $n;
		++$n;
	}
	return $key;
}

/**
 * Rebuild the ordered axis list from posted admin rows. Pure.
 *
 * @param array    $rows       Posted rows (key/taxonomy/label/enabled/position/delete).
 * @param callable $tax_exists fn(string $taxonomy): bool
 * @return array<int, array{key:string, taxonomy:?string, label:string, enabled:bool}>
 */
function fcpf_sanitize_axes_rows( array $rows, callable $tax_exists ): array {
	$kept = [];
	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) || ! empty( $row['delete'] ) ) {
			continue;
		}
		$row['__pos'] = isset( $row['position'] ) ? (int) $row['position'] : PHP_INT_MAX;
		$kept[]       = $row;
	}
	usort( $kept, static fn( $a, $b ) => $a['__pos'] <=> $b['__pos'] );

	$out  = [];
	$keys = [];
	foreach ( $kept as $row ) {
		$raw_key  = isset( $row['key'] ) ? (string) $row['key'] : '';
		$is_new   = ( '' === $raw_key || '__new' === $raw_key );
		$taxonomy = isset( $row['taxonomy'] ) ? (string) $row['taxonomy'] : '';
		$is_price = ( 'price' === $taxonomy ) || ( 'price' === $raw_key );
		$is_stock = ( 'in_stock' === $taxonomy ) || ( FCPF_AXIS_IN_STOCK === $raw_key );

		if ( $is_new ) {
			if ( $is_price ) {
				$key = 'price';
				$tax = null;
			} elseif ( $is_stock ) {
				$key = FCPF_AXIS_IN_STOCK;
				$tax = null;
			} elseif ( '' !== $taxonomy && $tax_exists( $taxonomy ) ) {
				$key = fcpf_derive_axis_key( $taxonomy, array_keys( $keys ) );
				$tax = $taxonomy;
			} else {
				continue; // empty / invalid add row.
			}
		} else {
			$key = $raw_key;
			// price / in-stock rows post their sentinel as the taxonomy field;
			// both are non-taxonomy axes and must round-trip back to null or
			// fcpf_normalize_axes() would drop them as missing taxonomies.
			$tax = ( 'price' === $key || FCPF_AXIS_IN_STOCK === $key )
				? null
				: ( '' !== $taxonomy ? $taxonomy : null );
		}

		if ( isset( $keys[ $key ] ) ) {
			continue; // de-dupe.
		}
		$label = isset( $row['label'] ) ? trim( (string) $row['label'] ) : '';
		if ( '' === $label ) {
			$label = $key;
		}
		$out[]        = [
			'key'      => $key,
			'taxonomy' => $tax,
			'label'    => $label,
			'enabled'  => ! empty( $row['enabled'] ),
		];
		$keys[ $key ] = true;
	}
	return $out;
}

/**
 * Sources offered in the admin "Add filter" control: registered product
 * taxonomies not already present, plus a synthetic Price option when absent.
 *
 * @param string[] $present_keys Keys already in the list.
 * @return array<string,string> taxonomy-slug (or 'price') => human label
 */
function fcpf_available_axis_sources( array $present_keys ): array {
	$present = array_fill_keys( $present_keys, true );
	$slugs   = [ 'product_cat', 'product_brand' ];
	if ( function_exists( 'wc_get_attribute_taxonomy_names' ) ) {
		$slugs = array_merge( $slugs, wc_get_attribute_taxonomy_names() );
	}
	$out = [];
	foreach ( array_unique( $slugs ) as $slug ) {
		if ( ! taxonomy_exists( $slug ) ) {
			continue;
		}
		if ( isset( $present[ fcpf_derive_axis_key( $slug, [] ) ] ) ) {
			continue; // already present under its canonical key.
		}
		$tax           = get_taxonomy( $slug );
		$out[ $slug ]  = ( $tax && ! empty( $tax->labels->singular_name ) )
			? $tax->labels->singular_name
			: $slug;
	}
	if ( ! isset( $present['price'] ) ) {
		$out['price'] = __( 'Price', 'opengunstore' );
	}
	if ( ! isset( $present[ FCPF_AXIS_IN_STOCK ] ) ) {
		$out['in_stock'] = __( 'In Stock', 'opengunstore' );
	}
	return $out;
}
