<?php
/**
 * Which module each plugin file belongs to. Shared by ModulesOffTest and
 * ModuleBoundaryTest; everything not listed here is core.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

namespace FflCore\Tests;

final class ModuleMap {

	public const ROOT = __DIR__ . '/../opengunstore/';

	/** Module id => path prefixes, relative to the plugin root. */
	public const PATHS = array(
		'hardening'  => array( 'includes/class-site-hardening.php' ),
		'seo'        => array( 'includes/seo/' ),
		'filter'     => array( 'includes/filter/', 'admin/class-filter-settings-page.php' ),
		'sell'       => array( 'includes/class-sell-submission.php', 'public/class-sell-ajax.php', 'public/class-sell-form.php' ),
		'tracking'   => array( 'includes/class-order-tracking.php', 'includes/class-shipment-email.php', 'includes/blocks/order-tracking/' ),
		'emails'     => array( 'includes/class-email-styles.php' ),
		'dropship'   => array(
			'includes/dropship/',
			'admin/class-dropship-console.php',
			'admin/class-console-ajax.php',
			'admin/class-dropship-menu.php',
			'admin/class-center-ajax.php',
			'admin/class-pos-sync-metabox.php',
		),
		'map'        => array(
			'includes/catalog/class-map-price.php',
			'includes/catalog/class-map-rules.php',
			'includes/catalog/class-map-inquiry-log.php',
			'includes/catalog/class-map-catalog-api.php',
			'includes/catalog/class-map-price-query.php',
			'admin/class-map-admin-page.php',
		),
		'ga4'           => array( 'includes/growth/analytics.php' ),
		'heard_from'    => array( 'includes/growth/heardfrom.php' ),
		'reviews'       => array( 'includes/growth/reviews.php' ),
		'capture'       => array( 'includes/growth/capture.php', 'includes/growth/signupcoupon.php', 'includes/growth/signupcoupon-cli.php' ),
		'back_in_stock' => array( 'includes/growth/backinstock.php' ),
		'new_arrivals'  => array( 'includes/growth/newarrivals.php', 'includes/growth/newarrivals-cli.php', 'includes/growth/modelalerts.php' ),
		'crm_buyers'    => array( 'includes/growth/buyers.php', 'includes/growth/pos-customers.php' ),
		'cart_sync'     => array( 'includes/growth/crm-sync.php' ),
		'email_opens'   => array( 'includes/growth/emailopens.php' ),
	);

	/** The module that owns a plugin-relative path, or 'core'. */
	public static function of( string $path ): string {
		foreach ( self::PATHS as $module => $prefixes ) {
			foreach ( $prefixes as $prefix ) {
				if ( str_starts_with( $path, $prefix ) ) {
					return $module;
				}
			}
		}
		return 'core';
	}

	/**
	 * The module each plugin class is declared in, by lower-case class name.
	 * Read from the source, so nothing has to be loaded to ask.
	 *
	 * @return array<string,string>
	 */
	public static function classes(): array {
		static $classes = null;
		if ( null === $classes ) {
			$classes = array();
			foreach ( self::files() as $file ) {
				$source    = (string) file_get_contents( self::ROOT . $file );
				$namespace = preg_match( '/^namespace\s+([\w\\\\]+)\s*;/m', $source, $m ) ? $m[1] . '\\' : '';
				preg_match_all( '/^(?:final\s+|abstract\s+)*(?:class|interface|trait)\s+(\w+)/m', $source, $found );
				foreach ( $found[1] as $name ) {
					$classes[ strtolower( $namespace . $name ) ] = self::of( $file );
				}
			}
		}
		return $classes;
	}

	/** Every plugin PHP file, as plugin-relative paths. @return array<int,string> */
	public static function files(): array {
		$root  = realpath( self::ROOT ) . '/';
		$files = array();
		$tree  = new \RecursiveIteratorIterator(
			new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
				static fn( \SplFileInfo $f ) => ! in_array( $f->getFilename(), array( 'node_modules', 'vendor', 'build' ), true )
			)
		);
		foreach ( $tree as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[] = substr( $file->getPathname(), strlen( $root ) );
			}
		}
		sort( $files );
		return $files;
	}
}
