<?php
/**
 * Who the store is: the one place the plugin reads its name, phone and
 * contact email from.
 *
 * The values live where they always have, in the SEO settings option under
 * `profile`, and are edited on the OpenGunstore settings screen. This class reads
 * the option directly so it works with the SEO module switched off.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class StoreIdentity {

	/** The option the profile is stored in (the SEO module's settings). */
	public const OPTION = 'ffl_seo_settings';

	/** The profile fields edited under OpenGunstore → Store. */
	public const FIELDS = array( 'name', 'legal_name', 'phone', 'email' );

	/** One stored profile field, trimmed; '' when unset. */
	public static function field( string $key ): string {
		$settings = get_option( self::OPTION, array() );
		$value    = is_array( $settings ) ? ( $settings['profile'][ $key ] ?? '' ) : '';
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/** The store's name, else the site title (as stored: entities not decoded). */
	public static function name(): string {
		$name = self::field( 'name' );
		return '' !== $name ? $name : trim( (string) get_bloginfo( 'name' ) );
	}

	/** The store's initialism or trading name ("alternate name"), or ''. */
	public static function short_name(): string {
		return self::field( 'alternate_name' );
	}

	/** The store's phone as entered, or ''. */
	public static function phone(): string {
		return self::field( 'phone' );
	}

	/**
	 * The address customers write to, or ''. No fallback: the caller publishes
	 * it, and the WooCommerce sender address is often a no-reply mailbox.
	 */
	public static function email(): string {
		return self::field( 'email' );
	}

	/**
	 * Pure. The settings option after the Store fields are saved: the posted
	 * fields replace the stored ones, everything else is kept.
	 *
	 * @param mixed $posted  What the form sent for the profile.
	 * @param mixed $current The stored option.
	 * @return array<string,mixed>
	 */
	public static function merge( $posted, $current ): array {
		$current = is_array( $current ) ? $current : array();
		$profile = isset( $current['profile'] ) && is_array( $current['profile'] ) ? $current['profile'] : array();
		foreach ( self::FIELDS as $key ) {
			if ( is_array( $posted ) && isset( $posted[ $key ] ) && is_scalar( $posted[ $key ] ) ) {
				$profile[ $key ] = sanitize_text_field( (string) $posted[ $key ] );
			}
		}
		$current['profile'] = $profile;
		return $current;
	}
}
