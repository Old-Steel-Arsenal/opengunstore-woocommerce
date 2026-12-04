/**
 * Pure helpers behind the Settings save bar and its Undo. No WordPress here,
 * so plugin/tests/js can import them directly.
 *
 * A "draft" is the server's `values` with every write-only secret added as an
 * empty field (secrets are never read back, so blank means "unchanged").
 */

/** Write-only fields: [ setting key, sub-field or null for the whole value ]. */
export const SECRET_FIELDS = [
	[ 'ffl_core_api_hmac_secret', null ],
	[ 'ffl_core_dropship_pos', 'api_key' ],
	[ 'ffl_core_dropship_pos', 'api_secret' ],
	[ 'ffl_core_dropship_pos', 'webhook_secret' ],
];

const isObject = ( v ) => v !== null && typeof v === 'object' && ! Array.isArray( v );

export function isEqual( a, b ) {
	if ( a === b ) {
		return true;
	}
	if ( isObject( a ) && isObject( b ) ) {
		const keys = new Set( [ ...Object.keys( a ), ...Object.keys( b ) ] );
		for ( const k of keys ) {
			if ( ! isEqual( a[ k ], b[ k ] ) ) {
				return false;
			}
		}
		return true;
	}
	return false;
}

/** The draft for a GET /admin/settings payload. */
export function buildDraft( values ) {
	const draft = { ...values, ffl_core_api_hmac_secret: '' };
	draft.ffl_core_dropship_pos = {
		...( values.ffl_core_dropship_pos || {} ),
		api_key: '',
		api_secret: '',
		webhook_secret: '',
	};
	return draft;
}

/** Top-level keys whose draft differs from what was loaded. */
export function dirtyKeys( initial, draft ) {
	return Object.keys( draft ).filter( ( k ) => ! isEqual( initial[ k ], draft[ k ] ) );
}

/**
 * What to POST: each changed key; for an object, only its changed fields (the
 * server merges them over what is stored).
 */
export function changedValues( initial, draft ) {
	const out = {};
	for ( const key of dirtyKeys( initial, draft ) ) {
		const was = initial[ key ];
		const now = draft[ key ];
		if ( isObject( was ) && isObject( now ) ) {
			const part = {};
			for ( const f of Object.keys( now ) ) {
				if ( ! isEqual( was[ f ], now[ f ] ) ) {
					part[ f ] = now[ f ];
				}
			}
			out[ key ] = part;
		} else {
			out[ key ] = now;
		}
	}
	return out;
}

function isSecret( key, field ) {
	return SECRET_FIELDS.some( ( [ k, f ] ) => k === key && ( f === null || f === field ) );
}

/**
 * What to POST to put back what a save changed: the earlier value of every
 * field that was sent. A secret cannot be put back (it was never read), so it
 * is left out, and `complete` says whether anything was.
 */
export function undoValues( before, sent ) {
	const values = {};
	let complete = true;
	for ( const [ key, value ] of Object.entries( sent ) ) {
		if ( isObject( value ) && isObject( before[ key ] ) ) {
			const part = {};
			for ( const f of Object.keys( value ) ) {
				if ( isSecret( key, f ) ) {
					complete = false;
				} else {
					part[ f ] = before[ key ][ f ];
				}
			}
			if ( Object.keys( part ).length ) {
				values[ key ] = part;
			}
		} else if ( isSecret( key, null ) ) {
			complete = false;
		} else {
			values[ key ] = before[ key ];
		}
	}
	return { values, complete };
}

/**
 * After an Undo: the loaded state is the server's, and the draft takes the
 * server's value only for the keys that were undone, so an edit made in the
 * meantime is not thrown away.
 */
export function applyUndone( draft, serverDraft, undoneKeys ) {
	const next = { ...draft };
	for ( const k of undoneKeys ) {
		next[ k ] = serverDraft[ k ];
	}
	return next;
}

/** Home: how old the FFL list is, as a tone. */
export function listTone( ageDays ) {
	if ( ageDays === null || ageDays === undefined ) {
		return 'neutral';
	}
	return ageDays > 60 ? 'warning' : 'success';
}

/** Home: the Needs attention rows worth showing (a zero count has no row). */
export function attentionRows( attention ) {
	return [ 'no_ffl', 'serials', 'copy' ]
		.filter( ( kind ) => attention && attention[ kind ] && attention[ kind ].count > 0 )
		.map( ( kind ) => ( { kind, ...attention[ kind ] } ) );
}
