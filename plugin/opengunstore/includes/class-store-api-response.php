<?php
/**
 * Shared plumbing for filters that rewrite WooCommerce Store API responses
 * on `rest_request_after_callbacks` + `woocommerce_hydration_request_after_callbacks`
 * (MapPrice, ShippingTaxInclusive): route match, unwrap, rewrap.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class StoreApiResponse {

	/**
	 * Run $rewrite over the response data when the request's route matches
	 * $pattern and the data is an array; otherwise return $response as is.
	 * $rewrite gets (array $data, array $route_matches) and returns the data.
	 *
	 * @param mixed    $response WP_REST_Response, raw data, or WP_Error.
	 * @param mixed    $request  WP_REST_Request (anything with get_route()).
	 * @param callable $rewrite
	 * @return mixed
	 */
	public static function filter( $response, $request, string $pattern, callable $rewrite ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' )
			|| 1 !== preg_match( $pattern, (string) $request->get_route(), $m ) ) {
			return $response;
		}
		$is_response = $response instanceof \WP_REST_Response;
		$data        = $is_response ? $response->get_data() : $response;
		if ( ! is_array( $data ) ) {
			return $response; // WP_Error and friends.
		}
		$data = $rewrite( $data, $m );
		if ( $is_response ) {
			$response->set_data( $data );
			return $response;
		}
		return $data;
	}
}
