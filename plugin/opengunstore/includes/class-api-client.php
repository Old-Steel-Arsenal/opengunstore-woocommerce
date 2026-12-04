<?php
/**
 * HMAC-signed HTTP client for the OpenGunstore backend.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class ApiClient {

    public function __construct(
        private string $endpoint,
        private string $client_id,
        private string $hmac_secret
    ) {
        $this->endpoint = rtrim( $endpoint, '/' );
    }

    /**
     * Read the connection from options.
     *
     * There is deliberately NO fallback client id. A hardcoded one would be one
     * shop's identity baked into every install of this plugin: another store
     * would sign its calls as us until somebody noticed. Absent configuration
     * must fail locally and loudly (see request()), not impersonate.
     */
    public static function from_options(): self {
        return new self(
            (string) get_option( 'ffl_core_api_endpoint', '' ),
            (string) get_option( 'ffl_core_api_client_id', '' ),
            (string) get_option( 'ffl_core_api_hmac_secret', '' )
        );
    }

    /**
     * @return array|\WP_Error
     */
    public function search_ffls( string $zip, float $radius_miles, ?string $name = null ) {
        $payload = array(
            'zip'          => $zip,
            'radius_miles' => $radius_miles,
        );
        if ( $name !== null && $name !== '' ) {
            $payload['name'] = $name;
        }
        return $this->request( 'POST', '/v1/ffl/search', $payload );
    }

    /**
     * Dealers with exactly this license number — same search route and result
     * shape, no location. The API matches the license's stable identity, so a
     * stale expiration code (segment 5) still finds the dealer, and it keeps
     * the dealer-type filter that GET /v1/ffl/{license} does not have.
     *
     * @return array|\WP_Error
     */
    public function search_ffls_by_license( string $license_number ) {
        return $this->request( 'POST', '/v1/ffl/search', array( 'license_number' => $license_number ) );
    }

    /**
     * @return array|\WP_Error
     */
    public function get_ffl( string $license_number ) {
        // rawurlencode so a crafted license (e.g. '../sync/status', 'x?a=1') can't
        // alter the signed request path and reach a different backend route.
        return $this->request( 'GET', '/v1/ffl/' . rawurlencode( $license_number ), null );
    }

    /**
     * @return array|\WP_Error
     */
    public function sync_status( int $timeout = 10 ) {
        return $this->request( 'GET', '/v1/sync/status', null, $timeout );
    }

    /**
     * @param array<string, mixed>|null $body_data
     * @return array|\WP_Error
     */
    private function request( string $method, string $path, ?array $body_data, int $timeout = 10 ) {
        // Incomplete configuration is answered here, not by the API. Signing with
        // an empty client id or an empty secret produces a request that can only
        // come back 401, and a 401 reads as "your key is wrong" — the wrong thing
        // to tell someone who has not entered one yet.
        $missing = array();
        if ( '' === $this->endpoint ) {
            $missing[] = 'endpoint';
        }
        if ( '' === $this->client_id ) {
            $missing[] = 'client_id';
        }
        if ( '' === $this->hmac_secret ) {
            $missing[] = 'secret';
        }
        if ( array() !== $missing ) {
            return new \WP_Error(
                'ffl_core_not_configured',
                'OpenGunstore API is not configured: ' . implode( ', ', $missing ),
                array( 'missing' => $missing )
            );
        }

        $body = $body_data === null ? '' : (string) wp_json_encode( $body_data );
        $ts   = (string) time();
        $msg  = $this->client_id . $ts . $method . $path . $body;
        $sig  = hash_hmac( 'sha256', $msg, $this->hmac_secret );

        $args = array(
            'headers' => array(
                'content-type' => 'application/json',
                'x-client-id'  => $this->client_id,
                'x-timestamp'  => $ts,
                'x-signature'  => $sig,
            ),
            'timeout' => $timeout,
        );
        if ( $method === 'POST' ) {
            $args['body'] = $body;
        }

        $url      = $this->endpoint . $path;
        $response = $method === 'POST'
            ? wp_remote_post( $url, $args )
            : wp_remote_get( $url, $args );

        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( 404 === $code ) {
            // Not found — return an empty record so callers distinguish "no such
            // FFL" (empty license_number) from the transport/auth failures below.
            return array();
        }
        if ( $code < 200 || $code >= 300 ) {
            // 4xx (bad request / auth / bad signature) and 5xx must NOT be treated
            // as data: returning the error body would let an auth failure or clock
            // skew masquerade as a valid FFL record.
            //
            // The status travels as error DATA so a caller can act on it without
            // parsing the message: 401 (this site's key or client id is wrong) and
            // 403 (the client exists but lacks the scope) need opposite fixes, and
            // the settings page's Test connection has to say which.
            //
            // A 4xx `detail` string rides along for the same reason one level
            // deeper: 401 alone cannot separate a wrong key from a disabled client
            // or a suspended tenant, and those have nothing to do with each other.
            // Only a plain string counts (FastAPI puts a LIST in `detail` for
            // validation errors), and it is bounded — the endpoint is
            // operator-configurable, so its body is untrusted input. The request
            // headers and the signing key are never part of this.
            $data = array( 'status' => $code );
            if ( $code >= 400 && $code < 500 ) {
                $decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
                if ( is_array( $decoded ) && isset( $decoded['detail'] ) && is_string( $decoded['detail'] ) ) {
                    $clean = sanitize_text_field( $decoded['detail'] );
                    // Cut on character boundaries: substr() would slice a
                    // multibyte reason mid-codepoint and put a mojibake tail on
                    // the screen.
                    $data['detail'] = function_exists( 'mb_substr' )
                        ? mb_substr( $clean, 0, 200 )
                        : substr( $clean, 0, 200 );
                }
            }
            return new \WP_Error( 'ffl_core_upstream_error', "Backend returned {$code}", $data );
        }
        $decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $decoded ) ) {
            return new \WP_Error( 'ffl_core_bad_response', 'Could not decode backend response' );
        }
        return $decoded;
    }
}
