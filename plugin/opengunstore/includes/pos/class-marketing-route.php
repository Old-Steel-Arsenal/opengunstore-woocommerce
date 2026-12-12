<?php
/**
 * What the POS needs from the shop to send the marketing email itself: a new
 * subscriber's coupon, the pieces a new-arrivals email could show, and their cards.
 * The rules stay here, in one copy: the coupon is the welcome email's own
 * (osa_signupcoupon_issue()), the cards are what the shop's digest prints today.
 *
 * Same authentication as the POS's other routes: a WooCommerce REST key whose
 * user can manage WooCommerce, over HTTPS. Errors are WordPress REST errors,
 * { "code": "<code>", "message": "…", "data": { "status": <http status> } }.
 * Both routes answer 503 `unavailable` while the companion growth plugin runs
 * instead of this plugin's marketing code.
 *
 * POST ffl-core/v1/signup-coupon  { "email": "pat@example.com" }
 *
 *   The address's signup coupon, minted on the first call and the same live
 *   coupon on every later one. A coupon is never minted twice for one mailbox
 *   (pat+x@, p.a.t@gmail.com are pat@), and a dead one is not replaced.
 *
 *   200 { "code": "ABCD2345", "label": "$20 off", "minimum": "100.00",
 *         "expires_at": "2026-12-12T08:00:00+00:00", "has_exclusions": true }
 *       code            what the customer types (upper case)
 *       label           the amount as the welcome email prints it
 *       minimum         order subtotal it needs, "0.00" = none
 *       expires_at      UTC; WooCommerce refuses the code after this moment.
 *                       The shop prints the date of one second earlier, in its
 *                       own time zone, as the last day.
 *       has_exclusions  some products refuse it (the welcome says so)
 *   200 { "code": null, "reason": "<reason>" }   no coupon for this address:
 *       disabled        the store switched the coupon off
 *       no_amount       no amount is set
 *       already_issued  this mailbox already had one, now expired or under another spelling
 *       unavailable     WooCommerce coupons are not available
 *       failed          minting failed (logged); a later call may succeed
 *   400 invalid_email
 *
 * GET ffl-core/v1/signup-coupon?code=ABCD2345
 *
 *   Whether a signup coupon can still be used, for the POS to ask before it
 *   sends a reminder. Read only: nothing is minted or changed.
 *
 *   200 { "code": "ABCD2345", "state": "live" }
 *       code   as asked, upper case
 *       state  live      unused and not expired
 *              redeemed  used at least once (wins over expired)
 *              expired   unused and past its expiry
 *              missing   no such code, deleted or in the trash, or not a signup
 *                        coupon: any other code of the shop answers missing too
 *   400 invalid_code (no code, or an empty one)
 *
 * GET ffl-core/v1/digest-cards?ids=123,124&coupon=CODE&dropship=1
 *
 *   200 { "shop_url": "https://shop.example.com/shop/", "cards": [ … ], "coupon": null }
 *   One card per id, in the order asked, duplicates dropped:
 *     { "id": 123, "state": "listable", "name": "…", "url": "…", "image": "…",
 *       "price_label": "$1,299.00", "sort_price": 1299.0, "sku": "…",
 *       "hubs": [ { "slug": "mosin-nagant", "label": "Mosin-Nagant" } ] }
 *     state  listable | out_of_stock | unpublished | dropship | missing; any
 *            state but listable comes as { "id", "state" } only. With
 *            dropship=1 a drop-ship listing that is otherwise listable is
 *            listable.
 *     url    the product page, no tracking parameters.
 *     image, price_label, sort_price: exactly what the shop's digest prints and
 *            sorts by; price_label is the store's MAP text when the price is
 *            hidden; sort_price is null when there is no price to show.
 *     hubs   the model pages the piece belongs to ([] when none).
 *   With coupon: "coupon": { "code": "SPRING20", "label": "20% off", "minimum":
 *   "0.00", "expires_at": "…" | null, "excluded_ids": [ 124 ] }, excluded_ids
 *   being the listable cards the coupon would not discount, or would discount
 *   below MAP.
 *   400 invalid_ids (none, or not positive integers), too_many_ids (over 50),
 *       coupon_not_found, coupon_expired
 *
 * GET ffl-core/v1/digest-search?q=mosin&page=1&dropship=1
 *
 *   200 { "ids": [ 301, 296 ], "more": true }
 *   The pieces a new-arrivals email could show: published, not sold out, not a
 *   drop-ship listing (drop-ship listings too with dropship=1); newest first,
 *   24 a page. With q, only those WooCommerce's
 *   own product search finds (name, description, short description or SKU).
 *   The ids are for digest-cards, which has the last word on each of them.
 *   A SKU of a variation finds its product. 503 unavailable as digest-cards.
 *   400 invalid_page (not a whole number from 1 to 1000)
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Pos;

defined( 'ABSPATH' ) || exit;

final class MarketingRoute {

	public const NAMESPACE = 'ffl-core/v1';
	public const MAX_IDS   = 50;
	public const PER_PAGE  = 24;
	public const MAX_PAGE  = 1000;
	public const MAX_FOUND = 2000; // lazy: a search keeps its first 2000 matches; upgrade path: the search inside WP_Query.

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'woocommerce_rest_is_request_to_rest_api', array( self::class, 'is_ours' ) );
	}

	public function routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/signup-coupon',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'signup_coupon' ),
				'permission_callback' => array( ConnectionRoute::class, 'allowed' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/signup-coupon',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'signup_coupon_state' ),
				'permission_callback' => array( ConnectionRoute::class, 'allowed' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/digest-cards',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'digest_cards' ),
				'permission_callback' => array( ConnectionRoute::class, 'allowed' ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/digest-search',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'digest_search' ),
				'permission_callback' => array( ConnectionRoute::class, 'allowed' ),
			)
		);
	}

	/**
	 * Let WooCommerce authenticate these routes with its REST keys.
	 *
	 * @param bool $is_rest_api_request WooCommerce's own answer.
	 */
	public static function is_ours( $is_rest_api_request ): bool {
		return $is_rest_api_request || ConnectionRoute::requested( '/(?:signup-coupon|digest-cards|digest-search)' );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function signup_coupon( \WP_REST_Request $request ) {
		if ( ! function_exists( 'osa_signupcoupon_issue_result' ) ) {
			return self::unavailable();
		}
		$email  = $request->get_param( 'email' );
		$result = \osa_signupcoupon_issue_result( is_string( $email ) ? $email : '' );
		if ( 'invalid_email' === $result['reason'] ) {
			return new \WP_Error( 'invalid_email', __( 'That is not an email address.', 'opengunstore' ), array( 'status' => 400 ) );
		}
		if ( ! $result['coupon'] ) {
			return new \WP_REST_Response(
				array(
					'code'   => null,
					'reason' => $result['reason'],
				)
			);
		}
		return new \WP_REST_Response( self::coupon( $result['coupon'] ) + array( 'has_exclusions' => ! empty( $result['coupon']['excluded'] ) ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function signup_coupon_state( \WP_REST_Request $request ) {
		if ( ! function_exists( 'osa_signupcoupon_info' ) || ! defined( 'OSA_SIGNUP_COUPON_META_ISSUED' ) ) {
			return self::unavailable();
		}
		$code = $request->get_param( 'code' );
		$code = is_string( $code ) ? trim( $code ) : '';
		if ( '' === $code ) {
			return new \WP_Error( 'invalid_code', __( 'Give the coupon code.', 'opengunstore' ), array( 'status' => 400 ) );
		}

		// The site's own reminder skips a coupon that was used or has expired
		// (osa_signupcoupon_run_reminder()); this is the same question, answered.
		$info  = \osa_signupcoupon_info( $code );
		$state = 'missing';
		if ( $info && '' !== (string) get_post_meta( (int) $info['id'], OSA_SIGNUP_COUPON_META_ISSUED, true ) ) {
			$state = $info['used'] > 0 ? 'redeemed' : ( $info['expired'] ? 'expired' : 'live' );
		}
		return new \WP_REST_Response(
			array(
				'code'  => strtoupper( $code ),
				'state' => $state,
			)
		);
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function digest_cards( \WP_REST_Request $request ) {
		if ( ! function_exists( 'osa_na_product_state' ) || ! function_exists( 'osa_na_product_image' ) || ! function_exists( 'osa_na_price_label' )
			|| ! function_exists( 'osa_na_advertised_price' ) || ! function_exists( 'osa_na_coupon_info' ) || ! function_exists( 'osa_na_coupon_exclusions' )
			|| ! function_exists( 'osa_ma_hubs' ) || ! function_exists( 'osa_ma_product_hubs' ) ) {
			return self::unavailable();
		}
		$ids = self::ids( $request->get_param( 'ids' ) );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}

		// The digest's own check: a code that does not exist or is dead stops the send.
		$code   = $request->get_param( 'coupon' );
		$code   = is_string( $code ) ? trim( $code ) : '';
		$coupon = null;
		if ( '' !== $code ) {
			$coupon = \osa_na_coupon_info( $code );
			if ( null === $coupon ) {
				return new \WP_Error( 'coupon_not_found', __( 'There is no coupon with that code.', 'opengunstore' ), array( 'status' => 400 ) );
			}
			if ( $coupon['expired'] ) {
				return new \WP_Error( 'coupon_expired', __( 'That coupon has expired.', 'opengunstore' ), array( 'status' => 400 ) );
			}
		}

		$dropship = self::flag( $request->get_param( 'dropship' ) );
		$hubs     = \osa_ma_hubs();
		$cards    = array();
		$listable = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			$state   = self::state( (string) \osa_na_product_state( $id, $product ) );
			if ( 'dropship' === $state && $dropship && $product->is_in_stock() ) {
				$state = 'listable'; // the drop-ship check comes before the stock check in the digest's predicate
			}
			if ( 'listable' !== $state ) {
				$cards[] = array(
					'id'    => $id,
					'state' => $state,
				);
				continue;
			}
			$listable[] = $product;
			$cards[]    = array(
				'id'          => $id,
				'state'       => $state,
				'name'        => $product->get_name(),
				'url'         => (string) get_permalink( $id ),
				'image'       => (string) \osa_na_product_image( $product ),
				'price_label' => (string) \osa_na_price_label( $product ),
				'sort_price'  => \osa_na_advertised_price( $product ),
				'sku'         => (string) $product->get_sku(),
				'hubs'        => array_map(
					static fn( string $slug ) => array(
						'slug'  => $slug,
						'label' => (string) $hubs[ $slug ]['label'],
					),
					\osa_ma_product_hubs( $id, $hubs )
				),
			);
		}

		$shop = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : '';
		return new \WP_REST_Response(
			array(
				'shop_url' => '' !== $shop ? $shop : home_url( '/' ),
				'cards'    => $cards,
				'coupon'   => $coupon ? self::coupon( $coupon ) + array( 'excluded_ids' => array_map( 'intval', array_keys( \osa_na_coupon_exclusions( $coupon, $listable ) ) ) ) : null,
			)
		);
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function digest_search( \WP_REST_Request $request ) {
		if ( ! function_exists( 'osa_na_product_state' ) || ! function_exists( 'osa_na_is_drop_ship' ) ) {
			return self::unavailable();
		}
		$raw  = $request->get_param( 'page' );
		$page = null === $raw || '' === $raw ? 1 : ( is_string( $raw ) && ctype_digit( $raw ) && strlen( $raw ) < 6 ? (int) $raw : ( is_int( $raw ) ? $raw : 0 ) );
		if ( $page < 1 || $page > self::MAX_PAGE ) {
			return new \WP_Error( 'invalid_page', __( 'The page is a whole number from 1.', 'opengunstore' ), array( 'status' => 400 ) );
		}
		$q       = $request->get_param( 'q' );
		$q       = is_string( $q ) ? trim( wc_clean( $q ) ) : '';
		$matched = null;
		if ( '' !== $q ) {
			$found   = (array) \WC_Data_Store::load( 'product' )->search_products( $q, '', true, false, self::MAX_FOUND );
			$matched = array_values( array_unique( array_filter( array_map( static fn( $id ) => (int) ( wp_get_post_parent_id( (int) $id ) ?: $id ), $found ) ) ) );
			if ( ! $matched ) {
				return new \WP_REST_Response(
					array(
						'ids'  => array(),
						'more' => false,
					)
				);
			}
		}
		$vis   = function_exists( 'wc_get_product_visibility_term_ids' ) ? wc_get_product_visibility_term_ids() : array();
		$query = new \WP_Query( self::search_args( $matched, $page, (int) ( $vis['outofstock'] ?? 0 ), self::flag( $request->get_param( 'dropship' ) ) ) );
		return new \WP_REST_Response(
			array(
				'ids'  => array_map( 'intval', $query->posts ),
				'more' => $page < (int) $query->max_num_pages,
			)
		);
	}

	/**
	 * Pure. The WP_Query arguments of a digest-search page: the digest's own
	 * predicate (osa_na_product_state()) as far as a query can say it. Sold
	 * out is WooCommerce's own indexed `outofstock` product_visibility term, as
	 * the catalog filter uses it.
	 *
	 * @param array<int,int>|null $matched    The search's ids, or null for every piece.
	 * @param int                 $outofstock That term's term_taxonomy_id (0: none known).
	 * @param bool                $dropship   Drop-ship listings too.
	 * @return array<string,mixed>
	 */
	public static function search_args( ?array $matched, int $page, int $outofstock, bool $dropship = false ): array {
		$args = array(
			'post_type'           => 'product',
			'post_status'         => 'publish',
			'fields'              => 'ids',
			'posts_per_page'      => self::PER_PAGE,
			'paged'               => $page,
			'orderby'             => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'ignore_sticky_posts' => true,
			'meta_query'          => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the digest's drop-ship check is meta.
				'relation' => 'OR',
				array(
					'key'     => '_osa_fulfillment_mode',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => '_osa_fulfillment_mode',
					'value'   => array( 'Direct', 'To Store' ),
					'compare' => 'NOT IN',
				),
			),
		);
		if ( $dropship ) {
			unset( $args['meta_query'] );
		}
		if ( $outofstock > 0 ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- WooCommerce's indexed stock flag.
				array(
					'taxonomy' => 'product_visibility',
					'field'    => 'term_taxonomy_id',
					'terms'    => array( $outofstock ),
					'operator' => 'NOT IN',
				),
			);
		}
		if ( null !== $matched ) {
			$args['post__in'] = $matched;
		}
		return $args;
	}

	/**
	 * Pure. A yes/no parameter: "1" or true is yes, anything else no.
	 *
	 * @param mixed $raw The parameter.
	 */
	public static function flag( $raw ): bool {
		return true === $raw || '1' === $raw || 1 === $raw;
	}

	/**
	 * Pure. The digest's verdict on a piece (osa_na_product_state()) as a state.
	 */
	public static function state( string $verdict ): string {
		switch ( $verdict ) {
			case 'announce':
				return 'listable';
			case 'skip: gone':
				return 'missing';
			case 'skip: drop-ship':
				return 'dropship';
			case 'skip: sold/out of stock':
				return 'out_of_stock';
			default:
				return 'unpublished'; // 'skip: <post status>'
		}
	}

	/**
	 * Pure. The `ids` parameter as unique product ids, in order.
	 *
	 * @param mixed $raw "1,2,3".
	 * @return array<int,int>|\WP_Error
	 */
	public static function ids( $raw ) {
		$parts = is_string( $raw ) && '' !== trim( $raw ) ? explode( ',', $raw ) : array();
		if ( count( $parts ) > self::MAX_IDS ) {
			/* translators: %d: the most product ids one request may ask for */
			return new \WP_Error( 'too_many_ids', sprintf( __( 'Ask for %d products at most.', 'opengunstore' ), self::MAX_IDS ), array( 'status' => 400 ) );
		}
		$ids = array();
		foreach ( $parts as $part ) {
			$part = trim( $part );
			if ( ! ctype_digit( $part ) || 0 === (int) $part ) {
				$parts = array();
				break;
			}
			$ids[ (int) $part ] = (int) $part;
		}
		if ( ! $parts ) {
			return new \WP_Error( 'invalid_ids', __( 'Give the product ids as a comma-separated list.', 'opengunstore' ), array( 'status' => 400 ) );
		}
		return array_values( $ids );
	}

	/**
	 * A coupon as both routes return it.
	 *
	 * @param array<string,mixed> $info osa_na_coupon_info() / osa_signupcoupon_info().
	 * @return array{code:string,label:string,minimum:string,expires_at:?string}
	 */
	private static function coupon( array $info ): array {
		return array(
			'code'       => (string) $info['display'],
			'label'      => (string) $info['label'],
			'minimum'    => number_format( (float) $info['minimum'], 2, '.', '' ),
			'expires_at' => $info['expires'] ? gmdate( 'c', (int) $info['expires'] ) : null,
		);
	}

	private static function unavailable(): \WP_Error {
		return new \WP_Error( 'unavailable', __( 'The marketing code is not running on this site.', 'opengunstore' ), array( 'status' => 503 ) );
	}
}
