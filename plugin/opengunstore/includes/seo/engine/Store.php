<?php
/**
 * Thin persistence adapter for the SEO module: per-entity meta + the global
 * settings option. Single choke point so caching/invalidation lives here.
 *
 * @package FflCore\SEO
 */

declare( strict_types=1 );

namespace FflCore\SEO;

defined( 'ABSPATH' ) || exit;

final class Store {

	public const OPTION = 'ffl_seo_settings';

	public const META = array(
		'title'           => '_ffl_seo_title',
		'description'     => '_ffl_seo_description',
		'canonical'       => '_ffl_seo_canonical',
		'robots_noindex'  => '_ffl_seo_robots_noindex',
		'robots_nofollow' => '_ffl_seo_robots_nofollow',
		'og_title'        => '_ffl_seo_og_title',
		'og_description'  => '_ffl_seo_og_description',
		'og_image_id'     => '_ffl_seo_og_image_id',
		'focus_keyword'   => '_ffl_seo_focus_keyword',
		'schema_type'     => '_ffl_seo_schema_type',
		'score'           => '_ffl_seo_score',
	);

	/** @var array<string,mixed>|null */
	private static $settings_cache = null;

	public static function get_post_field( int $post_id, string $logical ): string {
		$key = self::META[ $logical ] ?? '';
		return $key ? (string) get_post_meta( $post_id, $key, true ) : '';
	}

	public static function set_post_field( int $post_id, string $logical, string $value ): void {
		$key = self::META[ $logical ] ?? '';
		if ( ! $key ) {
			return;
		}
		if ( trim( $value ) === '' ) {
			delete_post_meta( $post_id, $key );
		} else {
			update_post_meta( $post_id, $key, $value );
		}
	}

	public static function get_term_field( int $term_id, string $logical ): string {
		$key = self::META[ $logical ] ?? '';
		return $key ? (string) get_term_meta( $term_id, $key, true ) : '';
	}

	/** @return array<string,mixed> */
	public static function settings(): array {
		if ( null === self::$settings_cache ) {
			$saved                = get_option( self::OPTION, array() );
			self::$settings_cache = array_merge( self::defaults(), is_array( $saved ) ? $saved : array() );
		}
		return self::$settings_cache;
	}

	public static function update_settings( array $patch ): void {
		$next = self::deep_merge( self::settings(), $patch );
		update_option( self::OPTION, $next, true );
		self::$settings_cache = null;
	}

	/**
	 * Recursively merge $patch into $base. Associative sub-arrays are merged
	 * key-by-key so a partial nested patch (e.g. {"social":{"og_image_id":7}})
	 * keeps its siblings (social.twitter); scalars and list arrays replace.
	 *
	 * @param array<string,mixed> $base
	 * @param array<string,mixed> $patch
	 * @return array<string,mixed>
	 */
	private static function deep_merge( array $base, array $patch ): array {
		foreach ( $patch as $key => $value ) {
			if ( is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && ! array_is_list( $value ) ) {
				$base[ $key ] = self::deep_merge( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}

	/** @return array<string,mixed> */
	public static function defaults(): array {
		return array(
			'separator'      => '·',
			'title_tmpl'     => array(), // by post type / 'archive' / 'front'
			'desc_tmpl'      => array(),
			'social'         => array( 'og_image_id' => 0, 'twitter' => '' ),
			'profile'        => array(), // GunStore profile (Phase 4 fills the UI)
			'index'          => array( 'author' => 'noindex' ),
			'indexnow'       => array( 'key' => '' ), // empty = the module is inert
		);
	}
}
