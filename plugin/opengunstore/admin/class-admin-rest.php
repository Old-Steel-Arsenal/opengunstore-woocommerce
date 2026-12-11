<?php
/**
 * `opengunstore/v1/admin/*`: what the Home, Features and Settings pages read
 * and write.
 *
 * The plugin's pages are open to manage_woocommerce, and /wp/v2/settings wants
 * manage_options, so the app talks to these routes instead. Every route needs
 * manage_woocommerce and the REST nonce. The credentials (the data service and
 * the POS) and the two connection probes need manage_options on top, as the
 * pages they replace did: the keys are an administrator's.
 *
 * Every setting is saved through the callback its old settings screen used
 * (SettingsPage, Brand, Copy, SignupCoupon, CartAddonServices,
 * Pos\Connection); nothing is validated twice or differently here. Secrets are
 * write-only: the answer says whether one is set, never what it is.
 *
 *   GET  /admin/settings            → { values, secrets, available, canCredentials }
 *   POST /admin/settings { values } → the same, after saving; 400 with
 *                                     data.errors { key: message } and nothing saved
 *   GET  /admin/status              → what Home shows
 *   GET  /admin/modules             → the Features cards
 *   POST /admin/modules { id, on }  → the Features cards, after the switch
 *   POST /admin/test/data-service|pos → { ok, message }
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

use FflCore\Pos\Connection;

defined( 'ABSPATH' ) || exit;

final class AdminRest {

	public const NAMESPACE = 'opengunstore/v1';

	/** Who may read the plugin's pages and save its settings. */
	public const CAP = 'manage_woocommerce';

	/** Who may change or probe the credentials. */
	public const CREDENTIALS_CAP = 'manage_options';

	/** The data service key: write-only. */
	private const HMAC = 'ffl_core_api_hmac_secret';

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		$routes = array(
			'/admin/settings' => array(
				array( 'GET', 'get_settings' ),
				array( 'POST', 'post_settings' ),
			),
			'/admin/status'   => array( array( 'GET', 'get_status' ) ),
			'/admin/modules'  => array(
				array( 'GET', 'get_modules' ),
				array( 'POST', 'post_module' ),
			),
			'/admin/test/(?P<target>data-service|pos)' => array( array( 'POST', 'post_test' ) ),
		);
		foreach ( $routes as $route => $endpoints ) {
			$args = array();
			foreach ( $endpoints as list( $method, $callback ) ) {
				$args[] = array(
					'methods'             => $method,
					'callback'            => array( $this, $callback ),
					'permission_callback' => array( self::class, 'allowed' ),
				);
			}
			register_rest_route( self::NAMESPACE, $route, $args );
		}
	}

	/**
	 * manage_woocommerce, and the REST nonce even when the request carries other
	 * credentials: these routes exist for the plugin's own pages.
	 *
	 * @return true|\WP_Error
	 */
	public static function allowed( \WP_REST_Request $request ) {
		$nonce = (string) ( $request->get_header( 'x_wp_nonce' ) ?? '' );
		if ( '' === $nonce ) {
			$nonce = (string) $request->get_param( '_wpnonce' );
		}
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'This page has been open too long. Reload it and try again.', 'opengunstore' ), array( 'status' => 403 ) );
		}
		if ( ! current_user_can( self::CAP ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'opengunstore' ), array( 'status' => 403 ) );
		}
		return true;
	}

	// ── Settings ────────────────────────────────────────────────────────────

	/**
	 * Every setting the Settings page edits, by the key the app uses (the option
	 * name, except `store`, which is the profile inside the SEO option).
	 *
	 *   option  where it is stored (default: the key)
	 *   type    string | bool | int | object
	 *   read    the value the page shows
	 *   write   the value to store, from what was posted (the old screen's callback)
	 *   merge   object: posted fields over read() before write (the callback
	 *           expects the whole object)
	 *   cap     needed to change it (default CAP)
	 *   secret  never read back
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function fields(): array {
		$page   = new SettingsPage();
		$fields = array(
			'store'                             => array(
				'option' => StoreIdentity::OPTION,
				'type'   => 'object',
				'read'   => static fn() => array_combine( StoreIdentity::FIELDS, array_map( array( StoreIdentity::class, 'field' ), StoreIdentity::FIELDS ) ),
				'write'  => static fn( $v ) => $page->sanitize_store_identity( array( '_store' => $v ) ),
			),
			Catalog\PriceBadges::NOTICE_OPTION  => array(
				'type'  => 'string',
				'read'  => static fn() => (string) get_option( Catalog\PriceBadges::NOTICE_OPTION, '' ),
				'write' => 'sanitize_text_field',
			),
			'ffl_core_in_store_pickup_license'  => array(
				'type'  => 'string',
				'read'  => static fn() => (string) get_option( 'ffl_core_in_store_pickup_license', '' ),
				'write' => array( $page, 'sanitize_ffl_number' ),
			),
			ShippingOverride::OPTION_MODE       => array(
				'type'  => 'string',
				'read'  => array( ShippingOverride::class, 'mode' ),
				'write' => array( $page, 'sanitize_override_mode' ),
			),
			OrderMeta::OPTION_CR_ENABLED        => array(
				'type'  => 'bool',
				'read'  => static fn() => (bool) get_option( OrderMeta::OPTION_CR_ENABLED, false ),
				'write' => array( $page, 'sanitize_checkbox' ),
			),
			ShippingTaxInclusive::OPTION        => array(
				'type'  => 'bool',
				'read'  => array( ShippingTaxInclusive::class, 'enabled' ),
				'write' => array( $page, 'sanitize_checkbox' ),
			),
			CartAddonServices::OPTION_IDS       => array(
				'type'  => 'string',
				'read'  => static fn() => (string) get_option( CartAddonServices::OPTION_IDS, '' ),
				'write' => array( CartAddonServices::class, 'sanitize_ids' ),
			),
			Growth\Brand::OPTION                => array(
				'type'  => 'object',
				'merge' => true,
				'read'  => static fn() => array_combine( array_keys( Growth\Brand::FIELDS ), array_map( array( Growth\Brand::class, 'field' ), array_keys( Growth\Brand::FIELDS ) ) ),
				'write' => array( Growth\Brand::class, 'sanitize' ),
			),
			Growth\Copy::OPTION                 => array(
				'type'  => 'object',
				'merge' => true,
				'read'  => static fn() => array_combine( array_keys( Growth\Copy::DEFAULTS ), array_map( array( Growth\Copy::class, 'raw' ), array_keys( Growth\Copy::DEFAULTS ) ) ),
				'write' => array( Growth\Copy::class, 'sanitize' ),
			),
			'ffl_core_api_endpoint'             => array(
				'type'  => 'string',
				'cap'   => self::CREDENTIALS_CAP,
				'read'  => static fn() => (string) get_option( 'ffl_core_api_endpoint', '' ),
				'write' => 'esc_url_raw',
			),
			'ffl_core_api_client_id'            => array(
				'type'  => 'string',
				'cap'   => self::CREDENTIALS_CAP,
				'read'  => static fn() => (string) get_option( 'ffl_core_api_client_id', '' ),
				'write' => 'sanitize_text_field',
			),
			self::HMAC                          => array(
				'type'   => 'string',
				'cap'    => self::CREDENTIALS_CAP,
				'secret' => true,
				'read'   => static fn() => array( 'set' => '' !== (string) get_option( self::HMAC, '' ) ),
				// null clears; '' keeps (the callback's own rule).
				'write'  => static fn( $v ) => null === $v ? '' : $page->sanitize_hmac_secret( $v ),
			),
			Connection::OPTION                  => array(
				'type'   => 'object',
				'cap'    => self::CREDENTIALS_CAP,
				'secret' => true,
				'read'   => array( self::class, 'read_pos' ),
				'write'  => array( self::class, 'write_pos' ),
			),
			SettingsPage::ONBOARDING_OPTION     => array(
				'type'  => 'bool',
				'read'  => static fn() => (bool) get_option( SettingsPage::ONBOARDING_OPTION, false ),
				'write' => array( $page, 'sanitize_checkbox' ),
			),
		);

		// Off: not offered, and not saved (as the old screen did not register them).
		if ( Plugin::on( 'sell' ) ) {
			$keep_days                              = SellAjax::DEFAULT_RETENTION_DAYS;
			$fields['ffl_core_sell_notify_email']   = array(
				'type'  => 'string',
				'read'  => static fn() => (string) get_option( 'ffl_core_sell_notify_email', '' ),
				'write' => array( $page, 'sanitize_notify_emails' ),
			);
			$fields['ffl_core_sell_retention_days'] = array(
				'type'  => 'int',
				'read'  => static fn() => (int) get_option( 'ffl_core_sell_retention_days', $keep_days ),
				'write' => 'absint',
			);
		}
		// Without the coupon code loaded there is nothing to switch.
		if ( SignupCoupon::provider_available() ) {
			$fields[ SignupCoupon::OPTION_ENABLED ] = array(
				'type'  => 'bool',
				'read'  => array( SignupCoupon::class, 'enabled' ),
				'write' => array( $page, 'sanitize_checkbox' ),
			);
			$fields[ SignupCoupon::OPTION_TERMS ]   = array(
				'type'  => 'object',
				'merge' => true,
				'read'  => array( self::class, 'read_coupon_terms' ),
				'write' => array( SignupCoupon::class, 'sanitize_terms' ),
			);
		}
		// The emails the POS sends instead of the site (growth/pos-events.php):
		// offered only to a shop connected to one.
		if ( defined( 'OSA_POS_SENDS' ) && \osa_pos_connected() ) {
			foreach ( \OSA_POS_SENDS as $option ) {
				$fields[ $option ] = array(
					'type'  => 'bool',
					'read'  => static fn() => (bool) get_option( $option, false ),
					'write' => array( $page, 'sanitize_checkbox' ),
				);
			}
		}
		return $fields;
	}

	/** Saved terms, else what the coupon code uses now, so a first save keeps the running offer. */
	public static function read_coupon_terms(): array {
		$terms = SignupCoupon::saved_terms();
		if ( null === $terms && function_exists( 'osa_signupcoupon_config' ) ) {
			$terms = (array) osa_signupcoupon_config();
		}
		return array(
			'amount'  => (float) ( $terms['amount'] ?? 0 ),
			'minimum' => (float) ( $terms['minimum'] ?? 0 ),
			'days'    => (int) ( $terms['days'] ?? 1 ),
		);
	}

	/**
	 * The POS connection as the page may show it. The API key's last four only to
	 * someone who may change it.
	 *
	 * @return array<string,mixed>
	 */
	public static function read_pos(): array {
		$view = Connection::view( Connection::settings() );
		if ( ! current_user_can( self::CREDENTIALS_CAP ) ) {
			$view['api_key_last4'] = '';
		}
		return $view;
	}

	/**
	 * null disconnects (the option emptied, as if never connected); otherwise
	 * Connection::sanitize() over the stored values, with a null webhook secret
	 * meaning its Clear box.
	 *
	 * @param mixed $value
	 * @return array<string,string>
	 */
	public static function write_pos( $value ): array {
		if ( null === $value ) {
			return array();
		}
		$input = array();
		foreach ( array( 'base_url', 'api_key', 'api_secret', 'webhook_secret' ) as $key ) {
			if ( array_key_exists( $key, $value ) ) {
				$input[ $key ] = is_scalar( $value[ $key ] ) ? (string) $value[ $key ] : '';
			}
		}
		if ( array_key_exists( 'webhook_secret', $value ) && null === $value['webhook_secret'] ) {
			$input['webhook_secret_clear'] = '1';
		}
		return Connection::sanitize( $input, Connection::settings() );
	}

	/** @return array<string,mixed> */
	public static function settings_payload(): array {
		$values  = array();
		$secrets = array();
		foreach ( self::fields() as $key => $field ) {
			$value = ( $field['read'] )();
			if ( empty( $field['secret'] ) ) {
				$values[ $key ] = $value;
			} elseif ( Connection::OPTION === $key ) {
				$values[ $key ]  = array( 'base_url' => $value['base_url'] );
				$secrets[ $key ] = array(
					'api_key'        => array(
						'set'   => $value['api_key_set'],
						'last4' => $value['api_key_last4'],
					),
					'api_secret'     => array( 'set' => $value['api_secret_set'] ),
					'webhook_secret' => array( 'set' => $value['webhook_secret_set'] ),
				);
			} else {
				$secrets[ $key ] = $value;
			}
		}
		return array(
			'values'         => $values,
			'secrets'        => $secrets,
			'available'      => array(
				'sell'   => Plugin::on( 'sell' ),
				'coupon' => SignupCoupon::provider_available(),
			),
			'canCredentials' => current_user_can( self::CREDENTIALS_CAP ),
		);
	}

	public function get_settings(): \WP_REST_Response {
		return new \WP_REST_Response( self::settings_payload() );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function post_settings( \WP_REST_Request $request ) {
		$posted = $request->get_param( 'values' );
		$result = self::save( is_array( $posted ) ? $posted : array() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new \WP_REST_Response( self::settings_payload() + array( 'saved' => $result ) );
	}

	/**
	 * Validate every posted key, then store them all, or none when one fails.
	 * Keys that are not settings are ignored.
	 *
	 * @param array<string,mixed> $posted
	 * @return array<int,string>|\WP_Error The keys whose stored value changed.
	 */
	public static function save( array $posted ) {
		$fields = self::fields();
		$writes = array();
		$errors = array();
		foreach ( $posted as $key => $value ) {
			$field = $fields[ $key ] ?? null;
			if ( null === $field ) {
				continue;
			}
			if ( ! current_user_can( $field['cap'] ?? self::CAP ) ) {
				return new \WP_Error( 'rest_forbidden', __( 'Only an administrator can change the connection settings.', 'opengunstore' ), array( 'status' => 403 ) );
			}
			$error = self::type_error( $field, $value );
			if ( '' !== $error ) {
				$errors[ $key ] = $error;
				continue;
			}
			if ( ! empty( $field['merge'] ) ) {
				$value = array_merge( ( $field['read'] )(), $value );
			}
			list( $clean, $error ) = self::sanitize_capturing_errors( $field['write'], $value );
			if ( '' !== $error ) {
				$errors[ $key ] = $error;
				continue;
			}
			$writes[ $field['option'] ?? $key ] = array( $key, $clean, ! empty( $field['secret'] ) );
		}
		if ( $errors ) {
			return new \WP_Error(
				'ogs_invalid_settings',
				__( 'Some settings were not saved. Fix the marked fields and save again.', 'opengunstore' ),
				array(
					'status' => 400,
					'errors' => $errors,
				)
			);
		}
		$saved = array();
		foreach ( $writes as $option => list( $key, $clean, $secret ) ) {
			$stored = get_option( $option );
			// Unchanged; or blank credentials where none were ever stored (the same
			// thing: no new option row). Not for other settings: some read a missing
			// option as on (ShippingTaxInclusive, SignupCoupon).
			if ( $stored === $clean || ( $secret && false === $stored && self::blank( $clean ) ) ) {
				continue;
			}
			// The POS keys stay out of autoload, as the one-click connect stores them.
			update_option( $option, $clean, Connection::OPTION === $option ? false : null );
			$saved[] = $key;
		}
		if ( array_intersect( $saved, array( 'ffl_core_api_endpoint', 'ffl_core_api_client_id', self::HMAC, Connection::OPTION, 'ffl_core_in_store_pickup_license', OrderMeta::OPTION_CR_ENABLED ) ) ) {
			delete_transient( Attention::TRANSIENT );
		}
		if ( array_intersect( $saved, array( 'ffl_core_api_endpoint', 'ffl_core_api_client_id', self::HMAC ) ) ) {
			delete_transient( self::SERVICE_LIST_KEY );
		}
		return $saved;
	}

	/** '' or an array of nothing but blanks. */
	private static function blank( $value ): bool {
		if ( is_array( $value ) ) {
			return array() === array_filter( $value, static fn( $v ) => ! self::blank( $v ) );
		}
		return '' === $value;
	}

	/** Why a posted value cannot be the field's type, or ''. null only clears a secret. */
	private static function type_error( array $field, $value ): string {
		if ( null === $value ) {
			return ! empty( $field['secret'] ) ? '' : __( 'Enter a value.', 'opengunstore' );
		}
		$ok = 'object' === $field['type'] ? is_array( $value ) : is_scalar( $value );
		return $ok ? '' : __( 'That value is not valid here.', 'opengunstore' );
	}

	/**
	 * Run a settings callback and catch what it reports through
	 * add_settings_error(), the channel the old screen showed.
	 *
	 * @param mixed $value
	 * @return array{0:mixed,1:string} The clean value, and the first error message or ''.
	 */
	private static function sanitize_capturing_errors( callable $write, $value ): array {
		global $wp_settings_errors;
		if ( ! function_exists( 'add_settings_error' ) && is_readable( ABSPATH . 'wp-admin/includes/template.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/template.php';
		}
		$before             = $wp_settings_errors;
		$wp_settings_errors = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- isolate one callback's errors.
		$clean              = $write( $value );
		$caught             = (array) $wp_settings_errors;
		$wp_settings_errors = $before; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored.
		return array( $clean, (string) ( $caught[0]['message'] ?? '' ) );
	}

	// ── Home ────────────────────────────────────────────────────────────────

	/** Is the FFL data service filled in (endpoint, client id and key)? */
	public static function data_service_configured(): bool {
		return '' !== (string) get_option( 'ffl_core_api_endpoint', '' )
			&& '' !== (string) get_option( 'ffl_core_api_client_id', '' )
			&& '' !== (string) get_option( self::HMAC, '' );
	}

	/**
	 * Home's first-run guide: a store that started from the new-install module
	 * set, with no FFL source of its own yet, until it finishes or skips the guide.
	 * The bundled list does not count: it imports itself on activation.
	 */
	public static function onboarding_due(): bool {
		return ! get_option( SettingsPage::ONBOARDING_OPTION )
			&& Plugin::FRESH === get_option( Plugin::OPTION )
			&& ! Connection::configured()
			&& ! self::data_service_configured();
	}

	/**
	 * Pure. Whole days from the first of a listing month ("2026-10") to $now;
	 * null when the month is not one.
	 */
	public static function list_age_days( string $month, int $now ): ?int {
		$start = preg_match( '/^\d{4}-\d{2}$/', $month ) ? strtotime( $month . '-01 00:00:00 UTC' ) : false;
		return false === $start ? null : max( 0, intdiv( $now - $start, DAY_IN_SECONDS ) );
	}

	/** The data service's listing status as Home shows it; see service_list(). */
	public const SERVICE_LIST_KEY = 'ffl_core_service_list_status';

	/**
	 * Pure. A GET /v1/sync/status result as Home's FFL list card shows it: when
	 * the data service last imported the ATF listing, how many licences, and a
	 * tone from the service's own stale (60 d) / hard_fail (90 d) verdict.
	 * Anything that is not a sync status reads as unreachable.
	 *
	 * @param array<string,mixed>|\WP_Error $result Result of ApiClient::sync_status().
	 * @return array{reachable:bool,syncedAt:int,rows:int,ageDays:?int,tone:string}
	 */
	public static function service_list( $result, int $now ): array {
		if ( is_wp_error( $result ) || ! is_array( $result ) || ! array_key_exists( 'stale', $result ) ) {
			return array( 'reachable' => false, 'syncedAt' => 0, 'rows' => 0, 'ageDays' => null, 'tone' => 'error' );
		}
		$at = strtotime( (string) ( $result['last_success_at'] ?? '' ) );
		$at = false === $at ? 0 : $at;
		if ( ! empty( $result['hard_fail'] ) ) {
			$tone = 'error';
		} elseif ( ! empty( $result['stale'] ) ) {
			$tone = 'warning';
		} else {
			$tone = 'success';
		}
		return array(
			'reachable' => true,
			'syncedAt'  => $at,
			'rows'      => (int) ( $result['rows_total'] ?? 0 ),
			'ageDays'   => $at > 0 ? max( 0, intdiv( $now - $at, DAY_IN_SECONDS ) ) : null,
			'tone'      => $tone,
		);
	}

	/**
	 * service_list() for the saved credentials, cached so Home does not call the
	 * service on every load: an hour when it answered, five minutes when not.
	 * Home waits on this call, so it gets three seconds, not the usual ten.
	 *
	 * @return array{reachable:bool,syncedAt:int,rows:int,ageDays:?int,tone:string}
	 */
	private static function cached_service_list(): array {
		$cached = get_transient( self::SERVICE_LIST_KEY );
		if ( is_array( $cached ) && isset( $cached['reachable'], $cached['syncedAt'] ) ) {
			$cached['ageDays'] = $cached['syncedAt'] > 0 ? max( 0, intdiv( time() - (int) $cached['syncedAt'], DAY_IN_SECONDS ) ) : null;
			return $cached;
		}
		$list = self::service_list( ApiClient::from_options()->sync_status( 3 ), time() );
		set_transient( self::SERVICE_LIST_KEY, $list, $list['reachable'] ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		return $list;
	}

	/** @return array<string,mixed> */
	public static function status_payload(): array {
		$pos       = Connection::settings();
		$directory = FflDirectory::status();
		$failed    = get_option( FflDirectory::FAILED_OPTION );
		$fallback  = get_transient( FflLookup::FALLBACK_KEY );
		$data      = self::data_service_configured();
		$pickup    = '' !== (string) get_option( 'ffl_core_in_store_pickup_license', '' );
		return array(
			'onboarding' => self::onboarding_due(),
			'pos'        => array(
				'connected' => Connection::is_configured( $pos ),
				'host'      => (string) wp_parse_url( (string) ( $pos['base_url'] ?? '' ), PHP_URL_HOST ),
			),
			'list'       => array(
				'month'      => (string) ( $directory['month'] ?? '' ),
				'rows'       => (int) ( $directory['rows'] ?? 0 ),
				'importedAt' => (int) ( $directory['imported_at'] ?? 0 ),
				'ageDays'    => null === $directory ? null : self::list_age_days( (string) $directory['month'], time() ),
				'failed'     => null === $directory && is_array( $failed ) ? (string) ( $failed['error'] ?? '' ) : '',
				'fallbackAt' => is_array( $fallback ) ? (int) ( $fallback['at'] ?? 0 ) : 0,
				'service'    => $data ? self::cached_service_list() : null,
			),
			'checkout'   => array(
				'selector'    => $data || null !== $directory,
				'dataService' => $data,
				'pickup'      => $pickup,
				'cr'          => (bool) get_option( OrderMeta::OPTION_CR_ENABLED, false ),
			),
			'attention'  => Attention::summary(),
		);
	}

	public function get_status(): \WP_REST_Response {
		return new \WP_REST_Response( self::status_payload() );
	}

	// ── Features ────────────────────────────────────────────────────────────

	/**
	 * The Features page: four groups, every module in exactly one. Checkout &
	 * compliance is the core, always on.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function feature_groups(): array {
		$settings = admin_url( 'admin.php?page=' . SettingsPage::PAGE_SLUG );
		$page     = static fn( string $slug ) => admin_url( 'admin.php?page=' . $slug );
		$groups   = array(
			array(
				'id'      => 'core',
				'title'   => __( 'Checkout & compliance', 'opengunstore' ),
				'core'    => array(
					array( 'id' => 'ffl_checkout', 'name' => __( 'FFL checkout', 'opengunstore' ), 'description' => __( 'Dealer search, in-store pickup and split shipping for mixed carts.', 'opengunstore' ), 'configure' => $settings . '&tab=checkout' ),
					array( 'id' => 'ffl_records', 'name' => __( 'Order compliance', 'opengunstore' ), 'description' => __( 'Signed FFL copies, serial numbers and state restrictions on each order.', 'opengunstore' ), 'configure' => '' ),
				),
				'modules' => array(),
			),
			array(
				'id'      => 'catalog',
				'title'   => __( 'Catalog', 'opengunstore' ),
				'modules' => array(
					'filter' => array( __( 'Sidebar and toolbar filters on shop pages.', 'opengunstore' ), $page( 'ffl-core-filter' ) ),
					'seo'    => array( __( 'Titles, descriptions, schema and redirects.', 'opengunstore' ), $page( 'ffl-seo-settings' ) ),
					'map'    => array( __( 'Hide prices below MAP and take price inquiries.', 'opengunstore' ), $page( 'ffl-core-map' ) ),
				),
			),
			array(
				'id'      => 'operations',
				'title'   => __( 'Operations', 'opengunstore' ),
				'modules' => array(
					'dropship'  => array( __( 'Distributor products and orders through the POS.', 'opengunstore' ), $page( 'ffl-dropship' ) ),
					'tracking'  => array( __( 'A Track an Order page and one email per shipment.', 'opengunstore' ), '' ),
					'sell'      => array( __( 'A form for customers selling you a firearm.', 'opengunstore' ), $settings . '&tab=compliance' ),
					'emails'    => array( __( 'One clean style for every WooCommerce email.', 'opengunstore' ), '' ),
					'hardening' => array( __( 'Hides user names and turns off XML-RPC.', 'opengunstore' ), '' ),
				),
			),
			array(
				'id'      => 'marketing',
				'title'   => __( 'Marketing', 'opengunstore' ),
				'modules' => array(
					'ga4'           => array( __( 'Purchases sent to Google Analytics from the server.', 'opengunstore' ), $page( 'osa-ga4-ecommerce' ) ),
					'heard_from'    => array( __( 'Asks at checkout how the customer found you.', 'opengunstore' ), $page( 'osa-heardfrom' ) ),
					'capture'       => array( __( 'Email signup forms and the new subscriber coupon.', 'opengunstore' ), $settings . '&tab=emails' ),
					'reviews'       => array( __( 'Asks buyers for a Google review a week after the order completes.', 'opengunstore' ), $settings . '&tab=emails' ),
					'back_in_stock' => array( __( 'Emails shoppers when a sold-out item returns.', 'opengunstore' ), $settings . '&tab=emails' ),
					'new_arrivals'  => array( __( 'Emails subscribers what just arrived.', 'opengunstore' ), $settings . '&tab=emails' ),
					'crm_buyers'    => array( __( 'Adds web buyers and POS customers to FluentCRM.', 'opengunstore' ), '' ),
					'cart_sync'     => array( __( 'Sends abandoned carts to FluentCRM.', 'opengunstore' ), '' ),
					'email_opens'   => array( __( 'Records when marketing emails are opened.', 'opengunstore' ), '' ),
				),
			),
		);
		foreach ( $groups as $i => $group ) {
			$cards = array();
			foreach ( $group['modules'] as $id => list( $description, $configure ) ) {
				$blockers = Plugin::blockers( $id );
				$cards[]  = array(
					'id'          => $id,
					// lazy: the module names come from Plugin::MODULES, English only (see there).
					'name'        => Plugin::MODULES[ $id ],
					'description' => $description,
					'on'          => Plugin::on( $id ),
					'blocked'     => $blockers ? SettingsPage::blocked_by( $blockers ) : '',
					'configure'   => $configure,
				);
			}
			$groups[ $i ]['modules'] = $cards;
			$groups[ $i ]['core']    = $group['core'] ?? array();
		}
		return $groups;
	}

	public function get_modules(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'groups' => self::feature_groups() ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function post_module( \WP_REST_Request $request ) {
		$id = (string) $request->get_param( 'id' );
		if ( ! isset( Plugin::MODULES[ $id ] ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'That feature is always on.', 'opengunstore' ), array( 'status' => 400 ) );
		}
		$blockers = Plugin::blockers( $id );
		if ( $blockers ) {
			return new \WP_Error( 'ogs_module_blocked', SettingsPage::blocked_by( $blockers ), array( 'status' => 409 ) );
		}
		$on = rest_sanitize_boolean( $request->get_param( 'on' ) );
		update_option( Plugin::OPTION, Plugin::sanitize_modules( array( $id => $on ? 1 : 0 ), (array) get_option( Plugin::OPTION, array() ) ) );
		return new \WP_REST_Response( array( 'groups' => self::feature_groups() ) );
	}

	// ── Connection probes ───────────────────────────────────────────────────

	/** @return \WP_REST_Response|\WP_Error */
	public function post_test( \WP_REST_Request $request ) {
		if ( ! current_user_can( self::CREDENTIALS_CAP ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'Only an administrator can test the connection.', 'opengunstore' ), array( 'status' => 403 ) );
		}
		$verdict = 'pos' === $request->get_param( 'target' ) ? Connection::probe() : SettingsPage::test_data_service();
		return new \WP_REST_Response( $verdict );
	}
}
