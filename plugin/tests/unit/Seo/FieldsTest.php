<?php
declare( strict_types=1 );
use FflCore\SEO\Fields;
use PHPUnit\Framework\TestCase;

final class FieldsTest extends TestCase {
	public function test_product_drops_unknown_keys(): void {
		$out = Fields::sanitize_product( array( 'name' => 'X15', 'price' => '999', 'evil' => '1' ) );
		$this->assertSame( array( 'name' => 'X15' ), $out );
	}
	public function test_slug_is_slugified(): void {
		$out = Fields::sanitize_product( array( 'slug' => 'Mosin Nagant M44!' ) );
		$this->assertSame( 'mosin-nagant-m44', $out['slug'] );
	}
	public function test_description_strips_disallowed_html(): void {
		$out = Fields::sanitize_product( array( 'description' => '<p>Hi</p><script>x()</script>' ) );
		$this->assertStringNotContainsString( '<script', $out['description'] );
		$this->assertStringContainsString( '<p>Hi</p>', $out['description'] );
	}
	public function test_description_strips_attributes_from_allowed_tags(): void {
		$out = Fields::sanitize_product( array( 'description' => '<strong onmouseover="alert(1)">x</strong>' ) );
		$this->assertStringNotContainsString( 'onmouseover', $out['description'] );
		$this->assertStringContainsString( '<strong>x</strong>', $out['description'] );
	}
	public function test_meta_robots_coerced(): void {
		$out = Fields::sanitize_meta( array( 'robots_noindex' => 'yes', 'schema_type' => 'Product', 'nope' => 'x' ) );
		$this->assertSame( '1', $out['robots_noindex'] );
		$this->assertSame( 'Product', $out['schema_type'] );
		$this->assertArrayNotHasKey( 'nope', $out );
	}
}
