<?php
/**
 * MAP prices in WooCommerce's public catalog APIs: AI shopping (UCP, /wc/ucp/v1)
 * and the price range of the Store API (/wc/store/v1/products/collection-data).
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Catalog;

defined( 'ABSPATH' ) || exit;

/**
 * The UCP catalog routes answer anyone and build their own product shape from the
 * product's getters. While such a request runs, a hidden product's price getters
 * return the price the storefront advertises (MapPrice::state()). MapPriceQuery
 * does the same for the search's price filter.
 *
 * Every /wc/ucp route is covered except carts and checkout sessions, which show
 * the real price in every mode, as the Store API cart does.
 */
final class MapCatalogApi {

	/** Case-insensitive, as WordPress matches REST routes. */
	private const ROUTE = '#^/wc/ucp/(?!v\d+/(?:carts|checkout-sessions)(?:[/?]|$))#i';

	private const RANGE_ROUTE = '#^/wc/store(?:/v\d+)?/products/collection-data(?:[/?]|$)#i';

	/** Reading real prices to decide: the price filters must stand aside. */
	private static bool $deciding = false;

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
	private static function hooks( $request ): array {
		if ( 1 !== preg_match( self::ROUTE, self::route( $request ) ) ) {
			return array();
		}
		$hooks = array(
			array( 'woocommerce_get_variation_prices_hash', 'filter_variation_prices_hash', 10, 1 ),
			array( 'woocommerce_variation_prices', 'filter_variation_prices', PHP_INT_MAX, 3 ),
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
		$this->states = array();
		foreach ( self::hooks( $request ) as list( $hook, $method, $priority, $args ) ) {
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
		foreach ( self::hooks( $request ) as list( $hook, $method, $priority ) ) {
			remove_filter( $hook, array( $this, $method ), $priority );
		}
		return \FflCore\StoreApiResponse::filter(
			$response,
			$request,
			self::RANGE_ROUTE,
			static function ( array $data ) use ( $request ): array {
				if ( isset( $data['price_range'] ) ) {
					$data['price_range'] = self::advertised_range( $data['price_range'], $request );
				}
				return $data;
			}
		);
	}

	private static function route( $request ): string {
		return is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
	}

	/** MapPrice::state(), from the real prices also while the price filters below hold. */
	public static function real_state( \WC_Product $product ): array {
		$outer          = self::$deciding;
		self::$deciding = true;
		try {
			return MapPrice::state( $product );
		} finally {
			self::$deciding = $outer;
		}
	}

	/** The product's state from its real prices, or null when its price is not hidden. */
	private function hidden_state( $product ): ?array {
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		$id = $product->get_id();
		if ( ! isset( $this->states[ $id ] ) ) {
			$this->states[ $id ] = self::real_state( $product );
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
		if ( self::$deciding ) {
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
		if ( self::$deciding || ! is_array( $prices ) || null === $this->hidden_state( $product ) ) {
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
	 * products/collection-data's price range, over advertised prices. WooCommerce
	 * reads the real ones, for whatever products the request selects.
	 *
	 * @param mixed $range   The response's price_range.
	 * @param mixed $request WP_REST_Request.
	 * @return object|null
	 */
	private static function advertised_range( $range, $request ) {
		// The products without the price filter, as ProductQueryFilters::get_filtered_price() selects them.
		$request = clone $request;
		$request->set_param( 'min_price', null );
		$request->set_param( 'max_price', null );
		$products = new \Automattic\WooCommerce\StoreApi\Utilities\ProductQuery();
		$found    = MapPriceQuery::range(
			MapPriceQuery::ids_sql( $products->prepare_objects_query( $request ), array( $products, 'add_query_clauses' ) ),
			! $request->get_param( 'stock_status' )
		);
		if ( null === $found ) {
			return null;
		}
		$minor = 10 ** wc_get_price_decimals();
		return (object) array_merge(
			(array) $range,
			array(
				'min_price' => (string) (int) round( (float) $found['min_price'] * $minor ),
				'max_price' => (string) (int) round( (float) $found['max_price'] * $minor ),
			)
		);
	}
}
