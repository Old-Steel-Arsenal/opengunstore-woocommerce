<?php
/**
 * "OpenGunstore → Product Filter" submenu — controls the catalog filter
 * module (master enable + which sections show in the sidebar).
 *
 * Options live under fcpf_* (matching the filter module's prefix) and
 * are intentionally kept separate from ffl_core_* API settings.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class FilterSettingsPage {

	public const OPTION_GROUP = 'fcpf_settings';
	public const PAGE_SLUG    = 'ffl-core-filter';

	private const OPT_ENABLED  = 'fcpf_enabled';

	public function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( $this, 'add_menu' ), 11 ); // after parent.
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function add_menu(): void {
		add_submenu_page(
			SettingsPage::PAGE_SLUG,
			__( 'Product Filter', 'opengunstore' ),
			__( 'Product Filter', 'opengunstore' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function register_settings(): void {
		register_setting(
			self::OPTION_GROUP,
			self::OPT_ENABLED,
			array(
				'type'              => 'boolean',
				'sanitize_callback' => static fn( $v ) => $v ? 1 : 0,
				'default'           => 1,
			)
		);
		register_setting(
			self::OPTION_GROUP,
			'fcpf_axes',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_axes' ),
				'default'           => fcpf_default_axes(),
				'show_in_rest'      => false,
			)
		);
		add_filter(
			'option_page_capability_' . self::OPTION_GROUP,
			static function () {
				return 'manage_woocommerce';
			}
		);

		add_settings_section(
			'fcpf_main',
			__( 'Filter behavior', 'opengunstore' ),
			'__return_false',
			self::PAGE_SLUG
		);
		add_settings_field(
			self::OPT_ENABLED,
			__( 'Enable shop filter', 'opengunstore' ),
			array( $this, 'render_enabled_field' ),
			self::PAGE_SLUG,
			'fcpf_main'
		);
		// (master-enable field unchanged)
		add_settings_field(
			'fcpf_axes',
			__( 'Filter sections', 'opengunstore' ),
			array( $this, 'render_axes_field' ),
			self::PAGE_SLUG,
			'fcpf_main'
		);
	}

	public function render_enabled_field(): void {
		$enabled = (int) get_option( self::OPT_ENABLED, 1 );
		printf(
			'<label><input type="checkbox" name="%s" value="1" %s /> %s</label>',
			esc_attr( self::OPT_ENABLED ),
			checked( $enabled, 1, false ),
			esc_html__( 'Render the filter sidebar + toolbar on the shop archive', 'opengunstore' )
		);
	}

	/** Field-level sanitise, then pure rebuild. */
	public function sanitize_axes( $value ): array {
		$rows = is_array( $value ) ? $value : array();
		foreach ( $rows as &$row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( isset( $row['label'] ) ) {
				$row['label'] = sanitize_text_field( (string) $row['label'] );
			}
			if ( isset( $row['taxonomy'] ) ) {
				$row['taxonomy'] = sanitize_key( (string) $row['taxonomy'] );
			}
			if ( isset( $row['key'] ) ) {
				$row['key'] = sanitize_key( (string) $row['key'] );
			}
		}
		unset( $row );
		return fcpf_sanitize_axes_rows( $rows, 'taxonomy_exists' );
	}

	public function render_axes_field(): void {
		$rows = get_option( 'fcpf_axes', null );
		if ( ! is_array( $rows ) || ! $rows ) {
			$rows = fcpf_default_axes();
		}
		echo '<table class="widefat striped fcpf-axes-table" id="fcpf-axes-table"><thead><tr>';
		echo '<th class="fcpf-handle-col"></th>';
		echo '<th>' . esc_html__( 'Label', 'opengunstore' ) . '</th>';
		echo '<th>' . esc_html__( 'Source', 'opengunstore' ) . '</th>';
		echo '<th>' . esc_html__( 'Show', 'opengunstore' ) . '</th>';
		echo '<th>' . esc_html__( 'Delete', 'opengunstore' ) . '</th>';
		echo '</tr></thead><tbody>';
		$present = array();
		$i       = 0;
		foreach ( $rows as $row ) {
			$key = (string) ( $row['key'] ?? '' );
			if ( '' === $key ) {
				continue;
			}
			$present[] = $key;
			$tax       = $row['taxonomy'] ?? null;
			// Non-taxonomy axes (price, in-stock) round-trip a sentinel in the
			// Source column instead of a taxonomy slug, and can never be "missing".
			$is_stock  = ( FCPF_AXIS_IN_STOCK === $key );
			$is_virtual = ( $is_stock || null === $tax || 'price' === $key );
			$src       = $is_stock ? 'in_stock' : ( $is_virtual ? 'price' : (string) $tax );
			$missing   = ( ! $is_virtual && ! taxonomy_exists( $src ) );
			$this->render_axis_row( (string) $i, $key, $src, (string) ( $row['label'] ?? $key ), ! empty( $row['enabled'] ), $missing );
			++$i;
		}
		echo '</tbody></table>';

		// JS row template (placeholders replaced client-side).
		echo '<template id="fcpf-axis-row-tmpl">';
		$this->render_axis_row( '__INDEX__', '__new', '__SRC__', '__LABEL__', true, false );
		echo '</template>';

		// Add control. The select/​label also post as the reserved __new row so
		// adding still works with JS disabled (Save appends it).
		$avail = fcpf_available_axis_sources( $present );
		echo '<p class="fcpf-axes-add">';
		echo '<input type="hidden" name="fcpf_axes[__new][enabled]" value="1" />';
		echo '<select id="fcpf-axis-add-src" name="fcpf_axes[__new][taxonomy]">';
		echo '<option value="">' . esc_html__( '— choose a source —', 'opengunstore' ) . '</option>';
		foreach ( $avail as $slug => $label ) {
			printf( '<option value="%s">%s</option>', esc_attr( $slug ), esc_html( $label ) );
		}
		echo '</select> ';
		printf(
			'<input type="text" id="fcpf-axis-add-label" name="fcpf_axes[__new][label]" placeholder="%s" /> ',
			esc_attr__( 'Label (optional)', 'opengunstore' )
		);
		printf( '<button type="button" class="button" id="fcpf-axis-add-btn">%s</button>', esc_html__( 'Add filter', 'opengunstore' ) );
		echo '</p>';
	}

	/** One editable row. $index is the POST array index (or '__INDEX__' in the template). */
	private function render_axis_row( string $index, string $key, string $src, string $label, bool $enabled, bool $missing ): void {
		$name = 'fcpf_axes[' . $index . ']';
		echo '<tr class="fcpf-axis-row">';
		echo '<td class="fcpf-handle" aria-hidden="true">⠿</td>';
		// Label
		printf(
			'<td><input type="text" class="regular-text" name="%s[label]" value="%s" /></td>',
			esc_attr( $name ),
			esc_attr( $label )
		);
		// Source (read-only display + hidden values that round-trip)
		echo '<td><code>' . esc_html( $src ) . '</code>';
		if ( $missing ) {
			echo ' <span class="fcpf-missing" style="color:#a00;font-size:11px;">' . esc_html__( 'missing', 'opengunstore' ) . '</span>';
		}
		printf( '<input type="hidden" name="%s[key]" value="%s" />', esc_attr( $name ), esc_attr( $key ) );
		printf( '<input type="hidden" name="%s[taxonomy]" value="%s" />', esc_attr( $name ), esc_attr( $src ) );
		printf( '<input type="hidden" class="fcpf-position" name="%s[position]" value="%s" />', esc_attr( $name ), esc_attr( $index ) );
		echo '</td>';
		// Show
		printf(
			'<td><input type="checkbox" name="%s[enabled]" value="1" %s /></td>',
			esc_attr( $name ),
			checked( $enabled, true, false )
		);
		// Delete (checkbox toggles hidden delete flag via JS; checkbox itself also posts)
		printf(
			'<td><input type="checkbox" class="fcpf-delete" name="%s[delete]" value="1" /></td>',
			esc_attr( $name )
		);
		echo '</tr>';
	}

	public function enqueue_assets( string $hook ): void {
		// Submenu hook suffix ends with the page slug.
		if ( substr( $hook, -strlen( self::PAGE_SLUG ) ) !== self::PAGE_SLUG ) {
			return;
		}
		wp_enqueue_style(
			'fcpf-admin-filter-axes',
			FCPF_URL . 'assets/css/admin-filter-axes.css',
			array(),
			FCPF_VERSION
		);
		wp_enqueue_script(
			'fcpf-admin-filter-axes',
			FCPF_URL . 'assets/js/admin-filter-axes.js',
			array( 'jquery', 'jquery-ui-sortable' ),
			FCPF_VERSION,
			true
		);
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'forbidden', 403 );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Product Filter', 'opengunstore' ); ?></h1>
			<form method="post" action="options.php">
				<?php
				settings_fields( self::OPTION_GROUP );
				do_settings_sections( self::PAGE_SLUG );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}
}
