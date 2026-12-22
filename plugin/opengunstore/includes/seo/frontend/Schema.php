<?php
declare( strict_types=1 );
namespace FflCore\SEO\Frontend;

defined( 'ABSPATH' ) || exit;

final class Schema {

	/** Fragment the business entity is identified by, under the site's own home URL. */
	public const ORG_ID_FRAGMENT = '/#gunstore';

	/** Has the business node already gone out on this request? */
	private static bool $org_emitted = false;

	/** Test seam: a new request has not emitted it yet. */
	public static function reset_org_emitted(): void {
		self::$org_emitted = false;
	}

	/** Two-letter day key → schema.org day name, in calendar order. */
	private const DAYS = array(
		'mo' => 'Monday',
		'tu' => 'Tuesday',
		'we' => 'Wednesday',
		'th' => 'Thursday',
		'fr' => 'Friday',
		'sa' => 'Saturday',
		'su' => 'Sunday',
	);

	public static function register(): void {
		add_action( 'wp_head', array( self::class, 'org' ), 5 );
		add_action( 'wp_head', array( self::class, 'article' ), 5 );
		add_filter( 'woocommerce_structured_data_product', array( self::class, 'product' ), 10, 2 );
		// WooCommerce adds @context AFTER the per-type filters run, so the
		// product filter above never sees it (class-wc-structured-data.php:103).
		add_filter( 'woocommerce_structured_data_context', array( self::class, 'normalize_context' ), 10, 1 );
		add_filter( 'woocommerce_structured_data_online_store', array( self::class, 'online_store' ), 10, 1 );
	}

	/**
	 * The SportingGoodsStore (LocalBusiness) node — on every page — plus the front page's
	 * (Type note: schema.org has no gun-shop type; the earlier `GunStore` literal was
	 * not in the vocabulary, so consumers dropped the node. SportingGoodsStore is the
	 * nearest valid Store subtype and inherits every LocalBusiness property.)
	 * WebPage node.
	 *
	 * THE ENTITY, SINGULAR. The `@id` below (`{home}/#gunstore`) is the site's
	 * one canonical identifier for the business — the 2026-08-26 schema audit
	 * found this node and the hand-written one on /plano-gun-store/ describing
	 * the same store with divergent name/address/phone and nothing tying them
	 * together. Every other page that needs the business references this `@id`;
	 * none of them repeats the node.
	 *
	 * WHY IT IS ON EVERY PAGE and not just the front one: Google parses
	 * structured data per URL and does no cross-URL graph merging. While this
	 * node was front-page only, the product page's `Offer.seller` and the
	 * Article node's `author`/`publisher` were `{"@id"}` references to a node
	 * that did not exist on the page they were written on. The alternative —
	 * each page restating the business — is four copies that drift, which is the
	 * defect this whole round exists to fix. Cost is ~1.5KB uncompressed per
	 * page; Yoast's equivalent is the same order.
	 *
	 * Address and store country still come from WooCommerce (one store address,
	 * one place to edit it). Everything a shopper would call rather than ship to
	 * — contact e-mail, hours, phone, service area, description — comes from the
	 * SEO profile settings, because WooCommerce's own fields are transactional:
	 * `woocommerce_email_from_address` is the FROM header on receipts, and using
	 * it here published a no-reply address as the way to contact a
	 * gun store. An unset profile e-mail now emits no e-mail at all.
	 */
	public static function org(): void {
		// One definition of the entity per request. Two blocks declaring the
		// same @id on one page reintroduces exactly the ambiguity the @id
		// exists to remove.
		if ( self::$org_emitted ) {
			return;
		}
		self::$org_emitted = true;

		$country_raw = (string) get_option( 'woocommerce_default_country' ); // e.g. "US:TX"
		$parts       = array_pad( explode( ':', $country_raw ), 2, '' );

		$data = array(
			'@context' => 'https://schema.org',
			'@type'    => 'SportingGoodsStore',
			'@id'      => self::org_id(),
			'name'     => get_bloginfo( 'name' ),
			'url'      => home_url( '/' ),
		);

		// Local-SEO enrichment from the store profile settings. `name` is
		// merged in place, so a configured profile.name replaces the site title
		// without moving.
		$data = array_merge(
			$data,
			self::org_profile_fields( self::profile(), (string) get_bloginfo( 'name' ), (string) get_bloginfo( 'description' ) )
		);

		$logo = (int) get_theme_mod( 'custom_logo' );
		if ( $logo ) {
			$logo_url = wp_get_attachment_image_url( $logo, 'full' );
			if ( $logo_url ) {
				$data['logo']  = $logo_url;
				$data['image'] = $logo_url;
			}
		}

		// Prefer the configured share image (Social settings → Default OG image)
		// as the business image: it carries the full brand lockup, and together
		// with WebPage.primaryImageOfPage below it is the strongest hint we can
		// give Google's thumbnail picker for the front page (which otherwise
		// grabs the newest product photo from the grid).
		$share_id  = (int) ( \FflCore\SEO\Store::settings()['social']['og_image_id'] ?? 0 );
		$share_img = $share_id > 0 ? wp_get_attachment_image_src( $share_id, 'full' ) : false;
		if ( $share_img ) {
			$data['image'] = $share_img[0];
		}

		$street = trim( (string) get_option( 'woocommerce_store_address' ) . ' ' . (string) get_option( 'woocommerce_store_address_2' ) );
		if ( $street ) {
			$data['address'] = array_filter( array(
				'@type'           => 'PostalAddress',
				'streetAddress'   => $street,
				'addressLocality' => get_option( 'woocommerce_store_city' ),
				'addressRegion'   => $parts[1],
				'postalCode'      => get_option( 'woocommerce_store_postcode' ),
				'addressCountry'  => $parts[0],
			) );
		}

		$data['priceRange'] = '$$';

		echo "\n" . '<script type="application/ld+json">'
			. wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP )
			. '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		// WebPage node whose sole job is primaryImageOfPage — tells Google which
		// image represents the front page (instead of the newest product photo).
		//
		// FRONT PAGE ONLY, and this guard is load-bearing: both its @id and its
		// url name the home page, so emitting it elsewhere would tell Google
		// that every URL on the site is the home page. It is the reason the
		// front-page check moved down here instead of being deleted when the
		// GunStore node above went site-wide.
		if ( is_front_page() && $share_img ) {
			$webpage = array(
				'@context'           => 'https://schema.org',
				'@type'              => 'WebPage',
				'@id'                => home_url( '/' ) . '#webpage',
				'url'                => home_url( '/' ),
				'name'               => get_bloginfo( 'name' ),
				'primaryImageOfPage' => array(
					'@type'  => 'ImageObject',
					'url'    => $share_img[0],
					'width'  => $share_img[1],
					'height' => $share_img[2],
				),
			);
			echo '<script type="application/ld+json">'
				. wp_json_encode( $webpage, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP )
				. '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}

	/**
	 * The store profile, with its name, phone and contact email read through
	 * StoreIdentity like everywhere else in the plugin.
	 *
	 * @return array<string,mixed>
	 */
	private static function profile(): array {
		$profile = (array) ( \FflCore\SEO\Store::settings()['profile'] ?? array() );
		return array_merge(
			$profile,
			array(
				'name'  => \FflCore\StoreIdentity::name(),
				'phone' => \FflCore\StoreIdentity::phone(),
				'email' => \FflCore\StoreIdentity::email(),
			)
		);
	}

	/**
	 * The one canonical identifier for the business entity.
	 *
	 * Every other page that mentions the store references THIS — the
	 * hand-written node on /plano-gun-store/, and any future Service/AboutPage
	 * node — instead of restating name/address/phone and drifting from it.
	 *
	 * Derived from home_url() rather than hard-coded: every store, and every local
	 * copy of one, needs its own entity id.
	 */
	public static function org_id(): string {
		return home_url( self::ORG_ID_FRAGMENT );
	}

	/**
	 * The GunStore fields that come from the SEO profile settings. PURE.
	 *
	 * Every field is omitted when unset — an absent property says "not stated",
	 * a guessed one says something false about a licensed dealer.
	 *
	 * @param array<string,mixed> $profile   Store::settings()['profile'].
	 * @param string              $site_name Site title, the name fallback.
	 * @param string              $tagline   Site tagline, the description fallback.
	 * @return array<string,mixed>
	 */
	public static function org_profile_fields( array $profile, string $site_name, string $tagline ): array {
		$out = array();

		// A site title is often an initialism glued to the brand with a
		// separator. That is a page title, not a business name,
		// and renaming the site to fix the schema would be the tail wagging the
		// dog. The profile field carries the real one.
		$name = trim( (string) ( $profile['name'] ?? '' ) );
		if ( '' === $name ) {
			$name = trim( $site_name );
		}
		if ( '' !== $name ) {
			$out['name'] = $name;
		}

		$legal_name = trim( (string) ( $profile['legal_name'] ?? '' ) );
		if ( '' !== $legal_name ) {
			$out['legalName'] = $legal_name;
		}

		$alternate_name = trim( (string) ( $profile['alternate_name'] ?? '' ) );
		if ( '' !== $alternate_name ) {
			$out['alternateName'] = $alternate_name;
		}

		$description = trim( (string) ( $profile['description'] ?? '' ) );
		if ( '' === $description ) {
			$description = trim( $tagline );
		}
		if ( '' !== $description ) {
			$out['description'] = $description;
		}

		// Fail closed, same as hours and telephone below. The settings layer
		// deliberately STORES an invalid address rather than blanking it, so the
		// admin can see their own typo (MINOR-3) — which means an unusable value
		// reaches here routinely and must be filtered at the point of publishing.
		$email = trim( (string) ( $profile['email'] ?? '' ) );
		if ( self::is_publishable_email( $email ) ) {
			$out['email'] = $email;
		}

		$phone = self::e164( (string) ( $profile['phone'] ?? '' ) );
		if ( '' !== $phone ) {
			$out['telephone'] = $phone;
		}

		$areas = self::csv_list( (string) ( $profile['area_served'] ?? '' ) );
		if ( array() !== $areas ) {
			$out['areaServed'] = array_map(
				static fn ( string $area ): array => array( '@type' => 'City', 'name' => $area ),
				$areas
			);
		}

		$sameas = self::lines_list( $profile['sameas'] ?? '' );
		if ( array() !== $sameas ) {
			$out['sameAs'] = $sameas;
		}

		// Both hour forms ship TOGETHER, or neither does. Emitting the raw string
		// while dropping the specification was the worst of both worlds: strict
		// about the field a validator checks, lax about the field a consumer
		// reads, so `"openingHours": "Tu-Sa 25:99 to whenever"` went out over a
		// deliberately withheld specification. If we cannot state the hours in a
		// form we trust, we do not state them.
		$hours = trim( (string) ( $profile['hours'] ?? '' ) );
		if ( '' !== $hours ) {
			$spec = self::opening_hours_spec( $hours );
			if ( array() !== $spec ) {
				$out['openingHours']              = $hours;
				$out['openingHoursSpecification'] = $spec;
			}
		}

		$lat = trim( (string) ( $profile['geo_lat'] ?? '' ) );
		$lng = trim( (string) ( $profile['geo_lng'] ?? '' ) );
		if ( '' !== $lat && '' !== $lng ) {
			$out['geo'] = array(
				'@type'     => 'GeoCoordinates',
				'latitude'  => $lat,
				'longitude' => $lng,
			);
		}

		return $out;
	}

	/**
	 * Is this address fit to publish as the store's public contact?
	 *
	 * THE ONE PREDICATE. Both callers use it: this class decides whether to emit
	 * `email`, and Audit::profile_issues() decides whether to warn the admin
	 * that it was withheld. They were separate checks once, and they drifted —
	 * the admin was shown "stored but not published" about an address that was,
	 * in fact, being published on every page.
	 *
	 * Requires the value to survive sanitize_email() UNCHANGED, not merely to
	 * produce something valid: if sanitising would alter it, the string we hold
	 * is not the address we would be publishing.
	 */
	public static function is_publishable_email( string $email ): bool {
		if ( '' === $email ) {
			return false;
		}
		return sanitize_email( $email ) === $email && false !== is_email( $email );
	}

	/**
	 * Parse the `profile.hours` string into OpeningHoursSpecification nodes. PURE.
	 *
	 * Accepts the schema.org shorthand the field already holds, one schedule per
	 * line: `Tu-Sa 10:30-18:30`, `Mo,We,Fr 09:00-17:00`, `Sat-Sun 10:00-18:00`.
	 * Day tokens may be two-letter, three-letter or full names.
	 *
	 * ALL-OR-NOTHING BY DESIGN: if any line fails to parse, the whole schedule is
	 * dropped and the caller emits only the raw `openingHours` string. A partial
	 * specification is not a smaller truth — a consumer reads the days that did
	 * parse as the complete opening hours and the rest as closed, which is how a
	 * customer drives to a shop on a day it said it was shut.
	 *
	 * @return list<array<string,mixed>> Empty when nothing parses.
	 */
	public static function opening_hours_spec( string $hours ): array {
		$out = array();

		foreach ( preg_split( '/[\r\n]+/', trim( $hours ) ) ?: array() as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}

			// The day separator accepts the same three dashes as the time
			// separator. It used to accept only the ASCII one, so a schedule
			// typed on a Mac — where smart punctuation turns "Tu-Sa" into
			// "Tu–Sa" — silently threw the whole schedule away.
			if ( ! preg_match( '/^([A-Za-z][A-Za-z,\-–—\s]*?)\s+(\d{1,2}:\d{2})\s*[-–—]\s*(\d{1,2}:\d{2})$/u', $line, $m ) ) {
				return array();
			}

			$days   = self::day_list( $m[1] );
			$opens  = self::clock( $m[2] );
			$closes = self::clock( $m[3] );

			if ( array() === $days || '' === $opens || '' === $closes ) {
				return array();
			}

			$out[] = array(
				'@type'     => 'OpeningHoursSpecification',
				'dayOfWeek' => $days,
				'opens'     => $opens,
				'closes'    => $closes,
			);
		}

		return $out;
	}

	/** Strict E.164, or '' when the number cannot be resolved. See MapSettings::e164(). */
	public static function e164( string $phone ): string {
		return \FflCore\Catalog\MapSettings::e164( $phone );
	}

	// ── Private parsing helpers ───────────────────────────────────────────────

	/**
	 * Expand a day expression (`Tu-Sa`, `Mo,We,Fr`, `Thursday`) into schema.org
	 * day names, in calendar order of the expression. PURE.
	 *
	 * @return list<string> Empty when any token is not a day.
	 */
	private static function day_list( string $expr ): array {
		$names = array_values( self::DAYS );
		$out   = array();

		foreach ( explode( ',', $expr ) as $token ) {
			$token = trim( $token );
			if ( '' === $token ) {
				return array();
			}

			$bounds = preg_split( '/\s*[-–—]\s*/u', $token );
			if ( ! is_array( $bounds ) || count( $bounds ) > 2 ) {
				return array();
			}

			$from = self::day_index( $bounds[0] );
			$to   = isset( $bounds[1] ) ? self::day_index( $bounds[1] ) : $from;
			if ( null === $from || null === $to ) {
				return array();
			}

			// Walk forward, wrapping past Sunday so `Sa-Su` and `Su-Mo` both work.
			for ( $i = 0; $i < 7; $i++ ) {
				$day = $names[ ( $from + $i ) % 7 ];
				if ( ! in_array( $day, $out, true ) ) {
					$out[] = $day;
				}
				if ( ( $from + $i ) % 7 === $to ) {
					break;
				}
			}
		}

		return $out;
	}

	/** Index into self::DAYS for a day token, or null when it is not a day. PURE. */
	private static function day_index( string $token ): ?int {
		$key  = substr( strtolower( trim( $token ) ), 0, 2 );
		$keys = array_keys( self::DAYS );
		$pos  = array_search( $key, $keys, true );

		return false === $pos ? null : (int) $pos;
	}

	/** Zero-pad and validate an `H:MM` clock time, or '' when out of range. PURE. */
	private static function clock( string $time ): string {
		[ $h, $m ] = array_pad( explode( ':', $time ), 2, '' );
		$h         = (int) $h;
		$m         = (int) $m;

		if ( $h < 0 || $h > 24 || $m < 0 || $m > 59 || ( 24 === $h && 0 !== $m ) ) {
			return '';
		}

		return sprintf( '%02d:%02d', $h, $m );
	}

	/**
	 * Strip markup and decode HTML entities. PURE.
	 *
	 * JSON-LD is not HTML: an entity that a browser renders as one character is
	 * read literally by a structured-data consumer. get_the_title() runs the
	 * `the_title` filter, and wptexturize inside it turns a straight apostrophe
	 * into `&#8217;` — which shipped verbatim in the Article headline until this
	 * was added.
	 *
	 * The decode flags match engine/Audit.php:35, which documents the same trap
	 * on the measurement side.
	 */
	private static function plain_text( string $text ): string {
		return trim( html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Split a comma-separated setting into a trimmed, de-duplicated list. PURE.
	 *
	 * @return list<string>
	 */
	private static function csv_list( string $csv ): array {
		$out = array();
		foreach ( explode( ',', $csv ) as $part ) {
			$part = trim( $part );
			if ( '' !== $part && ! in_array( $part, $out, true ) ) {
				$out[] = $part;
			}
		}
		return $out;
	}

	/**
	 * Normalise a one-per-line setting to a list. Accepts the array the settings
	 * sanitiser stores today and the newline string it stored historically. PURE.
	 *
	 * @param mixed $value
	 * @return list<string>
	 */
	private static function lines_list( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\r\n]+/', $value ) ?: array();
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$out = array();
		foreach ( $value as $line ) {
			if ( ! is_string( $line ) ) {
				continue;
			}
			$line = trim( $line );
			if ( '' !== $line && ! in_array( $line, $out, true ) ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * Enrich WooCommerce's product JSON-LD with brand + itemCondition.
	 *
	 * brand: the "Manufacturer" attribute (pa_manufacturer), else the
	 * product_brand taxonomy. itemCondition: graded items (a pa_condition term is
	 * assigned) map to that grade's schema.org condition; an ungraded gun gets NO
	 * itemCondition (a gun with no grade is not claimed as new); other ungraded
	 * items (parts, accessories) default to NewCondition. "Gun" = flagged firearm
	 * OR a per-serial product (`_osa_serial`) — pre-1899 antiques are pushed with
	 * `_firearm_product=no` but still carry the serial.
	 *
	 * Ported verbatim from ffl_seo_product_schema() in seo.php.
	 *
	 * @param array<string,mixed>     $markup
	 * @param \WC_Product             $product
	 * @return array<string,mixed>
	 */
	public static function product( $markup, $product ) {
		if ( ! ( $product instanceof \WC_Product ) ) {
			return $markup;
		}

		if ( empty( $markup['brand'] ) ) {
			$brand = $product->get_attribute( 'pa_manufacturer' );
			if ( ! $brand ) {
				$terms = get_the_terms( $product->get_id(), 'product_brand' );
				if ( $terms && ! is_wp_error( $terms ) ) {
					$brand = $terms[0]->name;
				}
			}
			if ( $brand ) {
				// get_attribute() returns a comma-separated list; first value wins.
				$brand            = trim( explode( ',', $brand )[0] );
				$markup['brand']  = array(
					'@type' => 'Brand',
					'name'  => wp_strip_all_tags( $brand ),
				);
			}
		}

		$cond_terms = get_the_terms( $product->get_id(), 'pa_condition' );
		$condition  = self::resolve_item_condition(
			( $cond_terms && ! is_wp_error( $cond_terms ) ) ? (string) $cond_terms[0]->name : null,
			\FflCore\ProductMeta::is_gun( $product )
		);

		if ( null !== $condition && ! empty( $markup['offers'] ) && is_array( $markup['offers'] ) ) {
			foreach ( $markup['offers'] as &$offer ) {
				if ( is_array( $offer ) && empty( $offer['itemCondition'] ) ) {
					$offer['itemCondition'] = $condition;
				}
			}
			unset( $offer );
		}

		// The seller on this page IS the business: a reference to the canonical
		// node — which org() emits on this page too — that also names it. The
		// name below comes from the same call org() uses, so there is no second
		// source for it to drift from.
		$markup = self::apply_seller_identity(
			$markup,
			self::seller_reference(
				self::profile(),
				(string) get_bloginfo( 'name' ),
				self::org_id(),
				home_url( '/' )
			)
		);

		// SOLD archive (spec §4.3): a per-serial gun that sold is left published
		// with zero stock, so WooCommerce would say OutOfStock — which implies
		// restockable. For a one-off collectible that is false, and it invites
		// Google to keep surfacing the page as buyable.
		$sold_at = (string) get_post_meta( $product->get_id(), '_osa_sold_at', true );

		if ( self::is_sold_archived( $sold_at, (bool) $product->is_in_stock() ) ) {
			$markup = self::apply_sold_availability( $markup );
		}

		// Pre-order (POS meta _osa_preorder): sellable stock, but the unit has not
		// arrived. WooCommerce says InStock; PreOrder is the honest value. Never
		// over a sold archive, and never when out of stock (that stays OutOfStock).
		if ( class_exists( '\FflCore\FulfillmentProfile' ) ) {
			$profile = \FflCore\FulfillmentProfile::for_product( $product );
			if ( $profile['preorder'] && $profile['in_stock'] ) {
				$markup = self::apply_availability( $markup, 'https://schema.org/PreOrder' );
			}
		}

		return $markup;
	}

	/**
	 * The seller node for a product page: a reference to the canonical business
	 * that also names it. PURE.
	 *
	 * BOTH HALVES EARN THEIR PLACE, and they fix different things:
	 *
	 * - `@id` kills the drift. WooCommerce writes an inline Organization here
	 *   with its own copy of the store name, and that copy is how a THIRD
	 *   spelling of the store's name entered the graph (audit §D). The id
	 *   resolves because org() now emits the node it names on this same page;
	 *   while that node was front-page only, this was a dangling reference and
	 *   the page simply lost its seller.
	 * - `name` keeps the node self-describing, so a consumer reading this block
	 *   alone still knows who is selling without having to resolve anything.
	 *
	 * The name comes from org_profile_fields() — the SAME call org() makes.
	 * There is deliberately no second place that reads a store name, which is
	 * what makes a fourth spelling structurally impossible rather than merely
	 * unlikely.
	 *
	 * @param array<string,mixed> $profile   Store::settings()['profile'].
	 * @param string              $site_name Site title, the name fallback.
	 * @return array<string,string>
	 */
	public static function seller_reference( array $profile, string $site_name, string $org_id, string $url ): array {
		$reference = array(
			'@type' => 'SportingGoodsStore',
			'@id'   => $org_id,
		);

		$name = (string) ( self::org_profile_fields( $profile, $site_name, '' )['name'] ?? '' );
		if ( '' !== $name ) {
			$reference['name'] = $name;
		}
		if ( '' !== $url ) {
			$reference['url'] = $url;
		}

		return $reference;
	}

	/**
	 * `woocommerce_structured_data_online_store` (WooCommerce 11.3+): the store
	 * node WooCommerce writes to carry the return-policy link names the store
	 * after the site title — another spelling of the business, with no @id tying
	 * it to the canonical node. Restate it as the canonical business.
	 *
	 * @param mixed $markup
	 * @return mixed
	 */
	public static function online_store( $markup ) {
		if ( ! is_array( $markup ) ) {
			return $markup;
		}
		return self::apply_store_identity(
			$markup,
			self::seller_reference( self::profile(), (string) get_bloginfo( 'name' ), self::org_id(), home_url( '/' ) )
		);
	}

	/**
	 * WooCommerce's store node with its own identity (id, name, url) swapped
	 * for the canonical reference; everything else, such as
	 * hasMerchantReturnPolicy, kept. PURE.
	 *
	 * Its own @type stays alongside the canonical one: WooCommerce prints only
	 * the types it asked for on the page ('onlinestore'), matched against the
	 * node's @type, so a node retyped away from OnlineStore is never output.
	 *
	 * @param array<string,mixed>  $markup
	 * @param array<string,string> $reference From seller_reference().
	 * @return array<string,mixed>
	 */
	public static function apply_store_identity( array $markup, array $reference ): array {
		if ( empty( $reference['@id'] ) ) {
			return $markup;
		}
		$reference['@type'] = array_values( array_unique( array_merge( (array) ( $markup['@type'] ?? array() ), (array) ( $reference['@type'] ?? array() ) ) ) );
		unset( $markup['@type'], $markup['@id'], $markup['name'], $markup['url'] );
		return $reference + $markup;
	}

	/**
	 * Replace every offer's inline seller with the canonical reference. PURE.
	 *
	 * REPLACED, not annotated: merging @id into WooCommerce's own node would
	 * have kept the very copy of the name that drifted.
	 *
	 * A reference is only ever written where WooCommerce already put a seller —
	 * this never invents one for an offer that had none.
	 *
	 * @param array<string,mixed>  $markup
	 * @param array<string,string> $reference From seller_reference().
	 * @return array<string,mixed>
	 */
	public static function apply_seller_identity( array $markup, array $reference ): array {
		if ( empty( $reference['@id'] ) || empty( $markup['offers'] ) || ! is_array( $markup['offers'] ) ) {
			return $markup;
		}

		// A single associative offer — has string keys, so it is not a list.
		if ( ! array_is_list( $markup['offers'] ) ) {
			if ( isset( $markup['offers']['seller'] ) ) {
				$markup['offers']['seller'] = $reference;
			}
			return $markup;
		}

		foreach ( $markup['offers'] as &$offer ) {
			if ( is_array( $offer ) && isset( $offer['seller'] ) ) {
				$offer['seller'] = $reference;
			}
		}
		unset( $offer );

		return $markup;
	}

	/**
	 * Untrailingslash WooCommerce's JSON-LD @context so it matches the form the
	 * rest of the site emits. PURE.
	 *
	 * WooCommerce emits `https://schema.org/`; every other block here emits it
	 * without the slash. Both resolve identically per the JSON-LD spec, so this
	 * is consistency rather than a fix — the value is that a reviewer diffing
	 * two blocks sees only real differences.
	 *
	 * It EDITS the incoming value rather than returning a constant. This is a
	 * filter, and it runs for every WooCommerce structured-data type (Product,
	 * BreadcrumbList, Order confirmation e-mails), not just the product page —
	 * returning a constant would silently discard whatever a callback at an
	 * earlier priority had produced, for all of them.
	 *
	 * @param mixed $context
	 * @return array<string,mixed>
	 */
	public static function normalize_context( $context ): array {
		if ( ! is_array( $context ) ) {
			return array();
		}
		if ( isset( $context['@context'] ) && is_string( $context['@context'] ) ) {
			$context['@context'] = untrailingslashit( $context['@context'] );
		}
		return $context;
	}

	/**
	 * Article JSON-LD for a blog post (G16).
	 *
	 * The GEO audit found the journal posts carrying no Article schema and no
	 * machine-readable update date — the two signals an AI search engine leans
	 * on hardest when deciding whether a page is worth citing.
	 *
	 * Runs on the same wp_head hook as org(), AFTER it — and both emit on a post
	 * page. That is deliberate: `author` and `publisher` below are `{"@id"}`
	 * references, and they only mean anything because the node they name is on
	 * the same page.
	 */
	public static function article(): void {
		if ( ! is_singular( 'post' ) ) {
			return;
		}

		$id = (int) get_queried_object_id();
		if ( $id <= 0 ) {
			return;
		}

		// is_singular('post') is true for a private post an administrator is
		// viewing, and for a password-protected one before the password is
		// given. Neither is public; neither gets structured data saying it is.
		$post = get_post( $id );
		if ( ! self::article_applies(
			(string) get_post_status( $id ),
			$post instanceof \WP_Post ? (string) $post->post_password : ''
		) ) {
			return;
		}

		$image = '';
		if ( has_post_thumbnail( $id ) ) {
			$src = wp_get_attachment_image_url( get_post_thumbnail_id( $id ), 'full' );
			if ( $src ) {
				$image = (string) $src;
			}
		}

		$node = self::article_node(
			array(
				'headline'  => (string) get_the_title( $id ),
				'url'       => (string) get_permalink( $id ),
				// 'c' is ISO 8601; GMT so the offset is explicit rather than
				// inherited from whatever the server clock is set to.
				'published' => (string) get_post_time( 'c', true, $id ),
				'modified'  => (string) get_post_modified_time( 'c', true, $id ),
				'image'     => $image,
			),
			self::org_id()
		);

		if ( array() === $node ) {
			return;
		}

		echo "\n" . '<script type="application/ld+json">'
			. wp_json_encode( $node, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP )
			. '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Does this post get an Article node? PURE.
	 *
	 * Only a published, unprotected post is publicly readable, and structured
	 * data describes what the public can read.
	 */
	public static function article_applies( string $post_status, string $post_password ): bool {
		return 'publish' === $post_status && '' === trim( $post_password );
	}

	/**
	 * Build the Article node. PURE.
	 *
	 * `author` and `publisher` are both references to the one GunStore entity,
	 * never fresh nodes — same rule as the product seller. The shop is the
	 * byline; there are no per-author profiles to point at.
	 *
	 * @param array<string,mixed> $post     headline / url / published / modified / image.
	 * @param string              $org_id   Canonical business @id.
	 * @return array<string,mixed> Empty when there is nothing worth emitting.
	 */
	public static function article_node( array $post, string $org_id ): array {
		$headline = self::plain_text( (string) ( $post['headline'] ?? '' ) );
		$url      = trim( (string) ( $post['url'] ?? '' ) );

		if ( '' === $headline || '' === $url || '' === $org_id ) {
			return array();
		}

		$node = array(
			'@context'         => 'https://schema.org',
			'@type'            => 'Article',
			// Page-scoped, so a future FAQ or breadcrumb node on the same page
			// can reference this one instead of restating it.
			'@id'              => $url . '#article',
			'headline'         => $headline,
			'mainEntityOfPage' => $url,
			'author'           => array( '@id' => $org_id ),
			'publisher'        => array( '@id' => $org_id ),
		);

		$published = trim( (string) ( $post['published'] ?? '' ) );
		$modified  = trim( (string) ( $post['modified'] ?? '' ) );
		$pub_ts    = '' !== $published ? strtotime( $published ) : false;
		$mod_ts    = '' !== $modified ? strtotime( $modified ) : false;

		if ( '' !== $published ) {
			$node['datePublished'] = $published;
		}

		// A dateModified BEFORE datePublished is a clock artefact — a scheduled
		// post whose row predates its publish date, or a timezone slip. Emitting
		// it claims the article was edited before it existed.
		if ( false !== $mod_ts && ( false === $pub_ts || $mod_ts >= $pub_ts ) ) {
			$node['dateModified'] = $modified;
		}

		$image = trim( (string) ( $post['image'] ?? '' ) );
		if ( '' !== $image ) {
			$node['image'] = $image;
		}

		return $node;
	}

	/** A SOLD archive, not merely out of stock. See ProductMeta::is_sold_archived(). */
	public static function is_sold_archived( string $sold_at, bool $is_in_stock ): bool {
		return \FflCore\ProductMeta::is_sold_archived( $sold_at, $is_in_stock );
	}

	/**
	 * Flip every offer's availability to SoldOut, leaving the rest of the offer
	 * intact. PURE.
	 *
	 * Price is deliberately preserved: a SOLD page keeps showing what the gun
	 * went for, and dropping the offer would forfeit the rich result outright.
	 *
	 * Handles both shapes: WooCommerce's list of offers, and the single
	 * associative offer other plugins produce.
	 *
	 * @param array<string,mixed> $markup
	 * @return array<string,mixed>
	 */
	public static function apply_sold_availability( array $markup ): array {
		return self::apply_availability( $markup, 'https://schema.org/SoldOut' );
	}

	/**
	 * Set every offer's availability to the given schema.org URI. PURE.
	 *
	 * @param array<string,mixed> $markup
	 * @param string              $availability Full schema.org URI.
	 * @return array<string,mixed>
	 */
	public static function apply_availability( array $markup, string $availability ): array {
		if ( empty( $markup['offers'] ) || ! is_array( $markup['offers'] ) ) {
			return $markup;
		}

		// A single associative offer — has string keys, so it is not a list.
		if ( ! array_is_list( $markup['offers'] ) ) {
			$markup['offers']['availability'] = $availability;
			return $markup;
		}

		foreach ( $markup['offers'] as &$offer ) {
			if ( is_array( $offer ) ) {
				$offer['availability'] = $availability;
			}
		}
		unset( $offer );

		return $markup;
	}

	/**
	 * itemCondition for a product, or null to omit the property. PURE.
	 *
	 * Graded (has a pa_condition term) → mapped URI. Ungraded firearm → null:
	 * the shop shows no condition for an ungraded gun, and claiming NewCondition
	 * for one would be false. Ungraded non-firearm (parts, accessories) keeps the
	 * NewCondition default.
	 *
	 * @param string|null $term_name pa_condition term label, null when none assigned.
	 * @param bool        $is_firearm Whether the product is a gun (firearm flag or per-serial).
	 * @return string|null schema.org URI, or null to omit.
	 */
	public static function resolve_item_condition( ?string $term_name, bool $is_firearm ): ?string {
		if ( null !== $term_name && '' !== trim( $term_name ) ) {
			return self::item_condition_uri( $term_name );
		}
		return $is_firearm ? null : 'https://schema.org/NewCondition';
	}

	/**
	 * Map a pa_condition term label to a schema.org itemCondition URI. PURE.
	 *
	 * A graded item is not automatically "used": the term VALUE decides. "New"
	 * (and equivalents) → NewCondition; refurbished/damaged map to their own
	 * URIs; every other grade (Excellent, Very Good, Good, Like New, …) → Used.
	 *
	 * @param string $name Condition term label, e.g. 'New', 'Excellent', 'Refurbished'.
	 * @return string schema.org itemCondition URI.
	 */
	public static function item_condition_uri( string $name ): string {
		$n = strtolower( trim( $name ) );

		if ( in_array( $n, array( 'new', 'brand new', 'new in box', 'factory new' ), true ) ) {
			return 'https://schema.org/NewCondition';
		}
		if ( str_contains( $n, 'refurb' ) ) {
			return 'https://schema.org/RefurbishedCondition';
		}
		if ( str_contains( $n, 'damag' ) ) {
			return 'https://schema.org/DamagedCondition';
		}

		return 'https://schema.org/UsedCondition';
	}
}
