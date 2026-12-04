<?php
/**
 * [osa_sell_form] — the We Buy Guns submission form.
 *
 * Markup follows the osa-arsenal theme's form vocabulary (.osa-form-grid,
 * .osa-mono-caps labels, .osa-btn, .osa-filter-checkbox) so the form reads as
 * native theme UI; sell-form.css restates those rules scoped to the form so
 * the plugin still renders sanely if the theme ever changes.
 *
 * No nonce is embedded here — the page is LiteSpeed-cacheable and the JS
 * fetches a fresh token from admin-ajax instead (see SellAjax).
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class SellForm {

	public const SHORTCODE = 'osa_sell_form';

	private bool $enqueued = false;

	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue' ) );
	}

	public function maybe_enqueue(): void {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_post();
		if ( ! $post || ! has_shortcode( (string) $post->post_content, self::SHORTCODE ) ) {
			return;
		}
		$this->enqueue();
	}

	/**
	 * Idempotent; also called from render() so the assets load even when the
	 * shortcode appears outside post_content (pattern, widget, block template).
	 */
	public function enqueue(): void {
		if ( $this->enqueued ) {
			return;
		}
		$this->enqueued = true;
		wp_enqueue_style(
			'ffl-core-sell-form',
			FFL_CORE_URL . 'public/assets/css/sell-form.css',
			array(),
			FFL_CORE_VERSION
		);
		wp_enqueue_script(
			'ffl-core-sell-form',
			FFL_CORE_URL . 'public/assets/js/sell-form.js',
			array(),
			FFL_CORE_VERSION,
			true
		);
		wp_localize_script(
			'ffl-core-sell-form',
			'osaSellConfig',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'submitAction'  => SellAjax::ACTION_SUBMIT,
				'tokenAction'   => SellAjax::ACTION_TOKEN,
				'maxFiles'      => SellAjax::MAX_PHOTOS,
				// Rules the browser must mirror exactly — sent, never re-typed in JS.
				'zipPattern'    => SellSubmission::ZIP_PATTERN,
				'maxFileBytes'  => self::max_file_bytes(),
				'maxTotalBytes' => self::max_total_bytes(),
				'allowedTypes'  => DocumentStorage::SELL_ALLOWED_MIMES,
				'i18n'          => array(
					'errRequired'   => __( 'Required.', 'opengunstore' ),
					'errEmail'      => __( 'Please enter a valid email address.', 'opengunstore' ),
					'errPhone'      => __( 'Please use digits, spaces, and + ( ) - . only.', 'opengunstore' ),
					'errZip'        => __( 'Please enter a 5- or 9-digit US ZIP code.', 'opengunstore' ),
					'errAck'        => __( 'Please confirm before sending.', 'opengunstore' ),
					'errPhotoNone'  => __( 'Please add at least one photo.', 'opengunstore' ),
					'errPhotoType'  => __( 'Photos must be JPG, PNG, or WebP.', 'opengunstore' ),
					/* translators: %s max size like "8 MB" */
					'errPhotoSize'  => sprintf( __( 'Each photo must be %s or smaller.', 'opengunstore' ), size_format( self::max_file_bytes() ) ),
					/* translators: %d max number of photos */
					'errPhotoCount' => sprintf( __( 'You can add up to %d photos.', 'opengunstore' ), SellAjax::MAX_PHOTOS ),
					'errPhotoDup'   => __( 'That photo is already added.', 'opengunstore' ),
					'errTotalSize'  => __( 'Photos are too large to send together — remove one and try again.', 'opengunstore' ),
					'errSummary'    => __( 'Please fix the highlighted fields.', 'opengunstore' ),
					'errGeneric'    => __( 'Something went wrong — please try again.', 'opengunstore' ),
					'sending'       => __( 'Sending…', 'opengunstore' ),
					'removePhoto'   => __( 'Remove photo', 'opengunstore' ),
					'successTitle'  => __( 'Request received.', 'opengunstore' ),
					/* translators: 1: reference code, 2: email address */
					'successBody'   => __( 'Your reference code is %1$s. We review every submission and will reply to %2$s within 2 business days.', 'opengunstore' ),
				),
			)
		);
	}

	/**
	 * Effective per-photo cap: our 8 MB policy, or lower if PHP's own upload
	 * limits are tighter — otherwise the browser sends files PHP silently
	 * rejects and the user gets an unexplained failure.
	 */
	public static function max_file_bytes(): int {
		// Constant for the process; memoize so wp_max_upload_size() (ini_get +
		// filters) isn't recomputed at each of the three render call sites.
		static $bytes = null;
		if ( null === $bytes ) {
			$bytes = (int) min( DocumentStorage::SELL_MAX_BYTES, wp_max_upload_size() );
		}
		return $bytes;
	}

	/**
	 * Effective whole-payload cap: 40 MB policy or post_max_size minus a
	 * margin for the non-file fields and multipart framing. Exceeding
	 * post_max_size makes PHP drop the entire body, so stay clearly under.
	 */
	public static function max_total_bytes(): int {
		$post_max = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		$cap      = 40 * 1024 * 1024;
		if ( $post_max > 0 ) {
			$cap = (int) min( $cap, $post_max - 512 * 1024 );
		}
		return max( $cap, 1024 * 1024 );
	}

	public function render(): string {
		$this->enqueue();
		$types      = SellSubmission::TYPES;
		$methods    = SellSubmission::contact_method_options();
		$conditions = SellSubmission::SELLER_CONDITIONS;
		$states     = RestrictedStates::states_table( 'US' );
		ob_start();
		?>
		<div class="osa-sell-wrap">
		<form id="osa-sell-form" class="osa-sell-form" novalidate>
			<div class="osa-form-error osa-sell-error" hidden></div>

			<fieldset class="osa-sell-section">
				<legend class="osa-mono-caps"><?php esc_html_e( '01 · The Firearm', 'opengunstore' ); ?></legend>
				<div class="osa-form-grid">
					<label>
						<span class="osa-mono-caps"><?php esc_html_e( 'Firearm type *', 'opengunstore' ); ?></span>
						<select name="firearm_type" required>
							<option value=""><?php esc_html_e( 'Select…', 'opengunstore' ); ?></option>
							<?php foreach ( $types as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label>
						<span class="osa-mono-caps"><?php esc_html_e( 'Manufacturer *', 'opengunstore' ); ?></span>
						<input type="text" name="manufacturer" required maxlength="<?php echo (int) SellSubmission::MAX_MANUFACTURER; ?>" placeholder="<?php esc_attr_e( 'Smith & Wesson, Colt, Ruger…', 'opengunstore' ); ?>" />
					</label>
					<label>
						<span class="osa-mono-caps"><?php esc_html_e( 'Model *', 'opengunstore' ); ?></span>
						<input type="text" name="model" required maxlength="<?php echo (int) SellSubmission::MAX_MODEL; ?>" />
					</label>
					<label>
						<span class="osa-mono-caps"><?php esc_html_e( 'Caliber *', 'opengunstore' ); ?></span>
						<input type="text" name="caliber" required maxlength="<?php echo (int) SellSubmission::MAX_CALIBER; ?>" placeholder="<?php esc_attr_e( '9mm, .45 ACP, 12 GA…', 'opengunstore' ); ?>" />
					</label>
					<label>
						<span class="osa-mono-caps"><?php esc_html_e( 'Original box included? *', 'opengunstore' ); ?></span>
						<select name="original_box" required>
							<option value=""><?php esc_html_e( 'Select…', 'opengunstore' ); ?></option>
							<option value="yes"><?php esc_html_e( 'Yes', 'opengunstore' ); ?></option>
							<option value="no"><?php esc_html_e( 'No', 'opengunstore' ); ?></option>
						</select>
					</label>
				</div>

				<fieldset class="osa-sell-conditions" aria-describedby="osa-sell-condition-error">
					<legend class="osa-mono-caps"><?php esc_html_e( 'Condition *', 'opengunstore' ); ?></legend>
					<p class="osa-sell-help"><?php esc_html_e( 'Pick the line that best describes it — an honest grade gets you an accurate offer.', 'opengunstore' ); ?></p>
					<?php foreach ( $conditions as $value => $spec ) : ?>
						<label class="osa-filter-checkbox osa-sell-condition">
							<input type="radio" name="condition" value="<?php echo esc_attr( $value ); ?>" required />
							<span class="osa-filter-checkbox__box"></span>
							<span class="osa-sell-condition__text">
								<span class="osa-sell-condition__name"><?php echo esc_html( $spec['label'] ); ?></span>
								<span class="osa-sell-condition__help"><?php echo esc_html( $spec['help'] ); ?></span>
							</span>
						</label>
					<?php endforeach; ?>
					<div class="osa-field-error" id="osa-sell-condition-error" data-for="condition" role="alert" hidden></div>
				</fieldset>

				<div class="osa-form-grid">
					<label class="osa-sell-span2">
						<span class="osa-mono-caps"><?php esc_html_e( 'Serial number (optional)', 'opengunstore' ); ?></span>
						<input type="text" name="serial" maxlength="<?php echo (int) SellSubmission::MAX_SERIAL; ?>" autocomplete="off" />
					</label>
					<label class="osa-sell-span2">
						<span class="osa-mono-caps"><?php esc_html_e( 'Included accessories (optional)', 'opengunstore' ); ?></span>
						<textarea name="accessories" rows="4" maxlength="<?php echo (int) SellSubmission::MAX_ACCESSORIES; ?>" placeholder="<?php esc_attr_e( 'Extra magazines, optics, holster, paperwork…', 'opengunstore' ); ?>"></textarea>
					</label>
					<label class="osa-sell-span2">
						<span class="osa-mono-caps"><?php esc_html_e( 'Additional details (optional)', 'opengunstore' ); ?></span>
						<textarea name="details" rows="4" maxlength="<?php echo (int) SellSubmission::MAX_DETAILS; ?>" placeholder="<?php esc_attr_e( 'Anything else we should know — history, modifications, known faults, asking price…', 'opengunstore' ); ?>"></textarea>
					</label>
				</div>

			</fieldset>

			<fieldset class="osa-sell-section">
				<legend class="osa-mono-caps"><?php esc_html_e( '02 · Photos', 'opengunstore' ); ?></legend>
				<p class="osa-sell-help"><?php
					printf(
						/* translators: 1: max number of photos, 2: max size like "8 MB" */
						esc_html__( '1–%1$d photos · JPG, PNG or WebP · %2$s each. Show both sides, and any markings or wear.', 'opengunstore' ),
						(int) SellAjax::MAX_PHOTOS,
						esc_html( (string) size_format( self::max_file_bytes() ) )
					);
				?></p>
				<input type="file" id="osa-sell-file" accept="image/jpeg,image/png,image/webp" multiple hidden />
				<div class="osa-sell-photos-bar">
					<button type="button" class="osa-btn osa-btn--outline osa-sell-add"><?php esc_html_e( 'Add photos', 'opengunstore' ); ?></button>
					<span class="osa-sell-count osa-mono-caps">0 / <?php echo (int) SellAjax::MAX_PHOTOS; ?></span>
				</div>
				<ul class="osa-sell-thumbs"></ul>
				<div class="osa-field-error" data-for="photos" hidden></div>
			</fieldset>

			<fieldset class="osa-sell-section">
				<legend class="osa-mono-caps"><?php esc_html_e( '03 · Contact', 'opengunstore' ); ?></legend>
				<div class="osa-form-grid">
					<label class="osa-sell-span2">
						<span class="osa-mono-caps"><?php esc_html_e( 'Name *', 'opengunstore' ); ?></span>
						<input type="text" name="name" required maxlength="<?php echo (int) SellSubmission::MAX_NAME; ?>" autocomplete="name" />
					</label>
					<label>
						<span class="osa-mono-caps"><?php esc_html_e( 'Email *', 'opengunstore' ); ?></span>
						<input type="email" name="email" required maxlength="<?php echo (int) SellSubmission::MAX_EMAIL; ?>" autocomplete="email" />
					</label>
					<label>
						<span class="osa-mono-caps"><?php esc_html_e( 'Phone *', 'opengunstore' ); ?></span>
						<input type="tel" name="phone" required maxlength="<?php echo (int) SellSubmission::MAX_PHONE; ?>" autocomplete="tel" />
					</label>
					<label class="osa-sell-span2">
						<span class="osa-mono-caps"><?php esc_html_e( 'Preferred contact method *', 'opengunstore' ); ?></span>
						<select name="preferred_contact" required>
							<?php foreach ( $methods as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label class="osa-sell-span2">
						<span class="osa-mono-caps"><?php esc_html_e( 'Street address *', 'opengunstore' ); ?></span>
						<input type="text" name="address_1" required maxlength="<?php echo (int) SellSubmission::MAX_ADDRESS; ?>" autocomplete="address-line1" />
					</label>
					<label class="osa-sell-span2">
						<span class="osa-mono-caps"><?php esc_html_e( 'Apartment, suite, unit (optional)', 'opengunstore' ); ?></span>
						<input type="text" name="address_2" maxlength="<?php echo (int) SellSubmission::MAX_ADDRESS2; ?>" autocomplete="address-line2" />
					</label>
					<label class="osa-sell-span2">
						<span class="osa-mono-caps"><?php esc_html_e( 'City *', 'opengunstore' ); ?></span>
						<input type="text" name="city" required maxlength="<?php echo (int) SellSubmission::MAX_CITY; ?>" autocomplete="address-level2" />
					</label>
					<label>
						<span class="osa-mono-caps"><?php esc_html_e( 'State *', 'opengunstore' ); ?></span>
						<?php if ( ! empty( $states ) ) : ?>
							<select name="state" required autocomplete="address-level1">
								<option value=""><?php esc_html_e( 'Select…', 'opengunstore' ); ?></option>
								<?php foreach ( $states as $code => $state_name ) : ?>
									<option value="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( (string) $state_name ); ?></option>
								<?php endforeach; ?>
							</select>
						<?php else : ?>
							<?php /* WooCommerce not booted: fall back to the two-letter code the validator accepts. */ ?>
							<input type="text" name="state" required maxlength="2" autocomplete="address-level1" placeholder="<?php esc_attr_e( 'TX', 'opengunstore' ); ?>" />
						<?php endif; ?>
					</label>
					<label>
						<span class="osa-mono-caps"><?php esc_html_e( 'ZIP *', 'opengunstore' ); ?></span>
						<input type="text" name="zip" required maxlength="<?php echo (int) SellSubmission::MAX_ZIP; ?>" pattern="<?php echo esc_attr( SellSubmission::ZIP_PATTERN ); ?>" autocomplete="postal-code" placeholder="<?php esc_attr_e( '75201', 'opengunstore' ); ?>" />
					</label>
				</div>
				<p class="osa-sell-help osa-sell-help--after"><?php esc_html_e( 'We ask for your address because shipping and transfer rules differ by state — it is never published.', 'opengunstore' ); ?></p>
			</fieldset>

			<fieldset class="osa-sell-section">
				<legend class="osa-mono-caps"><?php esc_html_e( '04 · Confirm & Send', 'opengunstore' ); ?></legend>
				<label class="osa-filter-checkbox osa-sell-ack">
					<input type="checkbox" name="acknowledge" value="1" required />
					<span class="osa-filter-checkbox__box"></span>
					<span class="osa-filter-checkbox__name"><?php esc_html_e( 'I confirm this information is accurate and that I am the lawful owner of this firearm.', 'opengunstore' ); ?></span>
				</label>
				<div class="osa-sell-hp" aria-hidden="true" style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden;">
					<label><?php esc_html_e( 'Website', 'opengunstore' ); ?><input type="text" name="contact_website" tabindex="-1" autocomplete="off" /></label>
				</div>
				<div class="osa-sell-progress" hidden><div class="osa-sell-progress__bar"></div></div>
				<button type="submit" class="osa-btn osa-sell-submit"><?php esc_html_e( 'Request an Offer →', 'opengunstore' ); ?></button>
			</fieldset>
		</form>
		<div class="osa-form-msg osa-sell-success" role="status" aria-live="polite" hidden></div>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
