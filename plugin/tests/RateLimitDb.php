<?php
/**
 * A $wpdb that keeps RateLimit's rows in memory: the three statements it sends,
 * and nothing else. Tests that need more of $wpdb extend it.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

namespace FflCore\Tests;

class RateLimitDb {

	public string $prefix  = 'wp_';
	public string $options = 'wp_options';
	public int $insert_id  = 0;

	/** @var array<string,int> option_name => value */
	public array $rows = array();

	/** @return array{0:string,1:array<int,mixed>} */
	public function prepare( $sql, ...$args ) {
		return array( (string) $sql, $args );
	}

	public function query( $prepared ) {
		list( $sql, $args ) = $prepared;
		$name               = (string) $args[0];
		if ( str_contains( $sql, 'ON DUPLICATE KEY UPDATE option_value = LAST_INSERT_ID(option_value + 1)' ) ) {
			// As MySQL reports it: 1 row for an insert, 2 for an update, and the
			// written value as the connection's insert id.
			if ( ! isset( $this->rows[ $name ] ) ) {
				$this->rows[ $name ] = 1;
				return 1;
			}
			$this->insert_id = ++$this->rows[ $name ];
			return 2;
		} elseif ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
			$this->rows[ $name ] ??= (int) $args[1];
		} elseif ( str_contains( $sql, 'option_value = option_value - 1' ) && ( $this->rows[ $name ] ?? 0 ) > 0 ) {
			--$this->rows[ $name ];
		}
		return 1;
	}

	public function get_var( $prepared ) {
		return $this->rows[ (string) $prepared[1][0] ] ?? null;
	}
}
