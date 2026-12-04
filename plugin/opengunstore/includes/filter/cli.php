<?php
/**
 * `wp ffl-filter migrate` — manual migration trigger.
 * `wp ffl-filter migrate --force` — re-run even if already done.
 *
 * @package FFL_Core_Product_Filter
 */
defined( 'ABSPATH' ) || exit;

if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	return;
}

WP_CLI::add_command( 'ffl-filter migrate', function ( $args, $assoc_args ) {
	$force = ! empty( $assoc_args['force'] );

	WP_CLI::log( 'Starting FCPF migration' . ( $force ? ' (forced)' : '' ) . '…' );
	$report = fcpf_run_migration( $force );

	if ( isset( $report['error'] ) ) {
		WP_CLI::error( $report['error'] );
	}
	if ( isset( $report['skipped'] ) ) {
		WP_CLI::warning( $report['skipped'] );
		return;
	}

	WP_CLI::log( '' );
	WP_CLI::log( 'WC attributes ensured:' );
	foreach ( (array) ( $report['attributes'] ?? [] ) as $slug => $id ) {
		WP_CLI::log( sprintf( '  pa_%s  → attribute_id %d', $slug, $id ) );
	}

	WP_CLI::log( '' );
	WP_CLI::log( 'Grade terms migrated:' );
	WP_CLI::log( sprintf( '  created=%d  skipped=%d  meta_keys=%d',
		(int) ( $report['grade_terms']['created'] ?? 0 ),
		(int) ( $report['grade_terms']['skipped'] ?? 0 ),
		(int) ( $report['grade_terms']['meta_keys_copied'] ?? 0 )
	) );

	WP_CLI::log( 'Era terms migrated:' );
	WP_CLI::log( sprintf( '  created=%d  skipped=%d  meta_keys=%d',
		(int) ( $report['era_terms']['created'] ?? 0 ),
		(int) ( $report['era_terms']['skipped'] ?? 0 ),
		(int) ( $report['era_terms']['meta_keys_copied'] ?? 0 )
	) );

	WP_CLI::log( 'Action terms seeded:' );
	WP_CLI::log( sprintf( '  created=%d  skipped=%d',
		(int) ( $report['action_terms']['created'] ?? 0 ),
		(int) ( $report['action_terms']['skipped'] ?? 0 )
	) );

	WP_CLI::log( '' );
	WP_CLI::log( 'Product term remap:' );
	foreach ( (array) ( $report['remap'] ?? [] ) as $key => $val ) {
		WP_CLI::log( sprintf( '  %s = %d', $key, (int) $val ) );
	}

	WP_CLI::log( '' );
	WP_CLI::log( 'Legacy taxonomy rows dropped:' );
	foreach ( (array) ( $report['dropped_legacy'] ?? [] ) as $tax => $counts ) {
		WP_CLI::log( sprintf(
			'  %-15s relationships=%d  tt=%d  terms=%d',
			$tax,
			(int) ( $counts['relationships'] ?? 0 ),
			(int) ( $counts['term_taxonomy'] ?? 0 ),
			(int) ( $counts['terms'] ?? 0 )
		) );
	}

	WP_CLI::success( 'Migration complete.' );
}, [
	'shortdesc' => 'Migrate legacy nra_grade + firearm_era custom taxonomies into pa_condition / pa_era WC attributes and seed pa_action.',
	'synopsis'  => [
		[
			'type'        => 'flag',
			'name'        => 'force',
			'description' => 'Re-run even if the fcpf_migrated_v1 flag is set.',
			'optional'    => true,
		],
	],
] );

WP_CLI::add_command( 'ffl-filter migrate-condition', function ( $args, $assoc_args ) {
	$force   = ! empty( $assoc_args['force'] );
	$dry_run = ! empty( $assoc_args['dry-run'] );

	WP_CLI::log( '' );
	if ( $dry_run ) {
		WP_CLI::log( '── DRY RUN — no changes will be written ─────────────────────────────' );
	} else {
		WP_CLI::log( '⚠  PRODUCTION SAFETY: This migration is irreversible.' );
		WP_CLI::log( '   It remaps live product term assignments from pa_nra-grade' );
		WP_CLI::log( '   to pa_condition and then DELETES the pa_nra-grade attribute.' );
		WP_CLI::log( '   Ensure you have a database backup before running on real data.' );
		WP_CLI::log( '   Tip: run --dry-run first to verify counts.' );
	}
	WP_CLI::log( '' );

	$label = $dry_run ? 'dry-run audit' : 'migration' . ( $force ? ' (forced)' : '' );
	WP_CLI::log( "Starting pa_nra-grade → pa_condition {$label}…" );

	$report = fcpf_run_condition_migration( $force, $dry_run );

	if ( isset( $report['error'] ) ) {
		WP_CLI::error( $report['error'] );
		return;
	}
	if ( isset( $report['skipped'] ) ) {
		WP_CLI::warning( $report['skipped'] );
		return;
	}

	WP_CLI::log( '' );
	WP_CLI::log( sprintf( '  products seen              : %d', (int) ( $report['products_seen']           ?? 0 ) ) );
	WP_CLI::log( sprintf( '  products with pa_nra-grade : %d', (int) ( $report['products_with_nra_grade'] ?? 0 ) ) );
	WP_CLI::log( sprintf( '  products to remap          : %d', (int) ( $report['products_to_set']         ?? 0 ) ) );

	if ( ! empty( $report['per_code'] ) ) {
		WP_CLI::log( '' );
		WP_CLI::log( '  NRA → 5-tier mapping breakdown:' );
		foreach ( $report['per_code'] as $nra_code => $entry ) {
			WP_CLI::log( sprintf(
				'    %-4s → %-12s  %d product(s)',
				$nra_code,
				$entry['osa_name'],
				(int) $entry['products']
			) );
		}
	}

	if ( ! $dry_run ) {
		WP_CLI::log( '' );
		WP_CLI::log( sprintf( '  _product_attributes updated : %d', (int) ( $report['attrs_meta_updated']   ?? 0 ) ) );
		WP_CLI::log( sprintf( '  pa_nra-grade attr deleted   : %s',
			$report['nra_grade_attr_deleted'] ? 'yes' : 'no (already gone)' ) );
		WP_CLI::log( sprintf( '  WC cache refreshed          : %s',
			$report['cache_refreshed'] ? 'yes' : 'no' ) );
	} else {
		WP_CLI::log( '' );
		WP_CLI::log( sprintf( '  pa_nra-grade attr exists : %s (would be deleted)',
			$report['nra_grade_attr_exists'] ? 'yes' : 'no (already gone)' ) );
		WP_CLI::log( '  fcpf_visible_sections    : no update needed (axis key preserved for URL back-compat)' );
	}

	if ( ! empty( $report['unmapped'] ) ) {
		WP_CLI::log( '' );
		WP_CLI::warning( 'Unmapped NRA grade terms — these products will NOT be remapped:' );
		foreach ( $report['unmapped'] as $term_name => $count ) {
			WP_CLI::log( sprintf( '    %-12s  %d product(s)', $term_name, $count ) );
		}
	}

	if ( ! empty( $report['errors'] ) ) {
		WP_CLI::log( '' );
		WP_CLI::warning( 'wp_set_object_terms() failures — these products were NOT remapped (pa_nra-grade preserved):' );
		foreach ( $report['errors'] as $err ) {
			WP_CLI::log( '    ' . $err );
		}
	}

	WP_CLI::log( '' );
	if ( $dry_run ) {
		WP_CLI::success( 'Dry-run complete — inspect the counts above, then run without --dry-run to commit.' );
	} else {
		if ( ! empty( $report['errors'] ) ) {
			WP_CLI::warning( sprintf(
				'Migration finished with %d error(s) — review above, re-run failed products manually.',
				count( $report['errors'] )
			) );
		} else {
			WP_CLI::success( 'Condition migration complete.' );
		}
	}
}, [
	'shortdesc' => 'Remap live products from pa_nra-grade (NRA 8-tier) to pa_condition (5-tier). IRREVERSIBLE — take a DB backup first.',
	'synopsis'  => [
		[
			'type'        => 'flag',
			'name'        => 'dry-run',
			'description' => 'Report counts only — make zero DB writes. Run this first on production.',
			'optional'    => true,
		],
		[
			'type'        => 'flag',
			'name'        => 'force',
			'description' => 'Re-run even if the fcpf_condition_migrated_v1 flag is set.',
			'optional'    => true,
		],
	],
] );

WP_CLI::add_command( 'ffl-filter migrate-caliber', function ( $args, $assoc_args ) {
	$force = ! empty( $assoc_args['force'] );

	WP_CLI::log( 'Starting caliber migration' . ( $force ? ' (forced)' : '' ) . '…' );
	$report = fcpf_migrate_caliber( $force );

	if ( isset( $report['error'] ) ) {
		WP_CLI::error( $report['error'] );
	}
	if ( isset( $report['skipped'] ) ) {
		WP_CLI::warning( $report['skipped'] );
		return;
	}

	WP_CLI::log( sprintf( '  pa_caliber attribute_id : %d', (int) $report['attribute_id'] ) );
	WP_CLI::log( sprintf( '  terms created           : %d', (int) $report['terms_created'] ) );
	WP_CLI::log( sprintf( '  terms reused            : %d', (int) $report['terms_reused'] ) );
	WP_CLI::log( sprintf( '  products seen           : %d', (int) $report['products_seen'] ) );
	WP_CLI::log( sprintf( '  products w/ caliber set : %d', (int) $report['products_set'] ) );

	WP_CLI::success( 'Caliber migration complete.' );
}, [
	'shortdesc' => 'Migrate _osa_caliber post meta into the pa_caliber WC product attribute.',
	'synopsis'  => [
		[
			'type'        => 'flag',
			'name'        => 'force',
			'description' => 'Re-run even if the fcpf_migrated_caliber_v1 flag is set.',
			'optional'    => true,
		],
	],
] );
