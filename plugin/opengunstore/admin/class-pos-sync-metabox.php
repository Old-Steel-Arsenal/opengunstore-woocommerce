<?php
/**
 * Product-page "POS Sync" metabox: two explicit, operator-confirmed overwrite
 * directions between this store and the POS (p2-spec, run
 * 2026-08-13-woo-reconcile-stock-only):
 *
 *  - POS → WooCommerce: full push of the POS record over this product
 *    (title / description / images / attributes / price / stock) via the
 *    POS's own push_item_now / push_serial_now.
 *  - WooCommerce → POS: pull of THIS product's title / description / price /
 *    images onto the POS record via pull_product_from_woo.
 *
 * The browser never reaches the POS: metabox JS → this AJAX handler
 * (capability + nonce) → the scoped Frappe key held server-side only — the
 * exact boundary the Dropship Console established. Both surfaces share
 * PosClient, the stored connection settings, and (r1 reuse audit) the
 * console's canonical error mapping: `ConsoleProxy::authorize()` gates the
 * request and `error_payload()`/`error_status()` translate POS failures
 * (`not_deployed` → "pending deployment", retryable flags, credential
 * scrubbing) instead of hand-rolled variants.
 *
 * The Woo→POS pull downloads gallery images synchronously inside the POS
 * request, so both directions use TIMEOUT_SECONDS (90) rather than
 * PosClient's 20s console default; the POS side caps its image work at 45s,
 * so a slow gallery degrades into recorded `image_errors`, not a WP-side
 * timeout that reads as failure while the overwrite actually happened.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

use FflCore\Dropship\ConsoleProxy;
use FflCore\Dropship\PosClient;

defined( 'ABSPATH' ) || exit;

final class PosSyncMetabox {

	public const METABOX_ID   = 'ffl_core_pos_sync';
	public const ACTION       = 'ffl_core_pos_sync';
	public const NONCE_ACTION = 'ffl_core_pos_sync';

	/** Request budget (seconds) for both directions — see the file header. */
	public const TIMEOUT_SECONDS = 90;

	private const DIRECTIONS = array( 'pos_to_woo', 'woo_to_pos' );

	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle' ) );
	}

	public function add_meta_box(): void {
		if ( ! current_user_can( ConsoleProxy::CAPABILITY ) ) {
			return; // No box at all for roles that could only ever get a 403.
		}
		add_meta_box(
			self::METABOX_ID,
			__( 'POS', 'opengunstore' ),
			array( $this, 'render' ),
			'product',
			'side',
			'default'
		);
	}

	public function render( \WP_Post $post ): void {
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post->ID ) : null;
		$sku     = $product ? (string) $product->get_sku() : '';
		if ( '' === $sku ) {
			echo '<p>' . esc_html__( 'This product has no SKU, so it cannot be matched to a POS record.', 'opengunstore' ) . '</p>';
			return;
		}

		// Each direction states what is replaced and that it cannot be undone; the
		// confirmation is an in-page <dialog>, not window.confirm().
		$directions = array(
			'pos_to_woo' => array(
				'label' => __( 'Overwrite this product with POS data', 'opengunstore' ),
				'title' => __( 'Overwrite this product with the POS record?', 'opengunstore' ),
				'body'  => __( 'Title, description, images, attributes, price and stock here will be replaced with the POS versions. Edits made in wp-admin will be lost. This cannot be undone.', 'opengunstore' ),
				'ok'    => __( 'Overwrite product', 'opengunstore' ),
			),
			'woo_to_pos' => array(
				'label' => __( 'Overwrite POS with this product', 'opengunstore' ),
				'title' => __( 'Overwrite the POS record with this product?', 'opengunstore' ),
				'body'  => __( 'The POS title, description, price and photos will be replaced with this product\'s versions. Photo captions are not carried over. This cannot be undone.', 'opengunstore' ),
				'ok'    => __( 'Overwrite POS record', 'opengunstore' ),
			),
		);
		?>
		<style>
			#ffl-pos-sync-box > .button { display: block; width: 100%; height: auto; min-height: 30px; padding-top: 5px; padding-bottom: 5px; line-height: 1.4; margin-bottom: 8px; white-space: normal; text-align: center; }
			#ffl-pos-sync-dialog { max-width: 420px; padding: 20px 24px; border: 0; border-radius: 4px; box-shadow: 0 3px 30px rgba(0,0,0,.3); }
			#ffl-pos-sync-dialog::backdrop { background: rgba(0,0,0,.5); }
			#ffl-pos-sync-dialog #ffl-pos-sync-title { margin-bottom: 8px; font-size: 16px; font-weight: 600; }
			#ffl-pos-sync-dialog p { margin: 0; }
			#ffl-pos-sync-dialog .ffl-pos-sync-buttons { display: flex; justify-content: flex-end; gap: 8px; margin-top: 16px; }
			#ffl-pos-sync-dialog .ffl-danger { background: #d63638; border-color: #d63638; color: #fff; }
			#ffl-pos-sync-dialog .ffl-danger:hover, #ffl-pos-sync-dialog .ffl-danger:focus { background: #b32d2e; border-color: #b32d2e; color: #fff; }
		</style>
		<div id="ffl-pos-sync-box"
			data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_ACTION ) ); ?>"
			data-product="<?php echo esc_attr( (string) $post->ID ); ?>">
			<p style="margin-top:0">
				<?php echo esc_html__( 'SKU:', 'opengunstore' ) . ' <code>' . esc_html( $sku ) . '</code>'; ?>
			</p>
			<?php foreach ( $directions as $direction => $copy ) : ?>
				<button type="button" class="button"
					data-direction="<?php echo esc_attr( $direction ); ?>"
					data-title="<?php echo esc_attr( $copy['title'] ); ?>"
					data-body="<?php echo esc_attr( $copy['body'] ); ?>"
					data-ok="<?php echo esc_attr( $copy['ok'] ); ?>">
					<?php echo esc_html( $copy['label'] ); ?>
				</button>
			<?php endforeach; ?>
			<p id="ffl-pos-sync-status" aria-live="polite"></p>
			<dialog id="ffl-pos-sync-dialog" aria-labelledby="ffl-pos-sync-title" aria-describedby="ffl-pos-sync-body">
				<p id="ffl-pos-sync-title"></p>
				<p id="ffl-pos-sync-body"></p>
				<div class="ffl-pos-sync-buttons">
					<button type="button" class="button" id="ffl-pos-sync-cancel" autofocus><?php esc_html_e( 'Cancel', 'opengunstore' ); ?></button>
					<button type="button" class="button ffl-danger" id="ffl-pos-sync-ok"></button>
				</div>
			</dialog>
		</div>
		<script>
		( function () {
			var box = document.getElementById( 'ffl-pos-sync-box' );
			if ( ! box ) {
				return;
			}
			var status  = document.getElementById( 'ffl-pos-sync-status' );
			var buttons = box.querySelectorAll( 'button[data-direction]' );

			function setBusy( busy ) {
				buttons.forEach( function ( b ) { b.disabled = busy; } );
			}

			function pullSummary( data ) {
				// Mirror what the POS actually did — a partial image import or a
				// skipped price must never read as a clean "updated" (BUG-03).
				var parts = [];
				var updated = data && data.updated ? Object.keys( data.updated ).length : 0;
				parts.push( updated
					? '<?php echo esc_js( __( 'POS record updated', 'opengunstore' ) ); ?>' + ' (' + updated + ')'
					: '<?php echo esc_js( __( 'No POS fields changed', 'opengunstore' ) ); ?>' );
				if ( data && 'undefined' !== typeof data.images_imported ) {
					parts.push( data.images_imported + ' <?php echo esc_js( __( 'images imported', 'opengunstore' ) ); ?>' );
				}
				if ( data && data.image_errors && data.image_errors.length ) {
					parts.push( data.image_errors.length + ' <?php echo esc_js( __( 'image(s) failed', 'opengunstore' ) ); ?>: '
						+ data.image_errors.join( '; ' ) );
				}
				if ( data && data.price_note ) {
					parts.push( data.price_note );
				}
				return parts.join( ' — ' );
			}

			var dialog  = document.getElementById( 'ffl-pos-sync-dialog' );
			var pending = null;

			buttons.forEach( function ( btn ) {
				btn.addEventListener( 'click', function () {
					pending = btn;
					document.getElementById( 'ffl-pos-sync-title' ).textContent = btn.dataset.title;
					document.getElementById( 'ffl-pos-sync-body' ).textContent = btn.dataset.body;
					document.getElementById( 'ffl-pos-sync-ok' ).textContent = btn.dataset.ok;
					dialog.showModal();
				} );
			} );

			document.getElementById( 'ffl-pos-sync-cancel' ).addEventListener( 'click', function () {
				dialog.close();
			} );

			document.getElementById( 'ffl-pos-sync-ok' ).addEventListener( 'click', function () {
				dialog.close();
				var btn = pending;
				if ( ! btn ) {
					return;
				}
				setBusy( true );
				status.textContent = '<?php echo esc_js( __( 'Working… (large photo galleries can take a minute)', 'opengunstore' ) ); ?>';
				var data = new FormData();
				data.append( 'action', '<?php echo esc_js( self::ACTION ); ?>' );
				data.append( 'nonce', box.dataset.nonce );
				data.append( 'product_id', box.dataset.product );
				data.append( 'direction', btn.dataset.direction );
				window.fetch( window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: data } )
					.then( function ( r ) { return r.json(); } )
					.then( function ( res ) {
						if ( res && res.success ) {
							if ( 'pos_to_woo' === btn.dataset.direction ) {
								// The product on this very screen just changed — reload
								// so the editor doesn't re-save stale fields over it.
								status.textContent = '<?php echo esc_js( __( 'Done — reloading…', 'opengunstore' ) ); ?>';
								window.location.reload();
								return;
							}
							status.textContent = pullSummary( res.data );
						} else {
							status.textContent = ( res && res.data && res.data.message )
								? res.data.message
								: '<?php echo esc_js( __( 'The request failed.', 'opengunstore' ) ); ?>';
						}
						setBusy( false );
					} )
					.catch( function () {
						status.textContent = '<?php echo esc_js( __( 'The request failed.', 'opengunstore' ) ); ?>';
						setBusy( false );
					} );
			} );
		}() );
		</script>
		<?php
	}

	public function handle(): void {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['nonce'] ) ) : '';
		$deny  = ConsoleProxy::authorize(
			current_user_can( ConsoleProxy::CAPABILITY ),
			(bool) wp_verify_nonce( $nonce, self::NONCE_ACTION )
		);
		if ( null !== $deny ) {
			wp_send_json_error(
				array( 'code' => $deny['code'], 'message' => $deny['message'] ),
				(int) $deny['status']
			);
		}

		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		$direction  = isset( $_POST['direction'] ) ? sanitize_key( wp_unslash( (string) $_POST['direction'] ) ) : '';
		$product    = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
		// SKU comes from the SERVER-side product, never from the request: the
		// nonce proves intent for "sync this product", not "sync any SKU".
		$sku = $product ? (string) $product->get_sku() : '';

		if ( '' === $sku || ! in_array( $direction, self::DIRECTIONS, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'opengunstore' ) ), 400 );
		}

		$settings = (array) get_option( ConsoleProxy::OPTION_SETTINGS, array() );
		list( $method, $args ) = self::route( $direction, $sku );

		$result = PosClient::call( $settings, $method, $args, self::TIMEOUT_SECONDS );
		if ( is_wp_error( $result ) ) {
			$code    = (string) $result->get_error_code();
			$payload = ConsoleProxy::error_payload( $code, $result->get_error_message() );
			if ( 'not_found' === $code ) {
				// The console's canonical wording talks about ORDERS — this is a
				// product surface (r2 audits, both lenses + QA).
				$payload['message'] = __( 'The POS has no record matching this product\'s SKU. Check the SKU and the POS connection.', 'opengunstore' );
			}
			if ( 'woo_to_pos' === $direction && in_array( $code, array( 'timeout', 'unreachable' ), true ) ) {
				// Destructive direction + ambiguous transport failure: the POS may
				// have finished the overwrite even though we never saw the reply.
				$payload['message'] .= ' ' . __( 'The POS may still have completed the overwrite — check the POS record before retrying.', 'opengunstore' );
			}
			wp_send_json_error( $payload, ConsoleProxy::error_status( $code ) );
		}
		if ( isset( $result['ok'] ) && false === (bool) $result['ok'] ) {
			// A POS guard refusal (hidden product, unpriced gun…) answers 200
			// with ok:false + reason — surface it as the failure it is, through
			// the same scrubber every console error passes.
			$message = isset( $result['message'] ) && is_string( $result['message'] ) && '' !== $result['message']
				? $result['message']
				: __( 'The POS refused the request.', 'opengunstore' );
			wp_send_json_error( array( 'message' => ConsoleProxy::scrub( $message ) ) );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Resolve a (direction, sku) pair to the POS method + args.
	 *
	 * POS → Woo reuses the POS's own operator push endpoints (full payload,
	 * relist semantics, every guard included). The serial half of the SKU is
	 * parsed by `Serials::serial_from_sku` — the SAME rule the order pipeline
	 * uses (first `::`, blank serial → item-level), so this surface can never
	 * split a SKU differently from the rest of the plugin. Woo → POS is one
	 * endpoint; the POS does its own routing via its `_map_sku_to_pos` twin.
	 *
	 * @return array{0: string, 1: array<string,string>}
	 */
	public static function route( string $direction, string $sku ): array {
		if ( 'pos_to_woo' === $direction ) {
			$serial = Serials::serial_from_sku( $sku );
			if ( null !== $serial ) {
				return array(
					'ffl_woo_sync.woocommerce.client_api.push_serial_now',
					array(
						'serial_no' => $serial,
						'site'      => 'retail',
					),
				);
			}
			// Item-level: the item half comes from the same canonical splitter
			// (a malformed "ITEM::" still resolves to the item half, exactly
			// like the POS's _map_sku_to_pos).
			return array(
				'ffl_woo_sync.woocommerce.client_api.push_item_now',
				array(
					'item_code' => Serials::item_code_from_sku( $sku ),
					'site'      => 'retail',
				),
			);
		}
		return array(
			'ffl_woo_sync.woocommerce.client_api.pull_product_from_woo',
			array(
				'sku'  => $sku,
				'site' => 'retail',
			),
		);
	}
}
