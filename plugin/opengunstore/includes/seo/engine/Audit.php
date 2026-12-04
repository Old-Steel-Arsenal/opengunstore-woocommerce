<?php
/**
 * Pure SEO issue classifier.
 *
 * Classifies a post/product entity's SEO signals into issues with severity, and
 * (profile_issues) the local-business settings that the schema layer refuses to
 * publish. issues() has no WordPress dependencies; profile_issues() uses
 * sanitize_email(), which the unit suite stubs.
 *
 * @package FflCore\SEO
 */

declare( strict_types=1 );

namespace FflCore\SEO;

/**
 * Audit — static helper that turns a raw entity array into a list of SEO issues.
 *
 * @phpstan-type Entity array{id:int,title:string,seo_title:string,description:string,seo_description:string,focus_keyword:string,content:string,noindex:bool}
 * @phpstan-type Issue  array{code:string,severity:string,message:string}
 */
final class Audit {

	/**
	 * Length a human (and a SERP) actually sees. PURE.
	 *
	 * Titles arrive HTML-entity-encoded from WordPress, so `&#038;` measured raw
	 * counts 6 characters where the reader sees one "&". A title with a couple of
	 * ampersands or curly apostrophes was therefore over-reported by 5-6
	 * characters each and flagged too-long while sitting comfortably under 60 —
	 * and anyone trimming to satisfy the warning cut real words for no reason.
	 *
	 * Decoding here only affects MEASUREMENT; stored values are untouched.
	 */
	private static function visible_length( string $text ): int {
		return mb_strlen( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Analyse an entity and return a list of SEO issues.
	 *
	 * @param  array $entity Entity keys: id, title, seo_title, description,
	 *                       seo_description, focus_keyword, content, noindex.
	 * @return array<int, array{code:string,severity:string,message:string}>
	 */
	public static function issues( array $entity ): array {
		$issues = [];

		// Effective values: seo_* fields override their base counterpart.
		$eff_title = ( isset( $entity['seo_title'] ) && '' !== $entity['seo_title'] )
			? $entity['seo_title']
			: ( $entity['title'] ?? '' );

		$eff_desc = ( isset( $entity['seo_description'] ) && '' !== $entity['seo_description'] )
			? $entity['seo_description']
			: ( $entity['description'] ?? '' );

		// missing_title — high.
		if ( '' === $eff_title ) {
			$issues[] = [
				'code'     => 'missing_title',
				'severity' => 'high',
				'message'  => 'No title or SEO title is set.',
			];
		}

		// title_too_long — medium (only when there IS a title).
		if ( '' !== $eff_title && self::visible_length( $eff_title ) > 60 ) {
			$issues[] = [
				'code'     => 'title_too_long',
				'severity' => 'medium',
				'message'  => sprintf( 'Effective title is %d characters (limit 60).', self::visible_length( $eff_title ) ),
			];
		}

		// missing_description — high.
		if ( '' === $eff_desc ) {
			$issues[] = [
				'code'     => 'missing_description',
				'severity' => 'high',
				'message'  => 'No description or SEO description is set.',
			];
		}

		// description_too_long — medium.
		if ( '' !== $eff_desc && self::visible_length( $eff_desc ) > 160 ) {
			$issues[] = [
				'code'     => 'description_too_long',
				'severity' => 'medium',
				'message'  => sprintf( 'Effective description is %d characters (limit 160).', self::visible_length( $eff_desc ) ),
			];
		}

		// no_focus_keyword — low.
		if ( '' === ( $entity['focus_keyword'] ?? '' ) ) {
			$issues[] = [
				'code'     => 'no_focus_keyword',
				'severity' => 'low',
				'message'  => 'No focus keyword is set.',
			];
		}

		// thin_content — medium.
		$content    = $entity['content'] ?? '';
		$word_count = self::word_count( $content );
		if ( $word_count < 120 ) {
			$issues[] = [
				'code'     => 'thin_content',
				'severity' => 'medium',
				'message'  => sprintf( 'Content has %d words (minimum 120).', $word_count ),
			];
		}

		// noindexed — low (informational).
		if ( true === ( $entity['noindex'] ?? false ) ) {
			$issues[] = [
				'code'     => 'noindexed',
				'severity' => 'low',
				'message'  => 'This post/product is set to noindex.',
			];
		}

		return $issues;
	}

	/**
	 * Issues with the local-business profile settings. PURE.
	 *
	 * WHY THE MODULE NEEDS THIS AT ALL: three of the profile fields are
	 * deliberately fail-closed — unparseable hours publish no hours, an
	 * unresolvable phone publishes no telephone, an invalid e-mail is stored but
	 * not published. Silence is the right OUTPUT and precisely the wrong
	 * FEEDBACK: the admin typed something, the save succeeded, and the only
	 * symptom is a key missing from JSON-LD nobody reads by eye. Every value the
	 * schema refuses to publish is named here, on the page where it was typed.
	 *
	 * Severities reuse the dashboard's existing high/medium/low vocabulary so
	 * the same badge markup renders them.
	 *
	 * @param array<string,mixed> $settings Store::settings().
	 * @return array<int, array{code:string,severity:string,message:string}>
	 */
	public static function profile_issues( array $settings ): array {
		$issues  = array();
		$profile = (array) ( $settings['profile'] ?? array() );

		// Same predicate the schema publishes by — deliberately not a second
		// implementation of "is this a valid address", because the first time
		// these were two checks they disagreed and this banner lied.
		$email = trim( (string) ( $profile['email'] ?? '' ) );
		if ( '' !== $email && ! Frontend\Schema::is_publishable_email( $email ) ) {
			$issues[] = array(
				'code'     => 'invalid_email',
				'severity' => 'high',
				'message'  => sprintf( 'Public contact email "%s" is not a valid address — it is stored but not published. Edit it under OpenGunstore → Store.', $email ),
			);
		}

		$phone = trim( (string) ( $profile['phone'] ?? '' ) );
		if ( '' !== $phone && '' === Frontend\Schema::e164( $phone ) ) {
			$issues[] = array(
				'code'     => 'unparsed_phone',
				'severity' => 'medium',
				'message'  => sprintf( 'Business phone "%s" could not be read as a phone number, so no telephone is published. Use 254-555-0100 or +44 20 7946 0958. Edit it under OpenGunstore → Store.', $phone ),
			);
		}

		$hours = trim( (string) ( $profile['hours'] ?? '' ) );
		if ( '' !== $hours && array() === Frontend\Schema::opening_hours_spec( $hours ) ) {
			$issues[] = array(
				'code'     => 'unparsed_hours',
				'severity' => 'medium',
				'message'  => sprintf( 'Business hours "%s" could not be parsed, so no opening hours are published. Use 24-hour times, one schedule per line, e.g. Tu-Sa 10:30-18:30.', $hours ),
			);
		}

		$key = trim( (string) ( $settings['indexnow']['key'] ?? '' ) );
		if ( '' !== $key && ! IndexNow::is_valid_key( $key ) ) {
			$issues[] = array(
				'code'     => 'invalid_indexnow_key',
				'severity' => 'high',
				'message'  => 'The stored IndexNow key is not a usable key (8–128 characters, letters, digits and dashes), so IndexNow is switched off.',
			);
		}

		return $issues;
	}

	/**
	 * Count words in a string using Unicode-aware splitting.
	 */
	private static function word_count( string $text ): int {
		$trimmed = trim( $text );
		if ( '' === $trimmed ) {
			return 0;
		}
		$parts = preg_split( '/\s+/u', $trimmed );
		return is_array( $parts ) ? count( $parts ) : 0;
	}
}
