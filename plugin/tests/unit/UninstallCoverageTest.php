<?php
/**
 * Uninstalling must remove everything the plugin stored. This reads the
 * source for every option, transient and table the plugin names, runs the
 * real uninstall.php against a recording database, and fails on any name the
 * script does not reach — so a new option cannot be added without also being
 * cleaned up.
 */
declare( strict_types=1 );

use FflCore\Tests\ModuleMap;
use PHPUnit\Framework\TestCase;

final class UninstallCoverageTest extends TestCase {

	/** Options the plugin reads but does not own. */
	private const NOT_OURS = '/^(woocommerce_|wc_|blogname$|blogdescription$|admin_email$|date_format$|time_format$|page_on_front$|page_for_posts$|permalink_structure$|active_plugins$)/';

	/** @return array{options:array<int,string>,transients:array<int,string>,tables:array<int,string>} */
	private static function names(): array {
		$options    = array();
		$transients = array();
		$tables     = array();
		foreach ( ModuleMap::files() as $file ) {
			if ( 'uninstall.php' === $file ) {
				continue;
			}
			$source = (string) file_get_contents( ModuleMap::ROOT . $file );

			preg_match_all( "/\\b(?:get|update|add|delete)_option\\(\\s*'([a-z0-9_]+)'/", $source, $m );
			$options = array_merge( $options, $m[1] );
			preg_match_all( "/\\bregister_setting\\(\\s*[^,]+,\\s*'([a-z0-9_]+)'/", $source, $m );
			$options = array_merge( $options, $m[1] );
			preg_match_all( "/\\b(?:get|set|delete)_transient\\(\\s*'([a-z0-9_]+)'/", $source, $m );
			$transients = array_merge( $transients, $m[1] );

			// Names held in class constants: OPT_* / *OPTION* are options, *_KEY
			// is a transient key (meta, session and cart keys aside), TABLE is a
			// table.
			preg_match_all( "/\\bconst\\s+([A-Z_]+)\\s*=\\s*'([a-z0-9_]+)'/", $source, $m, PREG_SET_ORDER );
			foreach ( $m as list( , $const, $value ) ) {
				if ( 'TABLE' === $const ) {
					$tables[] = $value;
				} elseif ( preg_match( '/^(OPT_|.*OPTION)/', $const ) && ! str_ends_with( $const, '_GROUP' ) ) {
					$options[] = $value;
				} elseif ( str_ends_with( $const, '_KEY' ) && ! in_array( $const, array( 'META_KEY', 'SESSION_KEY', 'CART_KEY' ), true ) ) {
					$transients[] = $value;
				}
			}

			if ( str_contains( $source, 'CREATE TABLE' ) ) {
				preg_match_all( "/\\\$wpdb->prefix\\s*\\.\\s*'([a-z0-9_]+)'/", $source, $m );
				$tables = array_merge( $tables, $m[1] );
			}
		}
		$ours = static fn( array $names ): array => array_values(
			array_unique( array_filter( $names, static fn( string $n ): bool => ! preg_match( self::NOT_OURS, $n ) ) )
		);
		return array(
			'options'    => $ours( $options ),
			'transients' => $ours( $transients ),
			'tables'     => $ours( $tables ),
		);
	}

	/**
	 * While the companion growth plugin is installed, its rows and jobs are its
	 * own (and what a rollback runs on): uninstall leaves every `osa_` one.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_uninstall_leaves_the_companion_plugins_data_while_it_is_installed(): void {
		function wp_clear_scheduled_hook( $hook ) { $GLOBALS['__ffl_uninstall_cron'][] = $hook; return 0; }
		function wp_cache_flush() { return true; }
		$GLOBALS['__ffl_test_options']['active_plugins'] = array( 'osa-growth/osa-growth.php' );
		$GLOBALS['wpdb'] = new class() {
			public string $options = 'wp_options';
			public string $prefix  = 'wp_';
			/** @var array<int,string> */
			public array $queries = array();
			public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
			public function prepare( string $sql, ...$args ): string { return vsprintf( str_replace( '%s', "'%s'", $sql ), $args ); }
			public function query( string $sql ) { $this->queries[] = $sql; return 0; }
		};
		define( 'WP_UNINSTALL_PLUGIN', 'opengunstore/opengunstore.php' );
		require ModuleMap::ROOT . 'uninstall.php';

		$sql = implode( "\n", $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( 'ffl\\_core\\_', $sql, 'its own rows still go' );
		$this->assertStringNotContainsString( 'osa\\_ga4', $sql );
		$this->assertStringNotContainsString( 'osa\\_na', $sql );
		$this->assertNotContains( 'osa_review_send', $GLOBALS['__ffl_uninstall_cron'] ?? array() );
	}

	/**
	 * Deleting one copy while the other directory (ffl-core/ or opengunstore/)
	 * is still installed: the data is that copy's too, nothing is removed.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_uninstall_keeps_everything_while_the_other_copy_is_installed(): void {
		$plugins = sys_get_temp_dir() . '/ffl-uninstall-' . getmypid();
		@mkdir( $plugins . '/ffl-core', 0777, true );
		touch( $plugins . '/ffl-core/ffl-core.php' );
		define( 'WP_PLUGIN_DIR', $plugins );
		$GLOBALS['wpdb'] = new class() {
			/** @var array<int,string> */
			public array $queries = array();
			public function query( string $sql ) { $this->queries[] = $sql; return 0; }
		};
		define( 'WP_UNINSTALL_PLUGIN', 'opengunstore/opengunstore.php' );
		require ModuleMap::ROOT . 'uninstall.php';
		unlink( $plugins . '/ffl-core/ffl-core.php' );
		rmdir( $plugins . '/ffl-core' );
		rmdir( $plugins );

		// Had it gone on, the first query (no esc_like() on this $wpdb) or the cron
		// calls (not defined in this process) would have been an error.
		$this->assertSame( array(), $GLOBALS['wpdb']->queries );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_uninstall_reaches_every_option_transient_and_table(): void {
		$names = self::names();
		// The scan itself must be finding things, or an empty list would pass.
		$this->assertContains( 'ffl_core_api_hmac_secret', $names['options'] );
		$this->assertContains( 'osa_shipstation_api', $names['options'] );
		$this->assertContains( 'ffl_seo_settings', $names['options'] );
		$this->assertContains( 'fcpf_axes', $names['options'] );
		$this->assertContains( 'ffl_condition_seed_attempt', $names['transients'] );
		$this->assertContains( 'ffl_seo_shadow_audit', $names['transients'] );
		$this->assertContains( 'ffl_core_map_inquiries', $names['tables'] );
		$this->assertContains( 'ffl_seo_404_log', $names['tables'] );

		if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
			function wp_clear_scheduled_hook( $hook ) { $GLOBALS['__ffl_uninstall_cron'][] = $hook; return 0; }
		}
		if ( ! function_exists( 'wp_cache_flush' ) ) {
			function wp_cache_flush() { return true; }
		}
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			function as_unschedule_all_actions( $hook, $args = array(), $group = '' ) { $GLOBALS['__ffl_uninstall_groups'][] = $group; }
		}

		$GLOBALS['wpdb'] = new class() {
			public string $options = 'wp_options';
			public string $prefix  = 'wp_';
			/** @var array<int,string> */
			public array $queries = array();
			public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
			public function prepare( string $sql, ...$args ): string { return vsprintf( str_replace( '%s', "'%s'", $sql ), $args ); }
			public function query( string $sql ) { $this->queries[] = $sql; return 0; }
		};
		foreach ( $names['options'] as $name ) {
			$GLOBALS['__ffl_test_options'][ $name ] = 'x';
		}
		define( 'WP_UNINSTALL_PLUGIN', 'opengunstore/opengunstore.php' );
		require ModuleMap::ROOT . 'uninstall.php';

		$like    = array();
		$dropped = array();
		foreach ( $GLOBALS['wpdb']->queries as $sql ) {
			if ( preg_match( "/^DELETE FROM wp_options WHERE option_name LIKE '(.+)%'$/", $sql, $m ) ) {
				$like[] = stripslashes( $m[1] );
			} elseif ( preg_match( '/^DROP TABLE IF EXISTS wp_(\w+)$/', $sql, $m ) ) {
				$dropped[] = $m[1];
			}
		}
		$reached = static function ( string $row ) use ( $like ): bool {
			foreach ( $like as $prefix ) {
				if ( str_starts_with( $row, $prefix ) ) {
					return true;
				}
			}
			return false;
		};

		$left = array();
		foreach ( $names['options'] as $name ) {
			if ( ! $reached( $name ) && isset( $GLOBALS['__ffl_test_options'][ $name ] ) ) {
				$left[] = "option {$name}";
			}
		}
		foreach ( $names['transients'] as $name ) {
			if ( ! $reached( '_transient_' . $name ) || ! $reached( '_transient_timeout_' . $name ) ) {
				$left[] = "transient {$name}";
			}
		}
		foreach ( array_diff( $names['tables'], $dropped ) as $name ) {
			$left[] = "table {$name}";
		}
		$this->assertSame( array(), $left, 'uninstall.php leaves these behind; add them to it.' );

		$this->assertContains( 'ffl_core_sell_cleanup', $GLOBALS['__ffl_uninstall_cron'] ?? array() );
		$this->assertContains( 'ffl-core-pos', $GLOBALS['__ffl_uninstall_groups'] ?? array() );
		// Order and product meta, and the documents folder, are never touched.
		foreach ( $GLOBALS['wpdb']->queries as $sql ) {
			$this->assertDoesNotMatchRegularExpression( '/postmeta|wc_orders|itemmeta|termmeta/', $sql );
		}
		$this->assertDoesNotMatchRegularExpression( '/\b(unlink|rmdir|wp_delete_file)\b/', (string) file_get_contents( ModuleMap::ROOT . 'uninstall.php' ) );
	}
}
