<?php
/**
 * Plugin Name: OpenGunstore
 * Plugin URI: https://github.com/Old-Steel-Arsenal/opengunstore-woocommerce
 * Description: FFL dealer search at checkout, split shipping for mixed carts, signed FFL copies and per-firearm serial numbers for WooCommerce.
 * Version: 1.3.2
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * Author: Anji
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: opengunstore
 * Domain Path: /languages
 * Requires Plugins: woocommerce
 * Update URI: https://github.com/Old-Steel-Arsenal/opengunstore-woocommerce
 *
 * @package FflCore
 */

defined( 'ABSPATH' ) || exit;

// The same plugin under its old directory (ffl-core/) loaded first: both copies
// declare the same classes and hooks, so this one stays out until the old one is
// deactivated. Nothing below runs, not even the activation hook.
if ( defined( 'FFL_CORE_FILE' ) ) {
	add_action(
		'admin_notices',
		static function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>' . esc_html__( 'OpenGunstore is not running while the old FFL Core plugin is active. Deactivate FFL Core.', 'opengunstore' ) . '</p></div>';
		}
	);
	return;
}

define( 'FFL_CORE_VERSION', '1.3.2' );
define( 'FFL_CORE_FILE', __FILE__ );
define( 'FFL_CORE_DIR', plugin_dir_path( __FILE__ ) );
define( 'FFL_CORE_URL', plugin_dir_url( __FILE__ ) );

// HPOS compatibility declaration.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				__FILE__,
				true
			);
		}
	}
);

require_once FFL_CORE_DIR . 'includes/class-ffl-core-plugin.php';
require_once FFL_CORE_DIR . 'includes/class-updater.php';

// Top-level activation hook (per skill: never nest in another hook).
register_activation_hook(
	__FILE__,
	array( '\\FflCore\\Plugin', 'activate' )
);

register_deactivation_hook(
	__FILE__,
	array( '\\FflCore\\Plugin', 'deactivate' )
);

// Updates come from the plugin's GitHub releases, with or without WooCommerce.
\FflCore\Updater::register( plugin_basename( __FILE__ ), FFL_CORE_VERSION );

// Boot on plugins_loaded so WooCommerce classes are available.
add_action(
	'plugins_loaded',
	function () {
		\FflCore\Plugin::instance()->boot();
	},
	20
);
