<?php
/**
 * Firearm serial-number helpers shared by the order screen, AJAX save, pre-fill,
 * and customer-facing display. Pure (no WC calls) so it is unit-testable.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class Serials {

	/**
	 * Public WooCommerce order-item meta key carrying the firearm serial(s).
	 * Non-underscore = exposed in the REST API, readable by other plugins, and
	 * rendered to customers. (Was the protected `_ffl_core_serials`.)
	 */
	public const META_KEY = 'firearm_serials';

	/**
	 * Parse the serial out of a per-gun SKU (`item_code::serial`); null if the SKU
	 * carries no serial.
	 */
	public static function serial_from_sku( string $sku ): ?string {
		$sku = trim( $sku );
		$pos = strpos( $sku, '::' );
		if ( false === $pos ) {
			return null;
		}
		$serial = trim( substr( $sku, $pos + 2 ) );
		return '' !== $serial ? $serial : null;
	}

	/**
	 * The item half of a SKU (`item_code::serial` → `item_code`; plain SKU →
	 * itself). Mirrors the POS's `_map_sku_to_pos` so every surface splits at
	 * the FIRST `::` with the same trim rules — keep the two in lockstep.
	 */
	public static function item_code_from_sku( string $sku ): string {
		$sku = trim( $sku );
		$pos = strpos( $sku, '::' );
		return false === $pos ? $sku : trim( substr( $sku, 0, $pos ) );
	}

	/**
	 * Normalize a stored/posted serials value to a clean list of non-empty serial
	 * strings (≤ 50 chars). Accepts an array, a JSON-encoded array string, or a
	 * bare scalar.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	public static function normalize( $value ): array {
		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			$value   = is_array( $decoded ) ? $decoded : array( $value );
		}
		if ( ! is_array( $value ) ) {
			$value = array( $value );
		}
		$out = array();
		foreach ( $value as $sn ) {
			if ( is_string( $sn ) || is_numeric( $sn ) ) {
				$sn = trim( (string) $sn );
				if ( '' !== $sn && strlen( $sn ) <= 50 ) {
					$out[] = $sn;
				}
			}
		}
		return $out;
	}

	/**
	 * Per-unit slots as stored: index N is unit #N's serial. Blank slots stay in
	 * place (dropping one would shift serials onto the wrong unit); only trailing
	 * blanks go. A value that is not a string, or is over 50 chars, is blank.
	 *
	 * @param array<int|string,mixed> $slots
	 * @return string[]
	 */
	public static function slots( array $slots ): array {
		$clean = array();
		foreach ( array_values( $slots ) as $sn ) {
			$sn      = ( is_string( $sn ) || is_numeric( $sn ) ) ? trim( sanitize_text_field( (string) $sn ) ) : '';
			$clean[] = strlen( $sn ) <= 50 ? $sn : '';
		}
		while ( ! empty( $clean ) && '' === end( $clean ) ) {
			array_pop( $clean );
		}
		return $clean;
	}

	/**
	 * $stored with unit #$index set to $serial ('' clears it), padded with
	 * blanks up to the index.
	 *
	 * @param mixed $stored the item's current meta value
	 * @return string[]
	 */
	public static function with_slot( $stored, int $index, string $serial ): array {
		$slots = is_array( $stored ) ? array_values( $stored ) : array();
		for ( $i = count( $slots ); $i < $index; $i++ ) {
			$slots[ $i ] = '';
		}
		$slots[ $index ] = $serial;
		return self::slots( $slots );
	}

	/** Human display: ", "-joined non-empty serials ('' when none). */
	public static function format_display( array $serials ): string {
		return implode( ', ', self::normalize( $serials ) );
	}
}
