<?php
/**
 * OpenGunstore → MAP Pricing: Rules / Settings / Logs, laid out like
 * an earlier in-house MAP price plugin.
 *
 * Rules reads and writes the POS brand → MAP mode table (MapRules); the texts on
 * every tab are WP options (MapSettings); Logs lists the inquiries
 * (MapInquiryLog). Forms post to admin-post.php and come back with a notice.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

use FflCore\Catalog\MapInquiryLog;
use FflCore\Catalog\MapPrice;
use FflCore\Catalog\MapRules;
use FflCore\Catalog\MapSettings;
use FflCore\Dropship\CenterAjax;
use FflCore\Dropship\ConsoleProxy;
use FflCore\Dropship\PosClient;

defined( 'ABSPATH' ) || exit;

require_once FFL_CORE_DIR . 'admin/class-center-ajax.php';

final class MapAdminPage {

	public const PAGE_SLUG  = 'ffl-core-map';
	public const CAPABILITY = 'manage_woocommerce';
	public const NONCE      = 'ffl_core_map_admin';
	/** One-shot POS error text for the next page view, per user. */
	private const ERROR_KEY = 'ffl_core_map_pos_error_';
	/** The distributors' catalog brand names, cached: three slow POS reads. */
	private const VOCAB_KEY = 'ffl_core_map_catalog_brands';

	/** Rules tab text fields per panel: [archive label option, description option]. */
	private const PANEL_TEXTS = array(
		'email' => array( MapSettings::OPT_EMAIL_CTA, MapSettings::OPT_EMAIL_DESC ),
		'call'  => array( MapSettings::OPT_CALL_CTA, MapSettings::OPT_CALL_DESC ),
		'cart'  => array( MapSettings::OPT_CART_LABEL, MapSettings::OPT_CART_DESC ),
	);

	/** Settings tab fields: option → [label, kind]. kind: text|textarea|email|emails|check. */
	private const SETTINGS_FIELDS = array(
		'general' => array(
			MapSettings::OPT_EMAIL_SUCCESS => array( 'Email for Price success message', 'textarea' ),
			MapSettings::OPT_EMAIL_SUBMIT  => array( 'Email for Price submit button text', 'text' ),
			MapSettings::OPT_PHONE         => array( 'Phone number', 'text' ),
			MapSettings::OPT_FROM_NAME     => array( 'From name', 'text' ),
			MapSettings::OPT_FROM_ADDRESS  => array( 'From address', 'email' ),
		),
		'email'   => array(
			MapSettings::OPT_SUBJECT => array( 'Subject line', 'text' ),
			MapSettings::OPT_HEADING => array( 'Email heading', 'text' ),
			MapSettings::OPT_BODY    => array( 'Email body', 'textarea' ),
		),
		'admin'   => array(
			MapSettings::OPT_SKIP_ADMIN => array( 'Skip for automated rules', 'check' ),
			MapSettings::OPT_RECIPIENT  => array( 'Recipient(s)', 'emails' ),
		),
		'link'    => array(
			MapSettings::OPT_QUICK_LINK => array( 'Quick link button text', 'text' ),
		),
	);

	private string $hook = '';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 11 ); // after the OpenGunstore parent.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_ffl_core_map_save_rules', array( $this, 'save_rules' ) );
		add_action( 'admin_post_ffl_core_map_save_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_ffl_core_map_resend', array( $this, 'resend' ) );
		add_action( 'admin_post_ffl_core_map_delete', array( $this, 'delete' ) );
	}

	public function add_menu(): void {
		$this->hook = (string) add_submenu_page(
			SettingsPage::PAGE_SLUG,
			__( 'MAP Pricing', 'opengunstore' ),
			__( 'MAP Pricing', 'opengunstore' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	public function enqueue( string $hook = '' ): void {
		if ( '' === $this->hook || $hook !== $this->hook ) {
			return;
		}
		wp_enqueue_script( 'ffl-core-map-admin', FFL_CORE_URL . 'admin/assets/map-admin.js', array(), FFL_CORE_VERSION, true );
		wp_register_style( 'ffl-core-map-admin', false, array(), FFL_CORE_VERSION );
		wp_enqueue_style( 'ffl-core-map-admin' );
		wp_add_inline_style(
			'ffl-core-map-admin',
			'.ffl-map-panel{background:#fff;border:1px solid #c3c4c7;margin:0 0 16px}'
			. '.ffl-map-panel>summary{cursor:pointer;padding:12px 16px;font-size:14px;font-weight:600}'
			. '.ffl-map-panel>.form-table{margin:0;border-top:1px solid #dcdcde}'
			. '.ffl-map-panel>.form-table th{padding-left:16px}'
			. '.ffl-map-brands{max-height:220px;overflow:auto;border:1px solid #dcdcde;padding:6px 10px;columns:3 14em}'
			. '.ffl-map-brands label{display:block;padding:2px 0;break-inside:avoid}'
			. '.ffl-map-brands label[hidden]{display:none}'
			. '.ffl-map-brands label.is-taken{color:#8c8f94}'
			. '.ffl-map-applies{margin-top:8px}'
			. '.ffl-map-chip{display:inline-block;background:#f0f0f1;border-radius:3px;padding:0 4px 0 8px;margin:2px 4px 2px 0}'
			. '.ffl-map-chip button{border:0;background:none;cursor:pointer;color:#646970;padding:0 4px}'
		);
	}

	/* ------------------------------------------------------------------ page */

	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'opengunstore' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab switch, read-only.
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'rules';
		$tabs = array(
			'rules'    => __( 'Rules', 'opengunstore' ),
			'settings' => __( 'Settings', 'opengunstore' ),
			'logs'     => __( 'Logs', 'opengunstore' ),
		);
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'rules';
		echo '<div class="wrap"><h1>' . esc_html__( 'MAP Pricing', 'opengunstore' ) . '</h1>';
		$this->render_notice();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf(
				'<a class="nav-tab%s" href="%s">%s</a>',
				$key === $tab ? ' nav-tab-active' : '',
				esc_url( self::url( $key ) ),
				esc_html( $label )
			);
		}
		echo '</nav>';
		if ( 'settings' === $tab ) {
			$this->render_settings();
		} elseif ( 'logs' === $tab ) {
			$this->render_logs();
		} else {
			$this->render_rules();
		}
		echo '</div>';
	}

	private function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$code     = isset( $_GET['map_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['map_notice'] ) ) : '';
		$messages = array(
			'rules_saved'    => array( 'success', __( 'MAP rules saved. Products of the brands that changed are re-pushed by the POS in the background.', 'opengunstore' ) ),
			'texts_saved'    => array( 'success', __( 'Texts saved. The brand rules did not change.', 'opengunstore' ) ),
			'settings_saved' => array( 'success', __( 'Settings saved.', 'opengunstore' ) ),
			'resent'         => array( 'success', __( 'Quote email resent.', 'opengunstore' ) ),
			'deleted'        => array( 'success', __( 'Log deleted.', 'opengunstore' ) ),
			'mail_failed'    => array( 'error', __( 'The email could not be sent. Check the site\'s mail setup.', 'opengunstore' ) ),
			'duplicate'      => array( 'error', __( 'A brand can only belong to one MAP rule. Nothing was saved to the POS; the texts were saved.', 'opengunstore' ) ),
			'changed'        => array( 'error', __( 'The brand rules were changed elsewhere (POS or Drop-ship Center) after this page was opened. Nothing was saved to the POS; the texts were saved. Check the rules below and save again.', 'opengunstore' ) ),
			'pos_error'      => array( 'error', __( 'The POS did not save the brand rules; the texts were saved.', 'opengunstore' ) ),
			'bad_from'       => array( 'error', __( 'The From address is not a valid email, so it was cleared. The rest was saved.', 'opengunstore' ) ),
		);
		if ( ! isset( $messages[ $code ] ) ) {
			return;
		}
		$detail = '';
		if ( 'pos_error' === $code ) {
			$detail = (string) get_transient( self::ERROR_KEY . get_current_user_id() );
			delete_transient( self::ERROR_KEY . get_current_user_id() );
		}
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s%s</p></div>',
			esc_attr( $messages[ $code ][0] ),
			esc_html( $messages[ $code ][1] ),
			'' !== $detail ? ' ' . esc_html( $detail ) : ''
		);
	}

	/* ----------------------------------------------------------------- rules */

	private function render_rules(): void {
		$pos   = self::pos( 'pricing_settings_get', array() );
		$rows  = is_wp_error( $pos ) ? array() : (array) ( $pos['brand_map_modes'] ?? array() );
		$view  = MapRules::view( $rows, array_merge( self::woo_brands(), is_wp_error( $pos ) ? array() : self::catalog_brands( (array) ( $pos['houses'] ?? array() ) ) ) );
		$live  = ! is_wp_error( $pos );
		$names = self::panel_names();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="ffl_core_map_save_rules" />';
		wp_nonce_field( self::NONCE );
		if ( $live ) {
			echo '<input type="hidden" name="pos_fp" value="' . esc_attr( MapRules::fingerprint( $rows ) ) . '" />';
		} else {
			printf(
				'<div class="notice notice-error inline"><p>%s %s</p></div>',
				esc_html__( 'Could not read the brand rules from the POS, so they cannot be changed right now. The texts can still be saved.', 'opengunstore' ),
				esc_html( CenterAjax::error_payload( (string) $pos->get_error_code(), (string) $pos->get_error_message() )['message'] )
			);
		}

		foreach ( MapRules::PANELS as $panel => $mode ) {
			echo '<details class="ffl-map-panel" open data-panel="' . esc_attr( $panel ) . '" data-label="' . esc_attr( $names[ $panel ] ) . '">';
			echo '<summary>' . esc_html( $names[ $panel ] ) . '</summary>';
			echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__( 'Manufacturers', 'opengunstore' ) . '</th><td>';
			if ( $view['brands'] ) {
				printf(
					'<p><input type="search" class="regular-text ffl-map-search" placeholder="%s" aria-label="%s" autocomplete="off" /></p>',
					esc_attr__( 'Search manufacturers…', 'opengunstore' ),
					esc_attr__( 'Search manufacturers', 'opengunstore' )
				);
				echo '<div class="ffl-map-brands">';
				foreach ( $view['brands'] as $brand ) {
					printf(
						'<label><input type="checkbox" name="brands[%1$s][]" value="%2$s" data-key="%3$s"%4$s%5$s /> %6$s</label>',
						esc_attr( $panel ),
						esc_attr( $brand['name'] ),
						esc_attr( $brand['key'] ),
						checked( ( $view['assigned'][ $brand['key'] ] ?? '' ) === $panel, true, false ),
						disabled( $live, false, false ),
						esc_html( $brand['name'] )
					);
				}
				echo '</div><p class="description ffl-map-none" hidden>' . esc_html__( 'No manufacturers found.', 'opengunstore' ) . '</p>';
				echo '<p class="ffl-map-applies"><strong>' . esc_html__( 'Applies to:', 'opengunstore' ) . '</strong> <span class="ffl-map-applies__list" data-empty="' . esc_attr__( 'No manufacturers selected', 'opengunstore' ) . '"></span></p>';
			} else {
				echo '<p class="description">' . esc_html__( 'No brands found: the website has no brand terms and the distributor catalogs did not answer.', 'opengunstore' ) . '</p>';
			}
			echo '</td></tr>';

			if ( isset( self::PANEL_TEXTS[ $panel ] ) ) {
				list( $label_opt, $desc_opt ) = self::PANEL_TEXTS[ $panel ];
				$defaults                     = MapSettings::defaults();
				printf(
					'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><textarea id="%1$s" name="texts[%1$s]" rows="3" class="large-text" placeholder="%3$s">%4$s</textarea></td></tr>',
					esc_attr( $desc_opt ),
					esc_html__( 'Custom description', 'opengunstore' ),
					esc_attr( $defaults[ $desc_opt ] ),
					esc_textarea( (string) get_option( $desc_opt, '' ) ),
					'cart' === $panel
						? esc_html__( 'Shown above the add-to-cart button on the product page. Blank = nothing.', 'opengunstore' )
						: esc_html__( 'Shown on the product page in place of the add-to-cart button. Blank = the text shown greyed out.', 'opengunstore' )
				);
				printf(
					'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input id="%1$s" type="text" class="regular-text" name="texts[%1$s]" value="%3$s" placeholder="%4$s" /></td></tr>',
					esc_attr( $label_opt ),
					esc_html__( 'Archive button text', 'opengunstore' ),
					esc_attr( (string) get_option( $label_opt, '' ) ),
					esc_attr( $defaults[ $label_opt ] ),
					'cart' === $panel
						? esc_html__( 'Shown where the price would be, on the product page and in the shop and search lists. Also used for any other product whose price shows only in the cart (a store item priced below MAP, a variation). Blank = the text shown greyed out.', 'opengunstore' )
						: esc_html__( 'Shown where the price would be, on the product page and in the shop and search lists. Blank = the text shown greyed out.', 'opengunstore' )
				);
			}
			echo '</tbody></table></details>';
		}
		submit_button( __( 'Save Rules', 'opengunstore' ) );
		echo '</form>';
	}

	public function save_rules(): void {
		self::guard();
		foreach ( self::PANEL_TEXTS as $pair ) {
			self::save_text( 'texts', $pair[0], 'text' );
			self::save_text( 'texts', $pair[1], 'textarea' );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() checked it.
		if ( ! isset( $_POST['pos_fp'] ) ) {
			self::back( 'rules', 'texts_saved' );   // the rules could not be read, so they were not shown.
		}
		$posted_fp = sanitize_key( wp_unslash( (string) $_POST['pos_fp'] ) );
		$ticked    = array();
		foreach ( array_keys( MapRules::PANELS ) as $panel ) {
			$ticked[ $panel ] = isset( $_POST['brands'][ $panel ] ) && is_array( $_POST['brands'][ $panel ] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['brands'][ $panel ] ) )
				: array();
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$form = MapRules::rows_from_form( $ticked );
		if ( '' !== $form['error'] ) {
			self::back( 'rules', $form['error'] );
		}
		$now = self::pos( 'pricing_settings_get', array() );
		if ( is_wp_error( $now ) ) {
			self::pos_failed( $now );
		}
		$current = (array) ( $now['brand_map_modes'] ?? array() );
		if ( MapRules::fingerprint( $current ) !== $posted_fp ) {
			self::back( 'rules', 'changed' );
		}
		if ( MapRules::fingerprint( $form['rows'] ) === $posted_fp ) {
			self::back( 'rules', 'texts_saved' );   // nothing to tell the POS.
		}
		$saved = self::pos(
			'pricing_settings_save',
			array(
				'payload' => array(
					'brand_map_modes'     => $form['rows'],
					'expected_mode_count' => count( $form['rows'] ),
				),
			)
		);
		if ( is_wp_error( $saved ) ) {
			self::pos_failed( $saved );
		}
		self::back( 'rules', 'rules_saved' );
	}

	/** Rule panel titles, as the reference plugin names them. */
	private static function panel_names(): array {
		return array(
			'email'  => __( 'Email for Price', 'opengunstore' ),
			'call'   => __( 'Call for Price', 'opengunstore' ),
			'cart'   => __( 'Add to Cart for Price', 'opengunstore' ),
			'always' => __( 'Always Add to Cart for Price', 'opengunstore' ),
			'ignore' => __( 'Don\'t Enforce MAP', 'opengunstore' ),
		);
	}

	/**
	 * The website's brand names (all, products or not). WordPress stores a term
	 * name HTML-escaped ('Smith &amp; Wesson'); decoded, or brand_key would read
	 * 'amp' as a word and the brand would never match the POS.
	 *
	 * @return array<int,string>
	 */
	private static function woo_brands(): array {
		$terms = get_terms( array( 'taxonomy' => 'product_brand', 'hide_empty' => false, 'fields' => 'names' ) );
		return is_array( $terms ) ? array_map( static fn( $name ): string => wp_specialchars_decode( (string) $name, ENT_QUOTES ), $terms ) : array();
	}

	/**
	 * Every drop-ship distributor's catalog brands, in the catalog's spelling —
	 * what the POS matches a drop-ship listing by (catalog_brand). Most website
	 * products carry no brand term, so the terms alone would leave most brands
	 * unpickable. Cached for six hours; a house that fails is skipped and the
	 * partial list is not cached.
	 *
	 * @param array<int,mixed> $houses pricing_settings_get houses.
	 * @return array<int,string>
	 */
	private static function catalog_brands( array $houses ): array {
		$cached = get_transient( self::VOCAB_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$names    = array();
		$complete = true;
		foreach ( $houses as $house ) {
			$house = (array) $house;
			$vocab = self::pos( 'catalog_vocab', array( 'distributor' => (string) ( $house['name'] ?? '' ) ) );
			if ( is_wp_error( $vocab ) ) {
				$complete = false;
				continue;
			}
			foreach ( (array) ( $vocab['brands'] ?? array() ) as $brand ) {
				$names[] = (string) ( ( (array) $brand )['name'] ?? '' );
			}
		}
		if ( $complete ) {
			set_transient( self::VOCAB_KEY, $names, 6 * HOUR_IN_SECONDS );
		}
		return $names;
	}

	/* -------------------------------------------------------------- settings */

	private function render_settings(): void {
		$sections = array(
			'general' => __( 'General', 'opengunstore' ),
			'email'   => __( 'Automated Email', 'opengunstore' ),
			'admin'   => __( 'Admin Notification', 'opengunstore' ),
			'link'    => __( 'Quick Link Settings', 'opengunstore' ),
		);
		$hints    = array(
			MapSettings::OPT_FROM_ADDRESS => __( 'Use an address your mail service may send from, or the email lands in spam.', 'opengunstore' ),
			/* translators: %s: the placeholders this template accepts. */
			MapSettings::OPT_BODY         => sprintf( __( 'Placeholders: %s. A blank line starts a new block. {product} as a block of its own (blank lines around it) is the photo and name; {quick_link} as a block of its own is the add-to-cart button, and the block right after it is the small grey fine print. A block with {phone} is dropped when the store has no phone.', 'opengunstore' ), implode( ' ', MapSettings::PLACEHOLDERS ) ),
		);
		$defaults = MapSettings::defaults();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="ffl_core_map_save_settings" />';
		wp_nonce_field( self::NONCE );
		foreach ( self::SETTINGS_FIELDS as $section => $fields ) {
			echo '<details class="ffl-map-panel" open><summary>' . esc_html( $sections[ $section ] ) . '</summary><table class="form-table" role="presentation"><tbody>';
			foreach ( $fields as $option => $field ) {
				list( $label, $kind ) = $field;
				$value                = (string) get_option( $option, '' );
				if ( MapSettings::OPT_BODY === $option && '' === trim( $value ) ) {
					$value = MapSettings::text( $option );   // a template is edited, not retyped.
				}
				$placeholder          = MapSettings::OPT_EMAIL_SUBMIT === $option ? MapSettings::text( MapSettings::OPT_EMAIL_CTA )
					: ( MapSettings::OPT_RECIPIENT === $option ? (string) get_option( 'admin_email' ) : ( $defaults[ $option ] ?? '' ) );
				echo '<tr><th scope="row"><label for="' . esc_attr( $option ) . '">' . esc_html( $label ) . '</label></th><td>';
				if ( 'check' === $kind ) {
					printf( '<input id="%1$s" type="checkbox" name="settings[%1$s]" value="1"%2$s />', esc_attr( $option ), checked( '1', $value, false ) );
				} elseif ( 'textarea' === $kind ) {
					printf(
						'<textarea id="%1$s" name="settings[%1$s]" rows="%2$d" class="large-text" placeholder="%3$s">%4$s</textarea>',
						esc_attr( $option ),
						MapSettings::OPT_BODY === $option ? 10 : 3,
						esc_attr( $placeholder ),
						esc_textarea( $value )
					);
				} else {
					printf(
						'<input id="%1$s" type="%2$s" class="regular-text" name="settings[%1$s]" value="%3$s" placeholder="%4$s" />',
						esc_attr( $option ),
						'email' === $kind ? 'email' : 'text',
						esc_attr( $value ),
						esc_attr( $placeholder )
					);
				}
				if ( isset( $hints[ $option ] ) ) {
					echo '<p class="description">' . esc_html( $hints[ $option ] ) . '</p>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></details>';
		}
		submit_button( __( 'Save Settings', 'opengunstore' ) );
		echo '</form>';
	}

	public function save_settings(): void {
		self::guard();
		$notice = 'settings_saved';
		foreach ( self::SETTINGS_FIELDS as $fields ) {
			foreach ( $fields as $option => $field ) {
				if ( ! self::save_text( 'settings', $option, $field[1] ) ) {
					$notice = 'bad_from';
				}
			}
		}
		self::back( 'settings', $notice );
	}

	/**
	 * Store one posted field. Returns false only when an email field was not a
	 * valid address (it is then cleared, never stored as typed).
	 */
	private static function save_text( string $group, string $option, string $kind ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() checked it.
		$source = $_POST[ $group ] ?? array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- unslashed on the next line, sanitized per kind below.
		$raw    = is_array( $source ) && isset( $source[ $option ] ) && is_scalar( $source[ $option ] ) ? wp_unslash( (string) $source[ $option ] ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$ok = true;
		switch ( $kind ) {
			case 'check':
				$value = '' !== $raw ? '1' : '0';
				break;
			case 'textarea':
				$value = sanitize_textarea_field( $raw );
				// The body box is pre-filled with the default; sent back unchanged it
				// stays "the default", so a later improved default still arrives.
				if ( $value === sanitize_textarea_field( MapSettings::defaults()[ $option ] ?? "\0" ) ) {
					$value = '';
				}
				break;
			case 'email':
				$value = sanitize_email( $raw );
				if ( '' !== trim( $raw ) && ! is_email( $value ) ) {
					$value = '';
					$ok    = false;
				}
				break;
			case 'emails':
				$value = implode( ', ', array_filter( array_map( 'sanitize_email', explode( ',', $raw ) ), 'is_email' ) );
				break;
			default:
				$value = sanitize_text_field( $raw );
		}
		update_option( $option, $value, false );
		return $ok;
	}

	/* ------------------------------------------------------------------ logs */

	private function render_logs(): void {
		MapInquiryLog::install();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- pagination.
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$page  = MapInquiryLog::page( $paged );
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Date', 'opengunstore' ), __( 'Product', 'opengunstore' ), __( 'Brand', 'opengunstore' ), __( 'Customer', 'opengunstore' ), __( 'Email', 'opengunstore' ), __( 'Emailed', 'opengunstore' ), __( 'Actions', 'opengunstore' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $page['rows'] ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No Email for Price requests yet.', 'opengunstore' ) . '</td></tr>';
		}
		foreach ( $page['rows'] as $row ) {
			$id = (int) $row['id'];
			printf(
				'<tr><td>%s</td><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td><a href="mailto:%s">%s</a></td><td>%s</td><td><a class="button button-small" href="%s">%s</a> <a class="button-link-delete" href="%s">%s</a></td></tr>',
				esc_html( (string) $row['created_at'] ),
				esc_url( (string) get_edit_post_link( (int) $row['product_id'] ) ),
				esc_html( (string) $row['product_name'] ),
				esc_html( (string) $row['brand'] ),
				esc_html( trim( $row['first_name'] . ' ' . $row['last_name'] ) ),
				esc_attr( (string) $row['email'] ),
				esc_html( (string) $row['email'] ),
				(int) $row['mail_sent'] ? esc_html__( 'Yes', 'opengunstore' ) : '<strong>' . esc_html__( 'Failed', 'opengunstore' ) . '</strong>',
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ffl_core_map_resend&log=' . $id ), 'ffl_core_map_log_' . $id ) ),
				esc_html__( 'Resend', 'opengunstore' ),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=ffl_core_map_delete&log=' . $id ), 'ffl_core_map_log_' . $id ) ),
				esc_html__( 'Delete', 'opengunstore' )
			);
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $page['total'] / MapInquiryLog::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', self::url( 'logs' ) ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			) . '</div></div>';
		}
	}

	public function resend(): void {
		$row = self::log_row();
		$ok  = ( new MapPrice() )->send_customer_email(
			(string) $row['first_name'],
			(string) $row['last_name'],
			(string) $row['email'],
			(int) $row['product_id'],
			(string) $row['product_name'],
			(string) $row['atc_url']
		);
		if ( $ok ) {
			MapInquiryLog::mark_sent( (int) $row['id'] );
		}
		self::back( 'logs', $ok ? 'resent' : 'mail_failed' );
	}

	public function delete(): void {
		MapInquiryLog::delete( (int) self::log_row()['id'] );
		self::back( 'logs', 'deleted' );
	}

	/** The log row a Resend/Delete link names, after the capability and nonce checks. */
	private static function log_row(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked below.
		$id = isset( $_GET['log'] ) ? absint( $_GET['log'] ) : 0;
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'opengunstore' ), 403 );
		}
		check_admin_referer( 'ffl_core_map_log_' . $id );
		$row = $id ? MapInquiryLog::get( $id ) : null;
		if ( null === $row ) {
			wp_die( esc_html__( 'That log entry no longer exists.', 'opengunstore' ), 404 );
		}
		return $row;
	}

	/* --------------------------------------------------------------- helpers */

	/** @return array<string,mixed>|\WP_Error The POS answer for a Drop-ship Center verb. */
	private static function pos( string $verb, array $args ) {
		return PosClient::call(
			(array) get_option( ConsoleProxy::OPTION_SETTINGS, array() ),
			(string) CenterAjax::pos_method( $verb ),
			(object) $args,
			CenterAjax::timeout( $verb )
		);
	}

	/** @return never */
	private static function pos_failed( \WP_Error $error ): void {
		set_transient(
			self::ERROR_KEY . get_current_user_id(),
			CenterAjax::error_payload( (string) $error->get_error_code(), (string) $error->get_error_message() )['message'],
			5 * MINUTE_IN_SECONDS
		);
		self::back( 'rules', 'pos_error' );
	}

	private static function guard(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'opengunstore' ), 403 );
		}
		check_admin_referer( self::NONCE );
	}

	private static function url( string $tab ): string {
		return add_query_arg( array( 'page' => self::PAGE_SLUG, 'tab' => $tab ), admin_url( 'admin.php' ) );
	}

	/** @return never */
	private static function back( string $tab, string $notice ): void {
		wp_safe_redirect( add_query_arg( 'map_notice', $notice, self::url( $tab ) ) );
		exit;
	}
}
