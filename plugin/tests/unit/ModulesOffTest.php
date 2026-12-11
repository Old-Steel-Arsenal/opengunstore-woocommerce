<?php
/**
 * Module switches: with everything on, boot() registers exactly what it did
 * before the switches existed; with a module off, its hooks are gone and nothing
 * else moves. The one exception is KEPT_WHEN_OFF.
 *
 * Each case boots the plugin in its own PHP process (tests/boot-hooks.php), once
 * as a front-end request and once as wp-admin, with no Composer autoloader: a
 * class the plugin did not load itself is a fatal there, as it is in WordPress.
 * Under PHPUnit the autoloader would quietly load it and hide the bug.
 *
 * tests/fixtures/boot-hooks-baseline.json was recorded before the switches were
 * added (the marketing modules' rows since they were folded in, with FluentCRM
 * counted as installed). When boot() is meant to change, regenerate it from
 * plugin/ and review the diff:
 *   php -r '$o=[];foreach(["front","admin"] as $c){$o[]="\t\"$c\": [\n\t\t".implode(",\n\t\t",array_map(fn($r)=>json_encode($r,JSON_UNESCAPED_SLASHES),json_decode(shell_exec(PHP_BINARY." tests/boot-hooks.php $c"),true)))."\n\t]";} echo "{\n".implode(",\n",$o)."\n}\n";' > tests/fixtures/boot-hooks-baseline.json
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

namespace FflCore\Tests\Unit;

use FflCore\Plugin;
use FflCore\Tests\ModuleMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModulesOffTest extends TestCase {

	/**
	 * What a module still registers while it is off, by callback. Only cleanup of
	 * data it already collected belongs here.
	 */
	private const KEPT_WHEN_OFF = array(
		'FflCore\\SellAjax::run_cleanup',
		'FflCore\\SellAjax::maybe_schedule_cleanup',
	);

	private const RUNNER   = __DIR__ . '/../boot-hooks.php';
	private const BASELINE = __DIR__ . '/../fixtures/boot-hooks-baseline.json';

	/**
	 * The listeners that report FluentCRM's unsubscribes to the POS belong to no
	 * module (no switch stops them), and register only while FluentCRM is there
	 * and the companion plugin is not.
	 */
	private const POS_REPORTS = 'includes/growth/pos-events.php';

	/** @return array<string,array{0:string,1:array<int,string>}> */
	public static function cases(): array {
		$cases = array();
		foreach ( array( 'front', 'admin' ) as $context ) {
			$cases[ "{$context}: all on" ] = array( $context, array() );
			foreach ( array_keys( Plugin::MODULES ) as $id ) {
				$cases[ "{$context}: {$id} off" ] = array( $context, array( $id ) );
			}
			$cases[ "{$context}: all off" ] = array( $context, array_keys( Plugin::MODULES ) );
		}
		return $cases;
	}

	/** @param array<int,string> $off */
	#[DataProvider( 'cases' )]
	public function test_boot_registers_the_baseline_minus_the_modules_that_are_off( string $context, array $off ): void {
		$rows = self::boot( $context, $off );

		$expected = array_values(
			array_filter(
				self::baseline()[ $context ],
				static fn( array $row ) => ! in_array( ModuleMap::of( $row['by'] ), $off, true ) || in_array( $row['callback'], self::KEPT_WHEN_OFF, true )
			)
		);
		$this->assertSame( self::lines( $expected ), self::lines( $rows ) );

		// No callback of a module that is off, whoever registered it.
		$classes = ModuleMap::classes();
		$this->assertSame( 'seo', $classes['fflcore\\seo\\frontend\\schema'] ?? null, 'The class index is broken.' );
		foreach ( $rows as $row ) {
			if ( in_array( $row['callback'], self::KEPT_WHEN_OFF, true ) ) {
				continue;
			}
			$owner = $classes[ strtolower( (string) strstr( $row['callback'], '::', true ) ) ] ?? 'core';
			$this->assertNotContains( $owner, $off, "{$row['hook']} still runs {$row['callback']}" );
		}
	}

	/**
	 * Without FluentCRM (or Cart Abandonment Recovery) the modules that need it
	 * register nothing even while switched on; everything else is the baseline.
	 * The signup forms and the new-arrivals queue need FluentCRM or a POS
	 * connection: with neither, they register nothing either.
	 */
	#[DataProvider( 'contexts' )]
	public function test_a_module_whose_plugin_is_missing_registers_nothing( string $context ): void {
		$needy = array_merge( array_keys( Plugin::NEEDS ), Plugin::NEEDS_CRM_OR_POS );
		$this->assertSame( self::lines( self::without( $context, $needy ) ), self::lines( self::boot( $context, array(), array( '--bare' ) ) ) );
		$this->assertContains( 'ga4', array_map( static fn( array $r ) => ModuleMap::of( $r['by'] ), self::without( $context, $needy ) ), 'GA4 needs nothing and still runs.' );
	}

	/**
	 * Without FluentCRM but connected to a POS, the signup forms and the
	 * new-arrivals queue register exactly what they do with FluentCRM: what they
	 * collect goes to the POS, and what they would send is held back inside.
	 */
	#[DataProvider( 'contexts' )]
	public function test_without_fluentcrm_a_pos_connection_runs_the_forms_and_the_queue( string $context ): void {
		$this->assertSame( self::lines( self::without( $context, array_keys( Plugin::NEEDS ) ) ), self::lines( self::boot( $context, array(), array( '--bare', '--pos' ) ) ) );
	}

	/**
	 * The baseline without these modules' hooks, as a boot without FluentCRM
	 * registers it: the POS customers route stays up while its module is blocked
	 * (it answers 503), registered right after the marketing steps.
	 *
	 * @param array<int,string> $blocked
	 * @return array<int,array<string,mixed>>
	 */
	private static function without( string $context, array $blocked ): array {
		$expected = array_values(
			array_filter( self::baseline()[ $context ], static fn( array $row ) => ! in_array( ModuleMap::of( $row['by'] ), $blocked, true ) && self::POS_REPORTS !== $row['by'] )
		);
		$first    = (int) array_search( 'rest_api_init', array_column( $expected, 'hook' ), true );
		array_splice( $expected, $first, 0, array( array( 'hook' => 'rest_api_init', 'kind' => 'action', 'priority' => 10, 'args' => 1, 'callback' => 'osa_poscust_register_route', 'by' => 'includes/class-ffl-core-plugin.php' ) ) );
		return $expected;
	}

	/**
	 * A module whose store values are empty (sender, review link, coupon amount,
	 * GA4 id) registers nothing either, rather than run and quietly do less.
	 */
	#[DataProvider( 'contexts' )]
	public function test_a_module_whose_store_values_are_empty_registers_nothing( string $context ): void {
		$unset    = array( 'ga4', 'reviews', 'capture', 'back_in_stock', 'new_arrivals' );
		$expected = array_values(
			array_filter( self::baseline()[ $context ], static fn( array $row ) => ! in_array( ModuleMap::of( $row['by'] ), $unset, true ) )
		);
		$actual = self::lines( self::boot( $context, array(), array( '--no-values' ) ) );
		// One exception: GA4's own settings page stays, since that is where its
		// measurement ID is entered (Plugin::boot_ga4_settings_page()).
		if ( 'admin' === $context ) {
			$page = array(
				'admin_menu action 11/1 osa_ga4_admin_menu by includes/class-ffl-core-plugin.php',
				'admin_init action 10/1 osa_ga4_register_settings by includes/class-ffl-core-plugin.php',
				'option_page_capability_osa_ga4_group filter 10/1 osa_ga4_option_page_capability by includes/class-ffl-core-plugin.php',
			);
			foreach ( $page as $line ) {
				$this->assertContains( $line, $actual );
			}
			$actual = array_values( array_diff( $actual, $page ) );
			sort( $actual );
			$expected = self::lines( $expected );
			sort( $expected );
			$this->assertSame( $expected, $actual );
			return;
		}
		$this->assertSame( self::lines( $expected ), $actual );
	}

	/**
	 * While the companion plugin is active none of the marketing files is even
	 * loaded: its copy runs, under the same function names (one is declared by
	 * the runner, so loading ours would be a fatal) and on the same hooks.
	 */
	#[DataProvider( 'contexts' )]
	public function test_nothing_of_the_marketing_modules_loads_while_the_companion_is_active( string $context ): void {
		$expected = array_values(
			array_filter( self::baseline()[ $context ], static fn( array $row ) => ! in_array( ModuleMap::of( $row['by'] ), Plugin::GROWTH, true ) && self::POS_REPORTS !== $row['by'] )
		);
		$this->assertSame( self::lines( $expected ), self::lines( self::boot( $context, array(), array( '--companion' ) ) ) );
	}

	/**
	 * WooCommerce deactivated after the plugin was activated: boot() loads none
	 * of its files (one of them implements a WooCommerce interface, a fatal
	 * without it) and registers only the notice that says why.
	 */
	#[DataProvider( 'contexts' )]
	public function test_without_woocommerce_nothing_boots_and_a_notice_says_why( string $context ): void {
		$this->assertSame(
			array( 'admin_notices action 10/1 FflCore\\Plugin::notice_woocommerce_missing by includes/class-ffl-core-plugin.php' ),
			self::lines( self::boot( $context, array(), array( '--no-wc' ) ) )
		);
	}

	/** @return array<string,array{0:string}> */
	public static function contexts(): array {
		return array( 'front' => array( 'front' ), 'admin' => array( 'admin' ) );
	}

	public function test_every_module_with_files_owns_hooks_in_the_baseline(): void {
		// Otherwise "its hooks are gone" above would pass for a module the map misses.
		$owners = array();
		foreach ( self::baseline() as $rows ) {
			foreach ( $rows as $row ) {
				$owners[ ModuleMap::of( $row['by'] ) ] = true;
			}
		}
		foreach ( ModuleMap::PATHS as $id => $paths ) {
			if ( $paths ) {
				$this->assertArrayHasKey( $id, $owners, "No baseline hook is registered from the {$id} module's files." );
			}
		}
	}

	public function test_a_module_is_on_unless_the_option_says_zero(): void {
		unset( $GLOBALS['__ffl_test_options'][ Plugin::OPTION ] );
		$this->assertTrue( Plugin::on( 'seo' ), 'no option' );

		$GLOBALS['__ffl_test_options'][ Plugin::OPTION ] = array( 'seo' => 0, 'map' => '0', 'sell' => 1 );
		$this->assertFalse( Plugin::on( 'seo' ) );
		$this->assertFalse( Plugin::on( 'map' ) );
		$this->assertTrue( Plugin::on( 'sell' ) );
		$this->assertTrue( Plugin::on( 'filter' ), 'a missing id' );
		$this->assertTrue( Plugin::on( '' ), 'core' );

		unset( $GLOBALS['__ffl_test_options'][ Plugin::OPTION ] );
	}

	public function test_sanitize_keeps_what_the_form_did_not_post(): void {
		$this->assertSame(
			array( 'seo' => 0, 'filter' => 1, 'map' => 0 ),
			Plugin::sanitize_modules(
				array( 'seo' => '0', 'filter' => '1', 'not_a_module' => '0' ),
				array( 'map' => 0, 'seo' => 1, 'gone' => 0 )
			)
		);
		$this->assertSame( array( 'sell' => 0 ), Plugin::sanitize_modules( null, array( 'sell' => '0' ) ) );
		$this->assertSame( array(), Plugin::sanitize_modules( 'junk', array() ) );
	}

	/**
	 * Boot in a fresh process and return what it registered.
	 *
	 * @param array<int,string> $off
	 * @param array<int,string> $flags boot-hooks.php flags: --bare, --companion, --no-wc, --pos.
	 * @return array<int,array<string,mixed>>
	 */
	private static function boot( string $context, array $off, array $flags = array() ): array {
		$command = array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', self::RUNNER, $context );
		if ( $off ) {
			$command[] = (string) json_encode( array_fill_keys( $off, 0 ) );
		}
		$command = array_merge( $command, $flags );
		$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		self::assertIsResource( $process );
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		$exit   = proc_close( $process );

		self::assertSame( '', $stderr, 'boot() wrote to stderr' );
		self::assertSame( 0, $exit, "boot() exited {$exit}: {$stdout}" );
		$rows = json_decode( $stdout, true );
		self::assertIsArray( $rows, "boot() printed something that is not the hook list: {$stdout}" );
		return $rows;
	}

	/** @return array{front:array<int,array<string,mixed>>,admin:array<int,array<string,mixed>>} */
	private static function baseline(): array {
		return json_decode( (string) file_get_contents( self::BASELINE ), true, 16, JSON_THROW_ON_ERROR );
	}

	/**
	 * One line per registration, so a failure prints a readable diff. Which hook
	 * was first registered on is not compared: it moves when a module goes away.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,string>
	 */
	private static function lines( array $rows ): array {
		// By hook; the order inside a hook is the order callbacks run in, and is kept.
		usort( $rows, static fn( array $a, array $b ) => strcmp( $a['hook'], $b['hook'] ) );
		return array_map(
			static fn( array $r ) => "{$r['hook']} {$r['kind']} {$r['priority']}/{$r['args']} {$r['callback']} by {$r['by']}",
			$rows
		);
	}
}
