<?php
declare( strict_types=1 );
namespace FflCore\SEO;
defined( 'ABSPATH' ) || exit;

final class ChangeLog {
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ffl_seo_changelog';
	}

	public static function record( string $object_type, int $object_id, string $field, string $old, string $new, string $source ): int {
		if ( $old === $new ) {
			return 0;
		}
		global $wpdb;
		$ok = $wpdb->insert( self::table(), array(
			'object_type' => $object_type,
			'object_id'   => $object_id,
			'field'       => $field,
			'old_value'   => $old,
			'new_value'   => $new,
			'actor_id'    => get_current_user_id(),
			'source'      => $source,
			'created_at'  => current_time( 'mysql' ),
		) );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/** @return array<int,array<string,mixed>> */
	public static function recent( int $limit = 50 ): array {
		global $wpdb;
		$limit = max( 1, min( 500, $limit ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d', $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is $wpdb->prefix plus a constant.
		return is_array( $rows ) ? $rows : array();
	}

	public static function revert( int $id ): bool {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is $wpdb->prefix plus a constant.
		if ( ! $row ) {
			return false;
		}
		$old = (string) $row['old_value'];
		if ( 'post_meta' === $row['object_type'] ) {
			Store::set_post_field( (int) $row['object_id'], $row['field'], $old );
			self::record( 'post_meta', (int) $row['object_id'], $row['field'], (string) $row['new_value'], $old, 'revert' );
			return true;
		}
		if ( 'product' === $row['object_type'] && function_exists( 'wc_get_product' ) ) {
			$ok = Service::apply_product_field( (int) $row['object_id'], $row['field'], $old );
			if ( $ok ) {
				self::record( 'product', (int) $row['object_id'], $row['field'], (string) $row['new_value'], $old, 'revert' );
			}
			return $ok;
		}
		return false;
	}
}
