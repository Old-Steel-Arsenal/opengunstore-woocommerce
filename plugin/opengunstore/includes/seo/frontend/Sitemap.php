<?php
declare( strict_types=1 );
namespace FflCore\SEO\Frontend;

defined( 'ABSPATH' ) || exit;

final class Sitemap {
	public static function register(): void {
		add_filter( 'wp_sitemaps_add_provider', array( self::class, 'drop_users' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies', array( self::class, 'drop_taxonomies' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( self::class, 'drop_noindexed' ) );
	}

	/**
	 * Keep posts marked "Hide from search engines" out of the XML sitemap. A
	 * sitemap that lists noindexed URLs (cart, account, order tracking …) asks
	 * Google to crawl pages we tell it not to index. PURE.
	 *
	 * @param array<string,mixed> $args WP_Query args for one post-type sitemap page.
	 * @return array<string,mixed>
	 */
	public static function drop_noindexed( $args ) {
		$not_noindexed = array(
			'relation' => 'OR',
			array( 'key' => '_ffl_seo_robots_noindex', 'compare' => 'NOT EXISTS' ),
			array( 'key' => '_ffl_seo_robots_noindex', 'value' => '1', 'compare' => '!=' ),
		);
		$args['meta_query'] = empty( $args['meta_query'] )
			? $not_noindexed
			: array( 'relation' => 'AND', $args['meta_query'], $not_noindexed );
		return $args;
	}

	/**
	 * Remove low-value attribute taxonomies from the XML sitemap. Condition-grade
	 * archives (pa_condition: New/Excellent/…) are thin and noindexed, so they
	 * should not be advertised in the sitemap either.
	 *
	 * @param array<string,\WP_Taxonomy> $taxonomies
	 * @return array<string,\WP_Taxonomy>
	 */
	public static function drop_taxonomies( $taxonomies ) {
		unset( $taxonomies['pa_condition'] );
		unset( $taxonomies['product_tag'] );
		unset( $taxonomies['pa_action'] );
		return $taxonomies;
	}

	/**
	 * Drop the users (author) sitemap from the core XML sitemap index.
	 * Ported verbatim from ffl_seo_drop_users_sitemap() in seo.php.
	 *
	 * @param \WP_Sitemaps_Provider|false $provider
	 * @param string                      $name
	 * @return \WP_Sitemaps_Provider|false
	 */
	public static function drop_users( $provider, $name ) {
		return ( 'users' === $name ) ? false : $provider;
	}
}
