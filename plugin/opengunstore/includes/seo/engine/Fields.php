<?php
declare( strict_types=1 );
namespace FflCore\SEO;
defined( 'ABSPATH' ) || exit;

final class Fields {
	public const PRODUCT_FIELDS = array( 'name', 'slug', 'short_description', 'description', 'seo_title', 'seo_description', 'og_title', 'og_description', 'focus_keyword' );
	public const META_FIELDS    = array( 'title', 'description', 'canonical', 'robots_noindex', 'robots_nofollow', 'og_title', 'og_description', 'og_image_id', 'focus_keyword', 'schema_type' );

	private const HTML_FIELDS = array( 'description', 'short_description' );

	public static function sanitize_product( array $in ): array {
		$out = array();
		foreach ( self::PRODUCT_FIELDS as $k ) {
			if ( ! array_key_exists( $k, $in ) ) {
				continue;
			}
			$v = (string) $in[ $k ];
			if ( 'slug' === $k ) {
				$out[ $k ] = self::slugify( $v );
			} elseif ( in_array( $k, self::HTML_FIELDS, true ) ) {
				$out[ $k ] = self::safe_html( $v );
			} else {
				$out[ $k ] = trim( preg_replace( '/\s+/u', ' ', self::strip( $v ) ) ?? '' );
			}
		}
		return $out;
	}

	public static function sanitize_meta( array $in ): array {
		$out = array();
		foreach ( self::META_FIELDS as $k ) {
			if ( ! array_key_exists( $k, $in ) ) {
				continue;
			}
			$v = (string) $in[ $k ];
			if ( 'robots_noindex' === $k || 'robots_nofollow' === $k ) {
				$out[ $k ] = self::truthy( $v ) ? '1' : '';
			} elseif ( 'og_image_id' === $k ) {
				$out[ $k ] = (string) (int) $v;
			} else {
				$out[ $k ] = trim( preg_replace( '/\s+/u', ' ', self::strip( $v ) ) ?? '' );
			}
		}
		return $out;
	}

	public static function slugify( string $v ): string {
		$v = strtolower( trim( $v ) );
		$v = preg_replace( '/[^a-z0-9]+/', '-', $v ) ?? '';
		return trim( $v, '-' );
	}

	private static function safe_html( string $v ): string {
		// Allow-list a small set of formatting tags with NO attributes. strip_tags
		// keeps attributes on the tags it allows (so `<strong onmouseover=…>` would
		// survive), so use wp_kses with empty attribute lists to drop them.
		return wp_kses(
			$v,
			array(
				'p'      => array(),
				'br'     => array(),
				'strong' => array(),
				'em'     => array(),
				'ul'     => array(),
				'ol'     => array(),
				'li'     => array(),
			)
		);
	}

	private static function strip( string $v ): string {
		return strip_tags( $v );
	}

	private static function truthy( string $v ): bool {
		return in_array( strtolower( trim( $v ) ), array( '1', 'true', 'yes', 'on' ), true );
	}
}
