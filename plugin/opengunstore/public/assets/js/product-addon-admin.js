/**
 * Repeatable add-on rows on the Edit Product "Add-ons" panel. Mirrors the
 * catalog-filter axes editor: clone the <template> row with a unique index,
 * append it, and remove a row on demand. Removed rows simply aren't posted;
 * the server-side sanitiser drops nameless rows.
 */
( function ( $ ) {
	'use strict';

	var $table = $( '#ffl-addons-table' );
	if ( ! $table.length ) {
		return;
	}
	var $body     = $table.find( 'tbody' );
	var nextIndex = $body.find( 'tr' ).length + 1;

	$( '#ffl-addon-add-btn' ).on( 'click', function () {
		var tmpl = $( '#ffl-addon-row-tmpl' ).html();
		if ( ! tmpl ) {
			return;
		}
		var html = tmpl.replace( /__INDEX__/g, 'new' + nextIndex );
		nextIndex++;
		var $row = $( html );
		$body.append( $row );
		$row.find( 'input[name$="[name]"]' ).trigger( 'focus' );
	} );

	$body.on( 'click', '.ffl-addon-remove', function () {
		$( this ).closest( 'tr' ).remove();
	} );
} )( jQuery );
