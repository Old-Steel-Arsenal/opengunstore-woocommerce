<?php
/**
 * Resolves effective SEO values via the fallback chain
 * (override → template → default → auto). This file holds only the pure
 * pick() primitive; WordPress-coupled gatherers are added in a later task.
 *
 * @package FflCore\SEO
 */

declare( strict_types=1 );

namespace FflCore\SEO;

defined( 'ABSPATH' ) || exit;

final class Resolver {

	/**
	 * First non-empty (trimmed) candidate wins.
	 *
	 * @param array<int,mixed> $candidates Ordered most- to least-specific.
	 */
	public static function pick( array $candidates ): string {
		foreach ( $candidates as $c ) {
			if ( is_string( $c ) && trim( $c ) !== '' ) {
				return trim( $c );
			}
		}
		return '';
	}

	/**
	 * Pure: resolve a term archive's effective SEO values from explicit
	 * per-term overrides, the native term description, and the auto fallback —
	 * mirroring the override → native → template chain used for posts. Kept
	 * WP-free so it is unit-testable; the caller gathers the WP-coupled inputs.
	 *
	 * @param array<string,string> $ov            Explicit term-meta overrides (logical keys).
	 * @param string               $native_desc   Clipped native term description ('' if none).
	 * @param string               $fallback_desc Generated fallback description.
	 * @param string               $doc_title     WordPress-derived document title.
	 * @return array<string,mixed>
	 */
	public static function term_archive_values( array $ov, string $native_desc, string $fallback_desc, string $doc_title ): array {
		return array(
			'title'          => self::pick( array( (string) ( $ov['title'] ?? '' ), $doc_title ) ),
			'description'    => self::pick( array( (string) ( $ov['description'] ?? '' ), $native_desc, $fallback_desc ) ),
			'og_title'       => self::pick( array( (string) ( $ov['og_title'] ?? '' ), '' ) ),
			'og_description' => self::pick( array( (string) ( $ov['og_description'] ?? '' ), '' ) ),
			'robots'         => array(
				'noindex'  => '1' === (string) ( $ov['robots_noindex'] ?? '' ),
				'nofollow' => '1' === (string) ( $ov['robots_nofollow'] ?? '' ),
			),
		);
	}

	/**
	 * Auto meta description for a term archive with no override and no native
	 * description. Worded per taxonomy and kept in the 120–160 character band
	 * search engines show (the old one-liner ran 57–99 chars and Ahrefs flagged
	 * every such archive as "Meta description too short"). Store-neutral: both
	 * shops run this plugin.
	 */
	public static function term_fallback_description( string $taxonomy, string $name, string $site ): string {
		switch ( $taxonomy ) {
			case 'pa_caliber':
				/* translators: 1: caliber 2: site name */
				$tpl = __( '%1$s firearms and gear at %2$s: current stock with photos, prices and condition notes. Firearms ship to your local FFL.', 'opengunstore' );
				break;
			case 'pa_era':
				/* translators: 1: era 2: site name */
				$tpl = __( '%1$s-era firearms at %2$s: collectible and surplus guns with photos, prices and condition notes, shipped to your local FFL.', 'opengunstore' );
				break;
			case 'product_brand':
				/* translators: 1: brand 2: site name */
				$tpl = __( '%1$s for sale at %2$s: current stock with photos, prices, specs and condition notes, updated as new items arrive.', 'opengunstore' );
				break;
			case 'category':
			case 'post_tag':
				/* translators: 1: blog category 2: site name */
				$tpl = __( 'Articles in %1$s from %2$s: identification, markings, history and buying advice for collectible and military firearms.', 'opengunstore' );
				break;
			default:
				/* translators: 1: product category 2: site name */
				$tpl = __( 'Shop %1$s at %2$s: current stock with photos, prices and condition notes, updated as new items arrive and others sell.', 'opengunstore' );
		}
		return sprintf( $tpl, $name, $site );
	}

	/**
	 * The WooCommerce shop archive (/shop/ and its pages), excluding product
	 * search: WooCommerce reports ?s=…&post_type=product as the shop too, and a
	 * search page must keep its own "Search Results for …" title.
	 */
	public static function is_shop_archive(): bool {
		if ( function_exists( 'is_search' ) && is_search() ) {
			return false;
		}
		return ( function_exists( 'is_shop' ) && is_shop() ) || is_post_type_archive( 'product' );
	}

	/** @return array<string,string> Site-wide template tokens (sitename, sep, tagline). */
	public static function site_tokens(): array {
		return array(
			'sitename' => get_bloginfo( 'name' ),
			'sep'      => (string) Store::settings()['separator'],
			'tagline'  => get_bloginfo( 'description' ),
		);
	}

	/**
	 * Tokens for the shop templates: the site tokens plus %title% = the archive's
	 * own title ("Shop"), so the standard "%title% %sep% %sitename%" pattern works.
	 *
	 * @return array<string,string>
	 */
	public static function shop_tokens(): array {
		return self::site_tokens() + array( 'title' => (string) post_type_archive_title( '', false ) );
	}

	/** <title> for /shop/ from the 'shop' template; '' when unset (caller keeps WordPress's title). */
	public static function shop_archive_title( string $tmpl, ?array $ctx = null ): string {
		return '' === trim( $tmpl ) ? '' : Templates::render( $tmpl, $ctx ?? self::shop_tokens() );
	}

	/** Meta description for /shop/ from the 'shop' template; '' when unset (caller keeps its fallback). */
	public static function shop_archive_description( string $tmpl, ?array $ctx = null ): string {
		return '' === trim( $tmpl ) ? '' : self::clip( Templates::render( $tmpl, $ctx ?? self::shop_tokens() ) );
	}

	/** Append "<sep> Page N" on page 2+ so paginated archives don't share one title. */
	public static function with_page_number( string $title, string $sep, int $paged ): string {
		if ( '' === $title || $paged < 2 ) {
			return $title;
		}
		/* translators: %d: page number */
		return $title . ' ' . $sep . ' ' . sprintf( __( 'Page %d', 'opengunstore' ), $paged );
	}

	/** @return array<string,mixed> */
	public static function for_current(): array {
		if ( is_singular() ) {
			return self::for_post( (int) get_queried_object_id() );
		}
		return self::auto_archive();
	}

	/** @return array<string,mixed> */
	public static function for_post( int $post_id ): array {
		$s        = Store::settings();
		$sep      = (string) $s['separator'];
		$pt       = (string) get_post_type( $post_id );
		$ctx      = self::post_context( $post_id, $sep );

		$tmpl_t   = (string) ( $s['title_tmpl'][ $pt ] ?? '' );
		$tmpl_d   = (string) ( $s['desc_tmpl'][ $pt ] ?? '' );

		$auto_t   = self::auto_title( $post_id, $sep );
		$auto_d   = self::auto_description( $post_id );

		return array(
			'title'          => self::pick( array(
				Store::get_post_field( $post_id, 'title' ),
				$tmpl_t ? Templates::render( $tmpl_t, $ctx ) : '',
				$auto_t,
			) ),
			'description'    => self::pick( array(
				Store::get_post_field( $post_id, 'description' ),
				$tmpl_d ? Templates::render( $tmpl_d, $ctx ) : '',
				$auto_d,
			) ),
			'canonical'      => self::pick( array( Store::get_post_field( $post_id, 'canonical' ), (string) get_permalink( $post_id ) ) ),
			'robots'         => array(
				'noindex'  => '1' === Store::get_post_field( $post_id, 'robots_noindex' ),
				'nofollow' => '1' === Store::get_post_field( $post_id, 'robots_nofollow' ),
			),
			'og_title'       => self::pick( array( Store::get_post_field( $post_id, 'og_title' ), '' ) ),
			'og_description' => self::pick( array( Store::get_post_field( $post_id, 'og_description' ), '' ) ),
			'og_image'       => self::auto_og_image( $post_id ),
			'schema_type'    => Store::get_post_field( $post_id, 'schema_type' ),
		);
	}

	/** @return array<string,string> */
	private static function post_context( int $post_id, string $sep ): array {
		$cats = get_the_terms( $post_id, 'product_cat' ) ?: get_the_category( $post_id );
		$cat  = ( $cats && ! is_wp_error( $cats ) ) ? $cats[0]->name : '';
		return array(
			'title'    => get_the_title( $post_id ),
			'sitename' => get_bloginfo( 'name' ),
			'sep'      => $sep,
			'tagline'  => get_bloginfo( 'description' ),
			'category' => $cat,
		);
	}

	private static function auto_title( int $post_id, string $sep ): string {
		return trim( get_the_title( $post_id ) . " {$sep} " . get_bloginfo( 'name' ) );
	}

	private static function auto_description( int $post_id ): string {
		$p = get_post( $post_id );
		if ( ! $p ) {
			return '';
		}
		if ( has_excerpt( $p ) ) {
			return self::clip( get_the_excerpt( $p ) );
		}
		$content = wp_strip_all_tags( strip_shortcodes( (string) $p->post_content ), true );
		if ( trim( $content ) !== '' ) {
			return self::clip( $content );
		}
		return self::clip( get_bloginfo( 'description' ) );
	}

	private static function auto_og_image( int $post_id ): string {
		if ( $post_id > 0 && has_post_thumbnail( $post_id ) ) {
			// Full, not 'large': JPEG renditions are WebP (ImageWeight) but a JPEG
			// full image never is, and this runs per post in the SEO audit, so no
			// copy is made here.
			$src = wp_get_attachment_image_url( get_post_thumbnail_id( $post_id ), 'full' );
			if ( $src ) {
				return $src;
			}
		}
		// Configured default share image (Social settings → Default OG image).
		$default_id = (int) ( Store::settings()['social']['og_image_id'] ?? 0 );
		if ( $default_id > 0 ) {
			$src = wp_get_attachment_image_url( $default_id, 'full' );
			if ( $src ) {
				return $src;
			}
		}
		$logo = (int) get_theme_mod( 'custom_logo' );
		if ( $logo ) {
			$src = wp_get_attachment_image_url( $logo, 'full' );
			if ( $src ) {
				return $src;
			}
		}
		$icon = get_site_icon_url( 512 );
		return $icon ?: '';
	}

	/** @return array<string,mixed> Archive/front fallback (mirrors today's seo.php). */
	private static function auto_archive(): array {
		if ( is_front_page() ) {
			$desc = self::clip( get_bloginfo( 'description' ) );
		} elseif ( is_tax() || is_category() || is_tag() ) {
			$term = get_queried_object();
			if ( $term && ! is_wp_error( $term ) ) {
				$tid      = (int) ( $term->term_id ?? 0 );
				$native   = ! empty( $term->description ) ? self::clip( $term->description ) : '';
				$fallback = self::clip( self::term_fallback_description( (string) ( $term->taxonomy ?? '' ), (string) $term->name, (string) get_bloginfo( 'name' ) ) );
				$ov = $tid ? array(
					'title'           => Store::get_term_field( $tid, 'title' ),
					'description'     => Store::get_term_field( $tid, 'description' ),
					'og_title'        => Store::get_term_field( $tid, 'og_title' ),
					'og_description'  => Store::get_term_field( $tid, 'og_description' ),
					'robots_noindex'  => Store::get_term_field( $tid, 'robots_noindex' ),
					'robots_nofollow' => Store::get_term_field( $tid, 'robots_nofollow' ),
				) : array();
				$vals = self::term_archive_values( $ov, $native, $fallback, wp_get_document_title() );
				return array(
					'title'          => $vals['title'],
					'description'    => $vals['description'],
					'canonical'      => '', // archive canonical handled in Head.
					'robots'         => $vals['robots'],
					'og_title'       => $vals['og_title'],
					'og_description' => $vals['og_description'],
					'og_image'       => self::auto_og_image( 0 ),
					'schema_type'    => '',
				);
			}
			$desc = self::clip( get_bloginfo( 'description' ) );
		} elseif ( self::is_shop_archive() ) {
			$desc = self::shop_archive_description( (string) ( Store::settings()['desc_tmpl']['shop'] ?? '' ) );
			if ( '' === $desc ) {
				$desc = __( 'Browse our catalog of firearms, optics and accessories.', 'opengunstore' );
			}
		} else {
			$desc = self::clip( get_bloginfo( 'description' ) );
		}
		return array(
			'title'          => wp_get_document_title(),
			'description'    => $desc,
			'canonical'      => '', // archive canonical handled in Head (P1 keeps current logic)
			'robots'         => array( 'noindex' => false, 'nofollow' => false ),
			'og_title'       => '',
			'og_description' => '',
			'og_image'       => self::auto_og_image( 0 ),
			'schema_type'    => '',
		);
	}

	private static function clip( string $text, int $max = 160 ): string {
		$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) ?? '' );
		if ( $text === '' || mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$text = mb_substr( $text, 0, $max - 1 );
		$text = preg_replace( '/\s+\S*$/u', '', $text );
		return $text . '…';
	}
}
