<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

// Capture shim: records what ffl_seo_register_abilities() hands to core.
if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( string $name, array $args ) {
		$GLOBALS['__ffl_test_abilities'][ $name ] = $args;
		return true;
	}
}

require_once dirname( __DIR__, 3 ) . '/opengunstore/includes/seo/abilities/register.php';

/**
 * osa-seo/* input schemas vs. how core WP_Ability treats them.
 *
 * - REST GET cannot send an empty object, so a bare call arrives as null input.
 *   WP_Ability::normalize_input() swaps in the schema's TOP-LEVEL `default`
 *   only if one exists; otherwise validation fails with 400 "input is not of
 *   type object". So every ability whose properties are all optional must carry
 *   `default => array()` (a PHP array, so `array $input` callbacks accept it).
 * - Abilities with required properties must NOT get a default: a bare call
 *   should keep failing validation ("id is a required property of input").
 * - No stdClass anywhere: core's rest_validate_object_value_from_schema() does
 *   array access on `properties` and fatals on an object.
 *
 * The end-to-end REST behaviour against real WordPress core is checked by
 * tests/live/seo-abilities-rest.php (wp eval-file).
 */
final class AbilitySchemaTest extends TestCase {

	private static array $abilities;

	public static function setUpBeforeClass(): void {
		$GLOBALS['__ffl_test_abilities'] = array();
		\FflCore\SEO\Abilities\ffl_seo_register_abilities();
		self::$abilities = $GLOBALS['__ffl_test_abilities'];
		unset( $GLOBALS['__ffl_test_abilities'] );
	}

	public function test_registers_the_full_osa_seo_set(): void {
		$this->assertCount( 12, self::$abilities );
		foreach ( array_keys( self::$abilities ) as $name ) {
			$this->assertStringStartsWith( 'osa-seo/', $name );
		}
	}

	public function test_all_optional_abilities_default_to_empty_array(): void {
		$optional = array();
		foreach ( self::$abilities as $name => $args ) {
			$schema = $args['input_schema'];
			if ( empty( $schema['required'] ) ) {
				$optional[] = $name;
				$this->assertArrayHasKey( 'default', $schema, $name );
				$this->assertSame( array(), $schema['default'], $name );
			}
		}
		sort( $optional );
		$this->assertSame(
			array( 'osa-seo/audit-site', 'osa-seo/get-settings', 'osa-seo/list-products' ),
			$optional
		);
	}

	public function test_abilities_with_required_input_have_no_default(): void {
		foreach ( self::$abilities as $name => $args ) {
			$schema = $args['input_schema'];
			if ( ! empty( $schema['required'] ) ) {
				$this->assertArrayNotHasKey( 'default', $schema, $name );
			}
		}
	}

	public function test_schemas_contain_no_objects(): void {
		foreach ( self::$abilities as $name => $args ) {
			$walk = static function ( $node ) use ( &$walk, $name ): void {
				if ( is_object( $node ) ) {
					throw new \RuntimeException( "$name input_schema contains an object" );
				}
				if ( is_array( $node ) ) {
					array_walk( $node, $walk );
				}
			};
			$walk( $args['input_schema'] );
			$this->addToAssertionCount( 1 );
		}
	}

	public function test_schemas_encode_as_json_object_schemas(): void {
		foreach ( self::$abilities as $name => $args ) {
			$json = json_decode( (string) json_encode( $args['input_schema'] ) );
			$this->assertIsObject( $json, $name );
			$this->assertSame( 'object', $json->type, $name );
			if ( isset( $json->properties ) ) {
				$this->assertIsObject( $json->properties, "$name properties must encode as {}" );
			}
		}
	}

	/**
	 * The MCP adapter's AbilityArgumentNormalizer maps `{}` to null when the
	 * schema has a top-level default, then calls check_permissions(null)
	 * without normalize_input(). The permission callbacks of defaulted
	 * abilities must therefore accept both null and the default.
	 */
	public function test_defaulted_permission_callbacks_accept_null_and_default(): void {
		$GLOBALS['__ffl_test_caps'] = array( 'manage_options' => true, 'edit_products' => true );
		try {
			foreach ( array( 'osa-seo/get-settings', 'osa-seo/list-products', 'osa-seo/audit-site' ) as $name ) {
				$args = self::$abilities[ $name ];
				$this->assertTrue( ( $args['permission_callback'] )( null ), "$name null" );
				$this->assertTrue( ( $args['permission_callback'] )( $args['input_schema']['default'] ), "$name default" );
			}
			$GLOBALS['__ffl_test_caps'] = array();
			foreach ( array( 'osa-seo/get-settings', 'osa-seo/list-products', 'osa-seo/audit-site' ) as $name ) {
				$this->assertFalse( ( self::$abilities[ $name ]['permission_callback'] )( null ), "$name without caps" );
			}
		} finally {
			unset( $GLOBALS['__ffl_test_caps'] );
		}
	}
}
