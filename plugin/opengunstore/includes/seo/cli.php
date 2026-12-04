<?php
/**
 * `wp ffl-seo indexnow <url>…` — submit URLs to IndexNow by hand.
 *
 * The automatic path only ever announces a URL WordPress itself changed. This
 * is for everything else: a page edited straight in the database, a batch
 * backfill, or simply proving the key works before trusting the hooks.
 *
 * @package FflCore\SEO
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	return;
}

WP_CLI::add_command(
	'ffl-seo indexnow',
	function ( $args, $assoc_args ) {
		$key = \FflCore\SEO\IndexNow::key();
		if ( '' === $key ) {
			WP_CLI::error( 'No IndexNow key is configured (SEO Settings → Advanced).' );
		}

		$candidates = \FflCore\SEO\IndexNow::normalize_queue( (array) $args );
		$urls       = \FflCore\SEO\IndexNow::same_host_urls( $candidates, (string) home_url( '/' ) );

		// IndexNow rejects the WHOLE batch (422) if any URL is off-host, and
		// submit() deliberately never retries — so one mistyped URL would take
		// every correct one in the batch down with it, silently. Drop them here
		// instead, and say which.
		foreach ( array_diff( $candidates, $urls ) as $dropped ) {
			WP_CLI::warning( sprintf( 'Skipped (not an absolute URL on this site): %s', $dropped ) );
		}

		if ( array() === $urls ) {
			WP_CLI::error( 'Usage: wp ffl-seo indexnow <url> [<url>…] — URLs must be absolute and on this site.' );
		}

		WP_CLI::log( sprintf( 'Submitting %d URL(s) to %s…', count( $urls ), \FflCore\SEO\IndexNow::ENDPOINT ) );

		// Blocking: the operator ran this and is waiting for an answer. The
		// automatic path on `shutdown` is fire-and-forget for the opposite
		// reason — nobody is waiting, and a visitor's request is.
		$result = \FflCore\SEO\IndexNow::submit( $urls, $key, true );

		switch ( $result['status'] ) {
			case 'ok':
				WP_CLI::success( sprintf( 'Accepted (HTTP %d), %d URL(s).', $result['code'], $result['count'] ) );
				break;
			case 'skipped-local':
				WP_CLI::warning( 'Host is not publicly resolvable — nothing was sent. This is expected on a local copy.' );
				break;
			case 'skipped':
				WP_CLI::warning( 'Nothing to submit.' );
				break;
			default:
				WP_CLI::error(
					sprintf( 'Submission failed (%s, HTTP %d). See the ffl_seo_indexnow_log option.', $result['status'], $result['code'] ),
					false
				);
				WP_CLI::halt( 1 );
		}
	},
	array(
		'shortdesc' => 'Submit one or more URLs to IndexNow (Bing/Yandex/Seznam/Naver).',
		'synopsis'  => array(
			array(
				'type'        => 'positional',
				'name'        => 'url',
				'description' => 'Absolute URL to announce.',
				'repeating'   => true,
			),
		),
	)
);
