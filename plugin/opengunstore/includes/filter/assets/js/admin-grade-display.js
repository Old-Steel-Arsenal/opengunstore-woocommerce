/**
 * On product edit pages, keep WC's pa_condition and pa_caliber Select2
 * pickers in lockstep with Catalog Details (#osa_grade, #osa_caliber)
 * and annotate grade options with their finish percentage.
 *
 * Localized: fcpfGradePcts {term_id: pct}, fcpfGradeCodes {term_id: name},
 *            fcpfCaliberNames {term_id: name}.
 *
 * @package FFL_Core_Product_Filter
 */
( function ( $ ) {
	if ( ! window.fcpfGradePcts && ! window.fcpfCaliberNames ) {
		return;
	}

	// Pre-build reverse maps once so sync handlers do O(1) lookups instead
	// of a linear scan per keystroke.
	function reverse( map ) {
		var out = {};
		var keys = Object.keys( map || {} );
		for ( var i = 0; i < keys.length; i++ ) {
			out[ map[ keys[ i ] ] ] = keys[ i ];
		}
		return out;
	}

	var gradeIdByCode    = reverse( window.fcpfGradeCodes );
	var caliberIdByName  = reverse( window.fcpfCaliberNames );

	function annotateOption( $opt ) {
		var key  = $opt.val();
		var pct  = key && window.fcpfGradePcts ? window.fcpfGradePcts[ key ] : 0;
		var text = $opt.text();
		if ( ! pct || text.indexOf( '(' ) !== -1 ) {
			return false;
		}
		$opt.text( text + ' (' + pct + '%)' );
		return true;
	}

	function annotateGradeSelect( $select ) {
		var changed = false;
		$select.find( 'option' ).each( function () {
			if ( annotateOption( $( this ) ) ) {
				changed = true;
			}
		} );
		if ( changed && $select.hasClass( 'select2-hidden-accessible' ) ) {
			$select.trigger( 'change.select2' );
		}
		if ( window.MutationObserver && ! $select.data( 'fcpfGradeObserver' ) ) {
			var observer = new MutationObserver( function ( mutations ) {
				var added = false;
				mutations.forEach( function ( m ) {
					m.addedNodes && m.addedNodes.forEach && m.addedNodes.forEach( function ( node ) {
						if ( node && node.tagName === 'OPTION' && annotateOption( $( node ) ) ) {
							added = true;
						}
					} );
				} );
				if ( added && $select.hasClass( 'select2-hidden-accessible' ) ) {
					$select.trigger( 'change.select2' );
				}
			} );
			observer.observe( $select[ 0 ], { childList: true } );
			$select.data( 'fcpfGradeObserver', observer );
		}
	}

	// Generic two-way sync between a Catalog Details field and a WC term picker.
	//
	// config = {
	//   osaSelector:  '#osa_grade' | '#osa_caliber',
	//   osaEvents:    'change' | 'input change',
	//   labelByTermId: { term_id: 'VG' | '9mm', ... },  // term_id → field value
	//   termIdByLabel: { 'VG': term_id, ... },           // field value → term_id
	//   optionTextFor(label, termId): string,            // text for new <option>
	// }
	function attachSync( $wcSelect, config ) {
		if ( $wcSelect.data( 'fcpfSyncAttached' ) ) {
			return;
		}
		$wcSelect.data( 'fcpfSyncAttached', true );

		var $field = $( config.osaSelector );
		if ( ! $field.length ) {
			return;
		}

		var syncing = false;
		var labels  = config.labelByTermId;
		var ids     = config.termIdByLabel;

		// Field → WC. If the typed value matches a known term, sync; otherwise
		// leave WC alone — the server-side save (priority-30 hook) will
		// find-or-create the term and win.
		$field.on( config.osaEvents + '.fcpfSync', function () {
			if ( syncing ) return;
			syncing = true;
			try {
				var label  = ( $field.val() || '' ).trim();
				var termId = label ? ids[ label ] : null;
				if ( ! termId ) {
					return;
				}
				var $opt = $wcSelect.find( 'option[value="' + termId + '"]' );
				if ( ! $opt.length ) {
					$wcSelect.append( new Option( config.optionTextFor( label, termId ), termId, false, false ) );
				}
				$wcSelect.val( [ termId ] ).trigger( 'change' );
			} finally {
				syncing = false;
			}
		} );

		// Different Select2 versions are inconsistent about firing 'change'
		// on the underlying <select>; cover both event paths.
		$wcSelect.on( 'change.fcpfSync select2:select.fcpfSync select2:unselect.fcpfSync', function () {
			if ( syncing ) return;
			syncing = true;
			try {
				var vals   = $wcSelect.val();
				var termId = vals && vals.length ? vals[ 0 ] : null;
				var label  = labels[ termId ] || '';
				if ( ! label && termId ) {
					var $opt = $wcSelect.find( 'option[value="' + termId + '"]' );
					if ( $opt.length ) label = $opt.text();
				}
				$field.val( label );
			} finally {
				syncing = false;
			}
		} );
	}

	function scan( root ) {
		$( root || document ).find( 'input[name^="attribute_names"]' ).each( function () {
			var tax = $( this ).val();
			if ( tax !== 'pa_condition' && tax !== 'pa_caliber' ) {
				return;
			}
			var match = ( $( this ).attr( 'name' ) || '' ).match( /\[(\d+)\]/ );
			if ( ! match ) return;

			var idx     = match[ 1 ];
			var $select = $( this ).closest( '.woocommerce_attribute' )
				.find( 'select[name="attribute_values[' + idx + '][]"]' );
			if ( ! $select.length ) {
				$select = $( 'select[name="attribute_values[' + idx + '][]"]' );
			}
			if ( ! $select.length ) return;

			if ( tax === 'pa_condition' ) {
				annotateGradeSelect( $select );
				attachSync( $select, {
					osaSelector:   '#osa_grade',
					osaEvents:     'change',
					labelByTermId: window.fcpfGradeCodes || {},
					termIdByLabel: gradeIdByCode,
					optionTextFor: function ( code, termId ) {
						var pct = ( window.fcpfGradePcts || {} )[ termId ];
						return code + ( pct ? ' (' + pct + '%)' : '' );
					},
				} );
			} else {
				attachSync( $select, {
					osaSelector:   '#osa_caliber',
					osaEvents:     'input change',
					labelByTermId: window.fcpfCaliberNames || {},
					termIdByLabel: caliberIdByName,
					optionTextFor: function ( name ) { return name; },
				} );
			}
		} );
	}

	$( function () {
		scan();
		$( '#product_attributes, #woocommerce-product-data' ).on(
			'woocommerce_added_attribute woocommerce_attributes_saved',
			function () { setTimeout( scan, 50 ); }
		);
	} );
} )( jQuery );
