<?php
/**
 * Live dump of everything the plugin registers on a real WordPress: hooks, REST
 * routes, blocks, shortcodes, cron events, settings and admin menus.
 *
 * Not part of the PHPUnit suite. Run it on the same site before and after a
 * change that must not alter the wiring, once per context, and diff the output:
 *
 *   wp eval-file hook-dump.php > front.txt
 *   wp --user=<admin> --exec='define("WP_ADMIN", true);' eval-file hook-dump.php > admin.txt
 *
 * Never with `--context=admin`: WP-CLI's admin context loads wp-admin/menu.php
 * and fires admin_menu for every plugin, and WooCommerce's menu code is fatal
 * there (wc_get_page_screen_id() is undefined). On a live store that fatal
 * sends the owner a recovery-mode email. This script refuses to run that way,
 * and it never fires admin_menu or admin_init itself: it calls only this
 * plugin's own menu and settings registrations.
 *
 * Read-only. Closures are named by the file that defines them, without a line
 * number, so moving code inside a file does not show up as a difference.
 */

if ( defined( 'WP_CLI' ) && WP_CLI && 'admin' === ( WP_CLI::get_runner()->config['context'] ?? '' ) ) {
	WP_CLI::error( "Do not run this with --context=admin (fatal in WooCommerce's menu code). For the admin dump use:\n  wp --user=<admin> --exec='define(\"WP_ADMIN\", true);' eval-file hook-dump.php" );
}

// The companion growth plugin's files count as ours too, so a dump taken while
// it is active lists the hooks its modules then hand over to includes/growth/.
$ffl_dump_roots = array(
	wp_normalize_path( FFL_CORE_DIR )                    => '',
	wp_normalize_path( WP_PLUGIN_DIR . '/osa-growth/' ) => 'osa-growth:',
);

/** The plugin-relative file a callback is defined in, or '' when it is not the plugin's. */
$ffl_dump_file = static function ( $callback ) use ( $ffl_dump_roots ): string {
	try {
		if ( $callback instanceof Closure || ( is_string( $callback ) && ! str_contains( $callback, '::' ) ) ) {
			$ref = new ReflectionFunction( $callback );
		} elseif ( is_array( $callback ) ) {
			$ref = new ReflectionMethod( $callback[0], $callback[1] );
		} elseif ( is_string( $callback ) ) {
			$ref = new ReflectionMethod( $callback );
		} else {
			return '';
		}
	} catch ( ReflectionException $e ) {
		return '';
	}
	$file = wp_normalize_path( (string) $ref->getFileName() );
	foreach ( $ffl_dump_roots as $root => $prefix ) {
		if ( str_starts_with( $file, $root ) ) {
			return $prefix . substr( $file, strlen( $root ) );
		}
	}
	return '';
};

$ffl_dump_name = static function ( $callback ) use ( $ffl_dump_file ): string {
	if ( $callback instanceof Closure ) {
		return 'closure@' . $ffl_dump_file( $callback );
	}
	if ( is_array( $callback ) ) {
		return ( is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0] ) . '::' . $callback[1];
	}
	return is_string( $callback ) ? $callback : gettype( $callback );
};

/** Ours, or one of the __return_* helpers (a registration made by anyone: they have no owner to read back). */
$ffl_dump_mine = static function ( $callback ) use ( $ffl_dump_file ): bool {
	return '' !== $ffl_dump_file( $callback ) || ( is_string( $callback ) && str_starts_with( $callback, '__return_' ) );
};

$ffl_dump_section = static function ( string $title, array $lines ): void {
	echo "== {$title} (" . count( $lines ) . ")\n" . implode( "\n", $lines ) . "\n\n";
};

// This plugin's own menus and settings, registered by calling its callbacks
// directly. Firing admin_menu / admin_init would run every other plugin's too.
if ( is_admin() ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	foreach ( array( 'admin_menu' => '', 'admin_init' => 'register_settings' ) as $ffl_dump_hook => $ffl_dump_only ) {
		foreach ( ( $GLOBALS['wp_filter'][ $ffl_dump_hook ]->callbacks ?? array() ) as $ffl_dump_callbacks ) {
			foreach ( $ffl_dump_callbacks as $ffl_dump_entry ) {
				$ffl_dump_callback = $ffl_dump_entry['function'];
				if ( '' === $ffl_dump_file( $ffl_dump_callback ) || ( '' !== $ffl_dump_only && ( ! is_array( $ffl_dump_callback ) || $ffl_dump_only !== $ffl_dump_callback[1] ) ) ) {
					continue;
				}
				$ffl_dump_callback( '' );
			}
		}
	}
}
$ffl_dump_routes = rest_get_server()->get_routes();

// Hooks, in the order WordPress would run them.
$ffl_dump_lines = array();
foreach ( $GLOBALS['wp_filter'] as $ffl_dump_hook => $ffl_dump_hooked ) {
	foreach ( $ffl_dump_hooked->callbacks as $ffl_dump_priority => $ffl_dump_callbacks ) {
		foreach ( $ffl_dump_callbacks as $ffl_dump_entry ) {
			if ( $ffl_dump_mine( $ffl_dump_entry['function'] ) ) {
				$ffl_dump_lines[] = "{$ffl_dump_hook} {$ffl_dump_priority} {$ffl_dump_entry['accepted_args']} " . $ffl_dump_name( $ffl_dump_entry['function'] );
			}
		}
	}
}
// Sorted by hook only: sort() is stable, so the run order inside a hook is kept.
usort( $ffl_dump_lines, static fn( $a, $b ) => strcmp( strtok( $a, ' ' ), strtok( $b, ' ' ) ) );
$ffl_dump_section( 'hooks', $ffl_dump_lines );

$ffl_dump_lines = array();
foreach ( $ffl_dump_routes as $ffl_dump_route => $ffl_dump_endpoints ) {
	foreach ( $ffl_dump_endpoints as $ffl_dump_endpoint ) {
		if ( ! isset( $ffl_dump_endpoint['callback'] ) || '' === $ffl_dump_file( $ffl_dump_endpoint['callback'] ) ) {
			continue;
		}
		$ffl_dump_args = array_keys( $ffl_dump_endpoint['args'] ?? array() );
		sort( $ffl_dump_args );
		$ffl_dump_lines[] = $ffl_dump_route
			. ' ' . implode( ',', array_keys( array_filter( $ffl_dump_endpoint['methods'] ?? array() ) ) )
			. ' ' . $ffl_dump_name( $ffl_dump_endpoint['callback'] )
			. ' permission=' . $ffl_dump_name( $ffl_dump_endpoint['permission_callback'] ?? '' )
			. ' args=' . implode( ',', $ffl_dump_args );
	}
}
sort( $ffl_dump_lines );
$ffl_dump_section( 'rest routes', $ffl_dump_lines );

$ffl_dump_lines = array_keys( WP_Block_Type_Registry::get_instance()->get_all_registered() );
sort( $ffl_dump_lines );
$ffl_dump_section( 'blocks', $ffl_dump_lines );

$ffl_dump_lines = array();
foreach ( $GLOBALS['shortcode_tags'] as $ffl_dump_tag => $ffl_dump_callback ) {
	$ffl_dump_lines[] = $ffl_dump_tag . ' ' . $ffl_dump_name( $ffl_dump_callback );
}
sort( $ffl_dump_lines );
$ffl_dump_section( 'shortcodes', $ffl_dump_lines );

$ffl_dump_lines = array();
foreach ( (array) _get_cron_array() as $ffl_dump_events ) {
	foreach ( (array) $ffl_dump_events as $ffl_dump_hook => $ffl_dump_instances ) {
		foreach ( $ffl_dump_instances as $ffl_dump_event ) {
			$ffl_dump_lines[] = $ffl_dump_hook . ' ' . ( $ffl_dump_event['schedule'] ?: 'once' ) . ' ' . wp_json_encode( $ffl_dump_event['args'] );
		}
	}
}
$ffl_dump_lines = array_unique( $ffl_dump_lines );
sort( $ffl_dump_lines );
$ffl_dump_section( 'cron', $ffl_dump_lines );

$ffl_dump_lines = array();
foreach ( get_registered_settings() as $ffl_dump_option => $ffl_dump_setting ) {
	$ffl_dump_lines[] = $ffl_dump_option . ' group=' . ( $ffl_dump_setting['group'] ?? '' ) . ' type=' . ( $ffl_dump_setting['type'] ?? '' );
}
sort( $ffl_dump_lines );
$ffl_dump_section( 'settings', $ffl_dump_lines );

// Menus keep their order: it is the order the screens appear in.
$ffl_dump_lines = array();
foreach ( (array) ( $GLOBALS['menu'] ?? array() ) as $ffl_dump_position => $ffl_dump_item ) {
	$ffl_dump_lines[] = "top {$ffl_dump_position} {$ffl_dump_item[2]} cap={$ffl_dump_item[1]} " . wp_strip_all_tags( (string) $ffl_dump_item[0] );
}
foreach ( (array) ( $GLOBALS['submenu'] ?? array() ) as $ffl_dump_parent => $ffl_dump_items ) {
	foreach ( $ffl_dump_items as $ffl_dump_item ) {
		$ffl_dump_lines[] = "sub {$ffl_dump_parent} {$ffl_dump_item[2]} cap={$ffl_dump_item[1]} " . wp_strip_all_tags( (string) $ffl_dump_item[0] );
	}
}
$ffl_dump_section( 'admin menu', $ffl_dump_lines );
