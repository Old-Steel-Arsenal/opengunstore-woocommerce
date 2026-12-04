<?php
/**
 * Who the marketing emails come from: the sender and reply addresses, the logo,
 * the postal address in the footer, the review link and the tagline. The name
 * is the store's (StoreIdentity); the rest are settings on the OpenGunstore screen.
 *
 * Core, not a module: every email-sending module reads it, and it holds no
 * hooks. Namespaced, so it never collides with the companion plugin's functions.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Growth;

use FflCore\StoreIdentity;

defined( 'ABSPATH' ) || exit;

final class Brand {

	public const OPTION = 'ffl_core_growth_brand';

	/** Field => what kind of value it holds. */
	public const FIELDS = array(
		'from'       => 'email',
		'reply_to'   => 'email',
		'logo'       => 'url',
		'address'    => 'text',
		'review_url' => 'url',
		'tagline'    => 'text',
	);

	/** One stored field, trimmed; '' when unset. */
	public static function field( string $key ): string {
		$stored = get_option( self::OPTION, array() );
		$value  = is_array( $stored ) ? ( $stored[ $key ] ?? '' ) : '';
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/** The store's name as plain text. */
	public static function name(): string {
		return wp_specialchars_decode( StoreIdentity::name(), ENT_QUOTES );
	}

	/** The shop's web address without the scheme, for "you signed up at …". */
	public static function host(): string {
		return (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
	}

	/** Where replies go and the address the emails print: the setting, else the store's public email. */
	public static function reply_to(): string {
		$value = self::field( 'reply_to' );
		return '' !== $value ? $value : StoreIdentity::email();
	}

	/**
	 * wp_mail() headers for an HTML email from the store. No From address set =
	 * no From header, so the site's mailer default applies.
	 *
	 * @return array<int,string>
	 */
	public static function headers(): array {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( '' !== self::field( 'from' ) ) {
			$headers[] = 'From: ' . self::name() . ' <' . self::field( 'from' ) . '>';
		}
		if ( '' !== self::reply_to() ) {
			// wp_mail() splits Reply-To on commas, quotes or not: "X, LLC <a@b>"
			// would become two broken addresses. Such a name goes, the address stays.
			$headers[] = 'Reply-To: ' . ( str_contains( self::name(), ',' ) ? self::reply_to() : self::name() . ' <' . self::reply_to() . '>' );
		}
		return $headers;
	}

	/** The logo in the email header, or the store's name where there is no logo. Escaped. */
	public static function logo_html(): string {
		$logo = self::field( 'logo' );
		if ( '' === $logo ) {
			return '<p style="margin:0; font-family:Helvetica,Arial,sans-serif; font-size:20px; font-weight:bold; letter-spacing:.04em; text-transform:uppercase; color:#ffffff;">' . esc_html( self::name() ) . '</p>';
		}
		return '<img src="' . esc_url( $logo ) . '" width="150" alt="' . esc_attr( self::name() ) . '" style="display:block; width:150px; max-width:60%; height:auto; margin:0 auto;">';
	}

	/**
	 * The option after a settings save: known fields only, each sanitised by kind.
	 *
	 * @param mixed $input What the form posted.
	 * @return array<string,string>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = array();
		foreach ( self::FIELDS as $key => $kind ) {
			$value = isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : '';
			if ( 'email' === $kind ) {
				$value = (string) sanitize_email( $value );
			} elseif ( 'url' === $kind ) {
				$value = (string) esc_url_raw( $value );
			} else {
				$value = sanitize_text_field( $value );
			}
			$out[ $key ] = $value;
		}
		return $out;
	}
}
