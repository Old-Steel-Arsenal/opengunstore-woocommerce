<?php
declare( strict_types=1 );

use FflCore\SEO\Analyzer;
use PHPUnit\Framework\TestCase;

final class AnalyzerTest extends TestCase {

	public function test_empty_input_scores_low_and_flags_missing(): void {
		$r = Analyzer::analyze( array() );
		$this->assertLessThan( 40, $r['score'] );
		$ids = array_column( $r['checks'], 'status', 'id' );
		$this->assertSame( 'bad', $ids['title_present'] );
		$this->assertSame( 'bad', $ids['description_present'] );
	}

	public function test_good_content_scores_high(): void {
		$r = Analyzer::analyze( array(
			'title'         => 'Mosin Nagant M44 7.62x54R Surplus Carbine for Sale',
			'description'   => 'Buy a hand-graded Mosin Nagant M44 7.62x54R surplus carbine, bench-inspected and shipped to your FFL.',
			'content'       => str_repeat( 'The Mosin Nagant M44 carbine is a WWII surplus rifle in 7.62x54R. ', 30 ),
			'focus_keyword' => 'Mosin Nagant M44',
		) );
		$this->assertGreaterThanOrEqual( 70, $r['score'] );
		$statuses = array_column( $r['checks'], 'status', 'id' );
		$this->assertSame( 'good', $statuses['keyword_in_title'] );
	}

	public function test_title_length_bounds(): void {
		$short = Analyzer::analyze( array( 'title' => 'M44' ) );
		$st    = array_column( $short['checks'], 'status', 'id' );
		$this->assertContains( $st['title_length'], array( 'warn', 'bad' ) );

		$ok = Analyzer::analyze( array( 'title' => 'Mosin Nagant M44 7.62x54R Surplus Carbine for Sale' ) );
		$ok = array_column( $ok['checks'], 'status', 'id' );
		$this->assertSame( 'good', $ok['title_length'] );
	}
}
