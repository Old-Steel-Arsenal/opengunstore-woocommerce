<?php
/**
 * Dropship console — view model.
 *
 * Composes the POS payload into exactly what the browser renders, so the ladder
 * rules, pills and action matrix have one implementation (design §5.4: the
 * frontend must not re-implement them).
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-console-data.php';
require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-console-view.php';

use FflCore\Dropship\ConsoleView;

final class ConsoleViewTest extends TestCase {

	/** @return array<string,mixed> */
	private function payload( array $over = array() ): array {
		return array_merge(
			array(
				'order'              => 'WOO-42',
				'woo_order_id'       => 42,
				'dropship_status'    => '',
				'lines'              => array(),
				'distributor_orders' => array(),
			),
			$over
		);
	}

	/** @return array<string,mixed> */
	private function line( array $over = array() ): array {
		return array_merge(
			array(
				'item_code'        => 'ITEM-1',
				'woo_line_id'      => '11',
				'description'      => 'Glock 19',
				'qty'              => 1,
				'is_firearm'       => true,
				'candidates'       => array(
					array(
						'distributor' => 'RSR', 'distributor_name' => 'RSR Group',
						'sku' => 'GLK19', 'upc' => '764', 'qty_available' => 4,
						'unit_landed' => 400.0, 'shipping_known' => false,
						'blocked' => false, 'not_carried' => false, 'stale' => false,
						'mode' => 'Direct', 'reason' => '',
					),
				),
				'local'            => array( 'qty' => 0, 'selectable' => false ),
				'restricted_state' => false,
				'verdict'          => array( 'fulfillable' => true, 'source' => 'distributor', 'reason' => '' ),
			),
			$over
		);
	}

	public function test_a_line_arrives_with_its_ladder_already_built(): void {
		$view = ConsoleView::build( $this->payload( array( 'lines' => array( $this->line() ) ) ), 42 );
		$this->assertCount( 1, $view['lines'] );
		$this->assertNotEmpty( $view['lines'][0]['rows'] );
		$this->assertTrue( $view['lines'][0]['rows'][0]['selectable'] );
	}

	public function test_the_line_verdict_is_carried_as_a_tri_state_word(): void {
		$view = ConsoleView::build(
			$this->payload( array( 'lines' => array( $this->line( array( 'verdict' => array( 'fulfillable' => null, 'reason' => 'stale_feed' ) ) ) ) ) ),
			42
		);
		$this->assertSame( 'unknown', $view['lines'][0]['fulfillable'] );
	}

	public function test_an_absent_verdict_reads_unknown_not_yes(): void {
		$view = ConsoleView::build(
			$this->payload( array( 'lines' => array( $this->line( array( 'verdict' => array() ) ) ) ) ),
			42
		);
		$this->assertSame( 'unknown', $view['lines'][0]['fulfillable'] );
	}

	public function test_the_restricted_state_tri_state_survives_the_view(): void {
		$view = ConsoleView::build(
			$this->payload( array( 'lines' => array( $this->line( array( 'restricted_state' => null ) ) ) ) ),
			42
		);
		$this->assertSame( 'unknown', $view['lines'][0]['restricted_state'] );
	}

	/**
	 * A line already at a distributor has nothing left to order, so its verdict
	 * (often "no stock anywhere" — the distributor took it) must not shut the
	 * bar for the lines that still need ordering.
	 */
	public function test_a_line_at_a_distributor_is_settled_and_does_not_gate_the_bar(): void {
		$view = ConsoleView::build(
			$this->payload(
				array(
					'lines'              => array(
						$this->line( array( 'item_code' => 'SUP-1', 'verdict' => array( 'fulfillable' => false, 'reason' => 'no_stock' ) ) ),
						$this->line( array( 'item_code' => 'ITEM-2' ) ),
					),
					'distributor_orders' => array(
						array( 'name' => 'DO-1', 'status' => 'Hold', 'lines' => array( array( 'item_code' => 'SUP-1', 'wish_qty' => 1, 'ack_qty' => 0 ) ) ),
					),
				)
			),
			42
		);
		$this->assertTrue( $view['lines'][0]['settled'] );
		$this->assertFalse( $view['lines'][1]['settled'] );
		$this->assertSame( 'ok', $view['gate'] );

		$open = ConsoleView::build(
			$this->payload( array( 'lines' => array( $this->line( array( 'verdict' => array( 'fulfillable' => false, 'reason' => 'no_stock' ) ) ) ) ) ),
			42
		);
		$this->assertSame( 'blocked', $open['gate'], 'an open line still gates' );
	}

	/** Split sourcing: 1 of 3 on order still leaves 2 to order, so the line stays open. */
	public function test_a_partly_ordered_line_is_not_settled(): void {
		$view = ConsoleView::build(
			$this->payload(
				array(
					'lines'              => array( $this->line( array( 'qty' => 3 ) ) ),
					'distributor_orders' => array(
						array( 'name' => 'DO-1', 'status' => 'Placed', 'lines' => array( array( 'item_code' => 'ITEM-1', 'wish_qty' => 1 ) ) ),
					),
				)
			),
			42
		);
		$this->assertSame( 'at_distributor', $view['lines'][0]['state']['code'] );
		$this->assertFalse( $view['lines'][0]['settled'] );
	}

	/** One order for line A must not hide line B of the same item. */
	public function test_an_order_covering_one_of_two_same_item_lines_settles_neither(): void {
		$orders = static fn( int $wish ) => array(
			array( 'name' => 'DO-1', 'status' => 'Placed', 'lines' => array( array( 'item_code' => 'ITEM-1', 'wish_qty' => $wish ) ) ),
		);
		$two = array( $this->line( array( 'woo_line_id' => '11' ) ), $this->line( array( 'woo_line_id' => '12' ) ) );

		$view = ConsoleView::build( $this->payload( array( 'lines' => $two, 'distributor_orders' => $orders( 1 ) ) ), 42 );
		$this->assertSame( array( false, false ), array_column( $view['lines'], 'settled' ) );

		$view = ConsoleView::build( $this->payload( array( 'lines' => $two, 'distributor_orders' => $orders( 2 ) ) ), 42 );
		$this->assertSame( array( true, true ), array_column( $view['lines'], 'settled' ) );
	}

	/** Shipped means invoiced covers the line, whatever the order asked for. */
	public function test_a_shipped_line_is_settled(): void {
		$view = ConsoleView::build(
			$this->payload(
				array(
					'lines'              => array( $this->line() ),
					'distributor_orders' => array(
						array( 'name' => 'DO-1', 'status' => 'Complete', 'lines' => array( array( 'item_code' => 'ITEM-1', 'invoiced_qty' => 1 ) ) ),
					),
				)
			),
			42
		);
		$this->assertSame( 'shipped', $view['lines'][0]['state']['code'] );
		$this->assertTrue( $view['lines'][0]['settled'] );
	}

	/** A cancelled order covers nothing. */
	public function test_a_cancelled_order_does_not_settle_a_line(): void {
		$view = ConsoleView::build(
			$this->payload(
				array(
					'lines'              => array( $this->line() ),
					'distributor_orders' => array(
						array( 'name' => 'DO-1', 'status' => 'Cancelled', 'lines' => array( array( 'item_code' => 'ITEM-1', 'wish_qty' => 1 ) ) ),
					),
				)
			),
			42
		);
		$this->assertFalse( $view['lines'][0]['settled'] );
	}

	public function test_distributor_orders_arrive_with_their_action_matrix(): void {
		$view = ConsoleView::build(
			$this->payload(
				array(
					'distributor_orders' => array(
						array( 'name' => 'DO-1', 'status' => 'Draft', 'order_type' => 'Direct', 'lines' => array() ),
						array( 'name' => 'DO-2', 'status' => 'Placed', 'order_type' => 'Direct', 'lines' => array() ),
					),
				)
			),
			42
		);
		$this->assertTrue( $view['distributor_orders'][0]['actions']['confirm'] );
		$this->assertFalse( $view['distributor_orders'][1]['actions']['cancel'] );
	}

	public function test_update_ffl_is_offered_only_for_a_held_fds_order(): void {
		$view = ConsoleView::build(
			$this->payload(
				array(
					'distributor_orders' => array(
						array( 'name' => 'DO-1', 'status' => 'Hold', 'transfer_ffl_license' => '1-22-061-01-00-12345', 'lines' => array() ),
						array( 'name' => 'DO-2', 'status' => 'Hold', 'transfer_ffl_license' => '', 'lines' => array() ),
					),
				)
			),
			42
		);
		$this->assertTrue( $view['distributor_orders'][0]['actions']['update_ffl'] );
		$this->assertFalse( $view['distributor_orders'][1]['actions']['update_ffl'] );
	}

	public function test_the_view_states_when_availability_was_read(): void {
		// §5.1: distributor stock is a point-in-time quote; the screen must say when.
		$view = ConsoleView::build( $this->payload(), 42, 1700000000 );
		$this->assertSame( 1700000000, $view['checked_at'] );
	}

	public function test_an_order_with_no_distributor_lines_is_explicitly_empty(): void {
		// AC-53: the metabox still renders and says so.
		$view = ConsoleView::build( $this->payload(), 42 );
		$this->assertSame( array(), $view['lines'] );
		$this->assertTrue( $view['is_empty'] );
	}

	public function test_a_malformed_payload_does_not_fatal(): void {
		// A POS response that lost its shape must degrade, not take the order
		// screen down with it.
		$view = ConsoleView::build( array( 'lines' => 'not-an-array' ), 42 );
		$this->assertSame( array(), $view['lines'] );
	}

	public function test_a_line_carries_its_own_customer_price_for_the_margin(): void {
		// AC-42: the margin is per selected line, so each line needs its own
		// customer price (joined by woo_line_id), not the whole-order total.
		$view = ConsoleView::build(
			$this->payload( array( 'lines' => array( $this->line( array( 'woo_line_id' => '77' ) ) ) ) ),
			42,
			null,
			array( '77' => 49.98 )
		);
		$this->assertSame( 49.98, $view['lines'][0]['customer_paid'] );
	}

	public function test_a_line_with_no_matching_wc_item_reads_zero_not_fatal(): void {
		$view = ConsoleView::build(
			$this->payload( array( 'lines' => array( $this->line( array( 'woo_line_id' => '99' ) ) ) ) ),
			42,
			null,
			array( '77' => 49.98 )
		);
		$this->assertSame( 0.0, $view['lines'][0]['customer_paid'] );
	}

	// ----------------------------- distributor ship restrictions (§33)

	/**
	 * The panel is headed by the house whose feed the POS consulted — the first
	 * carried candidate with a sku, the same rule `_ship_restriction_for` uses —
	 * so a Sports South line never gets an RSR heading and vice versa.
	 */
	public function test_the_panel_names_the_first_carried_candidate_house(): void {
		$view = ConsoleView::build(
			$this->payload(
				array(
					'lines' => array(
						$this->line(
							array(
								'candidates' => array(
									array( 'distributor' => 'RSR', 'distributor_name' => 'RSR Group', 'sku' => 'X', 'not_carried' => true, 'qty_available' => 0, 'mode' => 'Direct', 'reason' => 'not_carried' ),
									array( 'distributor' => 'SS', 'distributor_name' => 'Sports South', 'sku' => 'Y', 'not_carried' => false, 'qty_available' => 2, 'unit_landed' => 10.0, 'mode' => 'Direct', 'reason' => '' ),
								),
								'ship_restriction' => array( 'blocked_dropship' => null ),
							)
						),
					),
				)
			),
			42
		);
		$panel = $view['lines'][0]['ship_restriction'];
		$this->assertSame( 'Sports South', $panel['distributor'] );
		$this->assertStringStartsWith( "Sports South's", $panel['unverified_text'] );
	}

	public function test_a_line_carries_its_ship_restriction_panel(): void {
		$view = ConsoleView::build(
			$this->payload(
				array(
					'lines' => array(
						$this->line(
							array(
								'ship_restriction' => array(
									'blocked_dropship' => true,
									'headline'         => 'RSR will not drop-ship this item to Chicago Heights, IL.',
									'matches'          => array(
										array(
											'level' => 'city', 'code' => 'F', 'documented' => true,
											'blocks_dropship' => true, 'municipality' => 'CHICAGO HEIGHTS',
											'state' => 'IL', 'text' => 'RSR will not drop-ship this item to Chicago Heights, IL.',
										),
									),
								),
							)
						),
					),
				)
			),
			42
		);

		$panel = $view['lines'][0]['ship_restriction'];
		$this->assertSame( 'yes', $panel['checked_blocked'] );
		$this->assertSame( 'City', $panel['notices'][0]['level_label'] );
		$this->assertSame( 'CHICAGO HEIGHTS, IL', $panel['notices'][0]['place'] );
	}

	/**
	 * The contract's edge, restated at the view boundary: a permit-only line is
	 * NOT blocked and still has something the operator must read.
	 */
	public function test_a_permit_only_line_reaches_the_view_with_its_notice(): void {
		$view = ConsoleView::build(
			$this->payload(
				array(
					'lines' => array(
						$this->line(
							array(
								'ship_restriction' => array(
									'blocked_dropship' => false,
									'headline'         => '',
									'matches'          => array(
										array(
											'level' => 'state', 'code' => 'O', 'documented' => true,
											'blocks_dropship' => false, 'municipality' => 'ALL',
											'state' => 'TX', 'text' => 'Shipping this item to TX requires SOTS licensing.',
										),
									),
								),
							)
						),
					),
				)
			),
			42
		);

		$panel = $view['lines'][0]['ship_restriction'];
		$this->assertSame( 'no', $panel['checked_blocked'] );
		$this->assertTrue( $panel['has_notices'] );
		$this->assertSame( 'Shipping this item to TX requires SOTS licensing.', $panel['notices'][0]['text'] );
	}

	public function test_a_line_without_a_restriction_structure_still_builds(): void {
		$view = ConsoleView::build( $this->payload( array( 'lines' => array( $this->line() ) ) ), 42 );
		$this->assertSame( 'unknown', $view['lines'][0]['ship_restriction']['checked_blocked'] );
		$this->assertFalse( $view['lines'][0]['ship_restriction']['has_notices'] );
	}

	/** A restriction key that lost its shape must not fatal the order screen. */
	public function test_a_malformed_restriction_structure_degrades(): void {
		$view = ConsoleView::build(
			$this->payload( array( 'lines' => array( $this->line( array( 'ship_restriction' => 'nonsense' ) ) ) ) ),
			42
		);
		$this->assertSame( 'unknown', $view['lines'][0]['ship_restriction']['checked_blocked'] );
	}

	// ------------------------------------------------------------ auto_dropship

	public function test_auto_dropship_false_survives_the_view_as_no(): void {
		$view = ConsoleView::build(
			$this->payload(
				array(
					'lines' => array(
						$this->line( array( 'verdict' => array( 'fulfillable' => true, 'reason' => '', 'auto_dropship' => false ) ) ),
					),
				)
			),
			42
		);
		$this->assertSame( 'no', $view['lines'][0]['auto_dropship'] );
	}

	public function test_auto_dropship_true_survives_the_view_as_yes(): void {
		$view = ConsoleView::build(
			$this->payload(
				array(
					'lines' => array(
						$this->line( array( 'verdict' => array( 'fulfillable' => true, 'reason' => '', 'auto_dropship' => true ) ) ),
					),
				)
			),
			42
		);
		$this->assertSame( 'yes', $view['lines'][0]['auto_dropship'] );
	}

	/**
	 * A POS deployed before this feature sends no `auto_dropship` at all. That
	 * absence is "this POS has no opinion", NOT "do not drop-ship" — WP and the
	 * POS deploy separately, and reading a missing field as `false` would freeze
	 * the direct lane on every line of an un-upgraded POS.
	 *
	 * Note this fails the OPPOSITE way from `restricted_state`, deliberately:
	 * there, `null` means a restriction list exists that we could not evaluate,
	 * so it blocks. Here, absence means no signal was ever sent.
	 */
	public function test_an_absent_auto_dropship_is_unknown_not_a_refusal(): void {
		$view = ConsoleView::build( $this->payload( array( 'lines' => array( $this->line() ) ) ), 42 );
		$this->assertSame( 'unknown', $view['lines'][0]['auto_dropship'] );
	}

	public function test_line_state_is_derived_from_the_orders_covering_it(): void {
		$view = ConsoleView::build(
			$this->payload(
				array(
					'lines'              => array( $this->line( array( 'qty' => 2 ) ) ),
					'distributor_orders' => array(
						array(
							'name' => 'DO-1', 'status' => 'Placed',
							'lines' => array( array( 'item_code' => 'ITEM-1', 'wish_qty' => 2, 'ack_qty' => 1, 'invoiced_qty' => 0 ) ),
						),
					),
				)
			),
			42
		);
		$this->assertSame( 'at_distributor', $view['lines'][0]['state']['code'] );
		$this->assertStringContainsString( '1 of 2', $view['lines'][0]['state']['label'] );
	}
}
