<?php
/**
 * The shop without FluentCRM (tests/no-fluentcrm.php), one PHPUnit case per
 * check. The runner goes in its own process: FluentCRM's absence, and its
 * arrival halfway through, cannot be staged in the shared one.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

namespace FflCore\Tests\Unit\Growth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NoFluentCrmTest extends TestCase {

	private const RUNNER = __DIR__ . '/../../no-fluentcrm.php';

	/** @var array{exit:int,stderr:string,stdout:string,checks:array<int,array<string,mixed>>}|null */
	private static ?array $run = null;

	/** @return array{exit:int,stderr:string,stdout:string,checks:array<int,array<string,mixed>>} */
	private static function results(): array {
		if ( null === self::$run ) {
			$process   = proc_open(
				array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', self::RUNNER ),
				array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
				$pipes
			);
			$stdout    = is_resource( $process ) ? (string) stream_get_contents( $pipes[1] ) : '';
			$stderr    = is_resource( $process ) ? (string) stream_get_contents( $pipes[2] ) : 'could not start';
			$exit      = is_resource( $process ) ? proc_close( $process ) : -1;
			$checks    = json_decode( trim( $stdout ), true );
			self::$run = array(
				'exit'   => $exit,
				'stderr' => $stderr,
				'stdout' => $stdout,
				'checks' => is_array( $checks ) ? $checks : array(),
			);
		}
		return self::$run;
	}

	public function test_the_runner_ran_cleanly_and_ran_them_all(): void {
		$run = self::results();
		$this->assertSame( '', $run['stderr'], 'no-fluentcrm.php wrote to stderr' );
		$this->assertSame( 0, $run['exit'], "no-fluentcrm.php exited {$run['exit']}: {$run['stdout']}" );
		// The count it was written with; fewer means a section stopped running.
		$this->assertGreaterThanOrEqual( 72, count( $run['checks'] ) );
	}

	/** @return array<string,array{0:array<string,mixed>}> */
	public static function checks(): array {
		$cases = array();
		foreach ( self::results()['checks'] as $i => $check ) {
			$cases[ sprintf( '%03d %s', $i + 1, $check['label'] ) ] = array( $check );
		}
		return $cases ?: array( 'no checks ran' => array( array( 'label' => 'none', 'ok' => false, 'got' => '', 'want' => '' ) ) );
	}

	/** @param array<string,mixed> $check */
	#[DataProvider( 'checks' )]
	public function test_check( array $check ): void {
		$this->assertTrue( $check['ok'], "{$check['label']}\n got:  {$check['got']}\n want: {$check['want']}" );
	}
}
