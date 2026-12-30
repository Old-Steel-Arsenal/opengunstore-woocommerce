<?php
/**
 * MAP prices in WooCommerce's public catalog APIs: AI shopping (UCP, /wc/ucp/v1)
 * and the price filter and price range of the Store API (/wc/store/v1/products).
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * The UCP catalog routes answer anyone, build their own product shape and accept
 * a price filter, so rewriting their response is not enough: whether a product
 * matches a price range would still give its real price away. Instead, while such a
 * request runs, a hidden product's price getters return the price the storefront
 * advertises (MapPrice::state()), and the search query filters on that price too.
 *
 * Every /wc/ucp route is covered except carts and checkout sessions, which show
 * the real price in every mode, as the Store API cart does.
 *
 * The Store API's products are masked in the response (MapPrice). Its price filter
 * and the price range of products/collection-data are handled here.
 */
final class MapCatalogApi {

	/** Case-insensitive, as WordPress matches REST routes. */
	private const ROUTE = '#^/wc/ucp/(?!v\d+/(?:carts|checkout-sessions)(?:[/?]|$))#i';

	private const STORE_ROUTE = '#^/wc/store(?:/v\d+)?/products(?:/(collection-data))?(?:[/?]|$)#i';

	/** Query var holding the price bounds taken off a catalog search. */
	private const BOUNDS = 'ffl_core_map_bounds';

	/** Reading real prices to decide: the price filters must stand aside. */
	private bool $deciding = false;

	/** @var array<int,array{hidden:bool,mode:string,low:?int,high:?int}> */
	private array $states = array();

	/** @var array<int,array>|null Grouped products with a hidden child, id => state. */
	private ?array $grouped = null;

	public function register(): void {
		add_filter( 'rest_request_before_callbacks', array( $this, 'open' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'close' ), 10, 3 );
	}

	/**
	 * The filters that hold only while a covered request runs.
	 *
	 * @return array<int,array{0:string,1:string,2:int,3:int}> hook, method, priority, accepted args.
	 */
	private static function hooks( string $route ): array {
		$hooks = array(
			array( 'pre_get_posts', 'take_price_bounds', PHP_INT_MAX, 1 ),
			array( 'posts_clauses', 'filter_clauses', 20, 2 ),
		);
		if ( 1 === preg_match( self::STORE_ROUTE, $route ) ) {
			return $hooks;
		}
		if ( 1 !== preg_match( self::ROUTE, $route ) ) {
			return array();
		}
		$hooks[] = array( 'woocommerce_get_variation_prices_hash', 'filter_variation_prices_hash', 10, 1 );
		$hooks[] = array( 'woocommerce_variation_prices', 'filter_variation_prices', PHP_INT_MAX, 3 );
		foreach ( array( 'price', 'regular_price', 'sale_price' ) as $prop ) {
			$hooks[] = array( 'woocommerce_product_get_' . $prop, 'filter_price', PHP_INT_MAX, 2 );
			$hooks[] = array( 'woocommerce_product_variation_get_' . $prop, 'filter_price', PHP_INT_MAX, 2 );
		}
		return $hooks;
	}

	/**
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request WP_REST_Request.
	 * @return mixed
	 */
	public function open( $response, $handler = null, $request = null ) {
		$this->states  = array();
		$this->grouped = null;
		// Now, not when the filter needs them: collection-data builds its queries while
		// posts_pre_query empties every other one.
		if ( 1 === preg_match( self::STORE_ROUTE, self::route( $request ) ) && method_exists( $request, 'get_param' )
			&& ( $request->get_param( 'min_price' ) || $request->get_param( 'max_price' ) ) ) {
			$this->hidden_grouped();
		}
		foreach ( self::hooks( self::route( $request ) ) as list( $hook, $method, $priority, $args ) ) {
			add_filter( $hook, array( $this, $method ), $priority, $args );
		}
		return $response;
	}

	/**
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request WP_REST_Request.
	 * @return mixed
	 */
	public function close( $response, $handler = null, $request = null ) {
		foreach ( self::hooks( self::route( $request ) ) as list( $hook, $method, $priority ) ) {
			remove_filter( $hook, array( $this, $method ), $priority );
		}
		return \FflCore\StoreApiResponse::filter(
			$response,
			$request,
			self::STORE_ROUTE,
			function ( array $data, array $m ) use ( $request ): array {
				if ( ! empty( $m[1] ) && isset( $data['price_range'] ) ) {
					$data['price_range'] = $this->advertised_range( $data['price_range'], $request );
				}
				return $data;
			}
		);
	}

	private static function route( $request ): string {
		return is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
	}

	/** The product's state from its real prices, or null when its price is not hidden. */
	private function hidden_state( $product ): ?array {
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		$id = $product->get_id();
		if ( ! isset( $this->states[ $id ] ) ) {
			$this->deciding = true;
			try {
				$this->states[ $id ] = MapPrice::state( $product );
			} finally {
				$this->deciding = false;
			}
		}
		$state = $this->states[ $id ];
		return $state['hidden'] && null !== $state['low'] ? $state : null;
	}

	/**
	 * `woocommerce_product_get_price` and its regular, sale and variation twins. All
	 * three prices become the advertised one, so no discount is shown either.
	 *
	 * @param mixed $value
	 * @param mixed $product
	 * @return mixed
	 */
	public function filter_price( $value, $product = null ) {
		if ( $this->deciding ) {
			return $value;
		}
		$state = $this->hidden_state( $product );
		return null === $state ? $value : MapPrice::money( $state['low'] );
	}

	/**
	 * `woocommerce_get_variation_prices_hash`: WooCommerce keeps the filtered list
	 * for the rest of the PHP process, so it must not be shared with other requests.
	 *
	 * @param mixed $hash
	 * @return mixed
	 */
	public function filter_variation_prices_hash( $hash ) {
		if ( is_array( $hash ) ) {
			$hash[] = 'ffl_core_ucp';
		}
		return $hash;
	}

	/**
	 * `woocommerce_variation_prices`: a variable product's price list, which is read
	 * from the database and not through the variations' getters.
	 *
	 * @param mixed $prices      Price type => variation id => price.
	 * @param mixed $product     The variable product.
	 * @param mixed $for_display Whether the prices follow the shop's tax display setting.
	 * @return mixed
	 */
	public function filter_variation_prices( $prices, $product = null, $for_display = false ) {
		if ( $this->deciding || ! is_array( $prices ) || null === $this->hidden_state( $product ) ) {
			return $prices;
		}
		foreach ( array_keys( (array) ( $prices['price'] ?? array() ) ) as $id ) {
			$variation = wc_get_product( $id );
			$state     = $this->hidden_state( $variation );
			if ( null === $state ) {
				continue;
			}
			$price = MapPrice::money( $state['low'] );
			if ( $for_display ) {
				$price = wc_format_decimal( wc_get_price_to_display( $variation, array( 'price' => $price ) ), wc_get_price_decimals() );
			}
			foreach ( array_keys( $prices ) as $type ) {
				$prices[ $type ][ $id ] = $price;
			}
		}
		return $prices;
	}

	/**
	 * `pre_get_posts`: take the price bounds (minor units) off the search, so
	 * WooCommerce does not compare them with real prices; filter_clauses() applies them.
	 *
	 * @param mixed $query WP_Query.
	 */
	public function take_price_bounds( $query ): void {
		if ( ! $query instanceof \WP_Query ) {
			return;
		}
		$bounds = array();
		foreach ( array( 'min', 'max' ) as $bound ) {
			$amount = $query->get( $bound . '_price' );
			if ( $amount ) {
				// WooCommerce reads '44799x' as 44799, so whatever is there is taken off.
				$bounds[ $bound ] = is_scalar( $amount ) ? (float) $amount : 0.0;
			}
		}
		if ( $bounds ) {
			$query->set( 'min_price', '' );
			$query->set( 'max_price', '' );
			$query->set( self::BOUNDS, $bounds );
		}
	}

	/**
	 * `posts_clauses`: the price filter. WooCommerce's own for every product without
	 * a MAP, the advertised price for the rest. Ranges overlap as in WooCommerce's
	 * filter: a variable product matches when its price span does.
	 *
	 * lazy: a product with a MAP, and a grouped one with a hidden child, is compared as stored. A shop that stores prices
	 * without tax and shows them with it (or the reverse) needs those bounds adjusted
	 * per tax class, as WooCommerce's ProductQuery does for the others.
	 *
	 * @param mixed $clauses
	 * @param mixed $query WP_Query.
	 * @return mixed
	 */
	public function filter_clauses( $clauses, $query = null ) {
		$bounds = is_array( $clauses ) && $query instanceof \WP_Query ? $query->get( self::BOUNDS ) : '';
		if ( ! is_array( $bounds ) ) {
			return $clauses;
		}
		global $wpdb;
		// WooCommerce's price clause, asked of a query that carries only the bounds, and
		// the stock status, without which it adds the shop's own out-of-stock rule.
		$plain = new \WP_Query();
		$stock = $query->get( 'stock_status' );
		$plain->set( 'stock_status', $stock );
		foreach ( $bounds as $bound => $amount ) {
			$plain->set( $bound . '_price', $amount );
		}
		$core            = ( new \Automattic\WooCommerce\StoreApi\Utilities\ProductQuery() )->add_query_clauses( array( 'where' => '', 'join' => $clauses['join'] ), $plain );
		$clauses['join'] = $core['join'];

		// Products with a MAP of their own or on a variation, and variations with their
		// own or their parent's (the Store API lists those too). Read once for the query.
		$owners     = "FROM {$wpdb->postmeta} mm JOIN {$wpdb->posts} mp ON mp.ID = mm.post_id
			WHERE mm.meta_key = '" . MapPrice::META_PRICE . "' AND CAST( mm.meta_value AS DECIMAL(19,4) ) > 0";
		$mapped     = "( {$wpdb->posts}.ID IN ( SELECT mp.ID $owners )
			OR {$wpdb->posts}.ID IN ( SELECT mp.post_parent $owners AND mp.post_type = 'product_variation' )
			OR ( {$wpdb->posts}.post_type = 'product_variation' AND {$wpdb->posts}.post_parent IN ( SELECT mp.ID $owners ) ) )";
		$advertised = '';
		foreach ( $bounds as $bound => $amount ) {
			$advertised .= self::bound_sql( 'min' === $bound, self::amount( $amount ), ! $stock );
		}

		list( $hidden, $matching ) = $this->grouped_ids( $bounds );
		$clauses['where']         .= " AND ( ( {$wpdb->posts}.ID NOT IN ( $hidden ) AND ( ( NOT $mapped {$core['where']} ) OR ( $mapped $advertised ) ) ) OR {$wpdb->posts}.ID IN ( $matching ) ) ";
		return $clauses;
	}

	/** Minor units, as the request states a bound, → a price as stored. */
	private static function amount( $minor_units ): float {
		return (float) $minor_units / ( 10 ** wc_get_price_decimals() );
	}

	/**
	 * lazy: loads every grouped product; fine for the few a gun store sells.
	 *
	 * @return array<int,array>
	 */
	private function hidden_grouped(): array {
		if ( null === $this->grouped ) {
			$this->grouped = array();
			foreach ( wc_get_products( array( 'type' => 'grouped', 'status' => 'publish', 'limit' => -1 ) ) as $product ) {
				$state = $this->hidden_state( $product );
				if ( null !== $state ) {
					$this->grouped[ $product->get_id() ] = $state;
				}
			}
		}
		return $this->grouped;
	}

	/**
	 * The grouped products with a hidden child, whose children SQL cannot reach, and
	 * those of them whose advertised range overlaps the bounds.
	 *
	 * @return array{0:string,1:string} Two id lists for IN ( ); 0 stands for none.
	 */
	private function grouped_ids( array $bounds ): array {
		$hidden   = array( 0 );
		$matching = array( 0 );
		foreach ( $this->hidden_grouped() as $id => $state ) {
			$hidden[] = $id;
			if ( ( ! isset( $bounds['min'] ) || $state['high'] >= round( self::amount( $bounds['min'] ) * 100 ) )
				&& ( ! isset( $bounds['max'] ) || $state['low'] <= round( self::amount( $bounds['max'] ) * 100 ) ) ) {
				$matching[] = $id;
			}
		}
		return array( implode( ',', $hidden ), implode( ',', $matching ) );
	}

	/**
	 * One bound, against the product's own price or, for a variable product, those of
	 * the variations the shop shows. A product with no price matches no filter.
	 */
	private static function bound_sql( bool $is_min, float $amount, bool $shop_stock_rule ): string {
		global $wpdb;
		$priced     = self::priced_sql();
		$in_stock   = $shop_stock_rule ? self::in_stock_sql() : '';
		$variations = "SELECT 1 FROM {$wpdb->posts} v JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id = v.ID $priced
			WHERE v.post_parent = {$wpdb->posts}.ID AND v.post_type = 'product_variation' AND v.post_status = 'publish' $in_stock";
		$childless  = self::childless_sql( $wpdb->posts );
		$own        = "SELECT 1 FROM {$wpdb->wc_product_meta_lookup} l $priced WHERE l.product_id = {$wpdb->posts}.ID";
		$column     = $is_min ? 'l.max_price' : 'l.min_price';
		$test       = $is_min ? ' >= %f' : ' <= %f';
		$of_child   = self::advertised_sql( $column, 'v.ID', 'v.post_parent' ) . $test;
		$of_own     = self::advertised_sql( $column, "{$wpdb->posts}.ID", self::parent_sql( $wpdb->posts ) ) . $test;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Built above from table and column names; $of_child and $of_own hold one %f each.
		return $wpdb->prepare( " AND ( EXISTS ( $variations AND $of_child ) OR ( $childless AND EXISTS ( $own AND $of_own ) ) ) ", $amount, $amount );
	}

	private static function priced_sql(): string {
		return "JOIN {$GLOBALS['wpdb']->postmeta} lp ON lp.post_id = l.product_id AND lp.meta_key = '_price' AND lp.meta_value <> ''";
	}

	/** The shop's own out-of-stock rule; it gives way to a stock status the request names. */
	private static function in_stock_sql(): string {
		return 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ? "AND l.stock_status <> 'outofstock'" : '';
	}

	/** A variable product's own row holds its variations' real prices, so it never stands in for them. */
	private static function childless_sql( string $posts ): string {
		return "NOT EXISTS ( SELECT 1 FROM {$GLOBALS['wpdb']->posts} c WHERE c.post_parent = $posts.ID AND c.post_type = 'product_variation' )";
	}

	/** The product a variation inherits its MAP from; 0 for anything else. */
	private static function parent_sql( string $posts ): string {
		return "IF( $posts.post_type = 'product_variation', $posts.post_parent, 0 )";
	}

	/**
	 * products/collection-data's price range, over advertised prices. WooCommerce
	 * computes it from the real ones, for whatever products the request selects.
	 *
	 * lazy: a grouped product with a hidden child does not count; its children do
	 * when the request selects them.
	 *
	 * @param mixed $range   The response's price_range.
	 * @param mixed $request WP_REST_Request.
	 * @return object|null
	 */
	private function advertised_range( $range, $request ) {
		global $wpdb;
		// The request's products without the price filter, as ProductQueryFilters::get_filtered_price() selects them.
		$request = clone $request;
		$request->set_param( 'min_price', null );
		$request->set_param( 'max_price', null );
		$products = new \Automattic\WooCommerce\StoreApi\Utilities\ProductQuery();
		$query    = new \WP_Query();
		add_filter( 'posts_clauses', array( $products, 'add_query_clauses' ), 10, 2 );
		add_filter( 'posts_pre_query', '__return_empty_array' );
		$query->query(
			array(
				'no_found_rows'  => true,
				'posts_per_page' => -1,
			) + $products->prepare_objects_query( $request )
		);
		remove_filter( 'posts_clauses', array( $products, 'add_query_clauses' ), 10 );
		remove_filter( 'posts_pre_query', '__return_empty_array' );

		$parent = self::parent_sql( 'p' );
		$low    = self::advertised_sql( 'l.min_price', 'p.ID', $parent );
		$high   = self::advertised_sql( 'l.max_price', 'p.ID', $parent );
		$from   = "FROM {$wpdb->posts} p JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id = p.ID " . self::priced_sql();
		$hidden = $this->grouped_ids( array() )[0];
		$own    = "SELECT $low AS low, $high AS high $from WHERE p.ID IN ( {$query->request} ) AND p.ID NOT IN ( $hidden ) AND " . self::childless_sql( 'p' );
		$child  = "SELECT $low AS low, $high AS high $from WHERE p.post_type = 'product_variation' AND p.post_status = 'publish' " . ( $request->get_param( 'stock_status' ) ? '' : self::in_stock_sql() ) . " AND p.post_parent IN ( {$query->request} )";
		// phpcs:ignore WordPress.DB.PreparedSQL -- Table and column names, and WP_Query's own SQL.
		$found  = $wpdb->get_row( "SELECT MIN( low ) AS low, MAX( high ) AS high FROM ( $own UNION ALL $child ) advertised" );
		if ( ! $found || null === $found->low ) {
			return null;
		}
		$minor = 10 ** wc_get_price_decimals();
		return (object) array_merge(
			(array) $range,
			array(
				'min_price' => (string) (int) round( (float) $found->low * $minor ),
				'max_price' => (string) (int) round( (float) $found->high * $minor ),
			)
		);
	}

	/**
	 * MapPrice::state()'s advertised price in SQL: the higher of price and MAP, in
	 * every mode but Ignore (a price at or above its MAP is itself the higher).
	 */
	private static function advertised_sql( string $column, string $id, string $parent = '' ): string {
		$map  = self::meta_sql( MapPrice::META_PRICE, $id, $parent );
		$mode = self::meta_sql( MapPrice::META_MODE, $id, $parent );
		return "IF( LOWER( $mode ) = '" . strtolower( MapPrice::MODE_IGNORE ) . "', $column, GREATEST( $column, CAST( $map AS DECIMAL(19,4) ) ) )";
	}

	/** A product's own meta, else its parent's, else ''. */
	private static function meta_sql( string $key, string $id, string $parent ): string {
		global $wpdb;
		$read = static fn( string $post ): string => "NULLIF( ( SELECT TRIM( m.meta_value ) FROM {$wpdb->postmeta} m WHERE m.post_id = $post AND m.meta_key = '$key' ORDER BY m.meta_id LIMIT 1 ), '' )";
		return 'COALESCE( ' . $read( $id ) . ', ' . ( '' !== $parent ? $read( $parent ) . ', ' : '' ) . "'' )";
	}
}
