<?php
/**
 * Growth — GA4 ecommerce module (formerly a plugin of its own, 1.3.0).
 *
 * Reliable GA4 ecommerce measurement for WooCommerce. Server-side `purchase` and `payment_failed` via the Measurement Protocol (immune to ad-blockers / in-app browsers / payment redirects) plus client-side `view_item`, `add_to_cart`, `begin_checkout`, `add_shipping_info` and `add_payment_info`. Dedupes with Site Kit's client-side purchase via transaction_id. Includes an admin settings + status page.
 *
 * @package FflCore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * -------------------------------------------------------------------------
 * Config / options
 * -------------------------------------------------------------------------
 */

/**
 * All settings live in one option array so checkboxes save reliably.
 *
 * @return array<string,string>
 */
function osa_ga4_settings() {
	$defaults = array(
		'api_secret'      => '',
		'measurement_id'  => '',
		'server_purchase' => '1',
		'view_item'       => '1',
		'add_to_cart'     => '1',
		'begin_checkout'  => '1',
		'checkout_events' => '1', // add_shipping_info + add_payment_info (client).
		'payment_failed'  => '1', // server-side custom event.
	);
	return wp_parse_args( get_option( 'osa_ga4_settings', array() ), $defaults );
}

/**
 * Measurement Protocol API secret.
 *
 * Precedence: wp-config constant OSA_GA4_MP_API_SECRET  >  settings page.
 *
 * @return string
 */
function osa_ga4_api_secret() {
	if ( defined( 'OSA_GA4_MP_API_SECRET' ) && OSA_GA4_MP_API_SECRET ) {
		return (string) OSA_GA4_MP_API_SECRET;
	}
	$s = osa_ga4_settings();
	return (string) $s['api_secret'];
}

/**
 * GA4 measurement id: the setting, else an OSA_GA4_MEASUREMENT_ID constant from wp-config.php.
 *
 * @return string
 */
function osa_ga4_measurement_id() {
	$s = osa_ga4_settings();
	if ( ! empty( $s['measurement_id'] ) ) {
		return (string) $s['measurement_id'];
	}
	return defined( 'OSA_GA4_MEASUREMENT_ID' ) ? (string) OSA_GA4_MEASUREMENT_ID : '';
}

/**
 * Whether a feature toggle is enabled in the settings.
 *
 * @param string $key Settings key: server_purchase, view_item, add_to_cart, begin_checkout, checkout_events or payment_failed.
 * @return bool
 */
function osa_ga4_enabled( $key ) {
	$s = osa_ga4_settings();
	return isset( $s[ $key ] ) && '1' === $s[ $key ];
}

/**
 * GA4 session cookie name: `_ga_` + measurement id without the leading "G-".
 *
 * @return string
 */
function osa_ga4_session_cookie_name() {
	return '_ga_' . preg_replace( '/^G-/', '', osa_ga4_measurement_id() );
}

/**
 * Extract the GA4 session id from a `_ga_*` session cookie value.
 *
 * Handles both cookie formats Google has shipped:
 * - GS1 (legacy):         GS1.1.1747323152.28.0.1747323152.60.0.0
 * - GS2 (since May 2025): GS2.1.s1747323152$o28$g0$t1747323152$j60$l0$h0
 *
 * @param string $cookie Raw `_ga_*` cookie value.
 * @return string Session id (digits) or '' if unrecognized.
 */
function osa_ga4_parse_session_id( $cookie ) {
	$parts = explode( '.', (string) $cookie );
	if ( ! isset( $parts[2] ) || '' === $parts[2] ) {
		return '';
	}
	if ( is_numeric( $parts[2] ) ) {
		return $parts[2];
	}
	if ( preg_match( '/^s(\d+)/', $parts[2], $m ) ) {
		return $m[1];
	}
	return '';
}

/*
 * -------------------------------------------------------------------------
 * 1) Capture the visitor's GA client_id / session_id onto the order.
 * -------------------------------------------------------------------------
 */

/**
 * Store the GA client id / session id from the visitor's cookies on the order.
 *
 * @param int|WC_Order $order Order id (classic checkout) or order object (Store API).
 * @return void
 */
function osa_ga4_capture_ids( $order ) {
	$order = is_numeric( $order ) ? wc_get_order( $order ) : $order;
	if ( ! $order instanceof WC_Order ) {
		return;
	}

	$changed = false;

	if ( ! empty( $_COOKIE['_ga'] ) ) {
		$ga    = sanitize_text_field( wp_unslash( $_COOKIE['_ga'] ) );
		$parts = explode( '.', $ga );
		if ( count( $parts ) >= 4 ) {
			$order->update_meta_data( '_ga4_client_id', $parts[2] . '.' . $parts[3] );
			$changed = true;
		}
	}

	$sc = osa_ga4_session_cookie_name();
	if ( ! empty( $_COOKIE[ $sc ] ) ) {
		$sid = osa_ga4_parse_session_id( sanitize_text_field( wp_unslash( $_COOKIE[ $sc ] ) ) );
		if ( '' !== $sid ) {
			$order->update_meta_data( '_ga4_session_id', $sid );
			$changed = true;
		}
	}

	if ( $changed ) {
		$order->save();
	}
}

/*
 * -------------------------------------------------------------------------
 * 2) Server-side `purchase` via the Measurement Protocol.
 * -------------------------------------------------------------------------
 */

/**
 * Stable client id for an order whose buyer had no GA cookie.
 *
 * Derived from the order id rather than random so a resend (the send is retried
 * on later status transitions when the first POST failed) reuses the same id
 * instead of minting another GA4 user.
 *
 * @param WC_Order $order The order.
 * @return string GA4 client id (`<10 digits>.<unix ts>`).
 */
function osa_ga4_fallback_client_id( WC_Order $order ) {
	$ts = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
	$n  = hexdec( substr( md5( 'osa-ga4-' . $order->get_id() ), 0, 8 ) ) % 1000000000;
	return ( 1000000000 + $n ) . '.' . $ts;
}

/**
 * WooCommerce's own order attribution as GA4 traffic-source params.
 *
 * WooCommerce records this with its own first-party script, so it survives the
 * ad blockers and in-app browsers that stop the GA tag from ever setting `_ga`.
 * Its values already follow GA conventions (`(direct)`, `google`/`organic`,
 * `reddit.com`/`referral`), so they pass through unchanged; only `typein`,
 * which carries no medium, needs GA4's spelling for "no medium".
 *
 * @param WC_Order $order The order.
 * @return array<string,string> `source`/`medium`(/`campaign`), empty if unknown.
 */
function osa_ga4_attribution_params( WC_Order $order ) {
	$source = (string) $order->get_meta( '_wc_order_attribution_utm_source' );
	if ( '' === $source ) {
		return array();
	}

	$params = array(
		'source' => $source,
		'medium' => (string) $order->get_meta( '_wc_order_attribution_utm_medium' ),
	);
	if ( '' === $params['medium'] ) {
		$params['medium'] = '(none)';
	}

	$campaign = (string) $order->get_meta( '_wc_order_attribution_utm_campaign' );
	if ( '' !== $campaign ) {
		$params['campaign'] = $campaign;
	}

	return $params;
}

/**
 * Who a server-side event for this order belongs to: the visitor's own GA
 * client/session captured at checkout, else the order-derived fallback id.
 * One definition for every server-side event so they join the same GA4 user.
 *
 * @param WC_Order $order The order.
 * @return array{client_id:string,no_cookie:bool,session_id:string}
 */
function osa_ga4_order_identity( WC_Order $order ) {
	$client_id = (string) $order->get_meta( '_ga4_client_id' );
	$no_cookie = ( '' === $client_id );
	if ( $no_cookie ) {
		$client_id = osa_ga4_fallback_client_id( $order );
	}
	return array(
		'client_id'  => $client_id,
		'no_cookie'  => $no_cookie,
		'session_id' => (string) $order->get_meta( '_ga4_session_id' ),
	);
}

/**
 * Build the Measurement Protocol request body for a `purchase` event.
 *
 * @param WC_Order $order The order.
 * @return array<string,mixed>
 */
function osa_ga4_build_purchase_body( WC_Order $order ) {
	$who       = osa_ga4_order_identity( $order );
	$client_id = $who['client_id'];
	$no_cookie = $who['no_cookie'];

	$items = array();
	foreach ( $order->get_items() as $item ) {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			continue;
		}
		$product = $item->get_product();
		$sku     = $product ? $product->get_sku() : '';
		$items[] = array(
			'item_id'   => '' !== $sku ? $sku : (string) $item->get_product_id(),
			'item_name' => $item->get_name(),
			'quantity'  => (int) $item->get_quantity(),
			'price'     => (float) $order->get_item_total( $item, false ),
		);
	}

	$params = array(
		'transaction_id'       => (string) $order->get_order_number(),
		'value'                => (float) $order->get_total(),
		'tax'                  => (float) $order->get_total_tax(),
		'shipping'             => (float) $order->get_shipping_total(),
		'currency'             => $order->get_currency(),
		'items'                => $items,
		'engagement_time_msec' => 100,
	);

	if ( '' !== $who['session_id'] ) {
		$params['session_id'] = $who['session_id'];
	}

	/*
	 * No GA cookie means GA4 never saw this buyer, so the session it opens for
	 * this event has no traffic source and the order lands under "Unassigned"
	 * (28d to 2026-08-30: 16 of 69 orders, $15,191.94 — the site's largest
	 * revenue bucket). WooCommerce's own attribution still knows where they came
	 * from, so hand GA4 the source for the session it is about to create.
	 */
	if ( $no_cookie ) {
		$params = array_merge( $params, osa_ga4_attribution_params( $order ) );
	}

	$body = array(
		'client_id' => $client_id,
		'events'    => array(
			array(
				'name'   => 'purchase',
				'params' => $params,
			),
		),
	);
	$paid = $order->get_date_paid();
	$at   = osa_ga4_event_micros( $paid ? $paid->getTimestamp() : 0, time() );
	if ( $at ) {
		$body['timestamp_micros'] = $at;
	}
	return $body;
}

/**
 * Pure. When the event happened, for an event sent later than it happened
 * (the purchase leaves from a background queue). Null when the send is prompt,
 * the time is unknown, or it is older than GA4 accepts (72 hours; 71 here).
 *
 * @param int $happened Unix time of the payment.
 * @param int $now      Unix time of the send.
 * @return int|null Microseconds.
 */
function osa_ga4_event_micros( $happened, $now ) {
	$age = (int) $now - (int) $happened;
	return ( $happened > 0 && $age >= MINUTE_IN_SECONDS && $age < 71 * HOUR_IN_SECONDS ) ? (int) $happened * 1000000 : null;
}

/**
 * POST a body to the Measurement Protocol (prod or debug endpoint).
 *
 * @param array<string,mixed> $body  MP request body.
 * @param bool                $debug Use the validation (/debug/mp/collect) endpoint.
 * @return array<string,mixed>|WP_Error The `wp_remote_post()` result.
 */
function osa_ga4_post_mp( array $body, $debug = false ) {
	$secret = osa_ga4_api_secret();
	if ( '' === $secret ) {
		return new WP_Error( 'osa_ga4_no_secret', 'No Measurement Protocol API secret configured.' );
	}
	$mid = osa_ga4_measurement_id();
	if ( '' === $mid ) {
		return new WP_Error( 'osa_ga4_no_mid', 'No GA4 measurement ID configured.' );
	}
	$endpoint = $debug
		? 'https://www.google-analytics.com/debug/mp/collect'
		: 'https://www.google-analytics.com/mp/collect';

	$url = add_query_arg(
		array(
			'measurement_id' => $mid,
			'api_secret'     => $secret,
		),
		$endpoint
	);

	return wp_remote_post(
		$url,
		array(
			'timeout'  => 5,
			'blocking' => true,
			'headers'  => array( 'Content-Type' => 'application/json' ),
			'body'     => wp_json_encode( $body ),
		)
	);
}

/**
 * Hand the `purchase` event to Action Scheduler, so the shopper's checkout
 * request does not wait on Google. Without Action Scheduler it is sent here.
 *
 * @param int $order_id Order id.
 * @return void
 */
function osa_ga4_queue_purchase( $order_id ) {
	if ( ! osa_ga4_enabled( 'server_purchase' ) || '' === osa_ga4_api_secret() ) {
		return;
	}
	if ( function_exists( 'as_enqueue_async_action' ) ) {
		// Unique: payment_complete and the status change both fire in one request.
		as_enqueue_async_action( 'osa_ga4_send_purchase', array( (int) $order_id ), 'opengunstore', true );
		return;
	}
	osa_ga4_send_purchase( $order_id );
}

/**
 * Send the server-side `purchase` event for an order (at most once per order).
 *
 * @param int $order_id Order id.
 * @return void
 */
function osa_ga4_send_purchase( $order_id ) {
	if ( ! osa_ga4_enabled( 'server_purchase' ) || '' === osa_ga4_api_secret() ) {
		return;
	}
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order ) {
		return;
	}
	if ( $order->get_meta( '_ga4_mp_purchase_sent' ) ) {
		return;
	}

	$resp = osa_ga4_post_mp( osa_ga4_build_purchase_body( $order ), false );

	if ( is_wp_error( $resp ) ) {
		$order->add_order_note( 'GA4 MP purchase send FAILED: ' . $resp->get_error_message() );
		return;
	}

	$code = (int) wp_remote_retrieve_response_code( $resp );
	if ( $code >= 200 && $code < 300 ) {
		$order->update_meta_data( '_ga4_mp_purchase_sent', current_time( 'mysql' ) );
		$order->save();
		update_option( 'osa_ga4_last_purchase', sprintf( '#%s @ %s', $order->get_order_number(), current_time( 'mysql' ) ), false );
		update_option( 'osa_ga4_purchase_count', (int) get_option( 'osa_ga4_purchase_count', 0 ) + 1, false );
	} else {
		$order->add_order_note( 'GA4 MP purchase HTTP ' . $code );
	}
}

/*
 * -------------------------------------------------------------------------
 * 2b) Server-side `payment_failed` (custom event, Measurement Protocol).
 *
 * The client can never see this: the buyer has left (or the gateway answered
 * out of band) by the time an order moves to `failed`, and a pending order the
 * gateway never confirmed is cancelled by WooCommerce's unpaid-order sweep long
 * after. Fired once per order, so a buyer retrying the same order and failing
 * again counts once.
 * -------------------------------------------------------------------------
 */

/**
 * Orders a shopper placed through checkout. Admin-created, POS-created and
 * similar orders also move to failed/cancelled, and are not payment friction.
 *
 * @param WC_Order $order The order.
 * @return bool
 */
function osa_ga4_is_checkout_order( WC_Order $order ) {
	return in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true );
}

/**
 * @param int           $order_id Order id.
 * @param WC_Order|null $order    Order (WooCommerce passes it; the id is the fallback).
 */
function osa_ga4_on_order_failed( $order_id, $order = null ) {
	osa_ga4_send_payment_failed( $order instanceof WC_Order ? $order : wc_get_order( $order_id ), 'failed' );
}

/**
 * pending -> cancelled with nothing paid: the shopper abandoned at the gateway,
 * the gateway never confirmed, or they cancelled from the pay page.
 *
 * @param int           $order_id Order id.
 * @param WC_Order|null $order    Order.
 */
function osa_ga4_on_order_cancelled( $order_id, $order = null ) {
	$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
	if ( $order instanceof WC_Order && ! $order->get_date_paid() ) {
		osa_ga4_send_payment_failed( $order, 'cancelled_unpaid' );
	}
}

/**
 * Measurement Protocol body for `payment_failed`. No customer data: the order
 * number, amount and gateway id only.
 *
 * @param WC_Order $order   The order.
 * @param string   $failure 'failed' or 'cancelled_unpaid'.
 * @return array<string,mixed>
 */
function osa_ga4_build_payment_failed_body( WC_Order $order, $failure ) {
	$who    = osa_ga4_order_identity( $order );
	$params = array(
		'order_id'             => (string) $order->get_order_number(),
		'value'                => (float) $order->get_total(),
		'currency'             => $order->get_currency(),
		'payment_method'       => (string) $order->get_payment_method(),
		'failure'              => (string) $failure,
		'engagement_time_msec' => 100,
	);
	if ( '' !== $who['session_id'] ) {
		$params['session_id'] = $who['session_id'];
	}
	return array(
		'client_id' => $who['client_id'],
		'events'    => array(
			array(
				'name'   => 'payment_failed',
				'params' => $params,
			),
		),
	);
}

/**
 * Send `payment_failed` for an order, at most once (marked on the order only
 * after Google answered 2xx, so a failed POST is retried on the next transition,
 * same as `purchase`).
 *
 * @param WC_Order|false|null $order   The order.
 * @param string              $failure 'failed' or 'cancelled_unpaid'.
 * @return void
 */
function osa_ga4_send_payment_failed( $order, $failure ) {
	if ( ! $order instanceof WC_Order || ! osa_ga4_enabled( 'payment_failed' ) || '' === osa_ga4_api_secret() ) {
		return;
	}
	if ( ! osa_ga4_is_checkout_order( $order ) || $order->get_meta( '_ga4_mp_payment_failed_sent' ) ) {
		return;
	}

	$resp = osa_ga4_post_mp( osa_ga4_build_payment_failed_body( $order, $failure ), false );
	if ( is_wp_error( $resp ) ) {
		$order->add_order_note( 'GA4 MP payment_failed send FAILED: ' . $resp->get_error_message() );
		return;
	}
	$code = (int) wp_remote_retrieve_response_code( $resp );
	if ( $code >= 200 && $code < 300 ) {
		$order->update_meta_data( '_ga4_mp_payment_failed_sent', current_time( 'mysql' ) );
		$order->save();
	} else {
		$order->add_order_note( 'GA4 MP payment_failed HTTP ' . $code );
	}
}

/*
 * -------------------------------------------------------------------------
 * 3) Client-side funnel events: view_item + begin_checkout.
 * -------------------------------------------------------------------------
 */

/**
 * Queue an `add_to_cart` event in the WooCommerce session when a product is added.
 *
 * Covers every add path (single-product form, archive AJAX buttons, Store API /
 * blocks) because they all fire this action server-side. The queued event is
 * printed by osa_ga4_print_funnel_event() on the next page render, then cleared.
 *
 * @param string $cart_item_key Cart item key.
 * @param int    $product_id    Product id.
 * @param int    $quantity      Quantity added.
 * @param int    $variation_id  Variation id (0 for simple products).
 * @return void
 */
function osa_ga4_queue_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id = 0 ) {
	if ( ! osa_ga4_enabled( 'add_to_cart' ) || is_user_logged_in() || ! WC()->session ) {
		return;
	}
	$product = wc_get_product( $variation_id ? $variation_id : $product_id );
	if ( ! $product instanceof WC_Product ) {
		return;
	}

	$queue = (array) WC()->session->get( 'osa_ga4_atc_queue', array() );
	if ( count( $queue ) >= 20 ) {
		return;
	}

	$sku     = $product->get_sku();
	$qty     = max( 1, (int) $quantity );
	$queue[] = array(
		'currency' => get_woocommerce_currency(),
		'value'    => (float) $product->get_price() * $qty,
		'items'    => array(
			array(
				'item_id'   => '' !== $sku ? $sku : (string) $product->get_id(),
				'item_name' => $product->get_name(),
				'price'     => (float) $product->get_price(),
				'quantity'  => $qty,
			),
		),
	);
	WC()->session->set( 'osa_ga4_atc_queue', $queue );
}

/**
 * The view_item price. view_item sits in the (page-cached) product page source
 * before the cart, so a product whose price ffl-core hides under MAP reports
 * the MAP, the same number its JSON-LD advertises. add_to_cart, begin_checkout
 * and purchase keep the real price: the shopper sees it in the cart.
 *
 * @param WC_Product $product Product.
 * @return float|null null = hidden with no MAP to advertise: send no price,
 *                    never the real one or 0.
 */
function osa_ga4_view_item_price( $product ) {
	$map = \FflCore\Catalog\MapPrice::shopper_state( $product );
	if ( ! $map ) {
		return (float) $product->get_price();
	}
	return null === $map['low'] ? null : $map['low'] / 100;
}

/**
 * Print the client-side funnel gtag events in the footer.
 *
 * Emits queued `add_to_cart` events first (they represent actions that happened
 * before this render, so they must precede a `begin_checkout` printed on the
 * same page), then the current page's `view_item` / `begin_checkout` event.
 *
 * @return void
 */
function osa_ga4_print_funnel_event() {
	if ( is_user_logged_in() || ! function_exists( 'is_product' ) ) {
		return;
	}

	$events = array();

	if ( osa_ga4_enabled( 'add_to_cart' ) && WC()->session ) {
		$queue = (array) WC()->session->get( 'osa_ga4_atc_queue', array() );
		if ( $queue ) {
			WC()->session->set( 'osa_ga4_atc_queue', array() );
			foreach ( $queue as $atc ) {
				$events[] = array( 'add_to_cart', $atc );
			}
		}
	}

	$name = '';
	$data = array();

	if ( is_product() && osa_ga4_enabled( 'view_item' ) ) {
		$product = wc_get_product( get_queried_object_id() );
		if ( $product instanceof WC_Product ) {
			$sku   = $product->get_sku();
			$price = osa_ga4_view_item_price( $product );
			$name  = 'view_item';
			$data  = array(
				'currency' => get_woocommerce_currency(),
				'value'    => $price,
				'items'    => array(
					array(
						'item_id'   => '' !== $sku ? $sku : (string) $product->get_id(),
						'item_name' => $product->get_name(),
						'price'     => $price,
						'quantity'  => 1,
					),
				),
			);
			if ( null === $price ) {
				unset( $data['value'], $data['items'][0]['price'] );
			}
		}
	} elseif ( osa_ga4_enabled( 'begin_checkout' ) && function_exists( 'is_checkout' ) && is_checkout()
		&& ! ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) )
		&& WC()->cart && ! WC()->cart->is_empty() ) {

		$items = array();
		$value = 0.0;
		foreach ( WC()->cart->get_cart() as $ci ) {
			$p = isset( $ci['data'] ) ? $ci['data'] : null;
			if ( ! $p instanceof WC_Product ) {
				continue;
			}
			$sku     = $p->get_sku();
			$qty     = (int) $ci['quantity'];
			$value  += (float) $p->get_price() * $qty;
			$items[] = array(
				'item_id'   => '' !== $sku ? $sku : (string) $p->get_id(),
				'item_name' => $p->get_name(),
				'price'     => (float) $p->get_price(),
				'quantity'  => $qty,
			);
		}
		if ( $items ) {
			$name = 'begin_checkout';
			$data = array(
				'currency' => get_woocommerce_currency(),
				'value'    => $value,
				'items'    => $items,
			);
		}
	}

	if ( '' !== $name ) {
		// begin_checkout fires on every checkout page load (a failed payment, a
		// refresh, a returning tab) -- once per browser session is the funnel step.
		$events[] = ( 'begin_checkout' === $name ) ? array( $name, $data, 'osa_ga4_bc' ) : array( $name, $data );
	}

	if ( ! $events ) {
		return;
	}

	$flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
	$js    = 'window.gtag=window.gtag||function(){(window.dataLayer=window.dataLayer||[]).push(arguments);};' . osa_ga4_once_js();
	foreach ( $events as $event ) {
		$call = sprintf( "gtag('event',%s,%s);", wp_json_encode( $event[0], $flags ), wp_json_encode( $event[1], $flags ) );
		$js  .= isset( $event[2] ) ? sprintf( 'osaGa4Once(%s)&&%s', wp_json_encode( $event[2], $flags ), $call ) : $call;
	}
	wp_print_inline_script_tag( $js );
}

/**
 * Browser-side "only once" guard, as JS source.
 *
 * `osaGa4Once(key)` is true the first time it is called for a key and false
 * after: remembered in sessionStorage across page loads, and in memory so a
 * browser that blocks or throws on storage (private mode, blocked site data)
 * still dedupes within the page instead of failing open on every call.
 *
 * @return string JS defining window.osaGa4Once (idempotent).
 */
function osa_ga4_once_js() {
	return "window.osaGa4Once=window.osaGa4Once||(function(){var m={};return function(k){if(m[k]){return false;}m[k]=1;try{if(window.sessionStorage.getItem(k)){return false;}window.sessionStorage.setItem(k,'1');}catch(e){}return true;};})();";
}

/** sessionStorage keys the checkout funnel dedupes on; cleared on the thank-you page. */
function osa_ga4_checkout_keys() {
	return array( 'osa_ga4_bc', 'osa_ga4_asi' );
}

/**
 * The checkout-page funnel script (WooCommerce Blocks / Store API checkout), as
 * JS source. Reads the cart and checkout data stores instead of the DOM:
 *
 *  - add_shipping_info, once per browser session, when the shopper has a
 *    complete shipping choice: every package has a selected rate, and either
 *    local pickup is chosen or the shipping address is complete, and, when the
 *    cart holds a firearm, an FFL (or C&R licence) is selected. ffl-core does
 *    not publish its selection to any store (its Store API data_callback is
 *    always null), so the selection is read off the `ffl-core` extensionCartUpdate
 *    request via an apiFetch middleware, seeded from the server-side session
 *    selection; a `extensions['ffl-core'].ffl` in the cart data counts too, so
 *    exposing it later needs no change here.
 *  - add_payment_info on every Place Order that passes client validation (the
 *    checkout store reaching "processing"), with payment_type = the active
 *    payment method.
 *
 * Both carry currency/value/items like begin_checkout.
 *
 * @param array $cfg fflSelected(bool) from the server session.
 * @return string JS.
 */
function osa_ga4_checkout_js( array $cfg ) {
	$js = <<<'JS'
(function(){
var C=__CFG__;
var wp=window.wp;
if(!wp||!wp.data||!wp.data.subscribe){return;}
function g(n,p){window.gtag=window.gtag||function(){(window.dataLayer=window.dataLayer||[]).push(arguments);};window.gtag('event',n,p);}
function sel(k){try{return wp.data.select(k)||null;}catch(e){return null;}}
function cartData(){var s=sel('wc/store/cart');var d=s&&s.getCartData&&s.getCartData();return d&&d.items&&d.items.length?d:null;}
function base(d,extra){
 var t=d.totals||{},div=Math.pow(10,t.currency_minor_unit==null?2:t.currency_minor_unit),items=[],value=0;
 d.items.forEach(function(it){
  var price=(it.prices&&parseInt(it.prices.price,10)||0)/div,q=+it.quantity||1;
  value+=price*q;
  items.push({item_id:it.sku||String(it.id),item_name:it.name,price:price,quantity:q});
 });
 var out={currency:t.currency_code||'USD',value:Math.round(value*100)/100,items:items};
 for(var k in extra){out[k]=extra[k];}
 return out;
}
var ffl=!!C.fflSelected;
function fflOk(d){
 var fc=window.fflCoreBlockConfig;
 if(!(fc&&fc.cartMeta&&fc.cartMeta.hasFirearm)){return true;}
 var ext=d.extensions&&d.extensions['ffl-core'];
 return ffl||!!(ext&&ext.ffl);
}
function rate(d){
 var pk=d.shippingRates||[],name='',any=false,i,j,rs,pick;
 for(i=0;i<pk.length;i++){
  rs=pk[i].shipping_rates||[];if(!rs.length){continue;}
  any=true;pick=null;
  for(j=0;j<rs.length;j++){if(rs[j].selected){pick=rs[j];}}
  if(!pick){return null;}
  name=name||pick.name||pick.rate_id||'';
 }
 return any?name:null;
}
function addr(a){return !!(a&&a.address_1&&a.city&&a.postcode&&a.country&&(a.state||a.country!=='US'));}
var shipDone=false;
function shipping(){
 if(shipDone){return;}
 var d=cartData();if(!d||!d.needsShipping){return;}
 var co=sel('wc/store/checkout'),pickup=!!(co&&co.prefersCollection&&co.prefersCollection());
 var r=rate(d);
 if(r===null||!(pickup||addr(d.shippingAddress))||!fflOk(d)){return;}
 shipDone=true;
 if(window.osaGa4Once('osa_ga4_asi')){g('add_shipping_info',base(d,{shipping_tier:r}));}
}
var wasProcessing=false;
function payment(){
 var co=sel('wc/store/checkout'),busy=!!(co&&co.isProcessing&&co.isProcessing());
 if(busy&&!wasProcessing){
  var d=cartData(),py=sel('wc/store/payment'),pm=py&&py.getActivePaymentMethod&&py.getActivePaymentMethod();
  if(d&&pm){g('add_payment_info',base(d,{payment_type:String(pm)}));}
 }
 wasProcessing=busy;
}
function tick(){try{shipping();payment();}catch(e){}}
if(wp.apiFetch&&wp.apiFetch.use){
 wp.apiFetch.use(function(o,next){
  var want=null;
  try{
   var reqs=(o&&o.path&&/\/batch/.test(o.path)&&o.data&&o.data.requests)||[o];
   reqs.forEach(function(r){
    var path=(r&&(r.path||r.url))||'',data=r&&(r.data||r.body);
    if(/cart\/extensions/.test(path)&&data&&data.namespace==='ffl-core'){want=!!(data.data&&data.data.ffl);}
   });
  }catch(e){}
  var p=next(o);
  if(want!==null&&p&&p.then){p.then(function(){ffl=want;tick();},function(){});}
  return p;
 });
}
wp.data.subscribe(tick);
window.addEventListener('load',function(){setTimeout(tick,1500);});
tick();
})();
JS;
	return str_replace( '__CFG__', wp_json_encode( $cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ), osa_ga4_once_js() . $js );
}

/**
 * Print the checkout funnel script on the checkout page (not the thank-you
 * page, where it instead lets the next checkout in this tab count again).
 *
 * @return void
 */
function osa_ga4_print_checkout_events() {
	if ( is_user_logged_in() || ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
		return;
	}
	if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
		wp_print_inline_script_tag( "try{" . implode( '', array_map( function ( $k ) { return "sessionStorage.removeItem('" . $k . "');"; }, osa_ga4_checkout_keys() ) ) . "}catch(e){}" );
		return;
	}
	if ( ! osa_ga4_enabled( 'checkout_events' ) ) {
		return;
	}
	$ffl = ( function_exists( 'WC' ) && WC()->session ) ? WC()->session->get( 'ffl_core_selection' ) : null;
	wp_print_inline_script_tag( osa_ga4_checkout_js( array( 'fflSelected' => ! empty( $ffl ) ) ) );
}

/*
 * -------------------------------------------------------------------------
 * 4) Admin: settings + status page (OpenGunstore submenu).
 * -------------------------------------------------------------------------
 */

/**
 * Register the OpenGunstore → GA4 Ecommerce submenu page.
 *
 * @return void
 */
function osa_ga4_admin_menu() {
	add_submenu_page(
		\FflCore\SettingsPage::PAGE_SLUG,
		'GA4 Ecommerce',
		'GA4 Ecommerce',
		'manage_woocommerce',
		'osa-ga4-ecommerce',
		'osa_ga4_render_settings_page'
	);
}

/**
 * Register the settings option and its sanitizer.
 *
 * @return void
 */
function osa_ga4_register_settings() {
	register_setting(
		'osa_ga4_group',
		'osa_ga4_settings',
		array( 'sanitize_callback' => 'osa_ga4_sanitize_settings' )
	);
}

/**
 * Let `manage_woocommerce` users save the settings form.
 *
 * The form posts to options.php, which requires `manage_options` by default —
 * but the settings page itself is exposed to shop managers.
 *
 * @return string Capability required to save this option group.
 */
function osa_ga4_option_page_capability() {
	return 'manage_woocommerce';
}

/**
 * Sanitize the settings array submitted from the settings form.
 *
 * @param array<string,string> $input Raw submitted settings.
 * @return array<string,string> Clean settings to persist.
 */
function osa_ga4_sanitize_settings( $input ) {
	$current = osa_ga4_settings();
	$out     = array();

	// API secret: blank submission keeps the existing value (so we don't wipe it).
	if ( isset( $input['api_secret'] ) && '' !== trim( $input['api_secret'] ) ) {
		$out['api_secret'] = sanitize_text_field( $input['api_secret'] );
	} else {
		$out['api_secret'] = $current['api_secret'];
	}

	// Measurement ID: accept only a GA4-style "G-XXXX" id. Anything else (e.g. a browser-autofilled
	// login email) is stored empty, so the code falls back to the OSA_GA4_MEASUREMENT_ID constant.
	$mid                   = isset( $input['measurement_id'] ) ? sanitize_text_field( $input['measurement_id'] ) : '';
	$out['measurement_id'] = preg_match( '/^G-[A-Z0-9]+$/i', $mid ) ? strtoupper( $mid ) : '';

	$out['server_purchase'] = empty( $input['server_purchase'] ) ? '0' : '1';
	$out['view_item']       = empty( $input['view_item'] ) ? '0' : '1';
	$out['add_to_cart']     = empty( $input['add_to_cart'] ) ? '0' : '1';
	$out['begin_checkout']  = empty( $input['begin_checkout'] ) ? '0' : '1';
	$out['checkout_events'] = empty( $input['checkout_events'] ) ? '0' : '1';
	$out['payment_failed']  = empty( $input['payment_failed'] ) ? '0' : '1';

	return $out;
}

/**
 * Handle the "Send test event" button (admin-post).
 *
 * Validates a sample purchase payload against the debug endpoint (no data
 * written) and sends a harmless `osa_debug_ping` event to confirm live
 * ingestion, then redirects back to the settings page.
 *
 * @return void
 */
function osa_ga4_handle_test() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( 'Insufficient permissions.' );
	}
	check_admin_referer( 'osa_ga4_test' );

	$result = array(
		'validation' => '',
		'ping'       => '',
	);

	/*
	 * 1) Validate real purchase payloads against the debug endpoint (no data
	 * written). Sample one order of each shape: buyers who had a GA cookie, and
	 * buyers who did not (those carry WooCommerce's attribution as source/medium
	 * instead, and that is the payload worth watching for validation messages).
	 */
	$orders = function_exists( 'wc_get_orders' )
		? wc_get_orders(
			array(
				'limit'   => 20,
				'orderby' => 'date',
				'order'   => 'DESC',
			)
		)
		: array();

	$samples = array();
	foreach ( $orders as $sample ) {
		if ( ! $sample instanceof WC_Order ) {
			continue;
		}
		$shape = '' === (string) $sample->get_meta( '_ga4_client_id' ) ? 'no GA cookie' : 'with GA cookie';
		if ( ! isset( $samples[ $shape ] ) ) {
			$samples[ $shape ] = $sample;
		}
	}

	if ( $samples ) {
		$lines = array();
		foreach ( $samples as $shape => $sample ) {
			$resp    = osa_ga4_post_mp( osa_ga4_build_purchase_body( $sample ), true );
			$lines[] = sprintf(
				'#%s (%s): %s',
				$sample->get_order_number(),
				$shape,
				is_wp_error( $resp ) ? ( 'ERROR: ' . $resp->get_error_message() ) : wp_remote_retrieve_body( $resp )
			);
		}
		$result['validation'] = implode( "\n\n", $lines );
	} else {
		$result['validation'] = 'No order available to sample.';
	}

	// 2) Send a harmless custom event to confirm live ingestion (shows in Realtime).
	$ping           = osa_ga4_post_mp(
		array(
			'client_id' => 'osa-test.' . time(),
			'events'    => array(
				array(
					'name'   => 'osa_debug_ping',
					'params' => array( 'engagement_time_msec' => 100 ),
				),
			),
		),
		false
	);
	$result['ping'] = is_wp_error( $ping ) ? ( 'ERROR: ' . $ping->get_error_message() ) : ( 'HTTP ' . wp_remote_retrieve_response_code( $ping ) );

	set_transient( 'osa_ga4_test_result', $result, 120 );
	wp_safe_redirect( admin_url( 'admin.php?page=osa-ga4-ecommerce&tested=1' ) );
	exit;
}

/**
 * Render the settings + status page.
 *
 * @return void
 */
function osa_ga4_render_settings_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$s            = osa_ga4_settings();
	$mid          = osa_ga4_measurement_id();
	$secret_set   = '' !== osa_ga4_api_secret();
	$const_secret = defined( 'OSA_GA4_MP_API_SECRET' ) && OSA_GA4_MP_API_SECRET;
	$last         = (string) get_option( 'osa_ga4_last_purchase', '' );
	$count        = (int) get_option( 'osa_ga4_purchase_count', 0 );
	$test         = get_transient( 'osa_ga4_test_result' );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag; the transient was set by a nonce-checked handler.
	if ( isset( $_GET['tested'] ) ) {
		delete_transient( 'osa_ga4_test_result' );
	}
	$yes = '<span style="color:#1a7f37;font-weight:600">&#10003;</span>';
	$no  = '<span style="color:#b32d2e;font-weight:600">&#10007;</span>';
	?>
	<div class="wrap">
		<h1>GA4 Ecommerce</h1>
		<p>Server-side <code>purchase</code> (Measurement Protocol) + client-side <code>view_item</code> / <code>add_to_cart</code> / <code>begin_checkout</code>. Client-side <code>purchase</code> is left to Site Kit; the server-side purchase de-dupes via <code>transaction_id</code>.</p>

		<h2 class="title">Status</h2>
		<table class="widefat striped" style="max-width:720px">
			<tbody>
				<tr><td style="width:280px"><strong>Measurement ID</strong></td><td><code><?php echo esc_html( $mid ? $mid : '(none)' ); ?></code></td></tr>
				<tr><td><strong>API secret configured</strong></td><td><?php echo wp_kses_post( $secret_set ? $yes . ( $const_secret ? ' <em>(from wp-config constant)</em>' : ' <em>(from settings)</em>' ) : $no . ' &mdash; server-side purchase is dormant' ); ?></td></tr>
				<tr><td><strong>Server-side purchase</strong></td><td><?php echo wp_kses_post( osa_ga4_enabled( 'server_purchase' ) ? $yes . ' enabled' : $no . ' disabled' ); ?></td></tr>
				<tr><td><strong>view_item / add_to_cart / begin_checkout</strong></td><td><?php echo wp_kses_post( ( osa_ga4_enabled( 'view_item' ) ? $yes : $no ) . ' / ' . ( osa_ga4_enabled( 'add_to_cart' ) ? $yes : $no ) . ' / ' . ( osa_ga4_enabled( 'begin_checkout' ) ? $yes : $no ) ); ?></td></tr>
				<tr><td><strong>add_shipping_info &amp; add_payment_info / payment_failed</strong></td><td><?php echo wp_kses_post( ( osa_ga4_enabled( 'checkout_events' ) ? $yes : $no ) . ' / ' . ( osa_ga4_enabled( 'payment_failed' ) ? $yes : $no ) ); ?></td></tr>
				<tr><td><strong>Purchases sent (server-side)</strong></td><td><?php echo esc_html( (string) $count ); ?></td></tr>
				<tr><td><strong>Last purchase sent</strong></td><td><?php echo $last ? esc_html( $last ) : '&mdash;'; ?></td></tr>
			</tbody>
		</table>

		<?php if ( $test && isset( $_GET['tested'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag. ?>
			<h3>Test result</h3>
			<table class="widefat" style="max-width:720px">
				<tr><td style="width:280px"><strong>Purchase payload validation</strong><br><small>(debug endpoint, no data written)</small></td><td><pre style="white-space:pre-wrap;margin:0"><?php echo esc_html( $test['validation'] ); ?></pre></td></tr>
				<tr><td><strong>Realtime ping (osa_debug_ping)</strong></td><td><?php echo esc_html( $test['ping'] ); ?> &mdash; check GA4 &rarr; Reports &rarr; Realtime</td></tr>
			</table>
		<?php endif; ?>

		<h2 class="title">Settings</h2>
		<form method="post" action="options.php" autocomplete="off">
			<?php settings_fields( 'osa_ga4_group' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="osa_ga4_secret">Measurement Protocol API secret</label></th>
					<td>
						<?php if ( $const_secret ) : ?>
							<input type="text" id="osa_ga4_secret" class="regular-text" value="" placeholder="Set via wp-config constant" disabled />
							<p class="description">Currently provided by the <code>OSA_GA4_MP_API_SECRET</code> constant in wp-config.php. Remove the constant to manage it here.</p>
						<?php else : ?>
							<input type="password" id="osa_ga4_secret" name="osa_ga4_settings[api_secret]" class="regular-text" value="" placeholder="<?php echo $secret_set ? '•••••• (saved — leave blank to keep)' : 'paste secret'; ?>" autocomplete="off" />
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="osa_ga4_mid">Measurement ID</label></th>
					<td>
						<input type="text" id="osa_ga4_mid" name="osa_ga4_settings[measurement_id]" class="regular-text" value="<?php echo esc_attr( $s['measurement_id'] ); ?>" placeholder="<?php echo esc_attr( defined( 'OSA_GA4_MEASUREMENT_ID' ) ? OSA_GA4_MEASUREMENT_ID : 'G-XXXXXXXX' ); ?>" autocomplete="off" autocapitalize="off" spellcheck="false" />
					</td>
				</tr>
				<tr>
					<th scope="row">Events</th>
					<td>
						<label><input type="checkbox" name="osa_ga4_settings[server_purchase]" value="1" <?php checked( osa_ga4_enabled( 'server_purchase' ) ); ?> /> Server-side <code>purchase</code></label><br>
						<label><input type="checkbox" name="osa_ga4_settings[view_item]" value="1" <?php checked( osa_ga4_enabled( 'view_item' ) ); ?> /> <code>view_item</code> (product pages)</label><br>
						<label><input type="checkbox" name="osa_ga4_settings[add_to_cart]" value="1" <?php checked( osa_ga4_enabled( 'add_to_cart' ) ); ?> /> <code>add_to_cart</code> (all add-to-cart actions)</label><br>
						<label><input type="checkbox" name="osa_ga4_settings[begin_checkout]" value="1" <?php checked( osa_ga4_enabled( 'begin_checkout' ) ); ?> /> <code>begin_checkout</code> (checkout page, once per browser session)</label><br>
						<label><input type="checkbox" name="osa_ga4_settings[checkout_events]" value="1" <?php checked( osa_ga4_enabled( 'checkout_events' ) ); ?> /> <code>add_shipping_info</code> / <code>add_payment_info</code> (checkout page)</label><br>
						<label><input type="checkbox" name="osa_ga4_settings[payment_failed]" value="1" <?php checked( osa_ga4_enabled( 'payment_failed' ) ); ?> /> Server-side <code>payment_failed</code> (order failed, or cancelled unpaid)</label>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Save settings' ); ?>
		</form>

		<h2 class="title">Test</h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="osa_ga4_test" />
			<?php wp_nonce_field( 'osa_ga4_test' ); ?>
			<p>Validates the purchase payload and sends a harmless <code>osa_debug_ping</code> event you can watch land in GA4 Realtime.</p>
			<?php submit_button( 'Send test event', 'secondary', 'submit', false ); ?>
		</form>
	</div>
	<?php
}

/**
 * GA4 list attribution for the on-page discovery modules.
 *
 * The theme marks each module container with data-osa-list="<list_id>"
 * (same_floor, comparable_oos, mobile_strip, recently_viewed) and every
 * product card inside carries data-pid / data-pname. One view_item_list
 * fires per rendered list (a MutationObserver catches the client-injected
 * recently-viewed strip) and select_item fires on card clicks via a
 * delegated capture listener.
 */
function osa_ga4_print_list_tracking() {
	if ( is_admin() || ! osa_ga4_measurement_id() ) {
		return;
	}
	?>
<script id="osa-ga4-lists">
(function(){
	window.gtag=window.gtag||function(){(window.dataLayer=window.dataLayer||[]).push(arguments);};
	function items(el){
		var out=[];
		el.querySelectorAll('[data-pid]').forEach(function(a,i){
			out.push({item_id:String(a.getAttribute('data-pid')),item_name:a.getAttribute('data-pname')||'',index:i});
		});
		return out;
	}
	function scan(){
		document.querySelectorAll('[data-osa-list]:not([data-osa-seen])').forEach(function(el){
			el.setAttribute('data-osa-seen','1');
			var it=items(el);
			if(it.length){
				gtag('event','view_item_list',{item_list_id:el.getAttribute('data-osa-list'),items:it});
			}
		});
	}
	scan();
	if(window.MutationObserver&&document.body){
		new MutationObserver(scan).observe(document.body,{childList:true,subtree:true});
	}
	document.addEventListener('click',function(e){
		var a=e.target&&e.target.closest?e.target.closest('[data-pid]'):null;
		if(!a){return;}
		var list=a.closest('[data-osa-list]');
		if(!list){return;}
		gtag('event','select_item',{item_list_id:list.getAttribute('data-osa-list'),items:[{item_id:String(a.getAttribute('data-pid')),item_name:a.getAttribute('data-pname')||''}]});
	},true);
})();
</script>
	<?php
}

/** The hooks. Plugin::boot() calls this while the module runs. */
function osa_ga4_register() {
	add_action( 'woocommerce_checkout_order_processed', 'osa_ga4_capture_ids', 10, 1 );
	add_action( 'woocommerce_store_api_checkout_order_processed', 'osa_ga4_capture_ids', 10, 1 );
	add_action( 'woocommerce_payment_complete', 'osa_ga4_queue_purchase', 20, 1 );
	add_action( 'woocommerce_order_status_processing', 'osa_ga4_queue_purchase', 20, 1 );
	add_action( 'woocommerce_order_status_completed', 'osa_ga4_queue_purchase', 20, 1 );
	add_action( 'osa_ga4_send_purchase', 'osa_ga4_send_purchase', 10, 1 );
	add_action( 'woocommerce_order_status_failed', 'osa_ga4_on_order_failed', 20, 2 );
	add_action( 'woocommerce_order_status_pending_to_cancelled', 'osa_ga4_on_order_cancelled', 20, 2 );
	add_action( 'woocommerce_add_to_cart', 'osa_ga4_queue_add_to_cart', 10, 4 );
	add_action( 'wp_footer', 'osa_ga4_print_funnel_event', 99 );
	add_action( 'wp_footer', 'osa_ga4_print_checkout_events', 100 );
	add_action( 'admin_menu', 'osa_ga4_admin_menu', 11 ); // after the OpenGunstore menu exists (10).
	add_action( 'admin_init', 'osa_ga4_register_settings' );
	add_filter( 'option_page_capability_osa_ga4_group', 'osa_ga4_option_page_capability' );
	add_action( 'admin_post_osa_ga4_test', 'osa_ga4_handle_test' );
	add_action( 'wp_footer', 'osa_ga4_print_list_tracking', 99 );
}
