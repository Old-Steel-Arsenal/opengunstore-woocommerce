<?php
/**
 * Uninstall script. Removes what the plugin itself stored: its options
 * (credentials included), transients, tables and queued jobs.
 *
 * Kept on purpose: order and product meta, the condition terms, and the
 * uploaded documents folder (customer IDs and FFL copies are compliance
 * records; the operator decides when those go).
 *
 * @package FflCore
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The same plugin is still installed in its other directory (ffl-core/ before the
// rename to opengunstore/, or the reverse after a rollback). Everything below is
// that copy's data too: deleting this one keeps it all.
foreach ( array( 'ffl-core/ffl-core.php', 'opengunstore/opengunstore.php' ) as $ffl_core_copy ) {
	if ( WP_UNINSTALL_PLUGIN !== $ffl_core_copy && defined( 'WP_PLUGIN_DIR' ) && file_exists( WP_PLUGIN_DIR . '/' . $ffl_core_copy ) ) {
		return;
	}
}

global $wpdb;

// Option name prefixes the plugin owns. `osa_ffl_` is the pre-rename prefix:
// activation copies those options but never removed the originals. The `osa_`
// marketing ones came with the modules folded in from the companion growth
// plugin, which used the same rows (GA4, digest queue, cart sync, open pixel,
// checkout survey, signup coupon).
$ffl_core_prefixes = array( 'ffl_core_', 'fcpf_', 'ffl_seo_', 'ffl_condition_', 'osa_ffl_' );
// Transients: the same prefixes, plus the order-tracking caches.
$ffl_core_transients = array_merge( $ffl_core_prefixes, array( 'osa_trk_' ) );
// The companion growth plugin still installed (active or not) owns the same
// rows and jobs, and is what a rollback runs on: its data stays.
$ffl_core_companion = in_array( 'osa-growth/osa-growth.php', (array) get_option( 'active_plugins', array() ), true )
	|| ( defined( 'WP_PLUGIN_DIR' ) && is_dir( WP_PLUGIN_DIR . '/osa-growth' ) );
if ( ! $ffl_core_companion ) {
	$ffl_core_growth     = array( 'osa_ga4_', 'osa_na_', 'osa_ca_', 'osa_open_', 'osa_heardfrom_', 'osa_signup_coupon_' );
	$ffl_core_prefixes   = array_merge( $ffl_core_prefixes, $ffl_core_growth );
	$ffl_core_transients = array_merge( $ffl_core_transients, $ffl_core_growth, array( 'osa_ma_' ) ); // + the model-alert rate limit.
}

$ffl_core_like = $ffl_core_prefixes;
foreach ( $ffl_core_transients as $ffl_core_prefix ) {
	$ffl_core_like[] = '_transient_' . $ffl_core_prefix;
	$ffl_core_like[] = '_transient_timeout_' . $ffl_core_prefix;
}
foreach ( $ffl_core_like as $ffl_core_prefix ) {
	// esc_like() escapes the underscores so they match literally instead of
	// acting as single-char wildcards (which could delete unrelated options).
	$wpdb->query(
		$wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $ffl_core_prefix ) . '%' )
	);
}

// The ShipStation credentials used by order tracking.
delete_option( 'osa_shipstation_api' );

// The MAP inquiry log holds shoppers' names and emails; the SEO tables hold
// redirects, the 404 log and the change log. The FFL list tables are the
// bundled ATF listing and its ZIP centroids (plus import leftovers).
foreach ( array( 'ffl_core_map_inquiries', 'ffl_seo_changelog', 'ffl_seo_redirects', 'ffl_seo_404_log', 'ffl_core_ffl_directory', 'ffl_core_ffl_directory_next', 'ffl_core_ffl_directory_old', 'ffl_core_zip_centroids' ) as $ffl_core_table ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$ffl_core_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL -- fixed table names.
}

wp_clear_scheduled_hook( 'ffl_core_sell_cleanup' );
wp_clear_scheduled_hook( 'ffl_core_ffl_directory_import' );
// The marketing modules' jobs. FluentCRM's contacts, tags and notes are
// FluentCRM's, and stay.
foreach ( $ffl_core_companion ? array() : array( 'osa_signupcoupon_cleanup', 'osa_signupcoupon_reminder', 'osa_ca_sync_cron', 'osa_na_digest', 'osa_review_send', 'osa_bis_notify', 'osa_capture_welcome' ) as $ffl_core_hook ) {
	if ( function_exists( 'wp_unschedule_hook' ) ) {
		wp_unschedule_hook( $ffl_core_hook ); // every instance, whatever its arguments.
	} else {
		wp_clear_scheduled_hook( $ffl_core_hook );
	}
}
// Queued POS events (Action Scheduler ships with WooCommerce).
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'ffl-core-pos' );
}

wp_cache_flush();
