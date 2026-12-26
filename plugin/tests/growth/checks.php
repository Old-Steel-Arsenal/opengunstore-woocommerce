<?php
/**
 * The marketing modules' checks (formerly the companion plugin's selfcheck.php):
 * pure helpers with real branching, plus the generated checkout and slide-in
 * scripts run under node. GrowthChecksTest runs this file in its own process —
 * it declares its own small fake WordPress, which would collide with the
 * PHPUnit bootstrap's — and turns every check() below into one PHPUnit case.
 *
 *   php tests/growth/checks.php   (prints the results as JSON)
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
function add_action() {}
function add_filter() {}
function add_shortcode() {}
function __( $t, $d = null ) { return $t; }
function get_bloginfo( $k ) { return 'Test Store'; }
function home_url( $p = '' ) { return 'https://example.test' . $p; }
function wp_specialchars_decode( $s, $q = 0 ) { return htmlspecialchars_decode( (string) $s, ENT_QUOTES ); }
define( 'FLUENTCRM', 'fluentcrm' ); // the CRM-backed paths below run as with FluentCRM installed.
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['na_options'] = array();

$ffl_root = dirname( __DIR__, 2 ) . '/opengunstore/';
require_once $ffl_root . 'includes/class-ffl-core-plugin.php'; // Plugin::on(): the cross-module switches
require_once $ffl_root . 'includes/class-store-identity.php';
require_once $ffl_root . 'includes/growth/class-brand.php';
require_once $ffl_root . 'includes/growth/class-copy.php';
require_once $ffl_root . 'includes/catalog/class-map-settings.php';
require_once $ffl_root . 'includes/catalog/class-map-price.php';   // the real MAP verdict the emails and GA4 ask
require_once $ffl_root . 'includes/growth/analytics.php';
require_once $ffl_root . 'includes/growth/pos-events.php';
require_once $ffl_root . 'includes/class-rate-limit.php';
require_once __DIR__ . '/../RateLimitDb.php';
require_once $ffl_root . 'includes/growth/capture.php';
require_once $ffl_root . 'includes/growth/modelalerts.php';
require_once $ffl_root . 'includes/growth/crm-sync.php';
require_once $ffl_root . 'includes/growth/backinstock.php';
require_once $ffl_root . 'includes/growth/newarrivals.php';
require_once $ffl_root . 'includes/growth/pos-customers.php';

/** Minimal stand-in for the bits of WC_Order the helpers touch. */
class WC_Order {
	private $id;
	private $meta;
	private $created;
	public function __construct( $id, array $meta = array(), $created = 1756000000 ) {
		$this->id      = $id;
		$this->meta    = $meta;
		$this->created = $created;
	}
	public function get_id() { return $this->id; }
	public function get_meta( $k ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
	public function get_date_paid() { return null; }
	public function get_date_created() {
		return new class( $this->created ) {
			private $t;
			public function __construct( $t ) { $this->t = $t; }
			public function getTimestamp() { return $this->t; }
		};
	}
}

$GLOBALS['checks'] = array();
function check( $label, $got, $want ) {
	$GLOBALS['checks'][] = array( 'label' => $label, 'ok' => $got === $want, 'got' => var_export( $got, true ), 'want' => var_export( $want, true ) );
}

/* --- osa_ga4_attribution_params: the five shapes seen in 28d of real orders --- */

check(
	'organic google (#4559)',
	osa_ga4_attribution_params( new WC_Order( 4559, array(
		'_wc_order_attribution_utm_source' => 'google',
		'_wc_order_attribution_utm_medium' => 'organic',
	) ) ),
	array( 'source' => 'google', 'medium' => 'organic' )
);

check(
	'referral reddit (#5576)',
	osa_ga4_attribution_params( new WC_Order( 5576, array(
		'_wc_order_attribution_utm_source' => 'reddit.com',
		'_wc_order_attribution_utm_medium' => 'referral',
	) ) ),
	array( 'source' => 'reddit.com', 'medium' => 'referral' )
);

check(
	'typein has no medium -> (none) (#4469)',
	osa_ga4_attribution_params( new WC_Order( 4469, array(
		'_wc_order_attribution_utm_source' => '(direct)',
	) ) ),
	array( 'source' => '(direct)', 'medium' => '(none)' )
);

check(
	'utm campaign passes through',
	osa_ga4_attribution_params( new WC_Order( 1, array(
		'_wc_order_attribution_utm_source'   => 'osa-email',
		'_wc_order_attribution_utm_medium'   => 'email',
		'_wc_order_attribution_utm_campaign' => 'new-arrivals-2026-08-30',
	) ) ),
	array( 'source' => 'osa-email', 'medium' => 'email', 'campaign' => 'new-arrivals-2026-08-30' )
);

check(
	'no attribution at all -> add nothing',
	osa_ga4_attribution_params( new WC_Order( 2 ) ),
	array()
);

/* --- osa_ga4_fallback_client_id --- */

$a = osa_ga4_fallback_client_id( new WC_Order( 4469 ) );
$b = osa_ga4_fallback_client_id( new WC_Order( 4469 ) );
$c = osa_ga4_fallback_client_id( new WC_Order( 4503 ) );

check( 'same order -> same id (resend is idempotent)', $a, $b );
check( 'different orders -> different ids', $a !== $c, true );
check( 'GA4 client-id shape', (bool) preg_match( '/^\d{10}\.\d{10}$/', $a ), true );

/* --- the gate: only cookie-less orders get traffic source grafted on --- */

class WC_Order_Item_Product {
	public function get_product()    { return new class { public function get_sku() { return 'SKU-1'; } }; }
	public function get_name()       { return 'Chinese Type 56 SKS'; }
	public function get_quantity()   { return 1; }
	public function get_product_id() { return 99; }
}

class WC_Order_With_Items extends WC_Order {
	public function get_items()        { return array( new WC_Order_Item_Product() ); }
	public function get_item_total()   { return 589.00; }
	public function get_total()        { return 589.00; }
	public function get_total_tax()    { return 0.0; }
	public function get_shipping_total() { return 0.0; }
	public function get_currency()     { return 'USD'; }
	public function get_order_number() { return (string) $this->get_id(); }
}

$attrib = array(
	'_wc_order_attribution_utm_source' => 'google',
	'_wc_order_attribution_utm_medium' => 'organic',
);

// Buyer HAD a GA cookie: GA4 already owns the session, we must not touch source.
$tracked = osa_ga4_build_purchase_body( new WC_Order_With_Items( 4558, $attrib + array(
	'_ga4_client_id'  => '111.222',
	'_ga4_session_id' => '1756000001',
) ) );
$tp = $tracked['events'][0]['params'];
check( 'tracked order keeps its real client_id', $tracked['client_id'], '111.222' );
check( 'tracked order keeps session_id',         $tp['session_id'], '1756000001' );
check( 'tracked order gets NO source grafted on', isset( $tp['source'] ) || isset( $tp['medium'] ), false );

// Buyer had NO GA cookie: graft WooCommerce's attribution on.
$blind = osa_ga4_build_purchase_body( new WC_Order_With_Items( 4559, $attrib ) );
$bp = $blind['events'][0]['params'];
check( 'cookie-less order gets source',  $bp['source'], 'google' );
check( 'cookie-less order gets medium',  $bp['medium'], 'organic' );
check( 'cookie-less order sends no session_id', isset( $bp['session_id'] ), false );
check( 'cookie-less client_id is deterministic', $blind['client_id'], osa_ga4_fallback_client_id( new WC_Order( 4559 ) ) );
check( 'purchase payload still intact', array( $bp['transaction_id'], $bp['value'], $bp['currency'], count( $bp['items'] ) ), array( '4559', 589.00, 'USD', 1 ) );


/* --- capture: the signup event must never carry a traffic-source param --- */

$sig = osa_capture_ga4_signup_params( 'oos', '1756000001' );
check( 'form name goes in method',        $sig['method'], 'oos' );
check( 'session_id passes through',       $sig['session_id'], '1756000001' );
check(
	'NO reserved traffic-source param',
	array_intersect( array( 'source', 'medium', 'campaign', 'term', 'content', 'campaign_id' ), array_keys( $sig ) ),
	array()
);

$sig2 = osa_capture_ga4_signup_params( 'slidein' );
check( 'no session id -> key absent',     isset( $sig2['session_id'] ), false );
check( 'engagement time always present',  $sig2['engagement_time_msec'], 100 );


/* --- osa_ca_next_action: CartFlows cart state changes --- */

check( 'first sight abandoned -> push',          osa_ca_next_action( null, 'abandoned' ), 'push' );
check( 'same state again -> skip',               osa_ca_next_action( 'abandoned', 'abandoned' ), 'skip' );
check( 'abandoned aged to lost -> record only',  osa_ca_next_action( 'abandoned', 'lost' ), 'record' );
check( 'lost again -> skip',                     osa_ca_next_action( 'lost', 'lost' ), 'skip' );
check( 'first sight lost (never pushed) -> push', osa_ca_next_action( null, 'lost' ), 'push' );
check( 'abandoned then recovered -> recover',    osa_ca_next_action( 'abandoned', 'completed' ), 'recover' );
check( 'first sight completed -> recover',       osa_ca_next_action( null, 'completed' ), 'recover' );

/* --- osa_ca_parse_sbjs / osa_ca_source_tag: abandoner traffic source --- */
check( 'sbjs: IG link in bio',     osa_ca_parse_sbjs( 'typ=utm|||src=ig|||mdm=social|||cmp=(none)|||cnt=link_in_bio' ), 'ig / social' );
check( 'sbjs: youtube referral',   osa_ca_parse_sbjs( 'typ=referral|||src=youtube.com|||mdm=referral|||cmp=(none)' ), 'youtube.com / referral' );
check( 'sbjs: direct -> empty',    osa_ca_parse_sbjs( 'typ=typein|||src=(direct)|||mdm=(none)' ), '' );
check( 'sbjs: garbage -> empty',   array( osa_ca_parse_sbjs( '' ), osa_ca_parse_sbjs( 'nonsense' ) ), array( '', '' ) );
check( 'sbjs: strips odd chars',   osa_ca_parse_sbjs( 'src=Evil<b>"x|||mdm=a\'b' ), 'evilbx / ab' );
check( 'tag: ig + instagram.com',  array( osa_ca_source_tag( 'ig / social' )[0], osa_ca_source_tag( 'l.instagram.com / referral' )[0] ), array( 'abandoned-src-instagram', 'abandoned-src-instagram' ) );
check( 'tag: youtube variants',    array( osa_ca_source_tag( 'youtube.com / referral' )[0], osa_ca_source_tag( 'm.youtube.com / referral' )[0], osa_ca_source_tag( 'youtube / social' )[0] ), array( 'abandoned-src-youtube', 'abandoned-src-youtube', 'abandoned-src-youtube' ) );
check( 'tag: others none',         array( osa_ca_source_tag( 'reddit.com / referral' ), osa_ca_source_tag( '' ), osa_ca_source_tag( 'google / organic' ) ), array( null, null, null ) );


/* --- MAP (MapPrice::shopper_state): pre-cart prices follow the storefront --- */

class WC_Product {
	public static $map_reads = 0; // MapPrice::state() reads the MAP meta once per call.
	public $meta = array();
	private $id;
	private $price;
	private $name;
	public function __construct( $id, $price, $name = '' ) { $this->id = $id; $this->price = $price; $this->name = $name; }
	public function get_id()    { return $this->id; }
	public function get_name()  { return '' !== $this->name ? $this->name : 'Piece ' . $this->id; }
	public function get_price() { return $this->price; }
	public function is_type( $t ) { return false; }
	public function get_parent_id() { return 0; }
	public function get_meta( $k, $single = true ) {
		if ( '_osa_map_price' === $k ) { self::$map_reads++; }
		return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : '';
	}
}
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s )  { return (string) $s; }
function get_permalink( $id ) { return 'https://example.test/p/' . $id; }
function site_url( $path = '' ) { return 'https://example.test' . $path; }

// No MAP on these (the verdict is memoised per product id, so the MAP
// fixtures below are other pieces).
$plain    = new WC_Product( 207, '470.00' );
$below    = new WC_Product( 8, '480.00' );
$above    = new WC_Product( 9, '520.00' );
$unpriced = new WC_Product( 10, '' );
$ids      = function ( $products ) { return array_map( function ( $p ) { return $p->get_id(); }, $products ); };
$coupon   = array( 'excluded' => array(), 'excl_sale' => false, 'excl_cats' => array(), 'label' => '$20 off' );

check( 'no MAP: view_item keeps the real price', osa_ga4_view_item_price( $plain ), 470.0 );
check( 'no MAP: digest tile keeps the real price', osa_na_price_label( $plain ), '$470.00' );
check( 'no MAP: digest sorts by the real price', $ids( osa_na_sort_by_price( array( $above, $below, $plain ) ) ), array( 207, 8, 9 ) );
check( 'no MAP: back-in-stock email keeps the real price', false !== strpos( osa_bis_email_html( null, $plain ), 'right now at <strong>$470.00</strong>' ), true );
$bis = osa_bis_email_html( null, $unpriced );
check( 'back-in-stock email of an unpriced piece reads Call for price (r1 #2)', false !== strpos( $bis, 'right now &mdash; <strong>Call for price</strong>' ), true );
check( 'back-in-stock email never prints $0.00 (r1 #2)', false === strpos( $bis, '$0.00' ), true );
check( 'back-in-stock email carries the neutral text by default', false !== strpos( $bis, \FflCore\Growth\Copy::DEFAULTS['bis_text'] ), true );
$GLOBALS['na_options']['ffl_core_growth_copy'] = array( 'bis_text' => 'Our runs are <strong>small</strong>.' );
check( "back-in-stock email carries the store's own text", false !== strpos( osa_bis_email_html( null, $unpriced ), 'Our runs are <strong>small</strong>.' ), true );
unset( $GLOBALS['na_options']['ffl_core_growth_copy'] );

// Piece 7 sits under a $499.99 MAP (the POS-pushed meta; MAP is minimum price).
$hidden       = new WC_Product( 7, '470.00' );
$hidden->meta = array( '_osa_map_price' => '499.99' );

check( 'MAP: view_item reports the MAP', osa_ga4_view_item_price( $hidden ), 499.99 );
check( 'MAP: view_item of a piece without MAP unchanged', osa_ga4_view_item_price( $above ), 520.0 );
check( 'MAP: digest tile prints the label', osa_na_price_label( $hidden ), 'Add to cart to see price' );
check( 'MAP: digest tile of a piece without MAP unchanged', osa_na_price_label( $below ), '$480.00' );
check( 'MAP: digest sorts the piece where it is advertised', $ids( osa_na_sort_by_price( array( $above, $below, $hidden ) ) ), array( 8, 7, 9 ) );
$bis = osa_bis_email_html( null, $hidden );
check( 'MAP: back-in-stock email prints the label', false !== strpos( $bis, 'right now &mdash; <strong>Add to cart to see price</strong>' ), true );
check( 'MAP: back-in-stock email never prints the price', false === strpos( $bis, '470' ), true );

// r1 #1: staff (the new-arrivals CLI) see the real price, then the label.
check( 'MAP: CLI label shows the real price and the MAP label (r1 #1)', osa_na_price_label( $hidden, true ), '$470.00 (hidden: Add to cart to see price)' );
check( 'MAP: CLI status and preview both print the staff label (r1 #1)', substr_count( file_get_contents( $ffl_root . 'includes/growth/newarrivals-cli.php' ), 'osa_na_price_label( $product, true )' ), 2 );

// r1 #4: the coupon panel flags a MAP-hidden piece; the coupon itself is untouched.
check( 'MAP: coupon preview flags the MAP-hidden piece (r1 #4)', osa_na_coupon_exclusions( $coupon, array( $hidden, $below ) ), array( 7 => 'MAP-hidden: "$20 off" would advertise a price below MAP' ) );

// r1 #5: one state() per piece however often the sort, the labels and the coupon ask.
$fresh = array( new WC_Product( 20, '900.00' ), new WC_Product( 21, '300.00' ), new WC_Product( 22, '600.00' ), new WC_Product( 23, '100.00' ) );
$fresh[2]->meta = array( '_osa_map_price' => '649.99' );
WC_Product::$map_reads = 0;
$listed = osa_na_listed_slice( $fresh );
foreach ( $listed as $p ) {
	osa_na_price_label( $p );
	osa_na_price_label( $p, true );
}
osa_na_coupon_exclusions( $coupon, $listed );
check( 'MAP: state() runs once per piece (r1 #5)', WC_Product::$map_reads, 4 );

// --- Drop-ship listings stay out of the digest (queue and send) ---
$GLOBALS['na_meta']    = array();
function get_post_meta( $id, $key, $single ) { return isset( $GLOBALS['na_meta'][ $id ] ) ? $GLOBALS['na_meta'][ $id ] : ''; }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['na_options'] ) ? $GLOBALS['na_options'][ $k ] : $d; }
function update_option( $k, $v ) { $GLOBALS['na_options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['na_options'][ $k ] ); return true; }
function wp_parse_id_list( $l ) { return array_values( array_unique( array_map( 'intval', (array) $l ) ) ); }
function get_post_status( $id ) { return 'publish'; }
function wc_get_product( $id ) { return $GLOBALS['gm_products'][ $id ] ?? new WC_Product( $id, '100.00' ); }
class WC_Product_In_Stock extends WC_Product { public function is_in_stock() { return true; } }
$GLOBALS['na_meta'] = array( 31 => 'Direct', 32 => 'To Store', 33 => '', 35 => ' Direct ' );
check( 'drop-ship: Direct and To Store are drop-ship', array( osa_na_is_drop_ship( 31 ), osa_na_is_drop_ship( 32 ), osa_na_is_drop_ship( 35 ) ), array( true, true, true ) );
check( 'drop-ship: "" (store sells its own unit) and no key are store stock', array( osa_na_is_drop_ship( 33 ), osa_na_is_drop_ship( 34 ) ), array( false, false ) );
check( 'drop-ship: send and status skip it', osa_na_product_state( 31, new WC_Product_In_Stock( 31, '100.00' ) ), 'skip: drop-ship' );
check( 'drop-ship: store stock still announced', osa_na_product_state( 34, new WC_Product_In_Stock( 34, '100.00' ) ), 'announce' );
$GLOBALS['na_options']['osa_na_queue'] = array( 31, 34 );
osa_na_on_mode_meta( 1, 34, '_osa_fulfillment_mode' );
osa_na_on_mode_meta( 1, 31, '_edit_lock' );
check( 'drop-ship: store stock and other keys leave the queue alone', osa_na_queue(), array( 31, 34 ) );
osa_na_on_mode_meta( 1, 31, '_osa_fulfillment_mode' );
check( 'drop-ship: its mode landing after publish takes it off the queue', osa_na_queue(), array( 34 ) );

/* --- osa_ca_remember_source: per-session source map --- */
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function wp_unslash( $v ) { return $v; }
$GLOBALS['na_options']['osa_ca_sources'] = array( 'old' => 'google / organic', 'sessa' => 'ig / social' );
$_COOKIE['sbjs_current'] = 'typ=utm|||src=ig|||mdm=social';
osa_ca_remember_source( 'sessa' );
check( 'remember: same source leaves order alone', array_keys( get_option( 'osa_ca_sources' ) ), array( 'old', 'sessa' ) );
$_COOKIE['sbjs_current'] = 'typ=referral|||src=youtube.com|||mdm=referral';
osa_ca_remember_source( 'old' );
check( 'remember: changed source moves to newest', get_option( 'osa_ca_sources' ), array( 'sessa' => 'ig / social', 'old' => 'youtube.com / referral' ) );
$_COOKIE['sbjs_current'] = 'typ=typein|||src=(direct)|||mdm=(none)';
osa_ca_remember_source( 'sessb' );
check( 'remember: direct records nothing', count( get_option( 'osa_ca_sources' ) ), 2 );
$GLOBALS['na_options']['osa_ca_sources'] = array();
for ( $i = 0; $i < OSA_CA_MAP_KEEP; $i++ ) { $GLOBALS['na_options']['osa_ca_sources'][ 's' . $i ] = 'x / y'; }
$_COOKIE['sbjs_current'] = 'src=ig|||mdm=social';
osa_ca_remember_source( 'snew' );
$m = get_option( 'osa_ca_sources' );
check( 'remember: prune keeps newest N, drops oldest', array( count( $m ), isset( $m['s0'] ), $m['snew'] ?? '' ), array( OSA_CA_MAP_KEEP, false, 'ig / social' ) );


/* --- model alerts: hubs come from the theme's "Label | URL | Image | slugs" rows --- */
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function admin_url( $p = '' ) { return 'https://example.test/wp-admin/' . $p; }
function wp_kses_post( $s ) { return $s; }
function wp_kses( $s, $allowed ) { return strip_tags( (string) $s, '<' . implode( '><', array_keys( $allowed ) ) . '>' ); }
function absint( $n ) { return abs( (int) $n ); }
function add_query_arg( $a, $b = '', $c = '' ) { return ( is_array( $a ) ? $b : $c ) . ( false === strpos( is_array( $a ) ? $b : $c, '?' ) ? '?' : '&' ) . http_build_query( is_array( $a ) ? $a : array( $a => $b ) ); }
function get_theme_mod( $k, $d = false ) { return $GLOBALS['ma_rows']; }
$GLOBALS['ma_rows'] = "Mosin-Nagant Rifles|/firearms/mosin-nagant/||m39,m91-30, M44\nSKS Rifles|/firearms/sks/||sks,type-56\nSlugless Row|/firearms/nothing/||\n|/firearms/nolabel/||x\nCZ Pistols|https://example.test/firearms/cz-75-85/|img.png|85,75\nDupe|/firearms/sks/||other";
$hubs = osa_ma_hubs();
check( 'hubs: slug = last path segment, in row order', array_keys( $hubs ), array( 'mosin-nagant', 'sks', 'cz-75-85' ) );
check( 'hubs: slug-less and label-less rows are not hubs; a duplicate slug keeps the first row', array( isset( $hubs['nothing'] ), isset( $hubs['nolabel'] ), $hubs['sks']['label'] ), array( false, false, 'SKS Rifles' ) );
check( 'hubs: filter slugs trimmed and lower-cased', $hubs['mosin-nagant']['filter'], array( 'm39', 'm91-30', 'm44' ) );
check( 'hubs: absolute row URL reduces to its path', $hubs['cz-75-85']['path'], '/firearms/cz-75-85/' );
check( 'hubs: a piece belongs to the hubs whose filter holds its pa_model slug', array( osa_ma_match_hubs( array( 'M39' ), $hubs ), osa_ma_match_hubs( array( 'type-56', '85' ), $hubs ), osa_ma_match_hubs( array( 'p08' ), $hubs ) ), array( array( 'mosin-nagant' ), array( 'sks', 'cz-75-85' ), array() ) );
check( 'hubs: unknown slug resolves to nothing', array( osa_ma_hub( 'nope' ) , osa_ma_hub( 'SKS' )['slug'] ), array( null, 'sks' ) );
check( 'tag slug round-trips', osa_ma_hub_from_tag_slug( osa_ma_tag_slug( 'mosin-nagant' ) ), 'mosin-nagant' );
check( 'tag slug: other tags are not alerts', osa_ma_hub_from_tag_slug( 'new-arrivals' ), '' );

// Which hub is an article "about": the one it links most; a tie is a roundup.
$home = 'example.test';
$a    = function ( $href ) { return '<a href="' . $href . '">x</a>'; };
check( 'article: one hub link', osa_ma_content_hub( '<p>' . $a( '/firearms/mosin-nagant/' ) . '</p>', $hubs, $home )['slug'], 'mosin-nagant' );
check( 'article: absolute own-host link, www, query and fragment', osa_ma_content_hub( $a( 'https://www.example.test/firearms/sks?filter=1#top' ), $hubs, $home )['slug'], 'sks' );
check( 'article: another host with the same path is not ours', osa_ma_content_hub( $a( 'https://evil.test/firearms/sks/' ), $hubs, $home ), null );
check( 'article: the most-linked hub wins', osa_ma_content_hub( $a( '/firearms/sks/' ) . $a( '/firearms/mosin-nagant/' ) . $a( '/firearms/mosin-nagant/' ), $hubs, $home )['slug'], 'mosin-nagant' );
check( 'article: a tie is a roundup -> no form', osa_ma_content_hub( $a( '/firearms/sks/' ) . $a( '/firearms/mosin-nagant/' ), $hubs, $home ), null );
check( 'article: no hub link, no links, other paths', array( osa_ma_content_hub( 'plain', $hubs, $home ), osa_ma_content_hub( $a( '/blog/x/' ), $hubs, $home ), osa_ma_content_hub( $a( '/firearms/' ), $hubs, $home ) ), array( null, null, null ) );

// Form: hidden hub + consent line + nonce url; unknown hub renders nothing.
$form = osa_ma_form_html( 'mosin-nagant', 'hub' );
check( 'form: carries src, hub, nonce url, honeypot and the consent line', array(
	false !== strpos( $form, 'name="src" value="model_alert"' ),
	false !== strpos( $form, 'name="hub" value="mosin-nagant"' ),
	false !== strpos( $form, 'data-nonce-url="https://example.test/wp-admin/admin-ajax.php?action=osa_capture_nonce"' ),
	false !== strpos( $form, 'name="company"' ),
	false !== strpos( $form, 'Unsubscribe anytime' ),
), array( true, true, true, true, true ) );
check( 'form: unknown hub renders nothing', array( osa_ma_form_html( 'nope' ), osa_ma_form_html( '' ) ), array( '', '' ) );

// Every capture form fetches its nonce at submit time, not only the model-alert one.
check( 'form: the plain signup form carries the nonce url too', false !== strpos( osa_capture_form_html( 'footer' ), 'data-nonce-url="https://example.test/wp-admin/admin-ajax.php?action=osa_capture_nonce"' ), true );

// Submission guards: nonce and rate limit (every form), then the hub — each refuses before FluentCRM is touched.
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function wp_verify_nonce( $n, $a ) { return 'osa_capture' === $a && 'good' === $n; }
function wp_send_json_error( $d, $code ) { throw new RuntimeException( (string) $code ); }
$GLOBALS['wpdb'] = new \FflCore\Tests\RateLimitDb();
$guard = function ( $post, $ip = '1.2.3.4' ) {
	$_POST = $post; $_SERVER['REMOTE_ADDR'] = $ip;
	try { osa_capture_guard(); return 'model_alert' === ( $post['src'] ?? '' ) ? osa_ma_request_hub()['slug'] : 'ok'; } catch ( RuntimeException $e ) { return (int) $e->getMessage(); }
};
check( 'guard: no nonce -> 403, whatever the form', array( $guard( array( 'src' => 'footer' ) ), $guard( array( 'src' => 'model_alert', 'hub' => 'sks' ) ) ), array( 403, 403 ) );
check( 'guard: stale nonce -> 403', $guard( array( 'nonce' => 'old', 'src' => 'footer' ) ), 403 );
check( 'guard: a refused nonce does not spend the limit', \FflCore\RateLimit::count( 'capture', '1.2.3.4', HOUR_IN_SECONDS ), 0 );
check( 'guard: unknown hub -> 400 (no arbitrary tags)', $guard( array( 'nonce' => 'good', 'src' => 'model_alert', 'hub' => 'whatever' ) ), 400 );
check( 'guard: good requests pass; the model alert returns its hub', array( $guard( array( 'nonce' => 'good', 'src' => 'footer' ) ), $guard( array( 'nonce' => 'good', 'src' => 'model_alert', 'hub' => 'sks' ) ) ), array( 'ok', 'sks' ) );
$last = null;
for ( $i = 0; $i < OSA_CAPTURE_RATE_LIMIT; $i++ ) { $last = $guard( array( 'nonce' => 'good', 'src' => 'footer' ), '9.9.9.9' ); }
check( 'guard: the limit-th request from one address passes, the next is 429', array( $last, $guard( array( 'nonce' => 'good', 'src' => 'footer' ), '9.9.9.9' ) ), array( 'ok', 429 ) );
check( 'guard: another address is unaffected', $guard( array( 'nonce' => 'good', 'src' => 'footer' ), '8.8.8.8' ), 'ok' );

// Digest variants: every contact in exactly one version, matched pieces pinned.
function mk_piece( $id, $price, $name = '' ) { return new WC_Product( $id, $price, $name ); }
$pieces = array();
foreach ( array( 1 => '900', 2 => '800', 3 => '700', 4 => '600', 5 => '500', 6 => '400', 7 => '300', 8 => '200', 9 => '650', 10 => '150' ) as $id => $price ) {
	$pieces[] = new WC_Product( 100 + $id, $price ); // 1xx: clear of the MAP fixtures above
}
$ph = array( 109 => array( 'mosin-nagant' ), 110 => array( 'sks' ), 103 => array( 'mosin-nagant', 'sks' ) );

$plan = osa_na_plan_variants( $pieces, $ph, array( 1, 2, 3, 4 ), array( 2 => array( 'mosin-nagant' ), 3 => array( 'cz-75-85' ), 4 => array( 'sks', 'mosin-nagant' ), 20 => array( 'sks' ), 21 => array( 'cz-75-85' ) ) );
check( 'variants: groups keyed by matched-hub set, plain first', array_keys( $plan ), array( '', 'mosin-nagant', 'mosin-nagant,sks', 'sks' ) );
check( 'variants: a hub nothing listed matches is ignored (3 stays on the plain digest)', $plan['']['ids'], array( 1, 3 ) );
check( 'variants: alert-only contact with a match is mailed, without one is not', array( $plan['sks']['ids'], in_array( 21, $plan['']['ids'], true ) ), array( array( 20 ), false ) );
check( 'variants: two matched hubs make their own group', $plan['mosin-nagant,sks']['ids'], array( 4 ) );
$all = array(); foreach ( $plan as $g ) { $all = array_merge( $all, $g['ids'] ); }
check( 'variants: one email per contact -- no id appears twice', count( $all ), count( array_unique( $all ) ) );
$none = osa_na_plan_variants( $pieces, $ph, array( 1, 2 ), array() );
check( 'variants: no alerts = a single plain group', array_keys( $none ), array( '' ) );

$pick = osa_na_pin_pieces( $pieces, array( 'mosin-nagant' ), $ph );
check( 'pin: matches first, cheapest first (109 at 650 before 103 at 700), then the plain digest, cheapest first', osa_na_ids( $pick['listed'] ), array( 109, 103, 107, 106, 105, 104, 102, 101 ) );
check( 'pin: the cap is unchanged', count( $pick['listed'] ), OSA_NA_MAX_LISTED );
check( 'pin: a match past the base cap still makes it (109 was ninth in listing order)', in_array( 109, osa_na_ids( $pick['listed'] ), true ) && ! in_array( 108, osa_na_ids( $pick['listed'] ), true ), true );
$many = array(); $mh = array();
for ( $i = 1; $i <= 12; $i++ ) { $many[] = new WC_Product( $i, (string) ( 100 + $i ) ); $mh[ $i ] = array( 'sks' ); }
$pk = osa_na_pin_pieces( $many, array( 'sks' ), $mh );
check( 'pin: more matches than the cap -> exactly the cap, all pinned', array( count( $pk['listed'] ), count( $pk['pinned'] ) ), array( OSA_NA_MAX_LISTED, OSA_NA_MAX_LISTED ) );
$base_ids = osa_na_ids( osa_na_listed_slice( $pieces ) );
$plain    = osa_na_pin_pieces( $pieces, array( 'cz-75-85' ), $ph );
check( 'pin: matching nothing is exactly the plain digest slice', array( osa_na_ids( $plain['listed'] ), $plain['pinned'] ), array( $base_ids, array() ) );

$p39 = new WC_Product( 31, '500', 'Finnish M39 Mosin-Nagant 7.62x54R' );
check( 'subject: one piece is named, the rest counted', osa_na_variant_subject( array( $p39 ), array( 'Mosin-Nagant Rifles' ), 6 ), 'New Finnish M39 Mosin-Nagant 7.62x54R just listed + 5 more' );
check( 'subject: only piece, no "+ 0 more"', osa_na_variant_subject( array( $p39 ), array( 'Mosin-Nagant Rifles' ), 1 ), 'New Finnish M39 Mosin-Nagant 7.62x54R just listed' );
check( 'subject: several of one model name the model', osa_na_variant_subject( array( $p39, $p39 ), array( 'Mosin-Nagant Rifles' ), 4 ), '2 new Mosin-Nagant Rifles just listed + 2 more' );
check( 'subject: two models', osa_na_variant_subject( array( $p39, $p39 ), array( 'A', 'B' ), 2 ), 'New A & B just listed' );
check( 'subject: three models stay short', osa_na_variant_subject( array( $p39, $p39, $p39 ), array( 'A', 'B', 'C' ), 3 ), 'New pieces for your model alerts' );
check( 'subject: a long piece name is cut at a word', strlen( osa_na_short_name( str_repeat( 'Mosin ', 30 ) ) ) <= 62, true );

$v = osa_na_variant_from( $pieces, array( 'mosin-nagant' ), $ph, $hubs );
check( 'variant: overflow counts what the email does not show', $v['overflow'], count( $pieces ) - OSA_NA_MAX_LISTED );
check( 'variant: pin info for the email intro and alertNN tiles', $v['pin'], array( 'count' => 2, 'labels' => array( 'Mosin-Nagant Rifles' ) ) );
check( 'variant: an operator --subject applies to every version', osa_na_variant_from( $pieces, array( 'sks' ), $ph, $hubs, 'Spring list' )['subject'], 'Spring list' );
check( 'build: no alert tags in the CRM = one plain version, audience untouched', array( count( $bv = osa_na_build_variants( $pieces, osa_na_listed_slice( $pieces ), 'S', false, array( (object) array( 'id' => 1 ) ) ) ), $bv[0]['subject'], count( $bv[0]['contacts'] ), $bv[0]['pin'] ), array( 1, 'S', 1, null ) );
$cap = array( (object) array( 'id' => 5 ) );
check( 'summary is plain data', osa_na_variant_summary( array( array_merge( $v, array( 'contacts' => $cap ) ) ) )[0]['recipients'], 1 );


/* --- server-side payment_failed: one event per checkout order, only when a real payment failed --- */
class WP_Error { private $m; public function __construct( $c = '', $m = '' ) { $this->m = $m; } public function get_error_message() { return $this->m; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_parse_args( $a, $d = array() ) { return array_merge( $d, (array) $a ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function current_time( $t ) { return '2026-11-07 12:00:00'; }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
$GLOBALS['mp_posts']  = array();
$GLOBALS['mp_answer'] = array( 'code' => 204 );
function wp_remote_post( $url, $args ) { $GLOBALS['mp_posts'][] = json_decode( $args['body'], true ); $a = $GLOBALS['mp_answer']; return $a instanceof WP_Error ? $a : $a; }

class WC_Failing_Order extends WC_Order {
	public $notes = array();
	public $saved = 0;
	private $via; private $paid; private $m = array();
	public function __construct( $id, $via = 'store-api', $paid = null, array $meta = array() ) { parent::__construct( $id, $meta ); $this->via = $via; $this->paid = $paid; $this->m = $meta; }
	public function get_created_via()     { return $this->via; }
	public function get_date_paid()       { return $this->paid; }
	public function get_order_number()    { return (string) ( 9000 + $this->get_id() ); }
	public function get_total()           { return '589.00'; }
	public function get_currency()        { return 'USD'; }
	public function get_payment_method()  { return 'payroc'; }
	public function get_meta( $k )        { return isset( $this->m[ $k ] ) ? $this->m[ $k ] : ''; }
	public function update_meta_data( $k, $v ) { $this->m[ $k ] = $v; }
	public function save()                { $this->saved++; }
	public function add_order_note( $n )  { $this->notes[] = $n; }
}
$GLOBALS['na_options']['osa_ga4_settings'] = array( 'api_secret' => 'sekret', 'measurement_id' => 'G-TEST' );
$posts = function () { return count( $GLOBALS['mp_posts'] ); };

$o = new WC_Failing_Order( 7, 'store-api', null, array( '_ga4_client_id' => '111.222', '_ga4_session_id' => '1756000001' ) );
$body = osa_ga4_build_payment_failed_body( $o, 'failed' );
$ev   = $body['events'][0];
check( 'payment_failed: the visitor\'s own client_id and session', array( $body['client_id'], $ev['params']['session_id'] ), array( '111.222', '1756000001' ) );
check( 'payment_failed: event name and params', array( $ev['name'], $ev['params']['order_id'], $ev['params']['value'], $ev['params']['currency'], $ev['params']['payment_method'], $ev['params']['failure'] ), array( 'payment_failed', '9007', 589.0, 'USD', 'payroc', 'failed' ) );
check( 'payment_failed: nothing about the customer', array_keys( $ev['params'] ), array( 'order_id', 'value', 'currency', 'payment_method', 'failure', 'engagement_time_msec', 'session_id' ) );
$blind = osa_ga4_build_payment_failed_body( new WC_Failing_Order( 8 ), 'failed' );
check( 'payment_failed: cookie-less order reuses the purchase fallback client_id', $blind['client_id'], osa_ga4_fallback_client_id( new WC_Order( 8 ) ) );

osa_ga4_on_order_failed( 7, $o );
check( 'payment_failed: sent once and marked on the order', array( $posts(), $o->get_meta( '_ga4_mp_payment_failed_sent' ) !== '', $o->saved ), array( 1, true, 1 ) );
osa_ga4_on_order_failed( 7, $o );
osa_ga4_on_order_cancelled( 7, $o );
check( 'payment_failed: idempotent per order (failed again, then cancelled)', $posts(), 1 );

$admin = new WC_Failing_Order( 20, 'admin' );
osa_ga4_on_order_failed( 20, $admin );
check( 'payment_failed: an admin-created order is not payment friction', $posts(), 1 );

$cancel = new WC_Failing_Order( 21, 'checkout' );
osa_ga4_on_order_cancelled( 21, $cancel );
check( 'payment_failed: pending -> cancelled unpaid is sent, failure=cancelled_unpaid', array( $posts(), $GLOBALS['mp_posts'][1]['events'][0]['params']['failure'] ), array( 2, 'cancelled_unpaid' ) );
osa_ga4_on_order_cancelled( 22, new WC_Failing_Order( 22, 'checkout', new DateTime() ) );
check( 'payment_failed: a cancelled order that had been paid is not a failed payment', $posts(), 2 );

$flaky = new WC_Failing_Order( 23 );
$GLOBALS['mp_answer'] = array( 'code' => 500 );
osa_ga4_on_order_failed( 23, $flaky );
check( 'payment_failed: HTTP 500 is noted and NOT marked sent', array( $flaky->get_meta( '_ga4_mp_payment_failed_sent' ), $flaky->notes ), array( '', array( 'GA4 MP payment_failed HTTP 500' ) ) );
$GLOBALS['mp_answer'] = array( 'code' => 204 );
osa_ga4_on_order_failed( 23, $flaky );
check( 'payment_failed: retried on the next transition, then sent once', array( $posts(), $flaky->get_meta( '_ga4_mp_payment_failed_sent' ) !== '' ), array( 4, true ) );

$GLOBALS['na_options']['osa_ga4_settings'] = array( 'api_secret' => 'sekret', 'measurement_id' => 'G-TEST', 'payment_failed' => '0' );
osa_ga4_on_order_failed( 24, new WC_Failing_Order( 24 ) );
$GLOBALS['na_options']['osa_ga4_settings'] = array();
osa_ga4_on_order_failed( 25, new WC_Failing_Order( 25 ) );
check( 'payment_failed: switched off, or no MP secret = silent', $posts(), 4 );
$GLOBALS['na_options']['osa_ga4_settings'] = array( 'api_secret' => 'sekret', 'measurement_id' => 'G-TEST' );
check( 'purchase payload untouched by the identity refactor', osa_ga4_build_purchase_body( new WC_Order_With_Items( 4558, array( '_ga4_client_id' => '111.222', '_ga4_session_id' => '1756000001' ) ) )['client_id'], '111.222' );

/* --- checkout funnel JS: run the real generated script under node with fake stores --- */
$node = trim( (string) shell_exec( 'command -v node' ) );
if ( '' === $node ) {
	check( 'node is installed (the checkout script runs under it)', $node, 'a path' );
} else {
	$harness = <<<'JS'
const src = require('fs').readFileSync(0, 'utf8').split('\n=====\n');
const once = src[0], ck = src[1];
function run(opts) {
	const events = [], subs = []; let mw = null;
	const store = Object.assign({}, opts.stored || {});
	const win = {
		fflCoreBlockConfig: { cartMeta: { hasFirearm: opts.firearm !== false } },
		addEventListener() {},
		gtag() { events.push(Array.from(arguments)); },
		sessionStorage: opts.brokenStorage
			? { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); }, removeItem() {} }
			: { getItem: k => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = v; }, removeItem: k => { delete store[k]; } },
	};
	const st = {
		cart: {
			needsShipping: opts.needsShipping !== false,
			items: [{ id: 5, sku: 'M39-1', name: 'Finnish M39', quantity: 1, prices: { price: '58900' } }],
			totals: { currency_code: 'USD', currency_minor_unit: 2 },
			shippingAddress: opts.address === false ? {} : { address_1: '1 Main', city: 'Plano', state: 'TX', postcode: '75075', country: 'US' },
			shippingRates: [{ shipping_rates: [{ rate_id: 'flat:1', name: 'Flat rate', selected: opts.rate !== false }] }],
			extensions: {},
		},
		checkout: { processing: false, pickup: !!opts.pickup },
		payment: { active: 'payroc' },
	};
	win.wp = {
		data: {
			select: k => ({
				'wc/store/cart': { getCartData: () => st.cart },
				'wc/store/checkout': { isProcessing: () => st.checkout.processing, prefersCollection: () => st.checkout.pickup },
				'wc/store/payment': { getActivePaymentMethod: () => st.payment.active },
			})[k],
			subscribe: f => subs.push(f),
		},
		apiFetch: { use: f => { mw = f; } },
	};
	global.window = win;
	new Function('window', once + '\n' + ck)(win);
	return { events, st, subs, win,
		fire: () => subs.forEach(f => f()),
		pushFfl: async ffl => { await mw({ path: '/wc/store/v1/cart/extensions', data: { namespace: 'ffl-core', data: { ffl } } }, () => Promise.resolve()); },
	};
}
const names = r => r.events.map(e => e[1]);
(async () => {
	const out = {};
	let r = run({ firearm: true }); r.fire();
	out.firearm_no_ffl = names(r);
	await r.pushFfl({ license_number: 'x' }); r.fire(); r.fire();
	out.firearm_ffl = names(r);
	out.shipping_params = r.events[0][2];
	r.st.checkout.processing = true; r.fire(); r.fire();
	out.place_order = names(r);
	out.payment_params = r.events[1][2];
	r.st.checkout.processing = false; r.fire(); r.st.checkout.processing = true; r.fire();
	out.retry = names(r);
	r = run({ firearm: false }); r.fire(); r.fire();
	out.plain_cart = names(r);
	r = run({ firearm: false, rate: false }); r.fire();
	out.no_rate = names(r);
	r = run({ firearm: false, address: false }); r.fire();
	out.no_address = names(r);
	r = run({ firearm: false, address: false, pickup: true }); r.fire();
	out.pickup = names(r);
	r = run({ firearm: false, needsShipping: false }); r.fire();
	out.no_shipping = names(r);
	r = run({ firearm: false, stored: { osa_ga4_asi: '1' } }); r.fire();
	out.second_page_load = names(r);
	r = run({ firearm: false, brokenStorage: true }); r.fire(); r.fire();
	out.broken_storage = names(r);
	r = run({ firearm: false, needsShipping: false }); r.st.checkout.processing = true; r.fire();
	out.no_shipping_pay = names(r);
	r = run({ firearm: true }); await r.pushFfl({ license_number: 'x' }); r.fire(); await r.pushFfl(null); r.st.cart.shippingRates[0].shipping_rates[0].selected = true;
	out.ffl_set = names(r);
	// guard in isolation
	const w = { sessionStorage: { getItem() { throw 1; }, setItem() { throw 1; } } };
	new Function('window', once)(w);
	out.once_broken = [w.osaGa4Once('k'), w.osaGa4Once('k'), w.osaGa4Once('j')];
	console.log(JSON.stringify(out));
})();
JS;
	$cfgjs = osa_ga4_checkout_js( array( 'fflSelected' => false ) );
	// Split the generated script back into guard + body for the harness (it prepends the guard).
	$guard = osa_ga4_once_js();
	$body  = substr( $cfgjs, strlen( $guard ) );
	$tmp   = tempnam( sys_get_temp_dir(), 'osa-ck' );
	file_put_contents( $tmp, $harness );
	$proc = proc_open( array( $node, $tmp ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	fwrite( $pipes[0], $guard . "\n=====\n" . $body );
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	proc_close( $proc );
	unlink( $tmp );
	$r = json_decode( trim( $stdout ), true );
	if ( ! is_array( $r ) ) {
		check( 'checkout JS ran under node', $stderr . $stdout, 'json' );
	} else {
		check( 'checkout JS: firearm cart without an FFL fires nothing', $r['firearm_no_ffl'], array() );
		check( 'checkout JS: add_shipping_info fires once the FFL is chosen, not again on later store changes', $r['firearm_ffl'], array( 'add_shipping_info' ) );
		check( 'checkout JS: add_shipping_info carries value/currency/items/tier like begin_checkout', array( $r['shipping_params']['value'], $r['shipping_params']['currency'], $r['shipping_params']['items'][0]['item_id'], $r['shipping_params']['shipping_tier'] ), array( 589, 'USD', 'M39-1', 'Flat rate' ) );
		check( 'checkout JS: Place Order fires add_payment_info once per attempt', $r['place_order'], array( 'add_shipping_info', 'add_payment_info' ) );
		check( 'checkout JS: add_payment_info carries payment_type and the cart', array( $r['payment_params']['payment_type'], $r['payment_params']['value'] ), array( 'payroc', 589 ) );
		check( 'checkout JS: a retried Place Order is a new attempt', $r['retry'], array( 'add_shipping_info', 'add_payment_info', 'add_payment_info' ) );
		check( 'checkout JS: plain cart needs no FFL, once only', $r['plain_cart'], array( 'add_shipping_info' ) );
		check( 'checkout JS: no selected rate / no address / no shipping needed = no event', array( $r['no_rate'], $r['no_address'], $r['no_shipping'] ), array( array(), array(), array() ) );
		check( 'checkout JS: local pickup needs no address', $r['pickup'], array( 'add_shipping_info' ) );
		check( 'checkout JS: already counted in this browser session (second page load) = no event', $r['second_page_load'], array() );
		check( 'checkout JS: blocked sessionStorage still fires once, not on every store change', $r['broken_storage'], array( 'add_shipping_info' ) );
		check( 'checkout JS: a cart that needs no shipping still reports add_payment_info (and never add_shipping_info)', $r['no_shipping_pay'], array( 'add_payment_info' ) );
		check( 'checkout JS: clearing the FFL withdraws the selection (event already counted stays counted)', $r['ffl_set'], array( 'add_shipping_info' ) );
		check( 'once guard: first true, repeat false, other key true -- even when storage throws', $r['once_broken'], array( true, false, true ) );
	}
}
check( 'begin_checkout is wrapped in the once guard', false !== strpos( file_get_contents( $ffl_root . 'includes/growth/analytics.php' ), "array( \$name, \$data, 'osa_ga4_bc' )" ), true );
check( 'checkout keys cleared on the thank-you page cover both guarded events', osa_ga4_checkout_keys(), array( 'osa_ga4_bc', 'osa_ga4_asi' ) );

/* --- osa_poscust_normalize: POS customer batch rows --- */
function sanitize_email( $e ) { return preg_replace( '/[^a-zA-Z0-9.@_+\-]/', '', trim( (string) $e ) ); }
function is_email( $e ) { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
$pc = osa_poscust_normalize( array(
	array( 'customer' => 'C1', 'email' => ' Ann@Example.com ', 'first_name' => '  Ann ', 'last_name' => 'Lee', 'modified' => 'x' ),
	array( 'customer' => 'C2', 'email' => 'not-an-email' ),
	array( 'customer' => 'C3' ),
	array( 'customer' => 'C4', 'email' => 'ann@example.com', 'first_name' => 'Dup' ),
	array( 'customer' => 'C5', 'email' => array( 'a@b.co' ) ),
	'junk',
	array( 'customer' => 'C6', 'email' => 'bob@example.com', 'first_name' => str_repeat( 'x', 300 ), 'last_name' => 42 ),
) );
check( 'poscust: valid rows kept, email sanitized, names trimmed', $pc['rows'][0], array( 'email' => 'Ann@Example.com', 'first_name' => 'Ann', 'last_name' => 'Lee' ) );
check( 'poscust: invalid / missing / non-string / non-array / case-insensitive duplicate rows skipped and counted', array( count( $pc['rows'] ), $pc['skipped'] ), array( 2, 5 ) );
check( 'poscust: name capped at 192, non-string name = empty', array( strlen( $pc['rows'][1]['first_name'] ), $pc['rows'][1]['last_name'] ), array( 192, '' ) );
check( 'poscust: non-array customers = nothing', osa_poscust_normalize( 'x' ), array( 'rows' => array(), 'skipped' => 1 ) );

/* --- capture slide-in: the show clock waits for the theme's age gate ---
 * Runs the widget's real inline script under node with a stub DOM. Skipped
 * (not failed) when node is not installed. */
function is_admin() { return false; }
ob_start();
osa_capture_widget();
$cap_html = ob_get_clean();
preg_match_all( '#<script>(.*?)</script>#s', $cap_html, $cap_js );
$cap_js  = end( $cap_js[1] );
$node    = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
if ( '' === $node ) {
	check( 'node is installed (the slide-in script runs under it)', $node, 'a path' );
} else {
	$harness = <<<'JS'
const vm = require('vm');
const script = process.argv[2];
function run(gate) { // gate: null (absent) | {display:'block'|'none'}
	const timers = [], observers = [];
	const box = { hidden: true, querySelector: () => ({ addEventListener() {} }) };
	const ctx = {
		localStorage: { getItem: () => null, setItem() {}, removeItem() {} },
		document: { readyState: 'complete', documentElement: {}, body: {}, addEventListener() {},
			getElementById: (id) => id === 'osa-cap' ? box : (id === 'osa-age-gate' ? gate : null) },
		window: { addEventListener() {} },
		getComputedStyle: (el) => ({ display: el.display }),
		setTimeout: (fn, ms) => timers.push(ms),
		MutationObserver: class { constructor(cb) { this.cb = cb; observers.push(this); } observe() {} disconnect() { this.off = true; } },
		Date,
	};
	vm.runInNewContext(script, ctx);
	return { timers, observers };
}
const out = {};
out.noGate = run(null).timers.length;
out.confirmedGate = run({ display: 'none' }).timers.length;
const g = { display: 'block' };
const r = run(g);
out.gateUp = r.timers.length;
g.display = 'none'; r.observers.forEach((o) => !o.off && o.cb());
out.afterGate = r.timers.length;
process.stdout.write(JSON.stringify(out));
JS;
	$hf = tempnam( sys_get_temp_dir(), 'capjs' );
	file_put_contents( $hf, $harness );
	$res = json_decode( (string) shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( $hf ) . ' ' . escapeshellarg( $cap_js ) . ' 2>&1' ), true );
	unlink( $hf );
	check(
		'capture slide-in: clock starts at once with no gate or a confirmed gate, waits while the gate is up, starts when it closes',
		$res,
		array( 'noGate' => 1, 'confirmedGate' => 1, 'gateUp' => 0, 'afterGate' => 1 )
	);
}

/* --- pos-events: guarded emit + payload builders --- */
function wp_get_referer() { return $GLOBALS['pe_referer']; }
$GLOBALS['pe_referer'] = 'https://example.test/firearms/mosin-nagant/?utm=x';
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';

check( 'pos emit: no ffl-core Events class -> false, no error', array( osa_pos_emit( 'contact.subscribed', array( 'email' => 'a@b.co' ) ), osa_pos_emit( 'alert.requested', array() ) ), array( false, false ) );

$sub = osa_pos_subscribed_payload( array(
	'email' => "  Jane.Doe@Example.COM \n", 'first_name' => ' Jane ', 'last_name' => '', 'source' => 'New Arrivals capture (slidein)',
	'page_url' => 'https://example.test/x', 'ip' => '203.0.113.7', 'tags' => array( 'new-arrivals', 'Bad Tag', 'ok-2', 'new-arrivals', str_repeat( 'a', 61 ), 'x_y', '' ),
) );
check( 'subscribed payload: email lower-cased + trimmed, empty keys gone, only slug-shaped unique tags kept', $sub, array(
	'email' => 'jane.doe@example.com', 'first_name' => 'Jane', 'source' => 'New Arrivals capture (slidein)',
	'page_url' => 'https://example.test/x', 'ip' => '203.0.113.7', 'tags' => array( 'new-arrivals', 'ok-2' ),
) );
check( 'subscribed payload: minimal input = email only; no tags key when none survive', osa_pos_subscribed_payload( array( 'email' => 'A@B.co', 'tags' => array( 'No Good' ) ) ), array( 'email' => 'a@b.co' ) );
check( 'subscribed payload: no email -> nothing to send', osa_pos_subscribed_payload( array( 'email' => '  ', 'source' => 'x' ) ), array() );
$long = osa_pos_subscribed_payload( array( 'email' => 'a@b.co', 'first_name' => str_repeat( 'é', 200 ), 'last_name' => str_repeat( 'n', 200 ), 'source' => str_repeat( 's', 200 ), 'page_url' => 'https://e.test/' . str_repeat( 'u', 600 ) ) );
check( 'subscribed payload: names/source cut to 140 (by character), url to 500', array( mb_strlen( $long['first_name'] ), strlen( $long['last_name'] ), strlen( $long['source'] ), strlen( $long['page_url'] ) ), array( 140, 140, 140, 500 ) );
check( 'subscribed payload: only http(s) page_url survives', array(
	isset( osa_pos_subscribed_payload( array( 'email' => 'a@b.co', 'page_url' => 'javascript:alert(1)' ) )['page_url'] ),
	isset( osa_pos_subscribed_payload( array( 'email' => 'a@b.co', 'page_url' => '/relative' ) )['page_url'] ),
	isset( osa_pos_subscribed_payload( array( 'email' => 'a@b.co', 'page_url' => 'HTTP://e.test/' ) )['page_url'] ),
), array( false, false, true ) );

check( 'alert payload (back_in_stock): all product fields, email lower-cased', osa_pos_alert_payload( array(
	'email' => 'Buyer@Example.com', 'kind' => 'back_in_stock', 'sku' => 'SKU-1', 'product_id' => '123', 'product_name' => 'Mosin M91/30', 'url' => 'https://example.test/p/1',
	'model_key' => '', 'model_label' => '',
) ), array( 'email' => 'buyer@example.com', 'kind' => 'back_in_stock', 'sku' => 'SKU-1', 'product_id' => 123, 'product_name' => 'Mosin M91/30', 'url' => 'https://example.test/p/1' ) );
check( 'alert payload (model): key + label only', osa_pos_alert_payload( array( 'email' => 'a@b.co', 'kind' => 'model', 'model_key' => 'mosin-nagant', 'model_label' => 'Mosin-Nagant Rifles', 'product_id' => 0, 'sku' => '' ) ), array( 'email' => 'a@b.co', 'kind' => 'model', 'model_key' => 'mosin-nagant', 'model_label' => 'Mosin-Nagant Rifles' ) );
check( 'alert payload: unknown kind or no email -> nothing; bad url and negative id dropped; name cut to 140', array(
	osa_pos_alert_payload( array( 'email' => 'a@b.co', 'kind' => 'other' ) ),
	osa_pos_alert_payload( array( 'kind' => 'model' ) ),
	osa_pos_alert_payload( array( 'email' => 'a@b.co', 'kind' => 'back_in_stock', 'url' => 'ftp://x', 'product_id' => -4, 'product_name' => str_repeat( 'p', 300 ) ) ),
), array( array(), array(), array( 'email' => 'a@b.co', 'kind' => 'back_in_stock', 'product_name' => str_repeat( 'p', 140 ) ) ) );

// With an ffl-core Events class present: emit passes through, and a throwing queue never reaches the caller.
eval( 'namespace FflCore\Pos; final class Events { public static $sent = array(); public static function emit( string $type, array $data ): bool { if ( "boom" === $type ) { throw new \RuntimeException( "x" ); } if ( "nope" === $type ) { return false; } self::$sent[] = array( $type, $data ); return true; } }' );
check( 'pos emit: queued -> true and the event arrives as given', array( osa_pos_emit( 'contact.subscribed', array( 'email' => 'a@b.co' ) ), \FflCore\Pos\Events::$sent ), array( true, array( array( 'contact.subscribed', array( 'email' => 'a@b.co' ) ) ) ) );
check( 'pos emit: ffl-core declines -> false; ffl-core throws -> false, no exception; empty data is never sent', array( osa_pos_emit( 'nope', array( 'a' => 1 ) ), osa_pos_emit( 'boom', array( 'a' => 1 ) ), osa_pos_emit( 'contact.subscribed', array() ), count( \FflCore\Pos\Events::$sent ) ), array( false, false, false, 1 ) );

// The capture call sites: what actually gets queued.
\FflCore\Pos\Events::$sent = array();
osa_capture_emit_subscribed( 'New@Example.com', 'New Arrivals capture (footer)', array( 'new-arrivals' ) );
osa_capture_emit_back_in_stock( 'new@example.com', 'Mosin M44', 0, 'https://example.test/p/9' );
check( 'capture call sites: subscribed carries source/tags/referer/ip; back-in-stock without a resolvable id keeps the posted name+url and no product_id', \FflCore\Pos\Events::$sent, array(
	array( 'contact.subscribed', array( 'email' => 'new@example.com', 'source' => 'New Arrivals capture (footer)', 'page_url' => 'https://example.test/firearms/mosin-nagant/?utm=x', 'ip' => '203.0.113.7', 'tags' => array( 'new-arrivals' ) ) ),
	array( 'alert.requested', array( 'email' => 'new@example.com', 'kind' => 'back_in_stock', 'product_name' => 'Mosin M44', 'url' => 'https://example.test/p/9' ) ),
) );
\FflCore\Pos\Events::$sent = array();
$GLOBALS['pe_referer'] = false; // no usable referer
osa_capture_emit_subscribed( 'x@y.co', 'Back-in-stock: Mosin M44', array() );
check( 'capture call sites: no referer and no tag -> those keys are simply absent', \FflCore\Pos\Events::$sent[0][1], array( 'email' => 'x@y.co', 'source' => 'Back-in-stock: Mosin M44', 'ip' => '203.0.113.7' ) );

\FflCore\Pos\Events::$sent = array();
class FakeContact { public $email = 'Asker@Example.com'; public $tags = null; public function attachTags( $ids ) {} }
eval( 'namespace FluentCrm\\App\\Models; class Tag { public $id = 7; public $slug; public static function where( $k, $v ) { return new self(); } public function first() { return $this; } }' ); // find-or-create resolves to an existing tag
$mt = osa_ma_tag_contact( new FakeContact(), $hubs['mosin-nagant'] );
// The contact.subscribed that goes with it is the AJAX handler's (tests/no-fluentcrm.php checks both, with and without FluentCRM).
check( 'model alert: tagging the contact queues alert.requested kind=model with hub slug + label', \FflCore\Pos\Events::$sent, array(
	array( 'alert.requested', array( 'email' => 'asker@example.com', 'kind' => 'model', 'model_key' => 'mosin-nagant', 'model_label' => 'Mosin-Nagant Rifles' ) ),
) );

/* --- pos-events: Fluent Forms sign-ups --- */
check( 'interest slugs: checkbox list and comma string slug the same way as the POS importer', array(
	osa_pos_interest_slugs( array( 'Handguns', 'Vintage & collectible', ' ', 'Optics & accessories' ) ),
	osa_pos_interest_slugs( 'Rifles, Ammo;Shotguns' ),
	osa_pos_interest_slugs( null ),
), array( array( 'handguns', 'vintage-collectible', 'optics-accessories' ), array( 'rifles', 'ammo', 'shotguns' ), array() ) );
check( 'subscribed payload: interests kept only as unique slugs of at most 50', osa_pos_subscribed_payload( array( 'email' => 'a@b.co', 'interests' => array( 'ammo', 'ammo', 'Bad', str_repeat( 'i', 51 ) ) ) ), array( 'email' => 'a@b.co', 'interests' => array( 'ammo' ) ) );

class FakeRel { private $rows; public function __construct( array $slugs ) { $this->rows = array_map( function ( $s ) { return (object) array( 'slug' => $s ); }, $slugs ); } public function get() { return $this->rows; } }
class FakeSubscriber {
	public $email = 'Insider@Example.com'; public $first_name = 'Ann'; public $last_name = 'Lee'; public $status = 'subscribed'; public $custom = array();
	public function tags() { return new FakeRel( array( 'insider-qr-2026-11', 'sent-new-arrivals-20261201', 'opened-new-arrivals-20261201' ) ); }
	public function lists() { return new FakeRel( array( 'cga-insider-list' ) ); }
	public function custom_fields() { return $this->custom; }
}
\FflCore\Pos\Events::$sent = array();
$fs         = new FakeSubscriber();
$fs->custom = array( 'interests' => array( 'Handguns', 'Vintage & collectible' ) );
osa_pos_fluentform_signup( $fs, (object) array( 'ip' => '198.51.100.4', 'source_url' => 'https://cga.test/insider/' ), (object) array( 'title' => 'CGA Insider Sign-Up' ) );
check( 'fluent forms: a subscribed sign-up reports names, form, page, ip, tags + lists (no sent-/opened-), interests', \FflCore\Pos\Events::$sent, array(
	array( 'contact.subscribed', array(
		'email' => 'insider@example.com', 'first_name' => 'Ann', 'last_name' => 'Lee', 'source' => 'Fluent Forms: CGA Insider Sign-Up',
		'page_url' => 'https://cga.test/insider/', 'ip' => '198.51.100.4', 'tags' => array( 'insider-qr-2026-11', 'cga-insider-list' ),
		'interests' => array( 'handguns', 'vintage-collectible' ),
	) ),
) );
\FflCore\Pos\Events::$sent = array();
$fs->custom = array( 'interests' => 'Rifles, Optics & accessories' );
osa_pos_fluentform_signup( $fs );
check( 'fluent forms: interests stored as one comma string come through as slugs; no entry/form -> bare source', array( \FflCore\Pos\Events::$sent[0][1]['interests'], \FflCore\Pos\Events::$sent[0][1]['source'] ), array( array( 'rifles', 'optics-accessories' ), 'Fluent Forms:' ) );
\FflCore\Pos\Events::$sent = array();
foreach ( array( 'pending', 'unsubscribed', 'bounced' ) as $st ) { $fs->status = $st; osa_pos_fluentform_signup( $fs, null, null ); }
osa_pos_fluentform_signup( null );
check( 'fluent forms: pending / suppressed / no subscriber -> nothing reported', \FflCore\Pos\Events::$sent, array() );
class ThrowingSubscriber extends FakeSubscriber { public function tags() { throw new \RuntimeException( 'db' ); } }
$err = ini_set( 'error_log', '/dev/null' );
osa_pos_fluentform_signup( new ThrowingSubscriber() );
ini_set( 'error_log', (string) $err );
check( 'fluent forms: a FluentCRM failure never reaches the form submission', \FflCore\Pos\Events::$sent, array() );

/* --- pos-events: contacts FluentCRM stops mailing --- */
// The contract with the POS, whose own tests take this same JSON as their input. Change both or neither.
check(
	'unsubscribed payload: the contract example, key for key',
	json_encode( osa_pos_unsubscribed_payload( array( 'email' => ' Pat@Example.COM ', 'status' => 'unsubscribed', 'reason' => 'Too many emails' ) ) ),
	'{"email":"pat@example.com","status":"unsubscribed","reason":"Too many emails"}'
);
check( 'unsubscribed payload: FluentCRM\'s four statuses are the POS\'s three (spammed is complained)', array_map(
	function ( $st ) { return osa_pos_unsubscribed_payload( array( 'email' => 'a@b.co', 'status' => $st ) ); },
	array( 'unsubscribed', 'bounced', 'complained', 'spammed' )
), array(
	array( 'email' => 'a@b.co', 'status' => 'unsubscribed' ),
	array( 'email' => 'a@b.co', 'status' => 'bounced' ),
	array( 'email' => 'a@b.co', 'status' => 'complained' ),
	array( 'email' => 'a@b.co', 'status' => 'complained' ),
) );
check( 'unsubscribed payload: no email, or a contact that is still mailable -> nothing to send', array(
	osa_pos_unsubscribed_payload( array( 'email' => '  ', 'status' => 'unsubscribed', 'reason' => 'x' ) ),
	osa_pos_unsubscribed_payload( array( 'status' => 'bounced' ) ),
	osa_pos_unsubscribed_payload( array( 'email' => 'a@b.co', 'status' => 'subscribed' ) ),
	osa_pos_unsubscribed_payload( array( 'email' => 'a@b.co', 'status' => 'pending' ) ),
	osa_pos_unsubscribed_payload( array( 'email' => 'a@b.co', 'status' => 'transactional' ) ),
	osa_pos_unsubscribed_payload( array( 'email' => 'a@b.co', 'status' => 'Unsubscribed' ) ),
	osa_pos_unsubscribed_payload( array( 'email' => 'a@b.co' ) ),
), array_fill( 0, 7, array() ) );
$cut = osa_pos_unsubscribed_payload( array( 'email' => 'a@b.co', 'status' => 'bounced', 'reason' => '  ' . str_repeat( 'é', 200 ) . '  ' ) );
check( 'unsubscribed payload: reason trimmed and cut to 140 characters (not bytes)', array( mb_strlen( $cut['reason'] ), $cut['reason'] === str_repeat( 'é', 140 ) ), array( 140, true ) );
check( 'unsubscribed payload: no reason key when there is none (absent, empty, blank, not text)', array_map(
	function ( $in ) { return array_keys( osa_pos_unsubscribed_payload( array( 'email' => 'a@b.co', 'status' => 'unsubscribed' ) + $in ) ); },
	array( array(), array( 'reason' => '' ), array( 'reason' => "  \n" ), array( 'reason' => null ), array( 'reason' => array( 'Too many emails' ) ) )
), array_fill( 0, 5, array( 'email', 'status' ) ) );

// FluentCRM's contact meta, as fluentcrm_get_subscriber_meta() reads it: [contact id][key].
$GLOBALS['pe_meta'] = array();
function fluentcrm_get_subscriber_meta( $id, $key, $default = '' ) {
	if ( 666 === $id ) { throw new \RuntimeException( 'db' ); }
	return isset( $GLOBALS['pe_meta'][ $id ][ $key ] ) ? $GLOBALS['pe_meta'][ $id ][ $key ] : $default;
}
$contact = function ( $id, $email, $status ) { return (object) array( 'id' => $id, 'email' => $email, 'status' => $status ); };
$report  = function () { \FflCore\Pos\Events::$sent = array(); osa_pos_report_suppressed(); return \FflCore\Pos\Events::$sent; };

foreach ( array( 'subscribed', 'pending', 'transactional', '' ) as $st ) { osa_pos_contact_status( $contact( 1, 'still@example.com', $st ) ); }
osa_pos_contact_status( null );
osa_pos_contact_status( 'not a contact' );
osa_pos_contact_status( $contact( 2, '  ', 'unsubscribed' ) );
check( 'suppressed listener: a contact that stays mailable, no contact, or no email -> nothing reported', $report(), array() );

// The order FluentCRM does it in: the status actions fire, then the reason is stored.
$pat = $contact( 7, 'Pat@Example.com', 'unsubscribed' );
\FflCore\Pos\Events::$sent = array();
osa_pos_contact_status( $pat );
check( 'suppressed listener: nothing is sent from inside FluentCRM\'s action', \FflCore\Pos\Events::$sent, array() );
$GLOBALS['pe_meta'][7]['unsubscribe_reason'] = 'Too many emails';
check( 'suppressed listener: an unsubscribe is reported at shutdown, with the reason stored after the action fired', $report(), array(
	array( 'contact.unsubscribed', array( 'email' => 'pat@example.com', 'status' => 'unsubscribed', 'reason' => 'Too many emails' ) ),
) );
check( 'suppressed listener: reported once; a second shutdown pass has nothing left', $report(), array() );

// One status change fires fluent_crm/subscriber_status_changed and fluentcrm_subscriber_status_to_<status>.
osa_pos_contact_status( $pat );
osa_pos_contact_status( $pat );
osa_pos_contact_status( $contact( 7, 'pat@example.com', 'unsubscribed' ) );
check( 'suppressed listener: the same contact and status noted three times in a request -> one event', count( $report() ), 1 );

$GLOBALS['pe_meta'][8] = array( 'unsubscribe_reason' => 'Too many emails', 'reason' => 'smtp; 550 5.1.1 user unknown' );
$GLOBALS['pe_meta'][9] = array( 'unsubscribe_reason' => 'I never signed up' );
osa_pos_contact_status( $contact( 8, 'gone@example.com', 'bounced' ) );
osa_pos_contact_status( $contact( 9, 'angry@example.com', 'spammed' ) );
osa_pos_contact_status( $contact( 10, 'quiet@example.com', 'complained' ) );
check( 'suppressed listener: a bounce or complaint carries the mail service\'s reason, never an older unsubscribe answer; spammed goes out as complained', $report(), array(
	array( 'contact.unsubscribed', array( 'email' => 'gone@example.com', 'status' => 'bounced', 'reason' => 'smtp; 550 5.1.1 user unknown' ) ),
	array( 'contact.unsubscribed', array( 'email' => 'angry@example.com', 'status' => 'complained' ) ),
	array( 'contact.unsubscribed', array( 'email' => 'quiet@example.com', 'status' => 'complained' ) ),
) );

osa_pos_contact_status( $contact( 11, 'back@example.com', 'unsubscribed' ) );
osa_pos_contact_status( $contact( 11, 'back@example.com', 'subscribed' ) );
osa_pos_contact_status( $contact( 12, 'worse@example.com', 'unsubscribed' ) );
osa_pos_contact_status( $contact( 12, 'worse@example.com', 'bounced' ) );
check( 'suppressed listener: the status the request ended on is what counts (mailable again -> nothing; unsubscribed then bounced -> bounced)', $report(), array(
	array( 'contact.unsubscribed', array( 'email' => 'worse@example.com', 'status' => 'bounced' ) ),
) );

osa_pos_contacts_imported( array( $contact( 13, 'new@example.com', 'subscribed' ), $contact( 14, 'old@example.com', 'unsubscribed' ), null ) );
osa_pos_contacts_imported( 'junk' );
osa_pos_contacts_imported( new ArrayIterator( array( $contact( 15, 'dead@example.com', 'bounced' ) ) ) );
check( 'suppressed listener: of the contacts an import created, the suppressed ones are reported', $report(), array(
	array( 'contact.unsubscribed', array( 'email' => 'old@example.com', 'status' => 'unsubscribed' ) ),
	array( 'contact.unsubscribed', array( 'email' => 'dead@example.com', 'status' => 'bounced' ) ),
) );
// An import of exactly one contact: do_action() passes array( $model ) on as $model.
osa_pos_contacts_imported( $contact( 17, 'only@example.com', 'unsubscribed' ) );
check( 'suppressed listener: an import that created a single contact hands over the contact itself, and it is still reported', $report(), array(
	array( 'contact.unsubscribed', array( 'email' => 'only@example.com', 'status' => 'unsubscribed' ) ),
) );

class ThrowingContact { public function __get( $k ) { throw new \RuntimeException( 'db' ); } }
$err = ini_set( 'error_log', '/dev/null' );
osa_pos_contact_status( new ThrowingContact() );
osa_pos_contact_status( $contact( 666, 'unreadable@example.com', 'unsubscribed' ) ); // its reason lookup throws
osa_pos_contact_status( $contact( 16, 'after@example.com', 'unsubscribed' ) );
$sent = $report();
ini_set( 'error_log', (string) $err );
check( 'suppressed listener: a FluentCRM failure never reaches FluentCRM\'s caller, and costs only that one report', $sent, array(
	array( 'contact.unsubscribed', array( 'email' => 'after@example.com', 'status' => 'unsubscribed' ) ),
) );

// --- One New Arrivals send at a time ---
function add_option( $k, $v ) { if ( array_key_exists( $k, $GLOBALS['na_options'] ) ) { return false; } $GLOBALS['na_options'][ $k ] = $v; return true; }
unset( $GLOBALS['na_options']['osa_na_lock'] );
check( 'send lock: nothing held before a send starts', osa_na_lock( null ), false );
check( 'send lock: the first send takes it', osa_na_lock( true ), true );
$GLOBALS['na_options']['osa_na_lock'] = time() - 60;
osa_na_lock( null );
check( 'send lock: each mailed contact keeps it alive', time() - $GLOBALS['na_options']['osa_na_lock'] < 5, true );
osa_na_lock( false );
check( 'send lock: finishing lets go of it', array_key_exists( 'osa_na_lock', $GLOBALS['na_options'] ), false );
$GLOBALS['na_options']['osa_na_lock'] = time() - 60;
check( 'send lock: a send that mailed someone a minute ago blocks a second one', osa_na_lock( true ), false );
osa_na_lock( false );
check( 'send lock: the refused run does not release the lock it never held', array_key_exists( 'osa_na_lock', $GLOBALS['na_options'] ), true );
if ( ! function_exists( 'wp_cache_delete' ) ) { function wp_cache_delete( $k, $g = '' ) { return true; } }
// The takeover is one UPDATE ... WHERE option_value = <what was read>.
$na_db = new class() {
	public string $options = 'wp_options';
	public bool $raced     = false;
	public function prepare( $sql, ...$args ) { return $args; }
	public function query( $args ) {
		if ( $this->raced || (string) $GLOBALS['na_options']['osa_na_lock'] !== $args[1] ) { return 0; }
		$GLOBALS['na_options']['osa_na_lock'] = $args[0];
		return 1;
	}
};
$rl_db           = $GLOBALS['wpdb'];
$GLOBALS['wpdb'] = $na_db;
$GLOBALS['na_options']['osa_na_lock'] = time() - OSA_NA_LOCK_TTL - 1;
check( 'send lock: a send silent past the TTL is taken for dead and taken over', osa_na_lock( true ), true );
check( 'send lock: the takeover wrote a fresh time', time() - (int) $GLOBALS['na_options']['osa_na_lock'] < 5, true );
osa_na_lock( false );
$GLOBALS['na_options']['osa_na_lock'] = time() - OSA_NA_LOCK_TTL - 1;
$na_db->raced = true;
check( 'send lock: of two runs that both found it stale, the one that lost the swap does not send', osa_na_lock( true ), false );
unset( $GLOBALS['na_options']['osa_na_lock'] );
$GLOBALS['wpdb'] = $rl_db;

// --- GA4: a purchase sent from the queue says when it happened ---
check(
	'ga4: event time only for a late send GA4 still accepts',
	array( osa_ga4_event_micros( 1000000, 1000030 ), osa_ga4_event_micros( 1000000, 1002400 ), osa_ga4_event_micros( 1000000, 1000000 + 80 * HOUR_IN_SECONDS ), osa_ga4_event_micros( 0, 1000000 ) ),
	array( null, 1000000000000, null, null )
);

// --- Signup coupon: one per mailbox, however it is spelled ---
require_once $ffl_root . 'includes/growth/signupcoupon.php';
check(
	'signup coupon: +tags, Gmail dots, googlemail and case are the same mailbox',
	array_map( 'osa_signupcoupon_mailbox', array( 'Jo.Hn+deal@Gmail.com', 'john@googlemail.com', ' j.o.h.n@gmail.com ', 'john+2@example.com' ) ),
	array( 'john@gmail.com', 'john@gmail.com', 'john@gmail.com', 'john@example.com' )
);
check(
	'signup coupon: dots mean something outside Gmail, and other people stay other people',
	array_map( 'osa_signupcoupon_mailbox', array( 'jo.hn@example.com', 'johnny@gmail.com', 'not-an-address' ) ),
	array( 'jo.hn@example.com', 'johnny@gmail.com', 'not-an-address' )
);

// --- The mail and the timer the two customer emails below use ---
$GLOBALS['gm_mail'] = array();
$GLOBALS['gm_cron'] = array(); // [ seconds from now, hook, args ]
function wp_mail( $to, $subject, $body, $headers = '' ) { $GLOBALS['gm_mail'][] = $to; return ! in_array( $to, $GLOBALS['gm_refused'] ?? array(), true ); }
function wp_next_scheduled( $hook, $args = array() ) {
	foreach ( $GLOBALS['gm_cron'] as $event ) { if ( array( $hook, $args ) === array( $event[1], $event[2] ) ) { return time() + $event[0]; } }
	return false;
}
function wp_schedule_single_event( $ts, $hook, $args = array() ) { $GLOBALS['gm_cron'][] = array( $ts - time(), $hook, $args ); return true; }

// --- Review request: only for an order that is still completed on the day ---
require_once $ffl_root . 'includes/growth/reviews.php';
class WC_Review_Order extends WC_Order_With_Items {
	public $status = 'completed';
	public $sent   = '';
	public function has_status( $s ) { return in_array( $this->status, (array) $s, true ); }
	public function get_meta( $k ) { return OSA_REVIEW_SENT_META === $k ? $this->sent : parent::get_meta( $k ); }
	public function update_meta_data( $k, $v ) { $this->sent = $v; }
	public function save() {}
	public function get_billing_email() { return 'jane@example.com'; }
	public function get_billing_first_name() { return 'Jane'; }
}
function apply_filters( $tag, $value ) { return $value; }
function wc_get_order( $id ) { return $GLOBALS['gm_orders'][ $id ] ?? false; }
$GLOBALS['na_options']['ffl_core_growth_brand'] = array( 'review_url' => 'https://g.page/r/example/review' );
$order = $GLOBALS['gm_orders'][61] = new WC_Review_Order( 61 );
osa_review_schedule( 61 );
check( 'review request: a completed order gets one, 7 days on', $GLOBALS['gm_cron'], array( array( 7 * DAY_IN_SECONDS, 'osa_review_send', array( 61 ) ) ) );
foreach ( array( 'refunded', 'cancelled', 'processing' ) as $status ) {
	$order->status = $status;
	osa_review_send_email( 61 );
	check( "review request: not sent once the order is {$status}, and not marked as sent", array( $GLOBALS['gm_mail'], $order->sent ), array( array(), '' ) );
}
$order->status      = 'completed';
$GLOBALS['gm_cron'] = array(); // WordPress took the event off when it ran.
osa_review_schedule( 61 );
osa_review_send_email( 61 );
osa_review_send_email( 61 );
check( 'review request: completed again, it is scheduled again and sent once', array( count( $GLOBALS['gm_cron'] ), $GLOBALS['gm_mail'], $order->sent ), array( 1, array( 'jane@example.com' ), '2026-11-07 12:00:00' ) );
unset( $GLOBALS['na_options']['ffl_core_growth_brand'] );

// --- Back in stock: the whole waitlist hears once, 50 to a run ---
eval( 'function FluentCrmApi( $k ) { return null; }' ); // declared here only: the sections above run without it
eval( 'namespace FluentCrm\\App\\Models;
class Subscriber {
	public static $rows = array();
	public static function find( $id ) { return self::$rows[ $id ] ?? null; }
}
class SubscriberNote {
	public static $rows = array();
	public $subscriber_id, $description, $saves = 0;
	public function __construct( $sid, $description ) { $this->subscriber_id = $sid; $this->description = $description; self::$rows[] = $this; }
	public function save() { $this->saves++; }
	public static function where( ...$a ) {
		return new class() {
			public function where( ...$a ) { return $this; }
			public function get() { return array_values( array_filter( SubscriberNote::$rows, fn( $n ) => false === strpos( $n->description, "[Notified " ) ) ); }
		};
	}
}' );
$GLOBALS['gm_products'] = array( 71 => new WC_Product_In_Stock( 71, '30.00', 'AK magazine' ) );
$GLOBALS['gm_cron']     = array();
$GLOBALS['gm_mail']     = array();
foreach ( range( 1, 80 ) as $i ) {
	\FluentCrm\App\Models\Subscriber::$rows[ $i ] = (object) array( 'id' => $i, 'email' => "c{$i}@example.com", 'first_name' => '', 'status' => 3 === $i ? 'unsubscribed' : 'subscribed' );
	new \FluentCrm\App\Models\SubscriberNote( $i, 'Asked about: AK magazine (#71) — https://example.test/p/71' );
}
new \FluentCrm\App\Models\SubscriberNote( 1, 'Asked about: AK magazine (#71) — https://example.test/p/71' ); // sent the form twice
$other = new \FluentCrm\App\Models\SubscriberNote( 1, 'Asked about: Holster (#72) — https://example.test/p/72' );
$GLOBALS['gm_refused'] = array( 'c80@example.com' );

osa_bis_run( 71 );
check( 'back in stock: the first run mails 50 and schedules the rest 10 minutes on', array( count( $GLOBALS['gm_mail'] ), $GLOBALS['gm_cron'] ), array( 50, array( array( OSA_BIS_DELAY, 'osa_bis_notify', array( 71 ) ) ) ) );
$GLOBALS['gm_cron'] = array(); // WordPress takes the event off, then runs it.
osa_bis_run( 71 );
check( 'back in stock: the second run mails the others, nobody twice, and schedules nothing more', array( count( $GLOBALS['gm_mail'] ), count( array_unique( $GLOBALS['gm_mail'] ) ), $GLOBALS['gm_cron'] ), array( 79, 79, array() ) );
osa_bis_run( 71 );
check( 'back in stock: later runs try only the address the mailer refused', array_slice( $GLOBALS['gm_mail'], 79 ), array( 'c80@example.com' ) );
check( 'back in stock: a request for another product stays open', array( $other->saves, strpos( $other->description, '[Notified ' ) ), array( 0, false ) );

$GLOBALS['gm_cron'] = array();
$GLOBALS['gm_mail'] = array();
foreach ( \FluentCrm\App\Models\SubscriberNote::$rows as $n ) { $n->description = strtok( $n->description, "\n" ); }
\FluentCrm\App\Models\SubscriberNote::$rows = array_slice( \FluentCrm\App\Models\SubscriberNote::$rows, 3, 50 );
osa_bis_run( 71 );
check( 'back in stock: a list of exactly 50 needs no second run', array( count( $GLOBALS['gm_mail'] ), $GLOBALS['gm_cron'] ), array( 50, array() ) );

echo json_encode( $GLOBALS['checks'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ), "\n";
