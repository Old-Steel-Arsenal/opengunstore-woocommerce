/**
 * The Settings page's save bar and Undo, and two Home decisions. Run with:
 *
 *   node --test plugin/tests/js/admin-form-state.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
	buildDraft,
	dirtyKeys,
	changedValues,
	undoValues,
	applyUndone,
	listTone,
	attentionRows,
} from '../../opengunstore/admin/app/src/form-state.mjs';

const loaded = () =>
	buildDraft( {
		store: { name: 'Shop', legal_name: 'Shop LLC', phone: '', email: '' },
		ffl_core_cr_transfer_enabled: false,
		ffl_core_api_endpoint: 'https://api.test',
		ffl_core_dropship_pos: { base_url: 'https://pos.test' },
	} );

test( 'a fresh draft is clean, and secrets start blank', () => {
	const d = loaded();
	assert.deepEqual( dirtyKeys( d, loaded() ), [] );
	assert.equal( d.ffl_core_api_hmac_secret, '' );
	assert.deepEqual( d.ffl_core_dropship_pos, { base_url: 'https://pos.test', api_key: '', api_secret: '', webhook_secret: '' } );
} );

test( 'editing back to the loaded value is clean again', () => {
	const initial = loaded();
	const draft = { ...initial, store: { ...initial.store, name: 'Other' } };
	assert.deepEqual( dirtyKeys( initial, draft ), [ 'store' ] );
	draft.store = { ...draft.store, name: 'Shop' };
	assert.deepEqual( dirtyKeys( initial, draft ), [] );
} );

test( 'only changed keys, and only the changed fields of an object, are posted', () => {
	const initial = loaded();
	const draft = {
		...initial,
		store: { ...initial.store, phone: '555' },
		ffl_core_cr_transfer_enabled: true,
		ffl_core_dropship_pos: { ...initial.ffl_core_dropship_pos, api_key: 'NEWKEY' },
	};
	assert.deepEqual( changedValues( initial, draft ), {
		store: { phone: '555' },
		ffl_core_cr_transfer_enabled: true,
		ffl_core_dropship_pos: { api_key: 'NEWKEY' },
	} );
} );

test( 'undo posts the earlier value of every sent field', () => {
	const before = loaded();
	const sent = { store: { phone: '555' }, ffl_core_cr_transfer_enabled: true, ffl_core_api_endpoint: 'https://x.test' };
	assert.deepEqual( undoValues( before, sent ), {
		values: { store: { phone: '' }, ffl_core_cr_transfer_enabled: false, ffl_core_api_endpoint: 'https://api.test' },
		complete: true,
	} );
} );

test( 'a secret cannot be undone: it is left out and the undo is marked incomplete', () => {
	const before = loaded();
	const onlySecret = undoValues( before, { ffl_core_api_hmac_secret: 'k'.repeat( 20 ) } );
	assert.deepEqual( onlySecret, { values: {}, complete: false } );

	const mixed = undoValues( before, { ffl_core_dropship_pos: { base_url: 'https://new.test', api_secret: 'S' } } );
	assert.deepEqual( mixed, { values: { ffl_core_dropship_pos: { base_url: 'https://pos.test' } }, complete: false } );
} );

test( 'after an undo, an edit made meanwhile to another key survives', () => {
	const server = loaded();
	const draft = { ...server, ffl_core_cr_transfer_enabled: true, store: { ...server.store, phone: '777' } };
	const next = applyUndone( draft, server, [ 'ffl_core_cr_transfer_enabled' ] );
	assert.equal( next.ffl_core_cr_transfer_enabled, false );
	assert.equal( next.store.phone, '777' );
} );

test( 'the FFL list turns to a warning after 60 days', () => {
	assert.equal( listTone( 60 ), 'success' );
	assert.equal( listTone( 61 ), 'warning' );
	assert.equal( listTone( null ), 'neutral' );
} );

test( 'needs-attention rows skip zero counts, in a fixed order', () => {
	const rows = attentionRows( {
		copy: { count: 2, url: 'c' },
		no_ffl: { count: 1, url: 'a' },
		serials: { count: 0, url: 'b' },
	} );
	assert.deepEqual( rows.map( ( r ) => r.kind ), [ 'no_ffl', 'copy' ] );
	assert.deepEqual( attentionRows( { no_ffl: { count: 0 }, serials: { count: 0 }, copy: { count: 0 } } ), [] );
} );
