<?php
/**
 * MAP Pricing: the shopper-facing copy and the inquiry email, as WP options.
 *
 * Which brand gets which MAP mode is NOT here: the POS owns that table
 * (Drop-ship extension → Pricing Settings → brand_map_modes) and pushes the result onto
 * every product as `_osa_map_mode`. This class only holds what the website says
 * once a price is hidden — the Rules tab's per-rule texts and the Settings tab.
 *
 * Every text option stores '' for "use the default", so a default improved in a
 * later release reaches stores that never customised it.
 *
 * @package FflCore\Catalog
 */

declare( strict_types=1 );

namespace FflCore\Catalog;

defined( 'ABSPATH' ) || exit;

final class MapSettings {

	// Per-rule texts (Rules tab). The three labels predate the tabs; their option
	// names are kept so existing stores keep their copy.
	public const OPT_CART_LABEL = 'ffl_core_map_cart_label';
	public const OPT_EMAIL_CTA  = 'ffl_core_map_email_cta';
	public const OPT_CALL_CTA   = 'ffl_core_map_call_cta';
	public const OPT_CART_DESC  = 'ffl_core_map_cart_desc';
	public const OPT_EMAIL_DESC = 'ffl_core_map_email_desc';
	public const OPT_CALL_DESC  = 'ffl_core_map_call_desc';

	// Settings tab.
	public const OPT_EMAIL_SUBMIT  = 'ffl_core_map_email_submit';
	public const OPT_EMAIL_SUCCESS = 'ffl_core_map_email_success';
	public const OPT_PHONE         = 'ffl_core_map_phone';
	public const OPT_FROM_NAME     = 'ffl_core_map_from_name';
	public const OPT_FROM_ADDRESS  = 'ffl_core_map_from_address';
	public const OPT_SUBJECT       = 'ffl_core_map_email_subject';
	public const OPT_HEADING       = 'ffl_core_map_email_heading';
	public const OPT_BODY          = 'ffl_core_map_email_body';
	public const OPT_SKIP_ADMIN    = 'ffl_core_map_skip_admin';
	public const OPT_RECIPIENT     = 'ffl_core_map_recipient';
	public const OPT_QUICK_LINK    = 'ffl_core_map_quick_link_text';

	/** The placeholders the subject, heading and body understand. */
	public const PLACEHOLDERS = array( '{first_name}', '{last_name}', '{product_name}', '{product}', '{quick_link}', '{phone}', '{store_name}' );

	/** The mono stack EmailStyles sets labels in. */
	private const MONO = "'IBM Plex Mono', ui-monospace, Menlo, Consolas, monospace";

	/**
	 * ink / steel-1 / paper-edge from the theme palette, as the email frame
	 * (EmailStyles) uses them, so the button and hairlines match the frame on
	 * every store; built-in values where EmailStyles is not loaded.
	 *
	 * @return array{ink:string,grey:string,edge:string}
	 */
	private static function palette(): array {
		$t = class_exists( '\FflCore\EmailStyles' ) ? \FflCore\EmailStyles::tokens() : array();
		return array(
			'ink'  => (string) ( $t['ink'] ?? '#0A0A0A' ),
			'grey' => (string) ( $t['steel-1'] ?? '#5A5A5A' ),
			'edge' => (string) ( $t['paper-edge'] ?? '#D9D9D9' ),
		);
	}

	/**
	 * Built-in copy for every text option. A function, not a constant: the
	 * strings are translatable.
	 *
	 * @return array<string,string>
	 */
	public static function defaults(): array {
		return array(
			self::OPT_CART_LABEL    => __( 'Add to cart to see price', 'opengunstore' ),
			self::OPT_EMAIL_CTA     => __( 'Email for price', 'opengunstore' ),
			self::OPT_CALL_CTA      => __( 'Call for price', 'opengunstore' ),
			self::OPT_CART_DESC     => '',
			self::OPT_EMAIL_DESC    => __( 'The manufacturer does not allow us to publish our price for this item. Enter your email and we will send you a link that adds it to your cart, where the price is shown.', 'opengunstore' ),
			self::OPT_CALL_DESC     => __( 'The manufacturer does not allow us to publish our price for this item. Call us and we will quote it.', 'opengunstore' ),
			self::OPT_EMAIL_SUBMIT  => '',
			self::OPT_EMAIL_SUCCESS => __( 'Thanks! Check your inbox for a link that shows the price in your cart.', 'opengunstore' ),
			self::OPT_PHONE         => '',
			self::OPT_FROM_NAME     => '',
			self::OPT_FROM_ADDRESS  => '',
			self::OPT_SUBJECT       => __( 'Your price for {product_name}', 'opengunstore' ),
			self::OPT_HEADING       => __( 'Your price is in your cart', 'opengunstore' ),
			self::OPT_BODY          => __( "Hi {first_name},\n\nThanks for asking. The manufacturer doesn't let us show this price online, so we've put it where you can see it: in your cart.\n\n{product}\n\n{quick_link}\n\nThe button adds the item to your cart. You're not buying anything until you check out, and you can remove it any time.\n\nQuestions? Just reply to this email.\n\nOr call us at {phone}.\n\n{store_name}", 'opengunstore' ),
			self::OPT_RECIPIENT     => '',
			self::OPT_QUICK_LINK    => __( 'See my price in cart →', 'opengunstore' ),
		);
	}

	/** A text option, or its default when blank. */
	public static function text( string $option ): string {
		$value = trim( (string) get_option( $option, '' ) );
		return '' !== $value ? $value : ( self::defaults()[ $option ] ?? '' );
	}

	/** The MAP phone, else the store's own. */
	public static function phone(): string {
		$phone = self::text( self::OPT_PHONE );
		return '' !== $phone ? $phone : \FflCore\StoreIdentity::phone();
	}

	/**
	 * Resolve a telephone number to strict E.164 (`+12545550100`), or '' when it
	 * cannot be resolved. PURE.
	 *
	 * FAIL-CLOSED: '' means the caller omits `telephone` entirely. Passing an
	 * unrecognised string through — which is what this did before — published
	 * `"telephone": "not a phone"` on a licensed dealer's structured data, and a
	 * consumer has no way to tell that it is not a number.
	 *
	 * `+1` is added only for an unambiguous 10-digit (or 1 + 10-digit) US number.
	 * A number that already carries a `+` keeps its own country code. Anything
	 * else — a short code, an extension, freehand text — resolves to nothing,
	 * because guessing a country code publishes a wrong phone number.
	 */
	public static function e164( string $phone ): string {
		$phone = trim( $phone );
		if ( '' === $phone ) {
			return '';
		}

		$digits = (string) preg_replace( '/\D+/', '', $phone );

		// Already international: trust the country code, normalise the rest.
		// E.164 allows at most 15 digits, and no real number has fewer than 7.
		if ( str_starts_with( $phone, '+' ) ) {
			$len = strlen( $digits );
			return ( $len >= 7 && $len <= 15 ) ? '+' . $digits : '';
		}

		if ( 11 === strlen( $digits ) && str_starts_with( $digits, '1' ) ) {
			$digits = substr( $digits, 1 );
		}

		// An extension, a short code, or a typo. Say nothing rather than
		// something false.
		if ( 10 !== strlen( $digits ) ) {
			return '';
		}

		return '+1' . $digits;
	}

	/** A US number stored as E.164 (+12545550100) as people write it: (254) 555-0100. */
	public static function display_phone( string $phone ): string {
		return preg_match( '/^\+1(\d{3})(\d{3})(\d{4})$/', $phone, $m ) ? "({$m[1]}) {$m[2]}-{$m[3]}" : $phone;
	}

	/** The Email for price form's button: its own text, else the rule's label. */
	public static function submit_text(): string {
		$value = trim( (string) get_option( self::OPT_EMAIL_SUBMIT, '' ) );
		return '' !== $value ? $value : self::text( self::OPT_EMAIL_CTA );
	}

	public static function skip_admin(): bool {
		return (bool) get_option( self::OPT_SKIP_ADMIN, false );
	}

	/** Who hears about each inquiry: the setting's valid addresses, else the site admin. */
	public static function recipient(): string {
		$emails = array_filter( array_map( 'trim', explode( ',', (string) get_option( self::OPT_RECIPIENT, '' ) ) ), 'is_email' );
		return $emails ? implode( ',', $emails ) : (string) get_option( 'admin_email' );
	}

	/**
	 * The From header for the shopper's email, or null to leave the site's own
	 * From (mail plugin / WordPress default) alone. Only this email carries it —
	 * a global wp_mail_from filter would re-sign every order email too.
	 */
	public static function from_header(): ?string {
		$address = sanitize_email( (string) get_option( self::OPT_FROM_ADDRESS, '' ) );
		if ( '' === $address || ! is_email( $address ) ) {
			return null;
		}
		$name = str_replace( array( "\r", "\n", '"' ), '', trim( (string) get_option( self::OPT_FROM_NAME, '' ) ) );
		return 'From: ' . ( '' !== $name ? '"' . $name . '" ' : '' ) . '<' . $address . '>';
	}

	/**
	 * The shopper's email, laid out like the store's other emails (design
	 * approved 2026-10-15): a heading, short paragraphs, the item as photo +
	 * name, one black button, then the fine print.
	 *
	 * The body template is cut into blocks at blank lines. A block that is just
	 * {product} becomes the item row, one that is just {quick_link} the button,
	 * and the block right after the button is the fine print (smaller, grey);
	 * every other block is a paragraph, where {quick_link} is the button too and
	 * {product} the product's name. A block naming {phone} is left out when the
	 * store has no phone, rather than end on "call us at ." — which is why the
	 * default keeps "reply to this email" in a block of its own.
	 *
	 * Every value is escaped before it reaches the HTML, the template too — an
	 * admin's `<` must print as a `<`. The body is the content only: the sender
	 * wraps it in the store's email frame (masthead, footer).
	 *
	 * @param array{first_name:string,last_name:string,product_name:string,link:string,store_name:string,image:string,phone:string} $values
	 * @return array{subject:string,heading:string,body:string}
	 */
	public static function render_email( string $subject, string $heading, string $body, string $button, array $values ): array {
		$map = array(
			'{first_name}'   => $values['first_name'],
			'{last_name}'    => $values['last_name'],
			'{product_name}' => $values['product_name'],
			'{product}'      => $values['product_name'],
			'{phone}'        => $values['phone'],
			'{store_name}'   => $values['store_name'],
		);
		// A subject or heading is one plain line: a newline in a subject would
		// start a new mail header.
		$line   = static fn( string $text ): string => str_replace( array( "\r", "\n" ), ' ', strtr( str_replace( '{quick_link}', $values['link'], $text ), $map ) );
		$token  = '[[ffl-map-quick-link]]'; // survives esc_html() unchanged.
		$colors = self::palette();
		$anchor = sprintf(
			'<a href="%s" style="display:inline-block;background:%s;color:#FFFFFF;border:1px solid %s;font-family:%s;font-size:12px;font-weight:700;letter-spacing:0.12em;text-transform:uppercase;text-decoration:none;padding:16px 22px;line-height:16px;">%s</a>',
			esc_url( $values['link'] ),
			$colors['ink'],
			$colors['ink'],
			self::MONO,
			esc_html( $button )
		);

		$out          = array();
		$after_button = false;
		foreach ( (array) preg_split( '/\R[ \t]*\R/', trim( $body ) ) as $block ) {
			$block        = trim( (string) $block );
			$fine         = $after_button;   // only the block RIGHT after the button.
			$after_button = false;
			if ( '' === $block || ( '' === $values['phone'] && str_contains( $block, '{phone}' ) ) ) {
				continue;
			}
			if ( '{product}' === $block ) {
				$out[] = self::item_html( $values['product_name'], $values['image'], $colors );
				continue;
			}
			if ( '{quick_link}' === $block ) {
				$out[]        = '<p style="margin:4px 0 20px;">' . $anchor . '</p>';
				$after_button = true;
				continue;
			}
			// em, not px: WooCommerce's phone rule shrinks the body text, and fixed
			// fine print would then outgrow the paragraphs around it.
			$style = $fine ? 'margin:0 0 16px;font-size:0.87em;line-height:1.6;color:' . $colors['grey'] . ';' : 'margin:0 0 16px;';
			$text  = strtr( str_replace( '{quick_link}', $token, $block ), $map );
			$out[] = '<p style="' . $style . '">' . str_replace( $token, $anchor, nl2br( esc_html( $text ) ) ) . '</p>';
		}

		return array(
			'subject' => $line( $subject ),
			'heading' => $line( $heading ),
			'body'    => implode( "\n", $out ),
		);
	}

	/**
	 * The item row: photo (when the product has one) and name between two
	 * hairlines. A table, not flexbox — mail clients lay out tables only. An
	 * email client that blocks images shows the name as the photo's alt text.
	 */
	private static function item_html( string $name, string $image, array $colors ): string {
		// Width only: a store whose thumbnails are not square keeps their shape.
		$photo = '' === $image ? '' : sprintf(
			'<td width="120" style="width:120px;padding:16px 18px 16px 0;vertical-align:middle;"><img src="%s" width="120" alt="%s" style="display:block;width:120px;height:auto;border:1px solid %s;" /></td>',
			esc_url( $image ),
			esc_attr( $name ),
			$colors['edge']
		);
		return sprintf(
			'<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%%" style="width:100%%;border-collapse:collapse;border-top:1px solid %1$s;border-bottom:1px solid %1$s;margin:0 0 20px;"><tr>%2$s<td style="padding:16px 0;vertical-align:middle;"><span style="display:block;font-family:%3$s;font-size:10px;font-weight:500;letter-spacing:0.16em;text-transform:uppercase;color:%4$s;padding-bottom:6px;">%5$s</span><span style="font-size:15px;font-weight:600;line-height:1.35;color:%6$s;">%7$s</span></td></tr></table>',
			$colors['edge'],
			$photo,
			self::MONO,
			$colors['grey'],
			esc_html__( 'Item', 'opengunstore' ),
			$colors['ink'],
			esc_html( $name )
		);
	}
}
