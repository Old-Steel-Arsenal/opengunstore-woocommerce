<?php
/**
 * MAP prices in WooCommerce's AI shopping catalog (UCP, /wc/ucp/v1).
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
 */
final class MapUcpCatalog {

	/** Case-insensitive, as WordPress matches REST routes. */
	private const ROUTE = '#^/wc/ucp/(?!v\d+/(?:carts|checkout-sessions)(?:[/?]|$))#i';

	/** Query var holding the price bounds taken off a catalog search. */
	private const BOUNDS = 'ffl_core_ucp_price';

	/** Reading real prices to decide: the price filters must stand aside. */
	private bool $deciding = false;

	/** @var array<int,array{hidden:bool,mode:string,low:?int,high:?int}> */
	private array $states = array();

	public function register(): void {
		add_filter( 'rest_request_before_callbacks', array( $this, 'open' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'close' ), 10, 3 );
	}

	/**
	 * The filters that hold only while a covered request runs.
	 *
	 * @return array<int,array{0:string,1:string,2:int,3:int}> hook, method, priority, accepted args.
	 */
	private static function hooks(): array {
		$hooks = array(
			array( 'woocommerce_get_variation_prices_hash', 'filter_variation_prices_hash', 10, 1 ),
			array( 'woocommerce_variation_prices', 'filter_variation_prices', PHP_INT_MAX, 3 ),
			array( 'pre_get_posts', 'take_price_bounds', PHP_INT_MAX, 1 ),
			array( 'posts_clauses', 'filter_clauses', 20, 2 ),
		);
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
		if ( self::covers( $request ) ) {
			$this->states = array();
			foreach ( self::hooks() as list( $hook, $method, $priority, $args ) ) {
				add_filter( $hook, array( $this, $method ), $priority, $args );
			}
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
		if ( self::covers( $request ) ) {
			foreach ( self::hooks() as list( $hook, $method, $priority ) ) {
				remove_filter( $hook, array( $this, $method ), $priority );
			}
		}
		return $response;
	}

	private static function covers( $request ): bool {
		return is_object( $request ) && method_exists( $request, 'get_route' ) && 1 === preg_match( self::ROUTE, (string) $request->get_route() );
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
		$bounds = array_filter(
			array(
				'min' => $query->get( 'min_price' ),
				'max' => $query->get( 'max_price' ),
			),
			'is_numeric'
		);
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
		// WooCommerce's price clause, asked of a query that carries only the bounds.
		$plain = new \WP_Query();
		foreach ( $bounds as $bound => $amount ) {
			$plain->set( $bound . '_price', $amount );
		}
		$core            = ( new \Automattic\WooCommerce\StoreApi\Utilities\ProductQuery() )->add_query_clauses( array( 'where' => '', 'join' => $clauses['join'] ), $plain );
		$clauses['join'] = $core['join'];

		// Products with a MAP of their own or on a variation, read once for the query.
		$mapped     = "{$wpdb->posts}.ID IN ( SELECT IF( mp.post_type = 'product_variation', mp.post_parent, mp.ID )
			FROM {$wpdb->postmeta} mm JOIN {$wpdb->posts} mp ON mp.ID = mm.post_id
			WHERE mm.meta_key = '" . MapPrice::META_PRICE . "' AND CAST( mm.meta_value AS DECIMAL(19,4) ) > 0 )";
		$advertised = '';
		foreach ( $bounds as $bound => $amount ) {
			$advertised .= self::bound_sql( 'min' === $bound, self::amount( $amount ) );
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
	 * The grouped products with a hidden child, whose children SQL cannot reach, and
	 * those of them whose advertised range overlaps the bounds.
	 *
	 * lazy: loads every grouped product; fine for the few a gun store sells.
	 *
	 * @return array{0:string,1:string} Two id lists for IN ( ); 0 stands for none.
	 */
	private function grouped_ids( array $bounds ): array {
		$hidden   = array( 0 );
		$matching = array( 0 );
		foreach ( wc_get_products( array( 'type' => 'grouped', 'status' => 'publish', 'limit' => -1 ) ) as $product ) {
			$state = $this->hidden_state( $product );
			if ( null === $state ) {
				continue;
			}
			$hidden[] = $product->get_id();
			if ( ( ! isset( $bounds['min'] ) || $state['high'] >= round( self::amount( $bounds['min'] ) * 100 ) )
				&& ( ! isset( $bounds['max'] ) || $state['low'] <= round( self::amount( $bounds['max'] ) * 100 ) ) ) {
				$matching[] = $product->get_id();
			}
		}
		return array( implode( ',', $hidden ), implode( ',', $matching ) );
	}

	/**
	 * One bound, against the product's own price or, for a variable product, those of
	 * the variations the shop shows. A product with no price matches no filter.
	 */
	private static function bound_sql( bool $is_min, float $amount ): string {
		global $wpdb;
		$priced     = "JOIN {$wpdb->postmeta} lp ON lp.post_id = l.product_id AND lp.meta_key = '_price' AND lp.meta_value <> ''";
		$in_stock   = 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ? "AND l.stock_status <> 'outofstock'" : '';
		$variations = "SELECT 1 FROM {$wpdb->posts} v JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id = v.ID $priced
			WHERE v.post_parent = {$wpdb->posts}.ID AND v.post_type = 'product_variation' AND v.post_status = 'publish' $in_stock";
		// A variable product's own row holds its variations' real prices, so it never stands in for them.
		$childless  = "NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} c WHERE c.post_parent = {$wpdb->posts}.ID AND c.post_type = 'product_variation' )";
		$own        = "SELECT 1 FROM {$wpdb->wc_product_meta_lookup} l $priced WHERE l.product_id = {$wpdb->posts}.ID";
		$column     = $is_min ? 'l.max_price' : 'l.min_price';
		$test       = $is_min ? ' >= %f' : ' <= %f';
		$of_child   = self::advertised_sql( $column, 'v.ID', 'v.post_parent' ) . $test;
		$of_own     = self::advertised_sql( $column, "{$wpdb->posts}.ID" ) . $test;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Built above from table and column names; $of_child and $of_own hold one %f each.
		return $wpdb->prepare( " AND ( EXISTS ( $variations AND $of_child ) OR ( $childless AND EXISTS ( $own AND $of_own ) ) ) ", $amount, $amount );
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
