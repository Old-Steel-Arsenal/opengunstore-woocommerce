/**
 * C&R (ATF Type 03 — Collector of Curios and Relics) license-number rules for
 * the block checkout.
 *
 * Pure and dependency-free (no @wordpress/*) so it can be unit-tested with
 * `node --test`, exactly like should-mount.mjs. The user-facing COPY for each
 * status lives in FflWidget.jsx, where __() is available; this module only
 * classifies, so the classification can be tested without a DOM or an i18n
 * runtime.
 *
 * ── CONTRACT C2 (spec §4.2.3) — FROZEN ───────────────────────────────────────
 * CR_LICENSE_RE must stay character-for-character identical in four places:
 *
 *   plugin/ffl-core/block/src/cr-license.mjs                    (here)
 *   plugin/ffl-core/includes/class-order-meta.php               OrderMeta::CR_LICENSE_REGEX
 *   ffl_core/ffl_core/compliance/ffl_number.py                  CR_LICENSE_RE   (gunstore-pos)
 *   ffl_core/.../page/pending_dispositions/pending_dispositions.js             (gunstore-pos)
 *
 * Loosening it here without loosening the other three produces orders this site
 * accepts and the POS then refuses to dispose — a firearm stuck mid-transfer,
 * which is the expensive failure this feature exists to avoid. Change it only
 * through the lead.
 */

/** A C&R license: the generic FFL shape with group 4 pinned to the literal `03`. */
export const CR_LICENSE_RE = /^\d-\d{2}-\d{3}-03-[0-9A-Za-z]{2}-\d{5}$/;

/**
 * Any FFL license shape — mirrors OrderMeta::LICENSE_REGEX.
 *
 * Used ONLY to tell "you typed your dealer's number" apart from "you typed
 * gibberish" so the inline hint can point the shopper at the right control.
 * It is never a validation gate on its own.
 */
export const ANY_LICENSE_RE = /^\d-\d{2}-\d{3}-\d{2}-[0-9A-Za-z]{2}-\d{5}$/;

/**
 * Normalize raw input: upper-case and strip ALL whitespace.
 *
 * Deliberately does NOT insert dashes as you type — auto-formatting breaks
 * pasting a number that already has them, which is how most people will enter
 * it (spec §4.2.3).
 *
 * @param {unknown} value Raw field value.
 * @return {string} Normalized candidate.
 */
export function normalizeCrInput( value ) {
	if ( value === null || value === undefined ) {
		return '';
	}
	return String( value ).replace( /\s+/g, '' ).toUpperCase();
}

/**
 * Whether a value is a well-formed Type 03 license number.
 *
 * @param {unknown} value Raw field value (normalized internally).
 * @return {boolean} True only for the frozen C&R shape.
 */
export function isCrLicense( value ) {
	return CR_LICENSE_RE.test( normalizeCrInput( value ) );
}

/**
 * Classify a value for the inline hint under the C&R input.
 *
 * @param {unknown} value Raw field value.
 * @return {'empty'|'ok'|'not_cr'|'bad_format'} Status code; FflWidget maps it to copy.
 */
export function crLicenseStatus( value ) {
	const candidate = normalizeCrInput( value );
	if ( candidate === '' ) {
		return 'empty';
	}
	if ( CR_LICENSE_RE.test( candidate ) ) {
		return 'ok';
	}
	if ( ANY_LICENSE_RE.test( candidate ) ) {
		return 'not_cr';
	}
	return 'bad_format';
}
