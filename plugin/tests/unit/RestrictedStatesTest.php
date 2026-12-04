<?php
/**
 * Restricted-states guard: pure decision layer.
 *
 * Covers the frozen P5 surface (spec §11 / §17):
 *   - accessories are judged against the SHIP address state
 *   - firearms are judged against the selected transfer FFL's PREMISE state
 *   - a hit blocks checkout; empty meta ("" = no restriction) passes
 *   - an undeterminable destination or restriction falls back to order-hold
 *   - full state names normalize through the WooCommerce states table
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../WcStubs.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states.php';

use FflCore\RestrictedStates;

final class RestrictedStatesTest extends TestCase {

	protected function setUp(): void {
		FflCoreTestWc::install(
			array(
				'US' => array(
					'AL' => 'Alabama',
					'CA' => 'California',
					'NY' => 'New York',
					'TX' => 'Texas',
					'WA' => 'Washington',
				),
			)
		);
	}

	protected function tearDown(): void {
		FflCoreTestWc::uninstall();
	}

	/** @param array<string,mixed> $overrides */
	private function line( array $overrides ): array {
		return array_merge(
			array(
				'name'       => 'Test Product',
				'restricted' => '',
				'ffl_bound'  => false,
			),
			$overrides
		);
	}

	// ---------------------------------------------------------------- parse_list

	public function test_parse_list_splits_the_canonical_csv(): void {
		$this->assertSame( array( 'CA', 'NY' ), RestrictedStates::parse_list( 'CA,NY' ) );
	}

	public function test_parse_list_of_empty_string_is_empty(): void {
		$this->assertSame( array(), RestrictedStates::parse_list( '' ) );
	}

	public function test_parse_list_trims_upcases_dedupes_and_accepts_semicolons(): void {
		$this->assertSame( array( 'CA', 'NY' ), RestrictedStates::parse_list( ' ca ; ny , ca ' ) );
	}

	public function test_parse_list_of_a_non_string_is_empty(): void {
		$this->assertSame( array(), RestrictedStates::parse_list( null ) );
		$this->assertSame( array(), RestrictedStates::parse_list( array( 'CA' ) ) );
	}

	// ------------------------------------------------------------ normalize_state

	public function test_normalize_state_upcases_a_two_letter_code(): void {
		$this->assertSame( 'CA', RestrictedStates::normalize_state( 'ca' ) );
	}

	public function test_normalize_state_passes_through_a_canonical_code(): void {
		$this->assertSame( 'CA', RestrictedStates::normalize_state( 'CA' ) );
	}

	public function test_normalize_state_resolves_a_full_state_name(): void {
		$this->assertSame( 'CA', RestrictedStates::normalize_state( 'California' ) );
	}

	public function test_normalize_state_resolves_a_padded_lowercase_full_name(): void {
		$this->assertSame( 'TX', RestrictedStates::normalize_state( '  texas ' ) );
	}

	public function test_normalize_state_resolves_a_multiword_full_name(): void {
		$this->assertSame( 'NY', RestrictedStates::normalize_state( 'New York' ) );
	}

	public function test_normalize_state_of_empty_input_is_undeterminable(): void {
		$this->assertSame( '', RestrictedStates::normalize_state( '' ) );
		$this->assertSame( '', RestrictedStates::normalize_state( '   ' ) );
	}

	public function test_normalize_state_of_an_unrecognized_token_is_undeterminable(): void {
		$this->assertSame( '', RestrictedStates::normalize_state( 'Calif.' ) );
	}

	public function test_normalize_state_rejects_a_two_letter_token_absent_from_the_table(): void {
		$this->assertSame( '', RestrictedStates::normalize_state( 'XX' ) );
	}

	public function test_normalize_state_falls_back_to_the_two_letter_shape_without_a_states_table(): void {
		FflCoreTestWc::uninstall();
		$this->assertSame( 'CA', RestrictedStates::normalize_state( 'ca' ) );
		$this->assertSame( '', RestrictedStates::normalize_state( 'California' ) );
	}

	// ----------------------------------------------------------------- evaluate

	public function test_no_lines_pass(): void {
		$result = RestrictedStates::evaluate( array(), 'TX', 'TX' );
		$this->assertSame( RestrictedStates::PASS, $result['outcome'] );
	}

	public function test_firearm_restricted_in_the_ffl_premise_state_is_blocked(): void {
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'name' => 'Glock 19', 'restricted' => 'CA', 'ffl_bound' => true ) ) ),
			'TX',
			'CA'
		);
		$this->assertSame( RestrictedStates::BLOCK, $result['outcome'] );
		$this->assertSame( 'Glock 19', $result['blocked'][0]['name'] );
		$this->assertSame( 'CA', $result['blocked'][0]['state'] );
	}

	public function test_firearm_is_judged_against_the_ffl_premise_not_the_ship_address(): void {
		// Customer lives in CA (restricted) but transfers through a TX dealer:
		// the gun ships to TX, so this must pass.
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'restricted' => 'CA', 'ffl_bound' => true ) ) ),
			'CA',
			'TX'
		);
		$this->assertSame( RestrictedStates::PASS, $result['outcome'] );
	}

	public function test_accessory_restricted_in_the_ship_state_is_blocked(): void {
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'name' => 'Magazine', 'restricted' => 'CA' ) ) ),
			'CA',
			'TX'
		);
		$this->assertSame( RestrictedStates::BLOCK, $result['outcome'] );
		$this->assertSame( 'Magazine', $result['blocked'][0]['name'] );
	}

	public function test_accessory_is_judged_against_the_ship_address_not_the_ffl_premise(): void {
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'restricted' => 'CA' ) ) ),
			'TX',
			'CA'
		);
		$this->assertSame( RestrictedStates::PASS, $result['outcome'] );
	}

	public function test_a_hit_anywhere_in_a_multi_code_list_blocks(): void {
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'restricted' => 'CA,NY,WA' ) ) ),
			'NY',
			'TX'
		);
		$this->assertSame( RestrictedStates::BLOCK, $result['outcome'] );
		$this->assertSame( 'NY', $result['blocked'][0]['state'] );
	}

	public function test_empty_restriction_string_passes_even_with_unknown_destinations(): void {
		// "" is the POS's canonical "no restrictions" value and is pushed on
		// EVERY listing update — it must never cost the shopper a hold.
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'restricted' => '' ) ) ),
			'',
			''
		);
		$this->assertSame( RestrictedStates::PASS, $result['outcome'] );
	}

	public function test_absent_restriction_meta_passes(): void {
		// Ordinary retail products carry no such meta at all.
		$result = RestrictedStates::evaluate(
			array( array( 'name' => 'Retail Item', 'ffl_bound' => false ) ),
			'CA',
			'CA'
		);
		$this->assertSame( RestrictedStates::PASS, $result['outcome'] );
	}

	public function test_missing_ship_state_falls_back_to_hold_for_an_accessory(): void {
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'name' => 'Magazine', 'restricted' => 'CA' ) ) ),
			'',
			'TX'
		);
		$this->assertSame( RestrictedStates::HOLD, $result['outcome'] );
		$this->assertSame( 'Magazine', $result['held'][0]['name'] );
		$this->assertSame( 'unknown_destination', $result['held'][0]['reason'] );
	}

	public function test_missing_ffl_premise_state_falls_back_to_hold_for_a_firearm(): void {
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'restricted' => 'CA', 'ffl_bound' => true ) ) ),
			'TX',
			''
		);
		$this->assertSame( RestrictedStates::HOLD, $result['outcome'] );
		$this->assertSame( 'unknown_destination', $result['held'][0]['reason'] );
	}

	public function test_unresolvable_destination_falls_back_to_hold(): void {
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'restricted' => 'CA' ) ) ),
			'Calif.',
			'TX'
		);
		$this->assertSame( RestrictedStates::HOLD, $result['outcome'] );
		$this->assertSame( 'unknown_destination', $result['held'][0]['reason'] );
	}

	public function test_unresolvable_restriction_token_falls_back_to_hold(): void {
		// The POS deliberately does not validate codes against a state table, so
		// an operator typo must surface as a human review, never as a silent pass.
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'restricted' => 'CALIF.' ) ) ),
			'TX',
			'TX'
		);
		$this->assertSame( RestrictedStates::HOLD, $result['outcome'] );
		$this->assertSame( 'unknown_restriction', $result['held'][0]['reason'] );
	}

	public function test_full_state_name_on_the_ship_address_normalizes_and_blocks(): void {
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'restricted' => 'CA' ) ) ),
			'California',
			'TX'
		);
		$this->assertSame( RestrictedStates::BLOCK, $result['outcome'] );
		$this->assertSame( 'CA', $result['blocked'][0]['state'] );
	}

	public function test_full_state_name_in_the_restriction_list_normalizes_and_blocks(): void {
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'restricted' => 'California' ) ) ),
			'CA',
			'TX'
		);
		$this->assertSame( RestrictedStates::BLOCK, $result['outcome'] );
	}

	public function test_block_wins_over_hold_when_both_are_present(): void {
		$result = RestrictedStates::evaluate(
			array(
				$this->line( array( 'name' => 'Glock 19', 'restricted' => 'CA', 'ffl_bound' => true ) ),
				$this->line( array( 'name' => 'Magazine', 'restricted' => 'NY' ) ),
			),
			'',
			'CA'
		);
		$this->assertSame( RestrictedStates::BLOCK, $result['outcome'] );
		$this->assertCount( 1, $result['blocked'] );
		$this->assertCount( 1, $result['held'] );
		$this->assertSame( 'Magazine', $result['held'][0]['name'] );
	}

	public function test_non_us_ship_country_is_undeterminable_and_holds(): void {
		// `_osa_restricted_states` is a US-state vocabulary, and "CA" is ambiguous
		// between California and Canada — a non-US destination can't be judged
		// against the list, so it holds rather than silently passing.
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'restricted' => 'CA' ) ) ),
			'ON',
			'TX',
			'CA'
		);
		$this->assertSame( RestrictedStates::HOLD, $result['outcome'] );
		$this->assertSame( 'unknown_destination', $result['held'][0]['reason'] );
	}

	public function test_an_empty_ship_country_is_treated_as_us(): void {
		// Classic checkout can post a state without a country; defaulting to the
		// store's own country keeps the check evaluating instead of holding.
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'restricted' => 'CA' ) ) ),
			'CA',
			'TX',
			''
		);
		$this->assertSame( RestrictedStates::BLOCK, $result['outcome'] );
	}

	// ----------------------------------------------------------------- messages

	public function test_block_message_names_the_product_and_the_state(): void {
		$result  = RestrictedStates::evaluate(
			array( $this->line( array( 'name' => 'Magazine', 'restricted' => 'CA' ) ) ),
			'CA',
			'TX'
		);
		$message = RestrictedStates::block_message( $result );
		$this->assertStringContainsString( 'Magazine', $message );
		$this->assertStringContainsString( 'CA', $message );
	}

	public function test_block_message_for_an_accessory_does_not_mention_the_dealer(): void {
		// An accessory ships to the customer — "choose a different dealer" is not
		// an action that could ever unblock it.
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'name' => 'Magazine', 'restricted' => 'CA' ) ) ),
			'CA',
			'TX'
		);
		$this->assertStringNotContainsString( 'dealer', RestrictedStates::block_message( $result ) );
	}

	public function test_block_message_for_a_firearm_offers_choosing_another_dealer(): void {
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'name' => 'Glock 19', 'restricted' => 'CA', 'ffl_bound' => true ) ) ),
			'TX',
			'CA'
		);
		$this->assertStringContainsString( 'different transfer dealer', RestrictedStates::block_message( $result ) );
	}

	public function test_block_message_lists_every_blocked_line(): void {
		$result = RestrictedStates::evaluate(
			array(
				$this->line( array( 'name' => 'Magazine', 'restricted' => 'CA' ) ),
				$this->line( array( 'name' => 'Compensator', 'restricted' => 'CA' ) ),
			),
			'CA',
			'TX'
		);
		$message = RestrictedStates::block_message( $result );
		$this->assertStringContainsString( 'Magazine', $message );
		$this->assertStringContainsString( 'Compensator', $message );
	}

	public function test_hold_note_names_the_product_and_the_reason(): void {
		$result = RestrictedStates::evaluate(
			array( $this->line( array( 'name' => 'Magazine', 'restricted' => 'CA' ) ) ),
			'',
			'TX'
		);
		$note = RestrictedStates::hold_note( $result );
		$this->assertStringContainsString( 'Magazine', $note );
		$this->assertStringContainsString( 'CA', $note );
	}

	public function test_messages_are_empty_when_there_is_nothing_to_report(): void {
		$result = RestrictedStates::evaluate( array(), 'TX', 'TX' );
		$this->assertSame( '', RestrictedStates::block_message( $result ) );
		$this->assertSame( '', RestrictedStates::hold_note( $result ) );
	}
}
