/**
 * OpenGunstore — frontend widget.
 *
 * Posts to admin-ajax.php (action ffl_core_search) with the localized nonce,
 * renders results, and fills hidden checkout inputs on selection so the FFL
 * fields POST with the checkout form.
 */
( function ( $ ) {
	'use strict';

	function status( msg, isError ) {
		$( '#ffl-core-status' )
			.text( msg )
			.css( 'color', isError ? '#a00' : '#0a0' );
	}

	function escapeHtml( s ) {
		return ( s == null ? '' : s ).toString()
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' )
			.replace( /'/g, '&#039;' );
	}

	function formatDistance( d ) {
		var n = Number( d );
		return isFinite( n ) ? n.toFixed( 1 ) + ' mi' : '';
	}

	function renderResults( results ) {
		var $list = $( '#ffl-core-results' ).empty();
		if ( ! results.length ) {
			status( 'No FFLs found in that radius.', true );
			return;
		}
		results.forEach( function ( ffl ) {
			var addrLine = [ ffl.premise_city, ffl.premise_state, ffl.premise_zip ]
				.filter( Boolean )
				.join( ', ' );
			var $btn = $( '<button type="button" class="ffl-core-pick"></button>' )
				.data( 'ffl', ffl )
				.html(
					'<strong>' + escapeHtml( ffl.trade_name || ffl.license_name || '(no name)' ) + '</strong>'
					+ '<br>' + escapeHtml( ffl.premise_street || '' )
					+ '<br>' + escapeHtml( addrLine )
					+ '<br><small>' + escapeHtml( ffl.license_number )
					+ ' &middot; ' + escapeHtml( formatDistance( ffl.distance_miles ) ) + '</small>'
				);
			$( '<li class="ffl-core-result"></li>' ).append( $btn ).appendTo( $list );
		} );
		status( results.length + ' FFLs found.', false );
	}

	function fillHiddenFields( ffl ) {
		$( '#ffl-core-license-number' ).val( ffl.license_number || '' );
		$( '#ffl-core-name-hidden' ).val( ffl.license_name || ffl.trade_name || '' );
		$( '#ffl-core-phone' ).val( ffl.voice_phone || '' );
		$( '#ffl-core-premise-street' ).val( ffl.premise_street || '' );
		$( '#ffl-core-premise-city' ).val( ffl.premise_city || '' );
		$( '#ffl-core-premise-state' ).val( ffl.premise_state || '' );
		$( '#ffl-core-premise-zip' ).val( ffl.premise_zip || '' );
		$( '#ffl-core-expiration' ).val( ffl.expiration_date || '' );
	}

	function clearHiddenFields() {
		$( '#ffl-core-license-number, #ffl-core-name-hidden, #ffl-core-phone, '
			+ '#ffl-core-premise-street, #ffl-core-premise-city, #ffl-core-premise-state, '
			+ '#ffl-core-premise-zip, #ffl-core-expiration' ).val( '' );
	}

	function doSearch() {
		var zip    = $.trim( $( '#ffl-core-zip' ).val() );
		var radius = $( '#ffl-core-radius' ).val();
		var name   = $.trim( $( '#ffl-core-name' ).val() );
		if ( ! /^\d{5}$/.test( zip ) ) {
			status( 'Enter a 5-digit ZIP.', true );
			return;
		}
		status( 'Searching…', false );
		$.ajax( {
			url:      fflCoreConfig.ajaxUrl,
			method:   'POST',
			dataType: 'json',
			data: {
				action:       fflCoreConfig.action,
				_nonce:       fflCoreConfig.nonce,
				zip:          zip,
				radius_miles: radius,
				name:         name
			}
		} ).done( function ( resp ) {
			if ( resp && resp.success ) {
				renderResults( ( resp.data && resp.data.results ) || [] );
			} else {
				status( ( resp && resp.data && resp.data.message ) || 'Search failed.', true );
			}
		} ).fail( function ( xhr ) {
			var msg = ( xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message )
				|| xhr.statusText
				|| 'network error';
			status( 'Search failed: ' + msg, true );
		} );
	}

	$( document ).on( 'click', '#ffl-core-search-btn', doSearch );
	$( document ).on( 'keypress', '#ffl-core-zip, #ffl-core-name', function ( e ) {
		if ( 13 === e.which ) {
			e.preventDefault();
			doSearch();
		}
	} );
	$( document ).on( 'click', '.ffl-core-pick', function () {
		var ffl = $( this ).data( 'ffl' );
		if ( ! ffl ) {
			return;
		}
		$( '.ffl-core-result' ).removeClass( 'is-selected' );
		$( this ).closest( '.ffl-core-result' ).addClass( 'is-selected' );
		fillHiddenFields( ffl );
		status( 'Selected: ' + ( ffl.trade_name || ffl.license_name || '' )
			+ ' (' + ( ffl.license_number || '' ) + ')', false );
	} );

	// In-store pickup toggle (only rendered when admin set a store FFL).
	$( document ).on( 'change', '#ffl-core-instore', function () {
		if ( $( this ).is( ':checked' ) ) {
			var license = $( '#ffl-core-instore-license' ).val();
			clearHiddenFields();
			$( '#ffl-core-license-number' ).val( license );
			$( '#ffl-core-name-hidden' ).val( 'In-Store Pickup' );
			$( '.ffl-core-search-row, #ffl-core-results' ).hide();
			$( '.ffl-core-result' ).removeClass( 'is-selected' );
			status( 'Will be picked up in store.', false );
		} else {
			$( '.ffl-core-search-row, #ffl-core-results' ).show();
			clearHiddenFields();
			status( '', false );
		}
	} );

	// Document upload (mirrors React DocumentUpload for the classic shortcode path)
	$( document ).on( 'change', '.ffl-core-doc-input', function () {
		var $input = $( this );
		var docType = $input.data( 'doc-type' );
		var file = this.files && this.files[ 0 ];
		var $status = $input.siblings( '.ffl-core-doc-status' );
		var $error = $( '.ffl-core-doc-error' );
		$error.hide().text( '' );
		if ( ! file ) {
			return;
		}
		$status.text( 'Uploading…' ).css( 'color', '#666' );
		var fd = new FormData();
		fd.append( 'action', 'ffl_core_upload_document' );
		fd.append( '_nonce', fflCoreConfig.nonce );
		fd.append( 'doc_type', docType );
		fd.append( 'file', file );
		$.ajax( {
			url: fflCoreConfig.ajaxUrl,
			method: 'POST',
			data: fd,
			processData: false,
			contentType: false,
		} ).done( function ( resp ) {
			if ( resp && resp.success ) {
				$status.text( '✓ ' + ( resp.data && resp.data.filename ? resp.data.filename : 'uploaded' ) ).css( 'color', '#0a0' );
			} else {
				$status.text( '' );
				$error.text( ( resp && resp.data && resp.data.message ) || 'Upload failed' ).show();
			}
		} ).fail( function ( xhr ) {
			$status.text( '' );
			var msg = ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message ) || xhr.statusText || 'Upload failed';
			$error.text( msg ).show();
		} );
	} );
} )( jQuery );
