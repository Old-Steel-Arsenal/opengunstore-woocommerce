<?php
/**
 * Ship-restriction guard: pure decision layer for `_osa_restricted_states`.
 *
 * The POS pushes a per-product CSV of two-letter state codes the item may not
 * ship to (distributor feed → `Item.restricted_states` → this meta). Per the
 * RSR Direct Connect contract (spec §17) the key is emitted on EVERY listing
 * push and an **empty string means "no restrictions"** — that is the only way a
 * previously pushed restriction can be cleared, so "" must always pass.
 *
 * Which address a line is judged against depends on where it physically goes:
 *
 *   FFL-bound line (firearm, or anything the CartClassifier routes to the
 *   dealer) → the selected transfer FFL's PREMISE state.
 *   Everything else (accessories) → the customer's SHIP address state.
 *
 * Three outcomes, fail-safe by design:
 *
 *   PASS  — no restriction, or the destination is not on the list.
 *   BLOCK — the destination is definitively on the list: reject at checkout.
 *   HOLD  — the destination or the restriction itself could not be determined:
 *           the order is created but parked for a human (never silently let
 *           through). A definitive BLOCK anywhere outranks a HOLD.
 *
 * This class is pure (no WordPress state beyond the read-only WooCommerce
 * states table) so the whole decision surface is unit-tested directly.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class RestrictedStates {

	/** Product meta written by the POS listing push (spec §17). */
	public const META_KEY = '_osa_restricted_states';

	/** Order meta carrying the hold reason when a check could not be completed. */
	public const HOLD_META = '_ffl_restricted_states_hold';

	public const PASS  = 'pass';
	public const BLOCK = 'block';
	public const HOLD  = 'hold';

	public const REASON_DESTINATION = 'unknown_destination';
	public const REASON_RESTRICTION = 'unknown_restriction';

	/**
	 * Separators for the CSV. Deliberately NOT whitespace: multi-word state
	 * names ("New York") have to survive as one token so they can be resolved.
	 */
	private const SPLIT_PATTERN = '/[,;|\r\n]+/';

	/**
	 * Split the meta value into normalized-looking, de-duplicated tokens.
	 *
	 * Tokens are upper-cased and trimmed but NOT resolved against the states
	 * table here — the POS deliberately carries unrecognized codes rather than
	 * dropping them, so resolution (and the hold that an unresolvable token
	 * earns) happens in evaluate().
	 *
	 * @param mixed $raw Meta value as stored (expected: string).
	 * @return array<int,string>
	 */
	public static function parse_list( $raw ): array {
		if ( ! is_string( $raw ) ) {
			return array();
		}
		$out    = array();
		$tokens = preg_split( self::SPLIT_PATTERN, $raw );
		foreach ( is_array( $tokens ) ? $tokens : array() as $token ) {
			$code = strtoupper( trim( (string) $token ) );
			if ( '' !== $code && ! in_array( $code, $out, true ) ) {
				$out[] = $code;
			}
		}
		return $out;
	}

	/**
	 * Resolve a state input to its two-letter code, or '' when undeterminable.
	 *
	 * Accepts a code ("ca") or a full name ("California") — WooCommerce stores
	 * the code for countries it has a states table for, but orders created via
	 * import/API/other plugins can carry the spelled-out name.
	 *
	 * '' is the caller's signal to fail safe, never to skip the check.
	 */
	public static function normalize_state( string $raw, string $country = 'US' ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		$upper  = strtoupper( $raw );
		$states = self::states_table( $country );

		// No table available (WooCommerce not booted, or a country without a
		// states list): accept the contract shape — a bare two-letter code — and
		// nothing else.
		if ( array() === $states ) {
			return ( 2 === strlen( $upper ) && ctype_alpha( $upper ) ) ? $upper : '';
		}
		if ( isset( $states[ $upper ] ) ) {
			return $upper;
		}
		foreach ( $states as $code => $name ) {
			if ( 0 === strcasecmp( trim( (string) $name ), $raw ) ) {
				return strtoupper( (string) $code );
			}
		}
		return '';
	}

	/**
	 * Judge every cart/order line against its own destination.
	 *
	 * @param array<int,array{name?:string,restricted?:mixed,ffl_bound?:bool}> $lines
	 *        One entry per line item. `restricted` is the raw meta value
	 *        (absent / '' = unrestricted); `ffl_bound` marks lines that ship to
	 *        the dealer instead of the customer.
	 * @param string $ship_state    Customer ship-to state (code or full name).
	 * @param string $premise_state Selected transfer FFL's premise state.
	 * @param string $ship_country  Customer ship-to country; '' is read as the
	 *                              store's US default.
	 *
	 * @return array{outcome:string,blocked:array<int,array{name:string,state:string,ffl_bound:bool}>,held:array<int,array{name:string,reason:string,states:array<int,string>}>}
	 */
	public static function evaluate( array $lines, string $ship_state, string $premise_state, string $ship_country = 'US' ): array {
		// A restriction list is a US-state vocabulary. A non-US destination
		// cannot be judged against it (and "CA" is ambiguous between California
		// and Canada), so it is undeterminable rather than "not on the list".
		$is_us   = ( '' === trim( $ship_country ) || 0 === strcasecmp( trim( $ship_country ), 'US' ) );
		$ship    = $is_us ? self::normalize_state( $ship_state, 'US' ) : '';
		$premise = self::normalize_state( $premise_state, 'US' ); // FFLs are US-only.

		$blocked = array();
		$held    = array();

		foreach ( $lines as $line ) {
			$codes = self::parse_list( $line['restricted'] ?? '' );
			if ( array() === $codes ) {
				continue; // No restriction (absent meta, or the canonical "" — §17).
			}

			$name      = (string) ( $line['name'] ?? '' );
			$ffl_bound = ! empty( $line['ffl_bound'] );
			$dest      = $ffl_bound ? $premise : $ship;

			if ( '' === $dest ) {
				$held[] = array(
					'name'   => $name,
					'reason' => self::REASON_DESTINATION,
					'states' => $codes,
				);
				continue;
			}

			$hit        = false;
			$unresolved = false;
			foreach ( $codes as $code ) {
				$normalized = self::normalize_state( $code, 'US' );
				if ( '' === $normalized ) {
					$unresolved = true; // Typo in the feed — cannot be ruled out.
					continue;
				}
				if ( $normalized === $dest ) {
					$hit = true;
					break;
				}
			}

			if ( $hit ) {
				$blocked[] = array(
					'name'      => $name,
					'state'     => $dest,
					'ffl_bound' => $ffl_bound,
				);
				continue;
			}
			if ( $unresolved ) {
				$held[] = array(
					'name'   => $name,
					'reason' => self::REASON_RESTRICTION,
					'states' => $codes,
				);
			}
		}

		if ( array() !== $blocked ) {
			$outcome = self::BLOCK; // Definitive rejection outranks "unsure".
		} elseif ( array() !== $held ) {
			$outcome = self::HOLD;
		} else {
			$outcome = self::PASS;
		}

		return array(
			'outcome' => $outcome,
			'blocked' => $blocked,
			'held'    => $held,
		);
	}

	/**
	 * Shopper-facing reason a checkout was rejected.
	 *
	 * Returns plain text. Both current callers hand it to a layer that escapes:
	 * classic checkout to the WooCommerce notice template (`wp_kses_post`), the
	 * Store API to JSON encoding. **If you output this in a custom template,
	 * escape it yourself (`esc_html`)** — it is not pre-escaped.
	 *
	 * @param array{blocked?:array<int,array<string,mixed>>} $result evaluate() output.
	 * @param bool $is_cr Whether the firearms here go to the customer's OWN Type
	 *                    03 licence rather than to a dealer. Changes the wording
	 *                    only. It matters because the dealer advice is, for a
	 *                    collector, the one action they cannot take: there is no
	 *                    dealer to swap, and nobody can change the premises
	 *                    address printed on their own licence. Every branch has
	 *                    to leave the shopper something they can actually do.
	 */
	public static function block_message( array $result, bool $is_cr = false ): string {
		$blocked = $result['blocked'] ?? array();
		if ( array() === $blocked ) {
			return '';
		}
		$parts    = array();
		$any_ffl  = false;
		foreach ( $blocked as $row ) {
			$name  = (string) ( $row['name'] ?? '' );
			$state = (string) ( $row['state'] ?? '' );
			if ( ! empty( $row['ffl_bound'] ) ) {
				$any_ffl = true;
				if ( $is_cr ) {
					/* translators: 1: product name, 2: two-letter state code */
					$parts[] = sprintf( __( '“%1$s” cannot be shipped to a Curio & Relic collector in %2$s.', 'opengunstore' ), $name, $state );
				} else {
					/* translators: 1: product name, 2: two-letter state code */
					$parts[] = sprintf( __( '“%1$s” cannot be transferred to a dealer in %2$s.', 'opengunstore' ), $name, $state );
				}
			} else {
				/* translators: 1: product name, 2: two-letter state code */
				$parts[] = sprintf( __( '“%1$s” cannot be shipped to %2$s.', 'opengunstore' ), $name, $state );
			}
		}

		// Only offer the dealer swap when it could actually unblock something: an
		// accessory ships to the customer either way, and a collector has no
		// dealer at all. Both of those get advice they can act on instead.
		if ( ! $any_ffl ) {
			$advice = __( 'Please remove it from your cart to continue.', 'opengunstore' );
		} elseif ( $is_cr ) {
			$advice = __( 'Please remove it from your cart to continue, or contact us if you believe this is a mistake.', 'opengunstore' );
		} else {
			$advice = __( 'Please remove it from your cart, or choose a different transfer dealer, to continue.', 'opengunstore' );
		}

		return implode( ' ', $parts ) . ' ' . $advice;
	}

	/**
	 * Staff-facing order note explaining why an order was parked for review.
	 *
	 * @param array{held?:array<int,array<string,mixed>>} $result evaluate() output.
	 */
	public static function hold_note( array $result ): string {
		$held = $result['held'] ?? array();
		if ( array() === $held ) {
			return '';
		}
		$parts = array();
		foreach ( $held as $row ) {
			$states = $row['states'] ?? array();
			$parts[] = sprintf(
				/* translators: 1: product name, 2: restricted state codes, 3: reason */
				__( '“%1$s” (restricted: %2$s) — %3$s', 'opengunstore' ),
				(string) ( $row['name'] ?? '' ),
				implode( ', ', is_array( $states ) ? $states : array() ),
				self::reason_label( (string) ( $row['reason'] ?? '' ) )
			);
		}
		return __( 'Ship-restriction check could not be completed — order held for manual review.', 'opengunstore' )
			. ' ' . implode( ' ', $parts );
	}

	private static function reason_label( string $reason ): string {
		if ( self::REASON_RESTRICTION === $reason ) {
			return __( 'the restriction list contains an unrecognized state code', 'opengunstore' );
		}
		return __( 'the destination state could not be determined', 'opengunstore' );
	}

	/**
	 * WooCommerce's states table for a country, or [] when unavailable.
	 *
	 * Public so other features that need the same canonical list (e.g. the
	 * sell-form state picker) read it here instead of shipping a second copy.
	 *
	 * @return array<string,string> state code => state name.
	 */
	public static function states_table( string $country ): array {
		if ( ! function_exists( 'WC' ) ) {
			return array();
		}
		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->countries ) || ! is_object( $wc->countries ) || ! method_exists( $wc->countries, 'get_states' ) ) {
			return array();
		}
		$states = $wc->countries->get_states( strtoupper( trim( $country ) ) );
		return is_array( $states ) ? $states : array();
	}
}
