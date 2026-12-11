<?php
/**
 * Runs the plugin's real boot() in a bare PHP process and prints every hook it
 * registered, as JSON: the hook, the callback, and the plugin file that made the
 * add_action() / add_filter() / add_shortcode() call. ModulesOffTest runs one
 * process per case.
 *
 *   php tests/boot-hooks.php front|admin ['{"seo":0}'] [--bare|--no-values|--companion|--pos]
 *
 * The second argument is the `ffl_core_modules` option for the run. FluentCRM
 * and Cart Abandonment Recovery count as installed unless --bare, and the store
 * values the marketing modules need are filled in unless --no-values; --companion
 * runs with the companion growth plugin active (its constant and one of its
 * functions declared, as it would have done before ffl-core boots); --no-wc runs
 * with WooCommerce deactivated (none of its classes exist); --pos with a POS
 * connection stored.
 *
 * The Composer autoloader is switched off before boot(): WordPress has none for
 * this plugin, so a class that boot() did not require must be a fatal here too.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$ffl_boot_admin = 'admin' === ( $argv[1] ?? 'front' );

function is_admin(): bool {
	return $GLOBALS['ffl_boot_admin'];
}
function did_action( $hook ): int {
	// The plugin boots on plugins_loaded:20, after WooCommerce loaded its blocks.
	return 'woocommerce_blocks_loaded' === $hook ? 1 : 0;
}
function plugin_dir_path( $file ) {
	return dirname( $file ) . '/';
}
/** Record one registration, with the file that made the call (the registrar). */
function ffl_boot_record( string $hook, $callback, int $priority, int $accepted_args, string $kind ): void {
	$GLOBALS['__ffl_test_hooks'][ $hook ][] = array(
		'callback'      => $callback,
		'priority'      => $priority,
		'accepted_args' => $accepted_args,
		'kind'          => $kind,
		'by'            => (string) ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 2 )[1]['file'] ?? '' ),
	);
}
function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	ffl_boot_record( $hook, $callback, $priority, $accepted_args, 'action' );
	return true;
}
function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	ffl_boot_record( $hook, $callback, $priority, $accepted_args, 'filter' );
	return true;
}
function add_shortcode( $tag, $callback ): void {
	ffl_boot_record( 'shortcode:' . $tag, $callback, 0, 0, 'shortcode' );
}
function woocommerce_store_api_register_endpoint_data( $args ): void {}
function woocommerce_store_api_register_update_callback( $args ): void {}
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
if ( ! in_array( '--no-wc', $argv, true ) ) {
	eval( 'namespace Automattic\WooCommerce\Blocks\Integrations; interface IntegrationInterface {}' );
	eval( 'final class WooCommerce {}' );
}

require __DIR__ . '/bootstrap.php';

foreach ( spl_autoload_functions() as $ffl_loader ) {
	spl_autoload_unregister( $ffl_loader );
}

define( 'FFL_CORE_VERSION', 'test' );
define( 'FFL_CORE_FILE', dirname( __DIR__ ) . '/opengunstore/opengunstore.php' );
define( 'FFL_CORE_DIR', dirname( __DIR__ ) . '/opengunstore/' );
define( 'FFL_CORE_URL', 'https://store.test/wp-content/plugins/opengunstore/' );

$ffl_boot_flags = array();
foreach ( array_slice( $argv, 2 ) as $ffl_arg ) {
	if ( str_starts_with( $ffl_arg, '--' ) ) {
		$ffl_boot_flags[] = $ffl_arg;
	} else {
		$GLOBALS['__ffl_test_options']['ffl_core_modules'] = json_decode( $ffl_arg, true );
	}
}
if ( ! in_array( '--bare', $ffl_boot_flags, true ) ) {
	define( 'FLUENTCRM', 'fluentcrm' );
	define( 'CARTFLOWS_CA_FILE', __FILE__ );
}
if ( ! in_array( '--no-values', $ffl_boot_flags, true ) ) {
	$GLOBALS['__ffl_test_options']['ffl_core_growth_brand']        = array( 'from' => 'noreply@store.test', 'review_url' => 'https://g.page/r/x/review' );
	$GLOBALS['__ffl_test_options']['ffl_core_signup_coupon_terms'] = array( 'amount' => 10, 'minimum' => 0, 'days' => 3 );
	$GLOBALS['__ffl_test_options']['osa_ga4_settings']             = array( 'measurement_id' => 'G-TEST' );
}
if ( in_array( '--pos', $ffl_boot_flags, true ) ) {
	$GLOBALS['__ffl_test_options']['ffl_core_dropship_pos'] = array( 'base_url' => 'https://pos.example.com', 'api_key' => 'k', 'api_secret' => 's' );
}
if ( in_array( '--companion', $ffl_boot_flags, true ) ) {
	define( 'OSA_GROWTH_VERSION', 'test' );
	function osa_capture_handle() {} // loading our copy now would be a redeclare fatal.
}
ffl_test_reset_hooks();

require FFL_CORE_DIR . 'includes/class-ffl-core-plugin.php';
\FflCore\Plugin::instance()->boot();

/** A callback's name: Class::method, a function name, or "closure". */
function ffl_boot_name( $callback ): string {
	if ( $callback instanceof \Closure ) {
		return 'closure';
	}
	if ( is_array( $callback ) ) {
		return ( is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0] ) . '::' . $callback[1];
	}
	return (string) $callback;
}

$ffl_rows = array();
foreach ( $GLOBALS['__ffl_test_hooks'] as $ffl_hook => $ffl_registrations ) {
	foreach ( $ffl_registrations as $ffl_row ) {
		$ffl_rows[] = array(
			'hook'     => $ffl_hook,
			'kind'     => $ffl_row['kind'],
			'priority' => $ffl_row['priority'],
			'args'     => $ffl_row['accepted_args'],
			'callback' => ffl_boot_name( $ffl_row['callback'] ),
			'by'       => substr( $ffl_row['by'], strlen( FFL_CORE_DIR ) ),
		);
	}
}

echo json_encode( $ffl_rows, JSON_UNESCAPED_SLASHES ), "\n";
