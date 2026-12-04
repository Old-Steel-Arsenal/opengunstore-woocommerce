/**
 * We Buy Guns form driver.
 *
 * - Photos are held as File objects in memory with thumbnail previews, so a
 *   failed submit never loses the user's picks.
 * - No nonce is embedded in the (cacheable) page: a fresh token is fetched
 *   from admin-ajax on first interaction, and a 403 during submit refetches
 *   the token and retries once before surfacing an error.
 * - Submit is a single multipart XHR (fetch has no upload progress).
 */
( function () {
	'use strict';

	var cfg = window.osaSellConfig;
	var form = document.getElementById( 'osa-sell-form' );
	if ( ! cfg || ! form ) {
		return;
	}

	var fileInput = document.getElementById( 'osa-sell-file' );
	var thumbs = form.querySelector( '.osa-sell-thumbs' );
	var countEl = form.querySelector( '.osa-sell-count' );
	var summary = form.querySelector( '.osa-sell-error' );
	var photosError = form.querySelector( '.osa-field-error[data-for="photos"]' );
	var progressWrap = form.querySelector( '.osa-sell-progress' );
	var progressBar = form.querySelector( '.osa-sell-progress__bar' );
	var submitBtn = form.querySelector( '.osa-sell-submit' );
	var successEl = form.parentNode.querySelector( '.osa-sell-success' );
	var submitLabel = submitBtn.textContent;

	var TEXT_FIELDS = [
		'firearm_type',
		'condition',
		'manufacturer',
		'model',
		'caliber',
		'original_box',
		'serial',
		'accessories',
		'details',
		'name',
		'email',
		'phone',
		'preferred_contact',
		'address_1',
		'address_2',
		'city',
		'state',
		'zip',
	];
	var REQUIRED = [
		'firearm_type',
		'condition',
		'manufacturer',
		'model',
		'caliber',
		'original_box',
		'name',
		'email',
		'phone',
		'preferred_contact',
		'address_1',
		'city',
		'state',
		'zip',
	];
	// ZIP shape is sent by PHP (see SellForm::enqueue) so the two sides of the
	// rule cannot drift apart.
	var ZIP_RE = new RegExp( '^' + cfg.zipPattern + '$' );

	var photos = []; // [{ file, url }]
	var token = null;
	var busy = false;
	var retriedNonce = false;

	// ---- Token -----------------------------------------------------------

	function fetchToken( done ) {
		fetch( cfg.ajaxUrl + '?action=' + encodeURIComponent( cfg.tokenAction ), { credentials: 'same-origin' } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( json ) {
				if ( json && json.success && json.data ) {
					token = json.data;
				}
				done();
			} )
			.catch( function () { done(); } );
	}

	// Prefetch a token immediately so its signed timestamp reflects real
	// time-on-page and a token is reliably present by submit time; focusin
	// re-fetches only if that first attempt failed. (The page is cacheable, so
	// the token must come from admin-ajax, never embedded HTML.)
	fetchToken( function () {} );
	form.addEventListener( 'focusin', function onFirstFocus() {
		form.removeEventListener( 'focusin', onFirstFocus );
		if ( ! token ) {
			fetchToken( function () {} );
		}
	} );

	// ---- Photos ----------------------------------------------------------

	function renderThumbs() {
		thumbs.innerHTML = '';
		photos.forEach( function ( entry, i ) {
			var li = document.createElement( 'li' );
			var img = document.createElement( 'img' );
			img.src = entry.url;
			img.alt = entry.file.name;
			var btn = document.createElement( 'button' );
			btn.type = 'button';
			btn.textContent = '×';
			btn.setAttribute( 'aria-label', cfg.i18n.removePhoto + ' ' + entry.file.name );
			btn.addEventListener( 'click', function () {
				URL.revokeObjectURL( entry.url );
				photos.splice( i, 1 );
				renderThumbs();
			} );
			li.appendChild( img );
			li.appendChild( btn );
			thumbs.appendChild( li );
		} );
		countEl.textContent = photos.length + ' / ' + cfg.maxFiles;
	}

	function setPhotosError( msg ) {
		photosError.textContent = msg || '';
		photosError.hidden = ! msg;
	}

	fileInput.addEventListener( 'change', function () {
		var picked = Array.prototype.slice.call( fileInput.files );
		var msg = '';
		picked.forEach( function ( file ) {
			if ( photos.length >= cfg.maxFiles ) {
				msg = cfg.i18n.errPhotoCount;
				return;
			}
			// Some browsers report an empty File.type for a genuine image with no
			// extension; fall back to the name so the server (which re-checks with
			// getimagesize) isn't second-guessed by a false client rejection.
			var typeOk = file.type
				? cfg.allowedTypes.indexOf( file.type ) !== -1
				: /\.(jpe?g|png|webp)$/i.test( file.name );
			if ( ! typeOk ) {
				msg = cfg.i18n.errPhotoType;
				return;
			}
			if ( file.size > cfg.maxFileBytes ) {
				msg = cfg.i18n.errPhotoSize;
				return;
			}
			var dup = photos.some( function ( p ) {
				return p.file.name === file.name && p.file.size === file.size;
			} );
			if ( dup ) {
				msg = cfg.i18n.errPhotoDup;
				return;
			}
			photos.push( { file: file, url: URL.createObjectURL( file ) } );
		} );
		fileInput.value = '';
		setPhotosError( msg );
		renderThumbs();
	} );

	// The file input is visually hidden (and so not keyboard-focusable); drive it
	// from a real, focusable button so keyboard and assistive-tech users can add
	// the required photos.
	var addBtn = form.querySelector( '.osa-sell-add' );
	if ( addBtn ) {
		addBtn.addEventListener( 'click', function () {
			fileInput.click();
		} );
	}

	// ---- Field errors ------------------------------------------------------

	function controlFor( name ) {
		// For a radio group this returns the FIRST input; use fieldValue() rather
		// than controlFor(name).value, which would read that first radio whether
		// or not it is the checked one.
		return form.querySelector( '[name="' + name + '"]' );
	}

	function isRadioGroup( name ) {
		var control = controlFor( name );
		return !! control && 'radio' === control.type;
	}

	function fieldValue( name ) {
		if ( isRadioGroup( name ) ) {
			var checked = form.querySelector( '[name="' + name + '"]:checked' );
			return checked ? checked.value : '';
		}
		var control = controlFor( name );
		return control ? control.value : '';
	}

	function setFieldError( name, msg ) {
		if ( name === 'photos' ) {
			setPhotosError( msg );
			return;
		}
		// Radio groups have no single control to hang an error off — use the
		// slot rendered inside their fieldset.
		var groupSlot = form.querySelector( '.osa-field-error[data-for="' + name + '"]' );
		if ( groupSlot ) {
			groupSlot.textContent = msg || '';
			groupSlot.hidden = ! msg;
			// The group's own fieldset carries the invalid state: without it the
			// summary promises "highlighted fields" with nothing highlighted, and
			// the submit handler finds no scroll anchor.
			var group = groupSlot.closest( 'fieldset' );
			if ( group ) {
				group.classList.toggle( 'is-invalid', !! msg );
			}
			return;
		}
		var control = controlFor( name );
		if ( ! control ) {
			return;
		}
		if ( name === 'acknowledge' ) {
			control.closest( 'label' ).classList.add( 'is-invalid' );
			return;
		}
		control.classList.add( 'is-invalid' );
		var label = control.closest( 'label' );
		var err = label.querySelector( '.osa-field-error' );
		if ( ! err ) {
			err = document.createElement( 'span' );
			err.className = 'osa-field-error';
			label.appendChild( err );
		}
		err.textContent = msg;
	}

	function clearErrors() {
		summary.hidden = true;
		summary.textContent = '';
		setPhotosError( '' );
		form.querySelectorAll( '.osa-field-error[data-for]:not([data-for="photos"])' ).forEach( function ( el ) {
			el.textContent = '';
			el.hidden = true;
		} );
		form.querySelectorAll( '.is-invalid' ).forEach( function ( el ) {
			el.classList.remove( 'is-invalid' );
		} );
		form.querySelectorAll( 'label .osa-field-error' ).forEach( function ( el ) {
			el.remove();
		} );
	}

	function showSummary( msg ) {
		summary.textContent = msg;
		summary.hidden = false;
		summary.scrollIntoView( { behavior: 'smooth', block: 'center' } );
	}

	function clearTouchedError( e ) {
		var t = e.target;
		if ( t.classList ) {
			t.classList.remove( 'is-invalid' );
		}
		var label = t.closest ? t.closest( 'label' ) : null;
		if ( label ) {
			label.classList.remove( 'is-invalid' );
			var err = label.querySelector( '.osa-field-error' );
			if ( err ) {
				err.remove();
			}
		}
		if ( t.name ) {
			var groupSlot = form.querySelector( '.osa-field-error[data-for="' + t.name + '"]' );
			if ( groupSlot ) {
				groupSlot.textContent = '';
				groupSlot.hidden = true;
				var group = groupSlot.closest( 'fieldset' );
				if ( group ) {
					group.classList.remove( 'is-invalid' );
				}
			}
		}
	}
	form.addEventListener( 'input', clearTouchedError );
	// Radios and selects report a pick via change, not input.
	form.addEventListener( 'change', clearTouchedError );

	// ---- Validation --------------------------------------------------------

	function validate() {
		var errors = {};
		REQUIRED.forEach( function ( name ) {
			if ( ! fieldValue( name ).trim() ) {
				errors[ name ] = cfg.i18n.errRequired;
			}
		} );
		var email = controlFor( 'email' );
		if ( email.value.trim() && ! email.checkValidity() ) {
			errors.email = cfg.i18n.errEmail;
		}
		var phone = fieldValue( 'phone' ).trim();
		if ( phone && ! /^[0-9+()\-. ]*$/.test( phone ) ) {
			errors.phone = cfg.i18n.errPhone;
		}
		var zip = fieldValue( 'zip' ).trim();
		if ( zip && ! ZIP_RE.test( zip ) ) {
			errors.zip = cfg.i18n.errZip;
		}
		if ( photos.length === 0 ) {
			errors.photos = cfg.i18n.errPhotoNone;
		} else {
			var total = photos.reduce( function ( sum, p ) { return sum + p.file.size; }, 0 );
			if ( total > cfg.maxTotalBytes ) {
				errors.photos = cfg.i18n.errTotalSize;
			}
		}
		if ( ! controlFor( 'acknowledge' ).checked ) {
			errors.acknowledge = cfg.i18n.errAck;
		}
		return errors;
	}

	function applyErrors( errors ) {
		var names = Object.keys( errors );
		names.forEach( function ( name ) {
			setFieldError( name, errors[ name ] );
		} );
		showSummary( errors.acknowledge && names.length === 1 ? errors.acknowledge : cfg.i18n.errSummary );
	}

	// ---- Submit ------------------------------------------------------------

	function setBusy( on ) {
		busy = on;
		submitBtn.disabled = on;
		submitBtn.textContent = on ? cfg.i18n.sending : submitLabel;
		progressWrap.hidden = ! on;
		if ( ! on ) {
			progressBar.style.width = '0';
		}
	}

	function showSuccess( ref ) {
		var email = fieldValue( 'email' ).trim();
		var h = document.createElement( 'h3' );
		h.textContent = cfg.i18n.successTitle;
		var p = document.createElement( 'p' );
		// Function replacements so a literal '$' in ref/email isn't treated as a
		// String.replace special pattern ($&, $', $1…).
		p.textContent = cfg.i18n.successBody
			.replace( '%1$s', function () { return ref; } )
			.replace( '%2$s', function () { return email; } );
		successEl.innerHTML = '';
		successEl.appendChild( h );
		successEl.appendChild( p );
		successEl.hidden = false;
		form.hidden = true;
		successEl.scrollIntoView( { behavior: 'smooth', block: 'center' } );
	}

	function send() {
		var fd = new FormData();
		fd.append( 'action', cfg.submitAction );
		fd.append( '_nonce', token ? token.nonce : '' );
		fd.append( 'ts', token ? token.ts : '' );
		fd.append( 'sig', token ? token.sig : '' );
		TEXT_FIELDS.forEach( function ( name ) {
			fd.append( name, fieldValue( name ) );
		} );
		if ( controlFor( 'acknowledge' ).checked ) {
			fd.append( 'acknowledge', '1' );
		}
		fd.append( 'contact_website', controlFor( 'contact_website' ).value );
		photos.forEach( function ( p ) {
			fd.append( 'photos[]', p.file, p.file.name );
		} );

		var xhr = new XMLHttpRequest();
		// action rides in the query string: if the body exceeds post_max_size
		// PHP drops ALL fields, and admin-ajax could no longer route to our
		// handler (which turns that case into a friendly 413).
		xhr.open( 'POST', cfg.ajaxUrl + '?action=' + encodeURIComponent( cfg.submitAction ), true );
		xhr.upload.onprogress = function ( e ) {
			if ( e.lengthComputable ) {
				var pct = Math.round( ( e.loaded / e.total ) * 100 );
				progressBar.style.width = pct + '%';
				submitBtn.textContent = cfg.i18n.sending + ' ' + pct + '%';
			}
		};
		xhr.onload = function () {
			var json = null;
			try {
				json = JSON.parse( xhr.responseText );
			} catch ( err ) {
				json = null;
			}
			var data = json && json.data ? json.data : {};

			if ( xhr.status === 200 && json && json.success ) {
				setBusy( false );
				showSuccess( data.ref || '' );
				return;
			}
			if ( xhr.status === 403 && data.code === 'bad_nonce' && ! retriedNonce ) {
				// Refresh only the nonce; keep the original timestamp/signature so
				// the server's min-fill timing gate still sees the real fill
				// duration (a brand-new token's ts is ~0s old and is rejected).
				retriedNonce = true;
				var keepTs = token ? token.ts : null;
				var keepSig = token ? token.sig : null;
				fetchToken( function () {
					if ( keepTs && token ) {
						token.ts = keepTs;
						token.sig = keepSig;
					}
					send();
				} );
				return;
			}
			setBusy( false );
			if ( xhr.status === 422 && data.errors ) {
				applyErrors( data.errors );
				return;
			}
			// Any other failure (an expired timestamp, or a still-bad nonce after
			// the one retry): drop the stale token and prefetch a fresh one, so the
			// next click — seconds later, past the min-fill window — can succeed
			// instead of looping on the same dead token.
			token = null;
			fetchToken( function () {} );
			showSummary( data.message || cfg.i18n.errGeneric );
		};
		xhr.onerror = function () {
			setBusy( false );
			showSummary( cfg.i18n.errGeneric );
		};
		xhr.send( fd );
	}

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		if ( busy ) {
			return;
		}
		clearErrors();
		var errors = validate();
		if ( Object.keys( errors ).length ) {
			applyErrors( errors );
			var firstInvalid = form.querySelector( '.is-invalid' );
			if ( firstInvalid ) {
				firstInvalid.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			}
			return;
		}
		retriedNonce = false;
		setBusy( true );
		if ( ! token ) {
			fetchToken( function () { send(); } );
		} else {
			send();
		}
	} );
} )();
