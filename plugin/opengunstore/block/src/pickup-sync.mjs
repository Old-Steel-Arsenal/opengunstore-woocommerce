/**
 * Pure decision helpers for syncing the in-store pickup checkbox with the
 * WooCommerce block checkout's Ship/Pickup toggle (wc/store/checkout
 * prefersCollection). Dependency-free so node --test covers them (see
 * plugin/tests/js/pickup-sync.test.mjs).
 */

/**
 * Whether the cart can be collected: EVERY package offers at least one rate
 * whose method_id is one of Woo's collectable methods — the same `every`
 * semantics as core's useShippingData isCollectable, which gates the
 * Ship/Pickup toggle. One deliberate deviation: core's every() on an empty
 * rates array is true; here it is false, because a pickup checkbox with no
 * rates loaded yet is meaningless and the stricter answer is the safe one.
 *
 * @param {Array<{shipping_rates?: Array<{method_id?: string}>}>} shippingRates
 *        Packages from wc/store/cart getShippingRates().
 * @param {string[]} collectableMethodIds wcSettings collectableMethodIds.
 * @return {boolean} True when every package has a collectable rate.
 */
export function cartIsCollectable( shippingRates, collectableMethodIds ) {
	if (
		! Array.isArray( shippingRates ) ||
		shippingRates.length === 0 ||
		! Array.isArray( collectableMethodIds )
	) {
		return false;
	}
	return shippingRates.every(
		( pkg ) =>
			Array.isArray( pkg?.shipping_rates ) &&
			pkg.shipping_rates.some( ( rate ) =>
				collectableMethodIds.includes( rate?.method_id )
			)
	);
}

/**
 * Whether every rate in every package is collectable — i.e. there is no
 * shipping rate to fall back to. Mirrors the predicate in the core toggle's
 * Ship branch, which clears the rate selection in exactly that case.
 * Malformed input answers false so the caller simply skips the clearing.
 *
 * @param {Array<{shipping_rates?: Array<{method_id?: string}>}>} shippingRates
 *        Packages from wc/store/cart getShippingRates().
 * @param {string[]} collectableMethodIds wcSettings collectableMethodIds.
 * @return {boolean} True when no non-collectable rate exists.
 */
export function allRatesCollectable( shippingRates, collectableMethodIds ) {
	if (
		! Array.isArray( shippingRates ) ||
		! Array.isArray( collectableMethodIds )
	) {
		return false;
	}
	return ! shippingRates.some(
		( pkg ) =>
			Array.isArray( pkg?.shipping_rates ) &&
			pkg.shipping_rates.some(
				( rate ) => ! collectableMethodIds.includes( rate?.method_id )
			)
	);
}

/**
 * One-directional sync decision shared by both halves of the two-way binding:
 * what should the follower become to match the source — or null when they
 * already agree (the null answer is what keeps the binding from looping).
 *
 * @param {boolean} source   The side that just changed.
 * @param {boolean} follower The side that has to catch up.
 * @return {boolean|null} New follower value, or null for no-op.
 */
export function syncTarget( source, follower ) {
	return source === follower ? null : source;
}

/**
 * What the store→checkbox sync effect should do when prefersCollection (or
 * the offer gate) changes:
 * - 'rollback'  gate closed while the box is ticked — undo the selection;
 * - 'ignore'    our own cart pushes are in flight, so this change is (on
 *               Woo ≥11) the store echoing our response's stale rates
 *               snapshot, not the shopper;
 * - boolean     genuine change — apply this value to the checkbox;
 * - null        nothing to do.
 *
 * @param {Object}  s                   Current state.
 * @param {boolean} s.offerPickup       Whether the pickup offer gate is open.
 * @param {boolean} s.inStore           Current checkbox state.
 * @param {boolean} s.prefersCollection Store's Ship/Pickup value.
 * @param {number}  s.pendingPushes     In-flight FFL cart pushes.
 * @return {'rollback'|'ignore'|boolean|null} Action for the effect.
 */
export function syncDecision( {
	offerPickup,
	inStore,
	prefersCollection,
	pendingPushes,
} ) {
	if ( ! offerPickup ) {
		return inStore ? 'rollback' : null;
	}
	if ( pendingPushes > 0 ) {
		return 'ignore';
	}
	return syncTarget( prefersCollection, inStore );
}
