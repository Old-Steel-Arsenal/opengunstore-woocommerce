<?php
/**
 * Redirects + 404 manager admin page.
 *
 * Registers a "Redirects" submenu under the FflCore Settings menu and
 * renders an add-redirect form, a table of existing redirects, and a
 * 404-log table with one-click "Create redirect" prefill links.
 *
 * Styling: the "Gunmetal & Brass" design system (see assets/seo-admin.css).
 *
 * @package FflCore\SEO\Admin
 */

declare( strict_types=1 );

namespace FflCore\SEO\Admin;

defined( 'ABSPATH' ) || exit;

use FflCore\SEO\Frontend\Redirects as FrontendRedirects;
use FflCore\SEO\Redirects;
use FflCore\SettingsPage;

final class Redirects_Page {

	public const PAGE_SLUG = 'ffl-seo-redirects';

	// ── Bootstrapping ─────────────────────────────────────────────────────────

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_post_ffl_seo_redirect_add', array( self::class, 'handle_add' ) );
		add_action( 'admin_post_ffl_seo_redirect_delete', array( self::class, 'handle_delete' ) );
	}

	public static function add_menu(): void {
		add_submenu_page(
			SettingsPage::PAGE_SLUG,
			__( 'Redirects', 'opengunstore' ),
			__( 'Redirects', 'opengunstore' ),
			'manage_options',
			self::PAGE_SLUG,
			array( self::class, 'render' )
		);
	}

	// ── Render ────────────────────────────────────────────────────────────────

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'opengunstore' ) );
		}

		$redirects   = Redirects::all();
		$log_404     = Redirects::recent_404();

		// Rows sitting on a live product's own URL. The front-end guard already
		// stops them taking visitors off that product, but a suppressed row is
		// not a fixed row: the day the product is drafted the guard stands aside
		// and the row starts firing for real. Nothing else on this screen would
		// show that — "Hits" reads 0 for a shadowing row by design. Surfaced
		// rather than auto-deleted because hand-written rows outrank the machine
		// here; the admin decides, this only makes sure they can see.
		//
		// null means the check itself failed. It must not render as "all clear":
		// a diagnostic whose failure mode looks like a clean bill of health is
		// the very thing that let the 2026-08-06 shadowing sit for seven weeks.
		$shadow_rows  = FrontendRedirects::shadowed_by_live_product();
		$shadow_error = ( null === $shadow_rows );
		$shadowed     = array();
		foreach ( (array) $shadow_rows as $row ) {
			$shadowed[ (int) $row['id'] ] = $row;
		}
		$prefill_raw = isset( $_GET['prefill'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['prefill'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page_url    = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		$saved       = isset( $_GET['updated'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap">
			<div class="ffl-seo">

				<div class="ffl-head">
					<div>
						<h1 class="ffl-h1"><?php esc_html_e( 'Redirects', 'opengunstore' ); ?></h1>
						<p class="ffl-sub"><?php esc_html_e( 'Manage 301/302 redirects and turn logged 404s into rules.', 'opengunstore' ); ?></p>
					</div>
				</div>

				<?php if ( $saved ) : ?>
					<div class="ffl-notice" style="margin-bottom:20px;">
						<?php echo Icons::svg( 'check-circle', 17 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<?php esc_html_e( 'Redirect saved.', 'opengunstore' ); ?>
					</div>
				<?php endif; ?>

				<div class="ffl-stack">

					<!-- Add redirect -->
					<section class="ffl-card">
						<div class="ffl-card__head">
							<div class="ffl-card__heading">
								<span class="ffl-card__icon"><?php echo Icons::svg( 'plus', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
								<div>
									<div class="ffl-card__eyebrow ffl-eyebrow"><?php esc_html_e( 'New rule', 'opengunstore' ); ?></div>
									<h2 class="ffl-card__title"><?php esc_html_e( 'Add redirect', 'opengunstore' ); ?></h2>
								</div>
							</div>
						</div>
						<div class="ffl-card__body">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php wp_nonce_field( 'ffl_seo_redirect' ); ?>
								<input type="hidden" name="action" value="ffl_seo_redirect_add" />
								<div class="ffl-redirect-grid">
									<div class="ffl-field">
										<label class="ffl-field__label" for="ffl-redirect-source"><?php esc_html_e( 'Source', 'opengunstore' ); ?></label>
										<div class="ffl-field__wrap">
											<input type="text" id="ffl-redirect-source" name="source" class="ffl-input is-mono" placeholder="/old-path" value="<?php echo esc_attr( $prefill_raw ); ?>" />
										</div>
									</div>
									<div class="ffl-field">
										<label class="ffl-field__label" for="ffl-redirect-target"><?php esc_html_e( 'Target', 'opengunstore' ); ?></label>
										<div class="ffl-field__wrap">
											<input type="text" id="ffl-redirect-target" name="target" class="ffl-input is-mono" placeholder="/new-path or full URL" />
										</div>
									</div>
									<div class="ffl-field">
										<label class="ffl-field__label" for="ffl-redirect-type"><?php esc_html_e( 'Type', 'opengunstore' ); ?></label>
										<select id="ffl-redirect-type" name="type" class="ffl-select">
											<option value="301"><?php esc_html_e( '301 — Permanent', 'opengunstore' ); ?></option>
											<option value="302"><?php esc_html_e( '302 — Temporary', 'opengunstore' ); ?></option>
											<option value="307"><?php esc_html_e( '307 — Preserve method', 'opengunstore' ); ?></option>
										</select>
									</div>
									<button type="submit" class="ffl-btn ffl-btn--primary">
										<?php echo Icons::svg( 'plus', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
										<?php esc_html_e( 'Add', 'opengunstore' ); ?>
									</button>
								</div>
							</form>
						</div>
					</section>

					<!-- Active redirects -->
					<section class="ffl-card">
						<div class="ffl-card__head">
							<div class="ffl-card__heading">
								<span class="ffl-card__icon"><?php echo Icons::svg( 'redirect', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
								<div>
									<div class="ffl-card__eyebrow ffl-eyebrow"><?php esc_html_e( 'Existing', 'opengunstore' ); ?></div>
									<h2 class="ffl-card__title"><?php esc_html_e( 'Active redirects', 'opengunstore' ); ?></h2>
								</div>
							</div>
							<div class="ffl-card__action"><span class="ffl-badge ffl-badge--neutral"><?php echo esc_html( (string) count( $redirects ) ); ?></span></div>
						</div>
						<?php if ( $shadow_error ) : ?>
							<div class="ffl-card__body" style="padding-bottom:0;">
								<div class="notice notice-warning inline" style="margin:0;">
									<p><?php esc_html_e( 'The shadowed-product check could not run, so this list may be hiding a rule that overrides a live product page. This is not an all-clear.', 'opengunstore' ); ?></p>
								</div>
							</div>
						<?php elseif ( $shadowed ) : ?>
							<?php
							// Driven straight off the audit, NOT off the rows rendered below:
							// all() is windowed at 200 DESC, so the oldest rows — exactly the
							// stale ones most likely to be shadowing — fall off the table and
							// would take their inline warnings with them.
							$shadow_names = array();
							foreach ( $shadowed as $shadow_row ) {
								$shadow_names[] = (string) ( $shadow_row['product_title'] ?? '' );
							}
							?>
							<div class="ffl-card__body" style="padding-bottom:0;">
								<div class="notice notice-error inline" style="margin:0;">
									<p>
										<strong>
										<?php
										printf(
											/* translators: %d: number of redirect rules that sit on a live product's URL. */
											esc_html( _n( '%d redirect sits on a live product&#8217;s own URL.', '%d redirects sit on live products&#8217; own URLs.', count( $shadowed ), 'opengunstore' ) ),
											(int) count( $shadowed )
										);
										?>
										</strong>
										<?php
										printf(
											/* translators: %s: comma-separated product names. */
											esc_html__( 'Affected: %s. Those products stay reachable only because a front-end guard suppresses these rules; if such a product is ever drafted, the rule takes over and sends buyers elsewhere.', 'opengunstore' ),
											esc_html( implode( ', ', array_filter( $shadow_names ) ) )
										);
										?>
									</p>
								</div>
							</div>
						<?php endif; ?>
						<?php if ( empty( $redirects ) ) : ?>
							<div class="ffl-card__body"><p class="ffl-table-empty" style="padding:0;"><?php esc_html_e( 'No redirects defined yet.', 'opengunstore' ); ?></p></div>
						<?php else : ?>
							<table class="ffl-table">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Source', 'opengunstore' ); ?></th>
										<th><?php esc_html_e( 'Target', 'opengunstore' ); ?></th>
										<th style="width:70px;"><?php esc_html_e( 'Type', 'opengunstore' ); ?></th>
										<th class="ffl-right" style="width:70px;"><?php esc_html_e( 'Hits', 'opengunstore' ); ?></th>
										<th class="ffl-right" style="width:60px;"></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $redirects as $row ) : ?>
										<?php
										$type       = (string) ( $row['type'] ?? '301' );
										$type_class = '301' === $type ? 'info' : 'neutral';
										?>
										<?php $shadow = $shadowed[ (int) ( $row['id'] ?? 0 ) ] ?? null; ?>
										<tr>
											<td>
												<code class="ffl-code"><?php echo esc_html( (string) ( $row['source'] ?? '' ) ); ?></code>
												<?php if ( $shadow ) : ?>
													<div style="margin-top:5px;font-size:11px;line-height:1.5;color:#b32d2e;">
														<strong><?php esc_html_e( 'Shadowing a live product', 'opengunstore' ); ?></strong> —
														<?php
														printf(
															/* translators: 1: product title, 2: product ID. */
															esc_html__( 'this path is the URL of %1$s (#%2$d), which is on sale. Visitors are only kept on that product by a front-end guard; if it is ever drafted, this rule takes over and sends them to the target above instead. Delete it unless you know why it is here.', 'opengunstore' ),
															esc_html( (string) ( $shadow['product_title'] ?? '' ) ),
															(int) ( $shadow['product_id'] ?? 0 )
														);
														?>
													</div>
												<?php endif; ?>
											</td>
											<td>
												<span style="display:inline-flex;align-items:center;gap:7px;">
													<span class="ffl-arrow"><?php echo Icons::svg( 'arrow-right', 13 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
													<code class="ffl-code"><?php echo esc_html( (string) ( $row['target'] ?? '' ) ); ?></code>
												</span>
											</td>
											<td><span class="ffl-badge ffl-badge--<?php echo esc_attr( $type_class ); ?>"><?php echo esc_html( $type ); ?></span></td>
											<td class="ffl-num"><?php echo esc_html( number_format_i18n( (int) ( $row['hits'] ?? 0 ) ) ); ?></td>
											<td class="ffl-right">
												<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
													<?php wp_nonce_field( 'ffl_seo_redirect' ); ?>
													<input type="hidden" name="action" value="ffl_seo_redirect_delete" />
													<input type="hidden" name="id" value="<?php echo esc_attr( (string) ( $row['id'] ?? 0 ) ); ?>" />
													<button type="submit" class="ffl-iconbtn" title="<?php esc_attr_e( 'Delete', 'opengunstore' ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this redirect?', 'opengunstore' ) ); ?>');">
														<?php echo Icons::svg( 'trash', 15 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
													</button>
												</form>
											</td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						<?php endif; ?>
					</section>

					<!-- 404 log -->
					<section class="ffl-card">
						<div class="ffl-card__head">
							<div class="ffl-card__heading">
								<span class="ffl-card__icon"><?php echo Icons::svg( 'alert-triangle', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
								<div>
									<div class="ffl-card__eyebrow ffl-eyebrow"><?php esc_html_e( 'Not found', 'opengunstore' ); ?></div>
									<h2 class="ffl-card__title"><?php esc_html_e( '404 log', 'opengunstore' ); ?></h2>
								</div>
							</div>
							<div class="ffl-card__action"><span class="ffl-field__help"><?php esc_html_e( 'Turn misses into redirects', 'opengunstore' ); ?></span></div>
						</div>
						<?php if ( empty( $log_404 ) ) : ?>
							<div class="ffl-card__body"><p class="ffl-table-empty" style="padding:0;"><?php esc_html_e( 'No 404s logged yet.', 'opengunstore' ); ?></p></div>
						<?php else : ?>
							<table class="ffl-table">
								<thead>
									<tr>
										<th><?php esc_html_e( 'URL', 'opengunstore' ); ?></th>
										<th class="ffl-right" style="width:70px;"><?php esc_html_e( 'Hits', 'opengunstore' ); ?></th>
										<th style="width:160px;"><?php esc_html_e( 'Last seen', 'opengunstore' ); ?></th>
										<th style="width:140px;"><?php esc_html_e( 'Referrer', 'opengunstore' ); ?></th>
										<th class="ffl-right" style="width:150px;"></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $log_404 as $entry ) : ?>
										<?php
										$entry_url    = (string) ( $entry['url'] ?? '' );
										$prefill_link = add_query_arg( 'prefill', rawurlencode( $entry_url ), $page_url );
										?>
										<tr>
											<td><code class="ffl-code"><?php echo esc_html( $entry_url ); ?></code></td>
											<td class="ffl-num"><?php echo esc_html( (string) ( $entry['hits'] ?? '0' ) ); ?></td>
											<td style="color:var(--text-muted);"><?php echo esc_html( (string) ( $entry['last_seen'] ?? '' ) ); ?></td>
											<td style="color:var(--text-muted);"><?php echo esc_html( (string) ( $entry['referrer'] ?? '' ) ); ?></td>
											<td class="ffl-right">
												<a href="<?php echo esc_url( $prefill_link ); ?>" class="ffl-btn ffl-btn--secondary ffl-btn--sm">
													<?php echo Icons::svg( 'redirect', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
													<?php esc_html_e( 'Create redirect', 'opengunstore' ); ?>
												</a>
											</td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						<?php endif; ?>
					</section>

				</div>
			</div>
		</div>
		<?php
	}

	// ── Handlers ──────────────────────────────────────────────────────────────

	public static function handle_add(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'opengunstore' ) );
		}

		check_admin_referer( 'ffl_seo_redirect' );

		$source = sanitize_text_field( wp_unslash( (string) ( $_POST['source'] ?? '' ) ) );
		$target = sanitize_text_field( wp_unslash( (string) ( $_POST['target'] ?? '' ) ) );
		$type   = isset( $_POST['type'] ) ? (int) $_POST['type'] : 301;

		if ( $source !== '' && $target !== '' ) {
			$safe_type = in_array( $type, array( 301, 302, 307 ), true ) ? $type : 301;
			Redirects::add( $source, $target, $safe_type );
		}

		wp_safe_redirect(
			add_query_arg( 'updated', '1', admin_url( 'admin.php?page=' . self::PAGE_SLUG ) )
		);
		exit;
	}

	public static function handle_delete(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'opengunstore' ) );
		}

		check_admin_referer( 'ffl_seo_redirect' );

		$id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		Redirects::delete( $id );

		wp_safe_redirect(
			add_query_arg( 'updated', '1', admin_url( 'admin.php?page=' . self::PAGE_SLUG ) )
		);
		exit;
	}
}
