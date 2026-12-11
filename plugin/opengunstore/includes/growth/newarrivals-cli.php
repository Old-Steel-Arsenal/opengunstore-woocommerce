<?php
/**
 * Growth — New Arrivals WP-CLI commands (the manual trigger).
 *
 * The whole point of 1.10.0: `send` is a decision, so it has to be a command
 * someone runs, with `preview` and `test` in front of it. The listing skill
 * (firearm-listing-import) calls these over SSH right after it pushes guns to
 * Woo, which is the moment the operator actually knows a batch is finished.
 *
 * Loaded only under WP-CLI. It is a third of what newarrivals.php had grown to
 * and a front-of-store page request has no use for a line of it.
 *
 * This file holds presentation and CLI policy only. Anything that decides what
 * would be announced, or writes anything, lives in newarrivals.php as a plain
 * function — so the wp-admin button that keeps getting proposed can reuse it
 * without instantiating a class whose error path calls WP_CLI::error().
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends the new-arrivals digest to the "New Arrivals Interest" list.
 */
class OSA_NA_CLI {

	/**
	 * Shows what is queued, who would receive it, and what the last send did.
	 *
	 * ## EXAMPLES
	 *
	 *     wp osa-growth new-arrivals status
	 *
	 * @when after_wp_load
	 */
	public function status( $args, $assoc_args ) {
		// An operator who only ever reaches this site over SSH — which is every
		// operator this feature was built for — never makes the kind of request
		// that would otherwise reconcile the schedule. Idempotent, and it does
		// not touch the queue.
		osa_na_sync_schedule();

		$auto  = osa_na_auto_send();
		$queue = osa_na_queue();

		WP_CLI::log( 'Automatic sending: ' . ( $auto ? 'ON (timer)' : 'OFF — send by hand' ) );
		$next = wp_next_scheduled( 'osa_na_digest' );
		if ( $next ) {
			WP_CLI::log( 'Pending timer:     ' . wp_date( 'Y-m-d H:i', $next ) );
		}
		$last_sent = (int) get_option( 'osa_na_last_sent', 0 );
		WP_CLI::log( 'Last digest sent:  ' . ( $last_sent ? wp_date( 'Y-m-d H:i', $last_sent ) : 'never' ) );

		WP_CLI::log( '' );
		if ( ! $queue ) {
			WP_CLI::log( 'Queue: empty — nothing has been published since the last send.' );
		} else {
			WP_CLI::log( sprintf( 'Queue: %d product(s)', count( $queue ) ) );
			$rows         = array();
			$announceable = 0;
			foreach ( $queue as $pid ) {
				$product = function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
				// One predicate, shared with the send path — see
				// osa_na_product_state(). `status` is the operator's only
				// pre-flight check, so it must not have its own opinion.
				$state = osa_na_product_state( $pid, $product );
				if ( 'announce' === $state ) {
					$announceable++;
				}
				$rows[] = array(
					'id'    => $pid,
					'sku'   => $product instanceof WC_Product ? $product->get_sku() : '',
					'name'  => $product instanceof WC_Product ? $product->get_name() : '(deleted)',
					'price' => $product instanceof WC_Product ? osa_na_price_label( $product, true ) : '',
					'state' => $state,
				);
			}
			WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'sku', 'name', 'price', 'state' ) );

			if ( $announceable > OSA_NA_MAX_LISTED ) {
				WP_CLI::log( sprintf(
					'%d announceable — the next send shows %d and leaves %d queued for the send after.',
					$announceable,
					OSA_NA_MAX_LISTED,
					$announceable - OSA_NA_MAX_LISTED
				) );
			}
		}

		WP_CLI::log( '' );
		$audience = osa_na_recipients();
		if ( null === $audience ) {
			WP_CLI::warning( 'Recipient lookup FAILED — see the error log for [osa-growth/newarrivals]. A send would refuse and keep the queue.' );
		} else {
			WP_CLI::log( sprintf( 'Recipients: %d subscribed contact(s) tagged "new-arrivals".', $audience['total'] ) );
			$this->log_alerts( $queue, $audience );
		}

		$result = get_option( 'osa_na_last_result' );
		if ( is_array( $result ) ) {
			WP_CLI::log( '' );
			WP_CLI::log( 'Last run: ' . wp_json_encode( $result ) );
		}
		$parked = get_option( 'osa_na_queue_failed' );
		if ( is_array( $parked ) && ! empty( $parked['batches'] ) ) {
			WP_CLI::warning( sprintf( '%d parked batch(es) in osa_na_queue_failed were never announced.', count( $parked['batches'] ) ) );
		}
	}

	/**
	 * Resolves the digest without sending anything. Nothing is written.
	 *
	 * ## OPTIONS
	 *
	 * [--only=<refs>]
	 * : Announce these instead of the queue. Comma-separated product IDs or
	 * SKUs (e.g. CZ85::7408H). Not restricted to the queue, so it can
	 * re-announce anything already listed.
	 *
	 * [--subject=<text>]
	 * : Override the generated subject line.
	 *
	 * [--html=<path>]
	 * : Also write the rendered email to this file so it can be opened in a
	 * browser. The file has no open pixel and a generic unsubscribe link;
	 * everything else is what recipients get.
	 *
	 * [--coupon=<code>]
	 * : Feature a WooCommerce coupon. Everything printed — the amount and the
	 * deadline — is read off the live coupon, so the email cannot promise
	 * terms it will not honour. `preview` also lists any announced piece the
	 * coupon would refuse at checkout, or that hides its price under MAP.
	 *
	 * [--alert=<hubs>]
	 * : With --html: render the model-alert variant for these hub slugs
	 * (comma-separated, e.g. mosin-nagant) instead of the plain digest.
	 *
	 * ## EXAMPLES
	 *
	 *     wp osa-growth new-arrivals preview
	 *     wp osa-growth new-arrivals preview --html=/tmp/na.html
	 *     wp osa-growth new-arrivals preview --html=/tmp/na-mosin.html --alert=mosin-nagant
	 *
	 * @when after_wp_load
	 */
	public function preview( $args, $assoc_args ) {
		$plan = osa_na_dispatch(
			array(
				'dry_run' => true,
				'only'    => $this->only( $assoc_args ),
				'subject' => $this->subject( $assoc_args ),
				'coupon'  => $this->flag( $assoc_args, 'coupon' ),
			)
		);
		$this->explain( $plan );
		if ( 'dry_run' !== $plan['status'] ) {
			return;
		}

		WP_CLI::log( 'Subject:    ' . $plan['subject'] );
		WP_CLI::log( 'Campaign:   ' . $plan['campaign'] );
		WP_CLI::log( sprintf( 'Recipients: %d%s', $plan['recipients'], $plan['truncated'] ? sprintf( ' (capped from %d)', $plan['audience'] ) : '' ) );
		$this->log_variants( $plan['variants'] );
		if ( ! empty( $plan['audience_error'] ) ) {
			// Shown, not fatal: the point of preview is to see the email, and
			// the operator still needs that view while the list is being fixed.
			$errors = array(
				'recipient_lookup_failed' => 'Recipient lookup FAILED — a send would refuse. See the error log for [osa-growth/newarrivals].',
				'alert_lookup_failed'     => 'Model-alert lookup FAILED — a send would refuse and keep the queue (see [osa-growth/modelalerts]). The breakdown above is the plain digest only.',
			);
			WP_CLI::warning( isset( $errors[ $plan['audience_error'] ] )
				? $errors[ $plan['audience_error'] ]
				: 'Nobody subscribed carries the "new-arrivals" tag and no model alert matches — a send would mail no one.' );
		}
		WP_CLI::log( '' );

		$rows = array();
		$slot = 0;
		foreach ( $plan['listed'] as $product ) {
			$slot++;
			$rows[] = array(
				'#'     => $slot,
				'id'    => $product->get_id(),
				'sku'   => $product->get_sku(),
				// Read from the same helper the tile uses: a preview that
				// formats prices its own way is a preview that can lie. Staff
				// see the real price even when the tile shows a MAP label.
				'price' => osa_na_price_label( $product, true ),
				'name'  => $product->get_name(),
				'photo' => $product->get_image_id() ? 'yes' : 'PLACEHOLDER',
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( '#', 'id', 'sku', 'name', 'price', 'photo' ) );

		if ( $plan['coupon'] ) {
			$c = $plan['coupon'];
			WP_CLI::log( '' );
			WP_CLI::log( sprintf(
				'Coupon:     %s — %s%s, expires %s',
				$c['display'],
				$c['label'],
				$c['minimum'] > 0 ? sprintf( ' on orders over $%s', number_format( $c['minimum'], 0 ) ) : '',
				$c['expires'] ? wp_date( 'Y-m-d H:i T', $c['expires'] ) : 'never'
			) );
			if ( $plan['coupon_skips'] ) {
				// The exact mismatch the last promo shipped silently: copy says
				// "here is a discount", checkout says otherwise on some pieces.
				WP_CLI::warning( sprintf(
					'%d of the %d announced piece(s) will NOT take this coupon at checkout, or are hidden under MAP:',
					count( $plan['coupon_skips'] ),
					count( $plan['listed'] )
				) );
				foreach ( $plan['coupon_skips'] as $pid => $why ) {
					$p = wc_get_product( $pid );
					WP_CLI::log( sprintf( '  - #%d %s (%s)', $pid, $p ? $p->get_name() : '?', $why ) );
				}
			} elseif ( $plan['listed'] ) {
				WP_CLI::log( '            every announced piece takes it.' );
			}
		}

		if ( $plan['overflow'] > 0 ) {
			WP_CLI::log( sprintf(
				'…plus %d more, shown as a one-line note. They stay queued and go out in the next send.',
				$plan['overflow']
			) );
		}

		$html = WP_CLI\Utils\get_flag_value( $assoc_args, 'html' );
		if ( $html ) {
			// null contact = no CRM identity: no open pixel, no personal
			// unsubscribe hash, and nothing written to FluentCRM.
			$h_listed   = $plan['listed'];
			$h_overflow = $plan['overflow'];
			$h_pin      = null;
			$alert      = $this->hubs_flag( $assoc_args );
			if ( $alert ) {
				$v = osa_na_variant_for_hubs( $plan['pieces'], $alert );
				if ( ! $v['pinned'] ) {
					WP_CLI::error( 'No announced piece belongs to: ' . implode( ', ', $alert ) );
				}
				$h_listed   = $v['listed'];
				$h_overflow = $v['overflow'];
				$h_pin      = $v['pin'];
				WP_CLI::log( 'Alert variant subject: ' . $v['subject'] );
			}
			try {
				$body = osa_na_email_html( null, $h_listed, $h_overflow, $plan['campaign_date'], '', null, $h_pin );
			} catch ( \Throwable $e ) {
				WP_CLI::error( 'The email failed to render (' . get_class( $e ) . '). A queued product is probably missing its image or permalink.' );
			}
			if ( false === file_put_contents( $html, $body ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				WP_CLI::warning( 'Could not write ' . $html );
			} else {
				WP_CLI::log( '' );
				WP_CLI::log( sprintf( 'Wrote %s (%d bytes).', $html, strlen( $body ) ) );
			}
		}
		WP_CLI::success( 'Preview only — nothing was sent and nothing was changed.' );
	}

	/**
	 * Mails one copy to a single address. The queue, the send tags and the
	 * frequency cap are all left alone.
	 *
	 * The subject and links are the real ones, so this lands in the inbox
	 * looking exactly like the real digest — check the address it went to
	 * before concluding it went out to the list. It carries no open pixel
	 * and a generic unsubscribe link, so it cannot skew the campaign stats.
	 *
	 * ## OPTIONS
	 *
	 * --to=<email>
	 * : Where to send the copy.
	 *
	 * [--only=<refs>]
	 * : Product IDs or SKUs to announce instead of the queue.
	 *
	 * [--subject=<text>]
	 * : Override the generated subject line.
	 *
	 * [--coupon=<code>]
	 * : Feature a WooCommerce coupon. Everything printed — the amount and the
	 * deadline — is read off the live coupon, so the email cannot promise
	 * terms it will not honour. `preview` also lists any announced piece the
	 * coupon would refuse at checkout, or that hides its price under MAP.
	 *
	 * [--alert=<hubs>]
	 * : Mail the model-alert variant for these hub slugs (comma-separated,
	 * e.g. mosin-nagant): that model's pieces pinned first, the model named in
	 * the subject. Fails if no announced piece belongs to them.
	 *
	 * ## EXAMPLES
	 *
	 *     wp osa-growth new-arrivals test --to=you@example.com
	 *     wp osa-growth new-arrivals test --to=you@example.com --alert=mosin-nagant
	 *
	 * @when after_wp_load
	 */
	public function test( $args, $assoc_args ) {
		$to = (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'to', '' );
		if ( ! is_email( $to ) ) {
			WP_CLI::error( '--to must be a valid email address.' );
		}
		$result = osa_na_dispatch(
			array(
				'test_to'    => $to,
				'alert_hubs' => $this->hubs_flag( $assoc_args ),
				'only'       => $this->only( $assoc_args ),
				'subject' => $this->subject( $assoc_args ),
				'coupon'  => $this->flag( $assoc_args, 'coupon' ),
			)
		);
		$this->explain( $result );
		if ( 'test_sent' === $result['status'] ) {
			WP_CLI::success( sprintf(
				'Test copy sent to %s — %d piece(s), %d shown. Subject: %s. Nobody else was mailed.',
				$to,
				$result['products'],
				$result['listed'],
				$result['subject']
			) );
		} elseif ( 'test_failed' === $result['status'] ) {
			WP_CLI::error( 'wp_mail() refused the test copy — check FluentSMTP.' );
		}
	}

	/**
	 * Sends the digest to the list. This is the live one.
	 *
	 * ## OPTIONS
	 *
	 * [--only=<refs>]
	 * : Product IDs or SKUs to announce instead of the queue.
	 *
	 * [--subject=<text>]
	 * : Override the generated subject line.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * [--dry-run]
	 * : Same as `preview`: resolve the plan and print who would get which
	 * version of the digest, send nothing.
	 *
	 * [--coupon=<code>]
	 * : Feature a WooCommerce coupon. Everything printed — the amount and the
	 * deadline — is read off the live coupon, so the email cannot promise
	 * terms it will not honour. `preview` also lists any announced piece the
	 * coupon would refuse at checkout, or that hides its price under MAP.
	 *
	 * ## EXAMPLES
	 *
	 *     wp osa-growth new-arrivals send
	 *     wp osa-growth new-arrivals send --only=CZ85::7408H,M1-30::4711 --yes
	 *
	 * @when after_wp_load
	 */
	public function send( $args, $assoc_args ) {
		if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false ) ) {
			$this->preview( $args, $assoc_args );
			return;
		}
		$only = $this->only( $assoc_args );

		// ONE resolution. The confirmation runs inside the dispatch, after the
		// audience is known and before the first write, so the numbers it quotes
		// are the numbers about to be used. Resolving once to ask and again to
		// send left a window where a piece could sell in between — the operator
		// would then have approved a digest that never went out.
		$result = osa_na_dispatch(
			array(
				'only'    => $only,
				'subject' => $this->subject( $assoc_args ),
				'coupon'  => $this->flag( $assoc_args, 'coupon' ),
				'confirm' => function ( $plan ) use ( $assoc_args ) {
					if ( $plan['last_sent'] && ( time() - $plan['last_sent'] ) < OSA_NA_MIN_GAP ) {
						WP_CLI::warning( sprintf(
							'The last digest went out %s ago — under the %d-hour gap this list is used to.',
							human_time_diff( $plan['last_sent'] ),
							(int) ( OSA_NA_MIN_GAP / HOUR_IN_SECONDS )
						) );
					}
					if ( ! empty( $plan['coupon'] ) ) {
					WP_CLI::log( sprintf(
						'  Coupon:  %s (%s), expires %s',
						$plan['coupon']['display'],
						$plan['coupon']['label'],
						$plan['coupon']['expires'] ? wp_date( 'Y-m-d H:i T', $plan['coupon']['expires'] ) : 'never'
					) );
					if ( ! empty( $plan['coupon_skips'] ) ) {
						WP_CLI::warning( sprintf(
							'%d announced piece(s) will NOT take this coupon, or are hidden under MAP — run `preview --coupon=%s` for the list.',
							count( $plan['coupon_skips'] ),
							$plan['coupon']['display']
						) );
					}
				}
				$this->log_variants( $plan['variants'] );
				if ( $plan['truncated'] ) {
						WP_CLI::warning( sprintf( 'Audience capped: %d subscribed, mailing %d.', $plan['audience'], $plan['recipients'] ) );
					}
					// halts the process on "no"; returning true keeps dispatch going.
					WP_CLI::confirm(
						sprintf(
							"Mail %d recipient(s) about %d piece(s) (%d shown)?\n  Subject: %s",
							$plan['recipients'],
							$plan['products'],
							count( $plan['listed'] ),
							$plan['subject']
						),
						$assoc_args
					);
					return true;
				},
			)
		);
		$this->explain( $result );

		if ( 'nothing_to_announce' === $result['status'] ) {
			// Everything named has sold or been unpublished. `explain` has said so;
			// the dead ids are dropped by dispatch itself when the scope was the
			// queue (not a hand-picked --only list).
			if ( null === $only ) {
				WP_CLI::success( sprintf( 'Dropped %d stale queue entr(ies). Nothing was sent.', (int) $result['queued'] ) );
			}
			return;
		}
		if ( 'sent' !== $result['status'] ) {
			return;
		}

		WP_CLI::success( sprintf(
			'Sent %d, failed %d, skipped %d. Campaign %s.',
			$result['sent'],
			$result['failed'],
			$result['skipped'],
			$result['campaign']
		) );
		if ( $result['remaining'] > 0 ) {
			WP_CLI::log( sprintf( '%d product(s) stay queued for the next send.', $result['remaining'] ) );
		}
		if ( $result['failed'] || $result['skipped'] ) {
			WP_CLI::warning( 'Not every recipient was mailed — see osa_na_last_result for the queued ids.' );
		}
	}

	/**
	 * Empties the queue without sending. For a batch that is not worth an
	 * email (a re-listing, a correction, a test product).
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * @when after_wp_load
	 */
	public function clear( $args, $assoc_args ) {
		$queue = osa_na_queue();
		if ( ! $queue ) {
			WP_CLI::success( 'Queue is already empty.' );
			return;
		}
		WP_CLI::confirm( sprintf( 'Drop %d queued product(s) without announcing them?', count( $queue ) ), $assoc_args );
		osa_na_queue_drop();
		WP_CLI::success( sprintf( 'Dropped %d queued product(s).', count( $queue ) ) );
	}

	/** --alert=<hub,hub> -> hub slugs, or null when absent. Unknown slugs are fatal. */
	private function hubs_flag( $assoc_args ) {
		$raw = WP_CLI\Utils\get_flag_value( $assoc_args, 'alert', '' );
		if ( true === $raw ) {
			WP_CLI::error( '--alert needs a value: --alert=mosin-nagant' );
		}
		$slugs = array_values( array_filter( array_map( 'trim', explode( ',', (string) $raw ) ), 'strlen' ) );
		if ( ! $slugs ) {
			return null;
		}
		$hubs = osa_ma_hubs();
		foreach ( $slugs as $slug ) {
			if ( ! isset( $hubs[ $slug ] ) ) {
				WP_CLI::error( sprintf( 'Not a model hub: %s. Known: %s', $slug, implode( ', ', array_keys( $hubs ) ) ) );
			}
		}
		sort( $slugs );
		return $slugs;
	}

	/** The "who gets which version" table shared by preview, send and status. */
	private function log_variants( $variants ) {
		if ( ! $variants ) {
			return;
		}
		$rows = array();
		foreach ( $variants as $v ) {
			$rows[] = array(
				'version'    => $v['hubs'] ? 'alert: ' . implode( ', ', $v['hubs'] ) : 'plain digest',
				'recipients' => $v['recipients'],
				'alert-only' => $v['alert_only'],
				'pinned'     => $v['pinned'] ? implode( ',', $v['pinned'] ) : '',
				'subject'    => $v['subject'],
			);
		}
		WP_CLI::log( 'Versions:' );
		WP_CLI\Utils\format_items( 'table', $rows, array( 'version', 'recipients', 'alert-only', 'pinned', 'subject' ) );
		WP_CLI::log( '(alert-only = on a model alert but not the new-arrivals list; each contact gets exactly one version.)' );
	}

	/** `status`: who asked about which model, and what the queued pieces would reach. */
	private function log_alerts( $queue, $audience ) {
		$map = osa_ma_alert_map();
		WP_CLI::log( '' );
		if ( null === $map ) {
			WP_CLI::warning( 'Model-alert lookup FAILED — see the error log for [osa-growth/modelalerts]. A send would refuse and keep the queue.' );
			return;
		}
		if ( ! $map ) {
			WP_CLI::log( 'Model alerts: nobody has asked for one yet.' );
			return;
		}
		$counts = array();
		foreach ( $map as $hubs ) {
			foreach ( $hubs as $h ) {
				$counts[ $h ] = isset( $counts[ $h ] ) ? $counts[ $h ] + 1 : 1;
			}
		}
		ksort( $counts );
		$known = osa_ma_hubs();
		$rows  = array();
		foreach ( $counts as $h => $n ) {
			$rows[] = array( 'hub' => $h, 'asked' => $n, 'hub row' => isset( $known[ $h ] ) ? 'yes' : 'GONE from Customizer' );
		}
		WP_CLI::log( sprintf( 'Model alerts: %d contact(s).', count( $map ) ) );
		WP_CLI\Utils\format_items( 'table', $rows, array( 'hub', 'asked', 'hub row' ) );

		$products = osa_na_collect_products( $queue );
		if ( ! $products ) {
			return;
		}
		$variants = osa_na_build_variants( $products, osa_na_listed_slice( $products ), osa_na_subject( $products ), false, $audience['contacts'] );
		if ( null === $variants ) {
			WP_CLI::warning( 'Could not plan the versions (lookup failed).' );
			return;
		}
		WP_CLI::log( '' );
		WP_CLI::log( 'If you sent the queue now:' );
		$this->log_variants( osa_na_variant_summary( $variants ) );
	}

	/**
	 * --subject=<text>. A bare `--subject` arrives as boolean true, and
	 * `(string) true` is "1" — which would go out to the whole list as the
	 * subject line, past a confirmation that `--yes` skips. WP-CLI happens to
	 * reject valueless flags its own synopsis declares as value-taking, so this
	 * guard is for programmatic callers, where it does not.
	 */
	private function subject( $assoc_args ) {
		return $this->flag( $assoc_args, 'subject' );
	}

	/**
	 * A string flag, or ''. A bare `--flag` arrives as boolean true and
	 * `(string) true` is "1" — as a subject line that would have gone out to the
	 * whole list, as a coupon code it would abort the send. Fatal either way.
	 */
	private function flag( $assoc_args, $name ) {
		$value = WP_CLI\Utils\get_flag_value( $assoc_args, $name, '' );
		if ( true === $value ) {
			WP_CLI::error( sprintf( '--%1$s needs a value: --%1$s="…"', $name ) );
		}
		// WP-CLI silently DROPS a valueless flag its own synopsis declares as
		// value-taking — it only warns, and the command carries on as if the
		// flag were never typed. For --subject that costs the custom line; for
		// --coupon it would mail the whole list with no offer at all and consume
		// the queue, so the batch could not be re-sent with one. The raw argv
		// still records what was actually typed, so check there.
		if ( '' === (string) $value && isset( $GLOBALS['argv'] )
			&& in_array( '--' . $name, (array) $GLOBALS['argv'], true ) ) {
			WP_CLI::error( sprintf( '--%1$s was given without a value. Use --%1$s="…".', $name ) );
		}
		return trim( (string) $value );
	}

	/**
	 * --only=<refs> → product IDs. Accepts SKUs so callers that think in
	 * serial numbers (the listing skill does) don't have to look up post ids.
	 *
	 * A ref that resolves to nothing is fatal rather than skipped: silently
	 * announcing 3 of the 4 pieces someone named is the kind of quiet
	 * shortfall this module already cost 26 days to. Splitting is on commas
	 * only — WooCommerce permits spaces in a SKU, so wp_parse_list()'s
	 * whitespace splitting would quietly halve one.
	 */
	private function only( $assoc_args ) {
		$raw = WP_CLI\Utils\get_flag_value( $assoc_args, 'only' );
		if ( null === $raw || true === $raw || '' === trim( (string) $raw ) ) {
			return null;
		}
		$resolved = osa_na_resolve_refs( explode( ',', (string) $raw ) );
		if ( $resolved['unknown'] ) {
			WP_CLI::error( 'Not a product id or SKU: ' . implode( ', ', $resolved['unknown'] ) );
		}
		if ( ! $resolved['ids'] ) {
			WP_CLI::error( '--only resolved to nothing.' );
		}
		return $resolved['ids'];
	}

	/**
	 * Turns a dispatch status into a sentence. Every non-success path gets
	 * one — a manual tool that exits quietly is how the last outage stayed
	 * invisible for 26 days.
	 *
	 * NOTE: the cases using WP_CLI::error() terminate the process; the ones
	 * using WP_CLI::warning() return. Callers must assume either.
	 */
	private function explain( $result ) {
		switch ( $result['status'] ) {
			case 'sent_by_pos':
				WP_CLI::warning( 'The new arrivals email is sent by the POS — nothing was sent from here. `preview` and `test` still work.' );
				break;
			case 'dependencies_missing':
				WP_CLI::error( 'WooCommerce or FluentCRM is not active — nothing to send with.' );
				break;
			case 'nothing_to_announce':
				WP_CLI::warning( sprintf(
					'Nothing announceable: %d id(s) considered, none still published, in stock and store stock (not drop-ship).',
					$result['queued']
				) );
				break;
			case 'no_recipients':
				WP_CLI::warning( 'The "new-arrivals" tag exists but nobody subscribed is on it.' );
				break;
			case 'alert_lookup_failed':
				WP_CLI::error( 'Model-alert lookup failed — the queue was kept. See the error log for [osa-growth/modelalerts].' );
				break;
			case 'alert_no_match':
				WP_CLI::error( 'No announced piece belongs to: ' . implode( ', ', $result['hubs'] ) . ' — nothing was sent.' );
				break;
			case 'recipient_lookup_failed':
				WP_CLI::error( 'Recipient lookup failed (missing tag or DB error) — the queue was kept. See the error log for [osa-growth/newarrivals].' );
				break;
			case 'render_failed':
				WP_CLI::error( 'The email failed to render (' . $result['error_class'] . ') — nothing was sent. A queued product is probably missing its image or permalink; `status` lists them.' );
				break;
			case 'coupon_not_found':
				WP_CLI::error( sprintf( 'No WooCommerce coupon with the code "%s" — nothing was sent.', $result['coupon_code'] ) );
				break;
			case 'coupon_expired':
				WP_CLI::error( sprintf(
					'Coupon "%s" expired %s — nothing was sent. Extend it or drop --coupon.',
					$result['coupon_code'],
					wp_date( 'Y-m-d H:i T', $result['expires'] )
				) );
				break;
			case 'already_running':
				WP_CLI::error( 'Another send is running — nothing was sent from here. If that run died, try again in ten minutes.' );
				break;
			case 'delivery_failed':
				WP_CLI::error( 'Not one email got out — the queue was kept so it can be retried. Check FluentSMTP.' );
				break;
		}
	}
}

WP_CLI::add_command( 'osa-growth new-arrivals', 'OSA_NA_CLI' );
