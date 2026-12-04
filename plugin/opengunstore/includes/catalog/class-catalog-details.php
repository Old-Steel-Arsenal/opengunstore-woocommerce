<?php
/**
 * "Catalog Details" product metabox + save handler + REST exposure.
 *
 * Moved from the store theme (inc/product-meta.php) so the catalog
 * data layer lives next to the rest of OpenGunstore's product-side code.
 * The matching frontend renderer (specs table on the single product page)
 * stays in the theme because it depends on `osa-specs` presentation CSS.
 *
 * Storage:
 *   _osa_lot_number   string
 *   _osa_finish_pct   int 0–100
 *   _osa_year         string
 *   _osa_caliber      string (legacy; pa_caliber term is the canonical store)
 *   _osa_barrel       string
 *   _osa_serial       string
 *   _osa_bore         string
 *   _osa_moq          int  >= 1
 *   _osa_provenance   text
 *   _osa_ca_legal          '' | 'Yes' | 'No'  (POS-owned; see below)
 *   _osa_compliant_service '' | 'Yes' | 'No'  (POS-owned; see below)

 * The two California flags are pushed by the POS (`osa_ca_compliant` extension,
 * via ffl_woo_sync's `gunshop_woo_product_meta`), so the POS is their source of
 * truth: the fields below render them and a hand edit sticks until the next push
 * for that product overwrites it. '' means the question has not been answered,
 * which is a third state distinct from 'No' and renders as nothing at all.
 *
 * Grade + caliber also write to pa_condition / pa_caliber WC attributes via
 * the filter module. Hooked on woocommerce_process_product_meta priority 30
 * so these writes run AFTER WC's save_attributes (priority 10) and win when
 * the user only touched these fields.
 *
 * @package FflCore\Catalog
 */

declare( strict_types=1 );

namespace FflCore\Catalog;

defined( 'ABSPATH' ) || exit;

final class CatalogDetails {

	private const FIELDS = [
		'lot_number' => [ 'LOT #',          'text' ],
		'grade'      => [ 'Condition',       'grade' ],
		'finish_pct' => [ 'Finish %',       'number' ],
		'year'       => [ 'MFG Year',       'text' ],
		'caliber'    => [ 'Caliber',        'text' ],
		'barrel'     => [ 'Barrel',         'text' ],
		'serial'     => [ 'Serial #',       'text' ],
		'bore'       => [ 'Bore',           'text' ],
		'moq'        => [ 'Dealer MOQ',     'number' ],
		'ca_legal'           => [ 'CA Legal',           'yesno' ],
		'compliant_service'  => [ 'Compliant Service',  'yesno' ],
		'provenance' => [ 'Provenance',     'textarea' ],
	];

	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'register_metabox' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save' ), 30 );
		add_action( 'init', array( $this, 'register_rest_meta' ), 11 );
	}

	public function register_metabox(): void {
		add_meta_box(
			'osa_product_catalog',
			__( 'Catalog Details', 'opengunstore' ),
			array( $this, 'render' ),
			'product',
			'normal',
			'high'
		);
	}

	public function render( \WP_Post $post ): void {
		wp_nonce_field( 'osa_save_product_meta', 'osa_product_meta_nonce' );
		echo '<style>'
			. '.osa-meta-grid{display:grid;grid-template-columns:160px 1fr;gap:10px 16px;align-items:center;font-family:monospace;}'
			. '.osa-meta-grid label{font-size:11px;text-transform:uppercase;letter-spacing:0.16em;color:#5A5A5A;}'
			. '.osa-meta-grid input[type=text],.osa-meta-grid input[type=number],.osa-meta-grid textarea,.osa-meta-grid select{'
			. 'font-family:monospace;font-size:13px;width:100%;border:1px solid #ccc;padding:6px 8px;background:#fff;}'
			. '.osa-meta-grid textarea{min-height:80px;grid-column:span 2;}'
			. '</style>';
		echo '<div class="osa-meta-grid">';

		foreach ( self::FIELDS as $key => [ $label, $type ] ) {
			printf( '<label for="osa_%s">%s</label>', esc_attr( $key ), esc_html( $label ) );
			if ( 'grade' === $type ) {
				$this->render_grade_select( $post->ID );
			} elseif ( 'yesno' === $type ) {
				$this->render_yesno_select( $key, $post->ID );
			} else {
				$this->render_input( $key, $type, $post->ID );
			}
		}
		echo '</div>';
	}

	private function render_grade_select( int $post_id ): void {
		$current_term = function_exists( 'osa_get_product_grade' ) ? \osa_get_product_grade( $post_id ) : null;
		$current_name = $current_term ? $current_term->name : '';

		// Options come from the canonical Condition::TERMS list rather than a
		// runtime get_terms() query. On the product edit screen the filter
		// module's pa_condition term-query hooks (for the list-table grade
		// column/filter) can leave get_terms() returning an empty set, which
		// rendered this dropdown unusable (placeholder only). TERMS is always
		// available, and its names are exactly the pa_condition term names that
		// save_grade() looks up — so the selected value still round-trips.
		echo '<select name="osa_grade" id="osa_grade">';
		echo '<option value="">— Select grade —</option>';
		foreach ( \FflCore\Catalog\Condition::TERMS as $term_def ) {
			$name = (string) $term_def['name'];
			$pct  = (int) ( $term_def['meta']['osa_grade_pct'] ?? 0 );
			printf(
				'<option value="%1$s"%2$s>%3$d%% · %1$s</option>',
				esc_attr( $name ),
				selected( $current_name, $name, false ),
				(int) $pct
			);
		}
		echo '</select>';
	}

	/**
	 * Yes/No with a blank first option. Blank is a real value — "the POS has not
	 * been asked" — and must stay distinct from an explicit "No", which is why
	 * this is a select and not a checkbox.
	 */
	private function render_yesno_select( string $key, int $post_id ): void {
		$current = (string) get_post_meta( $post_id, '_osa_' . $key, true );
		printf( '<select name="osa_%1$s" id="osa_%1$s">', esc_attr( $key ) );
		foreach ( [ '' => '— Not set —', 'Yes' => 'Yes', 'No' => 'No' ] as $value => $label ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}

	private function render_input( string $key, string $type, int $post_id ): void {
		$value = (string) get_post_meta( $post_id, '_osa_' . $key, true );
		if ( 'textarea' === $type ) {
			printf(
				'<textarea name="osa_%1$s" id="osa_%1$s">%2$s</textarea>',
				esc_attr( $key ),
				esc_textarea( $value )
			);
			return;
		}
		printf(
			'<input type="%1$s" name="osa_%2$s" id="osa_%2$s" value="%3$s" />',
			esc_attr( $type ),
			esc_attr( $key ),
			esc_attr( $value )
		);
	}

	public function save( int $post_id ): void {
		if ( ! isset( $_POST['osa_product_meta_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['osa_product_meta_nonce'] ) ), 'osa_save_product_meta' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_product', $post_id ) ) {
			return;
		}

		$this->save_grade( $post_id );
		$this->save_caliber( $post_id );
		$this->save_scalar_fields( $post_id );
	}

	private function save_grade( int $post_id ): void {
		if ( ! isset( $_POST['osa_grade'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save() verified it.
			return;
		}
		// Full term name (e.g. 'Excellent') submitted from the Condition select.
		// No strtoupper/substr truncation — pa_condition uses full-word names.
		$name = sanitize_text_field( wp_unslash( $_POST['osa_grade'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save() verified it.
		if ( '' === $name ) {
			wp_set_object_terms( $post_id, [], \FflCore\Catalog\Condition::TAXONOMY );
			return;
		}
		$term = get_term_by( 'name', $name, \FflCore\Catalog\Condition::TAXONOMY );
		if ( $term ) {
			wp_set_object_terms( $post_id, [ (int) $term->term_id ], \FflCore\Catalog\Condition::TAXONOMY );
		}
	}

	private function save_caliber( int $post_id ): void {
		if ( ! isset( $_POST['osa_caliber'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save() verified it.
			return;
		}
		$caliber = trim( sanitize_text_field( wp_unslash( $_POST['osa_caliber'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- save() verified it.
		if ( '' === $caliber ) {
			wp_set_object_terms( $post_id, [], 'pa_caliber' );
			return;
		}
		$term_id = function_exists( 'osa_find_or_create_term_id' )
			? \osa_find_or_create_term_id( $caliber, 'pa_caliber' )
			: 0;
		if ( ! $term_id ) {
			return;
		}
		wp_set_object_terms( $post_id, [ $term_id ], 'pa_caliber' );
		if ( function_exists( 'fcpf_persist_attribute_schema_for_product' ) ) {
			\fcpf_persist_attribute_schema_for_product( $post_id );
		}
	}

	private function save_scalar_fields( int $post_id ): void {
		$scalar = [
			'lot_number' => 'text',
			'finish_pct' => 'int',
			'year'       => 'text',
			'caliber'    => 'text',
			'barrel'     => 'text',
			'serial'     => 'text',
			'bore'       => 'text',
			'moq'        => 'int',
			'ca_legal'          => 'yesno',
			'compliant_service' => 'yesno',
			'provenance' => 'textarea',
		];
		foreach ( $scalar as $key => $type ) {
			$raw = $_POST[ 'osa_' . $key ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- save() verified the nonce; unslashed and sanitized per type below.
			switch ( $type ) {
				case 'int':
					$clean = (int) $raw;
					if ( 'finish_pct' === $key ) {
						$clean = max( 0, min( 100, $clean ) );
					} elseif ( 'moq' === $key ) {
						$clean = max( 1, $clean );
					} else {
						$clean = max( 0, $clean );
					}
					break;
				case 'textarea':
					$clean = sanitize_textarea_field( wp_unslash( $raw ) );
					break;
				case 'yesno':
					// Anything that is not exactly Yes or No stores as '' —
					// an unrecognised value must read as unanswered, never as a
					// compliance claim nobody made.
					$clean = sanitize_text_field( wp_unslash( $raw ) );
					$clean = in_array( $clean, [ 'Yes', 'No' ], true ) ? $clean : '';
					break;
				default:
					$clean = sanitize_text_field( wp_unslash( $raw ) );
			}
			update_post_meta( $post_id, '_osa_' . $key, $clean );
		}
	}

	public function register_rest_meta(): void {
		$int_keys = [ 'finish_pct', 'moq' ];
		foreach ( array_keys( self::FIELDS ) as $key ) {
			if ( 'grade' === $key ) {
				continue; // taxonomy, not meta.
			}
			register_post_meta(
				'product',
				'_osa_' . $key,
				[
					'type'          => in_array( $key, $int_keys, true ) ? 'integer' : 'string',
					'single'        => true,
					'show_in_rest'  => true,
					'auth_callback' => static fn() => current_user_can( 'edit_products' ),
				]
			);
		}
	}
}
