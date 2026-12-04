<?php
/**
 * Live check: osa-seo/* abilities through the real WP Abilities REST run
 * controller and the MCP adapter's execute-ability, on a real WordPress.
 *
 * Not part of the PHPUnit suite (needs WP core + WooCommerce + ffl-core
 * active). Run on a local site, e.g. osa-local:
 *
 *   wp eval-file seo-abilities-rest.php
 *
 * Read-only: it only calls read abilities and write abilities whose input
 * fails validation before their callback runs. Prints one line per check and
 * exits non-zero on any failure.
 */

$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
if ( ! $admins ) {
	WP_CLI::error( 'no administrator user' );
}

$seen = array();
add_action(
	'wp_before_execute_ability',
	static function ( $name, $input ) use ( &$seen ) {
		$seen[ $name ] = $input;
	},
	10,
	2
);

$run = static function ( string $method, string $ability, $input = null ) {
	$req = new WP_REST_Request( $method, '/wp-abilities/v1/abilities/' . $ability . '/run' );
	if ( null !== $input ) {
		if ( 'GET' === $method ) {
			$req->set_query_params( array( 'input' => $input ) );
		} else {
			$req->set_header( 'Content-Type', 'application/json' );
			$req->set_body( wp_json_encode( array( 'input' => $input ) ) );
		}
	}
	return rest_do_request( $req );
};

$failures = 0;
$check    = static function ( string $label, bool $ok, string $detail = '' ) use ( &$failures ) {
	if ( ! $ok ) {
		++$failures;
	}
	WP_CLI::line( ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( '' !== $detail ? "  [$detail]" : '' ) );
};

wp_set_current_user( (int) $admins[0] );

// 1. All-optional read abilities: bare GET -> 200, callback got array().
foreach ( array( 'osa-seo/list-products', 'osa-seo/audit-site', 'osa-seo/get-settings' ) as $name ) {
	unset( $seen[ $name ] );
	$res = $run( 'GET', $name );
	$check(
		"$name bare GET -> 200 with input []",
		200 === $res->get_status() && array_key_exists( $name, $seen ) && array() === $seen[ $name ],
		'status ' . $res->get_status()
	);
}

// 2. With input: same result as calling the service directly.
$res = $run( 'GET', 'osa-seo/list-products', array( 'limit' => '2' ) );
$check(
	'list-products GET input[limit]=2 matches Service::list_products',
	200 === $res->get_status() && $res->get_data() == \FflCore\SEO\Service::list_products( array( 'limit' => 2 ) ),
	'status ' . $res->get_status()
);
$res = $run( 'GET', 'osa-seo/get-settings', array( 'foo' => '1' ) );
$check(
	'get-settings GET with a stray key -> 200 (was a PHP fatal)',
	200 === $res->get_status() && $res->get_data() == \FflCore\SEO\Service::get_settings(),
	'status ' . $res->get_status()
);

// 3. Required input still enforced with a readable 400.
foreach ( array( array( 'GET', 'osa-seo/get-meta' ), array( 'GET', 'osa-seo/get-product' ), array( 'POST', 'osa-seo/set-meta' ), array( 'POST', 'osa-seo/update-settings' ) ) as $c ) {
	$res  = $run( $c[0], $c[1] );
	$data = $res->get_data();
	$msg  = is_array( $data ) ? (string) ( $data['message'] ?? '' ) : '';
	$check( "{$c[1]} bare {$c[0]} -> 400", 400 === $res->get_status(), $msg );
}
foreach ( array( 'osa-seo/set-meta', 'osa-seo/update-settings' ) as $name ) {
	$res  = $run( 'POST', $name, array() );
	$data = $res->get_data();
	$msg  = is_array( $data ) ? (string) ( $data['message'] ?? '' ) : '';
	$check( "$name POST input {} -> 400 naming the missing property", 400 === $res->get_status() && false !== strpos( $msg, 'required property' ), $msg );
}

// 4. MCP adapter path (passes an array) is unaffected.
$exec = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'mcp-adapter/execute-ability' ) : null;
if ( $exec ) {
	$out = $exec->execute( array( 'ability_name' => 'osa-seo/list-products', 'parameters' => array( 'limit' => 2 ) ) );
	$check(
		'mcp-adapter execute-ability list-products limit=2 matches Service',
		is_array( $out ) && ! empty( $out['success'] ) && $out['data'] == \FflCore\SEO\Service::list_products( array( 'limit' => 2 ) )
	);
	// {} -> null via AbilityArgumentNormalizer, then check_permissions(null).
	foreach ( array( 'osa-seo/get-settings', 'osa-seo/list-products', 'osa-seo/audit-site' ) as $name ) {
		unset( $seen[ $name ] );
		$out = $exec->execute( array( 'ability_name' => $name, 'parameters' => array() ) );
		$check(
			"mcp-adapter execute-ability $name {} -> success, input []",
			is_array( $out ) && ! empty( $out['success'] ) && array_key_exists( $name, $seen ) && array() === $seen[ $name ],
			is_wp_error( $out ) ? $out->get_error_message() : ''
		);
	}
} else {
	WP_CLI::line( 'SKIP mcp-adapter not active' );
}

// 5. Permissions unchanged: anonymous bare GET is refused, not run.
wp_set_current_user( 0 );
foreach ( array( 'osa-seo/get-settings', 'osa-seo/list-products' ) as $name ) {
	unset( $seen[ $name ] );
	$res = $run( 'GET', $name );
	$check( "$name anonymous -> 401", 401 === $res->get_status() && ! isset( $seen[ $name ] ), 'status ' . $res->get_status() );
}

if ( $failures ) {
	WP_CLI::error( "$failures check(s) failed" );
}
WP_CLI::success( 'all checks passed' );
