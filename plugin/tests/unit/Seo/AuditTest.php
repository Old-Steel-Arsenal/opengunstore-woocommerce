<?php
declare( strict_types=1 );
use FflCore\SEO\Audit;
use PHPUnit\Framework\TestCase;

final class AuditTest extends TestCase {
	public function test_flags_missing_description_and_title_high(): void {
		$i = Audit::issues( array( 'id' => 1, 'title' => '', 'seo_title' => '', 'description' => '', 'seo_description' => '', 'focus_keyword' => '', 'content' => '', 'noindex' => false ) );
		$codes = array_column( $i, 'severity', 'code' );
		$this->assertSame( 'high', $codes['missing_description'] );
		$this->assertSame( 'high', $codes['missing_title'] );
	}
	public function test_clean_entity_has_no_high_issues(): void {
		$i = Audit::issues( array(
			'id' => 1, 'title' => 'Mosin Nagant M44 7.62x54R Surplus Carbine', 'seo_title' => '',
			'description' => '', 'seo_description' => 'A hand-graded Mosin Nagant M44 surplus carbine in 7.62x54R, bench-inspected and shipped to your FFL nationwide today.',
			'focus_keyword' => 'Mosin Nagant M44', 'content' => str_repeat( 'word ', 200 ), 'noindex' => false,
		) );
		$highs = array_filter( $i, static fn( $x ) => 'high' === $x['severity'] );
		$this->assertCount( 0, $highs );
	}

	/**
	 * Lengths are measured on what a reader SEES, not on the entity-encoded
	 * string WordPress hands us (§D / D-1b).
	 *
	 * "&#038;" is one visible character and six raw ones. This title is 57
	 * visible characters — comfortably inside the 60 cap — but measured raw it
	 * came to 62 and was flagged too-long, so anyone trimming to clear the
	 * warning deleted real words for nothing.
	 */
	public function test_entity_encoded_title_is_measured_by_visible_length(): void {
		$title = 'Mosin-Nagant M39 &#038; M91/30 Surplus Rifles, Graded for Sale';

		// The fixture only proves anything if it straddles the cap: inside it
		// when decoded, outside it when measured raw.
		$this->assertSame( 57, mb_strlen( html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), 'fixture sanity: 57 visible characters, inside the 60 cap' );
		$this->assertSame( 62, mb_strlen( $title ), 'fixture sanity: 62 raw characters — the old measurement, outside the cap' );

		$codes = array_column(
			Audit::issues( array( 'id' => 1, 'title' => $title, 'seo_title' => '', 'description' => 'x', 'seo_description' => '', 'focus_keyword' => 'sig p226', 'content' => '', 'noindex' => false ) ),
			'code'
		);

		$this->assertNotContains( 'title_too_long', $codes, 'a 57-character title must not be flagged because of an encoded ampersand' );
	}

	/**
	 * thin_content must be measured on RENDERED text, not on block markup
	 * (§D / D-6).
	 *
	 * A block-built hub page stores most of its words inside dynamic blocks —
	 * self-closing comments whose text lives in JSON attributes. strip_tags()
	 * deletes comments wholesale, so feeding raw post_content here counts only
	 * the static paragraphs and flags a substantial page as thin. Measured on
	 * the SKS hub: 136 words raw against 309 rendered. Service::readable_content()
	 * now runs do_blocks() first; this pins the contract that check depends on.
	 */
	public function test_thin_content_is_measured_on_rendered_text_not_block_markup(): void {
		$prose = str_repeat( 'surplus rifle graded and photographed individually ', 30 ); // 210 words

		$as_block_markup = '<!-- wp:osa/model-faq {"items":[{"q":"' . $prose . '"}]} /-->';
		$as_rendered     = $prose;

		$flagged = static fn( string $content ): bool => in_array(
			'thin_content',
			array_column(
				Audit::issues( array( 'id' => 1, 'title' => 't', 'seo_title' => '', 'description' => 'd', 'seo_description' => '', 'focus_keyword' => 'k', 'content' => $content, 'noindex' => false ) ),
				'code'
			),
			true
		);

		// What the OLD extraction handed in. strip_tags() stands in for
		// wp_strip_all_tags() (unstubbed in this WP-free suite); both delete HTML
		// comments outright, which is the whole mechanism.
		$stripped = strip_tags( $as_block_markup );
		$this->assertSame( '', trim( $stripped ), 'the entire page collapses to nothing once its block comments are stripped' );
		$this->assertTrue( $flagged( $stripped ), 'block markup alone reads as thin — this is the false positive' );
		// What readable_content() hands in now.
		$this->assertFalse( $flagged( $as_rendered ), 'the same page, rendered, is nowhere near thin' );
	}

	/** The cap itself still bites — decoding must not turn the check off. */
	public function test_genuinely_long_title_is_still_flagged(): void {
		$codes = array_column(
			Audit::issues( array( 'id' => 1, 'title' => str_repeat( 'a', 61 ), 'seo_title' => '', 'description' => 'x', 'seo_description' => '', 'focus_keyword' => 'x', 'content' => '', 'noindex' => false ) ),
			'code'
		);

		$this->assertContains( 'title_too_long', $codes );
	}
}
