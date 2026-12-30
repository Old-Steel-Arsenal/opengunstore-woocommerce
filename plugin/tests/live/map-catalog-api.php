<?php
/**
 * Live check: MAP prices in WooCommerce's AI shopping catalog (/wc/ucp/v1) and
 * the Store API's product routes (/wc/store/v1/products) on a
 * real WordPress + WooCommerce 11.4 or later, with the map module and UCP on.
 *
 * Not part of the PHPUnit suite. Run on a throwaway local site:
 *
 *   wp eval-file map-catalog-api.php
 *
 * Creates products, checks, then deletes them. Prints one line per check and
 * exits non-zero on any failure.
 */

use FflCore\Catalog\MapPrice;

$failures = 0;
$check    = static function ( string $label, bool $ok, string $detail = '' ) use ( &$failures ) {
	$failures += $ok ? 0 : 1;
	WP_CLI::line( ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $detail ? '' : "  [$detail]" ) );
};
$call     = static function ( string $path, array $body, string $base = '/wc/ucp/v1' ) {
	wp_set_current_user( 0 );
	$request = new WP_REST_Request( 'POST', $base . $path );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_header( 'Idempotency-Key', wp_generate_uuid4() );
	$request->set_body( wp_json_encode( $body ) );
	return json_decode( wp_json_encode( rest_do_request( $request )->get_data() ), true );
};

global $wpdb;
$made = array();
$term = wp_insert_term( 'UCP check ' . wp_generate_password( 6, false ), 'product_cat' );
$cat  = (int) $term['term_id'];
$make = static function ( WC_Product $p, string $name, string $regular, string $sale, string $map, string $mode ) use ( &$made, $cat ): int {
	$p->set_name( $name );
	$p->set_status( 'publish' );
	if ( ! $p instanceof WC_Product_Variation ) {
		$p->set_category_ids( array( $cat ) );
	}
	if ( '' !== $regular ) {
		$p->set_regular_price( $regular );
		$p->set_sale_price( $sale );
	}
	if ( '' !== $map ) {
		$p->update_meta_data( MapPrice::META_PRICE, $map );
	}
	if ( '' !== $mode ) {
		$p->update_meta_data( MapPrice::META_MODE, $mode );
	}
	$made[] = $p->save();
	return end( $made );
};

// name => [ id, real price, advertised price ], in cents.
$simple = array();
foreach (
	array(
		'minimum'      => array( '449.99', '', '499.99', MapPrice::MODE_MINIMUM, 44999, 49999 ),
		'floor'        => array( '448.99', '', '498.99', 'Floor', 44899, 49899 ),
		'cart'         => array( '447.99', '', '497.99', MapPrice::MODE_CART, 44799, 49799 ),
		'email'        => array( '446.99', '', '496.99', MapPrice::MODE_EMAIL, 44699, 49699 ),
		'call'         => array( '445.99', '', '495.99', MapPrice::MODE_CALL, 44599, 49599 ),
		'always-map'   => array( '444.99', '', '494.99', MapPrice::MODE_ALWAYS, 44499, 49499 ),
		'always-above' => array( '520.00', '', '493.99', MapPrice::MODE_ALWAYS, 52000, 52000 ),
		'on-sale'      => array( '599.99', '443.99', '492.99', '', 44399, 49299 ),
		'ignore'       => array( '442.99', '', '491.99', MapPrice::MODE_IGNORE, 44299, 44299 ),
		'at-map'       => array( '490.99', '', '490.99', '', 49099, 49099 ),
		'no-map'       => array( '441.99', '', '', '', 44199, 44199 ),
	) as $name => list( $regular, $sale, $map, $mode, $real, $shown )
) {
	$simple[ $name ] = array( $make( new WC_Product_Simple(), "ucpcheck $name", $regular, $sale, $map, $mode ), $real, $shown );
}

$attribute = new WC_Product_Attribute();
$attribute->set_name( 'Size' );
$attribute->set_options( array( 'A', 'B', 'C' ) );
$attribute->set_visible( true );
$attribute->set_variation( true );
$variable = new WC_Product_Variable();
$variable->set_attributes( array( $attribute ) );
$parent = $make( $variable, 'ucpcheck variable', '', '', '700.00', MapPrice::MODE_CART );
$child  = static function ( string $size, string $price, string $map, string $mode ) use ( $make, $parent ): int {
	$v = new WC_Product_Variation();
	$v->set_parent_id( $parent );
	$v->set_attributes( array( 'size' => $size ) );
	return $make( $v, "ucpcheck $size", $price, '', $map, $mode );
};
$var    = array(
	'inherits' => array( $child( 'A', '610.10', '', '' ), 61010, 70000 ),
	'own-map'  => array( $child( 'B', '611.11', '800.00', '' ), 61111, 80000 ),
	'visible'  => array( $child( 'C', '612.12', '', MapPrice::MODE_IGNORE ), 61212, 61212 ),
);
WC_Product_Variable::sync( $parent );

$grouped = new WC_Product_Grouped();
$grouped->set_children( array( $simple['cart'][0], $simple['no-map'][0] ) );
$grouped_id = $make( $grouped, 'ucpcheck grouped', '', '', '', '' );

$ids   = static fn( array $response ): array => array_map( 'intval', array_column( $response['products'] ?? array(), 'id' ) );
$leaks = static function ( array $response, int $amount ): bool {
	return 1 === preg_match( '/"amount":' . $amount . '\b/', (string) wp_json_encode( $response ) );
};
$price = static fn( int $min, int $max ): array => array( 'price' => array( 'min' => $min, 'max' => $max ), 'categories' => array( (string) $cat ) );

// ── what each route shows ───────────────────────────────────────────────
$search = $call( '/catalog/search', array( 'query' => 'ucpcheck', 'pagination' => array( 'limit' => 100 ) ) );
$check( 'search finds every product', count( $simple ) + 2 === count( $ids( $search ) ), (string) count( $ids( $search ) ) );
$by_id = array_column( $search['products'], null, 'id' );
foreach ( $simple as $name => list( $id, $real, $shown ) ) {
	$detail = $call( '/catalog/product', array( 'id' => (string) $id ) );
	$lookup = $call( '/catalog/lookup', array( 'ids' => array( (string) $id ) ) );
	$found  = $by_id[ $id ] ?? array();
	$want   = array( $shown, $shown, $shown );
	foreach ( array( 'search' => $found, 'product' => $detail['product'] ?? array(), 'lookup' => $lookup['products'][0] ?? array() ) as $route => $p ) {
		$got = array( $p['price_range']['min']['amount'] ?? null, $p['price_range']['max']['amount'] ?? null, $p['variants'][0]['price']['amount'] ?? null );
		$check( "$route $name shows $shown", $want === $got, wp_json_encode( $got ) );
	}
	if ( $real !== $shown ) {
		$check( "$name: no list price, no real price", ! isset( $found['list_price_range'], $found['variants'][0]['list_price'] ) && ! $leaks( $detail, $real ) && ! $leaks( $lookup, $real ) && ! $leaks( $search, $real ) );
	}
}
foreach ( array( 'product' => array( 'id' => (string) $parent ), 'lookup' => array( 'ids' => array( (string) $parent ) ) ) as $route => $body ) {
	$response = $call( "/catalog/$route", $body );
	$p        = $response['product'] ?? $response['products'][0] ?? array();
	$check( "$route variable range 61212 to 80000", array( 61212, 80000 ) === array( $p['price_range']['min']['amount'] ?? 0, $p['price_range']['max']['amount'] ?? 0 ), wp_json_encode( $p['price_range'] ?? null ) );
	$got = array_column( array_map( static fn( $v ) => array( (int) $v['id'], $v['price']['amount'] ), $p['variants'] ?? array() ), 1, 0 );
	foreach ( $var as $name => list( $id, $real, $shown ) ) {
		$check( "$route variation $name shows $shown", ( $got[ $id ] ?? 0 ) === $shown, wp_json_encode( $got ) );
	}
	$check( "$route variable does not leak", ! $leaks( $response, 61010 ) && ! $leaks( $response, 61111 ) );
}
$check( 'grouped shows the advertised range', ! $leaks( array( $by_id[ $grouped_id ] ?? array() ), 44799 ) );

// ── the price filter ────────────────────────────────────────────────────
foreach ( $simple as $name => list( $id, $real, $shown ) ) {
	$check( "filter at the shown price finds $name", in_array( $id, $ids( $call( '/catalog/search', array( 'filters' => $price( $shown, $shown ) ) ) ), true ) );
	if ( $real !== $shown ) {
		$check( "filter at the real price misses $name", ! in_array( $id, $ids( $call( '/catalog/search', array( 'filters' => $price( $real, $real ) ) ) ), true ) );
		$check( "filter up to 1 cent under the shown price misses $name", ! in_array( $id, $ids( $call( '/catalog/search', array( 'filters' => $price( 1, $shown - 1 ) ) ) ), true ) );
		$check( "product filter at the real price misses $name", ! isset( $call( '/catalog/product', array( 'id' => (string) $id, 'filters' => $price( $real, $real ) ) )['product'] ) );
		$check( "product filter at the shown price finds $name", isset( $call( '/catalog/product', array( 'id' => (string) $id, 'filters' => $price( $shown, $shown ) ) )['product'] ) );
	}
}
$has_parent = static fn( int $min, int $max ): bool => in_array( $parent, $ids( $call( '/catalog/search', array( 'filters' => $price( $min, $max ) ) ) ), true );
$check( 'filter under the variable range misses it', ! $has_parent( 60000, 61211 ) );
$check( 'filter inside the variable range finds it', $has_parent( 61212, 61212 ) && $has_parent( 75000, 90000 ) );
$check( 'filter above the variable range misses it', ! $has_parent( 80001, 90000 ) );
$check( 'product filter on real variation prices finds none', ! isset( $call( '/catalog/product', array( 'id' => (string) $parent, 'filters' => $price( 61010, 61111 ) ) )['product'] ) );
$in_range = $call( '/catalog/product', array( 'id' => (string) $parent, 'filters' => $price( 70000, 70000 ) ) );
$check( 'product filter at a shown variation price finds that one', array( (string) $var['inherits'][0] ) === array_column( $in_range['product']['variants'] ?? array(), 'id' ), wp_json_encode( $in_range ) );
$has_id = static fn( int $id, int $min, int $max ): bool => in_array( $id, $ids( $call( '/catalog/search', array( 'filters' => $price( $min, $max ), 'pagination' => array( 'limit' => 100 ) ) ) ), true );
$check( 'filter inside the grouped range (44199 to 49799) finds it', $has_id( $grouped_id, 40000, 50000 ) && $has_id( $grouped_id, 49799, 49799 ) );
$check( 'filter outside the grouped range misses it', ! $has_id( $grouped_id, 1, 44198 ) && ! $has_id( $grouped_id, 49800, 60000 ) );

// A variation the shop does not show, or with no price, must not match for its parent.
$oos = $child( 'A', '300.00', '310.00', '' );
$v   = wc_get_product( $oos );
$v->set_stock_status( 'outofstock' );
$v->save();
$child( 'B', '', '305.00', '' );
$hide_before = get_option( 'woocommerce_hide_out_of_stock_items' );
update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
$check( 'a variation out of stock and hidden, or without a price, does not match', ! $has_id( $parent, 1, 35000 ) );
update_option( 'woocommerce_hide_out_of_stock_items', 'no' );
$check( 'an out-of-stock variation the shop shows matches at its shown price', $has_id( $parent, 31000, 31000 ) && ! $has_id( $parent, 30000, 30000 ) );
update_option( 'woocommerce_hide_out_of_stock_items', $hide_before );
wc_get_product( $oos )->delete( true );
wc_get_product( end( $made ) )->delete( true );
$made = array_slice( $made, 0, -2 );
WC_Product_Variable::sync( $parent );

// A MAP on a variation only: once that variation is hidden, the parent's row must not answer for it.
$lone_variable = new WC_Product_Variable();
$lone_variable->set_attributes( array( $attribute ) );
$lone    = $make( $lone_variable, 'ucpcheck lone', '', '', '', '' );
$lone_of = static function ( string $size, string $price, string $map ) use ( $make, $lone ): WC_Product {
	$v = new WC_Product_Variation();
	$v->set_parent_id( $lone );
	$v->set_attributes( array( 'size' => $size ) );
	return wc_get_product( $make( $v, "ucpcheck lone $size", $price, '', $map, '' ) );
};
$gone    = $lone_of( 'A', '300.00', '310.00' );
$lone_of( 'B', '', '' );
WC_Product_Variable::sync( $lone );
$gone->set_stock_status( 'outofstock' );
$gone->save();
update_post_meta( $lone, '_stock_status', 'instock' );
$wpdb->update( $wpdb->wc_product_meta_lookup, array( 'min_price' => 300, 'max_price' => 300, 'stock_status' => 'instock' ), array( 'product_id' => $lone ) );
wp_remove_object_terms( $lone, 'outofstock', 'product_visibility' );
update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
$check( "a hidden variation's real price is not matched through its parent", ! $has_id( $lone, 30000, 30000 ) && $call( '/catalog/search', array( 'filters' => $price( 30000, 30000 ) ) )['pagination'] === array( 'has_next_page' => false ) );
update_option( 'woocommerce_hide_out_of_stock_items', $hide_before );

// A shop that shows prices with a tax they are stored without.
$zero       = $make( new WC_Product_Simple(), 'ucpcheck zero MAP', '441.99', '', '0', '' );
$tax_before = array( get_option( 'woocommerce_calc_taxes' ), get_option( 'woocommerce_tax_display_shop' ), get_option( 'woocommerce_default_customer_address' ) );
$rate       = WC_Tax::_insert_tax_rate( array( 'tax_rate' => '10.0000', 'tax_rate_name' => 'T', 'tax_rate_country' => '', 'tax_rate_state' => '', 'tax_rate_priority' => 1, 'tax_rate_compound' => 0, 'tax_rate_shipping' => 0, 'tax_rate_order' => 1, 'tax_rate_class' => '' ) );
update_option( 'woocommerce_calc_taxes', 'yes' );
update_option( 'woocommerce_tax_display_shop', 'incl' );
update_option( 'woocommerce_default_customer_address', 'base' );
$check( 'with tax shown, a product without a MAP is found at its shown price', $has_id( $simple['no-map'][0], 48600, 48700 ) && ! $has_id( $simple['no-map'][0], 44199, 44199 ) );
$check( 'with tax shown, so is one whose MAP is 0', $has_id( $zero, 48600, 48700 ) && ! $has_id( $zero, 44199, 44199 ) );
$taxed = $call( '/catalog/product', array( 'id' => (string) $simple['cart'][0] ) );
$check( 'with tax shown, a hidden product is found at its shown price', $has_id( $simple['cart'][0], 54778, 54780 ) && ! $has_id( $simple['cart'][0], 49799, 49799 ) && ! $has_id( $simple['cart'][0], 49278, 49280 ) );
$check( 'with tax shown, a hidden price is the MAP plus tax', 54779 === ( $taxed['product']['variants'][0]['price']['amount'] ?? 0 ), wp_json_encode( $taxed['product']['price_range'] ?? null ) );
WC_Tax::_delete_tax_rate( $rate );
update_option( 'woocommerce_calc_taxes', $tax_before[0] );
update_option( 'woocommerce_tax_display_shop', $tax_before[1] );
update_option( 'woocommerce_default_customer_address', $tax_before[2] );

// ── the Store API ───────────────────────────────────────────────────────
$get   = static function ( string $path, array $query ) {
	wp_set_current_user( 0 );
	$request = new WP_REST_Request( 'GET', '/wc/store/v1' . $path );
	$request->set_query_params( $query );
	return json_decode( wp_json_encode( rest_do_request( $request )->get_data() ), true );
};
$store = static fn( int $id, int $min, int $max, array $more = array() ): bool => in_array( $id, array_map( 'intval', array_column( $get( '/products', array( 'include' => array( $id ), 'min_price' => (string) $min, 'max_price' => (string) $max ) + $more ), 'id' ) ), true );
$range = static function ( array $include, array $more = array() ) use ( $get ): array {
	$r = $get( '/products/collection-data', array( 'include' => $include, 'calculate_price_range' => true ) + $more )['price_range'] ?? array();
	return array( (int) ( $r['min_price'] ?? -1 ), (int) ( $r['max_price'] ?? -1 ) );
};
foreach ( $simple as $name => list( $id, $real, $shown ) ) {
	$check( "store filter at the shown price finds $name", $store( $id, $shown, $shown ) );
	$check( "store price range of $name is the shown price", array( $shown, $shown ) === $range( array( $id ) ), wp_json_encode( $range( array( $id ) ) ) );
	if ( $real !== $shown ) {
		$check( "store filter at the real price misses $name", ! $store( $id, $real, $real ) );
		$check( "store route in capitals hides $name", (string) $shown === $get( "/Products/$id", array() )['prices']['price'] && (string) $shown === ( $get( '/PRODUCTS', array( 'include' => array( $id ) ) )[0]['prices']['price'] ?? '' ) );
		$check( "store routes in capitals filter and range on the shown price of $name", array() === $get( '/PRODUCTS', array( 'include' => array( $id ), 'min_price' => (string) $real, 'max_price' => (string) $real ) ) && (string) $shown === ( $get( '/products/Collection-Data', array( 'include' => array( $id ), 'calculate_price_range' => true ) )['price_range']['min_price'] ?? '' ) );
	}
}
foreach ( $var as $name => list( $id, $real, $shown ) ) {
	$as_variation = array( 'type' => 'variation' );
	$check( "store filter at the shown price finds variation $name", $store( $id, $shown, $shown, $as_variation ) );
	$check( "store filter at the real price misses variation $name", $real === $shown || ! $store( $id, $real, $real, $as_variation ) );
	$check( "store price range of variation $name", array( $shown, $shown ) === $range( array( $id ), $as_variation ), wp_json_encode( $range( array( $id ), $as_variation ) ) );
}
$check( 'store filter under the variable range misses it, inside finds it', ! $store( $parent, 60000, 61211 ) && $store( $parent, 61212, 61212 ) );
$check( 'store price range of the variable product', array( 61212, 80000 ) === $range( array( $parent ) ), wp_json_encode( $range( array( $parent ) ) ) );
$check( 'store price range over several, whatever its own filter', array( 44199, 80000 ) === $range( array( $simple['no-map'][0], $simple['cart'][0], $parent ), array( 'min_price' => '50000' ) ) );
$check( 'store price range of a grouped product', array( 44199, 49799 ) === $range( array( $grouped_id ) ), wp_json_encode( $range( array( $grouped_id ) ) ) );
$check( 'store price range keeps its currency', 'USD' === $get( '/products/collection-data', array( 'include' => array( $parent ), 'calculate_price_range' => true ) )['price_range']['currency_code'] );
$count = static fn( int $id, int $at ): int => array_sum( array_map( 'intval', array_column( $get( '/products/collection-data', array( 'include' => array( $id ), 'min_price' => (string) $at, 'max_price' => (string) $at, 'calculate_stock_status_counts' => true ) )['stock_status_counts'], 'count' ) ) );
$check( 'store counts filter on the shown price', 0 === $count( $simple['cart'][0], 44799 ) && 1 === $count( $simple['cart'][0], 49799 ) );
$sold = new WC_Product_Grouped();
$sold->set_children( array( $simple['cart'][0] ) );
$lone_group = $make( $sold, 'ucpcheck grouped, one child', '', '', '', '' );
$check( 'store counts and filter do the same for a grouped product', array( 0, 1 ) === array( $count( $lone_group, 44799 ), $count( $lone_group, 49799 ) ) && ! $store( $lone_group, 44799, 44799 ) && $store( $lone_group, 49799, 49799 ), $count( $lone_group, 44799 ) . ' ' . $count( $lone_group, 49799 ) );
$junk = $get( '/products', array( 'include' => array( $simple['cart'][0] ), 'min_price' => '44799x', 'max_price' => '44799x' ) );
$check( 'a bound with a letter does not reach the real price', ! in_array( $simple['cart'][0], array_column( $junk, 'id' ), true ), wp_json_encode( $junk ) );

// A request for sold-out products still finds them in a shop that hides them.
$gone_ids = array( 'no MAP' => $make( new WC_Product_Simple(), 'ucpcheck gone', '333.00', '', '', '' ), 'MAP' => $make( new WC_Product_Simple(), 'ucpcheck gone map', '334.00', '', '335.00', '' ) );
foreach ( $gone_ids as $id ) {
	$p = wc_get_product( $id );
	$p->set_stock_status( 'outofstock' );
	$p->save();
}
$hide_stock = get_option( 'woocommerce_hide_out_of_stock_items' );
update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
$sold_out = array( 'stock_status' => array( 'outofstock' ) );
$check( 'store filter finds sold-out products when asked for them', $store( $gone_ids['no MAP'], 33300, 33300, $sold_out ) && $store( $gone_ids['MAP'], 33500, 33500, $sold_out ) && ! $store( $gone_ids['MAP'], 33400, 33400, $sold_out ) );
$check( 'and not otherwise', ! $store( $gone_ids['no MAP'], 33300, 33300 ) && ! $store( $gone_ids['MAP'], 33500, 33500 ) );
update_option( 'woocommerce_hide_out_of_stock_items', $hide_stock );

// ── the shop's own price filter, sorting and sliders ────────────────────
$shop = static function ( array $query, array $get = array() ) use ( $cat ): array {
	$_GET = $get;
	add_filter( 'woocommerce_enable_post_clause_filtering', '__return_true' );
	add_filter( 'posts_clauses', array( WC()->query, 'price_filter_post_clauses' ), 10, 2 );
	$found = ( new WP_Query( $query + array( 'post_type' => 'product', 'fields' => 'ids', 'posts_per_page' => -1, 'tax_query' => array( array( 'taxonomy' => 'product_cat', 'terms' => $cat ) ) ) ) )->posts;
	remove_filter( 'posts_clauses', array( WC()->query, 'price_filter_post_clauses' ), 10 );
	remove_filter( 'woocommerce_enable_post_clause_filtering', '__return_true' );
	WC()->query->remove_ordering_args();
	$_GET = array();
	return array_map( 'intval', $found );
};
$at   = static fn( int $cents ): array => array( 'min_price' => $cents / 100, 'max_price' => $cents / 100 );
foreach ( $simple as $name => list( $id, $real, $shown ) ) {
	$check( "shop filter at the shown price finds $name", in_array( $id, $shop( array(), $at( $shown ) ), true ) );
	$check( "shop filter at the real price misses $name", $real === $shown || ! in_array( $id, $shop( array(), $at( $real ) ), true ) );
}
$shown_of = array_column( $simple, 2, 0 ) + array( $parent => array( 61212, 80000 ), $grouped_id => array( 44199, 49799 ) );
$sorted   = static function ( array $ids, string $order ) use ( $shown_of ): bool {
	$prices = array();
	foreach ( $ids as $id ) {
		if ( isset( $shown_of[ $id ] ) ) {
			$prices[] = is_array( $shown_of[ $id ] ) ? $shown_of[ $id ][ 'ASC' === $order ? 0 : 1 ] : $shown_of[ $id ];
		}
	}
	$want = $prices;
	'ASC' === $order ? sort( $want ) : rsort( $want );
	return count( $shown_of ) === count( $prices ) && $want === $prices;
};
foreach ( array( 'ASC', 'DESC' ) as $order ) {
	$check( "shop sorts by the shown price, $order", $sorted( $shop( WC()->query->get_catalog_ordering_args( 'price', $order ) ), $order ) );
	$api = $get( '/products', array( 'category' => (string) $cat, 'per_page' => 100, 'orderby' => 'price', 'order' => strtolower( $order ) ) );
	$check( "store sorts by the shown price, $order", $sorted( array_map( 'intval', array_column( $api, 'id' ) ), $order ) );
}
$block = static function ( array $ids ): array {
	$data = wc_get_container()->get( \Automattic\WooCommerce\Internal\ProductFilters\FilterDataProvider::class )->with( wc_get_container()->get( \Automattic\WooCommerce\Internal\ProductFilters\QueryClauses::class ) );
	return array_map( static fn( $p ) => (int) round( 100 * (float) $p ), array_values( $data->get_filtered_price( array( 'post_type' => 'product', 'post__in' => $ids ) ) ) );
};
$check( 'price filter block: slider range is the shown price', array( 49799, 49799 ) === $block( array( $simple['cart'][0] ) ), wp_json_encode( $block( array( $simple['cart'][0] ) ) ) );
$check( 'price filter block: over a variable and a grouped product', array( 44199, 80000 ) === $block( array( $parent, $grouped_id ) ), wp_json_encode( $block( array( $parent, $grouped_id ) ) ) );
$widget = $wpdb->get_row( apply_filters( 'woocommerce_price_filter_sql', "SELECT min( min_price ) as min_price, MAX( max_price ) as max_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id IN ( SELECT ID FROM {$wpdb->posts} WHERE ID IN ( {$simple['cart'][0]} ) )", array(), array() ) );
$check( 'price filter widget: slider range is the shown price', 497.99 === (float) $widget->min_price && 497.99 === (float) $widget->max_price );
$dearest = $make( new WC_Product_Simple(), 'ucpcheck dearest', '900000.10', '', '900100.10', '' );
fcpf_forget_price_bounds();
$check( 'filter sidebar: slider range is the shown price', 900101 === fcpf_price_bounds()['max'], wp_json_encode( fcpf_price_bounds() ) );
fcpf_forget_price_bounds();
$unpriced = $make( new WC_Product_Simple(), 'ucpcheck unpriced', '', '', '', '' );
$check( 'a product without a price does not pull a range to 0', array( 44199, 49799 ) === $range( array( $unpriced, $simple['no-map'][0], $simple['cart'][0] ) ), wp_json_encode( $range( array( $unpriced, $simple['no-map'][0], $simple['cart'][0] ) ) ) );
$own_map = new WC_Product_Grouped();
$own_map->set_children( array( $simple['cart'][0], $simple['no-map'][0] ) );
$own_map = $make( $own_map, 'ucpcheck grouped with a MAP', '', '', '900.00', '' );
$check( "a grouped product's own MAP is not its price", array( 44199, 49799 ) === $range( array( $own_map ) ) && ! $store( $own_map, 80000, 90000 ), wp_json_encode( $range( array( $own_map ) ) ) );
$p = wc_get_product( $lone_group );
$p->set_stock_status( 'outofstock' );
$p->save();
update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
$check( 'a sold-out grouped product is not found at its real price', ! $store( $lone_group, 44799, 44799, $sold_out ) && $store( $lone_group, 49799, 49799, $sold_out ) );
update_option( 'woocommerce_hide_out_of_stock_items', $hide_stock );
$words = new WP_Query( array( 'post_type' => 'product', 'orderby' => 'date', 's' => 'wc_product_meta_lookup.min_price', 'fields' => 'ids' ) );
$check( 'a search for the column name is only a search', array() === $words->posts && '' === $wpdb->last_error, $wpdb->last_error );
$staff = new \FflCore\Catalog\MapPriceQuery( '__return_true' );
$as_is = array( 'where' => ' AND wc_product_meta_lookup.min_price > 1', 'orderby' => '', 'join' => '' );
$check( 'staff queries keep real prices', $as_is === $staff->filter_clauses( $as_is ) );

// ── what must not change ────────────────────────────────────────────────
$check( 'a route in capitals is masked too', ! $leaks( $call( '/CATALOG/product', array( 'id' => (string) $simple['cart'][0] ) ), 44799 ) );
$check( 'prices are real again after the request', '447.99' === wc_get_product( $simple['cart'][0] )->get_price() );
$real_range = wc_get_product( $parent )->get_variation_prices();
$check( 'variation prices are real again', 610.10 === (float) min( $real_range['price'] ), wp_json_encode( $real_range['price'] ) );
$cart = $call( '/carts', array( 'line_items' => array( array( 'item' => array( 'id' => (string) $simple['cart'][0] ), 'quantity' => 1 ) ) ) );
$check( 'the cart shows the real price', 44799 === ( $cart['line_items'][0]['item']['price'] ?? 0 ), substr( (string) wp_json_encode( $cart ), 0, 400 ) );

foreach ( array_reverse( $made ) as $id ) {
	wc_get_product( $id )->delete( true );
}
wp_delete_term( $cat, 'product_cat' );
WP_CLI::line( $failures ? "$failures FAILED" : 'ALL PASS' );
exit( $failures ? 1 : 0 );
