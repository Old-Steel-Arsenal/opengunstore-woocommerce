/**
 * Unit tests for the in-store-pickup ↔ Ship/Pickup-toggle sync helpers.
 * Run with:
 *
 *   node --test plugin/tests/js/pickup-sync.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
	allRatesCollectable,
	cartIsCollectable,
	syncDecision,
	syncTarget,
} from '../../opengunstore/block/src/pickup-sync.mjs';

const COLLECTABLE = [ 'local_pickup', 'pickup_location' ];
const pkg = ( ...methodIds ) => ( {
	shipping_rates: methodIds.map( ( m ) => ( { method_id: m } ) ),
} );

test( 'collectable when every package offers a pickup rate', () => {
	const rates = [
		pkg( 'flat_rate', 'pickup_location' ),
		pkg( 'pickup_location' ),
	];
	assert.equal( cartIsCollectable( rates, COLLECTABLE ), true );
} );

test( 'NOT collectable when one package lacks a pickup rate (every, not some)', () => {
	const rates = [ pkg( 'flat_rate', 'pickup_location' ), pkg( 'flat_rate' ) ];
	assert.equal( cartIsCollectable( rates, COLLECTABLE ), false );
} );

test( 'not collectable when only shipping rates exist', () => {
	assert.equal( cartIsCollectable( [ pkg( 'flat_rate' ) ], COLLECTABLE ), false );
} );

test( 'not collectable on empty or malformed input (deliberate deviation from core every([])===true)', () => {
	assert.equal( cartIsCollectable( [], COLLECTABLE ), false );
	assert.equal( cartIsCollectable( undefined, COLLECTABLE ), false );
	assert.equal( cartIsCollectable( [ {} ], COLLECTABLE ), false );
	assert.equal( cartIsCollectable( [ { shipping_rates: [ {} ] } ], COLLECTABLE ), false );
	assert.equal( cartIsCollectable( [ pkg( 'pickup_location' ) ], undefined ), false );
} );

test( 'allRatesCollectable true only when no shipping rate exists anywhere', () => {
	assert.equal(
		allRatesCollectable( [ pkg( 'pickup_location' ), pkg( 'local_pickup' ) ], COLLECTABLE ),
		true
	);
	assert.equal(
		allRatesCollectable( [ pkg( 'pickup_location', 'flat_rate' ) ], COLLECTABLE ),
		false
	);
	// Mirrors core: an empty rates array has no non-collectable rate.
	assert.equal( allRatesCollectable( [], COLLECTABLE ), true );
	// Malformed input answers false so the caller skips the rate clearing.
	assert.equal( allRatesCollectable( undefined, COLLECTABLE ), false );
	assert.equal( allRatesCollectable( [ pkg( 'pickup_location' ) ], undefined ), false );
} );

test( 'syncTarget returns the new follower value when the sides disagree', () => {
	assert.equal( syncTarget( true, false ), true );
	assert.equal( syncTarget( false, true ), false );
} );

test( 'syncTarget is null when already in sync (loop breaker)', () => {
	assert.equal( syncTarget( true, true ), null );
	assert.equal( syncTarget( false, false ), null );
} );

test( 'syncDecision: gate closed → rollback only when the box is ticked', () => {
	assert.equal(
		syncDecision( { offerPickup: false, inStore: true, prefersCollection: true, pendingPushes: 0 } ),
		'rollback'
	);
	assert.equal(
		syncDecision( { offerPickup: false, inStore: false, prefersCollection: true, pendingPushes: 0 } ),
		null
	);
} );

test( 'syncDecision: in-flight pushes → prefersCollection changes are echoes', () => {
	assert.equal(
		syncDecision( { offerPickup: true, inStore: false, prefersCollection: true, pendingPushes: 1 } ),
		'ignore'
	);
	assert.equal(
		syncDecision( { offerPickup: true, inStore: true, prefersCollection: false, pendingPushes: 2 } ),
		'ignore'
	);
} );

test( 'syncDecision: quiet and disagreeing → apply the store value', () => {
	assert.equal(
		syncDecision( { offerPickup: true, inStore: false, prefersCollection: true, pendingPushes: 0 } ),
		true
	);
	assert.equal(
		syncDecision( { offerPickup: true, inStore: true, prefersCollection: false, pendingPushes: 0 } ),
		false
	);
} );

test( 'syncDecision: quiet and in sync → nothing to do', () => {
	assert.equal(
		syncDecision( { offerPickup: true, inStore: true, prefersCollection: true, pendingPushes: 0 } ),
		null
	);
	assert.equal(
		syncDecision( { offerPickup: true, inStore: false, prefersCollection: false, pendingPushes: 0 } ),
		null
	);
} );
