<?php
/**
 * The store's own words in the marketing emails and signup forms: how it
 * describes what it sells. Each field has a neutral default; a store that
 * writes its own replaces it. Plain text, typographic characters as they are
 * (not entities, so the settings screen reads as the email does); bold, italics
 * and line breaks are kept, nothing else. Some fields take placeholders, filled
 * in where the text is used: {store} the store's name, {name} ", Firstname"
 * when known, {item} what the customer bought, {tagline} " to <tagline>" when
 * one is set.
 *
 * Core, not a module, for the same reasons as Brand: the modules read it and it
 * holds no hooks.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Growth;

defined( 'ABSPATH' ) || exit;

final class Copy {

	public const OPTION = 'ffl_core_growth_copy';

	/** Field => its default. Order is the settings screen's. */
	public const DEFAULTS = array(
		'signup_head'   => 'New arrivals, first.',
		'signup_text'   => 'Get new arrivals in your inbox before they’re gone.',
		'footer_head'   => 'New arrivals — before they’re gone.',
		'oos_label'     => 'Sold out',
		'oos_text'      => 'This one is gone. Leave your email and we’ll alert you the moment something similar lands.',
		'welcome_intro' => 'We’re glad to have you.',
		'welcome_more'  => 'As a subscriber, you’ll see new arrivals in your inbox <em>before they’re gone</em>.',
		'shop_button'   => 'Shop now',
		'questions'     => 'Questions? Just reply — a real person answers — or email',
		'reminder_text' => '',
		'bis_text'      => 'Stock is limited — when it’s gone, it may not come back.',
		'na_head'       => 'Just in.',
		'na_intro'      => 'Thanks for being with us{name} — here’s what just landed.',
		'review_thanks' => 'Now that {item} is in your hands, we hope you’re happy with it.',
		'review_text'   => 'If the service held up{tagline}, a quick Google review helps the next customer buy with confidence.',
	);

	private const TAGS = array(
		'strong' => array(),
		'em'     => array(),
		'br'     => array(),
	);

	/**
	 * One field as HTML, safe to print: the store's text, else the default, with
	 * the placeholders replaced.
	 *
	 * @param array<string,string> $vars Placeholder => HTML, already escaped.
	 */
	public static function html( string $key, array $vars = array() ): string {
		return strtr( wp_kses( self::raw( $key ), self::TAGS ), $vars );
	}

	/** One field as the store wrote it, else the default; for the settings screen. */
	public static function raw( string $key ): string {
		$stored = get_option( self::OPTION, array() );
		$value  = is_array( $stored ) && is_string( $stored[ $key ] ?? null ) ? trim( $stored[ $key ] ) : '';
		return '' !== $value ? $value : ( self::DEFAULTS[ $key ] ?? '' );
	}

	/**
	 * The option after a settings save: known fields only, markup cut to what
	 * html() keeps. A field left at its default is stored empty, so it follows
	 * the default if that ever changes.
	 *
	 * @param mixed $input What the form posted.
	 * @return array<string,string>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = array();
		foreach ( self::DEFAULTS as $key => $default ) {
			$value       = isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? trim( wp_kses( str_replace( array( "\r\n", "\r", "\n" ), ' ', (string) $input[ $key ] ), self::TAGS ) ) : '';
			$out[ $key ] = $default === $value ? '' : $value;
		}
		return $out;
	}
}
