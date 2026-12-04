<?php
/**
 * Double for WooCommerce Blocks' IntegrationInterface, so BlockIntegration can
 * be loaded without WooCommerce. Own file because it is namespaced (see
 * shipstation-order-util.php).
 */

declare( strict_types=1 );

namespace Automattic\WooCommerce\Blocks\Integrations;

if ( ! interface_exists( '\Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface' ) ) {
	interface IntegrationInterface {}
}
