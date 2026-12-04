<?php
/**
 * RSR ship restrictions — the metabox's view model (spec §33).
 *
 * The contract's sharpest edge, and the reason most of these tests exist:
 * `blocked_dropship = false` does NOT mean `matches` is empty. Eight codes split
 * into two families — Y/F/A/L stop the drop-ship, H/O/S/R do not but require the
 * receiver to hold a permit. A permit-only item ships normally AND the operator
 * must still be told which permit, so nothing here may gate the rendering of
 * `matches` on `blocked_dropship`.
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-console-data.php';

use FflCore\Dropship\ConsoleData;

final class ShipRestrictionTest extends TestCase {

	/**
	 * One `matches[]`/`uncertain[]` entry, exactly as the POS emits it.
	 *
	 * @return array<string,mixed>
	 */
	private function match( array $over = array() ): array {
		return array_merge(
			array(
				'level'            => 'state',
				'code'             => 'S',
				'documented'       => true,
				'scope_documented' => true,
				'blocks_dropship'  => false,
				'municipality'     => 'ALL',
				'state'            => 'CA',
				'text'             => 'Shipping this item to CA requires an assault-weapon permit.',
			),
			$over
		);
	}

	/** @return array<string,mixed> */
	private function restriction( array $over = array() ): array {
		return array_merge(
			array(
				'checked'          => true,
				'blocked_dropship' => false,
				'codes'            => array( 'S' ),
				'unknown_codes'    => array(),
				'level'            => 'state',
				'levels'           => array( 'state' ),
				'county_uncertain' => false,
				'city_uncertain'   => false,
				'destination'      => 'Los Angeles, CA',
				'headline'         => '',
				'matches'          => array( $this->match() ),
				'uncertain'        => array(),
			),
			$over
		);
	}

	// ------------------------------------------------- the permit/block split

	/**
	 * THE test. A permit-only item drop-ships normally — `blocked_dropship` is
	 * false — and the operator must still see "requires an assault-weapon permit".
	 * Any implementation that returns early on a false `blocked_dropship` fails
	 * here, which is the single most likely way to get this contract wrong.
	 */
	public function test_a_permit_only_hit_still_produces_a_notice_though_nothing_is_blocked(): void {
		$vm = ConsoleData::ship_restriction( $this->restriction() );

		$this->assertSame( 'no', $vm['checked_blocked'], 'the POS said nothing is blocked' );
		$this->assertCount( 1, $vm['notices'], 'and the permit notice must survive that' );
		$this->assertSame(
			'Shipping this item to CA requires an assault-weapon permit.',
			$vm['notices'][0]['text']
		);
	}

	/**
	 * `has_notices` is what decides whether the panel is drawn at all, so it is
	 * the same trap one level up: derive it from `blocked_dropship` and the
	 * permit notices vanish on exactly the lines that ship. It must follow the
	 * rows, and only the rows.
	 */
	public function test_the_panel_is_drawn_for_a_permit_only_line_that_is_not_blocked(): void {
		$vm = ConsoleData::ship_restriction( $this->restriction() );
		$this->assertSame( 'no', $vm['checked_blocked'] );
		$this->assertTrue( $vm['has_notices'], 'a permit notice is still something to draw' );
	}

	/** Same trap for the county-only line: unconfirmed rows are worth a panel. */
	public function test_the_panel_is_drawn_for_an_unconfirmed_county_row_alone(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction(
				array(
					'county_uncertain' => true,
					'matches'          => array(),
					'uncertain'        => array( $this->match( array( 'level' => 'county' ) ) ),
				)
			)
		);
		$this->assertSame( 'no', $vm['checked_blocked'] );
		$this->assertTrue( $vm['has_notices'] );
	}

	/** The permit family is amber-toned and never dressed up as a block. */
	public function test_a_permit_code_is_toned_permit_not_blocked(): void {
		$vm = ConsoleData::ship_restriction( $this->restriction() );
		$this->assertSame( 'permit', $vm['notices'][0]['tone'] );
		$this->assertFalse( $vm['notices'][0]['blocks'] );
	}

	/** Y/F/A/L are the ones that actually stop a drop-ship. */
	public function test_a_blocking_code_is_toned_blocked(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction(
				array(
					'blocked_dropship' => true,
					'codes'            => array( 'F' ),
					'matches'          => array(
						$this->match(
							array(
								'code'            => 'F',
								'blocks_dropship' => true,
								'level'           => 'city',
								'municipality'    => 'CHICAGO HEIGHTS',
								'state'           => 'IL',
								'text'            => 'RSR will not drop-ship this item to Chicago Heights, IL.',
							)
						),
					),
				)
			)
		);

		$this->assertSame( 'yes', $vm['checked_blocked'] );
		$this->assertSame( 'blocked', $vm['notices'][0]['tone'] );
		$this->assertTrue( $vm['notices'][0]['blocks'] );
	}

	/**
	 * Tone is per ROW, from that row's own `blocks_dropship` — never from the
	 * line-level flag. A line blocked by an F can carry an H alongside it, and
	 * the H is still only a permit requirement. Collapsing the two would tell
	 * the operator the hi-capacity permit is why RSR refuses, which is false.
	 */
	public function test_a_permit_row_keeps_its_own_tone_on_a_line_that_is_blocked(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction(
				array(
					'blocked_dropship' => true,
					'codes'            => array( 'F', 'H' ),
					'matches'          => array(
						$this->match( array( 'code' => 'F', 'blocks_dropship' => true, 'text' => 'RSR will not drop-ship this item to CA.' ) ),
						$this->match( array( 'code' => 'H', 'blocks_dropship' => false, 'text' => 'Shipping this item to CA requires a high-capacity permit.' ) ),
					),
				)
			)
		);

		$this->assertSame( 'blocked', $vm['notices'][0]['tone'] );
		$this->assertSame( 'permit', $vm['notices'][1]['tone'], 'the H must not inherit the F\'s tone' );
	}

	// ------------------------------------------------------------ tone labels

	/**
	 * Every badge word is authored here, not in the renderer — the two families
	 * must not end up sharing one "⚠ restricted" template, and the only way to
	 * guarantee that is for the renderer to have no vocabulary of its own.
	 */
	public function test_the_blocking_badge_says_the_shipment_is_refused(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction( array( 'matches' => array( $this->match( array( 'code' => 'F', 'blocks_dropship' => true ) ) ) ) )
		);
		$this->assertSame( 'Won\'t drop-ship', $vm['notices'][0]['tone_label'] );
	}

	/**
	 * The permit badge must not mention shipping being refused — the item ships.
	 * This is the wording rule that makes the two families distinguishable at a
	 * glance, so it is asserted rather than left to review.
	 */
	public function test_the_permit_badge_never_claims_a_refusal(): void {
		$vm    = ConsoleData::ship_restriction( $this->restriction() );
		$label = $vm['notices'][0]['tone_label'];

		$this->assertSame( 'Permit required', $label );
		$this->assertStringNotContainsStringIgnoringCase( 'drop-ship', $label );
		$this->assertStringNotContainsStringIgnoringCase( 'blocked', $label );
		$this->assertStringNotContainsStringIgnoringCase( 'won\'t', $label );
	}

	public function test_an_undocumented_badge_says_so_rather_than_guessing(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction( array( 'matches' => array( $this->match( array( 'code' => 'Z', 'documented' => false ) ) ) ) )
		);
		$this->assertSame( 'Undocumented restriction code', $vm['notices'][0]['tone_label'] );
	}

	/**
	 * The few sentences this layer authors name the house whose feed answered,
	 * and fall back to "the distributor" rather than guessing one. No
	 * distributor name is hardcoded anywhere in the view model.
	 */
	public function test_authored_sentences_name_the_distributor_that_answered(): void {
		$vm = ConsoleData::ship_restriction( $this->restriction( array( 'blocked_dropship' => null ) ), 'Sports South' );
		$this->assertSame( 'Sports South', $vm['distributor'] );
		$this->assertStringStartsWith( "Sports South's shipping restrictions", $vm['unverified_text'] );

		$notice = ConsoleData::auto_dropship_notice( ConsoleData::NO, $vm );
		$this->assertStringContainsString( 'Sports South will not drop-ship', $notice['bar_text'] );
		$this->assertStringNotContainsString( 'RSR', $notice['bar_text'] . $vm['unverified_text'] );
	}

	public function test_an_unknown_house_reads_as_the_distributor_not_a_guess(): void {
		$vm = ConsoleData::ship_restriction( $this->restriction( array( 'blocked_dropship' => null ) ) );
		$this->assertSame( '', $vm['distributor'] );
		$this->assertStringStartsWith( "The distributor's shipping restrictions", $vm['unverified_text'] );

		$notice = ConsoleData::auto_dropship_notice( ConsoleData::NO, $vm );
		$this->assertStringStartsWith( 'The distributor will not drop-ship', $notice['bar_text'] );
	}

	public function test_an_unconfirmed_badge_says_it_is_unconfirmed(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction(
				array( 'matches' => array(), 'uncertain' => array( $this->match( array( 'level' => 'county' ) ) ) )
			)
		);
		$this->assertSame( 'Not confirmed', $vm['unconfirmed'][0]['tone_label'] );
	}

	// ------------------------------------------------- the "could not check" copy

	/**
	 * The null state gets a sentence saying we could not confirm — never one
	 * asserting the destination is clear, which we would not know.
	 */
	public function test_the_unverified_sentence_claims_no_clearance(): void {
		$vm = ConsoleData::ship_restriction( $this->restriction( array( 'blocked_dropship' => null, 'matches' => array() ) ) );

		$this->assertNotSame( '', $vm['unverified_text'] );
		$this->assertStringContainsStringIgnoringCase( 'not', $vm['unverified_text'] );
		$this->assertStringNotContainsStringIgnoringCase( 'no restrictions', $vm['unverified_text'] );
	}

	public function test_a_completed_check_carries_no_unverified_sentence(): void {
		$vm = ConsoleData::ship_restriction( $this->restriction() );
		$this->assertSame( '', $vm['unverified_text'] );
	}

	// ------------------------------------------------- the auto-drop-ship notice

	/**
	 * The action bar names WHY the direct lane is refused, in the POS's words —
	 * "restricted" tells an operator nothing they can act on. The headline is
	 * the POS's own line-level sentence, so it wins when present.
	 */
	public function test_the_bar_reason_prefers_the_pos_headline(): void {
		$notice = ConsoleData::auto_dropship_notice(
			ConsoleData::NO,
			ConsoleData::ship_restriction(
				$this->restriction(
					array(
						'blocked_dropship' => true,
						'headline'         => 'RSR will not drop-ship this item to Chicago Heights, IL.',
						'matches'          => array( $this->match( array( 'code' => 'F', 'blocks_dropship' => true, 'text' => 'other wording' ) ) ),
					)
				)
			)
		);
		$this->assertSame( 'RSR will not drop-ship this item to Chicago Heights, IL.', $notice['bar_text'] );
	}

	public function test_the_bar_reason_falls_back_to_the_blocking_row(): void {
		$notice = ConsoleData::auto_dropship_notice(
			ConsoleData::NO,
			ConsoleData::ship_restriction(
				$this->restriction(
					array(
						'blocked_dropship' => true,
						'headline'         => '',
						'matches'          => array( $this->match( array( 'code' => 'Y', 'blocks_dropship' => true, 'state' => 'NY', 'text' => 'RSR will not ship this item to New York City, NY at all.' ) ) ),
					)
				)
			)
		);
		$this->assertSame( 'RSR will not ship this item to New York City, NY at all.', $notice['bar_text'] );
	}

	/**
	 * A permit row is never the reason the direct lane is refused — it isn't one.
	 * Quoting "requires an assault-weapon permit" beside a disabled Create button
	 * would send the operator to chase a permit that was never the blocker.
	 */
	public function test_a_permit_row_is_never_quoted_as_the_bar_reason(): void {
		$notice = ConsoleData::auto_dropship_notice(
			ConsoleData::NO,
			ConsoleData::ship_restriction(
				$this->restriction(
					array(
						'blocked_dropship' => true,
						'headline'         => '',
						'matches'          => array(
							$this->match( array( 'code' => 'S', 'blocks_dropship' => false, 'text' => 'Shipping this item to CA requires an assault-weapon permit.' ) ),
							$this->match( array( 'code' => 'F', 'blocks_dropship' => true, 'text' => 'RSR will not drop-ship this item to CA.' ) ),
						),
					)
				)
			)
		);
		$this->assertSame( 'RSR will not drop-ship this item to CA.', $notice['bar_text'] );
	}

	/** With nothing quotable it still says something specific, never "restricted". */
	public function test_the_bar_reason_never_degrades_to_the_word_restricted(): void {
		$notice = ConsoleData::auto_dropship_notice( ConsoleData::NO, ConsoleData::ship_restriction( array() ) );
		$this->assertNotSame( '', $notice['bar_text'] );
		$this->assertStringContainsStringIgnoringCase( 'drop-ship', $notice['bar_text'] );
	}

	public function test_a_permitted_auto_dropship_says_nothing(): void {
		$notice = ConsoleData::auto_dropship_notice( ConsoleData::YES );
		$this->assertSame( '', $notice['bar_text'] );
	}

	/**
	 * Silence from a POS that predates the field is not a refusal. Speaking here
	 * would put a "won't drop-ship" banner on every line of an un-upgraded POS.
	 */
	public function test_an_unknown_auto_dropship_says_nothing(): void {
		$notice = ConsoleData::auto_dropship_notice( ConsoleData::UNKNOWN );
		$this->assertSame( '', $notice['bar_text'] );
	}

	// --------------------------------------------------------- verbatim copy

	/**
	 * The POS authored both families' sentences precisely because they must read
	 * differently. WP relays them; it never composes its own.
	 */
	public function test_the_pos_sentence_is_relayed_untouched(): void {
		$sentence = 'Shipping this item to NY requires a short-barrel permit.';
		$vm       = ConsoleData::ship_restriction(
			$this->restriction( array( 'matches' => array( $this->match( array( 'code' => 'R', 'text' => $sentence ) ) ) ) )
		);
		$this->assertSame( $sentence, $vm['notices'][0]['text'] );
	}

	// -------------------------------------------------- level and place labels

	public function test_each_level_gets_its_own_human_label(): void {
		foreach ( array( 'city' => 'City', 'county' => 'County', 'state' => 'State' ) as $level => $label ) {
			$vm = ConsoleData::ship_restriction(
				$this->restriction( array( 'matches' => array( $this->match( array( 'level' => $level ) ) ) ) )
			);
			$this->assertSame( $label, $vm['notices'][0]['level_label'], $level );
		}
	}

	/** "ALL" is RSR's whole-state marker, not a town called ALL. */
	public function test_a_whole_state_row_is_placed_by_state_alone(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction( array( 'matches' => array( $this->match( array( 'municipality' => 'ALL', 'state' => 'CA' ) ) ) ) )
		);
		$this->assertSame( 'CA', $vm['notices'][0]['place'] );
	}

	public function test_a_municipal_row_is_placed_by_town_and_state(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction(
				array( 'matches' => array( $this->match( array( 'level' => 'city', 'municipality' => 'CHICAGO HEIGHTS', 'state' => 'IL' ) ) ) )
			)
		);
		$this->assertSame( 'CHICAGO HEIGHTS, IL', $vm['notices'][0]['place'] );
	}

	// ------------------------------------------------------ the county third state

	/**
	 * Woo orders carry no county, so a county-level row is neither a hit nor a
	 * miss. It must reach the screen as its own thing — not merged into the
	 * confirmed notices, and not dropped.
	 */
	public function test_a_county_row_is_kept_apart_from_the_confirmed_notices(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction(
				array(
					'county_uncertain' => true,
					'matches'          => array(),
					'uncertain'        => array(
						$this->match(
							array(
								'level' => 'county',
								'code'  => 'F',
								'blocks_dropship' => true,
								'municipality'    => 'COOK',
								'state'           => 'IL',
								'text'            => 'IL has county-level restrictions on this item; the destination county was not confirmed.',
							)
						),
					),
				)
			)
		);

		$this->assertCount( 0, $vm['notices'], 'an unconfirmed county row is not a confirmed hit' );
		$this->assertCount( 1, $vm['unconfirmed'] );
		$this->assertTrue( $vm['county_uncertain'] );
		$this->assertTrue( $vm['unconfirmed'][0]['uncertain'] );
	}

	/**
	 * An unconfirmed row must not borrow the confirmed tones — showing a county
	 * row in the same red as a confirmed block asserts a hit we cannot prove.
	 */
	public function test_an_unconfirmed_row_is_toned_uncertain_whatever_its_code(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction(
				array(
					'county_uncertain' => true,
					'matches'          => array(),
					'uncertain'        => array( $this->match( array( 'level' => 'county', 'code' => 'Y', 'blocks_dropship' => true ) ) ),
				)
			)
		);
		$this->assertSame( 'uncertain', $vm['unconfirmed'][0]['tone'] );
	}

	// ----------------------------------------------------------- unknown codes

	/**
	 * The documented set is currently all eight, so this branch is dormant — it
	 * exists because RSR has already revised the layout doc once. A ninth code
	 * must arrive as "we cannot read this", never as "nothing to see".
	 */
	public function test_an_undocumented_code_is_named_not_interpreted(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction(
				array(
					'blocked_dropship' => true,
					'codes'            => array(),
					'unknown_codes'    => array( 'Z' ),
					'matches'          => array(
						$this->match(
							array(
								'code'            => 'Z',
								'documented'      => false,
								'blocks_dropship' => true,
								'text'            => 'RSR reports an undocumented restriction code (Z) for CA.',
							)
						),
					),
				)
			)
		);

		$this->assertSame( 'unknown', $vm['notices'][0]['tone'] );
		$this->assertFalse( $vm['notices'][0]['documented'] );
		$this->assertSame( 'RSR reports an undocumented restriction code (Z) for CA.', $vm['notices'][0]['text'] );
		$this->assertSame( array( 'Z' ), $vm['unknown_codes'] );
	}

	// ------------------------------------------------------- the null third state

	/**
	 * `blocked_dropship: null` means the check did not complete — no state, no
	 * RSR sku, or the read failed. The contract is explicit that this may not be
	 * painted as a clean bill of health.
	 */
	public function test_an_unrun_check_reads_unknown_not_clear(): void {
		$vm = ConsoleData::ship_restriction( $this->restriction( array( 'blocked_dropship' => null, 'matches' => array() ) ) );
		$this->assertSame( 'unknown', $vm['checked_blocked'] );
		$this->assertTrue( $vm['unverified'], 'the screen must say it could not be confirmed' );
	}

	public function test_a_completed_clean_check_is_not_flagged_unverified(): void {
		$vm = ConsoleData::ship_restriction( $this->restriction( array( 'blocked_dropship' => false, 'matches' => array() ) ) );
		$this->assertFalse( $vm['unverified'] );
		$this->assertFalse( $vm['has_notices'] );
	}

	/**
	 * A POS that predates the feature sends no `ship_restriction` at all. That is
	 * a third thing again — not "clear", and not a restriction we can describe.
	 */
	public function test_a_missing_structure_is_unknown_and_silent(): void {
		$vm = ConsoleData::ship_restriction( array() );
		$this->assertSame( 'unknown', $vm['checked_blocked'] );
		$this->assertSame( array(), $vm['notices'] );
		$this->assertFalse( $vm['has_notices'] );
	}

	// ------------------------------------------------------------- the headline

	public function test_an_empty_headline_means_no_banner(): void {
		$vm = ConsoleData::ship_restriction( $this->restriction( array( 'headline' => '' ) ) );
		$this->assertSame( '', $vm['headline'] );
	}

	public function test_a_headline_is_relayed_verbatim(): void {
		$line = 'RSR will not drop-ship this item to Chicago Heights, IL.';
		$vm   = ConsoleData::ship_restriction( $this->restriction( array( 'headline' => $line ) ) );
		$this->assertSame( $line, $vm['headline'] );
	}

	// ------------------------------------------------------------- malformed input

	/** A row that lost its shape is skipped, not fatal — the panel stays up. */
	public function test_a_non_array_row_is_skipped(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction( array( 'matches' => array( 'nonsense', $this->match() ) ) )
		);
		$this->assertCount( 1, $vm['notices'] );
	}

	/**
	 * A row with no sentence still carries a code and a place, and those are
	 * worth showing — but we do not invent the sentence RSR did not send.
	 */
	public function test_a_row_without_copy_keeps_its_code_and_place(): void {
		$vm = ConsoleData::ship_restriction(
			$this->restriction( array( 'matches' => array( $this->match( array( 'text' => '' ) ) ) ) )
		);
		$this->assertCount( 1, $vm['notices'] );
		$this->assertSame( '', $vm['notices'][0]['text'] );
		$this->assertSame( 'S', $vm['notices'][0]['code'] );
		$this->assertSame( 'CA', $vm['notices'][0]['place'] );
	}
}
