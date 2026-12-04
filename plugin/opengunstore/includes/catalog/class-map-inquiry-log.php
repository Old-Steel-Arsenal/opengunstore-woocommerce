<?php
/**
 * MAP Pricing → Logs: one row per Email for price request.
 *
 * Kept so staff can see who asked for what and re-send the add-to-cart link
 * (a shopper whose email went to spam asks again by phone). Only requests that
 * passed the honeypot, the rate limit and validation are written.
 *
 * lazy: no retention limit — a few rows a day; add a cron purge (e.g. 2 years)
 * if the table ever grows large.
 *
 * @package FflCore\Catalog
 */

declare( strict_types=1 );

namespace FflCore\Catalog;

defined( 'ABSPATH' ) || exit;

final class MapInquiryLog {

	public const TABLE      = 'ffl_core_map_inquiries';
	public const DB_VERSION = 1;
	public const OPT_DB     = 'ffl_core_map_db_version';
	public const PER_PAGE   = 20;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/** Create or upgrade the table; a no-op once the stored version is current. */
	public static function install(): void {
		if ( (int) get_option( self::OPT_DB, 0 ) >= self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		$table = self::table();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			"CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			product_id BIGINT UNSIGNED NOT NULL,
			product_name VARCHAR(255) NOT NULL,
			brand VARCHAR(255) NOT NULL DEFAULT '',
			first_name VARCHAR(100) NOT NULL,
			last_name VARCHAR(100) NOT NULL,
			email VARCHAR(255) NOT NULL,
			atc_url TEXT NOT NULL,
			mail_sent TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY email (email(191))
		) {$wpdb->get_charset_collate()};"
		);
		update_option( self::OPT_DB, self::DB_VERSION, true );
	}

	/**
	 * @param array{product_id:int,product_name:string,brand:string,first_name:string,last_name:string,email:string,atc_url:string,mail_sent:bool} $row
	 */
	public static function add( array $row ): void {
		global $wpdb;
		self::install();
		$wpdb->insert(
			self::table(),
			array(
				'product_id'   => $row['product_id'],
				'product_name' => mb_substr( $row['product_name'], 0, 255 ),
				'brand'        => mb_substr( $row['brand'], 0, 255 ),
				'first_name'   => $row['first_name'],
				'last_name'    => $row['last_name'],
				'email'        => $row['email'],
				'atc_url'      => $row['atc_url'],
				'mail_sent'    => $row['mail_sent'] ? 1 : 0,
				'created_at'   => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
	}

	/** @return array<string,mixed>|null */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is $wpdb->prefix plus a constant.
		return is_array( $row ) ? $row : null;
	}

	/** @return array{rows:array<int,array<string,mixed>>,total:int} newest first. */
	public static function page( int $page ): array {
		global $wpdb;
		$table = self::table();
		return array(
			'rows'  => (array) $wpdb->get_results(
				$wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", self::PER_PAGE, ( max( 1, $page ) - 1 ) * self::PER_PAGE ), // phpcs:ignore WordPress.DB.PreparedSQL -- the table name is $wpdb->prefix plus a constant.
				ARRAY_A
			),
			'total' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		);
	}

	public static function mark_sent( int $id ): void {
		global $wpdb;
		$wpdb->update( self::table(), array( 'mail_sent' => 1 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
	}

	public static function delete( int $id ): void {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
	}
}
