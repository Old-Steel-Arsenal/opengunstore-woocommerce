<?php
/**
 * Where checkout looks up an FFL: the data service when it answers, the
 * bundled list (FflDirectory) when it is not configured or does not answer.
 *
 * A data-service "not found" is an answer and is not second-guessed by the
 * bundled list, which is older. Only a failure to answer falls through.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class FflLookup {

	/** Transient: the last time checkout fell back to the list, {at, code}. Logged at most hourly. */
	public const FALLBACK_KEY = 'ffl_core_lookup_fallback';

	/**
	 * Transient: the data service just failed to answer and the bundled list
	 * answered instead. While it lasts the service is not asked, so an outage
	 * costs one timeout a minute rather than one per lookup.
	 */
	public const PAUSED_KEY = 'ffl_core_lookup_paused';
	public const PAUSE      = 60;

	/**
	 * @param callable():mixed $call The data-service request.
	 * @return mixed
	 */
	private static function remote( callable $call ) {
		return false !== get_transient( self::PAUSED_KEY )
			? new \WP_Error( 'ffl_core_lookup_paused', 'The data service did not answer a moment ago.' )
			: $call();
	}

	/** @return array<string,mixed>|\WP_Error */
	public static function search( string $zip, float $radius, ?string $name ) {
		return self::either(
			self::remote( static fn() => ApiClient::from_options()->search_ffls( $zip, $radius, $name ) ),
			static fn() => FflDirectory::search( $zip, $radius, $name )
		);
	}

	/** @return array<string,mixed>|\WP_Error */
	public static function search_by_license( string $license ) {
		return self::either(
			self::remote( static fn() => ApiClient::from_options()->search_ffls_by_license( $license ) ),
			static fn() => FflDirectory::search( null, 0.0, null, $license )
		);
	}

	/** @return array<string,mixed>|\WP_Error The record; array() when the license is not listed. */
	public static function get( string $license ) {
		return self::either(
			self::remote( static fn() => ApiClient::from_options()->get_ffl( $license ) ),
			static fn() => FflDirectory::get( $license )
		);
	}

	/**
	 * The data service's answer, or the bundled list's when the service gave
	 * none. With no list imported either, the service's own error stands.
	 *
	 * @param mixed                $remote What the data service returned.
	 * @param callable():mixed     $local  The bundled-list lookup.
	 * @return mixed
	 */
	public static function either( $remote, callable $local ) {
		if ( ! is_wp_error( $remote ) ) {
			return $remote;
		}
		$answer = $local();
		if ( 'ffl_core_lookup_paused' === $remote->get_error_code() ) {
			return $answer;
		}
		if ( 'ffl_core_not_configured' !== $remote->get_error_code() && ! is_wp_error( $answer ) ) {
			// A 4xx is the service answering that this one request was wrong; only
			// a service that did not answer is left alone for a while.
			$status = (int) ( ( (array) $remote->get_error_data() )['status'] ?? 0 );
			if ( $status < 400 || $status >= 500 ) {
				set_transient( self::PAUSED_KEY, 1, self::PAUSE );
			}
			// Staff see the last fallback on the settings page; the log gets one line an hour.
			if ( false === get_transient( self::FALLBACK_KEY ) ) {
				error_log( 'ffl-core: data service did not answer (' . $remote->get_error_code() . '), using the bundled FFL list: ' . $remote->get_error_message() );
			}
			set_transient( self::FALLBACK_KEY, array( 'at' => time(), 'code' => $remote->get_error_code() ), HOUR_IN_SECONDS );
		}
		return is_wp_error( $answer ) ? $remote : $answer;
	}
}
