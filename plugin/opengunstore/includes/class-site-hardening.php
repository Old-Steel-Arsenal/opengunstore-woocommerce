<?php
/**
 * Site hardening: no username enumeration, no XML-RPC, baseline security
 * headers, no wp-admin file editor.
 *
 * Anonymous visitors could list admin login names three ways (REST users
 * routes, `/?author=N` redirecting to `/author/<login>/`) and, on top of that,
 * brute-force passwords through xmlrpc.php (`system.multicall`). Nothing on
 * either store uses XML-RPC. Logged-in requests (editor, application-password
 * connectors) are untouched; author archives themselves stay reachable.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class SiteHardening {

	/** No Content-Security-Policy: checkout embeds payment iframes and third-party scripts. */
	private const HEADERS = array(
		'X-Content-Type-Options' => 'nosniff',
		'X-Frame-Options'        => 'SAMEORIGIN',
		'Referrer-Policy'        => 'strict-origin-when-cross-origin',
	);

	public function register(): void {
		// Only read at request time (map_meta_cap for edit_files/edit_plugins/edit_themes),
		// so defining it while plugins load is early enough.
		defined( 'DISALLOW_FILE_EDIT' ) || define( 'DISALLOW_FILE_EDIT', true );

		// Front end (WP::send_headers), wp-admin and wp-login.php. 11 = after core's
		// send_frame_options_header on admin_init/login_init, so its X-Frame-Options is seen.
		add_action( 'send_headers', array( $this, 'send_security_headers' ) );
		add_action( 'admin_init', array( $this, 'send_security_headers' ), 11 );
		add_action( 'login_init', array( $this, 'send_security_headers' ), 11 );

		add_filter( 'rest_endpoints', array( $this, 'hide_user_routes' ) );
		add_filter( 'request', array( $this, 'block_author_enumeration' ) );
		add_filter( 'xmlrpc_enabled', '__return_false' );
		add_filter( 'xmlrpc_methods', array( $this, 'no_xmlrpc_methods' ) );
		add_filter( 'wp_headers', array( $this, 'drop_pingback_header' ) );
	}

	/**
	 * @param mixed $endpoints Route map from WP_REST_Server::get_routes().
	 * @return mixed
	 */
	public function hide_user_routes( $endpoints ) {
		if ( is_array( $endpoints ) && ! is_user_logged_in() ) {
			unset( $endpoints['/wp/v2/users'], $endpoints['/wp/v2/users/(?P<id>[\d]+)'] );
		}
		return $endpoints;
	}

	/**
	 * `/?author=<digits>` is what makes canonical redirect to the login-named
	 * author URL. Answer it with a 404 instead, the same way core flags an
	 * unmatched request (`error` = 404).
	 *
	 * @param mixed $vars Parsed query vars.
	 * @return mixed
	 */
	public function block_author_enumeration( $vars ) {
		if ( is_array( $vars ) && isset( $vars['author'] ) && ( is_string( $vars['author'] ) || is_int( $vars['author'] ) )
			&& 1 === preg_match( '/^\d+$/', (string) $vars['author'] ) && ! is_user_logged_in() ) {
			unset( $vars['author'] );
			$vars['error'] = '404';
		}
		return $vars;
	}

	/** @return array<string,callable> */
	public function no_xmlrpc_methods(): array {
		return array();
	}

	/**
	 * @param mixed $headers Response headers.
	 * @return mixed
	 */
	public function drop_pingback_header( $headers ) {
		if ( is_array( $headers ) ) {
			unset( $headers['X-Pingback'] );
		}
		return $headers;
	}

	public function send_security_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		header_remove( 'X-Powered-By' );
		foreach ( self::missing_security_headers( headers_list(), is_ssl() ) as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}

	/**
	 * @param string[] $sent Header lines already queued ("Name: value", as headers_list()).
	 * @return array<string,string> Security headers not yet present, name => value.
	 */
	public static function missing_security_headers( array $sent, bool $ssl ): array {
		$want = self::HEADERS;
		if ( $ssl ) {
			$want['Strict-Transport-Security'] = 'max-age=31536000';
		}
		$seen = array_map( static fn( $line ): string => strtolower( trim( (string) strstr( (string) $line, ':', true ) ) ), $sent );
		return array_filter( $want, static fn( string $name ): bool => ! in_array( strtolower( $name ), $seen, true ), ARRAY_FILTER_USE_KEY );
	}
}
