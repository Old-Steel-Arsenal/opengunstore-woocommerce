<?php
/**
 * Ship restrictions under a C&R (Type 03) selection.
 *
 * RestrictedStates judges dealer-bound lines against the FFL's premise state
 * and everything else against the customer's. A C&R selection has no dealer, so
 * without this rule the premise state is blank, every firearm line reads as
 * `unknown_destination`, and a legal order is parked on hold — the classic
 * "fail-safe that fires on every good order" trap.
 *
 * The rule makes the check MORE accurate, not more lenient, and the tests below
 * pin both halves of that claim.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use FflCore\RestrictedStates;
use FflCore\RestrictedStatesGuard;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../HookStubs.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states-guard.php';

final class RestrictedStatesCrTest extends TestCase {

	// ------------------------------------------------- guard_ffl_for_selection

	public function test_a_cr_selection_is_judged_against_the_customers_state(): void {
		$out = RestrictedStatesGuard::guard_ffl_for_selection(
			array( 'is_cr' => true, 'license_number' => '1-23-456-03-7C-89012' ),
			'CA'
		);
		$this->assertSame( 'CA', $out['premise_state'] );
	}

	/** A dealer selection must come through completely untouched. */
	public function test_a_dealer_selection_is_left_alone(): void {
		$dealer = array(
			'license_number' => '1-22-061-01-00-12345',
			'premise_state'  => 'TX',
			'premise_city'   => 'Dallas',
		);
		$this->assertSame( $dealer, RestrictedStatesGuard::guard_ffl_for_selection( $dealer, 'CA' ) );
	}

	public function test_an_empty_selection_is_left_alone(): void {
		$this->assertSame( array(), RestrictedStatesGuard::guard_ffl_for_selection( array(), 'CA' ) );
	}

	/**
	 * A C&R order's premise state must be OVERWRITTEN, not defaulted. A client
	 * can post `premise_state` alongside `is_cr`; if that value survived, a
	 * California collector could self-declare "TX" and buy a CA-restricted
	 * firearm. (OrderMeta discards client premises before this point too — this
	 * is the second, independent layer.)
	 */
	public function test_a_client_supplied_premise_state_cannot_survive_on_a_cr_selection(): void {
		$out = RestrictedStatesGuard::guard_ffl_for_selection(
			array( 'is_cr' => true, 'premise_state' => 'TX' ),
			'CA'
		);
		$this->assertSame( 'CA', $out['premise_state'] );
	}

	public function test_a_blank_customer_state_stays_blank_and_therefore_holds(): void {
		// No address yet → still unknown, and unknown must remain a hold rather
		// than silently pass. The rule copies the truth; it does not invent one.
		$out = RestrictedStatesGuard::guard_ffl_for_selection( array( 'is_cr' => true ), '' );
		$this->assertSame( '', $out['premise_state'] );
	}

	// ------------------------------------------------ end-to-end via evaluate()

	/** @return array<int,array{name:string,restricted:string,ffl_bound:bool}> */
	private function ca_restricted_firearm(): array {
		return array(
			array( 'name' => 'Colt 1911', 'restricted' => 'CA', 'ffl_bound' => true ),
		);
	}

	public function test_a_california_collector_is_blocked_on_a_california_restricted_firearm(): void {
		$selection = RestrictedStatesGuard::guard_ffl_for_selection( array( 'is_cr' => true ), 'CA' );
		$result    = RestrictedStates::evaluate(
			$this->ca_restricted_firearm(),
			'CA',
			(string) $selection['premise_state'],
			'US'
		);
		$this->assertSame( RestrictedStates::BLOCK, $result['outcome'] );
	}

	public function test_a_texas_collector_passes_and_is_not_held(): void {
		$selection = RestrictedStatesGuard::guard_ffl_for_selection( array( 'is_cr' => true ), 'TX' );
		$result    = RestrictedStates::evaluate(
			$this->ca_restricted_firearm(),
			'TX',
			(string) $selection['premise_state'],
			'US'
		);
		$this->assertSame( RestrictedStates::PASS, $result['outcome'] );
	}

	/**
	 * The regression this rule prevents. Without it the premise state is '' and
	 * the very same legal Texas order comes back HOLD — proving the fix is load
	 * bearing rather than cosmetic.
	 */
	public function test_without_the_rule_the_same_legal_order_would_be_held(): void {
		$result = RestrictedStates::evaluate( $this->ca_restricted_firearm(), 'TX', '', 'US' );
		$this->assertSame( RestrictedStates::HOLD, $result['outcome'] );
	}

	// ------------------------------------------------------ BUG-2 (QA, minor)
	//
	// The rejection told a C&R shopper to "choose a different transfer dealer".
	// A C&R order has no dealer, and nobody can change the premises address
	// printed on their own licence — so the only advice we offered was the one
	// thing they could not do. Every branch below has to leave the shopper an
	// action they can actually take.

	private function blocked( string $state = 'CA' ): array {
		return RestrictedStates::evaluate( $this->ca_restricted_firearm(), $state, $state, 'US' );
	}

	public function test_the_dealer_wording_is_untouched(): void {
		$message = RestrictedStates::block_message( $this->blocked() );
		$this->assertStringContainsString( 'cannot be transferred to a dealer in CA', $message );
		$this->assertStringContainsString( 'choose a different transfer dealer', $message );
	}

	public function test_a_cr_shopper_is_never_told_to_change_dealer(): void {
		$message = RestrictedStates::block_message( $this->blocked(), true );
		$this->assertStringNotContainsString( 'transfer dealer', $message );
		$this->assertStringNotContainsString( 'to a dealer in', $message );
	}

	public function test_a_cr_shopper_gets_something_they_can_actually_do(): void {
		$message = RestrictedStates::block_message( $this->blocked(), true );
		$this->assertStringContainsString( 'Colt 1911', $message, 'name the item' );
		$this->assertStringContainsString( 'CA', $message, 'name the state' );
		$this->assertStringContainsString( 'remove it from your cart', $message );
		$this->assertStringContainsString( 'contact us', $message );
	}

	/** An accessory line is not dealer-bound, so its wording never mentioned a dealer. */
	public function test_an_accessory_line_reads_the_same_either_way(): void {
		$lines  = array( array( 'name' => 'Magazine', 'restricted' => 'CA', 'ffl_bound' => false ) );
		$result = RestrictedStates::evaluate( $lines, 'CA', 'CA', 'US' );
		$this->assertSame(
			RestrictedStates::block_message( $result ),
			RestrictedStates::block_message( $result, true )
		);
	}

	public function test_an_empty_result_still_yields_no_message(): void {
		$this->assertSame( '', RestrictedStates::block_message( array( 'blocked' => array() ), true ) );
	}
}
