<?php
/**
 * Pure title/description template renderer for the SEO module.
 *
 * Replaces %token% placeholders from a context map, drops unknown tokens,
 * and cleans up the separator artifacts that result. No WordPress calls.
 *
 * @package FflCore\SEO
 */

declare( strict_types=1 );

namespace FflCore\SEO;

defined( 'ABSPATH' ) || exit;

final class Templates {

	/** Tokens this renderer understands. */
	public const TOKENS = array(
		'title', 'sitename', 'sep', 'tagline',
		'category', 'term', 'price', 'sku', 'brand', 'page',
	);

	/**
	 * @param array<string,string> $context Map of token => value (no % signs).
	 */
	public static function render( string $template, array $context ): string {
		$sep = isset( $context['sep'] ) ? (string) $context['sep'] : '-';

		$out = preg_replace_callback(
			'/%([a-z_]+)%/',
			static function ( array $m ) use ( $context ): string {
				$key = $m[1];
				return isset( $context[ $key ] ) ? (string) $context[ $key ] : '';
			},
			$template
		);

		// Collapse whitespace.
		$out = preg_replace( '/\s+/u', ' ', (string) $out );
		// Remove separator runs left dangling by dropped tokens: "sep sep" -> "sep".
		$q   = preg_quote( $sep, '/' );
		$out = preg_replace( '/(?:' . $q . '\s*){2,}/u', $sep . ' ', $out );
		// Trim leading/trailing separators and spaces.
		$out = trim( $out );
		$out = preg_replace( '/^(?:' . $q . '\s*)+|(?:\s*' . $q . ')+$/u', '', $out );

		return trim( (string) $out );
	}
}
