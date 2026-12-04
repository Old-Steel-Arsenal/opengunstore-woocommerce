<?php
/**
 * Updates from the plugin's GitHub releases. The plugin header's Update URI
 * points at GitHub, so WordPress never asks wordpress.org about this slug and
 * instead asks the `update_plugins_github.com` filter; the answer comes from the
 * latest release, read without credentials at most every 12 hours. The
 * "View details" popup is served from the same release.
 *
 * Only a .zip asset uploaded to that repository's releases is installed. Any
 * failure (network, rate limit, no release, no such asset) means no update.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class Updater {

	public const REPO     = 'Old-Steel-Arsenal/opengunstore-woocommerce';
	public const API      = 'https://api.github.com/repos/' . self::REPO . '/releases/latest';
	public const DOWNLOAD = 'https://github.com/' . self::REPO . '/releases/download/';

	/** Transient: the latest release as release() returns it, or '' when there is none. */
	public const CACHE = 'ffl_core_update_release';

	private string $basename;
	private string $version;

	public function __construct( string $basename, string $version ) {
		$this->basename = $basename;
		$this->version  = $version;
	}

	public static function register( string $basename, string $version ): void {
		$updater = new self( $basename, $version );
		add_filter( 'update_plugins_github.com', array( $updater, 'update' ), 10, 3 );
		add_filter( 'plugins_api', array( $updater, 'details' ), 10, 3 );
	}

	/** The directory name WordPress knows the plugin by. */
	public function slug(): string {
		return dirname( $this->basename );
	}

	/**
	 * `update_plugins_github.com`: the update for this plugin, or what another
	 * plugin hooked here already answered.
	 *
	 * @param mixed  $update      False, or another plugin's answer.
	 * @param mixed  $plugin_data The plugin's header data.
	 * @param string $plugin_file The plugin being asked about.
	 * @return mixed
	 */
	public function update( $update, $plugin_data, $plugin_file ) {
		if ( $plugin_file !== $this->basename ) {
			return $update;
		}
		$release = self::release();
		if ( null === $release || null === self::newer( $release['version'], $this->version ) ) {
			return $update;
		}
		return array(
			'slug'        => $this->slug(),
			'version'     => $release['version'],
			'new_version' => $release['version'],
			'url'         => $release['url'],
			'package'     => $release['package'],
		);
	}

	/**
	 * `plugins_api`: the "View details" popup for this plugin.
	 *
	 * @param mixed  $result What an earlier filter answered (false = ask wordpress.org).
	 * @param string $action The plugins_api action.
	 * @param mixed  $args   Its arguments; `slug` names the plugin.
	 * @return mixed
	 */
	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ( $args->slug ?? '' ) !== $this->slug() ) {
			return $result;
		}
		$release = self::release();
		if ( null === $release ) {
			return $result;
		}
		return (object) array(
			'name'          => 'OpenGunstore',
			'slug'          => $this->slug(),
			'version'       => $release['version'],
			'author'        => 'OpenGunstore',
			'homepage'      => $release['url'],
			'download_link' => $release['package'],
			'last_updated'  => $release['published'],
			'sections'      => array(
				'changelog' => wpautop( esc_html( $release['notes'] ) ),
			),
		);
	}

	/**
	 * The version to offer: the release's, when it is newer than the installed
	 * one, else null. A leading "v" on the tag is ignored.
	 */
	public static function newer( string $tag, string $installed ): ?string {
		$version = ltrim( trim( $tag ), 'vV' );
		if ( 1 !== preg_match( '/^\d+(\.\d+)*$/', $version ) ) {
			return null;
		}
		return version_compare( $version, $installed, '>' ) ? $version : null;
	}

	/**
	 * The first .zip asset uploaded to this repository's releases, or null. Any
	 * other address, however it is spelled, is not installed.
	 *
	 * @param mixed $assets The release's `assets` list.
	 */
	public static function package( $assets ): ?string {
		foreach ( is_array( $assets ) ? $assets : array() as $asset ) {
			$url = is_array( $asset ) && is_string( $asset['browser_download_url'] ?? null ) ? $asset['browser_download_url'] : '';
			if (
				str_starts_with( $url, self::DOWNLOAD )
				&& str_ends_with( strtolower( $url ), '.zip' )
				&& ! str_contains( substr( $url, strlen( self::DOWNLOAD ) ), '..' )
			) {
				return $url;
			}
		}
		return null;
	}

	/**
	 * The latest release, cached for 12 hours, failures included.
	 *
	 * @return array{version:string,url:string,package:string,notes:string,published:string}|null
	 */
	public static function release(): ?array {
		$cached = get_transient( self::CACHE );
		// The cached address is checked again: the cache is a row anyone who can
		// write options can change, and this address is what gets installed.
		if ( is_array( $cached ) && null !== self::package( array( array( 'browser_download_url' => $cached['package'] ?? null ) ) ) ) {
			return $cached;
		}
		if ( '' === $cached ) {
			return null;
		}
		$release = self::fetch();
		set_transient( self::CACHE, $release ?? '', 12 * HOUR_IN_SECONDS );
		return $release;
	}

	/**
	 * One request to GitHub, no credentials.
	 *
	 * @return array{version:string,url:string,package:string,notes:string,published:string}|null
	 */
	private static function fetch(): ?array {
		// lazy: no signature/checksum check, trusts GitHub TLS; later attach sha256 to releases and verify.
		$response = wp_remote_get(
			self::API,
			array(
				'timeout' => 10,
				'headers' => array( 'Accept' => 'application/vnd.github+json' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! empty( $body['draft'] ) || ! empty( $body['prerelease'] ) ) {
			return null;
		}
		$version = self::newer( is_string( $body['tag_name'] ?? null ) ? $body['tag_name'] : '', '0' );
		$package = self::package( $body['assets'] ?? null );
		if ( null === $version || null === $package ) {
			return null;
		}
		$url = is_string( $body['html_url'] ?? null ) && str_starts_with( $body['html_url'], 'https://github.com/' . self::REPO . '/' )
			? $body['html_url']
			: 'https://github.com/' . self::REPO . '/releases';
		return array(
			'version'   => $version,
			'url'       => $url,
			'package'   => $package,
			'notes'     => is_string( $body['body'] ?? null ) ? $body['body'] : '',
			'published' => is_string( $body['published_at'] ?? null ) ? $body['published_at'] : '',
		);
	}
}
