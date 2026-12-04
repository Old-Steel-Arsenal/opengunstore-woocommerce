( function ( $ ) {
	'use strict';
	var $table = $( '#fcpf-axes-table' );
	if ( ! $table.length ) { return; }
	var $body = $table.find( 'tbody' );
	var nextIndex = $body.find( 'tr' ).length + 1;

	function renumber() {
		$body.find( 'tr.fcpf-axis-row' ).each( function ( i ) {
			$( this ).find( '.fcpf-position' ).val( i );
		} );
	}

	if ( $.fn.sortable ) {
		$body.sortable( {
			// Grab a row anywhere — the ⠿ column is now a hint, not the only
			// grip. jQuery UI's default `cancel` (input/textarea/button/select)
			// keeps the label field and the checkboxes clickable.
			items: '> tr.fcpf-axis-row',
			axis: 'y',
			cursor: 'move',
			placeholder: 'fcpf-axis-placeholder',
			forcePlaceholderSize: true,
			// A <tr> helper collapses to the grabbed cell's width, which is why
			// dragging used to produce a tiny floating stub. Clone the row and
			// pin each cell to its rendered size so the dragged row still looks
			// like the row; field values are copied because .clone() carries the
			// original attributes, not what the user has typed.
			helper: function ( e, $row ) {
				var $clone = $row.clone();
				$row.children().each( function ( i ) {
					$clone.children().eq( i ).css( {
						width:  $( this ).outerWidth(),
						height: $( this ).outerHeight()
					} );
				} );
				$row.find( 'input' ).each( function ( i ) {
					$clone.find( 'input' ).eq( i ).val( this.value ).prop( 'checked', this.checked );
				} );
				return $clone.addClass( 'fcpf-axis-dragging' ).width( $row.outerWidth() );
			},
			start: function ( e, ui ) {
				// An empty <tr> placeholder has no height; give it one cell
				// spanning the table so the gap matches the row being moved.
				ui.placeholder
					.html( '<td colspan="' + ui.item.children().length + '"></td>' )
					.height( ui.item.outerHeight() );
			},
			update: renumber
		} );
	}

	// Strike-through + disable a row flagged for delete (visual only; the
	// checkbox value already posts and the sanitiser drops it).
	$body.on( 'change', '.fcpf-delete', function () {
		$( this ).closest( 'tr' ).toggleClass( 'fcpf-row-deleted', this.checked );
	} );

	// Add: clone the template, fill source/label, append, clear the __new inputs.
	$( '#fcpf-axis-add-btn' ).on( 'click', function () {
		var src   = $( '#fcpf-axis-add-src' ).val();
		var label = $( '#fcpf-axis-add-label' ).val();
		if ( ! src ) { return; }
		var tmpl = $( '#fcpf-axis-row-tmpl' ).html();
		if ( ! tmpl ) { return; }
		var html = tmpl
			.replace( /__INDEX__/g, 'new' + nextIndex )
			.replace( /__SRC__/g, src )
			.replace( /__LABEL__/g, '' );
		var $row = $( html );
		$row.find( 'code' ).text( src );
		$row.find( 'input[name$="[label]"]' ).val( label || src );
		$body.append( $row );
		nextIndex++;
		// Clear the reserved no-JS add row so it isn't double-added.
		$( '#fcpf-axis-add-src' ).val( '' );
		$( '#fcpf-axis-add-label' ).val( '' );
		renumber();
	} );

	renumber();
} )( jQuery );
