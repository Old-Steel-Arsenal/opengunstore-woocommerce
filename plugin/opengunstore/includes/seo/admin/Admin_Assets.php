<?php
/**
 * Enqueues the "Gunmetal & Brass" stylesheet, script, and web fonts for the
 * three SEO admin pages only (SEO Health, SEO Settings, Redirects).
 *
 * Loading is gated on the current screen id so no other wp-admin page pays for
 * these assets.
 *
 * @package FflCore\SEO\Admin
 */

declare( strict_types=1 );

namespace FflCore\SEO\Admin;

defined( 'ABSPATH' ) || exit;

final class Admin_Assets {

	private const HANDLE = 'ffl-seo-admin';
	private const FONTS  = 'ffl-seo-fonts';

	private const FONTS_URL = 'https://fonts.googleapis.com/css2?family=Hanken+Grotesk:wght@400;500;600;700;800&family=Oswald:wght@400;500;600;700&family=IBM+Plex+Mono:wght@400;500;600&display=swap';

	// ── Bootstrap ───────────────────────────────────────────────────────────────

	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Enqueue assets only on the plugin's SEO admin screens.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( ! self::is_seo_screen( $hook_suffix ) ) {
			return;
		}

		$base = FFL_CORE_URL . 'includes/seo/admin/assets/';
		$dir  = FFL_CORE_DIR . 'includes/seo/admin/assets/';

		wp_enqueue_style( self::FONTS, self::FONTS_URL, array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion

		$css_ver = file_exists( $dir . 'seo-admin.css' ) ? (string) filemtime( $dir . 'seo-admin.css' ) : '1';
		wp_enqueue_style( self::HANDLE, $base . 'seo-admin.css', array( self::FONTS ), $css_ver );

		$js_ver = file_exists( $dir . 'seo-admin.js' ) ? (string) filemtime( $dir . 'seo-admin.js' ) : '1';
		wp_enqueue_script( self::HANDLE, $base . 'seo-admin.js', array(), $js_ver, true );
	}

	/**
	 * True when the current admin page is one of the SEO module pages.
	 *
	 * Matches on the page hook suffix (which embeds the page slug) and falls back
	 * to the current screen id — both contain the 'ffl-seo-' slug prefix.
	 */
	private static function is_seo_screen( string $hook_suffix ): bool {
		if ( str_contains( $hook_suffix, 'ffl-seo-' ) ) {
			return true;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen instanceof \WP_Screen && str_contains( (string) $screen->id, 'ffl-seo-' );
	}
}
