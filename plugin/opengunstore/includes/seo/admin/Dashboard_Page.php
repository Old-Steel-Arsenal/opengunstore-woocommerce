<?php
/**
 * SEO Health dashboard admin page.
 *
 * Registers an "SEO Health" submenu under the FflCore Settings menu and
 * renders a site-wide audit report — a derived site score, severity stat
 * tiles, and a per-entity issues table filterable by severity.
 *
 * Styling: the "Gunmetal & Brass" design system (see assets/seo-admin.css).
 *
 * @package FflCore\SEO\Admin
 */

declare( strict_types=1 );

namespace FflCore\SEO\Admin;

defined( 'ABSPATH' ) || exit;

use FflCore\SEO\Service;
use FflCore\SettingsPage;

final class Dashboard_Page {

	public const PAGE_SLUG = 'ffl-seo-health';

	/** Per-issue score penalties used to derive the display-only site score. */
	private const PENALTY = array(
		'high'   => 20,
		'medium' => 10,
		'low'    => 3,
	);

	// ── Bootstrapping ─────────────────────────────────────────────────────────

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
	}

	public static function add_menu(): void {
		add_submenu_page(
			SettingsPage::PAGE_SLUG,
			__( 'SEO Health', 'opengunstore' ),
			__( 'SEO Health', 'opengunstore' ),
			'edit_products',
			self::PAGE_SLUG,
			array( self::class, 'render' )
		);
	}

	// ── Render ────────────────────────────────────────────────────────────────

	public static function render(): void {
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'opengunstore' ) );
		}

		$report  = Service::audit_site( array( 'limit' => 100 ) );
		$scanned = (int) ( $report['scanned'] ?? 0 );
		$counts  = $report['counts'] ?? array( 'high' => 0, 'medium' => 0, 'low' => 0 );
		$issues  = is_array( $report['issues'] ?? null ) ? $report['issues'] : array();

		$high   = (int) ( $counts['high'] ?? 0 );
		$medium = (int) ( $counts['medium'] ?? 0 );
		$low    = (int) ( $counts['low'] ?? 0 );
		$total  = $high + $medium + $low;
		$score  = self::site_score( $scanned, $issues );
		?>
		<div class="wrap">
			<div class="ffl-seo">

				<div class="ffl-head">
					<div>
						<h1 class="ffl-h1"><?php esc_html_e( 'SEO Health', 'opengunstore' ); ?></h1>
						<p class="ffl-sub"><?php esc_html_e( 'Site-wide audit of your product catalog.', 'opengunstore' ); ?></p>
					</div>
				</div>

				<div class="ffl-stack">

					<!-- Score + stat tiles -->
					<div class="ffl-overview">
						<section class="ffl-card">
							<div class="ffl-card__body ffl-score-card">
								<?php
								echo self::score_ring( $score, 104, 9 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
								?>
								<div>
									<div class="ffl-eyebrow" style="margin-bottom:4px;"><?php esc_html_e( 'Site SEO score', 'opengunstore' ); ?></div>
									<div style="font-size:14px;color:var(--text-muted);line-height:1.5;">
										<?php
										printf(
											/* translators: %s: number of products scanned (already bolded). */
											esc_html__( 'Weighted across %s products. Resolve high-severity issues first.', 'opengunstore' ),
											'<strong style="color:var(--text-strong);">' . esc_html( (string) $scanned ) . '</strong>'
										);
										?>
									</div>
								</div>
							</div>
						</section>

						<div class="ffl-stats">
							<?php
							self::stat_tile( __( 'Scanned', 'opengunstore' ), (string) $scanned, __( 'products', 'opengunstore' ), 'default', 'package' );
							self::stat_tile( __( 'High', 'opengunstore' ), (string) $high, __( 'fix first', 'opengunstore' ), 'bad', 'alert-triangle' );
							self::stat_tile( __( 'Medium', 'opengunstore' ), (string) $medium, __( 'should fix', 'opengunstore' ), 'warn', 'minus' );
							self::stat_tile( __( 'Low', 'opengunstore' ), (string) $low, __( 'optional', 'opengunstore' ), 'good', 'check-circle' );
							?>
						</div>
					</div>

					<?php if ( empty( $issues ) ) : ?>

						<section class="ffl-card">
							<div class="ffl-card__body">
								<div class="ffl-notice">
									<?php echo Icons::svg( 'check-circle', 17 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
									<?php esc_html_e( 'All clear — no SEO issues found.', 'opengunstore' ); ?>
								</div>
							</div>
						</section>

					<?php else : ?>

						<section class="ffl-card">
							<div class="ffl-card__head">
								<div class="ffl-card__heading">
									<span class="ffl-card__icon"><?php echo Icons::svg( 'search', 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
									<div>
										<div class="ffl-card__eyebrow ffl-eyebrow"><?php esc_html_e( 'Audit results', 'opengunstore' ); ?></div>
										<h2 class="ffl-card__title">
											<?php
											printf(
												/* translators: 1: total issue count, 2: number of products with issues. */
												esc_html__( '%1$d issues across %2$d products', 'opengunstore' ),
												(int) $total,
												count( $issues )
											);
											?>
										</h2>
									</div>
								</div>
							</div>

							<div class="ffl-filterbar">
								<button type="button" class="ffl-pill is-active" data-sev="all"><?php /* translators: %d: number of issues. */ printf( esc_html__( 'All %d', 'opengunstore' ), (int) $total ); ?></button>
								<button type="button" class="ffl-pill" data-sev="high"><?php /* translators: %d: number of issues. */ printf( esc_html__( 'High %d', 'opengunstore' ), (int) $high ); ?></button>
								<button type="button" class="ffl-pill" data-sev="medium"><?php /* translators: %d: number of issues. */ printf( esc_html__( 'Medium %d', 'opengunstore' ), (int) $medium ); ?></button>
								<button type="button" class="ffl-pill" data-sev="low"><?php /* translators: %d: number of issues. */ printf( esc_html__( 'Low %d', 'opengunstore' ), (int) $low ); ?></button>
							</div>

							<table class="ffl-table">
								<thead>
									<tr>
										<th style="width:38%;"><?php esc_html_e( 'Product', 'opengunstore' ); ?></th>
										<th><?php esc_html_e( 'Issues', 'opengunstore' ); ?></th>
										<th class="ffl-right" style="width:90px;"></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $issues as $entity ) : ?>
										<?php
										$entity_id     = (int) ( $entity['id'] ?? 0 );
										$entity_title  = (string) ( $entity['title'] ?? '' );
										$edit_link     = $entity_id > 0 ? get_edit_post_link( $entity_id ) : '';
										$entity_issues = is_array( $entity['issues'] ?? null ) ? $entity['issues'] : array();
										?>
										<tr data-issue-row>
											<td>
												<?php if ( $edit_link ) : ?>
													<a class="ffl-link" href="<?php echo esc_url( $edit_link ); ?>" style="color:var(--text-strong);font-weight:600;"><?php echo esc_html( $entity_title ); ?></a>
												<?php else : ?>
													<span style="color:var(--text-strong);font-weight:600;"><?php echo esc_html( $entity_title ); ?></span>
												<?php endif; ?>
											</td>
											<td>
												<div class="ffl-issues">
													<?php foreach ( $entity_issues as $issue ) : ?>
														<?php
														$sev = (string) ( $issue['severity'] ?? 'low' );
														$sev = in_array( $sev, array( 'high', 'medium', 'low' ), true ) ? $sev : 'low';
														$msg = (string) ( $issue['message'] ?? '' );
														?>
														<div class="ffl-issue" data-sev="<?php echo esc_attr( $sev ); ?>">
															<span class="ffl-badge ffl-badge--<?php echo esc_attr( $sev ); ?>">
																<span class="ffl-badge__dot"></span><?php echo esc_html( ucfirst( $sev ) ); ?>
															</span>
															<span class="ffl-issue__msg"><?php echo esc_html( $msg ); ?></span>
														</div>
													<?php endforeach; ?>
												</div>
											</td>
											<td class="ffl-right">
												<?php if ( $edit_link ) : ?>
													<a class="ffl-link" href="<?php echo esc_url( $edit_link ); ?>" style="display:inline-flex;align-items:center;gap:4px;">
														<?php esc_html_e( 'Edit', 'opengunstore' ); ?> <?php echo Icons::svg( 'chevron-right', 14 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
													</a>
												<?php endif; ?>
											</td>
										</tr>
									<?php endforeach; ?>
								</tbody>
							</table>
						</section>

					<?php endif; ?>

				</div>
			</div>
		</div>
		<?php
	}

	// ── Helpers ─────────────────────────────────────────────────────────────────

	/**
	 * Derive a display-only 0–100 site score from the audit report.
	 *
	 * Each scanned product starts at 100; per-issue penalties (high 20, medium 10,
	 * low 3) are subtracted and floored at 0; products with no issues count as 100.
	 * The score is the rounded mean across scanned products. Returns null when
	 * nothing was scanned. This never reads or writes per-product score meta — it
	 * is purely a presentation aggregate of the report already fetched.
	 *
	 * @param int                              $scanned Number of products scanned.
	 * @param array<int,array<string,mixed>>   $issues  Entities that have issues.
	 */
	private static function site_score( int $scanned, array $issues ): ?int {
		if ( $scanned <= 0 ) {
			return null;
		}

		$sum         = 0;
		$with_issues = 0;

		foreach ( $issues as $entity ) {
			$entity_issues = is_array( $entity['issues'] ?? null ) ? $entity['issues'] : array();
			$penalty       = 0;
			foreach ( $entity_issues as $issue ) {
				$sev      = (string) ( $issue['severity'] ?? 'low' );
				$penalty += self::PENALTY[ $sev ] ?? self::PENALTY['low'];
			}
			$sum += max( 0, 100 - $penalty );
			++$with_issues;
		}

		// Clean products (scanned but not in the issues list) score 100 each.
		$clean = max( 0, $scanned - $with_issues );
		$sum  += $clean * 100;

		return (int) round( $sum / $scanned );
	}

	/**
	 * Render the circular score ring as inline SVG. Null score shows an em dash.
	 */
	private static function score_ring( ?int $score, int $size, int $stroke ): string {
		$band = static function ( ?int $s ): string {
			if ( null === $s ) {
				return 'var(--text-faint)';
			}
			return $s >= 70 ? 'var(--green-500)' : ( $s >= 40 ? 'var(--amber-500)' : 'var(--red-500)' );
		};

		$color   = $band( $score );
		$clamped = null === $score ? 0 : max( 0, min( 100, $score ) );
		$r       = ( $size - $stroke ) / 2;
		$circ    = 2 * M_PI * $r;
		$dash    = ( $clamped / 100 ) * $circ;
		$center  = $size / 2;

		ob_start();
		?>
		<div class="ffl-score-ring" style="width:<?php echo (int) $size; ?>px;height:<?php echo (int) $size; ?>px;">
			<svg width="<?php echo (int) $size; ?>" height="<?php echo (int) $size; ?>">
				<circle cx="<?php echo esc_attr( (string) $center ); ?>" cy="<?php echo esc_attr( (string) $center ); ?>" r="<?php echo esc_attr( (string) $r ); ?>" fill="none" stroke="var(--ink-150)" stroke-width="<?php echo (int) $stroke; ?>"></circle>
				<circle cx="<?php echo esc_attr( (string) $center ); ?>" cy="<?php echo esc_attr( (string) $center ); ?>" r="<?php echo esc_attr( (string) $r ); ?>" fill="none" stroke="<?php echo esc_attr( $color ); ?>" stroke-width="<?php echo (int) $stroke; ?>" stroke-linecap="round" stroke-dasharray="<?php echo esc_attr( $dash . ' ' . $circ ); ?>"></circle>
			</svg>
			<div class="ffl-score-ring__val">
				<span class="ffl-score-ring__num" style="font-size:<?php echo esc_attr( (string) round( $size * 0.34 ) ); ?>px;color:<?php echo esc_attr( $color ); ?>;">
					<?php echo null === $score ? '&mdash;' : esc_html( (string) $clamped ); ?>
				</span>
				<?php if ( null !== $score ) : ?>
					<span class="ffl-score-ring__den">/ 100</span>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Echo a single stat tile.
	 */
	private static function stat_tile( string $label, string $value, string $sub, string $tone, string $icon ): void {
		$tone_class = in_array( $tone, array( 'bad', 'warn', 'good' ), true ) ? ' ffl-stat--' . $tone : '';
		?>
		<div class="ffl-stat<?php echo esc_attr( $tone_class ); ?>">
			<div class="ffl-stat__top">
				<span class="ffl-stat__label"><?php echo esc_html( $label ); ?></span>
				<span class="ffl-stat__icon"><?php echo Icons::svg( $icon, 17 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
			</div>
			<div class="ffl-stat__value"><?php echo esc_html( $value ); ?></div>
			<div class="ffl-stat__sub"><?php echo esc_html( $sub ); ?></div>
		</div>
		<?php
	}
}
