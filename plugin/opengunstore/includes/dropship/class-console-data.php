<?php
/**
 * Dropship console — pure decision layer.
 *
 * Everything the metabox works out before it renders: how to read the POS's
 * tri-state answers, which candidate rows an operator may pick, the price
 * ladder and its deltas, the line status pill, and the DO action matrix.
 *
 * No WordPress, no HTTP, no output. The renderer and the AJAX proxy both call
 * in here, so "what the screen claims" has exactly one implementation and it is
 * unit-tested directly.
 *
 * Contract sources: design-spec-p5-console.md §5.3/§5.4/§5.5/§5.9,
 * spec.md §25 (tri-state) and §26 (design rulings).
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Dropship;

defined( 'ABSPATH' ) || exit;

final class ConsoleData {

	public const YES     = 'yes';
	public const NO      = 'no';
	public const UNKNOWN = 'unknown';

	/** A quote older than this is shown as stale (design §5.1). */
	public const STALE_AFTER = 600;

	/** Distributor Order statuses, verbatim from the POS `order_state.py`. */
	public const DO_DRAFT             = 'Draft';
	public const DO_QUEUED            = 'Queued';
	public const DO_PLACED            = 'Placed';
	public const DO_ACKNOWLEDGED      = 'Acknowledged';
	public const DO_HOLD              = 'Hold';
	public const DO_PARTIALLY_SHIPPED = 'Partially Shipped';
	public const DO_COMPLETE          = 'Complete';
	public const DO_CANCELLED         = 'Cancelled';
	public const DO_ERROR             = 'Error';

	// ------------------------------------------------------------- tri-state

	/**
	 * Read a field without collapsing "unknown" into "no".
	 *
	 * `fulfillable` and `restricted_state` are true/false/**null** (spec §25).
	 * `if ( ! $x )` treats null as "nothing wrong" — which is precisely the
	 * fail-open shape the checkout guard exists to prevent. Every read of those
	 * fields goes through here.
	 *
	 * @param mixed $value
	 * @return string self::YES | self::NO | self::UNKNOWN
	 */
	public static function tri_state( $value ): string {
		if ( null === $value || '' === $value || 'null' === $value ) {
			return self::UNKNOWN;
		}
		if ( is_string( $value ) ) {
			$normalized = strtolower( trim( $value ) );
			if ( in_array( $normalized, array( 'true', '1', 'yes' ), true ) ) {
				return self::YES;
			}
			if ( in_array( $normalized, array( 'false', '0', 'no' ), true ) ) {
				return self::NO;
			}
			return self::UNKNOWN;
		}
		return $value ? self::YES : self::NO;
	}

	/**
	 * A field's raw value, or null when absent — so a missing key reaches
	 * tri_state() as "unknown" instead of quietly becoming false.
	 *
	 * @param array<string,mixed> $data
	 * @return mixed
	 */
	public static function field( array $data, string $key ) {
		return array_key_exists( $key, $data ) ? $data[ $key ] : null;
	}

	// ------------------------------------------------------------------ rows

	/**
	 * Build the sourcing ladder for one line: every distributor candidate, plus
	 * the local-stock row when the shelf holds any.
	 *
	 * @param array<string,mixed> $line       One entry from the endpoint's `lines`.
	 * @param string              $dest_state Resolved destination state, for copy.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function build_rows( array $line, string $dest_state = '' ): array {
		$qty        = max( 1, (int) ( $line['qty'] ?? 1 ) );
		$restricted = self::tri_state( self::field( $line, 'restricted_state' ) );

		$rows = array();
		foreach ( (array) ( $line['candidates'] ?? array() ) as $candidate ) {
			$rows[] = self::candidate_row( (array) $candidate, $qty, $restricted, $dest_state );
		}
		$local = (array) ( $line['local'] ?? array() );
		if ( (int) ( $local['qty'] ?? 0 ) > 0 ) {
			$rows[] = self::store_row( $local, $qty );
		}

		// §12.4: the endpoint's rank_candidates already sinks anything unbuyable,
		// and the operator picks the top row — so the top row must stay the one
		// the endpoint put there. The UI renders that order verbatim; a client
		// re-sort would quietly disagree with the backend about "best".
		return $rows;
	}

	/**
	 * @param array<string,mixed> $candidate
	 * @return array<string,mixed>
	 */
	private static function candidate_row( array $candidate, int $qty, string $restricted, string $dest_state ): array {
		$not_carried = ! empty( $candidate['not_carried'] );
		$blocked     = ! empty( $candidate['blocked'] );
		$available   = (int) ( $candidate['qty_available'] ?? 0 );
		$unit        = self::nullable_float( self::field( $candidate, 'unit_landed' ) );

		$chips   = array();
		$reasons = array();

		if ( $not_carried ) {
			$chips[]   = self::chip( 'not_carried', __( 'Not carried', 'opengunstore' ), 'info' );
			$reasons[] = (string) ( $candidate['reason'] ?: __( 'This distributor does not carry the item.', 'opengunstore' ) );
		}
		if ( $blocked ) {
			$chips[]   = self::chip( 'distributor_block', __( 'Distributor block', 'opengunstore' ), 'nodrop' );
			$reasons[] = (string) ( $candidate['reason'] ?: __( 'The distributor blocks drop-shipping this item.', 'opengunstore' ) );
		}
		if ( ! $not_carried && $available <= 0 ) {
			$chips[]   = self::chip( 'out_of_stock', __( 'Out of stock', 'opengunstore' ), 'info' );
			$reasons[] = __( 'The distributor reports no units available.', 'opengunstore' );
		}
		if ( self::is_to_store( (string) ( $candidate['mode'] ?? '' ) ) ) {
			$chips[] = self::chip( 'to_store', __( 'To store (brand policy)', 'opengunstore' ), 'storeonly' );
			/* translators: %s: distributor code */
			$reasons[] = __( 'Brand policy is To Store: the distributor ships to us, we ship to the buyer.', 'opengunstore' );
		}
		if ( ! empty( $candidate['stale'] ) ) {
			// The fifth-state (amber, dashed) chip — a stale quantity is unknown,
			// not merely informational (§12.2). No sentence: the status bar
			// already says when availability was last read, and repeating it on
			// every row (design defect #2) just breaks the column geometry.
			$chips[] = self::chip( 'stale', __( 'Stale feed', 'opengunstore' ), 'unknown' );
		}
		if ( self::YES === $restricted ) {
			$chips[]   = self::chip(
				'restricted_state',
				$dest_state !== ''
					/* translators: %s: two-letter state code */
					? sprintf( __( 'No ship to %s', 'opengunstore' ), strtoupper( $dest_state ) )
					: __( 'No ship (state restriction)', 'opengunstore' ),
				'restricted'
			);
			$reasons[] = $dest_state !== ''
				/* translators: %s: two-letter state code */
				? sprintf( __( 'This item cannot ship to %s — state restriction.', 'opengunstore' ), strtoupper( $dest_state ) )
				: __( 'This item cannot ship to the order destination — state restriction.', 'opengunstore' );
		} elseif ( self::UNKNOWN === $restricted ) {
			// design-spec §12.2 REVERSES the earlier reading: an unconfirmed
			// restriction is now treated as not-orderable, never fail-open.
			//
			// The earlier note here argued the opposite (the POS re-checks at
			// placement, and a blank premise state is ordinary in Pending Route).
			// That reasoning is superseded — and note the endpoint already keeps
			// the ordinary case out of `unknown`: an item with NO restriction list
			// returns false even with a blank destination, so reaching `null` means
			// there IS a list we could not evaluate. Blocking that is not alarm
			// fatigue; it is the one case worth stopping for.
			$chips[]   = self::chip( 'restriction_unknown', __( 'Restriction unknown', 'opengunstore' ), 'unknown' );
			$reasons[] = __( "Couldn't confirm state restrictions for this destination.", 'opengunstore' );
		}

		// §26 G5 mapping plus stock, and §12.2's fail-safe: only an explicitly
		// CLEARED restriction (false) makes a row orderable. `null` blocks.
		$selectable = ! $not_carried && ! $blocked && $available > 0 && self::NO === $restricted;

		return array(
			'kind'             => 'distributor',
			'distributor'      => (string) ( $candidate['distributor'] ?? '' ),
			'distributor_name' => (string) ( $candidate['distributor_name'] ?? ( $candidate['distributor'] ?? '' ) ),
			'sku'              => (string) ( $candidate['sku'] ?? '' ),
			'upc'              => (string) ( $candidate['upc'] ?? '' ),
			'mode'             => (string) ( $candidate['mode'] ?? '' ),
			'qty_available'    => $available,
			'unit_landed'      => $unit,
			'landed'           => null === $unit ? null : round( $unit * $qty, 2 ),
			'shipping_known'   => ! empty( $candidate['shipping_known'] ),
			'freight_label'    => empty( $candidate['shipping_known'] ) ? '—' : self::money( self::nullable_float( self::field( $candidate, 'shipping' ) ) ),
			'selectable'       => $selectable,
			'chips'            => $chips,
			'reason_text'      => implode( ' ', array_filter( $reasons ) ),
			'stale'            => ! empty( $candidate['stale'] ),
		);
	}

	/**
	 * The shelf row. Only built when the shelf holds stock, never ordered
	 * against; when the POS says the shelf can fill the line (`store_fill`), it
	 * carries a "Ship from store" action instead (owner ruling 2026-09-24).
	 *
	 * @param array<string,mixed> $local
	 * @return array<string,mixed>
	 */
	private static function store_row( array $local, int $qty ): array {
		$on_hand   = (int) ( $local['qty'] ?? 0 );
		$reserved  = (int) ( $local['reserved'] ?? 0 );
		$free      = max( 0, $on_hand - $reserved );
		$unit      = self::nullable_float( self::field( $local, 'unit_cost' ) );
		$chips     = array();
		$reasons   = array();

		if ( $free <= 0 ) {
			$chips[]   = self::chip( 'reserved', __( 'Reserved', 'opengunstore' ), 'info' );
			$reasons[] = ! empty( $local['reserved_for'] )
				/* translators: 1: units on hand, 2: order reference */
				? sprintf( __( '%1$d on hand, held for order %2$s. Not free stock.', 'opengunstore' ), $on_hand, (string) $local['reserved_for'] )
				/* translators: %d: units on hand */
				: sprintf( __( '%d on hand, all reserved. Not free stock.', 'opengunstore' ), $on_hand );
		} else {
			$reasons[] = empty( $local['selectable'] )
				? __( 'In stock here. Fulfil from the shelf instead of ordering.', 'opengunstore' )
				: __( 'In stock here. Ship this line from the shelf instead of ordering it.', 'opengunstore' );
		}

		return array(
			'kind'             => 'store',
			'distributor'      => '',
			'distributor_name' => __( 'Store stock', 'opengunstore' ),
			'sku'              => '',
			'upc'              => '',
			'mode'             => '',
			'qty_available'    => $free,
			'qty_label'        => $on_hand > 0 && $free <= 0
				? __( '0 free', 'opengunstore' )
				: (string) $free,
			'unit_landed'      => $unit,
			'landed'           => null === $unit ? null : round( $unit * $qty, 2 ),
			'shipping_known'   => false,
			'freight_label'    => '—',
			'selectable'       => false,
			// The POS says the shelf can fill this line instead (use_store).
			'store_fill'       => ! empty( $local['selectable'] ),
			'chips'            => $chips,
			'reason_text'      => implode( ' ', $reasons ),
			'stale'            => false,
		);
	}

	// ------------------------------------------------------- line state pill

	/**
	 * The line's fulfilment pill (design §5.5 five-state table).
	 *
	 * Derived from the Distributor Orders covering the item, because the POS has
	 * no per-line fulfilment field. Cancelled orders do not count as coverage.
	 *
	 * @param array<int,array<string,mixed>> $distributor_orders
	 * @return array{code:string,label:string,tone:string,marker:string}
	 */
	public static function line_state( string $item_code, array $distributor_orders, int $wanted ): array {
		$wanted   = max( 1, $wanted );
		$statuses = array();
		$invoiced = 0;
		$acked    = 0;
		$killed   = false;

		foreach ( $distributor_orders as $order ) {
			$status = (string) ( $order['status'] ?? '' );
			$hit    = false;
			foreach ( (array) ( $order['lines'] ?? array() ) as $do_line ) {
				if ( (string) ( $do_line['item_code'] ?? '' ) !== $item_code ) {
					continue;
				}
				$hit       = true;
				$invoiced += (int) ( $do_line['invoiced_qty'] ?? $do_line['received_qty'] ?? 0 );
				$acked    += (int) ( $do_line['ack_qty'] ?? 0 );
				if ( 'Killed' === (string) ( $do_line['line_status'] ?? '' ) ) {
					$killed = true;
				}
			}
			if ( $hit && self::DO_CANCELLED !== $status ) {
				$statuses[] = $status;
			}
		}

		if ( array() === $statuses ) {
			return self::pill( 'not_ordered', __( 'Not ordered', 'opengunstore' ), 'none', 'dot' );
		}
		$short = $invoiced < $wanted;
		if ( $killed
			|| in_array( self::DO_ERROR, $statuses, true )
			|| ( in_array( self::DO_COMPLETE, $statuses, true ) && $short ) ) {
			return self::pill( 'needs_review', __( 'Needs review', 'opengunstore' ), 'error', 'square' );
		}
		if ( $invoiced >= $wanted ) {
			return self::pill( 'shipped', __( 'Shipped', 'opengunstore' ), 'ordered', 'dot' );
		}
		if ( array( self::DO_DRAFT ) === array_values( array_unique( $statuses ) ) ) {
			return self::pill( 'draft', __( 'Draft', 'opengunstore' ), 'none', 'dot', $acked, $wanted );
		}
		return self::pill( 'at_distributor', __( 'At distributor', 'opengunstore' ), 'pending', 'dot', $acked, $wanted );
	}

	/**
	 * @return array{code:string,label:string,tone:string,marker:string}
	 */
	private static function pill( string $code, string $label, string $tone, string $marker, int $have = 0, int $want = 0 ): array {
		if ( $want > 0 && $have < $want ) {
			/* translators: 1: units accounted for, 2: units requested */
			$label .= ' · ' . sprintf( __( '%1$d of %2$d', 'opengunstore' ), $have, $want );
		}
		return array( 'code' => $code, 'label' => $label, 'tone' => $tone, 'marker' => $marker );
	}

	// ------------------------------------------------------ DO action matrix

	/**
	 * Which actions a Distributor Order row offers (design §5.9).
	 *
	 * Cancel is allowed on Draft/Queued only — before anything reaches the
	 * distributor. Other statuses simply offer no button; the status pill already
	 * says where the order is. Only Error carries a sentence, because it may be
	 * live at the distributor although it reads as failed. An unrecognised
	 * status offers nothing: a state the POS grows later must not default into
	 * an irreversible control.
	 *
	 * @return array{cancel:bool,confirm:bool,update_ffl:bool,note:string}
	 */
	public static function do_actions( string $status, bool $is_fds ): array {
		$actions = array(
			'cancel'     => false,
			'confirm'    => false,
			'update_ffl' => false,
			'note'       => '',
		);

		switch ( $status ) {
			case self::DO_DRAFT:
				$actions['cancel']  = true;
				$actions['confirm'] = true;
				break;
			case self::DO_QUEUED:
				$actions['cancel'] = true;
				break;
			case self::DO_HOLD:
				$actions['update_ffl'] = $is_fds;
				break;
			case self::DO_ERROR:
				// spec §23.1 — a place-order timeout lands here and may well have
				// created a real order at the distributor.
				$actions['note'] = __( 'Can\'t cancel — may already be live at the distributor.', 'opengunstore' );
				break;
		}
		return $actions;
	}

	// ------------------------------------------- two flavours of unknown (§12.2)

	public const GATE_OK      = 'ok';
	public const GATE_RECHECK = 'recheck';
	public const GATE_BLOCKED = 'blocked';

	/**
	 * What a line's verdict does to the action bar.
	 *
	 * The two unknowns are not interchangeable, and the difference is the point
	 * of §12.2:
	 *
	 *   unknown_destination — we cannot tell where this ships, so there is
	 *     nothing to order against. Hard block.
	 *   stale_feed          — the quantity is real but old. Blocking would kill
	 *     a good line over a clock; passing would place an order against a
	 *     three-day-old number. So neither: the primary action becomes a live
	 *     re-check, and Create unlocks on its answer.
	 *
	 * Any OTHER unknown blocks. Only the reason we have a remedy for earns the
	 * softer path — a reason string the POS grows later must not inherit it.
	 *
	 * @return array{mode:string,text:string}
	 */
	public static function gate_for( string $fulfillable, string $reason ): array {
		if ( self::YES === $fulfillable ) {
			return array( 'mode' => self::GATE_OK, 'text' => '' );
		}
		if ( self::UNKNOWN === $fulfillable && 'stale_feed' === $reason ) {
			return array(
				'mode' => self::GATE_RECHECK,
				'text' => __( "The distributor's quantity feed is stale — re-check before ordering.", 'opengunstore' ),
			);
		}
		if ( 'unknown_destination' === $reason ) {
			return array(
				'mode' => self::GATE_BLOCKED,
				'text' => __( "Can't tell where this ships. Add the transfer FFL premise or a complete shipping address, then re-check.", 'opengunstore' ),
			);
		}
		if ( 'restricted_state' === $reason ) {
			return array(
				'mode' => self::GATE_BLOCKED,
				'text' => __( 'This line cannot ship to the order destination — state restriction.', 'opengunstore' ),
			);
		}
		if ( 'no_supply' === $reason ) {
			return array(
				'mode' => self::GATE_BLOCKED,
				'text' => __( 'No distributor has enough of this in stock.', 'opengunstore' ),
			);
		}
		return array(
			'mode' => self::GATE_BLOCKED,
			'text' => __( 'This line cannot be ordered yet.', 'opengunstore' ),
		);
	}

	/**
	 * The order's gate is the worst of its lines — one unorderable line stops
	 * the button, and one stale line forces the re-check first.
	 *
	 * @param array<int,string> $modes
	 */
	public static function worst_gate( array $modes ): string {
		if ( in_array( self::GATE_BLOCKED, $modes, true ) ) {
			return self::GATE_BLOCKED;
		}
		if ( in_array( self::GATE_RECHECK, $modes, true ) ) {
			return self::GATE_RECHECK;
		}
		return self::GATE_OK;
	}

	// ------------------------------- distributor ship restrictions (§33)

	/** Tones a restriction row can carry. Rendering keys off these, nothing else. */
	public const TONE_BLOCKED   = 'blocked';
	public const TONE_PERMIT    = 'permit';
	public const TONE_UNKNOWN   = 'unknown';
	public const TONE_UNCERTAIN = 'uncertain';

	/**
	 * The distributor's ship-restriction panel for one line (spec §33, POS
	 * contract §2.2).
	 *
	 * A distributor's restriction feed (RSR's today) publishes codes that fall
	 * into TWO families, and the whole shape of this function follows from
	 * that split:
	 *
	 *   blocking — the distributor will not drop-ship into the area at all.
	 *   permit   — it drop-ships normally, but the RECEIVER needs a permit
	 *              (hi-capacity magazine, SOTS, assault weapon, short barrel).
	 *
	 * Which code sits in which family is the POS's call (`blocks_dropship` on
	 * every row); this layer never keeps a code table of its own.
	 *
	 * So `blocked_dropship = false` does **not** imply `matches` is empty, and
	 * nothing here may gate the notices on it: a permit-only item ships today,
	 * and "needs an SOTS licence" is exactly the thing the operator has to go and
	 * verify. Gating the list on the blocked flag would hide it precisely on the
	 * lines that ship.
	 *
	 * The two families' sentences are written by the POS and relayed verbatim.
	 * They are deliberately not interchangeable — the blocking family says the
	 * distributor will not ship, the permit family names a permit and never
	 * mentions shipping being refused — so this layer chooses no words of its
	 * own beyond the level and place labels.
	 *
	 * @param array<string,mixed> $restriction The line's `ship_restriction`, or [].
	 * @param string              $distributor The name of the house whose feed was
	 *                                         consulted, for the few sentences this
	 *                                         layer does author. Empty → generic.
	 *
	 * @return array<string,mixed>
	 */
	public static function ship_restriction( array $restriction, string $distributor = '' ): array {
		$blocked = self::tri_state( self::field( $restriction, 'blocked_dropship' ) );
		$who     = ucfirst( self::distributor_label( $distributor ) );

		$notices     = self::restriction_rows( $restriction, 'matches', false );
		$unconfirmed = self::restriction_rows( $restriction, 'uncertain', true );

		$unknown_codes = array();
		foreach ( (array) ( $restriction['unknown_codes'] ?? array() ) as $code ) {
			if ( is_scalar( $code ) && '' !== (string) $code ) {
				$unknown_codes[] = strtoupper( (string) $code );
			}
		}

		return array(
			// Tri-state word, never a bool: `null` here means the check did not
			// run (no destination state, no distributor sku, or the read failed),
			// which is a different claim from "checked, nothing found" and may not
			// be painted as a clean bill of health.
			'checked_blocked'  => $blocked,
			'unverified'       => self::UNKNOWN === $blocked,
			// Says we could not confirm — never that the destination is clear,
			// which is precisely what we do not know here.
			'unverified_text'  => self::UNKNOWN === $blocked
				/* translators: %s: distributor name */
				? sprintf( __( "%s's shipping restrictions could not be checked for this destination.", 'opengunstore' ), $who )
				: '',
			// The house whose feed answered, verbatim, or '' when unknown. The
			// renderer's heading needs the name, not the sentence fallback.
			'distributor'      => trim( $distributor ),
			'headline'         => (string) ( $restriction['headline'] ?? '' ),
			'destination'      => (string) ( $restriction['destination'] ?? '' ),
			'notices'          => $notices,
			'unconfirmed'      => $unconfirmed,
			'county_uncertain' => ! empty( $restriction['county_uncertain'] ),
			'unknown_codes'    => $unknown_codes,
			// Deliberately independent of `blocked_dropship` — see above.
			'has_notices'      => array() !== $notices || array() !== $unconfirmed,
		);
	}

	/**
	 * Why Create is closed when the POS has withdrawn the automatic direct route
	 * (§33.2 clause 2: do not send the distributor an order it will certainly
	 * refuse). The line stays fulfillable through the store — the POS left
	 * `fulfillable` true — so only the direct button closes.
	 *
	 * Only an explicit `no` speaks. `unknown` is a POS that predates the field,
	 * and closing Create on every line of an un-upgraded POS would be a
	 * self-inflicted outage.
	 *
	 * `bar_text` is the sentence the action bar shows beside the disabled Create
	 * button. It quotes the POS so the operator learns which code, level and
	 * place refused the line — a bare "restricted" is not something anyone can
	 * act on. Only a BLOCKING row is eligible: quoting a permit row next to a
	 * disabled button would send them chasing a permit that was never the
	 * blocker.
	 *
	 * @param string              $auto_dropship self::YES | self::NO | self::UNKNOWN
	 * @param array<string,mixed> $panel         Output of ship_restriction().
	 *
	 * @return array{bar_text:string}
	 */
	public static function auto_dropship_notice( string $auto_dropship, array $panel = array() ): array {
		if ( self::NO !== $auto_dropship ) {
			return array( 'bar_text' => '' );
		}

		$bar = (string) ( $panel['headline'] ?? '' );
		if ( '' === $bar ) {
			foreach ( (array) ( $panel['notices'] ?? array() ) as $row ) {
				if ( is_array( $row ) && ! empty( $row['blocks'] ) && '' !== (string) ( $row['text'] ?? '' ) ) {
					$bar = (string) $row['text'];
					break;
				}
			}
		}

		return array(
			// Never empty, and never the word "restricted" on its own.
			/* translators: %s: distributor name */
			'bar_text' => '' !== $bar ? $bar : sprintf( __( '%s will not drop-ship one of the selected lines to this destination.', 'opengunstore' ), ucfirst( self::distributor_label( (string) ( $panel['distributor'] ?? '' ) ) ) ),
		);
	}

	/**
	 * The name the few restriction sentences this layer authors call the house
	 * by. Empty means the view did not know which feed was consulted, and the
	 * sentence says "the distributor" rather than guessing a name.
	 */
	public static function distributor_label( string $distributor ): string {
		$distributor = trim( $distributor );
		return '' !== $distributor ? $distributor : __( 'the distributor', 'opengunstore' );
	}

	/**
	 * @param array<string,mixed> $restriction
	 * @return array<int,array<string,mixed>>
	 */
	private static function restriction_rows( array $restriction, string $key, bool $uncertain ): array {
		$out = array();
		foreach ( (array) ( $restriction[ $key ] ?? array() ) as $row ) {
			if ( is_array( $row ) ) {
				$out[] = self::restriction_row( $row, $uncertain );
			}
		}
		return $out;
	}

	/**
	 * One restriction row.
	 *
	 * `blocks` is read from the ROW, never from the line — a line stopped by an
	 * `F` can carry an `H` beside it, and the `H` is still only a permit
	 * requirement. Letting the line's verdict colour every row would tell the
	 * operator the hi-capacity permit is why the distributor refuses, which is untrue and
	 * sends them to fix the wrong thing.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,mixed>
	 */
	private static function restriction_row( array $row, bool $uncertain ): array {
		$documented = ! array_key_exists( 'documented', $row ) || ! empty( $row['documented'] );
		$blocks     = ! empty( $row['blocks_dropship'] );
		$level      = strtolower( trim( (string) ( $row['level'] ?? '' ) ) );

		if ( $uncertain ) {
			// An unconfirmed row may not borrow a confirmed tone in either
			// direction: red would assert a hit we cannot prove, and amber would
			// file a possible hard block under "just needs a permit".
			$tone = self::TONE_UNCERTAIN;
		} elseif ( ! $documented ) {
			$tone = self::TONE_UNKNOWN;
		} else {
			$tone = $blocks ? self::TONE_BLOCKED : self::TONE_PERMIT;
		}

		return array(
			'level'       => $level,
			'level_label' => self::restriction_level_label( $level ),
			'code'        => strtoupper( trim( (string) ( $row['code'] ?? '' ) ) ),
			// The POS's sentence, relayed as-is. An absent one stays absent: the
			// code and the place are still worth showing, an invented sentence
			// never is.
			'text'        => (string) ( $row['text'] ?? '' ),
			'place'       => self::restriction_place( $row ),
			'blocks'      => $blocks,
			'documented'  => $documented,
			'uncertain'   => $uncertain,
			'tone'        => $tone,
			'tone_label'  => self::restriction_tone_label( $tone ),
		);
	}

	/**
	 * The badge word for a tone.
	 *
	 * Authored here so the renderer has no vocabulary of its own — the whole
	 * point of the two families is that they must NOT share one "restricted"
	 * template, and a renderer that can write its own words is one refactor away
	 * from doing exactly that. Note the permit badge never mentions shipping
	 * being refused: the item ships.
	 */
	private static function restriction_tone_label( string $tone ): string {
		switch ( $tone ) {
			case self::TONE_BLOCKED:
				return __( "Won't drop-ship", 'opengunstore' );
			case self::TONE_PERMIT:
				return __( 'Permit required', 'opengunstore' );
			case self::TONE_UNKNOWN:
				return __( 'Undocumented restriction code', 'opengunstore' );
			case self::TONE_UNCERTAIN:
				return __( 'Not confirmed', 'opengunstore' );
		}
		return '';
	}

	private static function restriction_level_label( string $level ): string {
		switch ( $level ) {
			case 'city':
				return __( 'City', 'opengunstore' );
			case 'county':
				return __( 'County', 'opengunstore' );
			case 'state':
				return __( 'State', 'opengunstore' );
		}
		return '';
	}

	/**
	 * Where the row applies. RSR's feed writes "ALL" in the municipality column
	 * to mean the whole state — printing it would read as a town called ALL.
	 *
	 * @param array<string,mixed> $row
	 */
	private static function restriction_place( array $row ): string {
		$municipality = trim( (string) ( $row['municipality'] ?? '' ) );
		$state        = trim( (string) ( $row['state'] ?? '' ) );

		if ( '' === $municipality || 0 === strcasecmp( $municipality, 'ALL' ) ) {
			return $state;
		}
		return '' === $state ? $municipality : $municipality . ', ' . $state;
	}

	// ----------------------------------------------------------------- margin

	/**
	 * Gross margin for the selected rows.
	 *
	 * Landed excludes freight (it does not exist until the order is placed), so
	 * the sentence says so — the CPA reads this number.
	 *
	 * @return array{margin:float,percent:float|null,text:string}
	 */
	public static function margin( float $customer_paid, float $landed_total ): array {
		$margin  = round( $customer_paid - $landed_total, 2 );
		$percent = $customer_paid > 0 ? round( ( $margin / $customer_paid ) * 100, 1 ) : null;

		$text = null === $percent
			? sprintf(
				/* translators: 1: customer total, 2: margin */
				__( 'Customer paid %1$s · gross margin %2$s, before freight and tax', 'opengunstore' ),
				self::money( $customer_paid ),
				self::money( $margin )
			)
			: sprintf(
				/* translators: 1: customer total, 2: margin, 3: margin percent */
				__( 'Customer paid %1$s · gross margin %2$s (%3$s%%), before freight and tax', 'opengunstore' ),
				self::money( $customer_paid ),
				self::money( $margin ),
				number_format( $percent, 1 )
			);

		return array( 'margin' => $margin, 'percent' => $percent, 'text' => $text );
	}

	// -------------------------------------------------------------- freshness

	/** A quote read this long ago is presented as stale (design §5.1). */
	public static function is_stale( int $checked_at, int $now ): bool {
		return ( $now - $checked_at ) > self::STALE_AFTER;
	}

	// ------------------------------------------------------------- internals

	private static function is_to_store( string $mode ): bool {
		return 0 === strcasecmp( trim( $mode ), 'To Store' );
	}

	/** @return array{code:string,label:string,tone:string} */
	private static function chip( string $code, string $label, string $tone ): array {
		return array( 'code' => $code, 'label' => $label, 'tone' => $tone );
	}

	/**
	 * @param mixed $value
	 */
	private static function nullable_float( $value ): ?float {
		if ( null === $value || '' === $value ) {
			return null;
		}
		return (float) $value;
	}

	public static function money( ?float $amount ): string {
		if ( null === $amount ) {
			return '—';
		}
		return '$' . number_format( $amount, 2 );
	}
}
