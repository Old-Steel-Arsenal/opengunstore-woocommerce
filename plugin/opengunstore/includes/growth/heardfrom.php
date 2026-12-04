<?php
/**
 * Growth — Heard-from module ("How did you hear about us?" at checkout)
 *
 * A required select in the block checkout's order-information step (right
 * above Place Order), registered through WooCommerce's additional checkout
 * fields API. WooCommerce validates it, saves it to order meta
 * `_wc_other/osa-growth/heard-from`, and prints it on the admin order screen
 * — none of that is ours. Hidden from the thank-you page and order emails.
 *
 * Ours: the on/off switch and the answer list (OpenGunstore → Checkout Survey),
 * an Orders-list column, and the FluentCRM tag `heard-<key>` that buyers.php
 * attaches when the order is paid — first answer wins, a contact that already
 * has a heard-* tag keeps it.
 *
 * An answer's key is the slug of its label, so rewording an answer starts a
 * new key (and tag); orders keep whatever key they were placed with.
 *
 * Function prefix: osa_heardfrom_*.
 */

defined( 'ABSPATH' ) || exit;

define( 'OSA_HEARDFROM_FIELD', 'osa-growth/heard-from' );

/** Saved settings over defaults: [ 'enabled' => bool, 'options' => string[] labels ]. */
function osa_heardfrom_settings() {
	return wp_parse_args( get_option( 'osa_heardfrom_settings', array() ), array(
		'enabled' => true,
		'options' => array(
			'Social media (Instagram / Facebook)',
			'Forums (Reddit, etc.)',
			'Deal sites (gun.deals, etc.)',
			'Flyer',
			'Friend or family',
			'Other',
		),
	) );
}

/** key => label for the current answer list. */
function osa_heardfrom_options() {
	$out = array();
	foreach ( osa_heardfrom_settings()['options'] as $label ) {
		$out[ sanitize_title( $label ) ] = $label;
	}
	return $out;
}

function osa_heardfrom_register() {
	$options = array();
	foreach ( osa_heardfrom_options() as $value => $label ) {
		$options[] = array( 'value' => (string) $value, 'label' => $label );
	}
	if ( ! $options || ! osa_heardfrom_settings()['enabled'] || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
		return;
	}
	woocommerce_register_additional_checkout_field( array(
		'id'       => OSA_HEARDFROM_FIELD,
		'label'    => 'How did you hear about us?',
		'location' => 'order',
		'type'     => 'select',
		'required' => true,
		'show_in_order_confirmation' => false, // staff data: keep it off the thank-you page and order emails
		'placeholder' => 'Select one', // default reads "Select a how did you hear about us?"
		'options'  => $options,
	) );
}

/** The order's answer key ('' when the order has none, e.g. admin-created orders). */
function osa_heardfrom_get( $order ) {
	return sanitize_title( (string) $order->get_meta( '_wc_other/' . OSA_HEARDFROM_FIELD ) );
}

/** The order's answer as staff should read it: the label, or the bare key once that answer has left the list. */
function osa_heardfrom_label( $order ) {
	$key = osa_heardfrom_get( $order );
	return osa_heardfrom_options()[ $key ] ?? $key;
}

/** FluentCRM tag pair [slug, title] for buyers.php, or null. */
function osa_heardfrom_tag_pair( $order ) {
	$key = osa_heardfrom_get( $order );
	return $key ? array( 'heard-' . $key, 'Heard from: ' . osa_heardfrom_label( $order ) ) : null;
}

/* Orders list column (HPOS screen + legacy post list). */
function osa_heardfrom_column( $columns ) {
	$columns['osa_heardfrom'] = 'Heard from';
	return $columns;
}

function osa_heardfrom_column_cell( $column, $order ) {
	if ( 'osa_heardfrom' !== $column ) {
		return;
	}
	$order = wc_get_order( $order ); // HPOS passes the order, the legacy list a post id.
	$label = $order ? osa_heardfrom_label( $order ) : '';
	echo esc_html( '' !== $label ? $label : '—' );
}

/* Settings page: OpenGunstore → Checkout Survey (same shape as analytics.php's). */
function osa_heardfrom_admin_menu() {
	add_submenu_page( \FflCore\SettingsPage::PAGE_SLUG, 'Checkout Survey', 'Checkout Survey', 'manage_woocommerce', 'osa-heardfrom', 'osa_heardfrom_render_settings_page' );
}

function osa_heardfrom_register_settings() {
	register_setting( 'osa_heardfrom_group', 'osa_heardfrom_settings', array( 'sanitize_callback' => 'osa_heardfrom_sanitize_settings' ) );
}

// options.php wants manage_options; the page is open to shop managers.
function osa_heardfrom_option_page_capability() {
	return 'manage_woocommerce';
}

/** Form input (checkbox + one answer per line) → the stored shape. */
function osa_heardfrom_sanitize_settings( $input ) {
	$input  = is_array( $input ) ? $input : array();
	$labels = array();
	// WordPress runs this a second time on the first save, on our own output — hence the array case.
	$lines = $input['options'] ?? '';
	foreach ( is_array( $lines ) ? $lines : preg_split( '/\R/', (string) $lines ) as $line ) {
		$label = sanitize_text_field( $line );
		$key   = sanitize_title( $label );
		if ( '' !== $key && ! isset( $labels[ $key ] ) ) { // drop blanks and repeats
			$labels[ $key ] = $label;
		}
	}
	return array(
		'enabled' => ! empty( $input['enabled'] ),
		'options' => array_values( $labels ),
	);
}

function osa_heardfrom_render_settings_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}
	$s = osa_heardfrom_settings();
	?>
	<div class="wrap">
		<h1>Checkout Survey</h1>
		<?php settings_errors(); ?>
		<form method="post" action="options.php">
			<?php settings_fields( 'osa_heardfrom_group' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Ask at checkout</th>
					<td><label><input type="checkbox" name="osa_heardfrom_settings[enabled]" value="1" <?php checked( $s['enabled'] ); ?> /> Show &ldquo;How did you hear about us?&rdquo; above Place Order (required)</label></td>
				</tr>
				<tr>
					<th scope="row"><label for="osa_heardfrom_options">Answers</label></th>
					<td>
						<textarea id="osa_heardfrom_options" name="osa_heardfrom_settings[options]" rows="10" class="large-text"><?php echo esc_textarea( implode( "\n", $s['options'] ) ); ?></textarea>
						<p class="description">One answer per line, shown in this order.</p>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

/** The hooks. Plugin::boot() calls this while the module runs. */
function osa_heardfrom_register_hooks() {
	add_action( 'woocommerce_init', 'osa_heardfrom_register' );
	add_filter( 'manage_woocommerce_page_wc-orders_columns', 'osa_heardfrom_column' );
	add_filter( 'manage_edit-shop_order_columns', 'osa_heardfrom_column' );
	add_action( 'manage_woocommerce_page_wc-orders_custom_column', 'osa_heardfrom_column_cell', 10, 2 );
	add_action( 'manage_shop_order_posts_custom_column', 'osa_heardfrom_column_cell', 10, 2 );
	add_action( 'admin_menu', 'osa_heardfrom_admin_menu', 11 ); // after the OpenGunstore menu exists (10).
	add_action( 'admin_init', 'osa_heardfrom_register_settings' );
	add_filter( 'option_page_capability_osa_heardfrom_group', 'osa_heardfrom_option_page_capability' );
}
