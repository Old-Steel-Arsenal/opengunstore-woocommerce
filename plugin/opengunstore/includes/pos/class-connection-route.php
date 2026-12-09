<?php
/**
 * `ffl-core/v1/pos-connection`: the POS hands the shop its connection.
 *
 * The POS's one-click connect gets a WooCommerce REST key through
 * WooCommerce's own authorize screen, then PUTs the plugin's half of the
 * connection here with that key, so nobody copies secrets between the two
 * admin screens. The route sits inside WooCommerce's REST authentication
 * (the same check as `wc/v3`), so the caller is the key's user and must be
 * able to manage WooCommerce.
 *
 * The new credentials are tried against the POS before they are stored; a
 * connection that cannot reach the POS never replaces one that can.
 *
 *   GET → { connected: bool, base_url: string }
 *   PUT { base_url, api_key, api_secret, webhook_secret } → { connected: true }
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Pos;

defined( 'ABSPATH' ) || exit;

final class ConnectionRoute {

	public const NAMESPACE = 'ffl-core/v1';
	public const ROUTE     = '/pos-connection';

	/** The POS method the new credentials are tried on: any signed-in user may call it. */
	public const PROBE = 'frappe.auth.get_logged_user';

	private const FIELDS = array( 'base_url', 'api_key', 'api_secret', 'webhook_secret' );

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'woocommerce_rest_is_request_to_rest_api', array( self::class, 'is_ours' ) );
	}

	public function routes(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get' ),
					'permission_callback' => array( self::class, 'allowed' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'put' ),
					'permission_callback' => array( self::class, 'allowed_to_write' ),
				),
			)
		);
	}

	/**
	 * Let WooCommerce authenticate this route with its REST keys. It only does
	 * that for its own namespaces unless told otherwise.
	 *
	 * @param bool $is_rest_api_request WooCommerce's own answer.
	 */
	public static function is_ours( $is_rest_api_request ): bool {
		if ( $is_rest_api_request ) {
			return true;
		}
		$path = self::NAMESPACE . self::ROUTE;
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared, never stored or printed.
		return str_contains( $uri, rest_get_url_prefix() . '/' . $path ) || str_contains( rawurldecode( $uri ), 'rest_route=/' . $path );
	}

	/**
	 * Is this request for a route of ours under NAMESPACE: the path itself, or
	 * WordPress's own rest_route argument, never a match somewhere else in the
	 * query string.
	 *
	 * @param string $route The route as a regular expression, e.g. '/orders/\d+/serials'.
	 */
	public static function requested( string $route ): bool {
		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched, never stored or printed.
		$route = '/' . self::NAMESPACE . $route . '/?';
		$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( 1 === preg_match( '#/' . preg_quote( rest_get_url_prefix(), '#' ) . $route . '$#', rawurldecode( $path ) ) ) {
			return true;
		}
		parse_str( (string) wp_parse_url( $uri, PHP_URL_QUERY ), $query );
		return isset( $query['rest_route'] ) && is_string( $query['rest_route'] )
			&& 1 === preg_match( '#^' . $route . '$#', $query['rest_route'] );
	}

	/** @return true|\WP_Error */
	public static function allowed() {
		if ( ! is_ssl() && 'local' !== wp_get_environment_type() ) {
			return new \WP_Error( 'rest_https_required', __( 'Connect over HTTPS.', 'opengunstore' ), array( 'status' => 403 ) );
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'opengunstore' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	/**
	 * Replacing the POS address and its keys is an administrator's call, as on
	 * the settings page: whoever holds them receives every customer enquiry and
	 * can sign the POS's calls into the shop.
	 *
	 * @return true|\WP_Error
	 */
	public static function allowed_to_write() {
		$allowed = self::allowed();
		if ( true === $allowed && ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'Only an administrator can connect the POS.', 'opengunstore' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return $allowed;
	}

	public function get(): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'connected' => Connection::configured(),
				'base_url'  => (string) ( Connection::settings()['base_url'] ?? '' ),
			)
		);
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function put( \WP_REST_Request $request ) {
		$incoming = self::parse( (array) $request->get_json_params() );
		if ( is_wp_error( $incoming ) ) {
			return $incoming;
		}
		$probe = Client::call( $incoming, self::PROBE, new \stdClass(), 15 );
		if ( is_wp_error( $probe ) ) {
			return new \WP_Error(
				'pos_unreachable',
				/* translators: %s: why the POS refused or could not be reached */
				sprintf( __( 'The shop could not reach the POS with these credentials: %s', 'opengunstore' ), $probe->get_error_message() ),
				array( 'status' => 422 )
			);
		}
		update_option( Connection::OPTION, array_merge( Connection::settings(), $incoming ), false );
		self::revoke_older_keys( get_current_user_id(), self::consumer_key( $request ) );
		return new \WP_REST_Response( array( 'connected' => true ) );
	}

	/**
	 * The app name the POS gives WooCommerce's authorize screen. WooCommerce
	 * describes the key "<name> - API (<date>)" in the admin's language, so
	 * only the name is matched.
	 */
	public const APP_NAME = 'OpenGunstore';

	/**
	 * Every connect approves a new WooCommerce REST key and the POS cannot
	 * delete the old one (wc/v3 has no key endpoint), so the shop does it: once
	 * the new connection is stored, the POS's other keys for this user (described starting with APP_NAME) go.
	 * Nothing is revoked when the key in use cannot be identified.
	 */
	private static function revoke_older_keys( int $user_id, string $consumer_key ): void {
		global $wpdb;
		if ( $user_id <= 0 || '' === $consumer_key || ! function_exists( 'wc_api_hash' ) ) {
			return;
		}
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"DELETE FROM {$wpdb->prefix}woocommerce_api_keys WHERE user_id = %d AND description LIKE %s AND consumer_key <> %s",
				$user_id,
				$wpdb->esc_like( self::APP_NAME ) . '%',
				wc_api_hash( $consumer_key )
			)
		);
	}

	/**
	 * Pure. The consumer key this request authenticated with, wherever
	 * WooCommerce read it from: HTTP Basic (PHP's parsed user, or the raw
	 * header), the query string, or OAuth 1.0a parameters. '' when absent.
	 *
	 * @param \WP_REST_Request|null $request The request.
	 * @param array<string,mixed>   $server  $_SERVER.
	 */
	public static function consumer_key( $request, array $server = array() ): string {
		$server = array() === $server ? $_SERVER : $server; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- read only to find the key, compared as a hash.
		$candidates = array( (string) ( $server['PHP_AUTH_USER'] ?? '' ) );
		$header     = $request ? (string) $request->get_header( 'authorization' ) : '';
		if ( preg_match( '/^Basic\s+(\S+)/i', $header, $m ) ) {
			$candidates[] = strtok( (string) base64_decode( $m[1], true ), ':' ) ?: ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- HTTP Basic credentials.
		}
		if ( $request ) {
			$candidates[] = (string) $request->get_param( 'consumer_key' );
			$candidates[] = (string) $request->get_param( 'oauth_consumer_key' );
		}
		foreach ( $candidates as $key ) {
			if ( str_starts_with( $key, 'ck_' ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * Pure. The four fields, trimmed, with a usable base URL; or why not.
	 *
	 * @param array<string,mixed> $body The decoded JSON body.
	 * @return array<string,string>|\WP_Error
	 */
	public static function parse( array $body ) {
		$out = array();
		foreach ( self::FIELDS as $field ) {
			$value = isset( $body[ $field ] ) && is_scalar( $body[ $field ] ) ? trim( (string) $body[ $field ] ) : '';
			if ( '' === $value ) {
				/* translators: %s: field name */
				return new \WP_Error( 'rest_missing_param', sprintf( __( 'Missing %s.', 'opengunstore' ), $field ), array( 'status' => 400 ) );
			}
			$out[ $field ] = $value;
		}
		$url    = untrailingslashit( esc_url_raw( $out['base_url'], array( 'https', 'http' ) ) );
		$scheme = (string) wp_parse_url( $url, PHP_URL_SCHEME );
		if ( '' === $url || ( 'https' !== $scheme && 'local' !== wp_get_environment_type() ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'The POS address must be an https:// URL.', 'opengunstore' ), array( 'status' => 400 ) );
		}
		$out['base_url'] = $url;
		return $out;
	}
}
