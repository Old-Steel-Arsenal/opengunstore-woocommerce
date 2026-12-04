<?php
/**
 * Email design system.
 *
 * One stylesheet for every WooCommerce email. WC_Email::apply_inline_style()
 * runs `woocommerce_email_styles` over its own CSS and then inlines the result
 * with Emogrifier, so appending here restyles all sixteen registered emails
 * without overriding a single template.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class EmailStyles {

	/**
	 * Brand palette fallback, used when global styles are unavailable.
	 * Mirrors osa-arsenal's theme.json.
	 */
	private const FALLBACK = array(
		'ink'        => '#0A0A0A',
		'steel-1'    => '#5A5A5A',
		'steel-2'    => '#8A8A8A',
		'paper-edge' => '#D9D9D9',
		'paper-tint' => '#EFEFEF',
		'paper'      => '#FFFFFF',
	);

	/**
	 * Resolve the six brand tokens from the active theme.
	 *
	 * Only the `theme` and `custom` origins are read. The `default` origin is
	 * WordPress's own black/white/cyan-blue set — merging it would let core
	 * slugs shadow brand ones. Unknown slugs are ignored, so the returned
	 * array always has exactly the FALLBACK keys.
	 *
	 * @return array<string, string> slug => hex.
	 */
	public static function tokens(): array {
		$out = self::FALLBACK;

		if ( ! function_exists( 'wp_get_global_settings' ) ) {
			return $out;
		}

		$palette = wp_get_global_settings( array( 'color', 'palette' ) );
		if ( ! is_array( $palette ) ) {
			return $out;
		}

		foreach ( array( 'theme', 'custom' ) as $origin ) {
			foreach ( (array) ( $palette[ $origin ] ?? array() ) as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				$slug  = (string) ( $entry['slug'] ?? '' );
				$color = (string) ( $entry['color'] ?? '' );
				if ( '' !== $color && array_key_exists( $slug, $out ) ) {
					$out[ $slug ] = $color;
				}
			}
		}

		return $out;
	}

	public function register(): void {
		add_filter( 'woocommerce_email_styles', array( self::class, 'append' ), 20, 1 );
	}

	/**
	 * Append to WooCommerce's stylesheet — never replace it. Equal-specificity
	 * rules later in the sheet win, which is why priority 20 is enough for
	 * everything except the two !important radii.
	 *
	 * @param string $css Incoming CSS.
	 */
	public static function append( $css ): string {
		return (string) $css . "\n" . self::css();
	}

	/**
	 * The email stylesheet. Every rule must be inline-able: Emogrifier
	 * cannot inline media queries or pseudo-classes, and clients that strip
	 * <style> would lose them.
	 */
	public static function css(): string {
		$t     = self::tokens();
		$ink   = $t['ink'];
		$s1    = $t['steel-1'];
		$edge  = $t['paper-edge'];
		$paper = $t['paper'];
		$sans  = "'Archivo', 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif";
		$mono  = "'IBM Plex Mono', ui-monospace, Menlo, Consolas, monospace";

		// steel-2 (#8A8A8A) is deliberately absent: 3.45:1 on paper fails WCAG
		// AA, and every surface here is on paper. It is a dark-background token.
		// paper-tint is absent too -- the address block no longer carries a fill.

		return <<<CSS
/* ---- Email design system ---------------------------------------------- */
body { color-scheme: light; background: {$paper}; }

/* Geometry: hard edges. WooCommerce arms the latter two radii
   (email-styles.php:124,129), so those two overrides must be armed to match --
   the only two in this sheet, guarded by a test that counts them. */
#inner_wrapper { border-radius: 0; }
#template_container { border-radius: 0 !important; border: 1px solid {$ink}; }
#template_header { border-radius: 0 !important; border-bottom: 1px solid {$ink}; }

/* Masthead. #template_header_image is a <td>, 600px, sitting flush on the
   container. Filling it puts the wordmark inside the brand instead of
   orphaning it above. Vertical padding lives on the <p>, never on the <td>:
   WooCommerce's mobile query overrides that td's padding with an armed rule
   we cannot outrank. */
#template_header_image { background-color: {$ink}; padding: 0 32px; }

/* Set in the mono stack, not sans. Archivo never renders in mail, so the sans
   stack resolves to Helvetica Neue -- a system default. Menlo/Consolas are
   preinstalled, so mono lands on a designed face. If the brand carries on
   geometry, build it on the stack we actually control. */
.email-logo-text {
	display: block;
	font-family: {$mono};
	font-size: 14px;
	font-weight: 700;
	letter-spacing: 0.28em;
	text-transform: uppercase;
	color: {$paper};
	line-height: 1.25;
	padding: 21px 0 20px;
	margin: 0;
}

#header_wrapper { padding: 30px 32px 0; }

#header_wrapper h1, h1 {
	font-family: {$sans};
	font-size: 21px;
	font-weight: 700;
	letter-spacing: 0.04em;
	line-height: 1.25;
	text-transform: uppercase;
	color: {$ink};
	margin: 0;
	padding: 0 0 26px;
}

/* Section marker, not a second headline: h1 21 / h2 13 is the hierarchy.
   Still NOT h3 -- WooCommerce renders product names as h3. */
#body_content h2 {
	font-family: {$sans};
	font-size: 13px;
	font-weight: 700;
	letter-spacing: 0.12em;
	line-height: 1.3;
	text-transform: uppercase;
	color: {$ink};
	margin: 0 0 14px;
}

/* The order number lives inside that h2 and is a datum, not heading text.
   Verified: the only <span> inside an <h2> in any email template. */
#body_content h2 span {
	display: block;
	font-family: {$mono};
	font-size: 12px;
	font-weight: 500;
	letter-spacing: 0.06em;
	text-transform: none;
	color: {$s1};
	padding-top: 7px;
}

/* "Customer note" -- verified as the only <b> in these four tables. */
#body_content table.email-order-details td b {
	font-family: {$mono};
	font-size: 10px;
	font-weight: 500;
	letter-spacing: 0.16em;
	text-transform: uppercase;
	color: {$s1};
}

/* Username on reset-password and new-account. Verified: the only <b> inside a
   <p> in any email template, and it is a username in both. The datum reads as
   a datum without restructuring copy we do not own. */
#body_content p b {
	font-family: {$mono};
	font-size: 15px;
	font-weight: 700;
	letter-spacing: 0.02em;
	color: {$ink};
}

#body_content_inner_cell { padding: 26px 32px 32px; }

#body_content p, .td, #body_content_inner {
	font-family: {$sans};
	color: {$ink};
	line-height: 1.6;
}

/* Label idiom scoped to thead. This is what stops the downloads table's
   <tbody> <th> -- the product NAME -- from becoming a tracked mono label. */
#body_content table.email-order-details thead th {
	font-family: {$mono};
	font-size: 10px;
	font-weight: 500;
	letter-spacing: 0.16em;
	text-transform: uppercase;
	color: {$s1};
	border-bottom: 1px solid {$ink};
	padding: 0 12px 9px 0;
}

/* Downloads table: the product name is a <tbody> <th>. Put it back to prose. */
#body_content table.email-order-details tbody th {
	font-family: {$sans};
	font-size: 15px;
	font-weight: 600;
	letter-spacing: 0;
	text-transform: none;
	color: {$ink};
}

/* Product names are <h3>. Set family, NEVER text-transform.
   font-size / font-weight are deliberately absent: email-order-items.php:73
   emits <h3 style='font-size: inherit;font-weight: inherit;'>, and an inline
   style attribute beats any stylesheet rule. Declaring them here would be dead
   code. Size comes from the cell the h3 inherits from, below. */
#body_content table.email-order-details h3 {
	font-family: {$sans};
	letter-spacing: 0;
	text-transform: none;
	line-height: 1.35;
	color: {$ink};
	margin: 0;
}

/* Row hairlines belong to item rows only. A blanket td rule also hit nested
   .order-item-data tables and every totals row -- that is where the orphaned
   hairlines came from. */
#body_content table.email-order-details tr.order_item td {
	border-bottom: 1px solid {$edge};
	color: {$ink};
	padding: 14px 12px 14px 0;
	font-size: 15px;
	font-weight: 600;
}
/* Quantity and price are data, not names -- and keeping them out of the
   product name's weight is what lets the total stay the largest thing here. */
#body_content table.email-order-details tr.order_item td.text-align-right {
	font-family: {$mono};
	font-size: 14px;
	font-weight: 400;
}
/* MUST follow the rules above -- equal specificity, source order decides.
   These nested cells carry real content (SKU, meta), so they need the family
   too or they drift back to WooCommerce's Helvetica Neue. */
#body_content table.email-order-details table.order-item-data td {
	border-bottom: 0;
	font-family: {$sans};
	font-size: 13px;
	color: {$s1};
}

/* Totals. Tracking drops to .06em; at .18em the colon in "Total:" is pushed a
   full space off the word. */
#body_content .email-order-details .order-totals th {
	font-family: {$mono};
	font-size: 11px;
	font-weight: 500;
	letter-spacing: 0.06em;
	text-transform: uppercase;
	color: {$s1};
	border-bottom: 0;
	padding: 7px 12px 7px 0;
}
#body_content .email-order-details .order-totals td {
	font-family: {$mono};
	font-size: 13px;
	font-weight: 500;
	letter-spacing: 0;
	color: {$ink};
	border-bottom: 0;
	padding: 7px 0 7px 12px;
}

/* The total is the terminus: the only heavy rule and the largest type. */
#body_content .email-order-details .order-totals-total th,
#body_content .email-order-details .order-totals-total td {
	border-top: 2px solid {$ink};
	font-weight: 700;
	color: {$ink};
	padding-top: 13px;
}
#body_content .email-order-details .order-totals-total th { font-size: 12px; letter-spacing: 0.10em; }
#body_content .email-order-details .order-totals-total td { font-size: 16px; }

/* Payment method renders BELOW the total rule (its class uses an underscore).
   Keep it subordinate so the heavy rule still reads as the end of the money. */
#body_content .email-order-details .order-totals-payment_method th,
#body_content .email-order-details .order-totals-payment_method td {
	border-top: 0;
	font-weight: 400;
	font-size: 11px;
	color: {$s1};
	padding-top: 12px;
}

/* reset-password brackets the username with these. Unlike the <hr> elements
   in email-order-details, which carry hard inline styles, these are reachable
   through WooCommerce's .hr class rule -- so bring them onto the palette. */
.hr { border-bottom-color: {$edge}; opacity: 1; }

/* The tint fill was the only filled surface in the email, on the least
   important content, with a border invisible against it. Stacked label/value
   like everything else instead. */
.address-title {
	display: block;
	font-family: {$mono};
	font-size: 10px;
	font-weight: 500;
	letter-spacing: 0.16em;
	text-transform: uppercase;
	color: {$s1};
	padding-bottom: 9px;
}
.address {
	background: transparent;
	border: 0;
	border-top: 1px solid {$edge};
	font-family: {$sans};
	font-size: 15px;
	font-style: normal;
	line-height: 1.55;
	color: {$ink};
	padding: 12px 0 0;
	margin: 0;
}

/* Inline links in prose keep the rule underline. */
#body_content a, .link {
	color: {$ink};
	text-decoration: none;
	border-bottom: 1px solid {$ink};
}

/* The reset-password action. Verified: <p> > a.link appears only there; the
   other two a.link are inside an <h2> and admin-only. */
#body_content p a.link {
	display: inline-block;
	font-family: {$mono};
	font-size: 11px;
	font-weight: 700;
	letter-spacing: 0.12em;
	text-transform: uppercase;
	color: {$ink};
	text-decoration: none;
	border: 1px solid {$ink};
	padding: 14px 16px;
	line-height: 16px;
}

/* WooCommerce's download link is <a class="button"> whose TEXT IS THE FILE
   NAME -- template-owned, never uppercase it. It wraps, and the prose rule
   above would draw a rule per line fragment; inline-block gives one. */
#body_content a.button {
	display: inline-block;
	font-family: {$sans};
	font-size: 14px;
	font-weight: 600;
	letter-spacing: 0;
	color: {$ink};
	text-decoration: none;
	border: 0;
	border-bottom: 1px solid {$ink};
	border-radius: 0;
	padding: 0 0 3px;
	line-height: 1.45;
}

/* #template_footer nests two <td>s, so a border-top drew twice -- and both sat
   directly under the container's ink bottom border where neither could be
   seen. */
#template_footer td { border-top: 0; }

/* WooCommerce's own #template_footer #credit is (2,0,0) and outranks the
   #template_footer td rule above, so the border has to be cleared here too --
   it was landing exactly on the container's bottom border. */
#template_footer #credit { border-top: 0; padding: 26px 32px 0; }

#template_footer #credit, #template_footer #credit a {
	font-family: {$mono};
	font-size: 10px;
	font-weight: 400;
	letter-spacing: 0.08em;
	line-height: 1.9;
	text-transform: uppercase;
	color: {$s1};
	border-bottom: 0;
}

/* ---- Shipment card ---------------------------------------------------- */
.osa-ship {
	border: 1px solid {$ink};
	background: {$paper};
	margin: 0 0 28px 0;
}

/* Matches .trk-panel__head on /order-tracking/ exactly. Not filled -- the
   masthead is this email's one fill, and two black bars would compete. */
#body_content table.osa-ship td.osa-ship__head {
	font-family: {$mono};
	font-size: 11px;
	font-weight: 600;
	letter-spacing: 0.22em;
	text-transform: uppercase;
	color: {$ink};
	border-bottom: 1px solid {$ink};
	padding: 13px 18px;
}
#body_content table.osa-ship td.osa-ship__count {
	font-family: {$mono};
	font-size: 10px;
	font-weight: 500;
	letter-spacing: 0.16em;
	text-transform: uppercase;
	color: {$s1};
	text-align: right;
	white-space: nowrap;
	border-bottom: 1px solid {$ink};
	padding: 13px 18px;
}

#body_content table.osa-ship td.osa-ship__block {
	padding: 16px 18px 18px;
	border-bottom: 1px solid {$edge};
}
/* The last block's hairline would otherwise stack on the foot's ink rule --
   a 2px doubled line, the exact defect this card exists to avoid. */
#body_content table.osa-ship td.osa-ship__block--last { border-bottom: 0; }

#body_content table.osa-ship td.osa-ship__foot {
	padding: 15px 18px;
	border-top: 1px solid {$ink};
}

/* Stacked children -- this is what .trk-kv does on the tracking page
   (flex-direction: column). Bare classes are safe: no WooCommerce rule
   matches a <span> inside #body_content. */
.osa-ship__k {
	display: block;
	font-family: {$mono};
	font-size: 10px;
	font-weight: 500;
	letter-spacing: 0.16em;
	line-height: 1.6;
	text-transform: uppercase;
	color: {$s1};
	padding: 0 0 7px;
}
.osa-ship__v { display: block; font-family: {$sans}; font-size: 15px; font-weight: 600; line-height: 1.4; color: {$ink}; }
.osa-ship__sub { display: block; font-family: {$sans}; font-size: 14px; font-weight: 400; line-height: 1.4; color: {$s1}; padding-top: 3px; }

/* THE DATUM: the string the customer copies, reads out on the phone, and
   pastes into a carrier site. It was previously the size of a shipping date. */
.osa-ship__num {
	display: block;
	font-family: {$mono};
	font-size: 17px;
	font-weight: 700;
	letter-spacing: 0.02em;
	line-height: 1.3;
	color: {$ink};
	padding: 1px 0 4px;
}

/* Action: a bordered cell ~46px tall. Border and padding on a <td> is
   bulletproof, including the Outlook Word engine. The nested table carries no
   width attribute, which is what makes it shrink to its content. */
#body_content table.osa-ship table.osa-ship__cta { width: auto; margin-top: 14px; }
#body_content table.osa-ship td.osa-ship__cta-cell {
	border: 1px solid {$ink};
	background: {$paper};
	padding: 14px 16px;
}
#body_content table.osa-ship a.osa-ship__cta-a {
	display: block;
	font-family: {$mono};
	font-size: 11px;
	font-weight: 700;
	letter-spacing: 0.12em;
	line-height: 16px;
	text-transform: uppercase;
	color: {$ink};
	text-decoration: none;
	border-bottom: 0;
	white-space: nowrap;
}

/* Secondary action -- deliberately quieter than the track CTA. */
#body_content table.osa-ship a.osa-ship__link {
	font-family: {$mono};
	font-size: 11px;
	font-weight: 500;
	letter-spacing: 0.12em;
	text-transform: uppercase;
	color: {$s1};
	text-decoration: none;
	border-bottom: 1px solid {$s1};
	padding-bottom: 3px;
}
CSS;
	}
}
