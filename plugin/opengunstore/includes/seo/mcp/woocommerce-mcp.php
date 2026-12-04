<?php
/**
 * Expose the osa-seo/* abilities through WooCommerce's OFFICIAL MCP server
 * (endpoint: /wp-json/woocommerce/mcp).
 *
 * WooCommerce's MCPAdapterProvider includes only `woocommerce/`-namespaced
 * abilities by default; this opts our SEO abilities in via the documented
 * `woocommerce_mcp_include_ability` filter. It is a harmless no-op unless the
 * WooCommerce "mcp_integration" feature is enabled (the filter never fires
 * otherwise). Our osa-seo abilities are registered via the core WP Abilities
 * API, which WC's adapter reads through wp_get_abilities().
 *
 * @package FflCore\SEO\Mcp
 */

declare( strict_types=1 );

namespace FflCore\SEO\Mcp;

defined( 'ABSPATH' ) || exit;

add_filter(
	'woocommerce_mcp_include_ability',
	static function ( $include, $ability_id ) {
		if ( is_string( $ability_id ) && str_starts_with( $ability_id, 'osa-seo/' ) ) {
			return true;
		}
		return $include;
	},
	10,
	2
);
