<?php
/**
 * SiteHardening: anonymous user enumeration (REST + ?author=N) and XML-RPC are shut,
 * security headers go out once, the wp-admin file editor is off.
 */
declare( strict_types=1 );

use FflCore\SiteHardening;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/class-site-hardening.php';

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in(): bool { return (bool) ( $GLOBALS['__ffl_test_logged_in'] ?? false ); }
}
if ( ! function_exists( 'is_ssl' ) ) {
	function is_ssl(): bool { return false; }
}
if ( ! function_exists( '__return_false' ) ) {
	function __return_false(): bool { return false; }
}

final class SiteHardeningTest extends TestCase {

	private const USERS   = '/wp/v2/users';
	private const USER_ID = '/wp/v2/users/(?P<id>[\d]+)';

	private SiteHardening $h;

	protected function setUp(): void {
		$GLOBALS['__ffl_test_logged_in'] = false;
		ffl_test_reset_hooks();
		$this->h = new SiteHardening();
		$this->h->register();
	}

	/** Run $value through every callback registered on $hook, as apply_filters would. */
	private function apply( string $hook, $value ) {
		foreach ( $GLOBALS['__ffl_test_hooks'][ $hook ] ?? array() as $row ) {
			$value = call_user_func( $row['callback'], $value );
		}
		return $value;
	}

	private function routes(): array {
		return array(
			self::USERS      => array( 'users list' ),
			self::USER_ID    => array( 'single user' ),
			'/wp/v2/users/me' => array( 'me' ),
			'/wp/v2/posts'   => array( 'posts' ),
		);
	}

	public function test_anonymous_loses_both_user_routes_and_nothing_else(): void {
		$out = $this->apply( 'rest_endpoints', $this->routes() );
		$this->assertArrayNotHasKey( self::USERS, $out );
		$this->assertArrayNotHasKey( self::USER_ID, $out );
		$this->assertArrayHasKey( '/wp/v2/users/me', $out );
		$this->assertArrayHasKey( '/wp/v2/posts', $out );
	}

	public function test_logged_in_keeps_user_routes(): void {
		$GLOBALS['__ffl_test_logged_in'] = true;
		$this->assertSame( $this->routes(), $this->apply( 'rest_endpoints', $this->routes() ) );
	}

	public function test_anonymous_numeric_author_becomes_404(): void {
		foreach ( array( '1', 42, '007' ) as $author ) {
			$out = $this->apply( 'request', array( 'author' => $author ) );
			$this->assertArrayNotHasKey( 'author', $out );
			$this->assertSame( '404', $out['error'] );
		}
	}

	public function test_logged_in_numeric_author_passes(): void {
		$GLOBALS['__ffl_test_logged_in'] = true;
		$this->assertSame( array( 'author' => '1' ), $this->apply( 'request', array( 'author' => '1' ) ) );
	}

	public function test_non_numeric_or_other_author_queries_pass(): void {
		foreach ( array(
			array( 'author_name' => 'jane' ),
			array( 'author' => 'jane' ),
			array( 'author' => '-1' ),
			array( 'author' => '1,2' ),
			array( 'author' => array( '1' ) ),
			array( 'author' => '' ),
			array( 'pagename' => 'shop' ),
		) as $vars ) {
			$this->assertSame( $vars, $this->apply( 'request', $vars ) );
		}
	}

	public function test_xmlrpc_disabled_and_method_table_empty(): void {
		$this->assertFalse( $this->apply( 'xmlrpc_enabled', true ) );
		$this->assertSame(
			array(),
			$this->apply( 'xmlrpc_methods', array( 'system.multicall' => 'x', 'wp.getUsersBlogs' => 'x', 'pingback.ping' => 'x' ) )
		);
	}

	public function test_x_pingback_header_removed_others_kept(): void {
		$out = $this->apply( 'wp_headers', array( 'X-Pingback' => 'https://example.test/xmlrpc.php', 'Content-Type' => 'text/html' ) );
		$this->assertSame( array( 'Content-Type' => 'text/html' ), $out );
	}

	private const BASE = array(
		'X-Content-Type-Options' => 'nosniff',
		'X-Frame-Options'        => 'SAMEORIGIN',
		'Referrer-Policy'        => 'strict-origin-when-cross-origin',
	);

	public function test_header_set_without_ssl_has_no_hsts(): void {
		$this->assertSame( self::BASE, SiteHardening::missing_security_headers( array(), false ) );
	}

	public function test_header_set_with_ssl_adds_plain_hsts(): void {
		$this->assertSame(
			self::BASE + array( 'Strict-Transport-Security' => 'max-age=31536000' ),
			SiteHardening::missing_security_headers( array(), true )
		);
	}

	public function test_headers_already_sent_are_not_repeated(): void {
		// Core's admin_init/login_init already sends X-Frame-Options; a host may send HSTS.
		$sent = array(
			'x-frame-options: DENY',
			'Content-Type: text/html; charset=UTF-8',
			'Strict-Transport-Security : max-age=63072000; includeSubDomains',
			'garbage-without-colon',
		);
		$this->assertSame(
			array(
				'X-Content-Type-Options' => 'nosniff',
				'Referrer-Policy'        => 'strict-origin-when-cross-origin',
			),
			SiteHardening::missing_security_headers( $sent, true )
		);
		$all = array_map( static fn( $k, $v ) => "$k: $v", array_keys( self::BASE ), self::BASE );
		$this->assertSame( array(), SiteHardening::missing_security_headers( $all, false ) );
	}

	public function test_headers_sent_on_front_admin_and_login(): void {
		$this->assertSame( 10, ffl_test_hook( 'send_headers', 'send_security_headers' )['priority'] ?? null );
		$this->assertSame( 11, ffl_test_hook( 'admin_init', 'send_security_headers' )['priority'] ?? null );
		$this->assertSame( 11, ffl_test_hook( 'login_init', 'send_security_headers' )['priority'] ?? null );
	}

	public function test_sender_is_silent_from_cli(): void {
		$this->h->send_security_headers();
		$this->addToAssertionCount( 1 );
	}

	public function test_file_editor_disabled(): void {
		$this->assertTrue( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT );
	}
}
