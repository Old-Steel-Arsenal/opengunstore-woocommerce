<?php
/**
 * Growth — Signup coupon WP-CLI commands.
 *
 * Issuing is automatic (capture.php mints one per new subscriber), so unlike
 * new-arrivals nothing here is the trigger. These are the operator's windows
 * onto a thing that otherwise runs unattended: what the terms currently are,
 * what has actually been redeemed, and the exclusion list — which is the one
 * moving part no code can keep honest by itself, because the consignment flag
 * it mirrors lives on the POS and not on this site.
 *
 * Loaded only under WP-CLI.
 */

defined( 'ABSPATH' ) || exit;

/** How stale an exclusion list has to get before `status` complains. */
if ( ! defined( 'OSA_SIGNUP_COUPON_EXCL_STALE_DAYS' ) ) {
	define( 'OSA_SIGNUP_COUPON_EXCL_STALE_DAYS', 30 );
}

class OSA_SignupCoupon_CLI {

	/**
	 * Current terms, redemption tally, and the state of the exclusion list.
	 *
	 * ## EXAMPLES
	 *
	 *     wp osa-growth signup-coupon status
	 *
	 * @when after_wp_load
	 */
	public function status( $args, $assoc_args ) {
		$config = osa_signupcoupon_config();
		$live   = osa_signupcoupon_enabled();

		WP_CLI::log( 'Issuing:    ' . ( $live ? 'ON — every first-time subscriber gets a code' : 'OFF — welcome emails go out with no offer' ) );
		if ( ! $live && ! class_exists( 'WC_Coupon' ) ) {
			WP_CLI::warning( 'WooCommerce is not loaded, so no code can be minted regardless of configuration.' );
		}
		WP_CLI::log( sprintf( 'Terms:      $%s off, minimum order $%s, %d calendar day(s)',
			number_format( $config['amount'], 2 ),
			number_format( $config['minimum'], 2 ),
			$config['days']
		) );
		WP_CLI::log( 'Expiry:     a code issued now dies ' . wp_date( 'D Y-m-d H:i T', osa_signupcoupon_expiry_ts( $config['days'] ) )
			. ' (i.e. end of ' . wp_date( 'D M j', osa_signupcoupon_expiry_ts( $config['days'] ) - 1 ) . ')' );
		WP_CLI::log( 'Restriction: single use, locked to the subscriber\'s email, cannot stack with other coupons' );

		WP_CLI::log( '' );
		$excl = $config['excluded'];
		if ( ! $excl ) {
			WP_CLI::log( 'Exclusions: none — the code works on everything in the catalogue.' );
		} else {
			WP_CLI::log( sprintf( 'Exclusions: %d product(s)', count( $excl ) ) );
			$rows = array();
			foreach ( $excl as $pid ) {
				$product = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
				$rows[]  = array(
					'id'     => $pid,
					'name'   => $product instanceof WC_Product ? $product->get_name() : '(deleted)',
					'price'  => $product instanceof WC_Product ? $product->get_price() : '',
					'status' => $product instanceof WC_Product ? $product->get_status() : '',
				);
			}
			WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'name', 'price', 'status' ) );

			$updated = osa_signupcoupon_exclusions_updated();
			if ( ! $updated ) {
				WP_CLI::warning( 'The exclusion list has never been confirmed through `exclusions --set`. If it came from a filter, ignore this.' );
			} else {
				$age = (int) floor( ( time() - $updated ) / DAY_IN_SECONDS );
				WP_CLI::log( sprintf( 'Confirmed:  %s (%d day(s) ago)', wp_date( 'Y-m-d', $updated ), $age ) );
				if ( $age >= OSA_SIGNUP_COUPON_EXCL_STALE_DAYS ) {
					WP_CLI::warning( sprintf(
						'That is over %d days old. Consignment stock turns over — re-check it against the POS (Serial No where is_consignment=1) and run `exclusions --set`.',
						OSA_SIGNUP_COUPON_EXCL_STALE_DAYS
					) );
				}
			}
		}

		WP_CLI::log( '' );
		$tally = $this->tally();
		WP_CLI::log( sprintf( 'Issued:     %d total (%d still live, %d expired unused)', $tally['total'], $tally['live'], $tally['dead_unused'] ) );
		WP_CLI::log( sprintf( 'Redeemed:   %d (%s)', $tally['used'], $tally['total'] ? round( 100 * $tally['used'] / $tally['total'], 1 ) . '%' : 'n/a' ) );
	}

	/**
	 * Issues a code to one address by hand and prints it. Does not email it.
	 *
	 * The backfill entry point: subscribers who signed up before this existed
	 * never got one, and this is how they get one without a code change. It is
	 * idempotent — an address that already holds a live code gets that code
	 * back rather than a second one.
	 *
	 * ## OPTIONS
	 *
	 * --to=<email>
	 * : The subscriber's address. The code will only work from this address.
	 *
	 * [--dry-run]
	 * : Report what would happen; mint nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp osa-growth signup-coupon issue --to=someone@example.com
	 *
	 * @when after_wp_load
	 */
	public function issue( $args, $assoc_args ) {
		$email = isset( $assoc_args['to'] ) ? sanitize_email( $assoc_args['to'] ) : '';
		if ( ! $email || ! is_email( $email ) ) {
			WP_CLI::error( '--to must be a valid email address.' );
		}
		if ( ! osa_signupcoupon_enabled() ) {
			WP_CLI::error( 'Issuing is off (or WooCommerce is unavailable) — nothing would be minted.' );
		}

		$existing = osa_signupcoupon_find_for( $email );
		if ( $existing && ! $existing['expired'] ) {
			WP_CLI::log( sprintf( '%s already holds a live code: %s (expires %s, used %d time(s))',
				$email,
				$existing['display'],
				wp_date( 'Y-m-d H:i T', $existing['expires'] ),
				$existing['used']
			) );
			WP_CLI::success( 'Nothing minted — reusing the existing code.' );
			return;
		}
		if ( $existing && $existing['expired'] ) {
			WP_CLI::log( sprintf( 'Previous code %s expired %s — minting a fresh one.', $existing['display'], wp_date( 'Y-m-d', $existing['expires'] ) ) );
		}

		if ( isset( $assoc_args['dry-run'] ) ) {
			$config = osa_signupcoupon_config();
			WP_CLI::log( sprintf( 'Would mint $%s off, min $%s, expiring %s, locked to %s.',
				number_format( $config['amount'], 2 ),
				number_format( $config['minimum'], 2 ),
				wp_date( 'Y-m-d H:i T', osa_signupcoupon_expiry_ts( $config['days'] ) ),
				$email
			) );
			WP_CLI::success( 'Dry run — nothing was written.' );
			return;
		}

		$coupon = osa_signupcoupon_issue( $email );
		if ( ! $coupon ) {
			WP_CLI::error( 'Minting failed — see the error log for [osa-growth/signupcoupon].' );
		}
		WP_CLI::log( sprintf( 'Code:    %s', $coupon['display'] ) );
		WP_CLI::log( sprintf( 'Terms:   %s, minimum $%s', $coupon['label'], number_format( $coupon['minimum'], 2 ) ) );
		WP_CLI::log( sprintf( 'Expires: %s (end of %s)', wp_date( 'Y-m-d H:i T', $coupon['expires'] ), wp_date( 'D M j', $coupon['expires'] - 1 ) ) );
		WP_CLI::success( 'Minted. It has not been emailed — send it yourself.' );
	}

	/**
	 * Lists issued codes, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : How many to show. Default 25.
	 *
	 * [--used]
	 * : Only codes that have been redeemed.
	 *
	 * [--live]
	 * : Only codes that have not expired.
	 *
	 * ## EXAMPLES
	 *
	 *     wp osa-growth signup-coupon list --used
	 *
	 * @subcommand list
	 * @when after_wp_load
	 */
	public function list_( $args, $assoc_args ) {
		$limit = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 25;
		$rows  = array();

		foreach ( $this->issued_ids( 500 ) as $id ) {
			$info = osa_signupcoupon_info( get_post_field( 'post_title', $id ) );
			if ( ! $info ) {
				continue;
			}
			if ( isset( $assoc_args['used'] ) && ! $info['used'] ) {
				continue;
			}
			if ( isset( $assoc_args['live'] ) && $info['expired'] ) {
				continue;
			}
			$rows[] = array(
				'code'    => $info['display'],
				'email'   => (string) get_post_meta( $id, OSA_SIGNUP_COUPON_META_EMAIL, true ),
				'issued'  => wp_date( 'Y-m-d', (int) get_post_meta( $id, OSA_SIGNUP_COUPON_META_ISSUED, true ) ),
				'expires' => $info['expires'] ? wp_date( 'Y-m-d', $info['expires'] ) : '',
				'state'   => $info['used'] ? 'redeemed' : ( $info['expired'] ? 'expired' : 'live' ),
			);
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}

		if ( ! $rows ) {
			WP_CLI::log( 'No signup codes match.' );
			return;
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'code', 'email', 'issued', 'expires', 'state' ) );
	}

	/**
	 * Shows or replaces the excluded-product list.
	 *
	 * Consignment guns are the intended content: the shop books only a
	 * commission on them. Woo has no consignment flag — the POS does — so this
	 * is a mirror somebody has to re-point when consignment stock turns over.
	 *
	 * ## OPTIONS
	 *
	 * [--set=<ids>]
	 * : Comma-separated product IDs. Replaces the list wholesale.
	 *
	 * [--clear]
	 * : Empty the list — the code then works on everything.
	 *
	 * ## EXAMPLES
	 *
	 *     wp osa-growth signup-coupon exclusions --set=1949,2038,2051
	 *
	 * @when after_wp_load
	 */
	public function exclusions( $args, $assoc_args ) {
		if ( isset( $assoc_args['clear'] ) ) {
			osa_signupcoupon_set_exclusions( array() );
			WP_CLI::success( 'Exclusion list emptied. Codes issued from now on discount everything.' );
			return;
		}

		if ( isset( $assoc_args['set'] ) ) {
			$ids  = array_filter( array_map( 'absint', explode( ',', (string) $assoc_args['set'] ) ) );
			$bad  = array();
			foreach ( $ids as $pid ) {
				$product = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
				if ( ! $product instanceof WC_Product ) {
					$bad[] = $pid;
				}
			}
			if ( $bad ) {
				WP_CLI::warning( 'Not a product: ' . implode( ', ', $bad ) . ' — stored anyway, but check the ids.' );
			}
			$stored = osa_signupcoupon_set_exclusions( $ids );
			WP_CLI::success( sprintf( 'Stored %d exclusion(s): %s', count( $stored ), implode( ', ', $stored ) ) );
			WP_CLI::log( 'Codes already issued keep the list they were minted with — this only affects new ones.' );
			return;
		}

		$this->status( array(), array() );
	}

	/**
	 * Sends (or previews) the last-day expiry reminders due right now.
	 *
	 * The daily cron does this on its own; this is the operator's early
	 * trigger and dry-run window.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List who would be reminded; send nothing, mark nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp osa-growth signup-coupon remind --dry-run
	 *
	 * @when after_wp_load
	 */
	public function remind( $args, $assoc_args ) {
		$rows = osa_signupcoupon_run_reminder( isset( $assoc_args['dry-run'] ) );

		if ( ! $rows ) {
			WP_CLI::success( 'No codes enter their final 24 hours right now.' );
			return;
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'code', 'email', 'action' ) );

		$failed = count( array_filter( $rows, static function ( $r ) {
			return 'send FAILED' === $r['action'];
		} ) );
		if ( $failed ) {
			WP_CLI::error( sprintf( '%d reminder(s) failed to send — see the [osa-growth/signupcoupon] log.', $failed ) );
		}
		WP_CLI::success( isset( $assoc_args['dry-run'] ) ? 'Dry run — nothing was sent.' : 'Done.' );
	}

	/**
	 * Deletes expired codes nobody used. Redeemed ones are always kept.
	 *
	 * Runs daily on its own; this is for running it early or seeing what it
	 * would take.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : List what would go; delete nothing.
	 *
	 * @when after_wp_load
	 */
	public function cleanup( $args, $assoc_args ) {
		$dry  = isset( $assoc_args['dry-run'] );
		$gone = osa_signupcoupon_run_cleanup( $dry );

		if ( ! $gone ) {
			WP_CLI::success( 'Nothing to sweep.' );
			return;
		}
		WP_CLI::success( sprintf( '%d expired unused code(s) %s.', count( $gone ), $dry ? 'would be deleted' : 'deleted' ) );
	}

	/** Ids of every coupon this module minted, newest first. */
	private function issued_ids( $limit ) {
		return get_posts( array(
			'post_type'        => 'shop_coupon',
			'post_status'      => 'any',
			'numberposts'      => $limit,
			'fields'           => 'ids',
			'orderby'          => 'ID',
			'order'            => 'DESC',
			'suppress_filters' => false,
			'meta_query'       => array(
				array( 'key' => OSA_SIGNUP_COUPON_META_ISSUED, 'compare' => 'EXISTS' ),
			),
		) );
	}

	private function tally() {
		$out = array( 'total' => 0, 'live' => 0, 'used' => 0, 'dead_unused' => 0 );
		foreach ( $this->issued_ids( 1000 ) as $id ) {
			$info = osa_signupcoupon_info( get_post_field( 'post_title', $id ) );
			if ( ! $info ) {
				continue;
			}
			$out['total']++;
			if ( $info['used'] ) {
				$out['used']++;
			}
			if ( ! $info['expired'] ) {
				$out['live']++;
			} elseif ( ! $info['used'] ) {
				$out['dead_unused']++;
			}
		}
		return $out;
	}
}

WP_CLI::add_command( 'osa-growth signup-coupon', 'OSA_SignupCoupon_CLI' );
