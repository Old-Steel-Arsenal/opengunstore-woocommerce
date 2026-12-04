<?php
/**
 * MAP Pricing → Rules: the brand → MAP mode table, edited here, kept in the POS.
 *
 * The POS (Drop-ship extension → Pricing Settings → brand_map_modes) is the only copy: it
 * prices the website from it ("MAP is minimum price" lifts to MAP) and pushes each product's
 * `_osa_map_mode`. This page reads the table, shows it as one panel per mode the
 * way woo-map-price-control does, and writes the whole table back.
 *
 * A brand with no row is "MAP is minimum price": the website price never goes below MAP, so
 * nothing is hidden. The panels are the modes that differ from that.
 *
 * Pure: no WordPress, no HTTP. MapAdminPage does the I/O.
 *
 * @package FflCore\Catalog
 */

declare( strict_types=1 );

namespace FflCore\Catalog;

defined( 'ABSPATH' ) || exit;

final class MapRules {

	/** Panel key → the POS mode string it writes. Order = panel order. */
	public const PANELS = array(
		'email'  => MapPrice::MODE_EMAIL,
		'call'   => MapPrice::MODE_CALL,
		'cart'   => MapPrice::MODE_CART,
		'always' => MapPrice::MODE_ALWAYS,
		'ignore' => MapPrice::MODE_IGNORE,
	);

	/**
	 * A brand folded for MATCHING, exactly as the POS folds it
	 * (osa_dropship pricing.brand_key): case, punctuation, repeated spaces and
	 * '&' vs 'and' are ignored; spelling is not — 'S&W' is not 'Smith & Wesson'.
	 */
	public static function brand_key( string $brand ): string {
		$s = strtolower( trim( $brand ) );
		$s = str_replace( '&', ' and ', $s );
		$s = (string) preg_replace( '/[^a-z0-9]+/', ' ', $s );
		return trim( (string) preg_replace( '/\s+/', ' ', $s ) );
	}

	/**
	 * The page's view of the table: every brand a box can be ticked for, and
	 * which panel each one sits in.
	 *
	 * Brands = the names handed in (the website's brand terms, then the
	 * distributors' catalog brands — the spelling a drop-ship listing is matched
	 * by) plus any brand the POS table names that neither has, so writing the
	 * table back can never drop a row the page did not show. One entry per
	 * folded brand; the first spelling wins. MAP-is-minimum-price rows (and blank brands) are
	 * no rule at all.
	 *
	 * @param array<int,mixed>  $pos_rows [{brand, map_mode}] from pricing_settings_get.
	 * @param array<int,string> $names    Brand names to offer.
	 * @return array{brands:array<int,array{key:string,name:string}>,assigned:array<string,string>}
	 *         assigned: brand key → panel key.
	 */
	public static function view( array $pos_rows, array $names ): array {
		$brands = array();
		foreach ( $names as $name ) {
			$key = self::brand_key( (string) $name );
			if ( '' !== $key && ! isset( $brands[ $key ] ) ) {
				$brands[ $key ] = array( 'key' => $key, 'name' => trim( (string) $name ) );
			}
		}

		$assigned = array();
		$panel_of = array_flip( self::PANELS );
		foreach ( $pos_rows as $row ) {
			$row   = (array) $row;
			$name  = trim( (string) ( $row['brand'] ?? '' ) );
			$key   = self::brand_key( $name );
			$panel = $panel_of[ (string) ( $row['map_mode'] ?? '' ) ] ?? null;
			if ( '' === $key || null === $panel ) {
				continue;   // "MAP is minimum price", or a mode this page does not know: no rule.
			}
			if ( ! isset( $brands[ $key ] ) ) {
				$brands[ $key ] = array( 'key' => $key, 'name' => $name );
			}
			$assigned[ $key ] = $panel;
		}

		uasort( $brands, static fn( array $a, array $b ): int => strcasecmp( $a['name'], $b['name'] ) );
		return array( 'brands' => array_values( $brands ), 'assigned' => $assigned );
	}

	/**
	 * The brand_map_modes rows for what the form ticked, or the reason it is refused.
	 *
	 * @param array<string,mixed> $ticked panel key → list of brand names.
	 * @return array{rows:array<int,array{brand:string,map_mode:string}>,error:string}
	 *         error 'duplicate' when one brand sits in two panels.
	 */
	public static function rows_from_form( array $ticked ): array {
		$rows = array();
		$seen = array();
		foreach ( self::PANELS as $panel => $mode ) {
			foreach ( (array) ( $ticked[ $panel ] ?? array() ) as $name ) {
				$name = trim( (string) $name );
				$key  = self::brand_key( $name );
				if ( '' === $key ) {
					continue;
				}
				if ( isset( $seen[ $key ] ) ) {
					if ( $seen[ $key ] === $panel ) {
						continue;   // the same box sent twice.
					}
					return array( 'rows' => array(), 'error' => 'duplicate' );
				}
				$seen[ $key ] = $panel;
				$rows[]       = array( 'brand' => $name, 'map_mode' => $mode );
			}
		}
		return array( 'rows' => $rows, 'error' => '' );
	}

	/**
	 * A fingerprint of what a table MEANS (folded brand → mode, MAP-is-minimum-price rows
	 * dropped), so the save can tell whether the POS table moved since the page
	 * was drawn, and whether the form changed anything at all.
	 *
	 * @param array<int,mixed> $rows
	 */
	public static function fingerprint( array $rows ): string {
		$map = array();
		foreach ( $rows as $row ) {
			$row  = (array) $row;
			$key  = self::brand_key( (string) ( $row['brand'] ?? '' ) );
			$mode = (string) ( $row['map_mode'] ?? '' );
			if ( '' !== $key && in_array( $mode, self::PANELS, true ) ) {
				$map[ $key ] = $mode;
			}
		}
		ksort( $map );
		return md5( (string) json_encode( $map ) );
	}
}
