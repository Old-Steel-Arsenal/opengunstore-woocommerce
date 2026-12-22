<?php
/**
 * Related guides: a published post that links to a product page is listed on
 * that product page ("Buyer's guide: …", just after the add-to-cart row; see
 * PriceBadges::append_guides()).
 *
 * The link is derived, never typed: saving a post reads the product URLs in
 * its content and records the post on those products (`_osa_guide_ids`); the
 * post remembers what it recorded (`_osa_guide_product_ids`) so an edit,
 * unpublish or delete takes it back off. Product descriptions are untouched —
 * the POS owns and rewrites them.
 *
 * A link alone does not make a post a guide to that product: posts end with
 * "in our case now" lists of unrelated stock. A recorded post is shown only
 * when its title names the product's brand or model (see about()).
 *
 * @package FflCore\Catalog
 */

declare( strict_types=1 );

namespace FflCore\Catalog;

defined( 'ABSPATH' ) || exit;

final class RelatedGuides {

	/** On a product: ids of the published posts that link to it. */
	public const PRODUCT_META = '_osa_guide_ids';

	/** On a post: ids of the products it is recorded on. */
	public const POST_META = '_osa_guide_product_ids';

	/** Guides shown per product page. */
	public const SHOWN = 2;

	/** Option: the backfill of posts published before this feature has run. */
	public const BACKFILL_OPTION = 'ffl_core_related_guides_backfilled';

	public function register(): void {
		add_action( 'save_post_post', array( self::class, 'sync' ), 20 );
		add_action( 'before_delete_post', array( self::class, 'forget' ) );
		add_action( 'wp_loaded', array( self::class, 'backfill_once' ) );
	}

	/**
	 * This site's links in a post's content, as absolute URLs (relative,
	 * protocol-relative and www/non-www links included; other hosts dropped).
	 *
	 * @return array<int,string>
	 */
	public static function internal_urls( string $content, string $home ): array {
		$parts = wp_parse_url( $home );
		$host  = preg_replace( '/^www\./i', '', (string) ( $parts['host'] ?? '' ) );
		$base  = ( $parts['scheme'] ?? 'https' ) . '://' . ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		preg_match_all( '#href=(["\'])(.*?)\1#i', $content, $m );
		$urls = array();
		foreach ( $m[2] as $href ) {
			$href = html_entity_decode( trim( $href ) );
			if ( str_starts_with( $href, '//' ) ) {
				$href = 'https:' . $href;
			}
			if ( str_starts_with( $href, '/' ) ) {
				$urls[] = $base . $href;
				continue;
			}
			$h = preg_replace( '/^www\./i', '', (string) wp_parse_url( $href, PHP_URL_HOST ) );
			if ( '' !== $host && 0 === strcasecmp( $h, $host ) ) {
				$urls[] = $href;
			}
		}
		return array_values( array_unique( $urls ) );
	}

	/**
	 * Record a post on the products it links to, and take it off the ones it no
	 * longer does. An unpublished post links to nothing.
	 *
	 * @param int $post_id
	 */
	public static function sync( $post_id ): void {
		$post_id = (int) $post_id;
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$now = array();
		if ( 'publish' === get_post_status( $post_id ) ) {
			foreach ( self::internal_urls( (string) get_post_field( 'post_content', $post_id ), home_url( '/' ) ) as $url ) {
				// WordPress's own resolver: permalink base, category paths and
				// renamed slugs are its business, not a regex's.
				$id = (int) url_to_postid( $url );
				if ( $id && 'product' === get_post_type( $id ) ) {
					$now[] = $id;
				}
			}
		}
		self::relink( $post_id, $now );
	}

	/** `before_delete_post`: a deleted post links to nothing. */
	public static function forget( $post_id ): void {
		if ( 'post' === get_post_type( (int) $post_id ) ) {
			self::relink( (int) $post_id, array() );
		}
	}

	/** `wp_loaded`: record the posts published before this feature, once per store. */
	public static function backfill_once(): void {
		if ( get_option( self::BACKFILL_OPTION ) ) {
			return;
		}
		update_option( self::BACKFILL_OPTION, time(), true );
		self::rebuild_all();
	}

	/** @param array<int,int> $now */
	private static function relink( int $post_id, array $now ): void {
		[ $add, $drop ] = self::diff( self::read( $post_id, self::POST_META ), $now );
		// lazy: read-modify-write of one array per product, so two posts saved in
		// the same instant can drop each other's entry until either is saved again;
		// upgrade path is one meta row per guide (add_post_meta / delete_post_meta).
		foreach ( $drop as $product_id ) {
			self::write( $product_id, array_diff( self::read( $product_id, self::PRODUCT_META ), array( $post_id ) ) );
		}
		foreach ( $add as $product_id ) {
			self::write( $product_id, array_merge( self::read( $product_id, self::PRODUCT_META ), array( $post_id ) ) );
		}
		$now = array_values( array_unique( $now ) );
		if ( $now ) {
			update_post_meta( $post_id, self::POST_META, $now );
		} else {
			delete_post_meta( $post_id, self::POST_META );
		}
	}

	/**
	 * @param array<int,int> $was
	 * @param array<int,int> $now
	 * @return array{0:array<int,int>,1:array<int,int>} [to add, to drop]
	 */
	public static function diff( array $was, array $now ): array {
		return array( array_values( array_diff( $now, $was ) ), array_values( array_diff( $was, $now ) ) );
	}

	/**
	 * An id list stored in meta. A missing key reads as '' — never as id 0,
	 * which on a product page resolves to the current product itself.
	 *
	 * @return array<int,int>
	 */
	public static function read( int $object_id, string $key ): array {
		$raw = get_post_meta( $object_id, $key, true );
		return array_values( array_filter( array_map( 'intval', is_array( $raw ) ? $raw : array() ) ) );
	}

	/** @param array<int,int> $ids */
	private static function write( int $product_id, array $ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( $ids ) {
			update_post_meta( $product_id, self::PRODUCT_META, $ids );
		} else {
			delete_post_meta( $product_id, self::PRODUCT_META );
		}
		// The product page shows the list: drop its cached copies.
		clean_post_cache( $product_id );
		do_action( 'litespeed_purge_post', $product_id );
	}

	/** Re-derive every post's links (backfill, or to repair). */
	public static function rebuild_all(): int {
		$ids = get_posts( array( 'post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) );
		foreach ( $ids as $id ) {
			self::sync( (int) $id );
		}
		return count( $ids );
	}

	/** The guide links for a product page, newest published first ('' when none). */
	public static function html( int $product_id ): string {
		$ids = array_diff( self::read( $product_id, self::PRODUCT_META ), array( $product_id ) );
		if ( ! $ids ) {
			return '';
		}
		$guides = get_posts( array(
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post__in'    => array_values( $ids ),
			'orderby'     => 'date',
			'order'       => 'DESC',
			'numberposts' => -1,
			'fields'      => 'ids',
		) );
		$names  = self::names( $product_id );
		$guides = array_slice( array_values( array_filter( $guides, static fn( $id ) => self::about( (string) get_the_title( $id ), $names ) ) ), 0, self::SHOWN );
		$out    = '';
		foreach ( $guides as $id ) {
			$out .= '<a class="ffl-guide-link" href="' . esc_url( get_permalink( $id ) ) . '">'
				. esc_html__( "Buyer's guide:", 'opengunstore' ) . ' ' . esc_html( get_the_title( $id ) ) . ' →</a>';
		}
		return $out;
	}

	/**
	 * A product's brand and model names (product_brand, pa_model terms).
	 *
	 * @return array<int,string>
	 */
	private static function names( int $product_id ): array {
		$names = array();
		foreach ( array( 'product_brand', 'pa_model' ) as $tax ) {
			$terms = get_the_terms( $product_id, $tax );
			foreach ( is_array( $terms ) ? $terms : array() as $term ) {
				$names[] = (string) $term->name;
			}
		}
		return $names;
	}

	/**
	 * Whether a post title names one of the product's brand/model names, as
	 * whole words. A dot or hyphen joining a letter to a digit is dropped, so
	 * "P.08" matches "P08"; any other punctuation separates words, so
	 * "Hi-Power" matches "Hi Power" and "7.5" stays apart from "75". No names:
	 * nothing is about the product.
	 *
	 * @param array<int,string> $names
	 */
	public static function about( string $title, array $names ): bool {
		$title = self::words( html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) );
		foreach ( $names as $name ) {
			// Term names are stored entity-encoded ("H&amp;R"), like titles.
			$name = trim( self::words( html_entity_decode( $name, ENT_QUOTES, 'UTF-8' ) ) );
			if ( strlen( $name ) >= 2 && str_contains( $title, ' ' . $name . ' ' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Lowercase words separated by single spaces, padded with one at each end. */
	private static function words( string $s ): string {
		$s = strtolower( $s );
		$s = (string) preg_replace( '/(?<=[a-z])[.\-](?=[0-9])|(?<=[0-9])[.\-](?=[a-z])/', '', $s );
		return ' ' . trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', $s ) ) . ' ';
	}
}
