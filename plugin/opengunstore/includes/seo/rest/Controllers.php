<?php
/**
 * SEO REST controllers — namespace osa-seo/v1.
 *
 * Registered via Controllers::register() hooked on rest_api_init (Task 8).
 * All routes delegate to \FflCore\SEO\Service or \FflCore\SEO\Analyzer and
 * return rest_ensure_response() so WP REST infrastructure handles headers.
 *
 * @package FflCore\SEO\Rest
 */

declare( strict_types=1 );

namespace FflCore\SEO\Rest;

defined( 'ABSPATH' ) || exit;

final class Controllers {

	private const NS = 'osa-seo/v1';

	/**
	 * Reads POST body params without contaminating with route/query params.
	 *
	 * Prefers JSON body; falls back to form-encoded body params only.
	 * Does NOT fall back to get_params(), which merges route placeholders
	 * (e.g. `id`) into the write payload.
	 *
	 * @param \WP_REST_Request $r Incoming request.
	 * @return array<string,mixed>
	 */
	private static function body( \WP_REST_Request $r ): array {
		$b = $r->get_json_params();
		if ( ! is_array( $b ) || $b === array() ) {
			$b = $r->get_body_params();
		}
		return is_array( $b ) ? $b : array();
	}

	/**
	 * Registers all osa-seo/v1 routes. Call on the rest_api_init action.
	 */
	public static function register(): void {
		// -----------------------------------------------------------------------
		// Meta — post
		// -----------------------------------------------------------------------

		register_rest_route(
			self::NS,
			'/meta/post/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
						return rest_ensure_response(
							\FflCore\SEO\Service::get_meta( 'post', (int) $request['id'] )
						);
					},
					'permission_callback' => static function ( \WP_REST_Request $request ): bool {
						return current_user_can( 'edit_post', (int) $request['id'] );
					},
					'args'                => array(
						'id' => array( 'validate_callback' => 'is_numeric' ),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
						return rest_ensure_response(
							\FflCore\SEO\Service::set_meta( (int) $request['id'], self::body( $request ), 'rest' )
						);
					},
					'permission_callback' => static function ( \WP_REST_Request $request ): bool {
						return current_user_can( 'edit_post', (int) $request['id'] );
					},
					'args'                => array(
						'id' => array( 'validate_callback' => 'is_numeric' ),
					),
				),
			)
		);

		// -----------------------------------------------------------------------
		// Meta — term
		// -----------------------------------------------------------------------

		register_rest_route(
			self::NS,
			'/meta/term/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
					return rest_ensure_response(
						\FflCore\SEO\Service::get_meta( 'term', (int) $request['id'] )
					);
				},
				'permission_callback' => static function ( \WP_REST_Request $request ): bool {
					return current_user_can( 'edit_posts' );
				},
				'args'                => array(
					'id' => array( 'validate_callback' => 'is_numeric' ),
				),
			)
		);

		// -----------------------------------------------------------------------
		// Analyze
		// -----------------------------------------------------------------------

		register_rest_route(
			self::NS,
			'/analyze',
			array(
				'methods'             => 'POST',
				'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
					$body = $request->get_json_params() ?: $request->get_params();
					return rest_ensure_response(
						\FflCore\SEO\Analyzer::analyze( (array) $body )
					);
				},
				'permission_callback' => static function (): bool {
					return current_user_can( 'edit_posts' );
				},
			)
		);

		register_rest_route(
			self::NS,
			'/analyze/post/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
					return rest_ensure_response(
						\FflCore\SEO\Service::analyze_post( (int) $request['id'] )
					);
				},
				'permission_callback' => static function ( \WP_REST_Request $request ): bool {
					return current_user_can( 'edit_post', (int) $request['id'] );
				},
				'args'                => array(
					'id' => array( 'validate_callback' => 'is_numeric' ),
				),
			)
		);

		// -----------------------------------------------------------------------
		// Settings
		// -----------------------------------------------------------------------

		register_rest_route(
			self::NS,
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
						return rest_ensure_response( \FflCore\SEO\Service::get_settings() );
					},
					'permission_callback' => static function (): bool {
						return current_user_can( 'manage_options' );
					},
				),
				array(
					'methods'             => 'POST',
					'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
						return rest_ensure_response(
							\FflCore\SEO\Service::update_settings( self::body( $request ), 'rest' )
						);
					},
					'permission_callback' => static function (): bool {
						return current_user_can( 'manage_options' );
					},
				),
			)
		);

		// -----------------------------------------------------------------------
		// Products — list
		// -----------------------------------------------------------------------

		register_rest_route(
			self::NS,
			'/products',
			array(
				'methods'             => 'GET',
				'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
					return rest_ensure_response(
						\FflCore\SEO\Service::list_products( $request->get_params() )
					);
				},
				'permission_callback' => static function (): bool {
					return current_user_can( 'edit_products' );
				},
			)
		);

		// -----------------------------------------------------------------------
		// Products — single
		// -----------------------------------------------------------------------

		register_rest_route(
			self::NS,
			'/products/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static function ( \WP_REST_Request $request ): mixed {
						$result = \FflCore\SEO\Service::get_product( (int) $request['id'] );
						if ( null === $result ) {
							return new \WP_Error( 'not_found', 'Product not found.', array( 'status' => 404 ) );
						}
						return rest_ensure_response( $result );
					},
					'permission_callback' => static function ( \WP_REST_Request $req ): bool {
						return current_user_can( 'edit_post', (int) $req['id'] );
					},
					'args'                => array(
						'id' => array( 'validate_callback' => 'is_numeric' ),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => static function ( \WP_REST_Request $request ): mixed {
						$result = \FflCore\SEO\Service::update_product( (int) $request['id'], self::body( $request ), 'rest' );
						if ( null === $result ) {
							return new \WP_Error( 'not_found', 'Product not found.', array( 'status' => 404 ) );
						}
						return rest_ensure_response( $result );
					},
					'permission_callback' => static function ( \WP_REST_Request $req ): bool {
						return current_user_can( 'edit_post', (int) $req['id'] );
					},
					'args'                => array(
						'id' => array( 'validate_callback' => 'is_numeric' ),
					),
				),
			)
		);

		// -----------------------------------------------------------------------
		// Products — bulk
		// -----------------------------------------------------------------------

		register_rest_route(
			self::NS,
			'/products/bulk',
			array(
				'methods'             => 'POST',
				'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
					$body  = self::body( $request );
					$items = isset( $body['items'] ) && is_array( $body['items'] ) ? $body['items'] : array();
					return rest_ensure_response(
						\FflCore\SEO\Service::bulk_optimize_products( $items, 'rest' )
					);
				},
				'permission_callback' => static function (): bool {
					return current_user_can( 'edit_products' );
				},
			)
		);

		// -----------------------------------------------------------------------
		// Audit
		// -----------------------------------------------------------------------

		register_rest_route(
			self::NS,
			'/audit',
			array(
				'methods'             => 'GET',
				'callback'            => static function ( \WP_REST_Request $request ): \WP_REST_Response {
					return rest_ensure_response(
						\FflCore\SEO\Service::audit_site( $request->get_params() )
					);
				},
				'permission_callback' => static function (): bool {
					return current_user_can( 'edit_products' );
				},
			)
		);
	}
}
