/**
 * Unit tests for the block-checkout mount gate.
 *
 * The FFL selector must only mount on block checkout when the cart contains a
 * product flagged "Requires FFL Shipment" (exposed to JS as
 * window.fflCoreBlockConfig.cartMeta.hasFirearm). Run with:
 *
 *   node --test plugin/tests/js/should-mount.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { cartRequiresFfl } from '../../opengunstore/block/src/should-mount.mjs';

test( 'mounts when the cart has a firearm', () => {
	assert.equal( cartRequiresFfl( { cartMeta: { hasFirearm: true } } ), true );
} );

test( 'does not mount when the cart has no firearm', () => {
	assert.equal(
		cartRequiresFfl( { cartMeta: { hasFirearm: false, hasNonFirearm: true } } ),
		false
	);
} );

test( 'does not mount when cartMeta is absent', () => {
	assert.equal( cartRequiresFfl( {} ), false );
} );

test( 'does not mount when config is missing', () => {
	assert.equal( cartRequiresFfl( undefined ), false );
	assert.equal( cartRequiresFfl( null ), false );
} );

test( 'does not mount when hasFirearm key is absent', () => {
	assert.equal( cartRequiresFfl( { cartMeta: { hasNonFirearm: true } } ), false );
} );
