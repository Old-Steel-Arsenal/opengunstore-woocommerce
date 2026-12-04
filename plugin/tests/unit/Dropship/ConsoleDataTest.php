<?php
/**
 * Dropship console — pure decision layer.
 *
 * Everything the metabox decides before it renders anything: the tri-state
 * reading that must not collapse null into false, which candidate rows an
 * operator may pick, the cheapest-baseline ladder and its price deltas, the
 * line status pill, and the DO action matrix.
 *
 * Contract sources: design-spec-p5-console.md §5.3/§5.4/§5.5/§5.9/§10,
 * spec.md §25 (tri-state) and §26 (design rulings).
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-console-data.php';

use FflCore\Dropship\ConsoleData;

final class ConsoleDataTest extends TestCase {

	/** @param array<string,mixed> $over */
	private function candidate( array $over = array() ): array {
		return array_merge(
			array(
				'distributor'      => 'RSR',
				'distributor_name' => 'RSR Group',
				'sku'              => 'GLK-19',
				'upc'              => '764503914',
				'qty_available'    => 5,
				'cost'             => 400.0,
				'unit_landed'      => 400.0,
				'shipping'         => null,
				'shipping_known'   => false,
				'mode'             => 'Direct',
				'blocked'          => false,
				'not_carried'      => false,
				'stale'            => false,
				'reason'           => '',
			),
			$over
		);
	}

	/** @param array<string,mixed> $over */
	private function line( array $over = array() ): array {
		return array_merge(
			array(
				'item_code'       => 'ITEM-1',
				'woo_line_id'     => '11',
				'description'     => 'Glock 19 Gen5',
				'qty'             => 1,
				'is_firearm'      => true,
				'candidates'      => array(),
				'local'           => array( 'qty' => 0, 'selectable' => false ),
				'restricted_state' => false,
				'verdict'         => array( 'fulfillable' => true, 'source' => 'distributor', 'reason' => '' ),
			),
			$over
		);
	}

	// ------------------------------------------------------------- tri-state

	/**
	 * The P5 red line (spec §25 增补①/②): `fulfillable` and `restricted_state`
	 * are true/false/null, and `if (!x)` reads null as "no problem" — reopening
	 * the fail-open hole PR #10 closed. null must be its own visual state.
	 */
	public function test_tri_state_keeps_null_distinct_from_false(): void {
		$this->assertSame( 'yes', ConsoleData::tri_state( true ) );
		$this->assertSame( 'no', ConsoleData::tri_state( false ) );
		$this->assertSame( 'unknown', ConsoleData::tri_state( null ) );
	}

	public function test_tri_state_of_a_missing_key_is_unknown_not_no(): void {
		// An absent field is exactly the case a truthiness check would swallow.
		$this->assertSame( 'unknown', ConsoleData::tri_state( ConsoleData::field( array(), 'restricted_state' ) ) );
	}

	public function test_tri_state_reads_json_decoded_values(): void {
		// json_decode gives real null / bool, but a proxy layer may hand back
		// strings; those must not silently become "yes".
		$this->assertSame( 'unknown', ConsoleData::tri_state( 'null' ) );
		$this->assertSame( 'yes', ConsoleData::tri_state( 1 ) );
		$this->assertSame( 'no', ConsoleData::tri_state( 0 ) );
	}

	// ---------------------------------------------------------- selectability

	public function test_a_plain_candidate_is_selectable(): void {
		$rows = ConsoleData::build_rows( $this->line( array( 'candidates' => array( $this->candidate() ) ) ) );
		$this->assertTrue( $rows[0]['selectable'] );
	}

	public function test_a_not_carried_candidate_is_not_selectable(): void {
		$rows = ConsoleData::build_rows(
			$this->line( array( 'candidates' => array( $this->candidate( array( 'not_carried' => true, 'unit_landed' => null, 'qty_available' => 0 ) ) ) ) )
		);
		$this->assertFalse( $rows[0]['selectable'] );
	}

	public function test_a_blocked_candidate_is_not_selectable(): void {
		$rows = ConsoleData::build_rows(
			$this->line( array( 'candidates' => array( $this->candidate( array( 'blocked' => true ) ) ) ) )
		);
		$this->assertFalse( $rows[0]['selectable'] );
	}

	public function test_an_out_of_stock_candidate_is_not_selectable(): void {
		$rows = ConsoleData::build_rows(
			$this->line( array( 'candidates' => array( $this->candidate( array( 'qty_available' => 0 ) ) ) ) )
		);
		$this->assertFalse( $rows[0]['selectable'] );
		$this->assertContains( 'out_of_stock', array_column( $rows[0]['chips'], 'code' ) );
	}

	public function test_a_restricted_destination_blocks_every_candidate_on_the_line(): void {
		$rows = ConsoleData::build_rows(
			$this->line(
				array(
					'candidates'       => array( $this->candidate(), $this->candidate( array( 'distributor' => 'OTHER' ) ) ),
					'restricted_state' => true,
				)
			),
			'CA'
		);
		foreach ( $rows as $row ) {
			$this->assertFalse( $row['selectable'], 'a restricted destination is not orderable from anywhere' );
		}
		$this->assertContains( 'restricted_state', array_column( $rows[0]['chips'], 'code' ) );
	}

	public function test_the_restricted_chip_names_the_destination_state(): void {
		$rows = ConsoleData::build_rows(
			$this->line( array( 'candidates' => array( $this->candidate() ), 'restricted_state' => true ) ),
			'CA'
		);
		$chips = array_column( $rows[0]['chips'], 'label', 'code' );
		$this->assertStringContainsString( 'CA', $chips['restricted_state'] );
	}

	/**
	 * design-spec §12.2: an unconfirmed restriction is NOT orderable — fail-safe,
	 * never fail-open. (This reverses an earlier reading of the same field; the
	 * endpoint keeps ordinary lines out of `null` by returning false when an item
	 * has no restriction list at all, so reaching `null` means there IS a list we
	 * could not evaluate.)
	 */
	public function test_an_unconfirmed_restriction_is_not_orderable(): void {
		$rows = ConsoleData::build_rows(
			$this->line( array( 'candidates' => array( $this->candidate() ), 'restricted_state' => null ) )
		);
		$codes = array_column( $rows[0]['chips'], 'code' );
		$this->assertFalse( $rows[0]['selectable'], 'null must never fail open' );
		$this->assertContains( 'restriction_unknown', $codes );
		$this->assertNotContains( 'restricted_state', $codes, 'unknown must not read as a CONFIRMED restriction' );
		$this->assertNotSame( '', trim( $rows[0]['reason_text'] ) );
	}

	public function test_every_unselectable_row_carries_a_reason(): void {
		// AC-30: a row you cannot pick must always say why.
		$cases = array(
			$this->candidate( array( 'not_carried' => true, 'unit_landed' => null, 'qty_available' => 0 ) ),
			$this->candidate( array( 'blocked' => true, 'reason' => 'distributor block' ) ),
			$this->candidate( array( 'qty_available' => 0 ) ),
		);
		foreach ( $cases as $i => $candidate ) {
			$rows = ConsoleData::build_rows( $this->line( array( 'candidates' => array( $candidate ) ) ) );
			$this->assertFalse( $rows[0]['selectable'] );
			$this->assertNotSame( '', trim( (string) $rows[0]['reason_text'] ), "case {$i} must explain itself" );
		}
	}

	/**
	 * design defect #2/#7: a stale quantity is the amber fifth state, not a
	 * blue "info" note, and it carries NO reason sentence — the status bar
	 * already says when availability was read, and repeating it per row broke
	 * the column geometry.
	 */
	public function test_a_stale_candidate_wears_the_unknown_chip_and_no_sentence(): void {
		$rows = ConsoleData::build_rows(
			$this->line( array( 'candidates' => array( $this->candidate( array( 'stale' => true ) ) ) ) )
		);
		$chip = array_values( array_filter( $rows[0]['chips'], static fn( $c ) => 'stale' === $c['code'] ) );
		$this->assertNotEmpty( $chip );
		$this->assertSame( 'unknown', $chip[0]['tone'], 'stale is the fifth state, not info' );
		$this->assertSame( '', trim( (string) $rows[0]['reason_text'] ), 'no repeated stale sentence' );
	}

	// ------------------------------------------------------------ store row

	public function test_there_is_no_store_row_without_local_stock(): void {
		// An empty shelf is not an option, so it is not a row.
		$rows  = ConsoleData::build_rows( $this->line( array( 'candidates' => array( $this->candidate() ), 'local' => array( 'qty' => 0 ) ) ) );
		$this->assertSame( array( 'distributor' ), array_column( $rows, 'kind' ) );
	}

	public function test_the_store_row_is_never_selectable(): void {
		// AC-20 / §5.3: one stock source per item — the blue row is a comparison.
		$rows  = ConsoleData::build_rows( $this->line( array( 'local' => array( 'qty' => 9, 'selectable' => false ) ) ) );
		$store = array_values( array_filter( $rows, static fn( $r ) => 'store' === $r['kind'] ) );
		$this->assertFalse( $store[0]['selectable'] );
		$this->assertFalse( $store[0]['store_fill'] );
	}

	public function test_the_store_row_offers_to_ship_the_line_when_the_pos_says_the_shelf_can(): void {
		// Owner ruling 2026-09-24: never ordered against, but it can take the line.
		$rows  = ConsoleData::build_rows( $this->line( array( 'local' => array( 'qty' => 9, 'selectable' => true ) ) ) );
		$store = array_values( array_filter( $rows, static fn( $r ) => 'store' === $r['kind'] ) );
		$this->assertFalse( $store[0]['selectable'] );
		$this->assertTrue( $store[0]['store_fill'] );
		$this->assertStringContainsString( 'Ship this line from the shelf', $store[0]['reason_text'] );
	}

	/**
	 * §12.4 supersedes §5.3's "sort everything by landed": the endpoint already
	 * ranks, sinking anything unbuyable regardless of price, and the operator
	 * picks the top row — so the UI renders that order verbatim. A client-side
	 * re-sort would quietly disagree with the backend about which row is best.
	 */
	public function test_the_endpoint_order_is_rendered_verbatim(): void {
		$rows = ConsoleData::build_rows(
			$this->line(
				array(
					'candidates' => array(
						$this->candidate( array( 'distributor' => 'FIRST', 'unit_landed' => 450.0 ) ),
						$this->candidate( array( 'distributor' => 'SECOND', 'unit_landed' => 400.0 ) ),
					),
				)
			)
		);
		$this->assertSame( 'FIRST', $rows[0]['distributor'], 'a cheaper later row must not be hoisted' );
		$this->assertSame( 'SECOND', $rows[1]['distributor'] );
	}

	// ---------------------------------------------------------------- landed

	public function test_landed_is_unit_times_line_quantity(): void {
		$rows = ConsoleData::build_rows(
			$this->line( array( 'qty' => 3, 'candidates' => array( $this->candidate( array( 'unit_landed' => 400.0 ) ) ) ) )
		);
		$this->assertSame( 1200.0, $rows[0]['landed'] );
	}

	public function test_a_row_without_a_cost_has_no_landed_figure(): void {
		// not_carried rows carry unit_landed=null; inventing 0 would make them
		// look like the cheapest option on the ladder.
		$rows = ConsoleData::build_rows(
			$this->line( array( 'candidates' => array( $this->candidate( array( 'not_carried' => true, 'unit_landed' => null ) ) ) ) )
		);
		$this->assertNull( $rows[0]['landed'] );
	}

	public function test_freight_is_never_invented(): void {
		// §8-G1: freight only exists after placement.
		$rows = ConsoleData::build_rows( $this->line( array( 'candidates' => array( $this->candidate() ) ) ) );
		$this->assertFalse( $rows[0]['shipping_known'] );
		$this->assertSame( '—', $rows[0]['freight_label'] );
	}

	// ------------------------------------------------------- line state pill

	/** @dataProvider pill_cases */
	public function test_line_state_pill( array $dos, int $wanted, string $expected ): void {
		$this->assertSame( $expected, ConsoleData::line_state( 'ITEM-1', $dos, $wanted )['code'] );
	}

	/** @return array<string,array{0:array,1:int,2:string}> */
	public static function pill_cases(): array {
		$do = static fn( string $status, array $lines ) => array( 'status' => $status, 'lines' => $lines );
		$ln = static fn( int $wish, int $ack, int $inv, string $st = '' ) => array(
			'item_code' => 'ITEM-1', 'wish_qty' => $wish, 'ack_qty' => $ack,
			'invoiced_qty' => $inv, 'line_status' => $st,
		);
		return array(
			'no coverage at all'   => array( array(), 1, 'not_ordered' ),
			'only cancelled cover' => array( array( $do( 'Cancelled', array( $ln( 1, 0, 0 ) ) ) ), 1, 'not_ordered' ),
			'all draft'            => array( array( $do( 'Draft', array( $ln( 1, 0, 0 ) ) ) ), 1, 'draft' ),
			'queued at distributor'        => array( array( $do( 'Queued', array( $ln( 1, 0, 0 ) ) ) ), 1, 'at_distributor' ),
			'placed at distributor'        => array( array( $do( 'Placed', array( $ln( 1, 1, 0 ) ) ) ), 1, 'at_distributor' ),
			'hold is still at distributor' => array( array( $do( 'Hold', array( $ln( 1, 1, 0 ) ) ) ), 1, 'at_distributor' ),
			'fully invoiced'       => array( array( $do( 'Complete', array( $ln( 2, 2, 2 ) ) ) ), 2, 'shipped' ),
			'error needs review'   => array( array( $do( 'Error', array( $ln( 1, 0, 0 ) ) ) ), 1, 'needs_review' ),
			'killed line'          => array( array( $do( 'Placed', array( $ln( 1, 0, 0, 'Killed' ) ) ) ), 1, 'needs_review' ),
			'complete but short'   => array( array( $do( 'Complete', array( $ln( 2, 1, 1 ) ) ) ), 2, 'needs_review' ),
		);
	}

	public function test_a_partly_filled_line_says_n_of_m(): void {
		$state = ConsoleData::line_state(
			'ITEM-1',
			array( array( 'status' => 'Placed', 'lines' => array( array( 'item_code' => 'ITEM-1', 'wish_qty' => 2, 'ack_qty' => 1, 'invoiced_qty' => 0 ) ) ) ),
			2
		);
		$this->assertSame( 'at_distributor', $state['code'] );
		$this->assertStringContainsString( '1 of 2', $state['label'] );
	}

	public function test_needs_review_is_marked_by_shape_not_only_colour(): void {
		// §5.5 / AC-64: NEEDS_REVIEW and NOT_ORDERED are both red.
		$review = ConsoleData::line_state( 'ITEM-1', array( array( 'status' => 'Error', 'lines' => array( array( 'item_code' => 'ITEM-1', 'wish_qty' => 1 ) ) ) ), 1 );
		$none   = ConsoleData::line_state( 'ITEM-1', array(), 1 );
		$this->assertSame( 'square', $review['marker'] );
		$this->assertNotSame( $review['marker'], $none['marker'] );
	}

	// ------------------------------------------------------ DO action matrix

	/** @dataProvider do_action_cases */
	public function test_do_action_matrix( string $status, bool $cancel, bool $confirm ): void {
		$actions = ConsoleData::do_actions( $status, false );
		$this->assertSame( $cancel, $actions['cancel'], "{$status} cancel" );
		$this->assertSame( $confirm, $actions['confirm'], "{$status} confirm" );
	}

	/** @return array<string,array{0:string,1:bool,2:bool}> */
	public static function do_action_cases(): array {
		return array(
			// status              cancel  confirm
			'Draft'             => array( 'Draft', true, true ),
			'Queued'            => array( 'Queued', true, false ),
			'Placed'            => array( 'Placed', false, false ),
			'Acknowledged'      => array( 'Acknowledged', false, false ),
			'Hold'              => array( 'Hold', false, false ),
			'Partially Shipped' => array( 'Partially Shipped', false, false ),
			'Complete'          => array( 'Complete', false, false ),
			'Cancelled'         => array( 'Cancelled', false, false ),
			'Error'             => array( 'Error', false, false ),
		);
	}

	public function test_update_ffl_appears_only_on_a_held_fds_order(): void {
		$this->assertTrue( ConsoleData::do_actions( 'Hold', true )['update_ffl'] );
		$this->assertFalse( ConsoleData::do_actions( 'Hold', false )['update_ffl'] );
		$this->assertFalse( ConsoleData::do_actions( 'Placed', true )['update_ffl'] );
	}

	public function test_an_unknown_status_offers_no_irreversible_action(): void {
		// A status POS grows later must not default into a Cancel button.
		$actions = ConsoleData::do_actions( 'Something New', true );
		$this->assertFalse( $actions['cancel'] );
		$this->assertFalse( $actions['confirm'] );
	}

	public function test_only_error_carries_a_sentence(): void {
		// The status pill already says where the order is; a sentence under every
		// row repeating it is noise.
		foreach ( array( 'Draft', 'Queued', 'Placed', 'Acknowledged', 'Hold', 'Partially Shipped', 'Complete', 'Cancelled', 'Something New' ) as $status ) {
			$this->assertSame( '', ConsoleData::do_actions( $status, false )['note'], $status );
		}
	}

	public function test_error_says_it_may_already_be_live(): void {
		// spec §23.1: Error counts as live — place-order timeouts land here.
		$this->assertStringContainsString( 'may already be live', ConsoleData::do_actions( 'Error', false )['note'] );
	}

	// ------------------------------------------- two flavours of unknown (§12.2)

	/**
	 * The two unknowns are NOT interchangeable, and this is the most consequential
	 * distinction in §12: an unresolvable destination cannot be ordered at all,
	 * while a stale feed only means the number is old — that one gets a live
	 * re-check rather than a locked door, so a three-day-old quantity is never
	 * what an order is placed against, and a good line is never killed for it.
	 */
	public function test_an_unresolvable_destination_hard_blocks(): void {
		$gate = ConsoleData::gate_for( ConsoleData::UNKNOWN, 'unknown_destination' );
		$this->assertSame( 'blocked', $gate['mode'] );
		$this->assertStringContainsString( "Can't tell where this ships", $gate['text'] );
	}

	public function test_a_stale_feed_asks_for_a_re_check_instead_of_blocking(): void {
		$gate = ConsoleData::gate_for( ConsoleData::UNKNOWN, 'stale_feed' );
		$this->assertSame( 'recheck', $gate['mode'] );
		$this->assertStringContainsString( 'stale', strtolower( $gate['text'] ) );
	}

	public function test_a_confirmed_no_is_blocked(): void {
		$this->assertSame( 'blocked', ConsoleData::gate_for( ConsoleData::NO, 'restricted_state' )['mode'] );
		$this->assertSame( 'blocked', ConsoleData::gate_for( ConsoleData::NO, 'no_supply' )['mode'] );
	}

	public function test_a_fulfillable_line_passes_the_gate(): void {
		$this->assertSame( 'ok', ConsoleData::gate_for( ConsoleData::YES, '' )['mode'] );
	}

	public function test_an_unknown_with_no_named_reason_blocks_rather_than_guessing(): void {
		// Only stale_feed earns the softer path; anything else unknown fails safe.
		$this->assertSame( 'blocked', ConsoleData::gate_for( ConsoleData::UNKNOWN, '' )['mode'] );
		$this->assertSame( 'blocked', ConsoleData::gate_for( ConsoleData::UNKNOWN, 'something_new' )['mode'] );
	}

	/** The whole order's gate is the worst of its lines. */
	public function test_the_order_gate_takes_the_worst_line(): void {
		$this->assertSame( 'blocked', ConsoleData::worst_gate( array( 'ok', 'recheck', 'blocked' ) ) );
		$this->assertSame( 'recheck', ConsoleData::worst_gate( array( 'ok', 'recheck' ) ) );
		$this->assertSame( 'ok', ConsoleData::worst_gate( array( 'ok', 'ok' ) ) );
		$this->assertSame( 'ok', ConsoleData::worst_gate( array() ) );
	}

	// ----------------------------------------------------------------- margin

	public function test_margin_is_customer_paid_minus_landed(): void {
		// AC-42.
		$m = ConsoleData::margin( 758.96, 568.00 );
		$this->assertSame( 190.96, $m['margin'] );
		$this->assertSame( 25.2, $m['percent'] );
	}

	public function test_margin_says_before_freight_and_tax(): void {
		// AC-41 / CPA wording: landed excludes freight, so the sentence must say so.
		$this->assertStringContainsString( 'before freight and tax', ConsoleData::margin( 100.0, 60.0 )['text'] );
	}

	public function test_margin_percent_is_not_computed_against_zero(): void {
		$this->assertNull( ConsoleData::margin( 0.0, 0.0 )['percent'] );
	}

	// -------------------------------------------------------------- freshness

	public function test_a_recent_read_is_fresh(): void {
		$this->assertFalse( ConsoleData::is_stale( 1000, 1000 + 9 * 60 ) );
	}

	public function test_a_read_older_than_ten_minutes_is_stale(): void {
		// §5.1 / AC-56.
		$this->assertTrue( ConsoleData::is_stale( 1000, 1000 + 11 * 60 ) );
	}
}
