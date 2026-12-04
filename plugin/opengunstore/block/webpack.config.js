/**
 * Custom webpack config for the OpenGunstore checkout block.
 *
 * Extends `@wordpress/scripts` defaults with externals for WooCommerce Blocks
 * packages that aren't published on npm but ARE registered globally by WC at
 * runtime (loaded via PHP wp_enqueue_script handles).
 */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const DependencyExtractionWebpackPlugin = require( '@wordpress/dependency-extraction-webpack-plugin' );

// Map import paths -> { global window object, WP script handle }.
// These match the globals/handles WooCommerce registers in Block-based Checkout.
const wcExternals = {
	'@woocommerce/blocks-checkout': {
		root: [ 'wc', 'blocksCheckout' ],
		handle: 'wc-blocks-checkout',
	},
	'@woocommerce/settings': {
		root: [ 'wc', 'wcSettings' ],
		handle: 'wc-settings',
	},
};

function requestToExternal( request ) {
	if ( wcExternals[ request ] ) {
		return wcExternals[ request ].root;
	}
}

function requestToHandle( request ) {
	if ( wcExternals[ request ] ) {
		return wcExternals[ request ].handle;
	}
}

module.exports = {
	...defaultConfig,
	plugins: [
		// Replace the default DependencyExtractionWebpackPlugin with one that
		// also knows about WooCommerce externals. Keep all other default plugins.
		...defaultConfig.plugins.filter(
			( p ) => p.constructor.name !== 'DependencyExtractionWebpackPlugin'
		),
		new DependencyExtractionWebpackPlugin( {
			requestToExternal,
			requestToHandle,
		} ),
	],
};
