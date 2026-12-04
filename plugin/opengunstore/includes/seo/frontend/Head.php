<?php
declare( strict_types=1 );
namespace FflCore\SEO\Frontend;

use FflCore\SEO\Resolver;
use FflCore\SEO\Store;
use FflCore\SEO\Templates;

defined( 'ABSPATH' ) || exit;

final class Head {
	public static function register(): void {
		add_action( 'wp_head', array( self::class, 'output' ), 1 );
		add_filter( 'wp_robots', array( self::class, 'robots' ) );
		add_filter( 'pre_get_document_title', array( self::class, 'document_title' ), 20 );
	}

	/**
	 * Apply an explicit per-post SEO title override (or a configured per-post-type
	 * title template) to the document <title> — which also drives og:/twitter:title
	 * since those read wp_get_document_title(). When neither is set we return the
	 * incoming value unchanged so WordPress generates the title exactly as before
	 * (parity for un-overridden content).
	 *
	 * @param string $title Title computed by earlier filters ('' before WP builds the default).
	 */
	public static function document_title( $title ) {
		if ( is_admin() ) {
			return $title;
		}

		$archive = self::archive_title_override();
		if ( null !== $archive ) {
			return '' !== $archive ? $archive : $title;
		}

		if ( ! is_singular() ) {
			return $title;
		}
		$id = (int) get_queried_object_id();
		if ( ! $id ) {
			return $title;
		}
		$override = Store::get_post_field( $id, 'title' );
		if ( '' !== $override ) {
			return $override;
		}
		$settings = Store::settings();
		$tmpl     = (string) ( $settings['title_tmpl'][ (string) get_post_type( $id ) ] ?? '' );
		if ( '' !== $tmpl ) {
			$rendered = Templates::render( $tmpl, Resolver::site_tokens() + array( 'title' => get_the_title( $id ) ) );
			if ( '' !== $rendered ) {
				return $rendered;
			}
		}
		return $title;
	}

	/**
	 * <title> override for the non-singular contexts the SEO layer owns: front
	 * page, posts page, shop archive, term archives. null = none of these (the
	 * caller goes on to the singular path); '' = matched but nothing configured,
	 * so WordPress's title stays. Page 2+ gets "<sep> Page N" so paginated
	 * archives don't share one <title>.
	 *
	 * Order matters: on some stores the shop page IS the front page, so the front-page
	 * branch must win before the shop branch is reached.
	 */
	public static function archive_title_override(): ?string {
		if ( is_front_page() ) {
			// A static front page may be the WooCommerce shop archive, where
			// is_singular() is false: read its per-page override (page_on_front).
			$front_id = (int) get_option( 'page_on_front' );
			$override = $front_id ? Store::get_post_field( $front_id, 'title' ) : '';
		} elseif ( self::posts_page_id() > 0 ) {
			// Posts page (blog index): a real WP page that WordPress reports as an archive.
			$override = Store::get_post_field( self::posts_page_id(), 'title' );
		} elseif ( Resolver::is_shop_archive() ) {
			// /shop/: no post or term meta reaches a post-type archive; use the settings template.
			$override = Resolver::shop_archive_title( (string) ( Store::settings()['title_tmpl']['shop'] ?? '' ) );
		} elseif ( is_category() || is_tag() || ( function_exists( 'is_tax' ) && is_tax() ) ) {
			$term     = get_queried_object();
			$override = $term instanceof \WP_Term ? Store::get_term_field( (int) $term->term_id, 'title' ) : '';
		} else {
			return null;
		}
		return Resolver::with_page_number( $override, (string) Store::settings()['separator'], (int) get_query_var( 'paged' ) );
	}

	public static function output(): void {
		if ( is_admin() || is_feed() || is_404() ) {
			return;
		}
		$r = Resolver::for_current();

		// Posts page: apply the page's EXPLICIT SEO overrides. Deliberately not
		// Resolver::for_post() — see posts_page_overrides().
		$posts_id = self::posts_page_id();
		if ( $posts_id > 0 ) {
			$r = self::merge_posts_page_values( $r, self::posts_page_overrides( $posts_id ) );
		}

		$title   = $r['og_title'] !== '' ? $r['og_title'] : wp_get_document_title();
		$desc    = (string) $r['description'];
		$ogdesc  = $r['og_description'] !== '' ? $r['og_description'] : $desc;
		$img     = (string) $r['og_image'];
		$url     = self::canonical_url();
		$type    = ( function_exists( 'is_product' ) && is_product() ) ? 'product'
			: ( ( is_singular() && ! is_front_page() ) ? 'article' : 'website' );

		$out = '';
		if ( $desc !== '' ) {
			$out .= '<meta name="description" content="' . esc_attr( $desc ) . '" />' . "\n";
		}
		if ( ! is_singular() && $url !== '' ) {
			$out .= '<link rel="canonical" href="' . esc_url( $url ) . '" />' . "\n";
		}
		$out .= '<meta property="og:site_name" content="' . esc_attr( get_bloginfo( 'name' ) ) . '" />' . "\n";
		$out .= '<meta property="og:locale" content="' . esc_attr( get_bloginfo( 'language' ) ) . '" />' . "\n";
		$out .= '<meta property="og:type" content="' . esc_attr( $type ) . '" />' . "\n";
		$out .= '<meta property="og:title" content="' . esc_attr( $title ) . '" />' . "\n";
		if ( $ogdesc !== '' ) {
			$out .= '<meta property="og:description" content="' . esc_attr( $ogdesc ) . '" />' . "\n";
		}
		if ( $url !== '' ) {
			$out .= '<meta property="og:url" content="' . esc_url( $url ) . '" />' . "\n";
		}
		if ( $img !== '' ) {
			$out .= '<meta property="og:image" content="' . esc_url( $img ) . '" />' . "\n";
		}
		$out .= '<meta name="twitter:card" content="summary_large_image" />' . "\n";
		$out .= '<meta name="twitter:title" content="' . esc_attr( $title ) . '" />' . "\n";
		if ( $ogdesc !== '' ) {
			$out .= '<meta name="twitter:description" content="' . esc_attr( $ogdesc ) . '" />' . "\n";
		}
		if ( $img !== '' ) {
			$out .= '<meta name="twitter:image" content="' . esc_url( $img ) . '" />' . "\n";
		}
		echo "\n<!-- OpenGunstore SEO -->\n" . $out . "<!-- /OpenGunstore SEO -->\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public static function robots( array $robots ): array {
		if ( is_singular() ) {
			$r = Resolver::for_post( (int) get_queried_object_id() );
			if ( ! empty( $r['robots']['noindex'] ) ) { $robots['noindex'] = true; $robots['follow'] = true; }
			if ( ! empty( $r['robots']['nofollow'] ) ) { $robots['nofollow'] = true; }
		}
		// Posts page: also a real page with real robots checkboxes, but not
		// is_singular(), so the branch above never sees it. Leaving this out
		// while G15 wired title/description/canonical would be worse than not
		// wiring anything — the editor would LOOK connected, so an admin ticking
		// "noindex" on /journal/ would reasonably believe it took effect.
		$posts_id = self::posts_page_id();
		if ( $posts_id > 0 ) {
			if ( '1' === Store::get_post_field( $posts_id, 'robots_noindex' ) ) { $robots['noindex'] = true; $robots['follow'] = true; }
			if ( '1' === Store::get_post_field( $posts_id, 'robots_nofollow' ) ) { $robots['nofollow'] = true; }
		}
		if ( is_author() ) { $robots['noindex'] = true; $robots['follow'] = true; }
		// Explicit per-term robots overrides on a category/tag/taxonomy archive.
		if ( is_category() || is_tag() || ( function_exists( 'is_tax' ) && is_tax() ) ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				$tid = (int) $term->term_id;
				if ( '1' === Store::get_term_field( $tid, 'robots_noindex' ) ) { $robots['noindex'] = true; $robots['follow'] = true; }
				if ( '1' === Store::get_term_field( $tid, 'robots_nofollow' ) ) { $robots['nofollow'] = true; }
			}
		}
		// Condition-grade attribute archives are thin and not search targets.
		if ( function_exists( 'is_tax' ) && is_tax( 'pa_condition' ) ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}
		// Product tags and action attributes are thin auto-archives; hubs live under /firearms/ and product categories.
		if ( function_exists( 'is_tax' ) && ( is_tax( 'product_tag' ) || is_tax( 'pa_action' ) ) ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}
		return $robots;
	}

	/**
	 * The WP page backing this request when it is the posts page (blog index),
	 * else 0.
	 *
	 * THE TRAP: when the blog IS the front page, is_home() and is_front_page()
	 * are both true and `page_for_posts` is 0. Testing is_home() alone would
	 * send the site root looking for the permalink of post 0.
	 */
	public static function posts_page_id(): int {
		if ( is_front_page() || ! is_home() ) {
			return 0;
		}
		return (int) get_option( 'page_for_posts' );
	}

	/**
	 * The posts page's EXPLICIT per-page SEO overrides — the ones somebody typed
	 * into the editor sidebar. Unset fields are absent, not empty.
	 *
	 * DELIBERATELY NOT Resolver::for_post(). That looks like the natural source
	 * and is the wrong one: its description falls back excerpt → post_content →
	 * tagline, and its og_image falls back to the page's featured image, so it
	 * is very nearly never empty. Feeding it to the merge below meant "only
	 * non-empty values win" bought no parity at all — a /journal/ page with body
	 * text or a featured image would have silently changed its description and
	 * og:image the moment this shipped, with nobody having configured anything.
	 *
	 * @return array<string,string>
	 */
	public static function posts_page_overrides( int $posts_id ): array {
		$overrides = array();

		foreach ( array( 'title', 'description', 'og_title', 'og_description' ) as $field ) {
			$value = Store::get_post_field( $posts_id, $field );
			if ( '' !== trim( $value ) ) {
				$overrides[ $field ] = $value;
			}
		}

		$image_id = (int) Store::get_post_field( $posts_id, 'og_image_id' );
		if ( $image_id > 0 ) {
			$url = \FflCore\ImageWeight::compatible_url( $image_id, 'large' );
			if ( is_string( $url ) && '' !== $url ) {
				$overrides['og_image'] = $url;
			}
		}

		return $overrides;
	}

	/**
	 * Overlay the posts page's explicit overrides onto the archive values. PURE.
	 *
	 * Only non-empty override values win, and only for keys the archive already
	 * has: an un-configured posts page renders byte-identically to how it does
	 * without this code, and a blank override never blanks a working value.
	 *
	 * @param array<string,mixed>  $archive Resolver::for_current() output.
	 * @param array<string,string> $page    posts_page_overrides() output.
	 * @return array<string,mixed>
	 */
	public static function merge_posts_page_values( array $archive, array $page ): array {
		foreach ( $archive as $key => $current ) {
			$candidate = $page[ $key ] ?? '';
			if ( is_string( $candidate ) && trim( $candidate ) !== '' ) {
				$archive[ $key ] = $candidate;
			}
		}
		return $archive;
	}

	/** Archive canonical that strips filter/sort/price params — verbatim from seo.php. */
	public static function canonical_url(): string {
		$with_paged = static function ( $base ) {
			$paged = max( (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ), 1 );
			return $paged > 1 ? trailingslashit( $base ) . 'page/' . $paged . '/' : $base;
		};
		if ( is_front_page() ) { return home_url( '/' ); }
		if ( is_singular() ) { return (string) get_permalink(); }
		// Posts page: WordPress emits no canonical for it at all, because it is
		// an archive that happens to be a page. Point it at that page — or at
		// wherever an explicit per-page canonical override says, exactly as a
		// singular would.
		$posts_id = self::posts_page_id();
		if ( $posts_id > 0 ) {
			$override = Store::get_post_field( $posts_id, 'canonical' );
			if ( '' !== trim( $override ) ) {
				return $override;
			}
			$link = (string) get_permalink( $posts_id );
			return '' !== $link ? $with_paged( $link ) : '';
		}
		if ( Resolver::is_shop_archive() ) {
			$base = get_post_type_archive_link( 'product' );
			if ( ! $base && function_exists( 'wc_get_page_id' ) ) { $base = get_permalink( wc_get_page_id( 'shop' ) ); }
			return $base ? $with_paged( $base ) : '';
		}
		if ( is_tax() || is_category() || is_tag() ) {
			$t = get_queried_object();
			if ( $t && ! is_wp_error( $t ) ) {
				$l = get_term_link( $t );
				if ( ! is_wp_error( $l ) ) { return $with_paged( $l ); }
			}
		}
		return '';
	}
}
