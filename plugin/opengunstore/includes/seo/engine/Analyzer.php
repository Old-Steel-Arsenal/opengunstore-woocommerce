<?php
/**
 * Pure SEO content analyzer. Given plain title/description/content/keyword
 * strings it returns a 0–100 score and a list of human-readable checks.
 * No WordPress calls — the post/product fetch wrapper lives elsewhere.
 *
 * @package FflCore\SEO
 */

declare( strict_types=1 );

namespace FflCore\SEO;

defined( 'ABSPATH' ) || exit;

final class Analyzer {

	/**
	 * @param array{title?:string,description?:string,content?:string,focus_keyword?:string,url?:string} $in
	 * @return array{score:int,checks:array<int,array{id:string,label:string,status:string,info:string}>}
	 */
	public static function analyze( array $in ): array {
		$title = trim( (string) ( $in['title'] ?? '' ) );
		$desc  = trim( (string) ( $in['description'] ?? '' ) );
		$body  = trim( (string) ( $in['content'] ?? '' ) );
		$kw    = trim( mb_strtolower( (string) ( $in['focus_keyword'] ?? '' ) ) );
		$url   = mb_strtolower( (string) ( $in['url'] ?? '' ) );

		$words = $body === '' ? 0 : count( preg_split( '/\s+/u', $body ) ?: array() );
		$has   = static fn( string $h, string $n ): bool => $n !== '' && mb_stripos( $h, $n ) !== false;

		$checks = array();
		$add    = static function ( string $id, string $label, string $status, string $info ) use ( &$checks ): void {
			$checks[] = compact( 'id', 'label', 'status', 'info' );
		};

		$add( 'title_present', 'Title set', $title !== '' ? 'good' : 'bad',
			$title !== '' ? 'SEO title is set.' : 'No SEO title.' );
		$tl = mb_strlen( $title );
		$add( 'title_length', 'Title length',
			( $tl >= 30 && $tl <= 60 ) ? 'good' : ( ( $tl > 0 && $tl < 70 ) ? 'warn' : 'bad' ),
			"Title is {$tl} chars (aim 30–60)." );

		$add( 'description_present', 'Meta description set', $desc !== '' ? 'good' : 'bad',
			$desc !== '' ? 'Meta description is set.' : 'No meta description.' );
		$dl = mb_strlen( $desc );
		$add( 'description_length', 'Description length',
			( $dl >= 120 && $dl <= 160 ) ? 'good' : ( ( $dl > 0 && $dl <= 170 ) ? 'warn' : 'bad' ),
			"Description is {$dl} chars (aim 120–160)." );

		$add( 'content_length', 'Content length',
			$words >= 300 ? 'good' : ( $words >= 120 ? 'warn' : 'bad' ),
			"Content has {$words} words (aim 300+)." );

		if ( $kw !== '' ) {
			$add( 'keyword_in_title', 'Keyword in title', $has( $title, $kw ) ? 'good' : 'warn',
				$has( $title, $kw ) ? 'Focus keyword is in the title.' : 'Focus keyword missing from title.' );
			$add( 'keyword_in_description', 'Keyword in description', $has( $desc, $kw ) ? 'good' : 'warn',
				$has( $desc, $kw ) ? 'Focus keyword is in the description.' : 'Focus keyword missing from description.' );
			$add( 'keyword_in_content', 'Keyword in content', $has( $body, $kw ) ? 'good' : 'warn',
				$has( $body, $kw ) ? 'Focus keyword appears in content.' : 'Focus keyword missing from content.' );
			$add( 'keyword_in_url', 'Keyword in URL', ( $url === '' || $has( $url, str_replace( ' ', '-', $kw ) ) ) ? 'good' : 'warn',
				'Focus keyword in the URL slug.' );
		} else {
			$add( 'focus_keyword', 'Focus keyword set', 'warn', 'No focus keyword chosen.' );
		}

		// Score: weighted average of checks (good=1, ok=.7, warn=.5, bad=0).
		$map   = array( 'good' => 1.0, 'ok' => 0.7, 'warn' => 0.5, 'bad' => 0.0 );
		$sum   = 0.0;
		foreach ( $checks as $c ) {
			$sum += $map[ $c['status'] ] ?? 0.0;
		}
		$score = (int) round( ( $sum / max( 1, count( $checks ) ) ) * 100 );

		return array( 'score' => $score, 'checks' => $checks );
	}
}
