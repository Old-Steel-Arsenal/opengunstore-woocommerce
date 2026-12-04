<?php
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public, read-only catalogue filters and list views.
/**
 * Apply filter URL params to the main product archive query.
 *
 * Axes handled here (all use a single `filter_*` prefix and all map to
 * tax_query — caliber switched over once it became a real WC attribute):
 *
 *   ?filter_cat[]=…         → tax_query against product_cat
 *   ?filter_brand[]=…       → tax_query against product_brand
 *   ?filter_action[]=…      → tax_query against pa_action
 *   ?filter_era[]=…         → tax_query against pa_era
 *   ?filter_nra-grade[]=…   → tax_query against pa_condition
 *                              (param name preserved for bookmarked/crawled URL back-compat)
 *   ?filter_caliber[]=…     → tax_query against pa_caliber
 *   ?filter_instock=1       → tax_query excluding the `outofstock`
 *                              product_visibility term (WC's own stock flag)
 *
 * Price (?min_price / ?max_price) is handled natively by WC_Query.
 *
 * @package FFL_Core_Product_Filter
 */
defined( 'ABSPATH' ) || exit;

add_action( 'pre_get_posts', 'fcpf_apply_filters', 20 );
add_filter( 'woocommerce_default_catalog_orderby', 'fcpf_default_catalog_orderby' );

/**
 * Default catalog sort = Newest. With no ?orderby in the URL, WC_Query falls
 * back to the `woocommerce_default_catalog_orderby` option (menu_order) —
 * meaningless for a surplus catalog where every listing is unique, so newest
 * arrivals lead instead. An explicit ?orderby from the toolbar still wins:
 * WC reads $_GET before consulting this default. 'date' maps to date DESC
 * inside WC_Query::get_catalog_ordering_args().
 */
function fcpf_default_catalog_orderby( $default ) {
	return fcpf_is_enabled() ? 'date' : $default;
}

function fcpf_apply_filters( WP_Query $q ) {
	if ( ! fcpf_is_enabled() || is_admin() || ! $q->is_main_query() ) {
		return;
	}
	if ( ! ( $q->is_post_type_archive( 'product' )
		|| $q->is_tax( get_object_taxonomies( 'product' ) ) ) ) {
		return;
	}

	$tax_query = (array) $q->get( 'tax_query' );
	foreach ( fcpf_axes() as $param => $axis ) {
		if ( null === $axis['taxonomy'] ) {
			continue;
		}
		$slugs = fcpf_normalize_param_values( $_GET[ $param ] ?? '' );
		if ( ! $slugs ) {
			continue;
		}
		$tax_query[] = [
			'taxonomy' => $axis['taxonomy'],
			'field'    => 'slug',
			'terms'    => $slugs,
			'operator' => 'IN',
		];
	}
	// In Stock: reuse WooCommerce's own `outofstock` product_visibility term
	// rather than a _stock_status meta query — it is the indexed flag WC keeps
	// in sync (and the one its "hide out of stock items" setting uses).
	if ( fcpf_instock_requested() && fcpf_instock_axis_available() ) {
		$vis = function_exists( 'wc_get_product_visibility_term_ids' ) ? wc_get_product_visibility_term_ids() : [];
		if ( ! empty( $vis['outofstock'] ) ) {
			$tax_query[] = [
				'taxonomy' => 'product_visibility',
				'field'    => 'term_taxonomy_id',
				'terms'    => [ (int) $vis['outofstock'] ],
				'operator' => 'NOT IN',
			];
		}
	}

	if ( count( array_filter( $tax_query, 'is_array' ) ) > 1 ) {
		$tax_query['relation'] = 'AND';
	}
	if ( $tax_query ) {
		$q->set( 'tax_query', $tax_query );
	}

	// Sort: ?orderby=grade — finish % numeric sort. Direction defaults to
	// DESC (best first) but the URL's ?order= wins so the toolbar can offer
	// "Grade ↓" / "Grade ↑" toggle pair. Products missing _osa_finish_pct
	// meta are excluded — acceptable: every catalog item has it populated
	// by the Catalog Details metabox.
	if ( isset( $_GET['orderby'] ) && 'grade' === sanitize_key( $_GET['orderby'] ) ) {
		$q->set( 'orderby',  'meta_value_num' );
		$q->set( 'meta_key', '_osa_finish_pct' );
		$order = isset( $_GET['order'] ) ? strtoupper( sanitize_key( $_GET['order'] ) ) : 'DESC';
		$q->set( 'order', in_array( $order, [ 'ASC', 'DESC' ], true ) ? $order : 'DESC' );
	}
}
