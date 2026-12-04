/**
 * Decide whether the block-checkout FFL selector should mount.
 *
 * The selector must only appear when the cart contains at least one product
 * flagged "Requires FFL Shipment". The server computes that flag per request in
 * BlockIntegration::compute_cart_meta() and exposes it to the page as
 * window.fflCoreBlockConfig.cartMeta.hasFirearm. Pure + dependency-free so it
 * can be unit-tested in isolation (see plugin/tests/js/should-mount.test.mjs).
 *
 * @param {{cartMeta?: {hasFirearm?: boolean}}} [config] Runtime config snapshot.
 * @return {boolean} True when an FFL is required for the current cart.
 */
export function cartRequiresFfl( config ) {
	return Boolean( config && config.cartMeta && config.cartMeta.hasFirearm );
}
