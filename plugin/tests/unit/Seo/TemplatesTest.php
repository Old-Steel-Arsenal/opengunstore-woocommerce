<?php
declare( strict_types=1 );

use FflCore\SEO\Templates;
use PHPUnit\Framework\TestCase;

final class TemplatesTest extends TestCase {

	public function test_replaces_known_tokens(): void {
		$out = Templates::render( '%title% %sep% %sitename%', [
			'title'    => 'M44',
			'sep'      => '·',
			'sitename' => 'OSA',
		] );
		$this->assertSame( 'M44 · OSA', $out );
	}

	public function test_drops_unknown_tokens_and_cleans_separators(): void {
		// %category% missing -> token removed, leftover " ·  · " collapsed.
		$out = Templates::render( '%title% %sep% %category% %sep% %sitename%', [
			'title'    => 'M44',
			'sep'      => '·',
			'sitename' => 'OSA',
		] );
		$this->assertSame( 'M44 · OSA', $out );
	}

	public function test_trims_leading_trailing_separator_and_space(): void {
		$out = Templates::render( '%category% %sep% %title%', [
			'title' => 'M44',
			'sep'   => '·',
		] );
		$this->assertSame( 'M44', $out );
	}

	public function test_returns_empty_string_when_nothing_resolves(): void {
		$this->assertSame( '', Templates::render( '%category% %sep% %term%', [ 'sep' => '·' ] ) );
	}
}
