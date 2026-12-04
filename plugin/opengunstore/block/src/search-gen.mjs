/**
 * Stale-answer rule for the FFL search. Pure and dependency-free so node
 * --test covers it (see plugin/tests/js/search-gen.test.mjs).
 *
 * The page-level generation is bumped by every search, mount, pick, lane
 * switch and FFL # edit — in ANY widget instance, because frontend.js never
 * unmounts a leaked old root. Each instance also remembers its own lookup in
 * flight (0 once it ends or this instance supersedes it).
 *
 * @param {number} gen     The generation the answer was requested under.
 * @param {number} pageGen The page-level generation now.
 * @param {number} mine    This instance's lookup in flight, or 0.
 * @return {'apply'|'reset'|'drop'} apply the answer; drop it but end this
 *         instance's "Searching…" (another instance superseded it, so nothing
 *         here reset it); or drop it silently (this instance already did).
 */
export function answerFate( gen, pageGen, mine ) {
	if ( gen === pageGen ) {
		return 'apply';
	}
	return gen === mine ? 'reset' : 'drop';
}
