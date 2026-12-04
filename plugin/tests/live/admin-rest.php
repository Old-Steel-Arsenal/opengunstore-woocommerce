<?php
/**
 * Live check: the admin REST routes (opengunstore/v1/admin/*) and the Needs
 * attention counts on a real WordPress + WooCommerce, with real orders.
 *
 * Not part of the PHPUnit suite. Run on a local site (wp-env), once with HPOS on
 * and once with the posts order store:
 *
 *   wp eval-file admin-rest.php
 *
 * Creates two products, ten orders and three users, checks, then deletes all of
 * them. Prints one line per check and exits non-zero on any failure.
 */

$failures = 0;
$check    = static function ( string $label, bool $ok, string $detail = '' ) use ( &$failures ) {
	if ( ! $ok ) {
		++$failures;
	}
	WP_CLI::line( ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( '' !== $detail ? "  [$detail]" : '' ) );
};

$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
WP_CLI::line( 'order store: ' . ( $hpos ? 'HPOS' : 'posts' ) );

$made_users = array();
$user       = static function ( string $role ) use ( &$made_users ): int {
	$id           = wp_insert_user( array( 'user_login' => 'ogs-live-' . $role . '-' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => $role ) );
	$made_users[] = $id;
	return (int) $id;
};
$call = static function ( int $user_id, string $method, string $path, $body = null, bool $nonce = true ) {
	wp_set_current_user( $user_id );
	$request = new WP_REST_Request( $method, '/opengunstore/v1/admin' . $path );
	if ( $nonce ) {
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
	}
	if ( null !== $body ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
	}
	return rest_do_request( $request );
};

$admin   = $user( 'administrator' );
$manager = $user( 'shop_manager' );
$editor  = $user( 'editor' );

// ── permissions ─────────────────────────────────────────────────────────
foreach ( array( '/settings', '/status', '/modules' ) as $path ) {
	$check( "GET $path as shop_manager -> 200", 200 === $call( $manager, 'GET', $path )->get_status() );
	$check( "GET $path as editor -> 403", 403 === $call( $editor, 'GET', $path )->get_status() );
	$check( "GET $path as administrator without nonce -> 403", 403 === $call( $admin, 'GET', $path, null, false )->get_status() );
}
$check( 'POST test/pos as shop_manager -> 403', 403 === $call( $manager, 'POST', '/test/pos' )->get_status() );
$check( 'POST data-service key as shop_manager -> 403', 403 === $call( $manager, 'POST', '/settings', array( 'values' => array( 'ffl_core_api_hmac_secret' => str_repeat( 'k', 20 ) ) ) )->get_status() );

// ── secrets ─────────────────────────────────────────────────────────────
$pos_before = get_option( 'ffl_core_dropship_pos' );
$key_before = get_option( 'ffl_core_api_hmac_secret' );
$json       = wp_json_encode( $call( $admin, 'GET', '/settings' )->get_data() );
foreach ( array_filter( array( (string) $key_before, (string) ( $pos_before['api_secret'] ?? '' ), (string) ( $pos_before['webhook_secret'] ?? '' ), (string) ( $pos_before['api_key'] ?? '' ) ) ) as $secret ) {
	$check( 'GET /settings does not contain a stored secret', ! str_contains( $json, $secret ) );
}
$call( $admin, 'POST', '/settings', array( 'values' => array( 'ffl_core_api_hmac_secret' => '', 'ffl_core_dropship_pos' => array( 'api_key' => '', 'api_secret' => '' ) ) ) );
$check( 'blank secrets keep the stored ones', get_option( 'ffl_core_api_hmac_secret' ) === $key_before && get_option( 'ffl_core_dropship_pos' ) === $pos_before );

$bad = $call( $admin, 'POST', '/settings', array( 'values' => array( 'ffl_core_in_store_pickup_license' => '12-345' ) ) );
$check( 'an invalid FFL number is a 400 naming the field', 400 === $bad->get_status() && isset( $bad->get_data()['data']['errors']['ffl_core_in_store_pickup_license'] ) );

// ── needs attention, against real orders ────────────────────────────────
$made_posts = array();
$product    = static function ( string $name, bool $firearm ) use ( &$made_posts ): WC_Product {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_regular_price( '10' );
	if ( $firearm ) {
		$p->update_meta_data( '_firearm_product', 'yes' );
	}
	$p->save();
	$made_posts[] = $p->get_id();
	return $p;
};
$gun  = $product( 'Live check pistol', true );
$case = $product( 'Live check case', false );

$made_orders = array();
$order       = static function ( array $lines, string $status, array $meta, array $serials = array(), string $completed = '' ) use ( &$made_orders ): int {
	$o = wc_create_order();
	foreach ( $lines as list( $p, $qty ) ) {
		$o->add_product( $p, $qty );
	}
	foreach ( $meta as $k => $v ) {
		$o->update_meta_data( $k, $v );
	}
	$o->save();
	foreach ( $o->get_items() as $item ) {
		if ( isset( $serials[ $item->get_product_id() ] ) ) {
			wc_update_order_item_meta( $item->get_id(), 'firearm_serials', $serials[ $item->get_product_id() ] );
		}
	}
	$o->set_status( $status );
	$o->save();
	if ( '' !== $completed ) {
		$o->set_date_completed( strtotime( $completed ) );
		$o->save();
	}
	$made_orders[] = $o->get_id();
	return $o->get_id();
};
remove_all_actions( 'woocommerce_order_status_changed' ); // no emails, no POS events from test orders.
$ffl_items = array( array( 'product_id' => $gun->get_id(), 'qty' => 1 ) );
$expect    = array(
	'no_ffl'  => array(
		$order( array( array( $gun, 1 ) ), 'processing', array( '_ffl_shipment_items' => $ffl_items, 'ffl_core_ffl_state' => 'none' ) ),
		$order( array( array( $gun, 1 ), array( $case, 1 ) ), 'on-hold', array( '_ffl_shipment_items' => $ffl_items, 'ffl_core_ffl_state' => 'none' ) ),
	),
	'serials' => array(
		$order( array( array( $gun, 2 ) ), 'completed', array( 'ffl_core_ffl_state' => 'ffl' ), array( $gun->get_id() => array( 'LIVE-1' ) ), '-10 days' ),
	),
	'copy'    => array(
		$order( array( array( $gun, 1 ) ), 'processing', array( '_ffl_shipment_items' => $ffl_items, '_shipping_fflno' => '9-87-654-01-2B-54321', 'ffl_core_ffl_state' => 'ffl' ) ),
	),
);
// Each of these is one condition short of its kind.
$pickup_was = get_option( 'ffl_core_in_store_pickup_license', false );
update_option( 'ffl_core_in_store_pickup_license', '1-23-456-78-9A-12345' );
$order( array( array( $gun, 1 ) ), 'processing', array( '_ffl_shipment_items' => $ffl_items, '_shipping_fflno' => '1-23-456-78-9a-12345', 'ffl_core_ffl_state' => 'ffl' ) ); // in-store pickup: no copy asked
$order( array( array( $gun, 2 ) ), 'completed', array( '_shipping_fflno' => '123456789A12345', 'ffl_core_ffl_state' => 'ffl' ), array(), '-3 days' ); // in-store pickup: no serials asked
$lanes_order = $order( array( array( $gun, 1 ) ), 'completed', array( 'ffl_core_ffl_state' => 'ffl' ), array(), '-3 days' ); // a distributor shipped the gun
$o           = wc_get_order( $lanes_order );
$o->update_meta_data( '_osa_lanes', wp_json_encode( array_fill_keys( array_keys( $o->get_items() ), 'direct' ) ) );
$o->save();
$order( array( array( $case, 1 ) ), 'processing', array( '_ffl_shipment_items' => array(), 'ffl_core_ffl_state' => 'none' ) );             // nothing needs an FFL
$order( array( array( $gun, 1 ) ), 'completed', array(), array( $gun->get_id() => array( 'LIVE-2' ) ), '-5 days' );                       // serials full
$order( array( array( $gun, 1 ) ), 'completed', array(), array(), '-120 days' );                                                          // too old
$order( array( array( $gun, 1 ) ), 'processing', array( '_shipping_fflno' => '9-87-654-03-2B-54322', '_shipping_ffl_is_cr' => 'yes', 'ffl_core_uploaded_documents' => array( array( 'doc_type' => 'cr_license', 'filename' => 'cr_license_x.pdf' ) ) ) ); // C&R upload is the copy

foreach ( $expect as $kind => $ids ) {
	$found = array_values( array_intersect( \FflCore\Attention::ids( $kind ), $made_orders ) );
	sort( $ids );
	$check( "Needs attention $kind = the expected orders", $found === $ids, wp_json_encode( $found ) . ' vs ' . wp_json_encode( $ids ) );
}

delete_transient( \FflCore\Attention::TRANSIENT );
$status = $call( $manager, 'GET', '/status' )->get_data();
foreach ( $expect as $kind => $ids ) {
	$check( "GET /status counts $kind at least " . count( $ids ), $status['attention'][ $kind ]['count'] >= count( $ids ) );
	$check( "GET /status links $kind to the orders list", str_contains( $status['attention'][ $kind ]['url'], 'ogs_attention=' . $kind ) );
}

// ── the old Dropship Settings address ───────────────────────────────────
$check( 'ffl-dropship-settings forwards to Settings › Connection', str_ends_with( \FflCore\SettingsPage::connection_url(), 'admin.php?page=ffl-core-settings&tab=connection' ) );

// ── clean up ────────────────────────────────────────────────────────────
foreach ( $made_orders as $id ) {
	$o = wc_get_order( $id );
	if ( $o ) {
		$o->delete( true );
	}
}
foreach ( $made_posts as $id ) {
	wp_delete_post( $id, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( $made_users as $id ) {
	wp_delete_user( $id );
}
delete_transient( \FflCore\Attention::TRANSIENT );
false === $pickup_was ? delete_option( 'ffl_core_in_store_pickup_license' ) : update_option( 'ffl_core_in_store_pickup_license', $pickup_was );

WP_CLI::line( $failures ? "$failures FAILED" : 'ALL PASS' );
if ( $failures ) {
	exit( 1 );
}
