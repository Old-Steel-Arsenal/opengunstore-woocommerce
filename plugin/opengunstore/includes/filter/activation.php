<?php
/**
 * Filter module activation / deactivation. Called by FflCore\Plugin::activate
 * and ::deactivate so the module's lifecycle stays tied to the umbrella
 * plugin instead of running its own register_activation_hook.
 *
 * @package FflCore
 */
defined( 'ABSPATH' ) || exit;

function fcpf_on_activate() {
	if ( ! function_exists( 'WC' ) ) {
		return;
	}
	if ( (int) get_option( 'fcpf_migrated_v1' ) !== 1 && function_exists( 'fcpf_run_migration' ) ) {
		fcpf_run_migration();
		update_option( 'fcpf_migrated_v1', 1, false );
	}
	if ( (int) get_option( 'fcpf_migrated_caliber_v1' ) !== 1 && function_exists( 'fcpf_migrate_caliber' ) ) {
		fcpf_migrate_caliber();
	}
	// pa_nra-grade → pa_condition live product remap. Gated by its own flag;
	// safe to call here — re-runs are no-ops once the flag is set.
	if ( (int) get_option( 'fcpf_condition_migrated_v1' ) !== 1 && function_exists( 'fcpf_run_condition_migration' ) ) {
		fcpf_run_condition_migration();
	}
	if ( (int) get_option( 'fcpf_axes_seeded_v1' ) !== 1 && function_exists( 'fcpf_seed_axes' ) ) {
		fcpf_seed_axes();
		update_option( 'fcpf_axes_seeded_v1', 1, false );
	}
	if ( function_exists( 'fcpf_ensure_instock_axis' ) ) {
		fcpf_ensure_instock_axis();
	}
	flush_rewrite_rules();
}

function fcpf_on_deactivate() {
	flush_rewrite_rules();
}
