<?php
/**
 * Shipping price includes sales tax (CPA ruling 2026-09-26, Texas only).
 *
 * Where WooCommerce taxes a shipping rate at Texas rates, the price the
 * shopper sees (S) is the whole charge: the tax is carved out of it, not added
 * on top. For each tax rate i on the shipping line, with R the sum of the
 * line's percentages:
 *
 *     t_i  = round_half_up( S × r_i / (100 + R), 2 )     ← always from S
 *     cost = S − Σ t_i
 *
 * The order records the truth (shipping_total 41.57, shipping_tax 3.43 for
 * S = 45 at 8.25%), so the POS mirror, ShipStation and tax reports read what
 * they always read. Only what the shopper is shown changes: shipping as S with
 * "(sales tax included)", tax rows without the shipping tax. The admin order
 * screen and REST stay as recorded. Other states' shipping tax (none today;
 * a California store does not tax shipping) is left exactly as WooCommerce computes it.
 *
 * The switch only decides how NEW rates are priced. What an order was charged
 * is kept on its shipping line — META = S, META_NET = the cost the line is
 * meant to carry (S − Σt while Texas-taxed, S while untaxed) — copied from the
 * rate meta at checkout. Every display keys off that, never the option.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-store-api-response.php';

final class ShippingTaxInclusive {

	public const OPTION = 'ffl_core_shipping_includes_tax';

	/** Rate meta → order shipping-line meta: the shopper's shipping price S. */
	public const META = '_osa_ship_gross';

	/** Rate meta → order shipping-line meta: the cost the line was last set to by us. */
	public const META_NET = '_osa_ship_net';

	/** Customer-facing wording (CPA: must name "sales tax"). */
	public const SUFFIX = '(sales tax included)';

	/** The ruling covers Texas tax rates only. */
	public const STATE = 'TX';

	/**
	 * Bump when the pricing logic changes: cached rates priced by the old
	 * logic are then re-rated (see rerate_after_upgrade()).
	 */
	public const PRICING_VERSION = '2';
	private const RERATED        = 'ffl_core_shipping_rerated_version';

	/** Default ON: an absent option means the ruling applies. */
	public static function enabled(): bool {
		return (bool) get_option( self::OPTION, true );
	}

	public function register(): void {
		// Late, after every other rate filter has settled the cost.
		add_filter( 'woocommerce_package_rates', array( self::class, 'pin_package_rates' ), 100 );
		// Store API checkout and admin Recalculate re-derive tax from the cost…
		add_action( 'woocommerce_order_item_shipping_after_calculate_taxes', array( self::class, 'repin_order_item' ), 10, 2 );
		// …or zero it without that hook (VAT-exempt order, no shipping tax class).
		add_action( 'woocommerce_order_after_calculate_totals', array( self::class, 'settle_order' ), 10, 2 );

		// Priority 5: the label / shipping text is rebuilt here, later filters still apply on top.
		add_filter( 'woocommerce_cart_shipping_method_full_label', array( self::class, 'cart_rate_label' ), 5, 2 );
		add_filter( 'woocommerce_order_shipping_to_display', array( self::class, 'order_shipping_to_display' ), 5, 3 );
		add_filter( 'woocommerce_cart_tax_totals', array( self::class, 'cart_tax_totals' ), 10, 2 );
		add_filter( 'woocommerce_cart_totals_taxes_total_html', array( self::class, 'cart_taxes_total_html' ) );
		// Same pair as MapPrice::register(): REST dispatch and block hydration.
		add_filter( 'rest_request_after_callbacks', array( self::class, 'store_cart_response' ), 10, 3 );
		add_filter( 'woocommerce_hydration_request_after_callbacks', array( self::class, 'store_cart_response' ), 10, 3 );
		add_filter( 'woocommerce_get_order_item_totals', array( self::class, 'order_item_totals' ), 10, 3 );

		// Rates are cached in the session per package hash, which includes the
		// shipping transient version: bump it so live carts re-rate.
		add_action( 'update_option_' . self::OPTION, array( self::class, 'rerate' ) );
		add_action( 'add_option_' . self::OPTION, array( self::class, 'rerate' ) );
		add_action( 'admin_init', array( self::class, 'rerate_after_upgrade' ) );
	}

	/* ---------------------------------------------------------------------
	 * Formula
	 * ------------------------------------------------------------------- */

	/**
	 * Pure: split the shipping price S into net cost + per-rate taxes.
	 * Integer math (cents × percent·10⁴), half-up.
	 *
	 * @param array<int|string,float|string> $percents tax rate id => percent (8.25).
	 * @return array{cost:string, taxes:array<int|string,float>}
	 */
	public static function pin( float $gross, array $percents ): array {
		$cents = (int) round( $gross * 100 );
		$units = array_map( static fn( $p ) => (int) round( (float) $p * 10000 ), $percents );
		$den   = 1000000 + array_sum( $units );
		$taxes = array();
		$sum   = 0;
		foreach ( $units as $id => $u ) {
			$t            = intdiv( 2 * $cents * $u + $den, 2 * $den );
			$taxes[ $id ] = $t / 100;
			$sum         += $t;
		}
		return array(
			'cost'  => number_format( ( $cents - $sum ) / 100, 2, '.', '' ),
			'taxes' => $taxes,
		);
	}

	/**
	 * Percentages of the given tax rate ids when every one is a known,
	 * non-compound Texas rate; null otherwise (left to WooCommerce). One batch
	 * query per uncached id set, memoized for the request.
	 *
	 * @param array<int,int|string> $ids
	 * @return array<int|string,float>|null
	 */
	private static function texas_percents( array $ids ): ?array {
		static $rows = array();
		$missing = array_values( array_diff( array_map( 'intval', $ids ), array_keys( $rows ) ) );
		if ( $missing ) {
			if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Internal\Tax\TaxRateDataStore' ) ) {
				$found = wc_get_container()->get( \Automattic\WooCommerce\Internal\Tax\TaxRateDataStore::class )->get_rate_objects_for_ids( $missing );
			} else { // WooCommerce < 11.
				$found = array();
				foreach ( $missing as $id ) {
					$row = \WC_Tax::_get_tax_rate( $id );
					if ( $row ) {
						$found[ $id ] = (object) $row;
					}
				}
			}
			foreach ( $missing as $id ) {
				$rows[ $id ] = $found[ $id ] ?? null;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			$row = $rows[ (int) $id ] ?? null;
			if ( ! $row || ! empty( $row->tax_rate_compound ) || self::STATE !== strtoupper( (string) ( $row->tax_rate_state ?? '' ) ) ) {
				return null;
			}
			$out[ $id ] = (float) $row->tax_rate;
		}
		return $out ?: null;
	}

	/**
	 * A rate (or order shipping line) priced tax-included: meta S, a tax, and
	 * (order lines) a cost carved below S — a line put back to S outside Texas
	 * keeps its meta for a later re-pin but is not tax-included.
	 */
	private static function is_pinned( $obj ): bool {
		if ( $obj instanceof \WC_Shipping_Rate ) {
			$meta = $obj->get_meta_data();
			return isset( $meta[ self::META ] ) && array_sum( (array) $obj->get_taxes() ) > 0;
		}
		if ( $obj instanceof \WC_Order_Item_Shipping ) {
			$gross = (string) $obj->get_meta( self::META );
			return '' !== $gross && array_sum( (array) ( $obj->get_taxes()['total'] ?? array() ) ) > 0
				&& (float) $obj->get_total() < (float) $gross - 0.005;
		}
		return false;
	}

	private static function money( float $v ): string {
		return number_format( $v, 2, '.', '' );
	}

	/* ---------------------------------------------------------------------
	 * Pricing
	 * ------------------------------------------------------------------- */

	/**
	 * `woocommerce_package_rates`: rates WooCommerce taxed at Texas rates
	 * become S-inclusive. Untaxed rates (FL, CA, a tax-exempt cart) and other
	 * states' taxed rates are left as they are.
	 *
	 * @param mixed $rates
	 * @return mixed
	 */
	public static function pin_package_rates( $rates ) {
		if ( ! is_array( $rates ) || ! self::enabled() ) {
			return $rates;
		}
		foreach ( $rates as $rate ) {
			if ( ! $rate instanceof \WC_Shipping_Rate ) {
				continue;
			}
			$taxes = (array) $rate->get_taxes();
			if ( array_sum( $taxes ) <= 0 || isset( $rate->get_meta_data()[ self::META ] ) ) {
				continue;
			}
			$percents = self::texas_percents( array_keys( $taxes ) );
			if ( null === $percents ) {
				continue;
			}
			$gross = (float) $rate->get_cost();
			$pin   = self::pin( $gross, $percents );
			$rate->set_cost( $pin['cost'] );
			$rate->set_taxes( $pin['taxes'] );
			$rate->add_meta_data( self::META, self::money( $gross ) );
			$rate->add_meta_data( self::META_NET, $pin['cost'] );
		}
		return $rates;
	}

	/**
	 * Staff changed the line's cost since we last set it: their cost wins, the
	 * line becomes an ordinary tax-exclusive one.
	 */
	private static function drop_if_edited( \WC_Order_Item_Shipping $item ): bool {
		$net = (string) $item->get_meta( self::META_NET );
		if ( '' !== $net && abs( (float) $item->get_total() - (float) $net ) <= 0.005 ) {
			return false;
		}
		$item->delete_meta_data( self::META );
		$item->delete_meta_data( self::META_NET );
		return true;
	}

	/**
	 * The line is no longer taxed at Texas rates: the shopper's price is S
	 * itself. The meta stays, so a later Texas re-tax re-pins from S.
	 */
	private static function restore_gross( \WC_Order_Item_Shipping $item ): void {
		$gross = self::money( (float) $item->get_meta( self::META ) );
		$item->set_total( $gross );
		$item->update_meta_data( self::META_NET, $gross );
	}

	/**
	 * After WooCommerce recomputes a shipping line's tax from its cost (Store
	 * API checkout's calculate_totals, admin Recalculate):
	 *   - staff edited the cost → pin dropped, their cost and WC's tax stand;
	 *   - Texas rates → re-pinned from S at the CURRENT rates (from the net,
	 *     16.99 would come back 1.30 / 15.70; a different Texas rate moves the
	 *     net, S stays);
	 *   - otherwise (moved out of Texas, untaxed) → cost back to S, taxed the
	 *     ordinary way at whatever rates apply there.
	 * Order totals are re-summed in settle_order().
	 *
	 * @param mixed                $item
	 * @param array<string,string> $calculate_tax_for Tax location + class.
	 */
	public static function repin_order_item( $item, $calculate_tax_for = array() ): void {
		if ( ! $item instanceof \WC_Order_Item_Shipping || '' === (string) $item->get_meta( self::META ) || self::drop_if_edited( $item ) ) {
			return;
		}
		$gross    = (float) $item->get_meta( self::META );
		$taxes    = (array) ( $item->get_taxes()['total'] ?? array() );
		$percents = array_sum( $taxes ) > 0 ? self::texas_percents( array_keys( $taxes ) ) : null;
		if ( null !== $percents ) {
			$pin = self::pin( $gross, $percents );
			$item->set_total( $pin['cost'] );
			$item->set_taxes( array( 'total' => $pin['taxes'] ) );
			$item->update_meta_data( self::META_NET, $pin['cost'] );
			return;
		}
		self::restore_gross( $item );
		if ( array_sum( $taxes ) > 0 ) {
			$item->set_taxes( array( 'total' => \WC_Tax::calc_tax( $gross, \WC_Tax::find_shipping_rates( $calculate_tax_for ), false ) ) );
		}
	}

	/**
	 * `woocommerce_order_after_calculate_totals`, which every recalculation
	 * ends in:
	 *   - lines whose tax WooCommerce zeroed WITHOUT the item hook (VAT-exempt
	 *     order, shipping tax class "none") go back to S;
	 *   - calculate_totals() summed shipping BEFORE taxes, so anything changed
	 *     above leaves shipping_total / total stale: re-sum.
	 *
	 * @param mixed $and_taxes
	 * @param mixed $order
	 */
	public static function settle_order( $and_taxes, $order = null ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$ours = false;
		$sum  = 0.0;
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$gross = (string) $item->get_meta( self::META );
			if ( '' !== $gross && array_sum( (array) ( $item->get_taxes()['total'] ?? array() ) ) <= 0
				&& abs( (float) $item->get_total() - (float) $gross ) > 0.005 && ! self::drop_if_edited( $item ) ) {
				self::restore_gross( $item );
			}
			$ours = $ours || '' !== (string) $item->get_meta( self::META );
			$sum += round( (float) $item->get_total(), 2 );
		}
		$diff = round( $sum - (float) $order->get_shipping_total(), 2 );
		if ( $ours && 0.0 !== $diff ) {
			$order->set_shipping_total( $sum );
			$order->set_total( round( (float) $order->get_total() + $diff, 2 ) );
		}
	}

	/* ---------------------------------------------------------------------
	 * Display — orders (thank-you page, My Account, emails, PDF invoices,
	 * Track an Order): all through split_for_display()
	 * ------------------------------------------------------------------- */

	/**
	 * How an order's shipping and tax are shown, ready to render (rounded).
	 * Pinned lines at S; any other line — including a taxed one staff added
	 * or edited — at its recorded net, never claimed as tax-included, its tax
	 * left in the tax rows. Null when nothing is pinned or the display is not
	 * tax-exclusive (display untouched).
	 *
	 * @return array{gross:float, other:float, taxes:array<int|string,float>, moved:float, tax:float}|null
	 *         gross: Σ S of pinned lines; other: Σ net of the rest; taxes: the
	 *         shipping tax inside S per tax rate id; moved: Σ taxes; tax: the
	 *         order's total tax less moved.
	 */
	public static function split_for_display( \WC_Order $order, string $tax_display = '' ): ?array {
		$tax_display = $tax_display ? $tax_display : (string) get_option( 'woocommerce_tax_display_cart' );
		if ( 'excl' !== $tax_display ) {
			return null;
		}
		$gross = 0.0;
		$other = 0.0;
		$taxes = array();
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			if ( ! self::is_pinned( $item ) ) {
				$other += (float) $item->get_total();
				continue;
			}
			$line   = (array) $item->get_taxes()['total'];
			$gross += (float) $item->get_total() + array_sum( $line );
			foreach ( $line as $id => $amount ) {
				$taxes[ $id ] = ( $taxes[ $id ] ?? 0.0 ) + (float) $amount;
			}
		}
		if ( ! $taxes ) {
			return null;
		}
		$moved = round( array_sum( $taxes ), 2 );
		return array(
			'gross' => round( $gross, 2 ),
			'other' => round( $other, 2 ),
			'taxes' => $taxes,
			'moved' => $moved,
			'tax'   => max( 0.0, round( (float) $order->get_total_tax() - $moved, 2 ) ),
		);
	}

	/**
	 * "$45.00 (sales tax included)", plus " + $10.00" for lines that are not
	 * tax-included.
	 *
	 * @param array{gross:float, other:float} $split split_for_display().
	 * @param array<string,string>            $args  wc_price() args.
	 */
	public static function shipping_html( array $split, array $args = array() ): string {
		$html = wc_price( $split['gross'], $args ) . ' <small class="tax_label">' . esc_html( self::SUFFIX ) . '</small>';
		return $split['other'] > 0 ? $html . ' + ' . wc_price( $split['other'], $args ) : $html;
	}

	/**
	 * `woocommerce_order_shipping_to_display` (the "Shipping" row of
	 * get_order_item_totals()): shipping_html() + WooCommerce's own "via …".
	 *
	 * @param mixed $shipping
	 * @param mixed $order
	 * @param mixed $tax_display
	 * @return mixed
	 */
	public static function order_shipping_to_display( $shipping, $order = null, $tax_display = '' ) {
		$split = $order instanceof \WC_Order ? self::split_for_display( $order, (string) $tax_display ) : null;
		if ( null === $split ) {
			return $shipping;
		}
		/* translators: %s: shipping method (WooCommerce's own string). */
		$via = sprintf( __( 'via %s', 'woocommerce' ), $order->get_shipping_method() ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WooCommerce's own string, reused so it reads the same as theirs.
		return self::shipping_html( $split, array( 'currency' => $order->get_currency() ) )
			. apply_filters( 'woocommerce_order_shipping_to_display_shipped_via', '&nbsp;<small class="shipped_via">' . $via . '</small>', $order );
	}

	/**
	 * `woocommerce_get_order_item_totals`: tax rows without the shipping tax
	 * inside S (the shipping row comes from order_shipping_to_display()); the
	 * rows add up to the Total row.
	 *
	 * @param mixed $rows
	 * @param mixed $order
	 * @param mixed $tax_display
	 * @return mixed
	 */
	public static function order_item_totals( $rows, $order = null, $tax_display = '' ) {
		$split = is_array( $rows ) && $order instanceof \WC_Order ? self::split_for_display( $order, (string) $tax_display ) : null;
		if ( null === $split ) {
			return $rows;
		}
		$args = array( 'currency' => $order->get_currency() );
		if ( 'itemized' === get_option( 'woocommerce_tax_total_display' ) ) {
			foreach ( $order->get_tax_totals() as $code => $tax ) {
				$key = sanitize_title( $code );
				if ( ! isset( $rows[ $key ], $split['taxes'][ $tax->rate_id ] ) ) {
					continue;
				}
				$amount = round( (float) $tax->amount - $split['taxes'][ $tax->rate_id ], 2 );
				if ( $amount <= 0 ) {
					unset( $rows[ $key ] );
				} else {
					$rows[ $key ]['value'] = wc_price( $amount, $args );
				}
			}
		} elseif ( isset( $rows['tax'] ) ) {
			$rows['tax']['value'] = wc_price( $split['tax'], $args );
		}
		return $rows;
	}

	/* ---------------------------------------------------------------------
	 * Display — cart (classic) and Store API (Blocks checkout)
	 * ------------------------------------------------------------------- */

	/** The live cart when it shows prices tax-exclusive; null otherwise. */
	private static function live_cart(): ?\WC_Cart {
		$cart = function_exists( 'WC' ) && WC() ? WC()->cart : null;
		return $cart instanceof \WC_Cart && ! $cart->display_prices_including_tax() ? $cart : null;
	}

	/**
	 * Tax inside the cart's CHOSEN pinned rates, per tax rate id.
	 *
	 * @return array<int|string,float>
	 */
	public static function cart_shipping_taxes( $cart ): array {
		$out = array();
		if ( ! $cart instanceof \WC_Cart || $cart->display_prices_including_tax() ) {
			return $out;
		}
		foreach ( (array) $cart->get_shipping_methods() as $rate ) {
			if ( self::is_pinned( $rate ) ) {
				foreach ( (array) $rate->get_taxes() as $id => $amount ) {
					$out[ $id ] = ( $out[ $id ] ?? 0.0 ) + (float) $amount;
				}
			}
		}
		return $out;
	}

	/**
	 * Every pinned rate offered to the live cart, by package id.
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function cart_pinned_rates(): array {
		$out = array();
		if ( ! self::live_cart() || ! method_exists( WC(), 'shipping' ) ) {
			return $out;
		}
		foreach ( (array) WC()->shipping()->get_packages() as $key => $package ) {
			foreach ( (array) ( $package['rates'] ?? array() ) as $rate_id => $rate ) {
				if ( self::is_pinned( $rate ) ) {
					$out[ (string) ( $package['package_id'] ?? $key ) ][ (string) $rate_id ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * Classic cart: "Standard Insured (sales tax included): $45.00" — the same
	 * wording as the Blocks rate name. Built from the rate at priority 5, so
	 * anything later filters add is still added.
	 *
	 * @param mixed $label
	 * @param mixed $method
	 * @return mixed
	 */
	public static function cart_rate_label( $label, $method = null ) {
		if ( ! self::is_pinned( $method ) || ! self::live_cart() ) {
			return $label;
		}
		return $method->get_label() . ' ' . self::SUFFIX . ': ' . wc_price( (float) $method->get_cost() + (float) $method->get_shipping_tax() );
	}

	/**
	 * Tax rows (classic cart, and the Store API's tax_lines, which read the
	 * same method): without the tax already inside the shipping price.
	 *
	 * @param mixed $tax_totals
	 * @param mixed $cart
	 * @return mixed
	 */
	public static function cart_tax_totals( $tax_totals, $cart = null ) {
		$ship = self::cart_shipping_taxes( $cart );
		if ( ! is_array( $tax_totals ) || ! $ship ) {
			return $tax_totals;
		}
		foreach ( $tax_totals as $code => $tax ) {
			$id = $tax->tax_rate_id ?? null;
			if ( null === $id || ! isset( $ship[ $id ] ) ) {
				continue;
			}
			$amount = round( (float) $tax->amount - $ship[ $id ], 2 );
			if ( $amount <= 0 ) {
				unset( $tax_totals[ $code ] );
				continue;
			}
			$row                   = clone $tax;
			$row->amount           = $amount;
			$row->formatted_amount = wc_price( $amount );
			$tax_totals[ $code ]   = $row;
		}
		return $tax_totals;
	}

	/**
	 * Classic cart, single "Tax" row (tax_total_display = single).
	 *
	 * @param mixed $html
	 * @return mixed
	 */
	public static function cart_taxes_total_html( $html ) {
		$cart = self::live_cart();
		$ship = $cart ? self::cart_shipping_taxes( $cart ) : array();
		return $ship ? wc_price( max( 0.0, round( (float) $cart->get_taxes_total( true, false ) - array_sum( $ship ), 2 ) ) ) : $html;
	}

	/**
	 * Store API cart responses (Blocks checkout): pinned rates priced at S with
	 * the suffix; the selected ones' tax moved from tax into shipping.
	 * total_price is untouched; tax_lines come already reduced from
	 * cart_tax_totals().
	 *
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request WP_REST_Request.
	 * @return mixed
	 */
	public static function store_cart_response( $response, $handler = null, $request = null ) {
		return StoreApiResponse::filter(
			$response,
			$request,
			'#^/wc/store(?:/v\d+)?/cart(?:[/?]|$)#',
			static function ( array $data ): array {
				if ( ! isset( $data['shipping_rates'], $data['totals'] ) ) {
					return $data;
				}
				$pinned = self::cart_pinned_rates();
				return $pinned ? self::rewrite_store_cart( $data, $pinned ) : $data;
			}
		);
	}

	/**
	 * Pure half of store_cart_response(). Money is in minor units (strings).
	 *
	 * @param array<string,mixed>              $data   Cart response.
	 * @param array<string,array<string,bool>> $pinned package id => (rate id => true).
	 * @return array<string,mixed>
	 */
	public static function rewrite_store_cart( array $data, array $pinned ): array {
		$moved = 0;
		foreach ( (array) $data['shipping_rates'] as $p => $package ) {
			$pid = (string) ( $package['package_id'] ?? $p );
			foreach ( (array) ( $package['shipping_rates'] ?? array() ) as $r => $rate ) {
				if ( empty( $pinned[ $pid ][ (string) ( $rate['rate_id'] ?? '' ) ] ) ) {
					continue;
				}
				$tax           = (int) $rate['taxes'];
				$rate['price'] = (string) ( (int) $rate['price'] + $tax );
				$rate['taxes'] = '0';
				$rate['name']  = $rate['name'] . ' ' . self::SUFFIX;
				if ( ! empty( $rate['selected'] ) ) {
					$moved += $tax;
				}
				$data['shipping_rates'][ $p ]['shipping_rates'][ $r ] = $rate;
			}
		}
		$was_object = is_object( $data['totals'] );
		$totals     = (array) $data['totals'];
		if ( $moved && isset( $totals['total_shipping'], $totals['total_shipping_tax'] ) ) {
			$totals['total_shipping']     = (string) ( (int) $totals['total_shipping'] + $moved );
			$totals['total_shipping_tax'] = (string) ( (int) $totals['total_shipping_tax'] - $moved );
			$totals['total_tax']          = (string) ( (int) $totals['total_tax'] - $moved );
			$data['totals']               = $was_object ? (object) $totals : $totals;
		}
		return $data;
	}

	/* ---------------------------------------------------------------------
	 * Cache
	 * ------------------------------------------------------------------- */

	public static function rerate(): void {
		if ( class_exists( '\WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::get_transient_version( 'shipping', true );
		}
	}

	/**
	 * Deploys are file copies (no activation hook). Checked on admin_init —
	 * any wp-admin or admin-ajax request — not on storefront requests: the
	 * first admin visit after a deploy re-rates once per PRICING_VERSION.
	 */
	public static function rerate_after_upgrade(): void {
		if ( get_option( self::RERATED ) !== self::PRICING_VERSION ) {
			self::rerate();
			update_option( self::RERATED, self::PRICING_VERSION );
		}
	}
}
