<?php
/**
 * A module can be switched off, and `seo` / `filter` are then not even loaded.
 * So code outside a module may only name that module's classes, functions and
 * constants behind a guard. This test reads every plugin file and fails on a
 * reference that crosses a module boundary without one.
 *
 * Allowed:
 *   - anything → core;
 *   - the pairs in ALLOWED (the target is always loaded, only unregistered);
 *   - a reference whose enclosing function first checks class_exists() /
 *     function_exists() / defined() for that symbol, or Plugin::on() for its
 *     module.
 *
 * To fix a failure: move the shared code into core, or add the guard. Do not add
 * `seo` or `filter` to ALLOWED — their files are absent when they are off.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

namespace FflCore\Tests\Unit;

use FflCore\Tests\ModuleMap;
use PHPUnit\Framework\TestCase;

final class ModuleBoundaryTest extends TestCase {

	/** from => modules it may use unguarded. */
	private const ALLOWED = array(
		'dropship'      => array( 'tracking' ),
		'map'           => array( 'dropship' ),
		// The marketing files load as one set (all, or none while the companion
		// plugin is active), so their helpers are there for each other.
		'ga4'           => array( 'map' ),
		'back_in_stock' => array( 'new_arrivals', 'map' ),
		'capture'       => array( 'new_arrivals', 'crm_buyers' ),
		'new_arrivals'  => array( 'capture', 'crm_buyers', 'map' ),
		'crm_buyers'    => array( 'capture' ),
	);

	public function test_allow_list_never_names_an_unloaded_module(): void {
		foreach ( self::ALLOWED as $targets ) {
			$this->assertNotContains( 'seo', $targets );
			$this->assertNotContains( 'filter', $targets );
		}
	}

	/** The boot table decides what a switch turns off; the map decides what the tests check. */
	public function test_the_boot_table_and_the_module_map_agree(): void {
		$this->assertSame( array_keys( \FflCore\Plugin::MODULES ), array_keys( ModuleMap::PATHS ) );

		$classes = ModuleMap::classes();
		foreach ( ( new \ReflectionClassConstant( \FflCore\Plugin::class, 'STEPS' ) )->getValue() as list( $module, $file, $run ) ) {
			$module = '' === $module ? 'core' : $module;
			if ( '' !== $file ) {
				$this->assertFileExists( ModuleMap::ROOT . $file );
				$this->assertSame( $module, ModuleMap::of( $file ), "{$file} is booted as {$module}" );
			}
			if ( str_starts_with( $run, '\\' ) ) {
				$this->assertMatchesRegularExpression( '/^function ' . preg_quote( substr( $run, 1 ), '/' ) . '\(/m', (string) file_get_contents( ModuleMap::ROOT . $file ), "{$run} is not declared in {$file}" );
			} elseif ( '' !== $run && ! str_starts_with( $run, 'Plugin::' ) ) {
				$class = strtolower( 'FflCore\\' . ( strstr( $run, '::', true ) ?: $run ) );
				$this->assertSame( $module, $classes[ $class ] ?? null, "{$run} is booted as {$module}" );
			}
		}
	}

	public function test_no_unguarded_reference_crosses_a_module_boundary(): void {
		$tokens  = array();
		$symbols = array(); // lower-case name => module that defines it.
		foreach ( ModuleMap::files() as $file ) {
			$tokens[ $file ] = token_get_all( (string) file_get_contents( ModuleMap::ROOT . $file ) );
			foreach ( self::declared( $tokens[ $file ] ) as $name ) {
				$symbols[ $name ] = ModuleMap::of( $file );
			}
		}
		$this->assertArrayHasKey( 'fflcore\\seo\\frontend\\schema', $symbols, 'The scan found no SEO classes: the declaration reader is broken.' );
		$this->assertArrayHasKey( 'fcpf_axes', $symbols, 'The scan found no filter functions: the declaration reader is broken.' );
		$this->assertSame( 'filter', $symbols['fcpf_pa_caliber'] ?? null, 'The scan missed a top-level const.' );

		$found = array();
		foreach ( $tokens as $file => $list ) {
			$from = ModuleMap::of( $file );
			foreach ( self::references( $list ) as $ref ) {
				$to = $symbols[ $ref['name'] ] ?? 'core';
				if ( 'core' === $to || $to === $from || in_array( $to, self::ALLOWED[ $from ] ?? array(), true ) ) {
					continue;
				}
				if ( self::guarded( $ref['before'], $ref['name'], $to ) ) {
					continue;
				}
				$found[] = "{$file}:{$ref['line']} ({$from}) uses {$ref['name']} ({$to}) without a guard";
			}
		}

		$this->assertSame( array(), $found, "Unguarded cross-module references:\n" . implode( "\n", $found ) );
	}

	/**
	 * Classes, interfaces, traits, functions and constants (const or define())
	 * a file declares, lower-cased and fully qualified.
	 *
	 * @param array<int,mixed> $tokens
	 * @return array<int,string>
	 */
	private static function declared( array $tokens ): array {
		$names     = array();
		$namespace = '';
		$depth     = 0;
		$class_at  = null; // brace depth of the class body we are inside.
		$count     = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$t = $tokens[ $i ];
			if ( '{' === $t || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
				continue;
			}
			if ( '}' === $t ) {
				--$depth;
				if ( null !== $class_at && $depth < $class_at ) {
					$class_at = null;
				}
				continue;
			}
			if ( ! is_array( $t ) ) {
				continue;
			}
			if ( T_NAMESPACE === $t[0] ) {
				$next      = self::next( $tokens, $i );
				$namespace = is_array( $tokens[ $next ] ) && in_array( $tokens[ $next ][0], array( T_NAME_QUALIFIED, T_STRING ), true ) ? $tokens[ $next ][1] . '\\' : '';
			} elseif ( in_array( $t[0], array( T_CLASS, T_INTERFACE, T_TRAIT ), true ) && T_DOUBLE_COLON !== ( $tokens[ self::prev( $tokens, $i ) ][0] ?? null ) ) {
				$next = self::next( $tokens, $i );
				if ( is_array( $tokens[ $next ] ) && T_STRING === $tokens[ $next ][0] ) {
					$names[]  = strtolower( $namespace . $tokens[ $next ][1] );
					$class_at = $depth + 1;
				}
			} elseif ( T_FUNCTION === $t[0] && null === $class_at ) {
				$next = self::next( $tokens, $i );
				if ( is_array( $tokens[ $next ] ) && T_STRING === $tokens[ $next ][0] ) {
					$names[] = strtolower( $namespace . $tokens[ $next ][1] );
				}
			} elseif ( T_CONST === $t[0] && null === $class_at ) {
				$next = self::next( $tokens, $i );
				if ( is_array( $tokens[ $next ] ) && T_STRING === $tokens[ $next ][0] ) {
					$names[] = strtolower( $namespace . $tokens[ $next ][1] );
				}
			} elseif ( T_STRING === $t[0] && 'define' === strtolower( $t[1] ) ) {
				$arg = self::next( $tokens, self::next( $tokens, $i ) );
				if ( is_array( $tokens[ $arg ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $arg ][0] ) {
					$names[] = strtolower( trim( $tokens[ $arg ][1], '\'"' ) );
				}
			}
		}
		return $names;
	}

	/**
	 * Every name a file uses as a class, function or constant, resolved against
	 * its namespace and `use` imports, with the source of the enclosing function
	 * up to that point (where a guard has to be).
	 *
	 * @param array<int,mixed> $tokens
	 * @return array<int,array{name:string,line:int,before:string}>
	 */
	private static function references( array $tokens ): array {
		$refs      = array();
		$namespace = '';
		$uses      = array();
		$depth     = 0;
		$scope     = array(); // [ brace depth of an open function body, source so far ].
		$pending   = false;   // saw `function`, its body has not opened yet.
		$count     = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$t    = $tokens[ $i ];
			$text = is_array( $t ) ? $t[1] : $t;
			if ( $scope ) {
				$scope[0][1] .= $text;
			}
			if ( '{' === $t || ( is_array( $t ) && in_array( $t[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
				if ( $pending ) {
					$pending = false;
					// Only the outermost function is a scope: a guard there covers its closures.
					if ( ! $scope ) {
						$scope[] = array( $depth, '' );
					}
				}
				continue;
			}
			if ( '}' === $t ) {
				if ( $scope && $scope[0][0] === $depth ) {
					$scope = array();
				}
				--$depth;
				continue;
			}
			if ( ';' === $t ) {
				$pending = false; // an abstract or interface method.
				continue;
			}
			if ( ! is_array( $t ) ) {
				continue;
			}
			if ( T_FUNCTION === $t[0] || T_FN === $t[0] ) {
				$pending = T_FUNCTION === $t[0];
				continue;
			}
			if ( T_NAMESPACE === $t[0] ) {
				$next      = self::next( $tokens, $i );
				$namespace = is_array( $tokens[ $next ] ) && in_array( $tokens[ $next ][0], array( T_NAME_QUALIFIED, T_STRING ), true ) ? $tokens[ $next ][1] . '\\' : '';
				$i         = $next;
				continue;
			}
			if ( T_USE === $t[0] && 0 === $depth ) {
				$next = self::next( $tokens, $i );
				if ( is_array( $tokens[ $next ] ) && in_array( $tokens[ $next ][0], array( T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING ), true ) ) {
					$full  = ltrim( $tokens[ $next ][1], '\\' );
					$alias = substr( (string) strrchr( '\\' . $full, '\\' ), 1 );
					$after = self::next( $tokens, $next );
					if ( is_array( $tokens[ $after ] ) && T_AS === $tokens[ $after ][0] ) {
						$alias = $tokens[ self::next( $tokens, $after ) ][1];
					}
					$uses[ strtolower( $alias ) ] = $full;
				}
				continue;
			}
			if ( ! in_array( $t[0], array( T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_STRING ), true ) ) {
				continue;
			}
			$prev = $tokens[ self::prev( $tokens, $i ) ] ?? null;
			if ( is_array( $prev ) && in_array( $prev[0], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_CLASS, T_INTERFACE, T_TRAIT, T_NAMESPACE ), true ) ) {
				continue; // a member, or a declaration.
			}
			$before = $scope ? $scope[0][1] : implode( '', array_map( static fn( $x ) => is_array( $x ) ? $x[1] : $x, array_slice( $tokens, 0, $i + 1 ) ) );
			foreach ( self::resolve( $t, $namespace, $uses ) as $name ) {
				$refs[] = array( 'name' => strtolower( $name ), 'line' => $t[2], 'before' => $before );
			}
		}
		return $refs;
	}

	/**
	 * The fully qualified names a name token can mean. An unqualified name in a
	 * namespace is tried both ways, as PHP does for functions and constants.
	 *
	 * @param array{0:int,1:string,2:int} $token
	 * @param array<string,string>        $uses
	 * @return array<int,string>
	 */
	private static function resolve( array $token, string $namespace, array $uses ): array {
		$name = $token[1];
		if ( T_NAME_FULLY_QUALIFIED === $token[0] ) {
			return array( substr( $name, 1 ) );
		}
		$first = strtolower( (string) strtok( $name, '\\' ) );
		if ( isset( $uses[ $first ] ) ) {
			return array( $uses[ $first ] . substr( $name, strlen( $first ) ) );
		}
		return T_STRING === $token[0] ? array( $namespace . $name, $name ) : array( $namespace . $name );
	}

	/** Is there a guard for this symbol, or for its module, in the source before it? */
	private static function guarded( string $before, string $name, string $module ): bool {
		$before = strtolower( $before );
		if ( preg_match( '/\bon\(\s*[\'"]' . preg_quote( $module, '/' ) . '[\'"]\s*\)/', $before ) ) {
			return true;
		}
		// class_exists( '\FflCore\SEO\Store' ), function_exists( 'fcpf_axes' ), defined( 'FCPF_URL' ).
		$quoted = str_replace( '\\\\', '\\\\{1,2}', preg_quote( $name, '/' ) );
		return 1 === preg_match( '/\b(class_exists|function_exists|defined|method_exists|is_callable)\(\s*[\'"]\\\\{0,2}' . $quoted . '[\'"]/', $before );
	}

	/** @param array<int,mixed> $tokens */
	private static function next( array $tokens, int $i ): int {
		do {
			++$i;
		} while ( isset( $tokens[ $i ] ) && is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) );
		return $i;
	}

	/** @param array<int,mixed> $tokens */
	private static function prev( array $tokens, int $i ): int {
		do {
			--$i;
		} while ( $i > 0 && is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) );
		return $i;
	}
}
