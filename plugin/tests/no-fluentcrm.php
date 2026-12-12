<?php
/**
 * The shop without FluentCRM, connected to a POS: the real boot(), then the
 * real signup handler, the emails' gates, the two POS routes and the old
 * unsubscribe links, against a small fake WordPress. Then FluentCRM appears
 * (its API declared at runtime) for what must hold while it is still there: a
 * model alert reports the subscription too, and the "sent by the POS" switches
 * stop the site's own welcome and digest.
 *
 * NoFluentCrmTest runs this file in its own process (FluentCRM's absence cannot
 * be undone in a shared one) and turns every check() into one PHPUnit case.
 *
 *   php tests/no-fluentcrm.php   (prints the results as JSON)
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

function is_admin(): bool { return false; }
function did_action( $hook ): int { return 'woocommerce_blocks_loaded' === $hook ? 1 : 0; }
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function woocommerce_store_api_register_endpoint_data( $args ): void {}
function woocommerce_store_api_register_update_callback( $args ): void {}
function add_shortcode( $tag, $callback ): void { $GLOBALS['__ffl_test_hooks'][ 'shortcode:' . $tag ][] = array( 'callback' => $callback ); }
eval( 'namespace Automattic\WooCommerce\Blocks\Integrations; interface IntegrationInterface {}' );
eval( 'final class WooCommerce {}' );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'OSA_CAPTURE_NEW_PER_HOUR', 3 );   // small, so the site-wide ceiling is reachable here
define( 'OSA_NA_UNSENT_KEEP', 4 );        // small, so the cap on a queue nothing drains is reachable here
define( 'OSA_NA_AUTO_SEND', true );        // the digest timer switched on: still never armed without FluentCRM

/** The filters boot() registered, run as WordPress runs them (the coupon's terms arrive through one). */
function apply_filters( $tag, $value, ...$args ) {
	$rows = $GLOBALS['__ffl_test_hooks'][ $tag ] ?? array();
	usort( $rows, static fn( $a, $b ) => $a['priority'] <=> $b['priority'] );
	foreach ( $rows as $row ) {
		$value = call_user_func_array( $row['callback'], array_slice( array_merge( array( $value ), $args ), 0, max( 1, $row['accepted_args'] ) ) );
	}
	return $value;
}
ini_set( 'error_log', '/dev/null' ); // the modules' own log lines; PHP's errors still reach stderr.

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/stubs/action-scheduler.php';
require_once __DIR__ . '/RateLimitDb.php';
foreach ( spl_autoload_functions() as $ffl_loader ) {
	spl_autoload_unregister( $ffl_loader ); // as in WordPress: a class boot() did not load is a fatal.
}

define( 'FFL_CORE_VERSION', 'test' );
define( 'FFL_CORE_FILE', dirname( __DIR__ ) . '/opengunstore/opengunstore.php' );
define( 'FFL_CORE_DIR', dirname( __DIR__ ) . '/opengunstore/' );
define( 'FFL_CORE_URL', 'https://example.test/wp-content/plugins/opengunstore/' );

// --- The fake WordPress the handlers below need beyond tests/bootstrap.php ---
$GLOBALS['wpdb']       = new \FflCore\Tests\RateLimitDb();
$GLOBALS['nf_cron']    = array();  // hook => [ args… ] scheduled
$GLOBALS['nf_mail']    = array();
$GLOBALS['nf_referer'] = 'https://example.test/firearms/sks/';
function wp_next_scheduled( $hook, $args = array() ) { return isset( $GLOBALS['nf_cron'][ $hook ] ) ? 1 : false; }
function wp_schedule_single_event( $ts, $hook, $args = array() ) { $GLOBALS['nf_cron'][ $hook ][] = $args; return true; }
function wp_schedule_event( $ts, $recurrence, $hook, $args = array() ) { $GLOBALS['nf_cron'][ $hook ][] = $args; return true; }
function wp_clear_scheduled_hook( $hook, $args = array() ) { unset( $GLOBALS['nf_cron'][ $hook ] ); return 1; }
function wp_mail( $to, $subject, $body, $headers = '' ) { $GLOBALS['nf_mail'][] = array( $to, $subject ); return true; }
function wp_get_referer() { return $GLOBALS['nf_referer']; }
function wp_parse_id_list( $list ) { return array_values( array_unique( array_filter( array_map( 'absint', (array) $list ) ) ) ); }
function absint( $v ) { return abs( (int) $v ); }
function wc_get_product( $id ) { return $GLOBALS['nf_products'][ (int) $id ] ?? false; }
function wc_get_product_terms( $id, $tax, $args = array() ) { return $GLOBALS['nf_models'][ (int) $id ] ?? array(); }
function wc_get_page_permalink( $page ) { return 'shop' === $page ? 'https://example.test/shop/' : ''; }
function wc_placeholder_img_src( $size = '' ) { return 'https://example.test/placeholder.png'; }
function image_get_intermediate_size( $id, $size ) { return false; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['ffl_test_post_meta'][ $id ][ $key ] = $value; return true; }
function get_post_field( $field, $id ) { return 'post_title' === $field ? ( $GLOBALS['nf_coupon_codes'][ (int) $id ] ?? '' ) : ''; }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function is_ssl(): bool { return true; }
function wp_get_environment_type(): string { return 'production'; }
function rest_authorization_required_code(): int { return 401; }
function rest_get_url_prefix(): string { return 'wp-json'; }
function nocache_headers(): void {}
function wp_safe_redirect( $location, $status = 302 ) { throw new RuntimeException( $status . ' ' . $location ); }
/** The signup coupon's two lookups (by address, by mailbox), over the coupons minted here; case-blind, as MySQL compares. */
function get_posts( $args ) {
	$ids = array();
	foreach ( $GLOBALS['nf_coupon_codes'] ?? array() as $id => $code ) {
		foreach ( (array) ( $args['meta_query'] ?? array() ) as $clause ) {
			if ( 0 === strcasecmp( (string) ( $GLOBALS['ffl_test_post_meta'][ $id ][ $clause['key'] ] ?? "\0" ), (string) ( $clause['value'] ?? '' ) ) ) {
				$ids[] = $id;
			}
		}
	}
	rsort( $ids );
	return array_slice( $ids, 0, max( 1, (int) ( $args['numberposts'] ?? 1 ) ) );
}
function wc_get_coupon_id_by_code( $code ) {
	$found = array_search( strtolower( (string) $code ), array_map( 'strtolower', $GLOBALS['nf_coupon_codes'] ?? array() ), true );
	return false === $found ? 0 : (int) $found;
}
final class NfDate { public function __construct( private int $ts ) {} public function getTimestamp(): int { return $this->ts; } }
/** Just enough of WC_Coupon: what the signup coupon writes and osa_na_coupon_info() reads back. */
final class WC_Coupon {
	public static array $saved = array(); // id => fields
	private array $f = array( 'code' => '', 'discount_type' => 'fixed_cart', 'amount' => 0, 'minimum_amount' => 0, 'date_expires' => null, 'excluded_product_ids' => array(), 'usage_count' => 0, 'usage_limit' => 0, 'exclude_sale_items' => false, 'excluded_product_categories' => array() );
	private int $id = 0;
	public function __construct( $id = 0 ) {
		if ( $id ) {
			$this->id = (int) $id;
			$this->f  = self::$saved[ $this->id ];
		}
	}
	public function __call( $name, $args ) {
		if ( str_starts_with( $name, 'set_' ) ) {
			$this->f[ substr( $name, 4 ) ] = $args[0];
			return null;
		}
		return $this->f[ substr( $name, 4 ) ] ?? null;
	}
	public function get_code() { return strtolower( (string) $this->f['code'] ); }
	public function get_date_expires() { return $this->f['date_expires'] ? new NfDate( (int) $this->f['date_expires'] ) : null; }
	public function save() {
		$this->id                                  = $this->id ?: 900 + count( self::$saved );
		self::$saved[ $this->id ]                  = $this->f;
		$GLOBALS['nf_coupon_codes'][ $this->id ]   = $this->get_code();
		return $this->id;
	}
}
final class NfProduct extends WC_Product {
	public array $meta = array();
	public function __construct( private int $id, private string $price, private string $name = '', private string $sku = '', private bool $stock = true, private int $image = 0 ) {}
	public function get_id() { return $this->id; }
	public function get_name() { return $this->name; }
	public function get_sku() { return $this->sku; }
	public function get_price() { return $this->price; }
	public function get_image_id() { return $this->image; }
	public function is_in_stock() { return $this->stock; }
	public function is_on_sale() { return false; }
	public function is_type( $t ) { return false; }
	public function get_parent_id() { return 0; }
	public function get_meta( $k, $single = true ) { return $this->meta[ $k ] ?? ''; }
}

// --- The store: connected to a POS, no FluentCRM, the marketing values set ---
$GLOBALS['__ffl_test_options'] = array(
	'ffl_core_dropship_pos'        => array( 'base_url' => 'https://pos.example.com', 'api_key' => 'k', 'api_secret' => 's' ),
	'ffl_core_growth_brand'        => array( 'from' => 'shop@example.com' ),
	'ffl_core_signup_coupon_terms' => array( 'amount' => 20, 'minimum' => 100, 'days' => 3 ),
);
$GLOBALS['osa_bc'] = array(
	'theme_mods'    => array( 'osa_model_links' => "Mosin-Nagant | /firearms/mosin-nagant/ | | m91-30,m44\nSKS Rifles | /firearms/sks/ | | type-56" ),
	'permalinks'    => array( 301 => 'https://example.test/product/m44/', 302 => 'https://example.test/product/sks/' ),
	'post_statuses' => array( 301 => 'publish', 302 => 'publish', 303 => 'publish', 304 => 'draft', 305 => 'publish', 306 => 'publish' ),
	'attachments'   => array( 9 => array( 'url' => 'https://example.test/m44.jpg' ) ),
);

$GLOBALS['checks'] = array();
function check( $label, $got, $want ) {
	$GLOBALS['checks'][] = array( 'label' => $label, 'ok' => $got === $want, 'got' => var_export( $got, true ), 'want' => var_export( $want, true ) );
}
/** The events queued since the last call, as [ type, data ]. */
function nf_events(): array {
	$out = array();
	foreach ( $GLOBALS['__ffl_test_as']['enqueued'] ?? array() as $row ) {
		$out[] = array( $row['args'][0]['type'], $row['args'][0]['data'] );
	}
	$GLOBALS['__ffl_test_as']['enqueued'] = array();
	return $out;
}
/** One AJAX submission through the registered handler: [ success, status, msg ]. */
function nf_submit( array $post, string $ip = '198.51.100.1' ): array {
	$_POST                  = $post + array( 'nonce' => 'nonce:osa_capture' );
	$_SERVER['REMOTE_ADDR'] = $ip;
	$handler                = $GLOBALS['__ffl_test_hooks']['wp_ajax_nopriv_osa_capture'][0]['callback'];
	try {
		$handler();
	} catch ( FflCoreTestJsonResponse $r ) {
		return array( $r->success, $r->status, $r->data['msg'] ?? null );
	}
	return array( null, 0, 'no response' );
}
function nf_hooked( string $hook, string $callback ): bool {
	foreach ( $GLOBALS['__ffl_test_hooks'][ $hook ] ?? array() as $row ) {
		$cb = $row['callback'];
		if ( ( is_string( $cb ) ? $cb : ( is_array( $cb ) ? ( is_object( $cb[0] ) ? get_class( $cb[0] ) : $cb[0] ) . '::' . $cb[1] : '' ) ) === $callback ) {
			return true;
		}
	}
	return false;
}

ffl_test_reset_hooks();
require FFL_CORE_DIR . 'includes/class-ffl-core-plugin.php';
\FflCore\Plugin::instance()->boot();

/* --- boot --- */
check( 'boot: FluentCRM is not there', array( defined( 'FLUENTCRM' ), function_exists( 'FluentCrmApi' ) ), array( false, false ) );
check( 'boot: the signup forms, the model alerts and the new-arrivals queue run on the POS connection', array(
	\FflCore\Plugin::runs( 'capture' ),
	\FflCore\Plugin::runs( 'new_arrivals' ),
	nf_hooked( 'wp_ajax_nopriv_osa_capture', 'osa_capture_handle' ),
	isset( $GLOBALS['__ffl_test_hooks']['shortcode:osa_capture'], $GLOBALS['__ffl_test_hooks']['shortcode:osa_capture_footer'] ),
	nf_hooked( 'woocommerce_single_product_summary', 'osa_capture_oos' ),
	nf_hooked( 'wp_footer', 'osa_capture_widget' ),
	nf_hooked( 'osa_model_alert_form', 'osa_ma_render_form' ),
	nf_hooked( 'transition_post_status', 'osa_na_on_publish' ),
), array_fill( 0, 8, true ) );
check( 'boot: the review and back-in-stock emails do not run (they need FluentCRM)', array(
	\FflCore\Plugin::runs( 'reviews' ),
	\FflCore\Plugin::runs( 'back_in_stock' ),
	nf_hooked( 'woocommerce_order_status_completed', 'osa_review_schedule' ),
	nf_hooked( 'osa_review_send', 'osa_review_send_email' ),
	nf_hooked( 'osa_bis_notify', 'osa_bis_run' ),
), array_fill( 0, 5, false ) );
check( 'boot: the POS routes and the old unsubscribe links are wired', array(
	nf_hooked( 'rest_api_init', 'FflCore\\Pos\\MarketingRoute::routes' ),
	nf_hooked( 'woocommerce_rest_is_request_to_rest_api', 'FflCore\\Pos\\MarketingRoute::is_ours' ),
	nf_hooked( 'init', 'FflCore\\Pos\\LegacyUnsubscribe::maybe_redirect' ),
), array( true, true, true ) );
$GLOBALS['__ffl_test_options']['ffl_core_dropship_pos'] = array();
check( 'boot: with neither FluentCRM nor a POS the forms have nowhere to send, and say so', array( \FflCore\Plugin::missing( 'capture' ), \FflCore\Plugin::missing( 'new_arrivals' ) ), array( array( 'FluentCRM' ), array( 'FluentCRM' ) ) );
$GLOBALS['__ffl_test_options']['ffl_core_dropship_pos'] = array( 'base_url' => 'https://pos.example.com', 'api_key' => 'k', 'api_secret' => 's' );

/* --- the signup forms, every source --- */
$GLOBALS['nf_products'][302] = new NfProduct( 302, '450.00', 'Chinese SKS', 'SKS::A1', false );
nf_events();
$on_list = "You're on the list — first look at new arrivals is on its way.";
check( 'slidein: succeeds without a coupon promise', nf_submit( array( 'email' => 'Ann@Example.com', 'src' => 'slidein' ) ), array( true, 0, $on_list ) );
check( 'slidein: the POS hears the subscription, as the FluentCRM path reports it', nf_events(), array(
	array( 'contact.subscribed', array( 'email' => 'ann@example.com', 'source' => 'New Arrivals capture (slidein)', 'page_url' => 'https://example.test/firearms/sks/', 'ip' => '198.51.100.1', 'tags' => array( 'new-arrivals' ) ) ),
) );
check( 'footer and shortcode: same', array( nf_submit( array( 'email' => 'bo@example.com', 'src' => 'footer' ) ), nf_submit( array( 'email' => 'cy@example.com', 'src' => 'shortcode' ) ) ), array( array( true, 0, $on_list ), array( true, 0, $on_list ) ) );
check( 'footer and shortcode: one subscription each, with their source', array_map( static fn( $e ) => array( $e[0], $e[1]['source'], $e[1]['tags'] ), nf_events() ), array(
	array( 'contact.subscribed', 'New Arrivals capture (footer)', array( 'new-arrivals' ) ),
	array( 'contact.subscribed', 'New Arrivals capture (shortcode)', array( 'new-arrivals' ) ),
) );
$GLOBALS['wpdb']->rows = array(); // a new hour for the site-wide ceiling (3 here)
check( 'oos: succeeds with the alert wording', nf_submit( array( 'email' => 'di@example.com', 'src' => 'oos', 'product' => 'posted name', 'pid' => '302', 'purl' => 'https://example.test/x' ), '198.51.100.2' ), array( true, 0, "You're on the list — we'll alert you the moment a comparable piece lands." ) );
check( 'oos: the subscription, then the back-in-stock request with the shop\'s own product record', nf_events(), array(
	array( 'contact.subscribed', array( 'email' => 'di@example.com', 'source' => 'Back-in-stock: posted name', 'page_url' => 'https://example.test/firearms/sks/', 'ip' => '198.51.100.2', 'tags' => array( 'back-in-stock' ) ) ),
	array( 'alert.requested', array( 'email' => 'di@example.com', 'kind' => 'back_in_stock', 'sku' => 'SKS::A1', 'product_id' => 302, 'product_name' => 'Chinese SKS', 'url' => 'https://example.test/product/sks/' ) ),
) );
check( 'model_alert: succeeds, naming the model, no coupon promise', nf_submit( array( 'email' => 'ed@example.com', 'src' => 'model_alert', 'hub' => 'sks' ), '198.51.100.2' ), array( true, 0, "You're on the list — we'll email you when we list more SKS Rifles." ) );
check( 'model_alert: subscribed (tag model-alert-<hub>), then the model alert', nf_events(), array(
	array( 'contact.subscribed', array( 'email' => 'ed@example.com', 'source' => 'Model alert: sks', 'page_url' => 'https://example.test/firearms/sks/', 'ip' => '198.51.100.2', 'tags' => array( 'model-alert-sks' ) ) ),
	array( 'alert.requested', array( 'email' => 'ed@example.com', 'kind' => 'model', 'model_key' => 'sks', 'model_label' => 'SKS Rifles' ) ),
) );
check( 'no welcome is queued by the site for any of them', $GLOBALS['nf_cron']['osa_capture_welcome'] ?? array(), array() );

/* --- the guards still hold --- */
check( 'honeypot: a filled company field looks like success and reaches nobody', array( nf_submit( array( 'email' => 'bot@example.com', 'src' => 'footer', 'company' => 'x' ) ), nf_events() ), array( array( true, 0, "You're on the list." ), array() ) );
check( 'nonce: a stale nonce is refused', array( nf_submit( array( 'email' => 'fy@example.com', 'src' => 'footer', 'nonce' => 'old' ) )[1], nf_events() ), array( 403, array() ) );
check( 'model_alert: an unknown hub is refused', array( nf_submit( array( 'email' => 'gi@example.com', 'src' => 'model_alert', 'hub' => 'nope' ) )[1], nf_events() ), array( 400, array() ) );
$GLOBALS['wpdb']->rows = array();
$codes = array();
for ( $i = 1; $i <= OSA_CAPTURE_RATE_LIMIT + 1; $i++ ) {
	$codes[] = nf_submit( array( 'email' => 'same@example.com', 'src' => 'footer' ), '203.0.113.9' )[1];
}
check( 'per address: the limit-th submission passes, the next is 429', array_slice( $codes, -2 ), array( 0, 429 ) );
nf_events();

// The site-wide ceiling on new addresses (3 an hour here).
$GLOBALS['wpdb']->rows = array();
$ceiling = array();
foreach ( array( 'n1@example.com', 'n2@example.com', 'n3@example.com', 'n4@example.com' ) as $n => $address ) {
	$ceiling[] = nf_submit( array( 'email' => $address, 'src' => 'footer' ), '192.0.2.' . $n )[1];
}
check( 'new addresses: the hourly ceiling still stops the fourth new one', $ceiling, array( 0, 0, 0, 429 ) );
check( 'new addresses: an address already seen today is not new, so it passes the ceiling', nf_submit( array( 'email' => 'N1@example.com', 'src' => 'footer' ), '192.0.2.9' )[1], 0 );
check( 'new addresses: the refused one is still new next time (and refused again while the hour lasts)', array(
	\FflCore\RateLimit::count( 'capture_seen', 'n4@example.com', DAY_IN_SECONDS ),
	nf_submit( array( 'email' => 'n4@example.com', 'src' => 'footer' ), '192.0.2.10' )[1],
), array( 0, 429 ) );
check( 'new addresses: one row per address and day, under a hash (no address in the options table)', array_filter( array_keys( $GLOBALS['wpdb']->rows ), static fn( $k ) => str_contains( $k, '@' ) ), array() );
nf_events();

// Nowhere to send: the visitor must not be told they are on the list.
$GLOBALS['wpdb']->rows = array();
$GLOBALS['__ffl_test_as']['enqueue_result'] = 0;
check( 'an event that cannot be queued is an error, not "on the list"', nf_submit( array( 'email' => 'lost@example.com', 'src' => 'footer' ), '192.0.2.20' ), array( false, 503, 'Signup temporarily unavailable — please try later.' ) );
unset( $GLOBALS['__ffl_test_as']['enqueue_result'] );
check( '...and the address stays new for the retry', \FflCore\RateLimit::count( 'capture_seen', 'lost@example.com', DAY_IN_SECONDS ), 0 );
nf_events();

/* --- the four emails: none is sent or scheduled by the site --- */
foreach ( array( false, '1' ) as $switch ) {
	$GLOBALS['__ffl_test_options']['ffl_core_pos_sends_welcome']      = $switch;
	$GLOBALS['__ffl_test_options']['ffl_core_pos_sends_new_arrivals'] = $switch;
	$label = $switch ? 'switched to the POS' : 'not switched';
	osa_capture_send_welcome( 'ann@example.com' );
	$GLOBALS['nf_cron']['osa_signupcoupon_reminder'] = array( array() ); // left over from when FluentCRM ran
	osa_signupcoupon_schedule_reminder();
	check( "welcome ({$label}): not sent; the coupon reminder is unscheduled and sends nothing", array( $GLOBALS['nf_mail'], isset( $GLOBALS['nf_cron']['osa_signupcoupon_reminder'] ), osa_signupcoupon_run_reminder() ), array( array(), false, array() ) );
	osa_signupcoupon_schedule_cleanup();
	check( "welcome ({$label}): the expired-coupon cleanup still runs daily", isset( $GLOBALS['nf_cron']['osa_signupcoupon_cleanup'] ), true );
	$GLOBALS['nf_cron']['osa_na_digest'] = array( array() );
	osa_na_sync_schedule();
	check( "new arrivals ({$label}): the digest timer is cleared even with automatic sending on", isset( $GLOBALS['nf_cron']['osa_na_digest'] ), false );
	check( "new arrivals ({$label}): a live send and the timer's run both refuse", array( osa_na_dispatch( array() )['status'], osa_na_dispatch( array( 'auto' => true ) )['status'], $GLOBALS['nf_mail'] ), array( 'dependencies_missing', 'dependencies_missing', array() ) );
}
check( 'the site sends none of the switchable emails without FluentCRM', array( osa_pos_site_sends( 'welcome' ), osa_pos_site_sends( 'new_arrivals' ) ), array( false, false ) );

/* --- new arrivals: queued and reported --- */
$GLOBALS['ffl_test_post_meta'][501] = array( '_sku' => 'M44::7' );
$GLOBALS['ffl_test_post_meta'][502] = array( '_osa_fulfillment_mode' => 'Direct', '_sku' => 'RSR-1' );
$GLOBALS['ffl_test_post_meta'][503] = array();
osa_na_on_publish( 'publish', 'draft', new WP_Post( 501, 'product' ) );
osa_na_on_publish( 'publish', 'draft', new WP_Post( 502, 'product' ) );
osa_na_on_publish( 'publish', 'publish', new WP_Post( 501, 'product' ) );
osa_na_on_publish( 'publish', 'auto-draft', new WP_Post( 503, 'product' ) );
osa_na_on_publish( 'publish', 'draft', new WP_Post( 504, 'post' ) );
check( 'product.listed: on the queue\'s own condition (published product, not drop-ship), id and sku only', array( osa_na_queue(), nf_events() ), array(
	array( 501, 503 ),
	array(
		array( 'product.listed', array( 'product_id' => 501, 'sku' => 'M44::7' ) ),
		array( 'product.listed', array( 'product_id' => 503 ) ),
	),
) );
check( 'product.listed: the type is Events\' constant', \FflCore\Pos\Events::PRODUCT_LISTED, 'product.listed' );

/* --- POST ffl-core/v1/signup-coupon --- */
$route  = new \FflCore\Pos\MarketingRoute();
$coupon = static fn( $email ) => $route->signup_coupon( new WP_REST_Request( null === $email ? array() : array( 'email' => $email ) ) );
$data   = static fn( $r ) => $r instanceof WP_REST_Response ? $r->get_data() : array( $r->get_error_code(), $r->get_error_data()['status'] ?? null );
$first  = $data( $coupon( 'pat@gmail.com' ) );
check( 'signup-coupon: minted, in the contract\'s shape and order', array_keys( $first ), array( 'code', 'label', 'minimum', 'expires_at', 'has_exclusions' ) );
check( 'signup-coupon: the code a customer types, the welcome email\'s label and terms', array(
	(bool) preg_match( '/^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{8}$/', $first['code'] ),
	$first['label'],
	$first['minimum'],
	$first['has_exclusions'],
), array( true, '$20 off', '100.00', false ) );
check( 'signup-coupon: expires_at is the moment WooCommerce stops taking it (end of the third day), in UTC', $first['expires_at'], gmdate( 'c', strtotime( 'today UTC' ) + 3 * DAY_IN_SECONDS ) );
check( 'signup-coupon: asked again, the same live coupon', $data( $coupon( 'Pat@gmail.com' ) ), $first );
check( 'signup-coupon: the same mailbox under another spelling gets none', $data( $coupon( 'p.a.t+shop@googlemail.com' ) ), array( 'code' => null, 'reason' => 'already_issued' ) );
WC_Coupon::$saved[ wc_get_coupon_id_by_code( $first['code'] ) ]['date_expires'] = time() - 60;
check( 'signup-coupon: a dead coupon is not replaced', $data( $coupon( 'pat@gmail.com' ) ), array( 'code' => null, 'reason' => 'already_issued' ) );
check( 'signup-coupon: an address that is not one is a 400', array( $data( $coupon( 'not an email' ) ), $data( $coupon( null ) ), $data( $coupon( array( 'a@b.co' ) ) ) ), array_fill( 0, 3, array( 'invalid_email', 400 ) ) );
$GLOBALS['__ffl_test_options']['ffl_core_signup_coupon_terms'] = array( 'amount' => 20, 'minimum' => 0, 'days' => 3 );
$GLOBALS['__ffl_test_options']['osa_signup_coupon_excluded']   = array( 'ids' => array( 77 ) );
$other = $data( $coupon( 'quinn@example.com' ) );
check( 'signup-coupon: no minimum reads "0.00"; excluded products say so', array( $other['minimum'], $other['has_exclusions'] ), array( '0.00', true ) );
$GLOBALS['__ffl_test_options']['ffl_core_signup_coupon_terms'] = array( 'amount' => 0, 'minimum' => 0, 'days' => 3 );
check( 'signup-coupon: no amount set', $data( $coupon( 'ray@example.com' ) ), array( 'code' => null, 'reason' => 'no_amount' ) );
$GLOBALS['__ffl_test_options']['ffl_core_signup_coupon_enabled'] = '';
check( 'signup-coupon: the store\'s coupon switch off', $data( $coupon( 'ray@example.com' ) ), array( 'code' => null, 'reason' => 'disabled' ) );
$GLOBALS['__ffl_test_options']['ffl_core_signup_coupon_enabled'] = '1';
$GLOBALS['__ffl_test_options']['ffl_core_signup_coupon_terms']   = array( 'amount' => 20, 'minimum' => 100, 'days' => 3 );

/* --- GET ffl-core/v1/signup-coupon --- */
function register_rest_route( $ns, $path, $args ) { $GLOBALS['nf_rest_routes'][] = array( $ns . $path, $args ); }
$state = static fn( $code ) => $data( $route->signup_coupon_state( new WP_REST_Request( null === $code ? array() : array( 'code' => $code ) ) ) );
$route->routes();
$get = array_values( array_filter( $GLOBALS['nf_rest_routes'], static fn( $r ) => 'ffl-core/v1/signup-coupon' === $r[0] && 'GET' === $r[1]['methods'] ) );
check( 'signup-coupon state: a GET on the same path as the POST, behind the same key check', array( count( $get ), $get[0][1]['permission_callback'] ?? null ), array( 1, array( \FflCore\Pos\ConnectionRoute::class, 'allowed' ) ) );
$GLOBALS['__ffl_test_caps'] = array();
check( 'signup-coupon state: a REST key without manage_woocommerce is refused', call_user_func( $get[0][1]['permission_callback'] )->get_error_data()['status'], 401 );
$GLOBALS['__ffl_test_caps'] = array( 'manage_woocommerce' => true );
$live_code     = $other['code'];
$redeemed_code = $data( $coupon( 'sam@example.com' ) )['code'];
$expired_code  = $data( $coupon( 'tess@example.com' ) )['code'];
$both_code     = $data( $coupon( 'uma@example.com' ) )['code'];
WC_Coupon::$saved[ wc_get_coupon_id_by_code( $redeemed_code ) ]['usage_count'] = 1;
WC_Coupon::$saved[ wc_get_coupon_id_by_code( $expired_code ) ]['date_expires']  = time() - 60;
WC_Coupon::$saved[ wc_get_coupon_id_by_code( $both_code ) ]['usage_count']      = 1;
WC_Coupon::$saved[ wc_get_coupon_id_by_code( $both_code ) ]['date_expires']     = time() - 60;
$shop_coupon = new WC_Coupon(); // one of the shop's own codes, not a signup gift: no issued marker
$shop_coupon->set_code( 'SHOPONLY10' );
$shop_coupon->set_amount( 10 );
$shop_coupon->save();
$before = array( WC_Coupon::$saved, $GLOBALS['ffl_test_post_meta'], $GLOBALS['nf_coupon_codes'] );
check( 'signup-coupon state: the four states, the code echoed in upper case (asked in any case, padded)', array(
	$state( $live_code ), $state( ' ' . strtolower( $redeemed_code ) . ' ' ), $state( $expired_code ), $state( 'NOSUCH99' ),
), array(
	array( 'code' => $live_code, 'state' => 'live' ),
	array( 'code' => $redeemed_code, 'state' => 'redeemed' ),
	array( 'code' => $expired_code, 'state' => 'expired' ),
	array( 'code' => 'NOSUCH99', 'state' => 'missing' ),
) );
check( 'signup-coupon state: used and expired is redeemed', $state( $both_code )['state'], 'redeemed' );
check( 'signup-coupon state: a code that is not a signup coupon is missing, whatever it is', $state( 'shoponly10' ), array( 'code' => 'SHOPONLY10', 'state' => 'missing' ) );
check( 'signup-coupon state: no code, an empty one or a non-string is a 400', array( $state( null ), $state( '' ), $state( '  ' ), $state( array( 'A' ) ) ), array_fill( 0, 4, array( 'invalid_code', 400 ) ) );
check( 'signup-coupon state: read only, no coupon changed or minted by any of the calls', array( WC_Coupon::$saved, $GLOBALS['ffl_test_post_meta'], $GLOBALS['nf_coupon_codes'] ), $before );
$live_id = wc_get_coupon_id_by_code( $live_code );
unset( $GLOBALS['nf_coupon_codes'][ $live_id ] ); // deleted or trashed: WooCommerce no longer finds it by code
check( 'signup-coupon state: a deleted coupon is missing', $state( $live_code )['state'], 'missing' );
$GLOBALS['nf_coupon_codes'][ $live_id ] = strtolower( $live_code );

/* --- GET ffl-core/v1/digest-cards --- */
$GLOBALS['nf_products'] = array(
	301 => new NfProduct( 301, '1299', 'Mosin M44', 'M44::7', true, 9 ),
	302 => new NfProduct( 302, '450.00', 'Chinese SKS', 'SKS::A1', false ),
	304 => new NfProduct( 304, '300.00', 'Draft piece' ),
	305 => new NfProduct( 305, '89.99', 'RSR scope', 'RSR-1' ),
	306 => new NfProduct( 306, '470.00', 'MAP piece', 'MAP-1' ),
);
$GLOBALS['ffl_test_post_meta'][305]       = array( '_osa_fulfillment_mode' => 'To Store' );
$GLOBALS['nf_products'][306]->meta        = array( '_osa_map_price' => '499.99' );
$GLOBALS['nf_models'][301]                = array( 'm44' );
$GLOBALS['osa_bc']['permalinks'][306]     = 'https://example.test/product/map/';
$cards = static fn( array $q ) => $data( $route->digest_cards( new WP_REST_Request( $q ) ) );
$got   = $cards( array( 'ids' => '301, 302,304,305,999,306,301' ) );
check( 'digest-cards: shop url, a card per id in the order asked (duplicates dropped), no coupon', array( $got['shop_url'], array_column( $got['cards'], 'state', 'id' ), $got['coupon'] ), array(
	'https://example.test/shop/',
	array( 301 => 'listable', 302 => 'out_of_stock', 304 => 'unpublished', 305 => 'dropship', 999 => 'missing', 306 => 'listable' ),
	null,
) );
check( 'digest-cards: a listable card, as the digest tile prints it; the url without tracking', $got['cards'][0], array(
	'id' => 301, 'state' => 'listable', 'name' => 'Mosin M44', 'url' => 'https://example.test/product/m44/', 'image' => 'https://example.test/m44.jpg',
	'price_label' => '$1,299.00', 'sort_price' => 1299.0, 'sku' => 'M44::7', 'hubs' => array( array( 'slug' => 'mosin-nagant', 'label' => 'Mosin-Nagant' ) ),
) );
check( 'digest-cards: other states carry the id and the state only', $got['cards'][1], array( 'id' => 302, 'state' => 'out_of_stock' ) );
$map = $got['cards'][5];
check( 'digest-cards: a MAP-hidden price is the store\'s MAP text, sorted at the MAP, as in the email', array( $map['price_label'], $map['sort_price'], $map['image'], $map['hubs'] ), array( osa_na_price_label( $GLOBALS['nf_products'][306] ), 499.99, 'https://example.test/placeholder.png', array() ) );
check( 'digest-cards: ...and that text is not the price', str_contains( $map['price_label'], '470' ), false );
check( 'digest-cards: every verdict of the digest\'s own predicate maps to a state', array_map( array( \FflCore\Pos\MarketingRoute::class, 'state' ), array( 'announce', 'skip: gone', 'skip: draft', 'skip: private', 'skip: drop-ship', 'skip: sold/out of stock' ) ), array( 'listable', 'missing', 'unpublished', 'unpublished', 'dropship', 'out_of_stock' ) );
check( 'digest-cards: 50 ids are fine, 51 are a 400', array( count( $cards( array( 'ids' => implode( ',', range( 1, 50 ) ) ) )['cards'] ), $cards( array( 'ids' => implode( ',', range( 1, 51 ) ) ) ) ), array( 50, array( 'too_many_ids', 400 ) ) );
check( 'digest-cards: no ids, or ids that are not positive integers, are a 400', array_map( $cards, array( array(), array( 'ids' => '' ), array( 'ids' => '1,x' ), array( 'ids' => '1,,2' ), array( 'ids' => '0' ), array( 'ids' => '-3' ), array( 'ids' => array( 1 ) ) ) ), array_fill( 0, 7, array( 'invalid_ids', 400 ) ) );
$search = static fn( array $q ) => $data( $route->digest_search( new WP_REST_Request( $q ) ) );
check( 'digest-search: a page that is not a whole number from 1 to 1000 is a 400', array_map( $search, array( array( 'page' => '0' ), array( 'page' => '-1' ), array( 'page' => 'x' ), array( 'page' => '1.5' ), array( 'page' => array( 1 ) ), array( 'page' => '1001' ), array( 'page' => '99999999999999999999' ) ) ), array_fill( 0, 7, array( 'invalid_page', 400 ) ) );
$args = \FflCore\Pos\MarketingRoute::search_args( null, 3, 7 );
check( 'digest-search: published products, newest first, 24 a page, the page asked', array( $args['post_type'], $args['post_status'], $args['orderby'], $args['posts_per_page'], $args['paged'], isset( $args['post__in'] ) ), array( 'product', 'publish', array( 'date' => 'DESC', 'ID' => 'DESC' ), 24, 3, false ) );
check( 'digest-search: not sold out (WooCommerce\'s outofstock term), and not a drop-ship listing (the digest\'s own modes)', array( $args['tax_query'], $args['meta_query'] ), array(
	array( array( 'taxonomy' => 'product_visibility', 'field' => 'term_taxonomy_id', 'terms' => array( 7 ), 'operator' => 'NOT IN' ) ),
	array( 'relation' => 'OR', array( 'key' => '_osa_fulfillment_mode', 'compare' => 'NOT EXISTS' ), array( 'key' => '_osa_fulfillment_mode', 'value' => array( 'Direct', 'To Store' ), 'compare' => 'NOT IN' ) ),
) );
check( 'digest-search: with a search, only what it found; no stock term known, no stock clause', array( \FflCore\Pos\MarketingRoute::search_args( array( 7, 3 ), 1, 0 )['post__in'], isset( \FflCore\Pos\MarketingRoute::search_args( null, 1, 0 )['tax_query'] ) ), array( array( 7, 3 ), false ) );
check( 'digest-search: the drop-ship modes are the ones the digest skips', array( osa_na_is_drop_ship( 305 ), $args['meta_query'][1]['value'] ), array( true, array( 'Direct', 'To Store' ) ) );
check( 'digest-search: dropship=1 lists drop-ship listings too', array( isset( \FflCore\Pos\MarketingRoute::search_args( null, 1, 7, true )['meta_query'] ), \FflCore\Pos\MarketingRoute::search_args( null, 1, 7, true )['tax_query'][0]['terms'] ), array( false, array( 7 ) ) );
check( 'a yes/no parameter is yes only for 1', array_map( array( \FflCore\Pos\MarketingRoute::class, 'flag' ), array( '1', 1, true, '0', '', null, 'yes', array( 1 ) ) ), array( true, true, true, false, false, false, false, false ) );
$with = $cards( array( 'ids' => '305,302', 'dropship' => '1' ) );
check( 'digest-cards: dropship=1 makes an in-stock drop-ship listing a full card; sold stays sold', array( $with['cards'][0]['state'], $with['cards'][0]['name'], $with['cards'][1] ), array( 'listable', 'RSR scope', array( 'id' => 302, 'state' => 'out_of_stock' ) ) );

$promo = new WC_Coupon();
$promo->set_code( 'SPRING15' );
$promo->set_discount_type( 'percent' );
$promo->set_amount( 15 );
$promo->set_minimum_amount( 250 );
$promo->set_date_expires( 1893456000 );
$promo->set_excluded_product_ids( array( 301 ) );
$promo->save();
$dead = new WC_Coupon();
$dead->set_code( 'GONE' );
$dead->set_amount( 10 );
$dead->set_date_expires( time() - 1 );
$dead->save();
check( 'digest-cards: with a coupon, the digest\'s panel values and the cards it would not discount (excluded, MAP-hidden)', $cards( array( 'ids' => '301,302,306', 'coupon' => 'spring15' ) )['coupon'], array(
	'code' => 'SPRING15', 'label' => '15% off', 'minimum' => '250.00', 'expires_at' => '2030-01-01T00:00:00+00:00', 'excluded_ids' => array( 301, 306 ),
) );
check( 'digest-cards: an unknown or expired coupon is a 400', array( $cards( array( 'ids' => '301', 'coupon' => 'NOPE' ) ), $cards( array( 'ids' => '301', 'coupon' => 'gone' ) ) ), array( array( 'coupon_not_found', 400 ), array( 'coupon_expired', 400 ) ) );

/* --- who may call them --- */
$GLOBALS['__ffl_test_caps'] = array();
check( 'routes: a REST key without manage_woocommerce is refused', \FflCore\Pos\ConnectionRoute::allowed()->get_error_data()['status'], 401 );
$GLOBALS['__ffl_test_caps'] = array( 'manage_woocommerce' => true );
check( 'routes: the POS\'s key is let in', \FflCore\Pos\ConnectionRoute::allowed(), true );
$ours = static function ( string $uri ) { $_SERVER['REQUEST_URI'] = $uri; return \FflCore\Pos\MarketingRoute::is_ours( false ); };
check( 'routes: WooCommerce authenticates exactly these three paths', array(
	$ours( '/wp-json/ffl-core/v1/signup-coupon' ),
	$ours( '/wp-json/ffl-core/v1/digest-search?q=m44&page=2' ),
	$ours( '/wp-json/ffl-core/v1/digest-cards?ids=1,2' ),
	$ours( '/?rest_route=/ffl-core/v1/digest-cards&ids=1' ),
	$ours( '/wp-json/ffl-core/v1/digest-cards-x' ),
	$ours( '/wp-json/ffl-core/v1/pos-connection' ),
	$ours( '/shop/?x=/wp-json/ffl-core/v1/signup-coupon' ),
), array( true, true, true, true, false, false, false ) );
$_SERVER['REQUEST_URI'] = '/wp-json/ffl-core/v1/orders/701/serials';
check( 'routes: the serials route still matches through the shared check', \FflCore\Pos\SerialsRoute::is_ours( false ), true );
unset( $_SERVER['REQUEST_URI'] );

/* --- the two "sent by the POS" switches on the Settings page --- */
$GLOBALS['__ffl_test_caps'] = array( 'manage_woocommerce' => true );
unset( $GLOBALS['__ffl_test_options']['ffl_core_pos_sends_welcome'], $GLOBALS['__ffl_test_options']['ffl_core_pos_sends_new_arrivals'] );
$saved = \FflCore\AdminRest::save( array( 'ffl_core_pos_sends_welcome' => true, 'ffl_core_pos_sends_new_arrivals' => false ) );
check( 'settings: both switches are settings, saved through the checkbox callback', array( $saved, get_option( 'ffl_core_pos_sends_welcome' ), get_option( 'ffl_core_pos_sends_new_arrivals' ) ), array( array( 'ffl_core_pos_sends_welcome', 'ffl_core_pos_sends_new_arrivals' ), '1', '' ) );
check( 'settings: and read back as booleans', array_intersect_key( \FflCore\AdminRest::settings_payload()['values'], array_flip( array( 'ffl_core_pos_sends_welcome', 'ffl_core_pos_sends_new_arrivals' ) ) ), array( 'ffl_core_pos_sends_welcome' => true, 'ffl_core_pos_sends_new_arrivals' => false ) );
unset( $GLOBALS['__ffl_test_options']['ffl_core_pos_sends_welcome'], $GLOBALS['__ffl_test_options']['ffl_core_pos_sends_new_arrivals'] );

/* --- unsubscribe links in email FluentCRM already sent --- */
$_GET = array( 'fluentcrm' => '1', 'route' => 'unsubscribe', 'secure_hash' => '0123456789abcdef0123456789abcdef__4821' );
try {
	\FflCore\Pos\LegacyUnsubscribe::maybe_redirect();
	$went = 'stayed';
} catch ( RuntimeException $e ) {
	$went = $e->getMessage();
}
$_GET = array();
check( 'old unsubscribe links go to the POS', $went, '302 https://pos.example.com/unsubscribe?legacy=0123456789abcdef0123456789abcdef__4821' );
$nf_old_link = static function ( string $route, string $method ): string {
	$_GET                      = array( 'fluentcrm' => '1', 'route' => $route, 'secure_hash' => '0123456789abcdef0123456789abcdef__4821' );
	$_SERVER['REQUEST_METHOD'] = $method;
	try {
		\FflCore\Pos\LegacyUnsubscribe::maybe_redirect();
		$went = 'stayed';
	} catch ( RuntimeException $e ) {
		$went = $e->getMessage();
	}
	$_GET = array();
	unset( $_SERVER['REQUEST_METHOD'] );
	return $went;
};
check( 'a one-click unsubscribe (POST) reaches the POS as a POST', $nf_old_link( 'unsubscribe', 'POST' ), '307 https://pos.example.com/unsubscribe?legacy=0123456789abcdef0123456789abcdef__4821' );
check( 'old manage-subscription links go to the same page, never as a POST', array( $nf_old_link( 'manage_subscription', 'GET' ), $nf_old_link( 'manage_subscription', 'POST' ) ), array_fill( 0, 2, '302 https://pos.example.com/unsubscribe?legacy=0123456789abcdef0123456789abcdef__4821' ) );

/* --- no From address: the site sends nothing without FluentCRM, so none is asked for --- */
$nf_brand = $GLOBALS['__ffl_test_options']['ffl_core_growth_brand'];
$GLOBALS['__ffl_test_options']['ffl_core_growth_brand'] = array();
check( 'without FluentCRM the forms and the queue need no From address; what the site would send still does', array( \FflCore\Plugin::missing( 'capture' ), \FflCore\Plugin::missing( 'new_arrivals' ), \FflCore\Plugin::missing( 'back_in_stock' ) ), array( array(), array(), array( 'FluentCRM', 'From address' ) ) );
$GLOBALS['__ffl_test_options']['ffl_core_growth_brand'] = $nf_brand;

/* --- a queue nothing drains keeps its latest entries only --- */
$nf_queue = osa_na_queue();
foreach ( array( 511, 512, 513, 514 ) as $nf_id ) {
	osa_na_on_publish( 'publish', 'draft', new WP_Post( $nf_id, 'product' ) );
}
check( 'new arrivals: while the site does not send the digest, the queue keeps its latest entries', array( $nf_queue, osa_na_queue(), count( nf_events() ) ), array( array( 501, 503 ), array( 511, 512, 513, 514 ), 4 ) );
$GLOBALS['__ffl_test_options']['osa_na_queue'] = $nf_queue;

/* =====================================================================
 * FluentCRM is there (its API from here on): the site keeps doing what it
 * did, except that a model alert reports the subscription and that the two
 * "sent by the POS" switches stop its own welcome and digest.
 * =================================================================== */
final class NfContact {
	public $id = 41;
	public $status = 'subscribed';
	public $first_name = '';
	public $tags = null;
	public function __construct( public string $email ) {}
	public function attachLists( $ids ) {}
	public function attachTags( $ids ) {}
}
final class NfContacts {
	public function getContact( $email ) { return $GLOBALS['nf_crm'][ strtolower( (string) $email ) ] ?? null; }
	public function createOrUpdate( $data ) { return $GLOBALS['nf_crm'][ strtolower( $data['email'] ) ] ??= new NfContact( $data['email'] ); }
}
eval( 'function FluentCrmApi( $key ) { return new NfContacts(); }' );
eval( 'namespace FluentCrm\App\Models; class Lists { public static function where( $k, $v ) { return new self(); } public function first() { return null; } } class Tag { public $id = 5; public static function where( $k, $v ) { return new self(); } public function first() { return $this; } }' );
$GLOBALS['nf_cron'] = array();
$GLOBALS['nf_mail'] = array();
$GLOBALS['__ffl_test_options']['ffl_core_pos_sends_welcome']      = false;
$GLOBALS['__ffl_test_options']['ffl_core_pos_sends_new_arrivals'] = false;
$GLOBALS['wpdb']->rows = array();
nf_events();

check( 'with FluentCRM, model_alert: the coupon promise as before', nf_submit( array( 'email' => 'Hal@example.com', 'src' => 'model_alert', 'hub' => 'mosin-nagant' ), '192.0.2.30' ), array( true, 0, "You're on the list — we'll email you when we list more Mosin-Nagant. Your welcome code is on its way." ) );
check( 'with FluentCRM, model_alert: now also contact.subscribed (tag model-alert-<hub>), then the alert as before', nf_events(), array(
	array( 'contact.subscribed', array( 'email' => 'hal@example.com', 'source' => 'Model alert: mosin-nagant', 'page_url' => 'https://example.test/firearms/sks/', 'ip' => '192.0.2.30', 'tags' => array( 'model-alert-mosin-nagant' ) ) ),
	array( 'alert.requested', array( 'email' => 'hal@example.com', 'kind' => 'model', 'model_key' => 'mosin-nagant', 'model_label' => 'Mosin-Nagant' ) ),
) );
check( 'with FluentCRM, not switched: the site queues its welcome', $GLOBALS['nf_cron']['osa_capture_welcome'] ?? array(), array( array( 'Hal@example.com' ) ) );

$GLOBALS['__ffl_test_options']['ffl_core_pos_sends_welcome'] = '1';
$GLOBALS['nf_cron'] = array();
check( 'with FluentCRM, welcome switched to the POS: still on the list, no coupon promised (the POS decides who gets one)', nf_submit( array( 'email' => 'ivy@example.com', 'src' => 'footer' ), '192.0.2.31' ), array( true, 0, "You're on the list — first look at new arrivals is on its way." ) );
check( 'with FluentCRM, welcome switched to the POS: no welcome queued, the subscription reported', array( $GLOBALS['nf_cron']['osa_capture_welcome'] ?? array(), array_column( nf_events(), 0 ) ), array( array(), array( 'contact.subscribed' ) ) );
check( 'with FluentCRM, welcome switched to the POS: no coupon promised on a model alert either', nf_submit( array( 'email' => 'jo@example.com', 'src' => 'model_alert', 'hub' => 'sks' ), '192.0.2.32' ), array( true, 0, "You're on the list — we'll email you when we list more SKS Rifles." ) );
nf_events();
$nf_pos = $GLOBALS['__ffl_test_options']['ffl_core_dropship_pos'];
$GLOBALS['__ffl_test_options']['ffl_core_dropship_pos'] = array();
check( 'a switch counts only while a POS is connected: with none, the site sends again and Settings does not offer it', array( osa_pos_site_sends( 'welcome' ), array_key_exists( 'ffl_core_pos_sends_welcome', \FflCore\AdminRest::settings_payload()['values'] ) ), array( true, false ) );
$GLOBALS['__ffl_test_options']['ffl_core_dropship_pos'] = $nf_pos;
check( '...and with the POS back, the POS sends', osa_pos_site_sends( 'welcome' ), false );
osa_capture_send_welcome( 'ivy@example.com' ); // one queued before the switch
$GLOBALS['nf_cron']['osa_signupcoupon_reminder'] = array( array() );
osa_signupcoupon_schedule_reminder();
check( 'with FluentCRM, welcome switched to the POS: a welcome queued earlier is not sent; the reminder is unscheduled', array( $GLOBALS['nf_mail'], isset( $GLOBALS['nf_cron']['osa_signupcoupon_reminder'] ), osa_signupcoupon_run_reminder() ), array( array(), false, array() ) );
$GLOBALS['__ffl_test_options']['ffl_core_pos_sends_welcome'] = false;
osa_signupcoupon_schedule_reminder();
check( 'with FluentCRM, welcome back on the site: the reminder is scheduled again', isset( $GLOBALS['nf_cron']['osa_signupcoupon_reminder'] ), true );

$GLOBALS['__ffl_test_options']['ffl_core_pos_sends_new_arrivals'] = '1';
eval( 'function fluentCrmDb() { throw new \LogicException( "a digest switched to the POS must not reach the audience lookup" ); }' );
$GLOBALS['nf_cron']['osa_na_digest'] = array( array() );
osa_na_sync_schedule();
check( 'with FluentCRM, new arrivals switched to the POS: the timer is cleared even with automatic sending on', isset( $GLOBALS['nf_cron']['osa_na_digest'] ), false );
check( 'with FluentCRM, new arrivals switched to the POS: a live send and the timer\'s run stop before the audience, the queue is kept', array( osa_na_dispatch( array() )['status'], osa_na_dispatch( array( 'auto' => true ) )['status'], osa_na_queue(), $GLOBALS['nf_mail'] ), array( 'sent_by_pos', 'sent_by_pos', array( 501, 503 ), array() ) );
$GLOBALS['__ffl_test_options']['ffl_core_pos_sends_new_arrivals'] = false;
osa_na_sync_schedule();
check( 'with FluentCRM, new arrivals back on the site: the timer is armed again', isset( $GLOBALS['nf_cron']['osa_na_digest'] ), true );

echo json_encode( $GLOBALS['checks'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), "\n";
