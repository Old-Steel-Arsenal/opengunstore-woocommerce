<?php
/**
 * Enqueues the React editor-sidebar bundle for the SEO panel.
 *
 * The bundle is built with wp-scripts from `includes/seo/editor/src/index.js`
 * and outputs `includes/seo/editor/build/index.js` + `index.asset.php`.
 *
 * @package FflCore\SEO\Admin
 */

declare( strict_types=1 );

namespace FflCore\SEO\Admin;

defined( 'ABSPATH' ) || exit;

final class Editor_Assets {

	// ── Bootstrap ─────────────────────────────────────────────────────────────

	public static function register(): void {
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue' ) );
	}

	// ── Enqueue ───────────────────────────────────────────────────────────────

	/** Brand web fonts (Hanken Grotesk / Oswald / IBM Plex Mono). */
	private const FONTS_URL = 'https://fonts.googleapis.com/css2?family=Hanken+Grotesk:wght@400;500;600;700&family=Oswald:wght@400;500;600;700&family=IBM+Plex+Mono:wght@400;500;600&display=swap';

	public static function enqueue(): void {
		$asset_file = FFL_CORE_DIR . 'includes/seo/editor/build/index.asset.php';

		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;

		// Brand fonts for the SEO panel (renders in the editor's parent document).
		wp_enqueue_style( 'ffl-seo-fonts', self::FONTS_URL, array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion

		wp_enqueue_script(
			'ffl-seo-editor',
			FFL_CORE_URL . 'includes/seo/editor/build/index.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		$css_file = FFL_CORE_DIR . 'includes/seo/editor/build/index.css';
		if ( file_exists( $css_file ) ) {
			wp_enqueue_style(
				'ffl-seo-editor',
				FFL_CORE_URL . 'includes/seo/editor/build/index.css',
				array(),
				$asset['version']
			);
		}
	}
}
