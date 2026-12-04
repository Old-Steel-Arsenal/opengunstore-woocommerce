<?php
/**
 * SEO Settings admin submenu page.
 *
 * Renders a tabbed form over the fields defined in Settings_Fields::schema()
 * and persists validated data via Store::update_settings(). Uses admin-post.php
 * (not the WP Settings API) so the single ffl_seo option stays as a nested
 * array managed entirely by FflCore\SEO\Store.
 *
 * Styling: the "Gunmetal & Brass" design system (see assets/seo-admin.css).
 *
 * @package FflCore\SEO\Admin
 */

declare( strict_types=1 );

namespace FflCore\SEO\Admin;

defined( 'ABSPATH' ) || exit;

use FflCore\SEO\Store;
use FflCore\SettingsPage;

final class Settings_Page {

	public const PAGE_SLUG = 'ffl-seo-settings';

	/** Tab/section metadata, in display order. */
	private const SECTIONS = array(
		'general'   => array( 'label' => 'General',        'icon' => 'settings', 'title' => 'Title formatting' ),
		'templates' => array( 'label' => 'Templates',      'icon' => 'layout',   'title' => 'Title & description templates' ),
		'social'    => array( 'label' => 'Social',         'icon' => 'globe',    'title' => 'Social profiles' ),
		'local'     => array( 'label' => 'Local business', 'icon' => 'map-pin',  'title' => 'Local business profile' ),
		'advanced'  => array( 'label' => 'Advanced',       'icon' => 'shield',   'title' => 'Advanced' ),
	);

	/** Field keys rendered in a monospace control (codes / templates / URLs). */
	private const MONO_KEYS = array(
		'separator',
		'title_tmpl.product',
		'title_tmpl.page',
		'title_tmpl.post',
		'desc_tmpl.product',
		'desc_tmpl.page',
		'title_tmpl.shop',
		'desc_tmpl.shop',
		'advanced.robots_txt',
		'profile.sameas',
		'indexnow.key',
	);

	// ── Bootstrapping ─────────────────────────────────────────────────────────

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_post_ffl_seo_save_settings', array( self::class, 'handle_save' ) );
	}

	public static function add_menu(): void {
		add_submenu_page(
			SettingsPage::PAGE_SLUG,
			__( 'SEO Settings', 'opengunstore' ),
			__( 'SEO', 'opengunstore' ),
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

		$current = Store::settings();
		$schema  = Settings_Fields::schema();

		// Group fields by section in schema order.
		$by_section = array();
		foreach ( $schema as $field ) {
			$by_section[ $field['section'] ][] = $field;
		}

		$saved    = isset( $_GET['updated'] ) && '1' === $_GET['updated']; // phpcs:ignore WordPress.Security.NonceVerification
		$rejected = isset( $_GET['rejected'] ) && 'indexnow.key' === $_GET['rejected']; // phpcs:ignore WordPress.Security.NonceVerification
		$first = true;
		?>
		<div class="wrap">
			<div class="ffl-seo">

				<div class="ffl-head">
					<div>
						<h1 class="ffl-h1"><?php esc_html_e( 'SEO Settings', 'opengunstore' ); ?></h1>
						<p class="ffl-sub"><?php esc_html_e( 'Titles, descriptions, social, and local business profile.', 'opengunstore' ); ?></p>
					</div>
				</div>

				<?php if ( $saved ) : ?>
					<div class="ffl-notice" style="margin-bottom:20px;">
						<?php echo Icons::svg( 'check-circle', 17 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<?php esc_html_e( 'SEO settings saved.', 'opengunstore' ); ?>
					</div>
				<?php endif; ?>

				<?php if ( $rejected ) : ?>
					<div class="ffl-notice" style="margin-bottom:20px;">
						<?php echo Icons::svg( 'alert-triangle', 17 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<?php esc_html_e( 'The IndexNow key was not saved: it contains characters the protocol does not allow (letters, digits and dashes only). The previous key is unchanged.', 'opengunstore' ); ?>
					</div>
				<?php endif; ?>

				<?php
				/*
				 * Values this module refuses to publish. Several profile fields
				 * are fail-closed by design — unparseable hours publish no hours
				 * at all — and without this the only symptom is a key missing
				 * from JSON-LD nobody reads by eye.
				 */
				$profile_issues = \FflCore\SEO\Audit::profile_issues( $current );
				?>
				<?php if ( $profile_issues ) : ?>
					<section class="ffl-card" style="margin-bottom:22px;">
						<div class="ffl-card__body">
							<div class="ffl-issues">
								<?php foreach ( $profile_issues as $issue ) : ?>
									<?php
									$sev = (string) ( $issue['severity'] ?? 'low' );
									$sev = in_array( $sev, array( 'high', 'medium', 'low' ), true ) ? $sev : 'low';
									?>
									<div class="ffl-issue" data-sev="<?php echo esc_attr( $sev ); ?>">
										<span class="ffl-badge ffl-badge--<?php echo esc_attr( $sev ); ?>">
											<span class="ffl-badge__dot"></span><?php echo esc_html( ucfirst( $sev ) ); ?>
										</span>
										<span class="ffl-issue__msg"><?php echo esc_html( (string) ( $issue['message'] ?? '' ) ); ?></span>
									</div>
								<?php endforeach; ?>
							</div>
						</div>
					</section>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'ffl_seo_settings' ); ?>
					<input type="hidden" name="action" value="ffl_seo_save_settings" />

					<div role="tablist" class="ffl-tabs" style="margin-bottom:22px;">
						<?php foreach ( self::SECTIONS as $section_id => $meta ) : ?>
							<?php if ( empty( $by_section[ $section_id ] ) ) : ?>
								<?php continue; ?>
							<?php endif; ?>
							<button type="button" role="tab" class="ffl-tab<?php echo $first ? ' ffl-tab--active' : ''; ?>" data-tab="<?php echo esc_attr( $section_id ); ?>" aria-selected="<?php echo $first ? 'true' : 'false'; ?>">
								<?php echo Icons::svg( $meta['icon'], 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
								<?php echo esc_html( $meta['label'] ); ?>
							</button>
							<?php $first = false; ?>
						<?php endforeach; ?>
					</div>

					<?php
					$first = true;
					foreach ( self::SECTIONS as $section_id => $meta ) :
						if ( empty( $by_section[ $section_id ] ) ) {
							continue;
						}
						?>
						<div class="ffl-tabpanel<?php echo $first ? ' is-active' : ''; ?>" data-tab="<?php echo esc_attr( $section_id ); ?>">
							<section class="ffl-card">
								<div class="ffl-card__head">
									<div class="ffl-card__heading">
										<span class="ffl-card__icon"><?php echo Icons::svg( $meta['icon'], 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
										<div>
											<div class="ffl-card__eyebrow ffl-eyebrow"><?php echo esc_html( $meta['label'] ); ?></div>
											<h2 class="ffl-card__title"><?php echo esc_html( $meta['title'] ); ?></h2>
										</div>
									</div>
								</div>
								<div class="ffl-card__body">
									<div class="ffl-form-col">
										<?php if ( 'templates' === $section_id ) : ?>
											<div class="ffl-tokens">
												<?php
												$tokens = array(
													'%title%'    => __( 'Post/product title', 'opengunstore' ),
													'%sep%'      => __( 'Separator', 'opengunstore' ),
													'%sitename%' => __( 'Site name', 'opengunstore' ),
													'%excerpt%'  => __( 'Excerpt', 'opengunstore' ),
													'%category%' => __( 'Primary category', 'opengunstore' ),
												);
												foreach ( $tokens as $token => $desc ) :
													?>
													<span class="ffl-token" title="<?php echo esc_attr( $desc ); ?>"><?php echo esc_html( $token ); ?></span>
												<?php endforeach; ?>
											</div>
										<?php endif; ?>

										<?php foreach ( $by_section[ $section_id ] as $field ) : ?>
											<?php self::render_field( $field, $current ); ?>
										<?php endforeach; ?>
									</div>
								</div>
							</section>
						</div>
						<?php
						$first = false;
					endforeach;
					?>

					<div class="ffl-savebar">
						<button type="reset" class="ffl-btn ffl-btn--ghost"><?php esc_html_e( 'Discard', 'opengunstore' ); ?></button>
						<button type="submit" class="ffl-btn ffl-btn--primary">
							<?php echo Icons::svg( 'check', 16 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<?php esc_html_e( 'Save SEO settings', 'opengunstore' ); ?>
						</button>
					</div>
				</form>

			</div>
		</div>
		<?php
	}

	// ── Field rendering ───────────────────────────────────────────────────────

	/**
	 * Render a single form field as a .ffl-field block.
	 *
	 * @param array<string,mixed> $field   Schema field definition.
	 * @param array<string,mixed> $current Current stored settings.
	 */
	private static function render_field( array $field, array $current ): void {
		$dot_key   = (string) $field['key'];
		$html_id   = 'ffl_seo_' . str_replace( '.', '_', $dot_key );
		$html_name = 'ffl_seo[' . esc_attr( $dot_key ) . ']';
		$value     = self::resolve_value( $dot_key, $current );
		$is_mono   = in_array( $dot_key, self::MONO_KEYS, true );
		$mono_cls  = $is_mono ? ' is-mono' : '';
		$narrow    = 'separator' === $dot_key;
		$help      = '';
		?>
		<div class="ffl-field<?php echo $narrow ? ' ffl-field--narrow' : ''; ?>">
			<label class="ffl-field__label" for="<?php echo esc_attr( $html_id ); ?>"><?php echo esc_html( (string) $field['label'] ); ?></label>
			<?php
			switch ( $field['type'] ) {
				case 'textarea':
					if ( is_array( $value ) ) {
						$value = implode( "\n", $value );
					}
					printf(
						'<textarea id="%s" name="%s" rows="4" class="ffl-textarea%s">%s</textarea>',
						esc_attr( $html_id ),
						$html_name, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built.
						esc_attr( $mono_cls ),
						esc_textarea( (string) $value )
					);
					if ( 'profile.sameas' === $dot_key ) {
						$help = __( 'One profile URL per line — feeds LocalBusiness schema.', 'opengunstore' );
					} elseif ( 'profile.hours' === $dot_key ) {
						$help = __( 'One schedule per line, 24-hour times: "Tu-Sa 10:30-18:30". Days may be Mo/Tue/Tuesday, a range (Tu-Sa) or a list (Mo,We,Fr). AM/PM is not accepted. Anything unparseable publishes no opening hours at all — the audit above says so when that happens.', 'opengunstore' );
					} elseif ( 'profile.description' === $dot_key ) {
						$help = __( 'One or two sentences describing the business. Falls back to the site tagline.', 'opengunstore' );
					} elseif ( 'advanced.robots_txt' === $dot_key ) {
						$help = __( 'Appended to the generated robots.txt.', 'opengunstore' );
					}
					break;

				case 'number':
					printf(
						'<div class="ffl-field__wrap" style="max-width:160px;"><input type="number" id="%s" name="%s" value="%s" class="ffl-input" /></div>',
						esc_attr( $html_id ),
						$html_name, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built.
						esc_attr( (string) $value )
					);
					break;

				case 'image':
					printf(
						'<div class="ffl-field__wrap" style="max-width:200px;"><input type="number" id="%s" name="%s" value="%s" class="ffl-input" min="0" /><span class="ffl-field__affix ffl-field__affix--suffix">ID</span></div>',
						esc_attr( $html_id ),
						$html_name, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built.
						esc_attr( (string) $value )
					);
					$help = __( 'Attachment ID used when a page has no image (0 = none).', 'opengunstore' );
					break;

				case 'text':
				default:
					$prefix = 'social.twitter' === $dot_key ? '@' : '';
					echo '<div class="ffl-field__wrap">';
					if ( '' !== $prefix ) {
						echo '<span class="ffl-field__affix">' . esc_html( $prefix ) . '</span>';
					}
					printf(
						'<input type="text" id="%s" name="%s" value="%s" class="ffl-input%s" />',
						esc_attr( $html_id ),
						$html_name, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built.
						esc_attr( (string) $value ),
						esc_attr( $mono_cls )
					);
					echo '</div>';
					if ( 'profile.alternate_name' === $dot_key ) {
						$help = __( 'Initialism or trading name. Empty = not stated.', 'opengunstore' );
					} elseif ( 'profile.area_served' === $dot_key ) {
						$help = __( 'Comma-separated; each becomes a City in the store\'s structured data, e.g. "Plano TX, Dallas-Fort Worth". Do not put a comma inside one area — each comma starts a new one.', 'opengunstore' );
					} elseif ( 'indexnow.key' === $dot_key ) {
						printf(
							'<p class="ffl-field__meta"><button type="button" class="ffl-btn ffl-btn--ghost" data-ffl-keygen="%s">%s</button></p>',
							esc_attr( $html_id ),
							esc_html__( 'Generate', 'opengunstore' )
						);
						$help = __( 'Announces changed URLs to Bing, Yandex, Seznam and Naver — Google does not use IndexNow. Generate a key, save, then confirm it is served at /<key>.txt. Empty switches the whole feature off.', 'opengunstore' );
					}
					break;
			}
			?>
			<?php if ( '' !== $help ) : ?>
				<div class="ffl-field__meta"><span class="ffl-field__help"><?php echo esc_html( $help ); ?></span></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Resolve a dot-path key against the nested settings array.
	 *
	 * Handles one level of nesting (top.sub). Returns '' when not set.
	 *
	 * @param string              $dot_key e.g. 'social.twitter' or 'separator'.
	 * @param array<string,mixed> $settings
	 * @return mixed
	 */
	private static function resolve_value( string $dot_key, array $settings ): mixed {
		$pos = strpos( $dot_key, '.' );
		if ( false === $pos ) {
			return $settings[ $dot_key ] ?? '';
		}
		$top = substr( $dot_key, 0, $pos );
		$sub = substr( $dot_key, $pos + 1 );
		if ( isset( $settings[ $top ] ) && is_array( $settings[ $top ] ) ) {
			return $settings[ $top ][ $sub ] ?? '';
		}
		return '';
	}

	// ── Save handler ──────────────────────────────────────────────────────────

	public static function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'opengunstore' ) );
		}

		check_admin_referer( 'ffl_seo_settings' );

		$raw = isset( $_POST['ffl_seo'] ) && is_array( $_POST['ffl_seo'] )
			? wp_unslash( $_POST['ffl_seo'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			: array();

		$clean = Settings_Fields::sanitize( (array) $raw, Store::settings() );
		Store::update_settings( $clean );

		// A refused value is otherwise indistinguishable from a save that
		// happened to change nothing.
		$rejected = Settings_Fields::rejected_keys( (array) $raw );
		$args     = array( 'updated' => '1' );
		if ( in_array( 'indexnow.key', $rejected, true ) ) {
			$args['rejected'] = 'indexnow.key';
		}

		$referer  = wp_get_referer();
		$redirect = $referer
			? add_query_arg( $args, $referer )
			: add_query_arg(
				array_merge( array( 'page' => self::PAGE_SLUG ), $args ),
				admin_url( 'admin.php' )
			);

		wp_safe_redirect( $redirect );
		exit;
	}
}
