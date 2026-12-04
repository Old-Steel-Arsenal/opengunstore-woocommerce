<?php
declare( strict_types=1 );

require_once __DIR__ . '/../vendor/autoload.php';

// Stub WP functions that ApiClient calls. Allows pure-PHP testing.
if ( ! function_exists( 'wp_remote_post' ) ) {
    function wp_remote_post( string $url, array $args = array() ) {
        return \FflCore\Tests\HttpRecorder::record( 'POST', $url, $args );
    }
}
if ( ! function_exists( 'wp_remote_get' ) ) {
    function wp_remote_get( string $url, array $args = array() ) {
        return \FflCore\Tests\HttpRecorder::record( 'GET', $url, $args );
    }
}
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $thing ): bool {
        return $thing instanceof \WP_Error;
    }
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
    function wp_remote_retrieve_body( $response ): string {
        return $response['body'] ?? '';
    }
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
    function wp_remote_retrieve_response_code( $response ): int {
        return (int) ( $response['response']['code'] ?? 0 );
    }
}
if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $data ) {
        return json_encode( $data, JSON_UNESCAPED_SLASHES );
    }
}
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        public string $code;
        public string $message;
        /** @var mixed */
        public $data;
        public function __construct( string $code = '', string $message = '', $data = '' ) {
            $this->code    = $code;
            $this->message = $message;
            $this->data    = $data;
        }
        // Accessors, not just public properties: production code reads errors
        // exclusively through these (abort_store_api_checkout, verify_ffl's
        // logging), so a stub without them turns a genuine rejection branch
        // into an "undefined method" Error and the test passes for the wrong
        // reason — or fails while the code is right.
        public function get_error_code() { return $this->code; }
        public function get_error_message( $code = '' ) { return $this->message; }
        public function get_error_data( $code = '' ) { return $this->data; }
        public function has_errors(): bool { return '' !== $this->code; }
    }
}

/**
 * Minimal WP_Post double. IndexNow's transition handler clones it and rewrites
 * post_status to recover the URL a post had while it was still public, so the
 * stub must be a real, cloneable object with those three fields.
 */
if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID = 0;
		public string $post_type = 'post';
		public string $post_status = 'publish';
		public string $post_name = '';
		public string $post_password = '';
		public function __construct( int $id = 0, string $type = 'post', string $status = 'publish', string $name = '' ) {
			$this->ID          = $id;
			$this->post_type   = $type;
			$this->post_status = $status;
			$this->post_name   = $name;
		}
	}
}

if ( ! class_exists( 'WP_Term' ) ) {
    /**
     * Minimal WP_Term stub for unit tests that exercise term-resolving logic
     * without a WordPress runtime (e.g. ConditionMigrationTest).
     */
    class WP_Term {
        public int    $term_id  = 0;
        public string $name     = '';
        public string $slug     = '';
        public string $taxonomy = '';
        public function __construct( string $name = '', string $slug = '' ) {
            $this->name = $name;
            $this->slug = $slug ?: sanitize_title_stub( $name );
        }
    }
    /**
     * Minimal slug normaliser used by the WP_Term stub constructor only.
     *
     * ⚠  DIVERGES FROM REAL WP: WordPress's sanitize_title() strips the '+'
     * character (e.g. 'VG+' → 'vg'), whereas this stub replaces runs of
     * non-alphanumerics with '-' (e.g. 'VG+' → 'vg-'). Real WP slugs for
     * 'VG+' / 'G+' are therefore 'vg' / 'g', NOT 'vg-' / 'g-'.
     * Do NOT write tests that assert on this stub's slug output for '+' codes —
     * use term-slug_provider entries set explicitly (e.g. 'vg-plus' / 'g-plus')
     * to reflect what WP actually stores, not what this stub would generate.
     */
    function sanitize_title_stub( string $s ): string {
        return strtolower( preg_replace( '/[^a-zA-Z0-9]+/', '-', trim( $s ) ) );
    }
}

if ( ! defined( 'PHPUNIT_RUNNING' ) ) {
    define( 'PHPUNIT_RUNNING', true );
}
if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ . '/' );
}

require_once __DIR__ . '/HttpRecorder.php';

// Real escaping, not a passthrough: a passthrough makes every "did we escape
// this?" assertion in the suite vacuous.
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
}
if ( ! function_exists( '__' ) ) {
	function __( $t, $d = null ) { return $t; }
}
if ( ! function_exists( '_n' ) ) {
	// Real WP picks by count; the stub mirrors English plural selection so tests
	// exercise the same branch the site will.
	function _n( $single, $plural, $number, $domain = null ) {
		return 1 === (int) $number ? $single : $plural;
	}
}
// Approximate wp_kses for Fields::safe_html tests: keep only allow-listed tags
// AND strip their attributes (the real wp_kses behavior the code relies on).
if ( ! function_exists( 'wp_kses' ) ) {
	function wp_kses( $str, $allowed ) {
		$tags = is_array( $allowed ) ? array_keys( $allowed ) : array();
		$kept = strip_tags( (string) $str, $tags ? '<' . implode( '><', $tags ) . '>' : '' );
		return preg_replace( '/<(\/?)([a-z0-9]+)(\s[^>]*)?>/i', '<$1$2>', $kept );
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component );
	}
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	// Enough for the settings tests: strip control chars/spaces, keep the URL.
	function esc_url_raw( $url ) { return trim( preg_replace( '/[\s\x00-\x1f]/', '', (string) $url ) ); }
}

/**
 * Shared WooCommerce doubles.
 *
 * Defined here rather than in a test file so load order cannot matter:
 * bootstrap always runs before any test class, so the class_exists() guard in
 * ShippingOverrideApplyTest.php is a no-op and every suite sees this superset.
 * When adding a method for one suite, keep it additive — this object is shared.
 */
if ( ! class_exists( 'WC_Order' ) ) {
	class WC_Order {
		public array $shipping = array();
		public array $meta     = array();
		public int $id         = 0;
		public string $shipping_city = '';
		public string $shipping_state = '';
		public string $shipping_postcode = '';
		public string $shipping_name = '';
		public string $billing_name = '';

		// --- added for the C&R suite (order-screen actions + address snapshot) ---
		public string $shipping_company    = '';
		public string $shipping_address_1  = '';
		public string $shipping_address_2  = '';
		public string $shipping_phone      = '';
		public string $shipping_country    = 'US';
		public string $billing_state       = '';
		public string $billing_country     = 'US';
		public string $billing_email       = '';
		public string $shipping_first_name = '';
		public string $shipping_last_name  = '';
		public string $billing_first_name  = '';
		public string $billing_last_name   = '';
		public string $status              = 'processing';
		/** @var array<int,mixed> Order line items (WC_Order_Item_Product doubles). */
		public array $items = array();
		/** @var array<int,string> Notes written via add_order_note(), in order. */
		public array $notes = array();
		/** How many times save() was called — the webhook-trigger contract. */
		public int $save_count = 0;

		public function get_id(): int { return $this->id; }
		public function get_meta( $key, $single = true ) { return $this->meta[ $key ] ?? ''; }
		public function update_meta_data( $key, $value ): void { $this->meta[ $key ] = $value; }
		public function delete_meta_data( $key ): void { unset( $this->meta[ $key ] ); }
		public function meta_exists( $key ): bool { return array_key_exists( $key, $this->meta ); }
		public function save_meta_data(): void {}
		public function save(): int { $this->save_count++; return $this->id; }
		public function get_status(): string { return $this->status; }
		public function get_items( $types = 'line_item' ): array { return $this->items; }
		public function add_order_note( $note, $is_customer_note = 0, $added_by_user = false ): int {
			$this->notes[] = (string) $note;
			return count( $this->notes );
		}
		public function get_billing_email(): string { return $this->billing_email; }
		public function get_shipping_first_name(): string { return $this->shipping_first_name; }
		public function get_shipping_last_name(): string { return $this->shipping_last_name; }
		public function get_billing_first_name(): string { return $this->billing_first_name; }
		public function get_billing_last_name(): string { return $this->billing_last_name; }
		public function get_shipping_city(): string { return $this->shipping_city; }
		public function get_shipping_state(): string { return $this->shipping_state; }
		public function get_shipping_postcode(): string { return $this->shipping_postcode; }
		public function get_shipping_company(): string { return $this->shipping_company; }
		public function get_shipping_address_1(): string { return $this->shipping_address_1; }
		public function get_shipping_address_2(): string { return $this->shipping_address_2; }
		public function get_shipping_phone(): string { return $this->shipping_phone; }
		public function get_shipping_country(): string { return $this->shipping_country; }
		public function get_billing_state(): string { return $this->billing_state; }
		public function get_billing_country(): string { return $this->billing_country; }
		public function get_formatted_shipping_full_name(): string { return $this->shipping_name; }
		public function get_formatted_billing_full_name(): string { return $this->billing_name; }

		// Setters record into BOTH $this->shipping (the assertion surface
		// ShippingOverrideApplyTest has always used) and the matching typed
		// property, so a set→get round-trip behaves like real WooCommerce. The
		// snapshot/restore tests need that round-trip; the older tests keep
		// reading exactly what they always read.
		public function set_shipping_company( $v ): void { $this->shipping['company'] = $v; $this->shipping_company = (string) $v; }
		public function set_shipping_address_1( $v ): void { $this->shipping['address_1'] = $v; $this->shipping_address_1 = (string) $v; }
		public function set_shipping_address_2( $v ): void { $this->shipping['address_2'] = $v; $this->shipping_address_2 = (string) $v; }
		public function set_shipping_city( $v ): void { $this->shipping['city'] = $v; $this->shipping_city = (string) $v; }
		public function set_shipping_state( $v ): void { $this->shipping['state'] = $v; $this->shipping_state = (string) $v; }
		public function set_shipping_postcode( $v ): void { $this->shipping['postcode'] = $v; $this->shipping_postcode = (string) $v; }
		public function set_shipping_phone( $v ): void { $this->shipping['phone'] = $v; $this->shipping_phone = (string) $v; }
	}
}

/**
 * Product / line-item doubles.
 *
 * Needed by the C&R suite because CartClassifier (which decides whether an
 * order legally requires an FFL at all) and RestrictedStatesGuard both walk
 * real order items. Stubbing the classifier instead would mock away the exact
 * branch the security tests exist to prove.
 */
/**
 * WC_Product stays an EMPTY marker class on purpose.
 *
 * Four suites already declare `class WC_Product {}` themselves and subclass it
 * with their own private `$id` and narrowed `get_meta( string $key )`. Any
 * property or method added here is an instant fatal against those subclasses
 * (`access level must be public`, `declaration must be compatible`). Suites
 * that need a product with behaviour subclass this and add exactly what they
 * need — see FflCoreCrFakeProduct in CrTransferOrderMetaTest.php.
 *
 * It lives here rather than in one test file only so `instanceof \WC_Product`
 * is satisfiable regardless of load order.
 */
if ( ! class_exists( 'WC_Product' ) ) {
	class WC_Product {}
}

if ( ! class_exists( 'WC_Order_Item_Product' ) ) {
	class WC_Order_Item_Product {
		public $ffl_product       = null;
		public string $ffl_name   = '';
		public int $ffl_qty       = 1;
		public float $ffl_total   = 0.0;

		public function __construct( $product = null, string $name = '', int $qty = 1, float $total = 0.0 ) {
			$this->ffl_product = $product;
			$this->ffl_name    = $name;
			$this->ffl_qty     = $qty;
			$this->ffl_total   = $total;
		}
		/** Line item id and item meta (the Needs attention suite reads both). */
		public int $ffl_id     = 0;
		public array $ffl_meta = array();

		public function get_id(): int { return $this->ffl_id; }
		public function get_meta( $key, $single = true ) { return $this->ffl_meta[ $key ] ?? ''; }
		public function get_product() { return $this->ffl_product; }
		public function get_name(): string { return $this->ffl_name; }
		public function get_quantity(): int { return $this->ffl_qty; }
		public function get_total(): float { return $this->ffl_total; }
	}
}

/**
 * Minimal WP_REST_Request double — enough for OrderMeta::read_client_ffl(),
 * which only ever asks for the `extensions` param.
 */
if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		public array $params = array();
		/** @var array<string,string> Lower-case, underscored names, as WordPress canonicalises them. */
		public array $ffl_headers = array();
		public function __construct( array $params = array(), array $headers = array() ) { $this->params = $params; $this->ffl_headers = $headers; }
		public function get_param( $key ) { return $this->params[ $key ] ?? null; }
		public function set_param( $key, $value ): void { $this->params[ $key ] = $value; }
		public function get_header( $key ) { return $this->ffl_headers[ strtolower( str_replace( '-', '_', (string) $key ) ) ] ?? null; }
	}
}

foreach ( array( 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400 ) as $ffl_test_const => $ffl_test_value ) {
	if ( ! defined( $ffl_test_const ) ) {
		define( $ffl_test_const, $ffl_test_value );
	}
}
if ( ! function_exists( 'wpautop' ) ) {
	function wpautop( $text ) { return '<p>' . $text . '</p>'; }
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $name ) { return $GLOBALS['__ffl_test_transients'][ $name ] ?? false; }
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $name ): bool { unset( $GLOBALS['__ffl_test_transients'][ $name ] ); return true; }
}
// The real one appends to this same global; the admin REST route reads it back.
if ( ! function_exists( 'add_settings_error' ) ) {
	function add_settings_error( $setting, $code, $message, $type = 'error' ): void {
		$GLOBALS['wp_settings_errors'][] = array( 'setting' => $setting, 'code' => $code, 'message' => $message, 'type' => $type );
	}
}
if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
	function rest_sanitize_boolean( $value ): bool {
		return is_string( $value ) ? ! in_array( strtolower( $value ), array( '', '0', 'false' ), true ) : (bool) $value;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $name, $value, $ttl = 0 ): bool { $GLOBALS['__ffl_test_transients'][ $name ] = $value; return true; }
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public function __construct( $data = null ) { $this->data = $data; }
		public function get_data() { return $this->data; }
		public function set_data( $data ): void { $this->data = $data; }
	}
}

if ( ! class_exists( 'WC_Email' ) ) {
	class WC_Email {
		public string $id = '';
		public function __construct( string $id = '' ) { $this->id = $id; }
	}
}

// Hook registry — the suite already has one, with ffl_test_hook() helpers and
// an established row shape. Load it here rather than from a single test file
// so every suite sees the same registry regardless of load order.
require_once __DIR__ . '/HookStubs.php';

if ( ! function_exists( 'wp_get_global_settings' ) ) {
	function wp_get_global_settings( $path = array(), $context = array() ) {
		return $GLOBALS['__ffl_test_global_settings'] ?? array();
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $t ) { return (string) $t; }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $t, $d = null ) { return $t; }
}
// Echoing variant: admin screens use it for static copy, so a suite that reads
// rendered markup needs it to actually emit.
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $t, $d = null ) { echo esc_html( $t ); }
}
if ( ! function_exists( 'wc_clean' ) ) {
	function wc_clean( $t ) { return is_string( $t ) ? trim( strip_tags( $t ) ) : $t; }
}
if ( ! function_exists( 'date_i18n' ) ) {
	function date_i18n( $format, $ts = null ) { return gmdate( $format, $ts ?: time() ); }
}
// example.test is this suite's established host convention (see Seo/*Test.php).
// A test that needs a different host (IndexNow only submits publicly resolvable
// ones, and example.test is deliberately not) overrides __ffl_test_home.
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) { return ( $GLOBALS['__ffl_test_home'] ?? 'https://example.test' ) . $path; }
}
if ( ! function_exists( 'get_page_by_path' ) ) {
	function get_page_by_path( $path, $output = null, $type = 'page' ) { return null; }
}

/**
 * Shared WordPress primitives.
 *
 * Several of these previously lived in ONE test file each, which made them
 * available to the rest of the suite only by load-order accident. Defining them
 * here (behind the same function_exists guards, with the same behaviour) means
 * load order cannot matter; the per-file copies become no-ops.
 */
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	// Mirrors the shape of WP's own: drop tags, collapse whitespace/newlines to
	// single spaces, trim. The newline collapsing matters — it is what stops a
	// pasted "1-23-456-03-7C-89012\n" from reaching the POS as 21 characters.
	//
	// The script/style pass is NOT decoration: real WP routes through
	// wp_strip_all_tags(), which removes those elements INCLUDING their text
	// content, so `<script>alert(1)</script>` leaves nothing behind. A stub that
	// only calls strip_tags() keeps "alert(1)" and lets a test assert an output
	// the site will never actually produce. (Measured on osa-local.)
	function sanitize_text_field( $str ): string {
		$str = preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', (string) $str );
		$str = strip_tags( (string) $str );
		$str = preg_replace( '/[\r\n\t ]+/', ' ', (string) $str );
		return trim( (string) $str );
	}
}
// Newline-PRESERVING variant. sanitize_text_field() collapses \n to a space,
// which would flatten multi-line opening hours into an unparseable single line —
// so the textarea fields must not use it.
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $str ): string {
		$str = preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', (string) $str );
		$str = strip_tags( (string) $str );
		$str = preg_replace( "/[\r\n]+/", "\n", $str );
		$str = preg_replace( '/[\t ]+/', ' ', (string) $str );
		return trim( (string) $str );
	}
}
// Mirrors the shape of WP's: strip what cannot appear in an address, then return
// '' when the result is not a valid email. The '' is the signal callers act on.
if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $email ): string {
		$email = trim( strip_tags( (string) $email ) );
		$email = preg_replace( '/[^a-zA-Z0-9.!#$%&\'*+\/=?^_`{|}~@\-]/', '', $email );
		return filter_var( (string) $email, FILTER_VALIDATE_EMAIL ) ? (string) $email : '';
	}
}
// Moved up from SellSubmissionTest.php: two suites need it now (the sell form
// and the shared publishable-email predicate), and a guarded copy in one test
// file is really "whichever file PHPUnit loads first wins". Body unchanged.
if ( ! function_exists( 'is_email' ) ) {
	function is_email( $email ) {
		return filter_var( (string) $email, FILTER_VALIDATE_EMAIL ) !== false ? (string) $email : false;
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ): string {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return $GLOBALS['__ffl_test_options'][ $name ] ?? $default;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value ) { return $value; }
}
/*
 * Option WRITES, over the same bag get_option() reads. They live here rather
 * than in one test file because two suites now need them (IndexNow's queue and
 * its submission log), and a function_exists-guarded copy in a test file is
 * really "whichever file PHPUnit loads first wins" — the exact trap documented
 * at the top of tests/stubs/wp-query-context.php.
 */
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value, $autoload = null ): bool {
		$GLOBALS['__ffl_test_options'][ $name ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $name ): bool {
		$existed = isset( $GLOBALS['__ffl_test_options'][ $name ] );
		unset( $GLOBALS['__ffl_test_options'][ $name ] );
		return $existed;
	}
}
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $name, $value = '', $deprecated = '', $autoload = null ): bool {
		if ( isset( $GLOBALS['__ffl_test_options'][ $name ] ) ) { return false; }
		$GLOBALS['__ffl_test_options'][ $name ] = $value;
		return true;
	}
}
// Post meta, moved up from PriceBadgesTest.php for the same load-order reason.
// Real WP returns '' for a missing key; keep that, several suites lean on it.
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key = '', $single = false ) {
		return $GLOBALS['ffl_test_post_meta'][ $post_id ][ $key ] ?? '';
	}
}
// Moved up from SellSubmissionTest.php / PosInquiryTest.php: PosInquiry::send()
// swallows every Throwable, so a helper missing from the suite would not fail
// loudly — it would just make a "filed" test see false.
if ( ! function_exists( 'wp_generate_uuid4' ) ) {
	function wp_generate_uuid4(): string {
		return sprintf( '%08x-%04x-%04x-%04x-%012x', mt_rand(), mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ), mt_rand() );
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ): string { return 'salt:' . (string) $scheme; }
}
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null, $timezone = null ) {
		return gmdate( $format, $timestamp ?? time() );
	}
}
if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $action = -1 ) { return 'nonce:' . (string) $action; }
}
if ( ! function_exists( 'wp_verify_nonce' ) ) {
	// Accepts exactly what wp_create_nonce() above produces, so a test that
	// posts the wrong nonce really does travel the rejection branch.
	function wp_verify_nonce( $nonce, $action = -1 ) {
		return ( (string) $nonce === 'nonce:' . (string) $action ) ? 1 : false;
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability, ...$args ): bool {
		return ! empty( $GLOBALS['__ffl_test_caps'][ $capability ] );
	}
}
if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		return (object) array( 'user_login' => $GLOBALS['__ffl_test_user_login'] ?? 'testadmin' );
	}
}
if ( ! function_exists( 'wc_get_order' ) ) {
	function wc_get_order( $id ) {
		return $GLOBALS['__ffl_test_orders'][ (int) $id ] ?? false;
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $s ) { return rtrim( (string) $s, '/\\' ) . '/'; }
}
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $args, $url = '' ) {
		return (string) $url . ( strpos( (string) $url, '?' ) === false ? '?' : '&' ) . http_build_query( (array) $args );
	}
}
defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) { return true; }
}
if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
	function wp_using_ext_object_cache( $using = null ) { return ! empty( $GLOBALS['__ffl_test_ext_cache'] ); }
}
if ( ! function_exists( 'delete_expired_transients' ) ) {
	function delete_expired_transients( $force_db = false ) { $GLOBALS['__ffl_test_expired_purged'][] = $force_db; }
}
// Points at a directory that does not exist, so DocumentStorage::find_ffl_copy()
// takes its "nothing on file" branch instead of touching the real filesystem.
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir( $time = null, $create_dir = true ) {
		return array( 'basedir' => sys_get_temp_dir() . '/ffl-core-tests-nonexistent' );
	}
}
if ( ! function_exists( 'human_time_diff' ) ) {
	function human_time_diff( $from, $to = 0 ) { return '1 day'; }
}
if ( ! function_exists( 'esc_js' ) ) {
	function esc_js( $t ) { return addslashes( (string) $t ); }
}
if ( ! function_exists( 'checked' ) ) {
	function checked( $checked, $current = true, $echo = true ) {
		$out = ( (string) $checked === (string) $current ) ? " checked='checked'" : '';
		if ( $echo ) { echo $out; }
		return $out;
	}
}

/**
 * Terminating JSON responses.
 *
 * Real wp_send_json_*() ends the request (wp_die), so nothing after the call
 * runs. A silent no-op stub would let a handler keep executing past its own
 * 403 and quietly turn a rejection test green. Throwing reproduces the
 * "control does not return" semantics and lets the test read the payload.
 */
if ( ! class_exists( 'FflCoreTestJsonResponse' ) ) {
	final class FflCoreTestJsonResponse extends \RuntimeException {
		public bool $success;
		public $data;
		public int $status;
		public function __construct( bool $success, $data, int $status ) {
			parent::__construct( 'json response' );
			$this->success = $success;
			$this->data    = $data;
			$this->status  = $status;
		}
	}
}
if ( ! function_exists( 'wp_send_json_error' ) ) {
	function wp_send_json_error( $data = null, $status_code = 0 ) {
		throw new FflCoreTestJsonResponse( false, $data, (int) $status_code );
	}
}
if ( ! function_exists( 'wp_send_json_success' ) ) {
	function wp_send_json_success( $data = null, $status_code = 0 ) {
		throw new FflCoreTestJsonResponse( true, $data, (int) $status_code );
	}
}

require_once __DIR__ . '/stubs/shipstation-order-util.php';
require_once __DIR__ . '/stubs/wp-query-context.php';

// Term reads over a test bag: product id => taxonomy => [slugs].
if ( ! function_exists( 'has_term' ) ) {
	function has_term( $term, $taxonomy, $post ) {
		$have = $GLOBALS['__ffl_test_terms'][ $post ][ $taxonomy ] ?? array();
		return (bool) array_intersect( (array) $term, $have );
	}
}
if ( ! function_exists( 'get_term_by' ) ) {
	function get_term_by( $field, $value, $taxonomy ) {
		$ids = $GLOBALS['__ffl_test_shipping_classes'] ?? array( 'freeshipping' => 138, 'dropship-accessory' => 153, 'holosun-free-shipping' => 160 );
		return isset( $ids[ $value ] ) ? (object) array( 'term_id' => $ids[ $value ] ) : false;
	}
}
