/**
 * Pieces every view uses: the boot data, REST calls, a status pill, and the
 * bottom-right snackbars.
 */
import apiFetch from '@wordpress/api-fetch';
import { useCallback, useState } from '@wordpress/element';
import { SnackbarList } from '@wordpress/components';

export const boot = window.opengunstoreAdmin || {};

const BASE = '/opengunstore/v1/admin';

export const api = {
	get: ( path ) => apiFetch( { path: BASE + path } ),
	post: ( path, data ) => apiFetch( { path: BASE + path, method: 'POST', data } ),
};

/** The message an apiFetch rejection carries. */
export const errorMessage = ( e ) => ( e && e.message ) || String( e );

/** A short status with a coloured dot. tone: success | warning | error | neutral. */
export function Pill( { tone = 'neutral', children } ) {
	return <span className={ `ogs-pill ogs-pill--${ tone }` }>{ children }</span>;
}

/** Snackbars (bottom right). notify( text, { actions } ). */
export function useSnackbars() {
	const [ notices, setNotices ] = useState( [] );
	const notify = useCallback( ( content, options = {} ) => {
		const id = String( Date.now() + Math.random() );
		setNotices( ( list ) => [ ...list.slice( -2 ), { id, content, spokenMessage: content, actions: options.actions || [] } ] );
	}, [] );
	const remove = useCallback( ( id ) => setNotices( ( list ) => list.filter( ( n ) => n.id !== id ) ), [] );
	const view = (
		<div className="ogs-snackbars">
			<SnackbarList notices={ notices } onRemove={ remove } />
		</div>
	);
	return { notify, view };
}
