/**
 * fcpf/product-filter-sidebar — frontend behavior.
 *
 *  - Auto-submit form on checkbox change (200 ms debounce so a quick burst
 *    of clicks coalesces into a single reload).
 *  - Dual-handle price slider (pointer + keyboard, with full a11y).
 *  - On submit, strip min/max name attributes when value equals the
 *    catalog bound, so unfiltered submissions don't pollute the URL.
 *
 * No build step — plain ES2017+ (form.requestSubmit, optional chaining).
 *
 * @package FFL_Core_Product_Filter
 */
( function () {
	const forms = document.querySelectorAll( 'form[data-fcpf-filter]' );
	forms.forEach( initForm );

	function initForm( form ) {
		let submitTimer = null;
		const queueSubmit = ( delay = 250 ) => {
			clearTimeout( submitTimer );
			submitTimer = setTimeout( () => form.requestSubmit
				? form.requestSubmit()
				: form.submit(), delay );
		};

		form.addEventListener( 'change', ( e ) => {
			if ( e.target.matches( 'input[type=checkbox]' ) ) {
				queueSubmit();
			}
		} );

		const slider = form.querySelector( '[data-fcpf-price]' );
		if ( slider ) {
			initSlider( slider, queueSubmit );
		}

		form.addEventListener( 'submit', () => {
			if ( ! slider ) return;
			const min  = parseInt( slider.dataset.min, 10 );
			const max  = parseInt( slider.dataset.max, 10 );
			const minI = slider.querySelector( '[data-fcpf-price-input="min"]' );
			const maxI = slider.querySelector( '[data-fcpf-price-input="max"]' );
			if ( parseInt( minI.value, 10 ) <= min ) minI.removeAttribute( 'name' );
			if ( parseInt( maxI.value, 10 ) >= max ) maxI.removeAttribute( 'name' );
		} );
	}

	function initSlider( slider, queueSubmit ) {
		const min   = parseInt( slider.dataset.min, 10 );
		const max   = parseInt( slider.dataset.max, 10 );
		const span  = Math.max( 1, max - min );
		const track = slider.querySelector( '[data-fcpf-price-track]' );
		const fill  = slider.querySelector( '[data-fcpf-price-fill]' );
		const handles = {
			min: slider.querySelector( '[data-fcpf-price-handle="min"]' ),
			max: slider.querySelector( '[data-fcpf-price-handle="max"]' ),
		};
		const inputs = {
			min: slider.querySelector( '[data-fcpf-price-input="min"]' ),
			max: slider.querySelector( '[data-fcpf-price-input="max"]' ),
		};
		const labels = {
			min: slider.querySelector( '[data-fcpf-price-label="min"]' ),
			max: slider.querySelector( '[data-fcpf-price-label="max"]' ),
		};

		const fmt = ( n ) => '$' + n.toLocaleString();
		const clamp = ( v, lo, hi ) => Math.max( lo, Math.min( v, hi ) );

		const xToValue = ( clientX ) => {
			const rect = track.getBoundingClientRect();
			const pct  = clamp( ( clientX - rect.left ) / rect.width, 0, 1 );
			return Math.round( min + pct * span );
		};

		const render = () => {
			const a = parseInt( inputs.min.value, 10 );
			const b = parseInt( inputs.max.value, 10 );
			const pctA = ( ( a - min ) / span ) * 100;
			const pctB = ( ( b - min ) / span ) * 100;
			handles.min.style.left = pctA + '%';
			handles.max.style.left = pctB + '%';
			fill.style.left  = pctA + '%';
			fill.style.right = ( 100 - pctB ) + '%';
			labels.min.textContent = fmt( a );
			labels.max.textContent = fmt( b );
			handles.min.setAttribute( 'aria-valuenow', String( a ) );
			handles.max.setAttribute( 'aria-valuenow', String( b ) );
		};

		const setValue = ( which, v ) => {
			const a = parseInt( inputs.min.value, 10 );
			const b = parseInt( inputs.max.value, 10 );
			if ( which === 'min' ) {
				inputs.min.value = clamp( v, min, b );
			} else {
				inputs.max.value = clamp( v, a, max );
			}
			render();
		};

		let dragging = null;

		const onMove = ( e ) => {
			if ( ! dragging ) return;
			e.preventDefault();
			setValue( dragging, xToValue( e.clientX ) );
		};

		const onUp = ( e ) => {
			if ( ! dragging ) return;
			const handle = handles[ dragging ];
			if ( handle && handle.hasPointerCapture && e?.pointerId !== undefined
					&& handle.hasPointerCapture( e.pointerId ) ) {
				handle.releasePointerCapture( e.pointerId );
			}
			dragging = null;
			document.removeEventListener( 'pointermove', onMove );
			document.removeEventListener( 'pointerup',   onUp );
			queueSubmit( 50 );
		};

		Object.entries( handles ).forEach( ( [ key, handle ] ) => {
			handle.addEventListener( 'pointerdown', ( e ) => {
				dragging = key;
				handle.setPointerCapture( e.pointerId );
				document.addEventListener( 'pointermove', onMove );
				document.addEventListener( 'pointerup',   onUp );
			} );
			handle.addEventListener( 'keydown', ( e ) => {
				const step = e.shiftKey ? 100 : 10;
				const cur  = parseInt( inputs[ key ].value, 10 );
				let next = cur;
				if ( e.key === 'ArrowRight' || e.key === 'ArrowUp'   ) next = cur + step;
				if ( e.key === 'ArrowLeft'  || e.key === 'ArrowDown' ) next = cur - step;
				if ( e.key === 'Home' ) next = key === 'min' ? min : parseInt( inputs.min.value, 10 );
				if ( e.key === 'End'  ) next = key === 'max' ? max : parseInt( inputs.max.value, 10 );
				if ( next !== cur ) {
					e.preventDefault();
					setValue( key, next );
					queueSubmit( 400 );
				}
			} );
		} );

		render();
	}
} )();
