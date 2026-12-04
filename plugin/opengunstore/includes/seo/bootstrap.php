<?php
/**
 * SEO module bootstrap. Front-end + meta always load; admin/REST/abilities
 * are required by later phases behind is_admin()/REST/CLI guards.
 *
 * @package FflCore\SEO
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/engine/Templates.php';
require_once __DIR__ . '/engine/Analyzer.php';
require_once __DIR__ . '/engine/Store.php';
require_once __DIR__ . '/engine/Resolver.php';
require_once __DIR__ . '/engine/Meta.php';
require_once __DIR__ . '/engine/Redirects.php';
require_once __DIR__ . '/engine/IndexNow.php';
require_once __DIR__ . '/frontend/Head.php';
require_once __DIR__ . '/frontend/Schema.php';
require_once __DIR__ . '/frontend/Sitemap.php';
require_once __DIR__ . '/frontend/Redirects.php';
require_once __DIR__ . '/frontend/Robots.php';

add_action( 'init', array( \FflCore\SEO\Meta::class, 'register' ) );
\FflCore\SEO\Frontend\Head::register();
\FflCore\SEO\Frontend\Schema::register();
\FflCore\SEO\Frontend\Sitemap::register();
\FflCore\SEO\Frontend\Redirects::register();
\FflCore\SEO\Frontend\Robots::register();
\FflCore\SEO\IndexNow::register();

// Opt the osa-seo/* abilities into WooCommerce's official MCP server.
require_once __DIR__ . '/mcp/woocommerce-mcp.php';

// Phase 4 — breadcrumb block (server-rendered; no front-end JS).
add_action( 'init', static function (): void {
	$dir = __DIR__ . '/blocks/breadcrumb';
	if ( is_dir( $dir ) && file_exists( $dir . '/block.json' ) ) {
		register_block_type( $dir );
	}
} );

/*
 * Phase 2 — REST API + WP Abilities (AI/MCP data-plane). Lazy-loaded only in
 * the contexts that use it, so a normal front-end page view never parses any
 * of it (performance budget). require_once is idempotent across hooks.
 */
$ffl_seo_load_service = static function (): void {
	require_once __DIR__ . '/engine/Fields.php';
	require_once __DIR__ . '/engine/Audit.php';
	require_once __DIR__ . '/engine/ChangeLog.php';
	require_once __DIR__ . '/engine/Service.php';
};

$ffl_seo_db = static function (): void {
	require_once __DIR__ . '/db/install.php';
	ffl_seo_install_db();
};
add_action( 'admin_init', $ffl_seo_db );
add_action( 'rest_api_init', $ffl_seo_db );
add_action( 'cli_init', $ffl_seo_db );

// WP-CLI commands — loaded only under WP-CLI, so a page view never parses them.
add_action( 'cli_init', static function (): void {
	require_once __DIR__ . '/cli.php';
} );

// REST controllers — only on REST requests.
add_action( 'rest_api_init', static function () use ( $ffl_seo_load_service ): void {
	$ffl_seo_load_service();
	require_once __DIR__ . '/rest/Controllers.php';
	\FflCore\SEO\Rest\Controllers::register();
} );

// Phase 3 — block-editor sidebar (admin-only, never on front-end).
if ( is_admin() ) {
	$ffl_seo_load_service(); // Fields/Audit/ChangeLog/Service — the dashboard audits via Service.
	require_once __DIR__ . '/admin/Icons.php';
	require_once __DIR__ . '/admin/Admin_Assets.php';
	require_once __DIR__ . '/admin/Settings_Fields.php';
	require_once __DIR__ . '/admin/Settings_Page.php';
	require_once __DIR__ . '/admin/Dashboard_Page.php';
	require_once __DIR__ . '/admin/Editor_Assets.php';
	require_once __DIR__ . '/admin/Redirects_Page.php';
	\FflCore\SEO\Admin\Admin_Assets::register();
	\FflCore\SEO\Admin\Settings_Page::register();
	\FflCore\SEO\Admin\Dashboard_Page::register();
	\FflCore\SEO\Admin\Editor_Assets::register();
	\FflCore\SEO\Admin\Redirects_Page::register();
}

// WP Abilities (MCP): category first (its own hook), then the abilities.
add_action( 'wp_abilities_api_categories_init', static function (): void {
	require_once __DIR__ . '/abilities/register.php';
	\FflCore\SEO\Abilities\ffl_seo_register_category();
} );
add_action( 'wp_abilities_api_init', static function () use ( $ffl_seo_load_service ): void {
	$ffl_seo_load_service();
	require_once __DIR__ . '/abilities/register.php';
	\FflCore\SEO\Abilities\ffl_seo_register_abilities();
} );
