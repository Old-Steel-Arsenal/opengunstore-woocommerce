<?php
/**
 * Filter module bootstrap.
 *
 * Loaded from FflCore\Plugin::boot. Owns the catalog filter sidebar +
 * toolbar blocks, the pa_condition / pa_era / pa_action / pa_caliber
 * WC attribute migration, the Catalog Details admin annotations,
 * and the two-way Select2 sync. PHP function/constant prefix is
 * `fcpf_*` / `FCPF_*` (independent of `FFL_CORE_*` and `\FflCore\`
 * namespaces in the rest of the plugin).
 *
 * @package FflCore
 */
defined( 'ABSPATH' ) || exit;

define( 'FCPF_VERSION', FFL_CORE_VERSION );
define( 'FCPF_FILE',    __FILE__ );
define( 'FCPF_DIR',     __DIR__ . '/' );
define( 'FCPF_URL',     FFL_CORE_URL . 'includes/filter/' );

require_once FCPF_DIR . 'activation.php';
require_once FCPF_DIR . 'attribute-migration.php';
require_once FCPF_DIR . 'condition-migration.php';
require_once FCPF_DIR . 'query.php';
require_once FCPF_DIR . 'helpers.php';
require_once FCPF_DIR . 'compat.php';
require_once FCPF_DIR . 'admin-columns.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once FCPF_DIR . 'cli.php';
}

// Sites updated by file deploy never fire the activation hook, so the one-time
// In Stock axis backfill re-checks itself here (no-op once its flag is set).
add_action( 'admin_init', 'fcpf_ensure_instock_axis' );

add_action(
	'init',
	static function () {
		foreach ( [ 'product-filter-sidebar', 'product-filter-toolbar' ] as $block ) {
			$path = FCPF_DIR . 'blocks/' . $block;
			if ( is_dir( $path ) && file_exists( $path . '/block.json' ) ) {
				register_block_type( $path );
			}
		}
	},
	20
);
