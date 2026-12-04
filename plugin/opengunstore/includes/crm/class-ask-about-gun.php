<?php
/**
 * "Ask about this gun": a button by the buy area of a single-gun product page
 * (one whose SKU carries a serial) that opens a small question form. The lead
 * goes to the POS CRM (PosInquiry), and a plain email to the MAP inquiry recipient
 * tells staff it came in; when the POS does not take it, that email is the
 * question itself, so one is never lost.
 *
 * The product page is full-page cached, so the markup carries nothing per
 * visitor. Abuse protection follows the sell form (SellAjax): a token endpoint
 * the JS calls (nonce + timestamp + HMAC), a honeypot, a signed-timestamp age
 * window and a per-IP limit that only counts valid submissions. It has its own
 * nonce action, signature domain, limits and counters, so the two forms'
 * budgets stay independent.
 *
 * @package FflCore\Crm
 */

declare( strict_types=1 );

namespace FflCore\Crm;

use FflCore\Catalog\MapSettings;
use FflCore\Catalog\PriceBadges;
use FflCore\Serials;

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/class-serials.php';
require_once dirname( __DIR__ ) . '/catalog/class-map-settings.php';
require_once dirname( __DIR__ ) . '/catalog/class-price-badges.php';
require_once __DIR__ . '/class-pos-inquiry.php';

final class AskAboutGun {

	public const ACTION_TOKEN  = 'ffl_core_ask_token';
	public const ACTION_SUBMIT = 'ffl_core_ask_submit';
	public const NONCE_ACTION  = 'ffl_core_ask';
	/** A nonsense name on purpose: autofill fills fields named like website/url/company. */
	public const HONEYPOT = 'osa_ask_qx';

	public const MIN_FILL_SECONDS = 3;
	public const MAX_FILL_SECONDS = 12 * HOUR_IN_SECONDS;
	/** Valid questions accepted per IP per hour. */
	public const RL_HOUR_MAX = 5;

	public const MAX_NAME    = 100;
	public const MAX_EMAIL   = 100;
	public const MAX_PHONE   = 30;
	public const MAX_MESSAGE = 2000;

	/** The buy row is rendered once per page; so is the box. */
	private bool $rendered = false;

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION_TOKEN, array( $this, 'handle_token' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION_TOKEN, array( $this, 'handle_token' ) );
		add_action( 'wp_ajax_' . self::ACTION_SUBMIT, array( $this, 'handle_submit' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION_SUBMIT, array( $this, 'handle_submit' ) );
		// Before PriceBadges' priority-10 filter, so the box comes before the
		// buyer's-guide links that follow the buy row.
		add_filter( 'render_block_core/group', array( $this, 'filter_buy_row' ), 9, 2 );
	}

	// ---- Product page ----------------------------------------------------

	/**
	 * A single gun (its SKU carries a serial) that is published and in stock: a
	 * sold gun's page stays up, and is not one to ask about.
	 *
	 * @param mixed $product WC_Product|false|null.
	 */
	public static function askable( $product ): bool {
		return $product instanceof \WC_Product
			&& 'publish' === $product->get_status()
			&& $product->is_in_stock()
			&& null !== Serials::serial_from_sku( (string) $product->get_sku() );
	}

	/**
	 * `render_block_core/group`: right after the buy row — a sibling, not a third
	 * item inside the nowrap price + add-to-cart row (see PriceBadges::append_guides).
	 * The row holds the add-to-cart form (or, where the price is hidden, the MAP
	 * box that replaces it), so this shows either way.
	 *
	 * @param mixed $content Group block HTML.
	 * @param mixed $block   Parsed block.
	 */
	public function filter_buy_row( $content, $block = array() ) {
		if ( $this->rendered || ! function_exists( 'is_product' ) || ! is_product() || ! is_array( $block ) || ! PriceBadges::is_buy_row( $block ) ) {
			return $content;
		}
		$product = wc_get_product( (int) get_queried_object_id() );
		if ( ! self::askable( $product ) || ! PosInquiry::configured() ) {
			return $content;
		}
		$this->rendered = true;
		return (string) $content . $this->box( $product );
	}

	private function box( \WC_Product $product ): string {
		wp_enqueue_style( 'ffl-core-ask-gun', FFL_CORE_URL . 'public/assets/css/ask-gun.css', array(), FFL_CORE_VERSION );
		wp_enqueue_script( 'ffl-core-ask-gun', FFL_CORE_URL . 'public/assets/js/ask-gun.js', array(), FFL_CORE_VERSION, true );

		$uid   = 'osa-ask-' . $product->get_id();
		$field = static function ( string $name, string $label, string $type, string $autocomplete, int $max, bool $required ) use ( $uid ): string {
			return sprintf(
				'<p><label for="%1$s-%2$s">%3$s</label><input id="%1$s-%2$s" type="%4$s" name="%2$s" autocomplete="%5$s" maxlength="%6$d"%7$s /></p>',
				esc_attr( $uid ),
				esc_attr( $name ),
				esc_html( $label ),
				esc_attr( $type ),
				esc_attr( $autocomplete ),
				$max,
				$required ? ' required' : ''
			);
		};
		return sprintf(
			'<div class="osa-ask" data-ajax="%s" data-token-action="%s" data-submit-action="%s">',
			esc_url( admin_url( 'admin-ajax.php' ) ),
			esc_attr( self::ACTION_TOKEN ),
			esc_attr( self::ACTION_SUBMIT )
		)
			. sprintf(
				'<button type="button" class="button wp-element-button osa-ask__toggle" aria-expanded="false" aria-controls="%s-form">%s</button>',
				esc_attr( $uid ),
				esc_html__( 'Ask about this gun', 'opengunstore' )
			)
			// method=post: a native submit must never put the visitor's details in a URL.
			. sprintf( '<form class="osa-ask__form" id="%s-form" method="post" aria-label="%s" hidden>', esc_attr( $uid ), esc_attr__( 'Ask about this gun', 'opengunstore' ) )
			. '<div class="osa-ask__fields">'
			. sprintf( '<input type="hidden" name="product_id" value="%d" />', $product->get_id() )
			// Honeypot: off-screen rather than display:none (some bots skip hidden inputs).
			. '<p aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden;">'
			. sprintf( '<label>Leave this empty <input type="text" name="%s" value="" tabindex="-1" autocomplete="off" aria-hidden="true" data-1p-ignore data-lpignore="true" /></label></p>', esc_attr( self::HONEYPOT ) )
			. $field( 'name', __( 'Your name', 'opengunstore' ), 'text', 'name', self::MAX_NAME, true )
			. $field( 'email', __( 'Email address', 'opengunstore' ), 'email', 'email', self::MAX_EMAIL, true )
			. $field( 'phone', __( 'Phone (optional)', 'opengunstore' ), 'tel', 'tel', self::MAX_PHONE, false )
			. sprintf(
				'<p><label for="%1$s-message">%2$s</label><textarea id="%1$s-message" name="message" rows="4" maxlength="%3$d" required></textarea></p>',
				esc_attr( $uid ),
				esc_html__( 'Your question', 'opengunstore' ),
				self::MAX_MESSAGE
			)
			. '<p><button type="submit" class="button alt wp-element-button">' . esc_html__( 'Send', 'opengunstore' ) . '</button></p>'
			. '</div>'
			. '<p class="osa-ask__msg" role="status" aria-live="polite"></p>'
			. '</form></div>';
	}

	// ---- Endpoints -------------------------------------------------------

	/** Fresh nonce + signed timestamp (admin-ajax answers are never page-cached). */
	public function handle_token(): void {
		$ts = time();
		wp_send_json_success(
			array(
				'nonce' => wp_create_nonce( self::NONCE_ACTION ),
				'ts'    => $ts,
				'sig'   => self::sign( $ts ),
			)
		);
	}

	public function handle_submit(): void {
		if ( ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) !== 'POST' ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against a literal.
			wp_send_json_error( array( 'message' => __( 'POST only', 'opengunstore' ) ), 405 );
		}

		// Honeypot: answer like a success so a bot learns nothing, send nothing.
		if ( '' !== self::field( self::HONEYPOT ) ) {
			wp_send_json_success( array( 'message' => self::thanks() ) );
		}

		if ( ! wp_verify_nonce( self::field( '_nonce' ), self::NONCE_ACTION ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Your session expired — please try again.', 'opengunstore' ) ),
				403
			);
		}

		// Signed timestamp from handle_token(): a human needs a few seconds, a bot submits instantly.
		$ts  = (int) self::field( 'ts' );
		$age = time() - $ts;
		if (
			$ts <= 0
			|| ! hash_equals( self::sign( $ts ), self::field( 'sig' ) )
			|| $age < self::MIN_FILL_SECONDS
			|| $age > self::MAX_FILL_SECONDS
		) {
			wp_send_json_error( array( 'message' => __( 'Something went wrong — please try again.', 'opengunstore' ) ), 422 );
		}

		$ip       = \FflCore\RateLimit::ip();
		$too_many = array( 'message' => __( 'Too many questions from your connection — please try again later, or call us.', 'opengunstore' ) );
		if ( \FflCore\RateLimit::count( 'ask', $ip, HOUR_IN_SECONDS ) >= self::RL_HOUR_MAX ) {
			wp_send_json_error( $too_many, 429 );
		}

		$data = self::parse();
		if ( ! empty( $data['errors'] ) ) {
			wp_send_json_error( array( 'errors' => $data['errors'] ), 422 );
		}
		$product_id = absint( self::field( 'product_id' ) );
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		if ( ! self::askable( $product ) ) {
			wp_send_json_error( array( 'message' => __( 'This gun is not available to ask about.', 'opengunstore' ) ), 404 );
		}

		// Counted only now: a typo or a stale product never spends the budget.
		if ( \FflCore\RateLimit::hit( 'ask', $ip, HOUR_IN_SECONDS ) > self::RL_HOUR_MAX ) {
			wp_send_json_error( $too_many, 429 );
		}

		if ( ! $this->deliver( $data['data'], $product, $ip ) ) {
			wp_send_json_error(
				array( 'message' => __( 'We could not send your question right now. Please try again in a few minutes, or call us.', 'opengunstore' ) ),
				500
			);
		}
		wp_send_json_success( array( 'message' => self::thanks() ) );
	}

	/**
	 * Hand the question to staff: the POS CRM, and a plain email either way. Not
	 * filed => the email carries Reply-To, so the team mailbox brings it into the
	 * CRM as the customer's mail. Filed => no Reply-To: it is a notice from the
	 * site, and the CRM does not file the question a second time.
	 *
	 * @param array{name:string,email:string,phone:string,message:string} $data Clean fields from parse().
	 * @return bool False when neither the POS nor the email took it.
	 */
	public function deliver( array $data, \WC_Product $product, string $ip ): bool {
		$sku  = (string) $product->get_sku();
		$url  = $product->get_permalink();
		$name = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $product->get_name() ) ) );
		$filed = PosInquiry::send(
			array(
				'kind'      => 'ask',
				'full_name' => $data['name'],
				'email'     => $data['email'],
				'phone'     => $data['phone'],
				'message'   => $data['message'],
				'sku'       => $sku,
				'url'       => $url,
			)
		);
		$body = sprintf(
			"Question about: %s\nSKU: %s\nPage: %s\n\nFrom: %s <%s>\nPhone: %s\n\n%s\n\nIP: %s\n",
			$name,
			$sku,
			$url,
			$data['name'],
			$data['email'],
			'' !== $data['phone'] ? $data['phone'] : '(not provided)',
			$data['message'],
			$ip
		);
		$sent = wp_mail( MapSettings::recipient(), 'Question about ' . $name, $body, $filed ? array() : array( 'Reply-To: ' . $data['email'] ) );
		if ( $filed || $sent ) {
			return true;
		}
		error_log( sprintf( 'ffl-core: ask-about-gun question for %s from <%s> reached neither the POS nor email', $sku, $data['email'] ) );
		return false;
	}

	/**
	 * Validate + sanitize the submitted fields.
	 *
	 * @return array{data:array<string,string>,errors:array<string,string>}
	 */
	public static function parse(): array {
		$errors = array();
		$data   = array(
			'name'    => self::field( 'name' ),
			'email'   => self::field( 'email' ),
			'phone'   => self::field( 'phone' ),
			'message' => self::field( 'message', true ),
		);
		if ( '' === $data['name'] || mb_strlen( $data['name'] ) > self::MAX_NAME ) {
			$errors['name'] = __( 'Please enter your name.', 'opengunstore' );
		}
		$data['email'] = sanitize_email( $data['email'] );
		if ( ! is_email( $data['email'] ) || mb_strlen( $data['email'] ) > self::MAX_EMAIL ) {
			$errors['email'] = __( 'Please enter a valid email address.', 'opengunstore' );
		}
		if ( mb_strlen( $data['phone'] ) > self::MAX_PHONE || ! preg_match( '/^[0-9+()\-. ]*$/', $data['phone'] ) ) {
			$errors['phone'] = __( 'Please use digits, spaces, and + ( ) - . only.', 'opengunstore' );
		}
		if ( '' === $data['message'] || mb_strlen( $data['message'] ) > self::MAX_MESSAGE ) {
			$errors['message'] = __( 'Please enter your question (2,000 characters max).', 'opengunstore' );
		}
		return array(
			'data'   => $data,
			'errors' => $errors,
		);
	}

	// ---- Helpers ---------------------------------------------------------

	private static function thanks(): string {
		return __( 'Thanks. We will get back to you by email.', 'opengunstore' );
	}

	/** A POST field as a trimmed, sanitized string; arrays/objects read as ''. */
	private static function field( string $key, bool $multiline = false ): string {
		$value = $_POST[ $key ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- handle_submit() verifies the nonce; unslashed and sanitized below.
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = wp_unslash( (string) $value );
		return trim( $multiline ? sanitize_textarea_field( $value ) : sanitize_text_field( $value ) );
	}

	/** Domain-separated from the sell form's signature, so one form's token is no good on the other. */
	private static function sign( int $ts ): string {
		return hash_hmac( 'sha256', 'ask|' . $ts, wp_salt( 'nonce' ) );
	}
}
