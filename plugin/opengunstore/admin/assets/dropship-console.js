/**
 * Dropship Console — order edit metabox.
 *
 * Renders the view model the proxy returns. It deliberately does NOT re-derive
 * selectability, badges, pills or the action matrix: those are resolved
 * server-side by ConsoleData so the screen and the backend that will actually
 * run cannot drift apart (design §5.4). The only arithmetic here is
 * unit_landed × qty, which is display maths, not a rule.
 *
 * Plain wp-admin furniture (widefat tables, .button, inline notices) and only
 * what an operator acts on: lines already at a distributor or shipped live in
 * the distributor-orders table, not as cards of their own.
 *
 * No framework, no external request, no alert/confirm/prompt.
 */
( function () {
	'use strict';

	/**
	 * What a "Send to the distributor" click did, from the POS answer
	 * (`build_selected_groups`: created DOs, skipped_existing, held).
	 *
	 * `skipped` counts existing distributor orders the selection would have
	 * duplicated — it dedups on (lane, distributor), so it is a count of ORDERS,
	 * not lines. `held` counts groups the POS could not build (no distributor to
	 * order from, a classification it will not guess): it put the order on hold
	 * and emailed the admins why, so a partial success must never read as a full
	 * one (gunstore-pos #593).
	 *
	 * Defined before the page check so the node tests can reach it.
	 *
	 * @param {Object} data The POS answer.
	 * @return {{kind:string,text:string}}
	 */
	window.fflDs = window.fflDs || {};
	window.fflDs.orderBuildSummary = function ( data ) {
		var made    = Array.isArray( data && data.created ) ? data.created.length : 0;
		var skipped = Number( ( data && data.skipped_existing ) || 0 );
		var held    = Number( ( data && data.held ) || 0 );
		var parts   = [];
		if ( made > 0 ) {
			// Held or not, the drafts that were built still need confirming below.
			parts.push( 'Created ' + made + ' draft distributor order(s) — confirm each below to send it.' );
		}
		if ( skipped > 0 ) {
			parts.push( made > 0 || held ? skipped + ' already existed.' : 'Already on order — nothing new was created.' );
		}
		if ( held > 0 ) {
			parts.push( held + ' distributor order(s) could not be built, so part of this order was NOT ordered. The POS put the order on hold and emailed the admins the reason — fix it in the POS, then send again.' );
			return { kind: 'error', text: parts.join( ' ' ) };
		}
		if ( made > 0 ) {
			return { kind: 'success', text: parts.join( ' ' ) };
		}
		return { kind: 'warning', text: parts.length ? parts.join( ' ' ) : 'Nothing was created.' };
	};

	var boot = window.fflDropship || {};
	var root = document.querySelector( '.ffl-ds' );
	if ( ! root || ! boot.ajax_url ) {
		return;
	}

	var model = null;
	var selection = {};      // rowKey -> { line, distributor, sku, qty }
	var inFlight = false;
	var rechecked = false;   // set once a live re-check clears a stale feed

	// ------------------------------------------------------------- utilities

	// One shared, ATTRIBUTE-SAFE implementation (admin/assets/dropship-shared.js).
	// The local copy escaped only & < >, which is wrong in every `attr="…"`
	// position — and both scripts build their markup by concatenation.
	var esc = window.fflDs.esc;

	var money = window.fflDs.money;

	function rowKey( lineIdx, rowIdx ) {
		return lineIdx + ':' + rowIdx;
	}

	function post( verb, payload ) {
		return window.fflDs.post( boot.ajax_url, {
			action: boot.action, nonce: boot.nonce, verb: verb, order_id: boot.order_id, payload: payload,
		} );
	}

	// --------------------------------------------------------------- render

	function rowHtml( row, lineIdx, rowIdx, lineQty ) {
		var key = rowKey( lineIdx, rowIdx );
		var picked = Object.prototype.hasOwnProperty.call( selection, key );
		var classes = [ 'ffl-ds-row' ];
		if ( ! row.selectable && ! row.store_fill ) {
			classes.push( 'is-blocked' );
		}
		if ( picked ) {
			classes.push( 'is-selected' );
		}

		var label = row.distributor_name || row.distributor || '';
		var a11y = 'Order ' + lineQty + ' from ' + label + ' at ' + money( row.landed );

		var cb = row.selectable
			? '<input type="checkbox" data-key="' + esc( key ) + '"' + ( picked ? ' checked' : '' ) +
				' aria-label="' + esc( a11y ) + '">'
			: '';

		var qty = row.store_fill
			? '<button type="button" class="button button-small" data-ffl-ds-use-store="' + esc( lineIdx ) + '">Ship from store</button>'
			: row.selectable
			? '<input type="number" class="ffl-ds-qty" data-key="' + esc( key ) + '" min="1" max="' + esc( row.qty_available ) +
				'" value="' + esc( picked ? selection[ key ].qty : lineQty ) + '" aria-label="Quantity, at most ' + esc( row.qty_available ) + '">'
			: '';

		// The flags in plain words; the longer explanation rides along as a tooltip.
		var flags = ( row.chips || [] ).map( function ( c ) { return esc( c.label ); } ).join( ' · ' );
		var note = flags
			? '<span class="ffl-ds-sub' + ( row.selectable ? '' : ' is-hard' ) + '" title="' + esc( row.reason_text || '' ) + '">' + flags + '</span>'
			: '';
		// Freight only when the distributor quoted one — a column of dashes says nothing.
		var freight = row.shipping_known ? '<span class="ffl-ds-sub">+ ' + esc( row.freight_label ) + ' freight</span>' : '';

		return '<tr class="' + classes.join( ' ' ) + '">' +
			'<td class="ffl-ds-cb">' + cb + '</td>' +
			'<td data-label="Source">' + esc( label ) + '</td>' +
			'<td data-label="SKU"><span class="ffl-ds-sku">' + esc( row.sku || '—' ) + '</span>' + note + '</td>' +
			'<td class="ffl-ds-num" data-label="Avail">' + esc( row.qty_label !== undefined ? row.qty_label : row.qty_available ) + '</td>' +
			'<td class="ffl-ds-num" data-label="Cost"><span class="ffl-ds-money">' + money( row.unit_landed ) + '</span>' + freight + '</td>' +
			'<td class="ffl-ds-num" data-label="Qty">' + qty + '</td>' +
			'</tr>';
	}

	function lineHtml( line, lineIdx ) {
		var rows = ( line.rows || [] ).map( function ( row, rowIdx ) {
			return rowHtml( row, lineIdx, rowIdx, line.qty );
		} ).join( '' );

		// Every line here is unordered; only a Draft or Needs review says more.
		var pill = 'not_ordered' === line.state.code ? '' :
			' <span class="ffl-ds-state ffl-ds-state--' + esc( line.state.tone ) + '">' + esc( line.state.label ) + '</span>';

		var table = rows
			? '<table class="widefat striped ffl-ds-grid">' +
				'<caption class="screen-reader-text">Sourcing options for ' + esc( line.description ) + ', best first</caption>' +
				'<thead><tr>' +
				'<td class="ffl-ds-cb"><span class="screen-reader-text">Select</span></td>' +
				'<th scope="col">Source</th><th scope="col">SKU</th>' +
				'<th scope="col" class="ffl-ds-num">Avail</th><th scope="col" class="ffl-ds-num">Cost</th>' +
				'<th scope="col" class="ffl-ds-num">Qty</th>' +
				'</tr></thead><tbody>' + rows + '</tbody></table>'
			: '<p class="description">No distributor lists this item.</p>';

		return '<section class="ffl-ds-line" aria-labelledby="ffl-ds-ln-' + esc( lineIdx ) + '">' +
			'<h4 class="ffl-ds-line__title" id="ffl-ds-ln-' + esc( lineIdx ) + '">' + esc( line.description ) +
				( line.qty > 1 ? ' <span class="ffl-ds-sub-inline">× ' + esc( line.qty ) + '</span>' : '' ) + pill + '</h4>' +
			// The distributor's shipping restrictions for this item and destination
			// (§33) — they change which row the operator should pick.
			window.fflDs.restrictionHtml( line ) +
			table +
			'</section>';
	}

	function doGridHtml( orders ) {
		if ( ! orders.length ) {
			return '';
		}
		// Status tone → pill class (Title Case statuses, §5.9).
		var toneFor = { Draft: 'none', Queued: 'pending', Placed: 'pending', Acknowledged: 'pending',
			Hold: 'pending', 'Partially Shipped': 'pending', Complete: 'ordered', Cancelled: 'none', Error: 'error' };

		var rows = orders.map( function ( order ) {
			var a = order.actions || {};
			var status = order.status || '';

			var name = boot.pos_url
				? '<a href="' + esc( boot.pos_url + '/app/distributor-order/' + encodeURIComponent( order.name ) ) +
					'" target="_blank" rel="noopener">' + esc( order.name ) + '</a>'
				: esc( order.name );
			var ref = [ order.distributor, order.web_ref ? 'Ref ' + order.web_ref : '' ].filter( Boolean ).map( esc ).join( ' · ' );

			var acts = [];
			if ( a.confirm ) {
				acts.push( '<button type="button" class="button button-primary" data-do-confirm="' + esc( order.name ) + '">Confirm &amp; send</button>' );
			}
			if ( a.cancel ) {
				acts.push( '<button type="button" class="button" data-do-cancel="' + esc( order.name ) + '">Cancel</button>' );
			}
			if ( a.update_ffl ) {
				acts.push( '<button type="button" class="button" data-do-ffl="' + esc( order.name ) + '">Update FFL</button>' );
			}
			if ( a.note ) {
				acts.push( '<span class="ffl-ds-sub">' + esc( a.note ) + '</span>' );
			}

			var items = ( order.lines || [] ).map( function ( l ) {
				return '<li><span class="ffl-ds-sku">' + esc( l.sku ) + '</span> × ' + esc( l.wish_qty ) + '</li>';
			} ).join( '' );

			var tracking = ( order.lines || [] ).map( function ( l ) {
				return l.tracking_numbers ? esc( l.tracking_numbers ) : '';
			} ).filter( Boolean ).join( ', ' );

			return '<tr>' +
				'<td data-label="Order"><strong>' + name + '</strong>' + ( ref ? '<span class="ffl-ds-sub">' + ref + '</span>' : '' ) + '</td>' +
				'<td data-label="Items"><ul class="ffl-ds-do__items">' + items + '</ul></td>' +
				'<td data-label="Placed">' + esc( placedText( order.placed_at ) ) + '</td>' +
				'<td data-label="Status"><span class="ffl-ds-state ffl-ds-state--' + ( toneFor[ status ] || 'pending' ) + '">' + esc( status ) + '</span>' +
					( order.hold_reason ? '<span class="ffl-ds-sub is-hard">' + esc( order.hold_reason ) + '</span>' : '' ) + '</td>' +
				'<td data-label="Shipped">' + esc( order.progress || '' ) +
					( tracking ? '<span class="ffl-ds-sub ffl-ds-sku">' + tracking + '</span>' : '' ) + '</td>' +
				'<td class="ffl-ds-do__actions">' + acts.join( ' ' ) + '</td>' +
				'</tr>';
		} ).join( '' );

		return '<h4 class="ffl-ds__h">Distributor orders</h4>' +
			'<table class="widefat striped ffl-ds-do"><thead><tr>' +
			'<th scope="col">Order</th><th scope="col">Items</th><th scope="col">Placed</th>' +
			'<th scope="col">Status</th><th scope="col">Shipped</th>' +
			'<td><span class="screen-reader-text">Actions</span></td></tr></thead><tbody>' + rows + '</tbody></table>';
	}

	// POS datetimes arrive as "2026-10-10 02:14:29.885788"; minutes are enough.
	function placedText( value ) {
		return value ? String( value ).replace( /(\d{2}:\d{2}):\d{2}(\.\d+)?$/, '$1' ) : 'Not sent';
	}

	function selectedTotals() {
		var lines = {}, units = 0, landed = 0, paid = 0, dists = {}, toStore = null;
		Object.keys( selection ).forEach( function ( key ) {
			var pick = selection[ key ];
			// Each distinct order line's customer price counts once, however many
			// candidate rows of it are selected (AC-42: per selected LINE).
			if ( ! lines[ pick.lineIdx ] ) {
				paid += pick.customerPaid || 0;
			}
			lines[ pick.lineIdx ] = true;
			units += pick.qty;
			landed += pick.unit === null ? 0 : pick.unit * pick.qty;
			if ( pick.distributor ) {
				dists[ pick.distributor ] = true;
			}
			if ( pick.toStore ) {
				toStore = pick;
			}
		} );
		return {
			lines: Object.keys( lines ).length,
			units: units,
			landed: Math.round( landed * 100 ) / 100,
			paid: Math.round( paid * 100 ) / 100,
			distributors: Object.keys( dists ),
			toStore: toStore,
			// §33.2: a selected line the distributor would refuse. Same shape as toStore —
			// the direct lane closes, the store lane stays open.
			noAutoDropship: window.fflDs.autoDropshipBlocker( selection, ( model && model.lines ) || [] )
		};
	}

	// Whether the order needs a stale re-check before it can be ordered, taken
	// from the server-computed gate. Cleared once a re-check comes back clean.
	function orderGate() {
		return rechecked ? 'ok' : ( model && model.gate ) || 'ok';
	}

	function renderBar() {
		var bar = root.querySelector( '[data-ffl-ds-bar]' );
		if ( ! bar ) {
			return;
		}
		var totals = selectedTotals();
		var gate = orderGate();
		// Every reason a button stays shut is spelled out — except "nothing
		// picked", which the disabled buttons already say.
		var reasons = [];
		if ( totals.toStore ) {
			reasons.push( 'A selected line must ship to the store — brand policy.' );
		}
		// The POS's own sentence, so the operator sees which code, level and
		// place refused the line rather than a bare "restricted" (§33.2).
		if ( totals.noAutoDropship && totals.noAutoDropship.text ) {
			reasons.push( totals.noAutoDropship.text );
		}
		if ( 'blocked' === gate ) {
			// The worst line's own words, so the operator sees the actual blocker.
			var blocker = ( model.lines || [] ).filter( function ( l ) { return ! l.settled; } )
				.map( function ( l ) { return l.gate; } )
				.filter( function ( g ) { return g && 'blocked' === g.mode; } )[ 0 ];
			if ( blocker && blocker.text ) {
				reasons.push( blocker.text );
			}
		}

		// §12.2: a stale line does not disable ordering — it swaps the primary
		// button for a live re-check, and Create unlocks on the answer.
		var recheckMode = 'recheck' === gate && totals.lines > 0;
		// §33.2 clause 2: do not send the distributor an order it will certainly refuse.
		// Exactly the brand-policy shape above — the direct lane closes, the
		// store lane stays open, and `canStore` is deliberately untouched.
		// Not a compliance gate and nowhere near checkout: the sale is already
		// made, this only stops the operator pressing a button whose one
		// outcome is a refusal.
		var canCreate = totals.lines > 0 && ! totals.toStore && ! totals.noAutoDropship && ! inFlight && 'blocked' !== gate && ! recheckMode;
		var canStore = totals.lines > 0 && ! inFlight && 'blocked' !== gate && ! recheckMode;

		bar.querySelector( '[data-ffl-ds-summary]' ).textContent = totals.lines
			? [ totals.units + ( 1 === totals.units ? ' unit' : ' units' ), totals.distributors.join( ', ' ),
				money( totals.landed ), marginText( totals.paid, totals.landed ) ].filter( Boolean ).join( ' · ' )
			: '';
		bar.querySelector( '[data-ffl-ds-why]' ).textContent = reasons.join( ' ' );

		var direct = bar.querySelector( '[data-ffl-ds-direct]' );
		var store = bar.querySelector( '[data-ffl-ds-store]' );
		var recheck = bar.querySelector( '[data-ffl-ds-recheck]' );

		recheck.hidden = ! recheckMode;
		direct.hidden = recheckMode;
		direct.disabled = ! canCreate;
		store.disabled = ! canStore;
		if ( recheckMode ) {
			bar.querySelector( '[data-ffl-ds-why]' ).textContent =
				"The distributor's quantity feed is stale — re-check before ordering.";
		}
	}

	// Margin over the SELECTED lines: Σ their customer price − Σ their landed
	// (AC-42). Landed excludes freight, so the margin is before freight.
	function marginText( paid, landed ) {
		var margin = Math.round( ( paid - landed ) * 100 ) / 100;
		var pct = paid > 0 ? ( ( margin / paid ) * 100 ).toFixed( 1 ) : null;
		return 'margin ' + money( margin ) + ( pct === null ? '' : ' (' + pct + '%)' ) + ' before freight';
	}

	function render() {
		root.setAttribute( 'aria-busy', 'false' );
		var when = new Date( ( model.checked_at || 0 ) * 1000 );
		var stale = ( Date.now() / 1000 - ( model.checked_at || 0 ) ) > ( boot.stale_after || 600 );
		var open = ( model.lines || [] ).some( function ( l ) { return ! l.settled; } );

		var fresh = '<p class="ffl-ds__fresh' + ( stale ? ' is-stale' : '' ) + '">Checked ' +
			esc( when.toLocaleTimeString( [], { hour: 'numeric', minute: '2-digit' } ) ) +
			' · <button type="button" class="button-link" data-ffl-ds-refresh>Refresh</button></p>';

		// Indices stay the model's own: a selection points back into model.lines.
		var body = model.is_empty
			? '<p class="ffl-ds__empty">Nothing on this order ships from a distributor.</p>'
			: model.lines.map( function ( line, i ) { return line.settled ? '' : lineHtml( line, i ); } ).join( '' );

		var bar = open
			? '<div class="ffl-ds__bar" data-ffl-ds-bar>' +
				'<button type="button" class="button button-primary" data-ffl-ds-recheck hidden>Re-check availability</button>' +
				'<button type="button" class="button button-primary" data-ffl-ds-direct disabled>Create drop-ship order</button>' +
				'<button type="button" class="button" data-ffl-ds-store disabled>Order to store</button>' +
				'<span class="ffl-ds__summary" data-ffl-ds-summary></span>' +
				'<p class="ffl-ds__why" data-ffl-ds-why></p>' +
				'</div>'
			: '';

		root.querySelector( '[data-ffl-ds-lines]' ).innerHTML = fresh + body + bar;
		root.querySelector( '[data-ffl-ds-do]' ).innerHTML = doGridHtml( model.distributor_orders || [] );
		renderBar();
	}

	// --------------------------------------------------------------- events

	root.addEventListener( 'change', function ( event ) {
		var target = event.target;
		if ( ! target.hasAttribute || ! target.hasAttribute( 'data-key' ) ) {
			return;
		}
		if ( 'checkbox' === target.type ) {
			togglePick( target );
		} else if ( 'number' === target.type ) {
			changeQty( target );
		}
	} );

	root.addEventListener( 'click', function ( event ) {
		var target = event.target;
		if ( target.hasAttribute( 'data-ffl-ds-refresh' ) ) {
			event.preventDefault();
			load();
		} else if ( target.hasAttribute( 'data-ffl-ds-recheck' ) ) {
			event.preventDefault();
			recheck( target );
		} else if ( target.hasAttribute( 'data-ffl-ds-direct' ) ) {
			event.preventDefault();
			openReview( 'direct' );
		} else if ( target.hasAttribute( 'data-ffl-ds-store' ) ) {
			event.preventDefault();
			openReview( 'to_store' );
		} else if ( target.hasAttribute( 'data-ffl-ds-use-store' ) ) {
			event.preventDefault();
			useStore( target );
		} else if ( target.hasAttribute( 'data-do-confirm' ) ) {
			event.preventDefault();
			doAction( 'confirm', target, { distributor_order: target.getAttribute( 'data-do-confirm' ) } );
		} else if ( target.hasAttribute( 'data-do-cancel' ) ) {
			event.preventDefault();
			doAction( 'cancel', target, { distributor_order: target.getAttribute( 'data-do-cancel' ) } );
		} else if ( target.hasAttribute( 'data-do-ffl' ) ) {
			event.preventDefault();
			doAction( 'update_ffl', target, { distributor_order: target.getAttribute( 'data-do-ffl' ) } );
		}
	} );

	// Ship a line from the store's shelf: the first click arms the button, the
	// second sends. The POS moves the line to the store and drops it from the
	// not-yet-placed distributor order; the panel then reloads from the POS.
	function useStore( button ) {
		if ( inFlight ) {
			return;
		}
		if ( '1' !== button.getAttribute( 'data-armed' ) ) {
			button.setAttribute( 'data-armed', '1' );
			button.textContent = 'Confirm: ship from store';
			return;
		}
		var line = model.lines[ Number( button.getAttribute( 'data-ffl-ds-use-store' ) ) ];
		inFlight = true;
		button.disabled = true;
		post( 'use_store', { woo_line_id: line.woo_line_id } ).then( function () {
			load( { kind: 'success', text: 'Line moved to store stock. Ship it with the rest of the store’s parcel.' } );
		} ).catch( function ( error ) {
			button.disabled = false;
			inFlight = false;
			flash( { kind: 'error', text: ( error && error.message ) || 'Could not move the line to store stock.' } );
		} );
	}

	// None of these can be taken back once the distributor acts on them, so
	// like use_store the first click arms and the second sends.
	var ARMED_LABEL = {
		confirm: 'Confirm: send to the distributor',
		cancel: 'Confirm: cancel this order',
		update_ffl: 'Confirm: send this order’s FFL',
	};

	// A DO-grid action (confirm / cancel / update_ffl). Reloads the grid on
	// success so the row's new status and actions come straight from the POS.
	function doAction( verb, button, payload ) {
		if ( inFlight ) {
			return;
		}
		if ( '1' !== button.getAttribute( 'data-armed' ) ) {
			button.setAttribute( 'data-armed', '1' );
			button.setAttribute( 'data-label', button.textContent );
			button.textContent = ARMED_LABEL[ verb ];
			return;
		}
		inFlight = true;
		button.disabled = true;
		post( verb, payload ).then( function ( data ) {
			// re-fetch: the DO's status and available actions changed
			load( 'update_ffl' === verb && data && data.ffl
				? { kind: 'success', text: 'Sent FFL ' + data.ffl + ' to the distributor.' }
				: undefined );
		} ).catch( function ( error ) {
			// Disarm: after a failure the next click must arm again, not send.
			button.removeAttribute( 'data-armed' );
			button.textContent = button.getAttribute( 'data-label' );
			button.disabled = false;
			inFlight = false;
			root.querySelector( '[data-ffl-ds-do]' ).insertAdjacentHTML(
				'afterbegin',
				'<div class="notice notice-error inline"><p>' + esc( ( error && error.message ) || 'Action failed.' ) + '</p></div>'
			);
		} );
	}

	// §12.2: live-confirm the selected rows against the distributor before an
	// order can be placed off a stale feed. On a clean answer the stale gate is
	// lifted for this selection; the button reverts to Create. A clean answer
	// means every selected sku came back `available` — a 200 that says "out of
	// stock" is a refusal, not a green light.
	function recheck( button ) {
		if ( inFlight ) {
			return;
		}
		inFlight = true;
		button.disabled = true;
		button.textContent = 'Re-checking…';
		// One check per house: the proxy passes `distributor` only when the
		// selection is unanimous, and the POS resolves a single provider per
		// call — a mixed selection asked in one go would have the default house
		// answer for the other's skus.
		var groups = window.fflDs.groupByDistributor( selectionPayload() );
		Promise.all( groups.map( function ( sel ) {
			return post( 'check', { selections: sel } );
		} ) ).then( function ( answers ) {
			var rows = [].concat.apply( [], answers.map( function ( a ) { return Array.isArray( a ) ? a : []; } ) );
			var short = window.fflDs.recheckShortfall( selectionPayload(), rows );
			rechecked = ! short.length;
			root.querySelector( '[data-ffl-ds-why]' ).textContent = short.length
				? 'Not available right now: ' + short.join( ', ' ) + '. Pick another option or order to the store.'
				: '';
		} ).catch( function ( error ) {
			root.querySelector( '[data-ffl-ds-why]' ).textContent =
				( error && error.message ) || 'Re-check failed — try again.';
		} ).then( function () {
			inFlight = false;
			button.textContent = 'Re-check availability';
			renderBar();
		} );
	}

	function selectionPayload() {
		return Object.keys( selection ).map( function ( key ) {
			var p = selection[ key ];
			return { woo_line_id: p.woo_line_id, distributor: p.distributor, sku: p.sku, qty: p.qty };
		} );
	}

	// ------------------------------------------------------------- review (§5.7)

	var LEG = {
		fds:      'Ships to the buyer’s transfer FFL',
		direct:   'Ships to the buyer’s address',
		to_store: 'Ships to the store'
	};

	// The inline review panel that replaces window.confirm(JSON). Groups the
	// selected rows by physical destination — one leg each — so the operator
	// sees where every box goes before anything is created.
	function openReview( lane ) {
		var legs = {};
		var total = 0;
		Object.keys( selection ).forEach( function ( key ) {
			var p = selection[ key ];
			var line = model.lines[ p.lineIdx ];
			var dest = line.destination || 'direct';
			( legs[ dest ] = legs[ dest ] || [] ).push( { line: line, pick: p } );
			total += ( p.unit === null ? 0 : p.unit * p.qty );
		} );

		var legHtml = Object.keys( legs ).map( function ( dest ) {
			var rows = legs[ dest ].map( function ( e ) {
				var landed = e.pick.unit === null ? '—' : money( e.pick.unit * e.pick.qty );
				return '<tr><td>' + esc( e.line.description ) + '</td>' +
					'<td><span class="ffl-ds-sku">' + esc( e.pick.sku ) + '</span></td>' +
					'<td class="ffl-ds-num">' + esc( e.pick.qty ) + '</td>' +
					'<td class="ffl-ds-num">' + landed + '</td></tr>';
			} ).join( '' );
			return '<div class="ffl-ds-leg">' +
				'<p class="ffl-ds-leg__to">' + esc( LEG[ dest ] || dest ) + '</p>' +
				'<table class="widefat"><thead><tr><th>Item</th><th>SKU</th>' +
				'<th class="ffl-ds-num">Qty</th><th class="ffl-ds-num">Cost</th></tr></thead>' +
				'<tbody>' + rows + '</tbody></table></div>';
		} ).join( '' );

		var panel = document.createElement( 'div' );
		panel.className = 'ffl-ds__review';
		panel.setAttribute( 'role', 'dialog' );
		panel.setAttribute( 'aria-labelledby', 'ffl-ds-rv' );
		panel.setAttribute( 'aria-modal', 'false' );
		panel.dataset.lane = lane;
		panel.innerHTML =
			'<h4 id="ffl-ds-rv" tabindex="-1">Review before sending to the distributor</h4>' +
			legHtml +
			'<div class="ffl-ds__review-total"><span>Total</span><span>' + money( total ) + '</span></div>' +
			'<p class="description">Creates drafts in the POS. Nothing reaches the distributor until you confirm each draft below.</p>' +
			'<div class="ffl-ds__review-foot">' +
			'<button type="button" class="button button-primary" data-ffl-ds-send>Send to the distributor</button>' +
			'<button type="button" class="button" data-ffl-ds-back>Back</button>' +
			'</div>';

		var bar = root.querySelector( '[data-ffl-ds-bar]' );
		var existing = root.querySelector( '.ffl-ds__review' );
		if ( existing ) {
			existing.remove();
		}
		bar.insertAdjacentElement( 'afterend', panel );
		panel.querySelector( '#ffl-ds-rv' ).focus();

		panel.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key ) {
				panel.remove();   // Back: selection is untouched
			}
		} );
		panel.querySelector( '[data-ffl-ds-back]' ).addEventListener( 'click', function () {
			panel.remove();
		} );
		panel.querySelector( '[data-ffl-ds-send]' ).addEventListener( 'click', function ( e ) {
			submitCreate( lane, e.target, panel );
		} );
	}

	function submitCreate( lane, button, panel ) {
		if ( inFlight ) {
			return;
		}
		inFlight = true;
		button.disabled = true;
		button.textContent = 'Sending…';
		root.setAttribute( 'aria-busy', 'true' );
		// `lane` stays client-side: the POS derives each line's lane itself
		// (§30, create_web_orders) and the proxy never forwarded it.
		post( 'create', { selections: selectionPayload() } ).then( function ( data ) {
			panel.remove();
			// The message must outlive the reload — load() replaces the lines
			// container, so hand it to load() to re-emit after render, not before.
			load( window.fflDs.orderBuildSummary( data ) );
		} ).catch( function ( error ) {
			button.disabled = false;
			button.textContent = 'Send to the distributor';
			root.setAttribute( 'aria-busy', 'false' );
			inFlight = false;
			// The proxy already gives a plain message for a not-yet-deployed
			// endpoint (#259); just surface whatever it sent.
			panel.insertAdjacentHTML( 'afterbegin',
				'<div class="notice notice-error inline"><p>' + esc( ( error && error.message ) || 'Could not create the orders.' ) + '</p></div>' );
		} );
	}

	function flash( summary ) {
		if ( ! summary ) {
			return;
		}
		var el = document.createElement( 'div' );
		el.className = 'notice notice-' + summary.kind + ' inline';
		el.setAttribute( 'role', 'status' );
		el.innerHTML = '<p>' + esc( summary.text ) + '</p>';
		root.querySelector( '[data-ffl-ds-lines]' ).insertAdjacentElement( 'afterbegin', el );
	}

	function lookupRow( key ) {
		var parts = key.split( ':' );
		var line = model.lines[ Number( parts[ 0 ] ) ];
		return { line: line, row: line.rows[ Number( parts[ 1 ] ) ], lineIdx: Number( parts[ 0 ] ) };
	}

	function togglePick( input ) {
		var key = input.getAttribute( 'data-key' );
		var found = lookupRow( key );
		var tr = input.closest( 'tr' );

		// A prior re-check only vouches for the rows it actually checked. Changing
		// the selection invalidates it, or the operator could add a row after the
		// re-check and order it against the same stale number.
		rechecked = false;

		if ( input.checked ) {
			var qtyInput = tr.querySelector( 'input.ffl-ds-qty' );
			selection[ key ] = {
				lineIdx: found.lineIdx,
				woo_line_id: found.line.woo_line_id,
				distributor: found.row.distributor,
				sku: found.row.sku,
				unit: found.row.unit_landed,
				customerPaid: found.line.customer_paid || 0,
				toStore: ( found.row.chips || [] ).some( function ( c ) { return 'to_store' === c.code; } ),
				qty: qtyInput ? Number( qtyInput.value ) : found.line.qty
			};
			tr.classList.add( 'is-selected' );
		} else {
			delete selection[ key ];
			tr.classList.remove( 'is-selected' );
		}
		renderBar();
	}

	function changeQty( input ) {
		var key = input.getAttribute( 'data-key' );
		var max = Number( input.getAttribute( 'max' ) );
		var value = Math.max( 1, Math.min( max, Number( input.value ) || 1 ) );
		input.value = value;   // clamp, never silently over-allocate

		if ( selection[ key ] ) {
			selection[ key ].qty = value;
		}
		renderBar();
	}

	// ----------------------------------------------------------------- load

	function fail( error ) {
		root.setAttribute( 'aria-busy', 'false' );
		var retry = error && error.retryable
			? ' <button type="button" class="button" data-ffl-ds-refresh>Try again</button>'
			: '';
		root.querySelector( '[data-ffl-ds-lines]' ).innerHTML =
			'<div class="notice notice-error inline"><p>' + esc( ( error && error.message ) || 'Could not load options.' ) + retry + '</p></div>';
		// What the status webhook recorded, through the SAME grid the live view
		// uses (rows arrive in its shape, with a sentence where the actions go).
		var legs = ( error && Array.isArray( error.legs ) ) ? error.legs : [];
		var host = root.querySelector( '[data-ffl-ds-do]' );
		if ( host && legs.length ) {
			host.innerHTML = '<p class="description">Last reported by the POS (read-only)</p>' + doGridHtml( legs );
		}
	}

	function load( summary ) {
		root.setAttribute( 'aria-busy', 'true' );
		post( 'options', {} ).then( function ( data ) {
			model = data;
			selection = {};
			rechecked = false;
			inFlight = false;   // a reload clears any in-flight lock (e.g. after a create)
			render();
			flash( summary );   // re-emit AFTER render so it isn't wiped by it
		} ).catch( function ( error ) {
			inFlight = false;
			fail( error );
			// What the send did still has to be said — above all a partial build
			// (`held`), which is exactly when a reload is likely to fail too.
			flash( summary );
		} );
	}

	load();
}() );
