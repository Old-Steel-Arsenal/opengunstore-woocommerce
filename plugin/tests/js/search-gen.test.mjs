/**
 * The FFL search's stale-answer rule. Run with:
 *
 *   node --test plugin/tests/js/search-gen.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { answerFate } from '../../opengunstore/block/src/search-gen.mjs';

test( 'an answer nobody superseded is applied', () => {
	assert.equal( answerFate( 7, 7, 7 ), 'apply' );
} );

test( 'superseded by another instance: drop it, but end the spinner here', () => {
	// A leaked old root's lane switch bumped the page generation; nothing in
	// this instance reset its "Searching…", so the answer has to.
	assert.equal( answerFate( 7, 8, 7 ), 'reset' );
} );

test( 'superseded by this instance: drop it, the superseder already reset', () => {
	// A pick, lane switch or FFL # edit here cleared `mine` and the spinner;
	// the late answer must not repaint, auto-select, or clear the new status.
	assert.equal( answerFate( 7, 8, 0 ), 'drop' );
} );
