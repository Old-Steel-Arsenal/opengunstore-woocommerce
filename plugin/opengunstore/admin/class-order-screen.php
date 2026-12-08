<?php
/**
 * Admin order screen: one FFL card in a metabox (status, dealer, signed copy,
 * shipment split, customer documents, actions), inline serial inputs on the
 * order items, and the AJAX actions behind them:
 *  - Change dealer: looks the license up against our backend
 *  - Add / change C&R (Type 03): entered by hand, no lookup
 *  - Remove dealer
 *  - ATF ezCheck deep-link (pre-fills the FFL via query params)
 *  - HPOS-compatible registration
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class OrderScreen {

	public const METABOX_ID         = 'ffl_core_order_info';
	public const EZCHECK_BASE       = 'https://fflezcheck.atf.gov/FFLEzCheck/fflSearch';
	public const ACTION_CHANGE_FFL  = 'ffl_core_change_order_ffl';

	/** Record a customer's own Type 03 licence by hand (no backend lookup). */
	public const ACTION_SET_CR = 'ffl_core_set_order_cr';

	/** Take the FFL off an order entirely. */
	public const ACTION_REMOVE_FFL = 'ffl_core_remove_order_ffl';

	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'wp_ajax_' . self::ACTION_CHANGE_FFL, array( $this, 'handle_change_ffl' ) );
		// All three actions share ONE nonce (ACTION_CHANGE_FFL) because the
		// metabox prints exactly one; see require_authorized_request().
		add_action( 'wp_ajax_' . self::ACTION_SET_CR, array( $this, 'handle_set_cr' ) );
		add_action( 'wp_ajax_' . self::ACTION_REMOVE_FFL, array( $this, 'handle_remove_ffl' ) );
		// Render serial-number inputs inline within the WC Order Items table,
		// right below the product name (for firearm items only).
		add_action( 'woocommerce_after_order_itemmeta', array( $this, 'render_serial_inputs_inline' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_serial_assets' ) );
		// Render firearm_serials cleanly everywhere WooCommerce shows order-item
		// meta (admin, emails, order-received, My Account) — it stores an array, so
		// format it to a comma-joined string and give it a friendly label.
		add_filter( 'woocommerce_order_item_display_meta_key', array( $this, 'serial_meta_label' ), 10, 3 );
		add_filter( 'woocommerce_order_item_display_meta_value', array( $this, 'serial_meta_value' ), 10, 3 );
	}

	/**
	 * Relabel the firearm_serials meta key in WooCommerce's order-item meta display.
	 *
	 * @param string $display_key
	 * @param object $meta WC_Meta_Data (has ->key, ->value)
	 * @param mixed  $item
	 * @return string
	 */
	public function serial_meta_label( $display_key, $meta, $item ) {
		if ( $meta && isset( $meta->key ) && \FflCore\Serials::META_KEY === $meta->key ) {
			return __( 'Serial Number(s)', 'opengunstore' );
		}
		return $display_key;
	}

	/**
	 * Format the firearm_serials array value to a clean, comma-joined string so
	 * WooCommerce does not try to render a raw PHP array.
	 *
	 * @param string $display_value
	 * @param object $meta WC_Meta_Data (has ->key, ->value)
	 * @param mixed  $item
	 * @return string
	 */
	public function serial_meta_value( $display_value, $meta, $item ) {
		if ( $meta && isset( $meta->key ) && \FflCore\Serials::META_KEY === $meta->key ) {
			$value = is_array( $meta->value ) ? $meta->value : array( $meta->value );
			return esc_html( \FflCore\Serials::format_display( $value ) );
		}
		return $display_value;
	}

	/**
	 * Enqueue the panel CSS and the inline serial inputs' JS/CSS on the order screen.
	 */
	public function enqueue_serial_assets( $hook ): void {
		// WC order edit screens — legacy ('post.php' with shop_order post type) + HPOS
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_order_screen = false;
		if ( $screen ) {
			if ( $screen->id === 'shop_order' || $screen->post_type === 'shop_order' ) {
				$is_order_screen = true;
			}
			if ( strpos( (string) $screen->id, 'wc-orders' ) !== false ) {
				$is_order_screen = true;
			}
		}
		if ( ! $is_order_screen ) {
			return;
		}
		wp_register_script( 'ffl-core-serials', '', array( 'jquery' ), FFL_CORE_VERSION, true );
		wp_enqueue_script( 'ffl-core-serials' );
		wp_add_inline_script(
			'ffl-core-serials',
			$this->serial_inline_js()
		);
		wp_register_style( 'ffl-core-serials-css', false, array(), FFL_CORE_VERSION );
		wp_enqueue_style( 'ffl-core-serials-css' );
		wp_add_inline_style( 'ffl-core-serials-css', self::PANEL_CSS . self::SERIAL_CSS );
	}

	/**
	 * Serial inputs save themselves, once per item block: when focus leaves the
	 * block (not between its inputs) or on Enter.
	 *
	 * Every save adds an order note and calls WC_Order::save(), which delivers
	 * the order-updated webhook to the POS — so a line of three units must not
	 * produce three saves carrying partial serial sets.
	 *
	 * Clearing a serial that was saved is the one destructive edit (the POS
	 * reads the order's serials), so it waits for Enter instead of going out on
	 * blur. A save sends the item's WHOLE row set (the endpoint replaces the
	 * array), so an edit made while a request is in flight is queued and sent
	 * after it rather than raced against it — two overlapping requests could
	 * land out of order and put the older values back. A failed save leaves the
	 * typed value in place and the last-saved snapshot untouched, so leaving the
	 * block again retries.
	 */
	private function serial_inline_js(): string {
		$ajax_url = admin_url( 'admin-ajax.php' );
		$action   = AjaxHandler::ACTION_SAVE_SERIALS;
		$nonce    = wp_create_nonce( AjaxHandler::NONCE_ADMIN );
		$i18n     = (string) wp_json_encode(
			array(
				'saving'  => __( 'Saving…', 'opengunstore' ),
				'saved'   => __( 'Saved', 'opengunstore' ),
				'failed'  => __( 'Couldn\'t save', 'opengunstore' ),
				'confirm' => __( 'Press Enter to remove the serial', 'opengunstore' ),
			)
		);
		return <<<JS
(function(){
	var T = {$i18n};
	function getOrderId(){
		var q = new URLSearchParams(location.search);
		return q.get('id') || q.get('post') || '';
	}
	function values(block){
		var out = [];
		block.querySelectorAll('.ffl-core-serial-input').forEach(function(inp){
			out[parseInt(inp.dataset.idx, 10)] = (inp.value || '').trim();
		});
		return out;
	}
	function say(block, msg, kind){
		var el = block.querySelector('.ffl-core-serial-status');
		if (!el) return;
		el.textContent = msg;
		el.className = 'ffl-core-serial-status' + (kind ? ' is-' + kind : '');
		clearTimeout(block._clear);
		if (kind === 'ok') block._clear = setTimeout(function(){ el.textContent = ''; }, 2500);
	}
	// confirmed: the user pressed Enter, so a removal may go out.
	function save(block, confirmed){
		var vals = values(block);
		// Compare against what is saved, normalised by JSON.parse so PHP's
		// escaping of "/" and non-ASCII does not make every blur look like an edit.
		if (block._saved === undefined) block._saved = JSON.stringify(JSON.parse(block.dataset.values || '[]'));
		if (JSON.stringify(vals) === block._saved) { say(block, ''); return; }
		var before = JSON.parse(block._saved);
		var removes = before.some(function(v, i){ return v !== '' && (vals[i] || '') === ''; });
		if (removes && !confirmed && !block._confirmed) { say(block, T.confirm, 'warn'); return; }
		if (block._busy) { block._again = true; block._confirmed = block._confirmed || !!confirmed; return; }
		block._busy = true;
		say(block, T.saving, 'busy');
		var fd = new FormData();
		fd.append('action', '{$action}');
		fd.append('_nonce', '{$nonce}');
		fd.append('order_id', getOrderId());
		fd.append('serials', JSON.stringify({ [block.dataset.itemId]: vals }));
		// Only the units this screen changed are written; the rest keep what is
		// stored now (the POS may have named a gun since the page loaded).
		fd.append('before', JSON.stringify({ [block.dataset.itemId]: before }));
		// keepalive: a blur caused by clicking "Update" on the order still finishes.
		fetch('{$ajax_url}', { method:'POST', credentials:'same-origin', body: fd, keepalive: true })
			.then(function(r){ return r.json(); })
			.then(function(j){
				if (!(j && j.success)) throw new Error('rejected');
				block._saved = JSON.stringify(vals);
				say(block, T.saved, 'ok');
			})
			.catch(function(){
				block._again = false;
				say(block, T.failed, 'error');
			})
			.then(function(){
				block._busy = false;
				if (block._again) {
					var again = block._confirmed;
					block._again = false;
					block._confirmed = false;
					save(block, again);
				}
			});
		block._confirmed = false;
	}
	document.addEventListener('focusout', function(e){
		var block = e.target.closest && e.target.closest('.ffl-core-serial-block');
		if (!block || !e.target.classList.contains('ffl-core-serial-input')) return;
		// Moving between the inputs of one line is not leaving it.
		if (e.relatedTarget && block.contains(e.relatedTarget)) return;
		save(block, false);
	});
	document.addEventListener('keydown', function(e){
		if (e.key !== 'Enter' || e.isComposing || !e.target.classList || !e.target.classList.contains('ffl-core-serial-input')) return;
		// The order screen is one big form: Enter must not submit it.
		e.preventDefault();
		save(e.target.closest('.ffl-core-serial-block'), true);
	});
})();
JS;
	}

	/**
	 * Inline serial-number inputs — fires from woocommerce_after_order_itemmeta
	 * for each row in the order items table: one input per unit (never fewer than
	 * the serials already on record), saved by the script above.
	 */
	public function render_serial_inputs_inline( $item_id, $item, $product ): void {
		if ( ! $item instanceof \WC_Order_Item_Product || ! $product instanceof \WC_Product ) {
			return;
		}
		if ( ! ProductMeta::is_firearm( $product ) ) {
			return;
		}
		$qty     = max( 1, (int) $item->get_quantity() );
		$serials = (array) wc_get_order_item_meta( (int) $item_id, \FflCore\Serials::META_KEY, true );
		// Render one row per unit, but never fewer than the serials already on
		// record — otherwise reducing the line quantity would hide (and the next
		// save then drop) serials already recorded in the bound book.
		$rows = max( $qty, count( $serials ) );

		$padded = array();
		for ( $i = 0; $i < $rows; $i++ ) {
			$padded[ $i ] = isset( $serials[ $i ] ) ? trim( (string) $serials[ $i ] ) : '';
		}

		printf(
			'<div class="ffl-core-serial-block" data-item-id="%d" data-values="%s">',
			(int) $item_id,
			esc_attr( (string) wp_json_encode( $padded ) )
		);
		echo '<div class="ffl-core-serial-label">';
		echo esc_html( _n( 'Serial number', 'Serial numbers', $rows, 'opengunstore' ) );
		echo '</div>';
		foreach ( $padded as $idx => $v ) {
			echo '<div class="ffl-core-serial-row">';
			if ( $rows > 1 ) {
				printf( '<span class="ffl-core-idx">#%d</span>', (int) $idx + 1 );
			}
			printf(
				'<input type="text" class="ffl-core-serial-input" data-idx="%d" value="%s" maxlength="50" placeholder="%s" aria-label="%s" autocomplete="off" />',
				(int) $idx,
				esc_attr( $v ),
				esc_attr__( 'Serial number', 'opengunstore' ),
				/* translators: %d unit number on the order line */
				esc_attr( sprintf( __( 'Serial number, unit %d', 'opengunstore' ), (int) $idx + 1 ) )
			);
			echo '</div>';
		}
		echo '<span class="ffl-core-serial-status" role="status" aria-live="polite"></span>';
		echo '</div>';
	}

	private const SERIAL_CSS = <<<CSS
.ffl-core-serial-block { margin: 8px 0 4px 0; font-size: 12px; line-height: 1.5; max-width: 360px; }
.ffl-core-serial-block .ffl-core-serial-label { font-weight: 600; color: #50575e; margin-bottom: 2px; }
.ffl-core-serial-block .ffl-core-serial-row { display: flex; align-items: center; gap: 6px; margin-bottom: 4px; }
.ffl-core-serial-block .ffl-core-idx { color: #646970; font-size: 11px; min-width: 18px; }
.ffl-core-serial-block .ffl-core-serial-input { font-family: Consolas, Monaco, monospace; font-size: 12px; padding: 3px 6px; flex: 1; min-width: 160px; }
.ffl-core-serial-block .ffl-core-serial-status { display: block; min-height: 18px; font-size: 11px; color: #646970; }
.ffl-core-serial-block .ffl-core-serial-status.is-ok { color: #007017; }
.ffl-core-serial-block .ffl-core-serial-status.is-error { color: #b32d2e; }
.ffl-core-serial-block .ffl-core-serial-status.is-warn { color: #996800; }
CSS;

	private const PANEL_CSS = <<<CSS
.ffl-panel { font-size: 13px; line-height: 1.5; color: #1d2327; }
.ffl-panel p { margin: 0; }
.ffl-panel [hidden] { display: none !important; }
.ffl-pill { display: inline-block; padding: 1px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; line-height: 1.7; }
.ffl-pill--ok { background: #edfaef; color: #005c12; }
.ffl-pill--cr { background: #fcf9e8; color: #614200; }
.ffl-pill--none { background: #f0f0f1; color: #50575e; }
.ffl-pill--expired { background: #fcf0f1; color: #8a2424; }
.ffl-panel__expired { color: #b32d2e; font-weight: 600; }
.ffl-panel__who { margin-top: 10px; }
.ffl-panel__who > p + p { margin-top: 2px; }
.ffl-panel__name { font-size: 14px; font-weight: 600; }
.ffl-panel__muted { color: #646970; }
.ffl-panel__row { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 8px; margin-top: 12px; padding-top: 12px; border-top: 1px solid #f0f0f1; }
.ffl-panel__row .dashicons { color: #646970; }
.ffl-panel__row .is-ok { color: #007017; }
.ffl-panel__missing { color: #b32d2e; }
.ffl-panel .dashicons.is-missing { color: #b32d2e; }
.ffl-panel__row .ffl-msg { min-height: 0; margin: 0; }
.ffl-panel__hint { flex-basis: 100%; }
.ffl-panel__split { display: flex; flex-wrap: wrap; gap: 4px 32px; }
.ffl-panel__split h4 { display: flex; align-items: center; gap: 4px; margin: 0 0 2px; font-size: 13px; }
.ffl-panel__split ul, .ffl-panel__docs { margin: 0; padding: 0; list-style: none; }
.ffl-panel__docs { flex-basis: 100%; }
.ffl-panel__docs li { display: flex; align-items: center; gap: 8px; }
.ffl-panel__docs code { font-size: 12px; background: transparent; padding: 0; }
.ffl-panel__actions { display: flex; align-items: center; gap: 6px; margin-top: 12px; padding-top: 12px; border-top: 1px solid #f0f0f1; }
.ffl-panel__actions .ffl-menu__toggle .dashicons { line-height: 1.35; }
.ffl-menu { position: relative; }
.ffl-menu__list { position: absolute; top: 100%; left: 0; z-index: 100; min-width: 230px; margin-top: 4px; padding: 4px 0; background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; box-shadow: 0 2px 6px rgba(0,0,0,.15); }
.ffl-menu__item { display: block; width: 100%; padding: 6px 12px; border: 0; background: none; color: #2c3338; font: inherit; text-align: left; text-decoration: none; cursor: pointer; box-sizing: border-box; }
.ffl-menu__item:hover, .ffl-menu__item:focus-visible { background: #f0f0f1; color: #2271b1; outline: none; }
.ffl-menu__item:focus-visible { box-shadow: inset 0 0 0 2px #2271b1; }
.ffl-menu__item.is-destructive { color: #b32d2e; }
.ffl-menu__sep { height: 1px; margin: 4px 0; background: #dcdcde; }
.ffl-panel__form { margin-top: 12px; padding: 12px; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 4px; }
.ffl-panel__form-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.ffl-panel__form input[type=text] { width: 100%; max-width: 280px; font-family: Consolas, Monaco, monospace; }
.ffl-panel__form .ffl-panel__note { margin-top: 6px; }
.ffl-msg { min-height: 18px; margin-top: 6px; font-weight: 600; color: #646970; }
.ffl-msg.is-ok { color: #007017; }
.ffl-msg.is-error { color: #b32d2e; }
dialog.ffl-dialog { max-width: 420px; padding: 20px 24px; border: 0; border-radius: 4px; box-shadow: 0 3px 30px rgba(0,0,0,.3); }
dialog.ffl-dialog::backdrop { background: rgba(0,0,0,.5); }
.ffl-dialog p { margin: 0; }
.ffl-dialog .ffl-dialog__title { margin-bottom: 8px; font-size: 16px; font-weight: 600; }
.ffl-dialog__buttons { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }
.button.ffl-danger { background: #d63638; border-color: #d63638; color: #fff; }
.button.ffl-danger:hover, .button.ffl-danger:focus { background: #b32d2e; border-color: #b32d2e; color: #fff; }
.button.ffl-danger[disabled] { opacity: .6; }
CSS;

	public function add_meta_box(): void {
		$screens = array( 'shop_order' );

		$hpos = '';
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$hpos = (string) wc_get_page_screen_id( 'shop-order' );
		}
		if ( $hpos === '' && class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' ) ) {
			try {
				$hpos = (string) \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_screen();
			} catch ( \Throwable $e ) {
				$hpos = '';
			}
		}
		if ( $hpos !== '' && ! in_array( $hpos, $screens, true ) ) {
			$screens[] = $hpos;
		}

		foreach ( $screens as $screen ) {
			add_meta_box(
				self::METABOX_ID,
				__( 'FFL', 'opengunstore' ),
				array( $this, 'render' ),
				$screen,
				'normal',  // full-width below order details (was 'side')
				'high'
			);
		}
	}

	/**
	 * @param \WP_Post|\WC_Order $post_or_order
	 */
	public function render( $post_or_order ): void {
		$order = ( $post_or_order instanceof \WC_Order )
			? $post_or_order
			: wc_get_order( $post_or_order );

		if ( ! $order instanceof \WC_Order ) {
			echo '<p>' . esc_html__( 'Order not found.', 'opengunstore' ) . '</p>';
			return;
		}

		if ( $order->get_status() === 'auto-draft' ) {
			echo '<p>' . esc_html__( 'You must create the order before adding an FFL.', 'opengunstore' ) . '</p>';
			return;
		}

		$license    = (string) $order->get_meta( OrderMeta::KEY_LICENSE );
		$is_cr      = '' !== $license && 'yes' === (string) $order->get_meta( OrderMeta::KEY_IS_CR );
		$cr_enabled = OrderMeta::cr_enabled();

		printf(
			'<div class="ffl-panel" id="ffl-core-panel" data-order="%d" data-nonce="%s" data-i18n="%s">',
			(int) $order->get_id(),
			esc_attr( wp_create_nonce( self::ACTION_CHANGE_FFL ) ),
			esc_attr( (string) wp_json_encode( self::panel_strings() ) )
		);
		$this->render_summary( $order, $license, $is_cr );
		$this->render_ffl_copy( $order );
		$this->render_breakdown( $order );
		$this->render_documents( $order );
		$this->render_actions( $license, $is_cr, $cr_enabled );
		$this->render_change_form();
		if ( $cr_enabled ) {
			$this->render_cr_form( '' !== $license && ! $is_cr );
		}
		if ( '' !== $license ) {
			$this->render_remove_dialog( $is_cr );
		}
		echo '</div>';
		// The panel's script is plain text: nothing in it varies per order, the
		// order id, nonce and translated strings ride on the panel's data attributes.
		echo '<script>' . self::PANEL_JS . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant.
	}

	/** What the panel's script says, translated here because the script is a constant. */
	private static function panel_strings(): array {
		return array(
			'lookup'         => __( 'Looking up FFL…', 'opengunstore' ),
			'saving_cr'      => __( 'Saving C&R license…', 'opengunstore' ),
			'saved'          => __( 'Saved. Reloading…', 'opengunstore' ),
			'removing'       => __( 'Removing…', 'opengunstore' ),
			'removed'        => __( 'Removed. Reloading…', 'opengunstore' ),
			'uploading'      => __( 'Uploading…', 'opengunstore' ),
			'uploaded'       => __( 'Uploaded. Reloading…', 'opengunstore' ),
			'update_failed'  => __( 'Update failed.', 'opengunstore' ),
			/* translators: %s error message from the browser */
			'request_failed' => __( 'Request failed: %s', 'opengunstore' ),
			'dealer_invalid' => __( 'License must be 20 chars in X-XX-XXX-XX-XX-XXXXX format.', 'opengunstore' ),
			'cr_invalid'     => __( 'Enter a Type 03 license: X-XX-XXX-03-XX-XXXXX. The fourth group must be 03.', 'opengunstore' ),
		);
	}

	/**
	 * Caption for the signed-copy row.
	 *
	 * A C&R order has no dealer, so "signed copy" describes the wrong piece of
	 * paper — what staff need on file is the collector's own licence. Pure so
	 * the wording is assertable without a filesystem.
	 *
	 * @param string $state `on_file` (staff archive), `checkout` (the customer's
	 *                      own upload, C&R only) or `missing`.
	 */
	public static function ffl_copy_label( bool $is_cr, string $state ): string {
		if ( 'on_file' === $state ) {
			return $is_cr ? __( 'License copy on file', 'opengunstore' ) : __( 'Signed copy on file', 'opengunstore' );
		}
		if ( 'checkout' === $state ) {
			return __( 'License attached at checkout', 'opengunstore' );
		}
		return $is_cr ? __( 'No license copy', 'opengunstore' ) : __( 'No signed copy', 'opengunstore' );
	}

	/**
	 * Caption for the FFL-bound column of the shipment breakdown.
	 *
	 * Left alone, a C&R order said "Ships to FFL dealer:" a few inches below a
	 * card saying it ships to the collector's own address. Staff read both.
	 */
	public static function breakdown_ffl_heading( bool $is_cr ): string {
		return $is_cr
			? __( 'Ships to the collector (Type 03):', 'opengunstore' )
			: __( 'Ships to FFL dealer:', 'opengunstore' );
	}

	/**
	 * The collector's Type 03 licence as attached by the customer at checkout, or
	 * null when this order carries none.
	 *
	 * Reads the same `ffl_core_uploaded_documents` record the Customer Documents
	 * list renders, matched on the `cr_license` doc_type that `FflWidget.jsx` sets
	 * (`DocumentStorage::store_upload()` turns it into the `cr_license_<uuid>.ext`
	 * filename). Both storage channels write into the SAME directory and are served
	 * by the SAME download action, so the returned filename needs no special-casing
	 * downstream — only the naming convention ever differed.
	 *
	 * Returns the LAST match: the meta preserves upload order, so if a customer
	 * attached a corrected licence after a first attempt, the later file is the one
	 * staff must verify against.
	 *
	 * @return array{filename:string,size:int}|null
	 */
	private static function find_customer_cr_license( \WC_Order $order ): ?array {
		$docs = $order->get_meta( 'ffl_core_uploaded_documents' );
		if ( ! is_array( $docs ) ) {
			return null;
		}
		$found = null;
		foreach ( $docs as $doc ) {
			if ( ! is_array( $doc ) ) {
				continue;
			}
			if ( 'cr_license' !== (string) ( $doc['doc_type'] ?? '' ) ) {
				continue;
			}
			$filename = (string) ( $doc['filename'] ?? '' );
			if ( '' === $filename ) {
				continue;
			}
			$found = array(
				'filename' => $filename,
				'size'     => (int) ( $doc['size'] ?? 0 ),
			);
		}
		return $found;
	}

	/** Status pill, then who the order ships to. */
	private function render_summary( \WC_Order $order, string $license, bool $is_cr ): void {
		$expiry  = $this->parse_expiration( (string) $order->get_meta( OrderMeta::KEY_EXPIRATION ) );
		$expired = ! $is_cr && null !== $expiry && $this->is_expired( $expiry );
		if ( '' === $license ) {
			$pill = array( 'none', __( 'No FFL', 'opengunstore' ) );
		} elseif ( $is_cr ) {
			$pill = array( 'cr', __( 'C&R (Type 03)', 'opengunstore' ) );
		} elseif ( $expired ) {
			// A dealer can be on the order without having been checked against a
			// current list (the backend-error fallback), so "On ATF list" is only
			// claimed while the expiry we hold has not passed.
			$pill = array( 'expired', __( 'License expired', 'opengunstore' ) );
		} else {
			$pill = array( 'ok', __( 'On ATF list', 'opengunstore' ) );
		}
		printf( '<span class="ffl-pill ffl-pill--%s">%s</span>', esc_attr( $pill[0] ), esc_html( $pill[1] ) );
		if ( '' === $license ) {
			return;
		}

		$f = array(
			'street' => (string) $order->get_meta( OrderMeta::KEY_PREMISE_STREET ),
			'city'   => (string) $order->get_meta( OrderMeta::KEY_PREMISE_CITY ),
			'state'  => (string) $order->get_meta( OrderMeta::KEY_PREMISE_STATE ),
			'zip'    => (string) $order->get_meta( OrderMeta::KEY_PREMISE_ZIP ),
		);
		$name    = (string) $order->get_meta( OrderMeta::KEY_NAME );
		$phone   = (string) $order->get_meta( OrderMeta::KEY_PHONE );
		$expires = $this->format_expiration( (string) $order->get_meta( OrderMeta::KEY_EXPIRATION ) );

		echo '<div class="ffl-panel__who">';
		if ( $is_cr ) {
			// A Type 03 order carries a licence but no dealer; without this line
			// the card would be a bare number.
			echo '<p>' . esc_html__( 'Ships to the customer\'s address', 'opengunstore' ) . '</p>';
		} else {
			if ( '' !== $name ) {
				echo '<p class="ffl-panel__name">' . esc_html( $name ) . '</p>';
			}
			$address_lines = $this->format_address_lines( $f );
			if ( ! empty( $address_lines ) ) {
				echo '<p>' . nl2br( esc_html( implode( "\n", $address_lines ) ) ) . '</p>';
			}
		}
		echo '<p class="ffl-panel__muted"><code>' . esc_html( $license ) . '</code>';
		if ( '' !== $expires ) {
			if ( $expired ) {
				/* translators: %s expiry month and year, e.g. "May 2025" */
				echo ' · <span class="ffl-panel__expired">' . esc_html( sprintf( __( 'expired %s', 'opengunstore' ), $expires ) ) . '</span>';
			} else {
				/* translators: %s expiry month and year, e.g. "May 2027" */
				echo ' · ' . esc_html( sprintf( __( 'expires %s', 'opengunstore' ), $expires ) );
			}
		}
		echo '</p>';
		if ( ! $is_cr && '' !== $phone ) {
			echo '<p>' . esc_html( $this->format_phone( $phone ) ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * The signed-copy row. Keyed by license number so future orders to the same
	 * FFL automatically show "on file". No row without a license.
	 */
	private function render_ffl_copy( \WC_Order $order ): void {
		$license = (string) $order->get_meta( OrderMeta::KEY_LICENSE );
		if ( $license === '' ) {
			return;
		}
		$is_cr    = 'yes' === (string) $order->get_meta( OrderMeta::KEY_IS_CR );
		$store    = new DocumentStorage();
		$on_file  = $store->find_ffl_copy( $license );
		$dl_nonce = wp_create_nonce( AjaxHandler::NONCE_ACTION . '_dl' );

		// BUG-R2-2. `find_ffl_copy()` searches the STAFF ARCHIVE — one file per
		// licence number, deliberately reused across every order to that dealer. The
		// copy a customer uploads at checkout lands somewhere else entirely: the
		// order's own `ffl_core_uploaded_documents`, named `cr_license_<uuid>.ext`.
		//
		// On a dealer order that separation is correct and must stay: the signed FFL
		// copy is a document the DEALER signs and returns, genuinely not the same
		// artifact as whatever the customer attached. On a C&R order the two are the
		// SAME PIECE OF PAPER — the collector's own Type 03 licence — so the
		// separation degenerated into one screen contradicting itself: this row
		// printed "No signed copy" in red while the licence sat downloadable a few
		// inches below in Customer Documents.
		//
		// That is not cosmetic. A Type 03 cannot be verified automatically (ATF's
		// dealer file does not list collectors, and ezCheck cannot see them), so the
		// entire C&R lane rests on a human reading THAT upload. A row claiming it is
		// missing attacks exactly that step: staff chase a customer for a document
		// already supplied, or judge the order incomplete and hold the shipment.
		//
		// Fallback is therefore C&R-only, and only when the archive has nothing.
		$customer_copy = ( ! $on_file && $is_cr ) ? self::find_customer_cr_license( $order ) : null;

		$state    = $on_file ? 'on_file' : ( $customer_copy ? 'checkout' : 'missing' );
		$filename = $on_file ? $on_file['filename'] : ( $customer_copy ? $customer_copy['filename'] : '' );
		$sep      = ' <span class="ffl-panel__muted" aria-hidden="true">·</span> ';

		echo '<div class="ffl-panel__row">';
		if ( 'missing' === $state ) {
			echo '<span class="dashicons dashicons-warning is-missing" aria-hidden="true"></span>';
			echo '<span class="ffl-panel__missing">' . esc_html( self::ffl_copy_label( $is_cr, $state ) ) . '</span>';
		} else {
			echo '<span class="dashicons dashicons-yes-alt is-ok" aria-hidden="true"></span>';
			echo '<span>' . esc_html( self::ffl_copy_label( $is_cr, $state ) ) . '</span>';
			$dl_url = add_query_arg(
				array(
					'action'   => AjaxHandler::ACTION_DOWNLOAD_DOC,
					'_nonce'   => $dl_nonce,
					'filename' => rawurlencode( $filename ),
				),
				admin_url( 'admin-ajax.php' )
			);
			echo $sep; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant markup.
			printf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $dl_url ), esc_html__( 'Download', 'opengunstore' ) );
		}

		// Stays offered on the checkout fallback: nothing is in the archive yet, so
		// archiving the customer's copy for reuse is still a real action.
		echo $sep; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant markup.
		printf(
			'<button type="button" class="button-link" id="ffl-core-copy-upload" data-action="%s" data-nonce="%s" data-license="%s">%s</button>',
			esc_attr( AjaxHandler::ACTION_UPLOAD_FFL ),
			esc_attr( wp_create_nonce( AjaxHandler::NONCE_ADMIN ) ),
			esc_attr( $license ),
			esc_html( 'on_file' === $state ? __( 'Replace', 'opengunstore' ) : __( 'Upload', 'opengunstore' ) )
		);
		echo '<input type="file" id="ffl-core-copy-file" hidden accept="application/pdf,image/jpeg,image/png" />';
		echo '<span class="ffl-msg" id="ffl-core-copy-status" role="status" aria-live="polite"></span>';

		if ( 'checkout' === $state ) {
			// Without this the row reads as "done"; a Type 03 is only ever checked by eye.
			echo '<p class="ffl-panel__muted ffl-panel__hint">'
				. esc_html__( 'Verify the license number, expiry and premises address against this copy before shipping.', 'opengunstore' )
				. '</p>';
		}
		echo '</div>';
	}

	private function render_documents( \WC_Order $order ): void {
		$docs = $order->get_meta( 'ffl_core_uploaded_documents' );
		if ( ! is_array( $docs ) || empty( $docs ) ) {
			return;
		}
		$nonce = wp_create_nonce( AjaxHandler::NONCE_ACTION . '_dl' );

		echo '<div class="ffl-panel__row"><strong>' . esc_html__( 'Customer documents', 'opengunstore' ) . '</strong>';
		echo '<ul class="ffl-panel__docs">';
		foreach ( $docs as $doc ) {
			if ( ! is_array( $doc ) ) {
				continue;
			}
			$filename = isset( $doc['filename'] ) ? (string) $doc['filename'] : '';
			$size     = isset( $doc['size'] ) ? (int) $doc['size'] : 0;
			if ( $filename === '' ) {
				continue;
			}
			$dl = add_query_arg(
				array(
					'action'   => AjaxHandler::ACTION_DOWNLOAD_DOC,
					'_nonce'   => $nonce,
					'filename' => rawurlencode( $filename ),
				),
				admin_url( 'admin-ajax.php' )
			);
			echo '<li><code>' . esc_html( $filename ) . '</code>';
			echo '<span class="ffl-panel__muted">' . esc_html( number_format( $size / 1024, 1 ) . ' KB' ) . '</span>';
			printf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( $dl ), esc_html__( 'Download', 'opengunstore' ) );
			echo '</li>';
		}
		echo '</ul></div>';
	}

	/** Mixed orders only: which lines go to the dealer and which go home. */
	private function render_breakdown( \WC_Order $order ): void {
		// An absent meta key reads as '' — (array) of that is [''], a phantom row.
		$ffl_items     = array_filter( (array) $order->get_meta( '_ffl_shipment_items' ), 'is_array' );
		$regular_items = array_filter( (array) $order->get_meta( '_regular_shipment_items' ), 'is_array' );
		$type          = (string) $order->get_meta( '_order_shipment_type' );
		// Only a mixed order splits; otherwise everything goes one way and the
		// summary above already says where.
		if ( 'mixed' !== $type || ( empty( $ffl_items ) && empty( $regular_items ) ) ) {
			return;
		}

		$is_cr = 'yes' === (string) $order->get_meta( OrderMeta::KEY_IS_CR );
		echo '<div class="ffl-panel__row ffl-panel__split">';
		$cols = array(
			array( $ffl_items, self::breakdown_ffl_heading( $is_cr ), 'building' ),
			array( $regular_items, __( 'Ships to customer address:', 'opengunstore' ), 'admin-home' ),
		);
		foreach ( $cols as list( $items, $heading, $icon ) ) {
			if ( empty( $items ) ) {
				continue;
			}
			echo '<div>';
			printf(
				'<h4><span class="dashicons dashicons-%s" aria-hidden="true"></span>%s</h4>',
				esc_attr( $icon ),
				esc_html( $heading )
			);
			echo '<ul>';
			foreach ( $items as $it ) {
				$name = isset( $it['name'] ) ? (string) $it['name'] : '';
				$qty  = isset( $it['qty'] ) ? (int) $it['qty'] : 0;
				echo '<li>' . esc_html( $qty > 0 ? sprintf( '%s × %d', $name, $qty ) : $name ) . '</li>';
			}
			echo '</ul></div>';
		}
		echo '</div>';
	}

	/**
	 * Primary button plus the More menu.
	 *
	 * Add C&R is withheld with the lane — including on an order that is already
	 * C&R, because handle_set_cr() refuses either way and a button that always
	 * errors is worse than none. Change dealer and Remove stay available: they are
	 * how such an order gets corrected. No item, no menu.
	 */
	private function render_actions( string $license, bool $is_cr, bool $cr_enabled ): void {
		$has_license = '' !== $license;
		$items       = array();
		if ( $cr_enabled ) {
			$items[] = sprintf(
				'<button type="button" role="menuitem" class="ffl-menu__item" id="ffl-core-cr-btn" data-open="ffl-core-cr-form">%s</button>',
				esc_html( $is_cr ? __( 'Change C&R number', 'opengunstore' ) : __( 'Add C&R (03) license', 'opengunstore' ) )
			);
		}
		if ( $has_license && ! $is_cr ) {
			// ezCheck only lists dealers; ATF's public lookup has no Type 03
			// records at all, so the link would always come back "not found" and
			// read as evidence the licence is fake.
			$items[] = sprintf(
				'<a role="menuitem" class="ffl-menu__item" href="%s" target="_blank" rel="noopener">%s</a>',
				esc_url( $this->build_ezcheck_url( $license ) ),
				esc_html__( 'Open in ATF eZ Check', 'opengunstore' )
			);
		}
		if ( $has_license ) {
			if ( $items ) {
				$items[] = '<div class="ffl-menu__sep" role="separator"></div>';
			}
			$items[] = sprintf(
				'<button type="button" role="menuitem" class="ffl-menu__item is-destructive" id="ffl-core-remove-btn" data-dialog="ffl-core-remove-dialog">%s</button>',
				esc_html( $is_cr ? __( 'Remove C&R license', 'opengunstore' ) : __( 'Remove dealer', 'opengunstore' ) )
			);
		}

		echo '<div class="ffl-panel__actions">';
		printf(
			'<button type="button" class="button" id="ffl-core-change-btn" data-open="ffl-core-change-form">%s</button>',
			esc_html( $has_license && ! $is_cr ? __( 'Change dealer', 'opengunstore' ) : __( 'Add dealer', 'opengunstore' ) )
		);
		if ( $items ) {
			echo '<div class="ffl-menu">';
			printf(
				'<button type="button" class="button ffl-menu__toggle" id="ffl-core-more-btn" aria-haspopup="menu" aria-expanded="false" aria-controls="ffl-core-more-menu" aria-label="%s"><span class="dashicons dashicons-ellipsis" aria-hidden="true"></span></button>',
				esc_attr__( 'More actions', 'opengunstore' )
			);
			echo '<div class="ffl-menu__list" id="ffl-core-more-menu" role="menu" hidden>';
			echo implode( '', $items ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each item is built from escaped parts above.
			echo '</div></div>';
		}
		echo '</div>';
	}

	/** One license field, revealed by Change dealer / Add C&R. A div, not a form: the order screen is already one. */
	private function render_license_form( string $id, string $kind, string $action, string $label, string $placeholder, string $save, string $note = '' ): void {
		printf(
			'<div class="ffl-panel__form" id="%s" data-kind="%s" data-action="%s" hidden>',
			esc_attr( $id ),
			esc_attr( $kind ),
			esc_attr( $action )
		);
		echo '<div class="ffl-panel__form-row">';
		printf( '<label class="screen-reader-text" for="%1$s-input">%2$s</label>', esc_attr( $id ), esc_html( $label ) );
		printf(
			'<input type="text" id="%s-input" maxlength="20" placeholder="%s" autocomplete="off" spellcheck="false">',
			esc_attr( $id ),
			esc_attr( $placeholder )
		);
		printf( '<button type="button" class="button button-primary" data-save>%s</button>', esc_html( $save ) );
		echo '<button type="button" class="button-link" data-close>' . esc_html__( 'Cancel', 'opengunstore' ) . '</button>';
		echo '</div>';
		if ( '' !== $note ) {
			echo '<p class="ffl-panel__note ffl-panel__muted">' . esc_html( $note ) . '</p>';
		}
		echo '<div class="ffl-msg" role="status" aria-live="polite"></div>';
		echo '</div>';
	}

	private function render_change_form(): void {
		$this->render_license_form(
			'ffl-core-change-form',
			'dealer',
			self::ACTION_CHANGE_FFL,
			__( 'FFL license number', 'opengunstore' ),
			'X-XX-XXX-XX-XX-XXXXX',
			__( 'Save', 'opengunstore' )
		);
	}

	/**
	 * Manual entry for a customer's own C&R (Type 03) licence.
	 *
	 * A separate form from Change dealer on purpose: that one looks the number up
	 * and refuses anything the backend does not know, which is every Type 03
	 * licence ever issued (ATF's monthly file excludes them). Sharing one form
	 * would mean weakening the dealer lookup for everybody.
	 *
	 * @param bool $replaces_dealer The order currently ships to a dealer, which
	 *                              saving this removes — the one consequence that
	 *                              is not visible from the form itself.
	 */
	private function render_cr_form( bool $replaces_dealer ): void {
		$this->render_license_form(
			'ffl-core-cr-form',
			'cr',
			self::ACTION_SET_CR,
			__( 'C&R license number', 'opengunstore' ),
			'X-XX-XXX-03-XX-XXXXX',
			__( 'Save', 'opengunstore' ),
			$replaces_dealer ? __( 'Replaces the dealer. The order ships to the customer\'s address.', 'opengunstore' ) : ''
		);
	}

	/**
	 * Two-step confirm for Remove, as a native <dialog>: modal, focus-trapped and
	 * closed by Esc without code. Deliberately NOT window.confirm(): a native
	 * browser prompt blocks the whole browser, which stops automated verification
	 * dead and cannot be dismissed from a script.
	 */
	private function render_remove_dialog( bool $is_cr ): void {
		printf(
			'<dialog class="ffl-dialog" id="ffl-core-remove-dialog" aria-labelledby="ffl-core-remove-title" aria-describedby="ffl-core-remove-body" data-action="%s">',
			esc_attr( self::ACTION_REMOVE_FFL )
		);
		echo '<p class="ffl-dialog__title" id="ffl-core-remove-title">'
			. esc_html( $is_cr ? __( 'Remove the C&R license?', 'opengunstore' ) : __( 'Remove the dealer?', 'opengunstore' ) )
			. '</p>';
		echo '<p id="ffl-core-remove-body">'
			. esc_html( $is_cr ? __( 'The order will have no FFL on file.', 'opengunstore' ) : __( 'The order ships to the customer\'s address again.', 'opengunstore' ) )
			. '</p>';
		echo '<div class="ffl-msg" role="status" aria-live="polite"></div>';
		echo '<div class="ffl-dialog__buttons">';
		echo '<button type="button" class="button" data-close autofocus>' . esc_html__( 'Cancel', 'opengunstore' ) . '</button>';
		echo '<button type="button" class="button ffl-danger" id="ffl-core-remove-yes">'
			. esc_html( $is_cr ? __( 'Remove C&R license', 'opengunstore' ) : __( 'Remove dealer', 'opengunstore' ) )
			. '</button>';
		echo '</div></dialog>';
	}

	private const PANEL_JS = <<<'JS'
(function(){
	var root = document.getElementById('ffl-core-panel');
	if (!root) return;
	// Same pattern as OrderMeta::CR_LICENSE_REGEX. The server re-checks it, so a
	// stale page cannot bypass the gate; this copy only saves a round trip.
	var CR_RE = /^\d-\d{2}-\d{3}-03-[0-9A-Za-z]{2}-\d{5}$/;
	var T = JSON.parse(root.dataset.i18n);

	function msg(el, text, kind){
		if (!el) return;
		el.textContent = text;
		el.classList.remove('is-ok', 'is-error');
		if (kind) el.classList.add('is-' + kind);
	}

	// Every action POSTs to admin-ajax and reloads on success (the card is
	// server-rendered); only the action, nonce and payload differ.
	function post(action, nonce, fields, el, busy, done, onFail){ // busy, done: keys of T
		msg(el, T[busy]);
		var fd = new FormData();
		fd.append('action', action);
		fd.append('_nonce', nonce);
		fd.append('order_id', root.dataset.order);
		Object.keys(fields).forEach(function(k){ fd.append(k, fields[k]); });
		fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: fd })
			.then(function(r){ return r.json(); })
			.then(function(j){
				if (j && j.success) {
					msg(el, T[done], 'ok');
					setTimeout(function(){ window.location.reload(); }, 600);
				} else {
					msg(el, (j && j.data && j.data.message) ? j.data.message : T.update_failed, 'error');
					if (onFail) onFail();
				}
			})
			.catch(function(e){
				msg(el, T.request_failed.replace('%s', e.message), 'error');
				if (onFail) onFail();
			});
	}

	// ---- More menu ---------------------------------------------------------
	var toggle = document.getElementById('ffl-core-more-btn');
	var list = document.getElementById('ffl-core-more-menu');
	function items(){ return Array.prototype.slice.call(list.querySelectorAll('[role=menuitem]')); }
	function setMenu(open, focus){
		if (!list) return;
		list.hidden = !open;
		toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
		// The metabox clips overflow, so a menu that hangs below the card would be
		// cut off: make room for it while it is open.
		root.style.paddingBottom = '';
		if (open) {
			var over = list.getBoundingClientRect().bottom - root.getBoundingClientRect().bottom;
			if (over > 0) root.style.paddingBottom = Math.ceil(over) + 8 + 'px';
		}
		if (open && focus) items()[0].focus();
		if (!open && focus) toggle.focus();
	}
	if (toggle && list) {
		toggle.addEventListener('click', function(){ setMenu(list.hidden, true); });
		toggle.addEventListener('keydown', function(e){
			if (e.key === 'ArrowDown') { e.preventDefault(); setMenu(true, true); }
		});
		list.addEventListener('keydown', function(e){
			var all = items(), i = all.indexOf(document.activeElement);
			if (e.key === 'ArrowDown') { e.preventDefault(); all[(i + 1) % all.length].focus(); }
			else if (e.key === 'ArrowUp') { e.preventDefault(); all[(i - 1 + all.length) % all.length].focus(); }
			else if (e.key === 'Home') { e.preventDefault(); all[0].focus(); }
			else if (e.key === 'End') { e.preventDefault(); all[all.length - 1].focus(); }
			else if (e.key === 'Escape') { e.preventDefault(); setMenu(false, true); }
			else if (e.key === 'Tab') { setMenu(false, false); }
		});
		document.addEventListener('click', function(e){
			if (!list.hidden && !toggle.parentNode.contains(e.target)) setMenu(false, false);
		});
	}

	// ---- License forms and the remove dialog -------------------------------
	function showForm(form){
		root.querySelectorAll('.ffl-panel__form').forEach(function(f){ f.hidden = (f !== form); });
		setMenu(false, false);
		var input = form.querySelector('input');
		if (input) { input.focus(); input.select(); }
	}

	function submitForm(form){
		var input = form.querySelector('input');
		var out = form.querySelector('.ffl-msg');
		var btn = form.querySelector('[data-save]');
		if (btn.disabled) return;
		var v = (input.value || '').trim();
		var busy = 'lookup';
		if (form.dataset.kind === 'cr') {
			v = v.replace(/\s+/g, '').toUpperCase();
			if (!CR_RE.test(v)) {
				msg(out, T.cr_invalid, 'error');
				return;
			}
			busy = 'saving_cr';
		} else if (v.length !== 20 || v.indexOf('-') < 0) {
			msg(out, T.dealer_invalid, 'error');
			return;
		}
		btn.disabled = true;
		post(form.dataset.action, root.dataset.nonce, { license_number: v }, out, busy, 'saved', function(){ btn.disabled = false; });
	}

	root.addEventListener('click', function(e){
		var t = e.target.closest('[data-open],[data-dialog],[data-close],[data-save],#ffl-core-remove-yes');
		if (!t || !root.contains(t)) return;
		if (t.dataset.open) {
			showForm(document.getElementById(t.dataset.open));
		} else if (t.dataset.dialog) {
			setMenu(false, false);
			document.getElementById(t.dataset.dialog).showModal();
		} else if (t.hasAttribute('data-close')) {
			var dlg = t.closest('dialog');
			if (dlg) { dlg.close(); return; }
			t.closest('.ffl-panel__form').hidden = true;
		} else if (t.hasAttribute('data-save')) {
			submitForm(t.closest('.ffl-panel__form'));
		} else {
			var d = t.closest('dialog');
			t.disabled = true;
			post(d.dataset.action, root.dataset.nonce, {}, d.querySelector('.ffl-msg'), 'removing', 'removed', function(){ t.disabled = false; });
		}
	});

	root.addEventListener('keydown', function(e){
		var input = e.target.closest && e.target.closest('.ffl-panel__form input');
		if (!input) return;
		var form = input.closest('.ffl-panel__form');
		if (e.key === 'Enter') {
			// The order screen is one big form: Enter must not submit it.
			e.preventDefault();
			submitForm(form);
		} else if (e.key === 'Escape') {
			form.hidden = true;
		}
	});

	var cr = root.querySelector('.ffl-panel__form[data-kind=cr] input');
	if (cr) cr.addEventListener('input', function(){
		// Upper-case and strip spaces, but never auto-insert dashes: that breaks
		// pasting a number that already has them.
		cr.value = (cr.value || '').replace(/\s+/g, '').toUpperCase();
	});

	// ---- Signed copy upload ------------------------------------------------
	var up = document.getElementById('ffl-core-copy-upload');
	var file = document.getElementById('ffl-core-copy-file');
	if (up && file) {
		up.addEventListener('click', function(){ file.click(); });
		file.addEventListener('change', function(){
			if (!file.files || !file.files[0]) return;
			post(up.dataset.action, up.dataset.nonce, { license_number: up.dataset.license, file: file.files[0] },
				document.getElementById('ffl-core-copy-status'), 'uploading', 'uploaded', function(){ file.value = ''; });
		});
	}
})();
JS;

	/**
	 * eZ Check accepts: licsRegn, licsDis, licsSeq (region, district, sequence).
	 * License format: R-DD-CCC-TT-EE-SSSSS — we extract R, DD, SSSSS.
	 */
	private function build_ezcheck_url( string $license ): string {
		$parts = explode( '-', $license );
		if ( count( $parts ) !== 6 ) {
			return 'https://fflezcheck.atf.gov/FFLEzCheck/';
		}
		return add_query_arg(
			array(
				'licsRegn' => $parts[0],
				'licsDis'  => $parts[1],
				'licsSeq'  => $parts[5],
			),
			self::EZCHECK_BASE
		);
	}

	/**
	 * Format an expiration value for human display.
	 *
	 * ATF month-CSV imports only contain the 2-char in-license expiration code
	 * (e.g. "7C") which is an internal ATF identifier, NOT a human-readable
	 * date — there's no public lookup table. We have no way to convert it to
	 * a real date offline.
	 *
	 * For a real date (4-digit YYMM, ISO YYYY-MM-DD, or YYYY-MM), return a
	 * formatted version. Otherwise return empty string so the caller hides the
	 * row entirely (admin can verify the actual date via the ATF ezCheck
	 * button which links directly to fflezcheck.atf.gov).
	 */
	private function format_expiration( string $exp ): string {
		$parsed = $this->parse_expiration( $exp );
		return null === $parsed ? '' : $this->month_year( $parsed[0], $parsed[1] );
	}

	/**
	 * The licence's expiry month, or null when the stored value is not a date.
	 *
	 * @return array{0:int,1:int}|null [ month 1-12, year ]
	 */
	private function parse_expiration( string $exp ): ?array {
		$exp = trim( $exp );
		// ISO format YYYY-MM-DD or YYYY-MM
		if ( preg_match( '/^(\d{4})-(\d{2})(?:-\d{2})?$/', $exp, $m ) ) {
			$month = (int) $m[2];
			$year  = (int) $m[1];
		} elseif ( preg_match( '/^\d{4}$/', $exp ) ) { // 4-digit YYMM
			$month = (int) substr( $exp, 2, 2 );
			$year  = 2000 + (int) substr( $exp, 0, 2 );
		} else {
			// '' or the 2-char ATF expiration code (e.g. "7C", "00") — not a real date.
			return null;
		}
		return ( $month >= 1 && $month <= 12 ) ? array( $month, $year ) : null;
	}

	/** A licence runs to the end of its expiry month. */
	private function is_expired( array $parsed ): bool {
		return $parsed[1] * 12 + $parsed[0] < (int) gmdate( 'Y' ) * 12 + (int) gmdate( 'n' );
	}

	/** "May 2027", in the site language. */
	private function month_year( int $month, int $year ): string {
		return wp_date( 'M Y', (int) gmmktime( 0, 0, 0, $month, 1, $year ), new \DateTimeZone( 'UTC' ) );
	}

	private function format_phone( string $phone ): string {
		$digits = preg_replace( '/\D+/', '', $phone );
		if ( strlen( $digits ) === 10 ) {
			return sprintf( '(%s) %s-%s', substr( $digits, 0, 3 ), substr( $digits, 3, 3 ), substr( $digits, 6, 4 ) );
		}
		return $phone;
	}

	private function format_address_lines( array $f ): array {
		$lines = array();
		if ( $f['street'] !== '' ) {
			$lines[] = $f['street'];
		}
		$line2_parts = array_filter( array( $f['city'], $f['state'], $f['zip'] ), 'strlen' );
		if ( ! empty( $line2_parts ) ) {
			$line2 = $f['city'];
			if ( $f['state'] !== '' ) {
				$line2 .= ( $line2 !== '' ? ', ' : '' ) . $f['state'];
			}
			if ( $f['zip'] !== '' ) {
				$line2 .= ( $line2 !== '' ? ' ' : '' ) . $f['zip'];
			}
			$lines[] = $line2;
		}
		return $lines;
	}

	/**
	 * Capability + nonce + order resolution, shared by all three order actions.
	 *
	 * One implementation rather than three copies: these are the only things
	 * standing between a firearm order's destination and any logged-in visitor,
	 * and a copy that drifts is a copy that stops checking.
	 *
	 * All three verify against ACTION_CHANGE_FFL because the metabox prints
	 * exactly one nonce. Each rejection path SENDS and then returns null; the
	 * real wp_send_json_error() ends the request, and returning as well means
	 * the handler is correct even where it does not.
	 */
	private function require_authorized_request(): ?\WC_Order {
		if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Forbidden', 'opengunstore' ) ), 403 );
			return null;
		}
		$nonce = isset( $_POST['_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::ACTION_CHANGE_FFL ) ) {
			wp_send_json_error( array( 'message' => __( 'Bad nonce', 'opengunstore' ) ), 403 );
			return null;
		}
		$order_id = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found', 'opengunstore' ) ), 404 );
			return null;
		}
		return $order;
	}

	/** The login name to attribute an order-screen action to, for the audit note. */
	private function operator(): string {
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$name = is_object( $user ) && isset( $user->user_login ) ? (string) $user->user_login : '';
		return '' !== $name ? $name : __( 'an administrator', 'opengunstore' );
	}

	/**
	 * AJAX: record the customer's own C&R (Type 03) licence on the order.
	 *
	 * Deliberately does NOT consult the backend. Its dealer file comes from
	 * ATF's monthly export, which by policy contains no Type 03 collectors — a
	 * lookup here could only ever fail. Validity is established by a human
	 * reading the licence copy, and again in the POS dispose dialog before any
	 * firearm moves. What we enforce here is the FORMAT, which is also the
	 * type gate: group 4 must be `03`.
	 */
	public function handle_set_cr(): void {
		$order = $this->require_authorized_request();
		if ( null === $order ) {
			return;
		}
		// The site switch gates this action too, not just checkout. A kill
		// switch with a bypass is not a kill switch: if the lane was closed
		// because something downstream broke (FastBound refusing Type 03
		// contacts, say), this path would go on manufacturing orders that jam
		// at dispose. Change FFL and Remove FFL are deliberately NOT gated —
		// they are how staff correct C&R orders that already exist, and those
		// have to stay fixable after the lane is closed.
		if ( ! OrderMeta::cr_enabled() ) {
			wp_send_json_error(
				array( 'message' => __( 'C&R (Type 03) transfers are switched off for this store. Enable them in OpenGunstore → Store first.', 'opengunstore' ) ),
				409
			);
			return;
		}
		$license = isset( $_POST['license_number'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['license_number'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- require_authorized_request() verified it.
		$license = strtoupper( trim( $license ) );
		if ( ! preg_match( OrderMeta::CR_LICENSE_REGEX, $license ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Invalid C&R license format — the fourth group must be 03 (X-XX-XXX-03-XX-XXXXX).', 'opengunstore' ) ),
				422
			);
			return;
		}

		$previous         = (string) $order->get_meta( OrderMeta::KEY_LICENSE );
		$previous_premise = (string) $order->get_meta( OrderMeta::KEY_PREMISE_STREET );
		$already_cr       = 'yes' === (string) $order->get_meta( OrderMeta::KEY_IS_CR );

		// Idempotent. A repeated submission of the SAME number must not bump the
		// revision: the POS treats every bump as an authoritative change and
		// discards the staff's C&R verification (name, premise, expiry), which
		// would send them back through the dispose dialog for nothing.
		if ( $already_cr && $previous === $license ) {
			wp_send_json_success(
				array(
					'state'            => OrderMeta::STATE_CR,
					'license_number'   => $license,
					'rev'              => (int) $order->get_meta( OrderMeta::KEY_FFL_REV ),
					'warnings'         => array(),
					'address_restored' => false,
					'changed'          => false,
				)
			);
			return;
		}

		OrderMeta::write_ffl_meta( $order, OrderMeta::cr_fields( $license ) );
		$order->update_meta_data( OrderMeta::KEY_IS_CR, 'yes' );

		// A collector receives the firearm personally, so undo any dealer
		// address we put on the order.
		$address_restored = ShippingOverride::restore_customer_address( $order );

		$rev      = OrderMeta::bump_ffl_rev( $order, OrderMeta::STATE_CR );
		$warnings = $this->cr_restriction_warnings( $order );

		$order->add_order_note(
			sprintf(
				/* translators: %1$s operator login, %2$s C&R license number */
				__( 'C&R (Type 03) transfer set by %1$s: %2$s. The order ships to the customer\'s own address.', 'opengunstore' ),
				$this->operator(),
				$license
			)
		);
		$this->note_address_outcome( $order, $address_restored, '' !== trim( $previous_premise ) );
		foreach ( $warnings as $warning ) {
			$order->add_order_note( $warning );
		}
		// Last, and always: WC_Order::save() is what fires the `order.updated`
		// webhook the POS backfill listens to. Without it the revision bump
		// above exists only in this database.
		$order->save();

		wp_send_json_success(
			array(
				'state'            => OrderMeta::STATE_CR,
				'license_number'   => $license,
				'rev'              => $rev,
				'warnings'         => $warnings,
				'address_restored' => $address_restored,
				'changed'          => true,
			)
		);
	}

	/**
	 * AJAX: take the FFL off the order entirely.
	 *
	 * Keys are DELETED rather than blanked — the POS distinguishes "absent" from
	 * "empty string", and the authoritative "this order has no FFL" signal is
	 * the state enum written by the bump, not the emptiness of the fields.
	 */
	public function handle_remove_ffl(): void {
		$order = $this->require_authorized_request();
		if ( null === $order ) {
			return;
		}

		$previous = (string) $order->get_meta( OrderMeta::KEY_LICENSE );
		if ( '' === trim( $previous ) ) {
			// Nothing to remove: report it and change nothing. No bump, no note,
			// no save — an order.updated webhook here would be a lie.
			wp_send_json_success(
				array(
					'state'            => OrderMeta::STATE_NONE,
					'removed'          => false,
					'rev'              => (int) $order->get_meta( OrderMeta::KEY_FFL_REV ),
					'address_restored' => false,
				)
			);
			return;
		}

		$was_cr           = 'yes' === (string) $order->get_meta( OrderMeta::KEY_IS_CR );
		$previous_name    = (string) $order->get_meta( OrderMeta::KEY_NAME );
		$previous_premise = (string) $order->get_meta( OrderMeta::KEY_PREMISE_STREET );

		OrderMeta::clear_ffl_meta( $order );
		$address_restored = ShippingOverride::restore_customer_address( $order );
		$rev              = OrderMeta::bump_ffl_rev( $order, OrderMeta::STATE_NONE );

		if ( $was_cr ) {
			$descriptor = __( 'C&R (Type 03) transfer', 'opengunstore' );
		} elseif ( '' !== trim( $previous_name ) ) {
			$descriptor = $previous_name;
		} else {
			$descriptor = __( 'unnamed dealer', 'opengunstore' );
		}
		$order->add_order_note(
			sprintf(
				/* translators: %1$s operator login, %2$s previous license number, %3$s previous dealer name */
				__( 'FFL removed by %1$s. Previous: %2$s (%3$s). This order now has no FFL on file.', 'opengunstore' ),
				$this->operator(),
				$previous,
				$descriptor
			)
		);
		$this->note_address_outcome( $order, $address_restored, ! $was_cr && '' !== trim( $previous_premise ) );
		$order->save();

		wp_send_json_success(
			array(
				'state'            => OrderMeta::STATE_NONE,
				'removed'          => true,
				'rev'              => $rev,
				'address_restored' => $address_restored,
			)
		);
	}

	/**
	 * Leave staff a note about what happened to the shipping address.
	 *
	 * The second branch is the important one. On an order created before the
	 * address snapshot existed there is nothing to restore, so the order keeps
	 * the old dealer's premise while its FFL card now says it ships to the
	 * customer. We refuse to guess an address — but staying silent about it is
	 * how a firearm reaches the wrong door, so the mismatch is written down.
	 *
	 * It has to stay rare to stay meaningful, which is why the marker is
	 * consulted rather than the dealer's premise meta. That meta is written
	 * unconditionally, while the address is only overwritten when
	 * ShippingOverride::plan() says so — a mixed cart in the default mode never
	 * is. Inferring from the premise alone cried wolf on every mixed order.
	 *
	 * @param bool $had_dealer_premise Whether the removed FFL had a premise at
	 *                                 all — i.e. whether an override was even
	 *                                 possible. Used only for orders that
	 *                                 predate the marker, where it is the best
	 *                                 signal available.
	 */
	private function note_address_outcome( \WC_Order $order, bool $restored, bool $had_dealer_premise ): void {
		if ( $restored ) {
			$order->add_order_note( __( 'Shipping address restored to the customer\'s original address.', 'opengunstore' ) );
			return;
		}
		$is_customer_address = ShippingOverride::shipping_is_customer_address( $order );
		if ( true === $is_customer_address ) {
			return; // Known never to have been overridden — nothing to warn about.
		}
		if ( false === $is_customer_address || $had_dealer_premise ) {
			$order->add_order_note( __( 'Shipping address still shows the previous FFL premise — verify it manually.', 'opengunstore' ) );
		}
	}

	/**
	 * Ship-restriction re-check for a C&R order, as WARNINGS rather than a block.
	 *
	 * Non-blocking on purpose: the guard's documented v1 boundary is the two
	 * shopper checkout paths, and orders edited in wp-admin have never been
	 * subject to it. Silently widening that here would start rejecting staff
	 * corrections on already-paid orders. Surfacing it — in the response and in
	 * an order note — gives staff the same information without the surprise.
	 *
	 * @return array<int,string>
	 */
	private function cr_restriction_warnings( \WC_Order $order ): array {
		if ( ! class_exists( '\\FflCore\\RestrictedStatesGuard' ) ) {
			return array();
		}
		$ship_state = (string) ( $order->get_shipping_state() ?: $order->get_billing_state() );
		$result     = RestrictedStatesGuard::check_order(
			$order,
			RestrictedStatesGuard::guard_ffl_for_selection( array( 'is_cr' => true ), $ship_state )
		);
		if ( RestrictedStates::BLOCK !== $result['outcome'] ) {
			return array();
		}
		// Always the C&R wording here — this method only runs on the Add C&R path.
		return array( RestrictedStates::block_message( $result, true ) );
	}

	/**
	 * AJAX: look up a license number via our backend and overwrite the order's
	 * FFL meta. Used by the "Change FFL" form.
	 */
	public function handle_change_ffl(): void {
		$order = $this->require_authorized_request();
		if ( null === $order ) {
			return;
		}
		$license = isset( $_POST['license_number'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['license_number'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- require_authorized_request() verified it.
		if ( ! preg_match( OrderMeta::LICENSE_REGEX, $license ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid FFL number format', 'opengunstore' ) ), 422 );
			return;
		}

		$result = FflLookup::get( $license );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 502 );
			return;
		}
		if ( ! is_array( $result ) || empty( $result['license_number'] ) ) {
			wp_send_json_error( array( 'message' => __( 'FFL not found in database', 'opengunstore' ) ), 404 );
			return;
		}

		// May we file the address currently on this order as "the customer's
		// original"? Only when it is KNOWN to be theirs.
		//
		// The marker, not the licence, is the right question. Checking "is there
		// no FFL yet?" got the common cases right but missed a real one: a C&R
		// order whose address was already restored (Add C&R puts the customer's
		// address back and consumes the snapshot) is perfectly capturable, yet
		// carries a licence — so the old test refused, and the customer's
		// address became unrecoverable from that point on.
		//
		// Null — an order predating the marker — stays a refusal. Getting this
		// wrong the other way files a DEALER address as the customer's, and a
		// later Remove FFL then "restores" a firearm's destination to the wrong
		// dealer while reporting success.
		$capture_original = true === ShippingOverride::shipping_is_customer_address( $order );

		// Read the address BEFORE apply_to_order() overwrites it. On the branch
		// where we refuse to snapshot, this is the last moment it exists: after
		// the override it is on no field of this order (billing differs whenever
		// the shopper used ship-to-different-address), and WooCommerce does not
		// record address changes in order notes. For a firearm order that value
		// is "where these guns were originally going", so it gets written down
		// even though we will not claim to know whose address it was.
		$address_before = ShippingOverride::read_shipping_fields( $order );

		// Persist
		$map = array(
			OrderMeta::KEY_LICENSE        => 'license_number',
			OrderMeta::KEY_EXPIRATION     => 'expiration_date',
			OrderMeta::KEY_NAME           => 'license_name',
			OrderMeta::KEY_PHONE          => 'voice_phone',
			OrderMeta::KEY_PREMISE_STREET => 'premise_street',
			OrderMeta::KEY_PREMISE_CITY   => 'premise_city',
			OrderMeta::KEY_PREMISE_STATE  => 'premise_state',
			OrderMeta::KEY_PREMISE_ZIP    => 'premise_zip',
		);
		// Overwrite EVERY field from the new record (blank when the backend omits
		// one) so a partial record can't leave the previous FFL's stale premise
		// values mixed in with the new dealer's identity.
		foreach ( $map as $meta_key => $src_key ) {
			$order->update_meta_data( $meta_key, sanitize_text_field( (string) ( $result[ $src_key ] ?? '' ) ) );
		}
		// This order now goes to a real dealer. Dropping the C&R marker matters
		// downstream: the POS keys `is_cr_transfer` off it and would otherwise
		// keep trying to book a Type 03 FastBound contact for a number that is
		// not one.
		$order->delete_meta_data( OrderMeta::KEY_IS_CR );

		// Keep the order's shipping address in sync with the new FFL. The
		// shipment type was computed from the customer's state at order create,
		// so prefer the stored value; fall back to recomputing for legacy orders.
		$shipment_type = (string) $order->get_meta( '_order_shipment_type' );
		if ( $shipment_type === '' ) {
			$shipment_type = ( new CartClassifier() )->classify_order( $order )['shipment_type'];
		}
		$address_changed = ShippingOverride::apply_to_order(
			$order,
			array(
				'license_name'   => (string) ( $result['license_name'] ?? '' ),
				'trade_name'     => (string) ( $result['trade_name'] ?? '' ),
				'premise_street' => (string) ( $result['premise_street'] ?? '' ),
				'premise_city'   => (string) ( $result['premise_city'] ?? '' ),
				'premise_state'  => (string) ( $result['premise_state'] ?? '' ),
				'premise_zip'    => (string) ( $result['premise_zip'] ?? '' ),
				'phone'          => (string) ( $result['voice_phone'] ?? '' ),
			),
			$shipment_type,
			$capture_original
		);

		// Advance the POS backfill signal — without it this change is invisible
		// to the POS, which would keep disposing to the previous dealer. See the
		// DISCIPLINE note at the top of OrderMeta.
		$rev = OrderMeta::bump_ffl_rev( $order, OrderMeta::STATE_FFL );

		$order->add_order_note(
			sprintf(
				/* translators: %1$s operator login, %2$s license number, %3$s license name */
				__( 'FFL updated by %1$s to %2$s (%3$s).', 'opengunstore' ),
				$this->operator(),
				$license,
				$result['license_name'] ?? '—'
			)
		);
		if ( $address_changed ) {
			$order->add_order_note( __( 'Shipping address updated to the FFL premise address.', 'opengunstore' ) );
			// An address has just been overwritten and, on an order we cannot
			// vouch for, not snapshotted. This note is the only place it
			// survives, so it carries the VALUE rather than a pointer to it —
			// an earlier version told staff to check the order history, which
			// is a place this data has never been written.
			//
			// It states what was on the order and stops there. Calling it the
			// customer's address would assert the very thing we just declined
			// to determine, and the next person would read it as established.
			if ( ! $capture_original && ! $order->meta_exists( ShippingOverride::SNAPSHOT_META ) ) {
				$before_line = ShippingOverride::format_shipping_fields( $address_before );
				$order->add_order_note(
					'' !== $before_line
						? sprintf(
							/* translators: %s is a shipping address as it stood before the change. */
							__( 'Shipping address before this change: %s. This order has no saved copy of it, so Remove FFL cannot put it back automatically.', 'opengunstore' ),
							$before_line
						)
						// An order with no shipping address at all lost nothing,
						// but still cannot be un-done — say that, rather than
						// printing a heading with nothing after it.
						: __( 'This order had no shipping address before this change and has no saved copy, so Remove FFL cannot put one back automatically.', 'opengunstore' )
				);
			}
		}
		$order->save();
		wp_send_json_success(
			array(
				'state'          => OrderMeta::STATE_FFL,
				'license_number' => $result['license_number'],
				'rev'            => $rev,
			)
		);
	}
}
