/**
 * Thin wrapper around the WP admin-ajax FFL search endpoint.
 * HMAC signing happens server-side in AjaxHandler::handle_search;
 * the browser only talks to admin-ajax with the WP nonce.
 */

export async function searchFfls( { zip, radiusMiles, name, licenseNumber } ) {
	const cfg = window.fflCoreBlockConfig || {};
	const formData = new FormData();
	formData.append( 'action', cfg.action || 'ffl_core_search' );
	formData.append( '_nonce', cfg.nonce || '' );
	if ( licenseNumber ) {
		// Exact lookup: the server ignores ZIP, radius and name.
		formData.append( 'license_number', licenseNumber );
	} else {
		formData.append( 'zip', zip );
		formData.append( 'radius_miles', String( radiusMiles ) );
		if ( name ) {
			formData.append( 'name', name );
		}
	}

	const res = await fetch( cfg.ajaxUrl, {
		method: 'POST',
		body: formData,
		credentials: 'same-origin',
	} );
	const json = await res.json();
	if ( ! json.success ) {
		const msg =
			json.data && json.data.message ? json.data.message : 'Search failed';
		throw new Error( msg );
	}
	return json.data;
}
