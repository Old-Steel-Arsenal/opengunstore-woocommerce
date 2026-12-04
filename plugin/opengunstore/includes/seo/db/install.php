<?php
declare( strict_types=1 );
defined( 'ABSPATH' ) || exit;

// 3 — adds ffl_seo_redirects.auto, the flag that separates machine-written
//     lifecycle 301s (spec §4.2) from human-entered ones so the revoke path
//     can never delete an admin's redirect. dbDelta adds the column in place.
// 4 — adds the ffl_seo_404_log.last_seen index the log page sorts on and the
//     daily purge deletes by.
const FFL_SEO_DB_VERSION = 4;

function ffl_seo_install_db(): void {
	if ( (int) get_option( 'ffl_seo_db_version', 0 ) >= FFL_SEO_DB_VERSION ) {
		return;
	}
	global $wpdb;
	$collate = $wpdb->get_charset_collate();

	$changelog_table = $wpdb->prefix . 'ffl_seo_changelog';
	$sql_changelog   = "CREATE TABLE {$changelog_table} (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		object_type VARCHAR(32) NOT NULL,
		object_id BIGINT UNSIGNED NOT NULL,
		field VARCHAR(64) NOT NULL,
		old_value LONGTEXT NULL,
		new_value LONGTEXT NULL,
		actor_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
		source VARCHAR(16) NOT NULL DEFAULT '',
		created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		KEY object (object_type, object_id),
		KEY created_at (created_at)
	) {$collate};";

	$redirects_table = $wpdb->prefix . 'ffl_seo_redirects';
	$sql_redirects   = "CREATE TABLE {$redirects_table} (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		source VARCHAR(255) NOT NULL,
		target VARCHAR(255) NOT NULL,
		type SMALLINT NOT NULL DEFAULT 301,
		auto TINYINT(1) NOT NULL DEFAULT 0,
		hits BIGINT UNSIGNED NOT NULL DEFAULT 0,
		created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
		PRIMARY KEY  (id),
		KEY source (source(191))
	) {$collate};";

	$log_table = $wpdb->prefix . 'ffl_seo_404_log';
	$sql_404   = "CREATE TABLE {$log_table} (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		url VARCHAR(255) NOT NULL,
		hits BIGINT UNSIGNED NOT NULL DEFAULT 1,
		last_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
		referrer VARCHAR(255) NULL,
		PRIMARY KEY  (id),
		KEY url (url(191)),
		KEY last_seen (last_seen)
	) {$collate};";

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	dbDelta( $sql_changelog );
	dbDelta( $sql_redirects );
	dbDelta( $sql_404 );
	ffl_seo_normalize_redirect_sources( $redirects_table );
	update_option( 'ffl_seo_db_version', FFL_SEO_DB_VERSION, true );
}

/**
 * Redirects::find() asks for a row by its path, so a source stored any other
 * way (no leading slash, a full URL, a query string: rows written by hand or
 * by an import) would stop matching. Rewrites those once; a row whose path
 * another row already holds is left as it is.
 */
function ffl_seo_normalize_redirect_sources( string $table ): void {
	global $wpdb;
	if ( ! class_exists( '\\FflCore\\SEO\\Redirects' ) ) {
		return;
	}
	// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one pass at upgrade over the plugin's own table.
	$rows = $wpdb->get_results( "SELECT id, source FROM {$table}", ARRAY_A );
	$held = array();
	foreach ( (array) $rows as $row ) {
		$held[ strtolower( rtrim( (string) $row['source'], '/' ) ) ] = true;
	}
	foreach ( (array) $rows as $row ) {
		$norm = \FflCore\SEO\Redirects::normalize_path( (string) $row['source'] );
		if ( $norm === $row['source'] || $norm . '/' === $row['source'] || '/' === $norm || isset( $held[ strtolower( $norm ) ] ) ) {
			continue;
		}
		$wpdb->update( $table, array( 'source' => $norm ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) );
		$held[ strtolower( $norm ) ] = true;
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	wp_cache_delete( 'map', 'ffl_seo_redirects' );
}
