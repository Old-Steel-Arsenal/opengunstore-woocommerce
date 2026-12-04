<?php
/**
 * `wp osa-growth doctor`: every marketing module that is switched on but
 * cannot run, and why. Exits 1 when there is one, so a deploy script can stop
 * before it deactivates the companion plugin.
 *
 * Core, so it answers while the companion plugin is still active; it then
 * reports what would block each module once that plugin is gone.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Growth;

use FflCore\Plugin;

defined( 'ABSPATH' ) || exit;

final class Doctor {

	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'osa-growth doctor', array( self::class, 'run' ) );
		}
	}

	/**
	 * Pure. Module id => what it is missing, for the modules switched on.
	 *
	 * @return array<string,array<int,string>>
	 */
	public static function problems(): array {
		$out = array();
		foreach ( Plugin::GROWTH as $id ) {
			$missing = Plugin::missing( $id );
			if ( Plugin::on( $id ) && $missing ) {
				$out[ $id ] = $missing;
			}
		}
		return $out;
	}

	/**
	 * Lists every switched-on marketing module that cannot run, and why.
	 */
	public static function run(): void {
		$problems = self::problems();
		foreach ( $problems as $id => $missing ) {
			\WP_CLI::line( $id . ': needs ' . implode( ', ', $missing ) );
		}
		if ( $problems ) {
			\WP_CLI::halt( 1 );
		}
		\WP_CLI::success( 'Every switched-on marketing module can run.' );
	}
}
