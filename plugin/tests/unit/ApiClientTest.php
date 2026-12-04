<?php
declare( strict_types=1 );

use FflCore\ApiClient;
use FflCore\Tests\HttpRecorder;
use PHPUnit\Framework\TestCase;

final class ApiClientTest extends TestCase {

    protected function setUp(): void {
        HttpRecorder::reset();
    }

    public function test_sync_status_takes_a_shorter_timeout_when_asked(): void {
        $client = new ApiClient( 'http://localhost:8011', 'osa-wp', 'test-secret' );
        HttpRecorder::stub( 'http://localhost:8011/v1/sync/status', 200, '{"stale":false}' );

        $client->sync_status();
        $client->sync_status( 3 );

        $this->assertSame( 10, HttpRecorder::$calls[0]['args']['timeout'] );
        $this->assertSame( 3, HttpRecorder::$calls[1]['args']['timeout'] );
    }

    public function test_search_signs_request_with_hmac(): void {
        $client = new ApiClient( 'http://localhost:8011', 'osa-wp', 'test-secret' );
        HttpRecorder::stub(
            'http://localhost:8011/v1/ffl/search',
            200,
            '{"results":[],"stale":false}'
        );

        $result = $client->search_ffls( '10001', 25.0 );

        $this->assertSame( array( 'results' => array(), 'stale' => false ), $result );
        $this->assertCount( 1, HttpRecorder::$calls );

        $call = HttpRecorder::$calls[0];
        $this->assertSame( 'POST', $call['method'] );
        $this->assertSame( 'http://localhost:8011/v1/ffl/search', $call['url'] );

        $headers = $call['args']['headers'] ?? array();
        $this->assertSame( 'osa-wp', $headers['x-client-id'] );
        $this->assertMatchesRegularExpression( '/^\d{10}$/', $headers['x-timestamp'] );
        $this->assertSame( 64, strlen( $headers['x-signature'] ) ); // sha256 hex

        // Verify HMAC matches backend's expectation: secret over client_id+ts+method+path+body
        $body = $call['args']['body'];
        $msg  = 'osa-wp' . $headers['x-timestamp'] . 'POST/v1/ffl/search' . $body;
        $this->assertSame( hash_hmac( 'sha256', $msg, 'test-secret' ), $headers['x-signature'] );
    }

    public function test_search_returns_wp_error_on_5xx(): void {
        $client = new ApiClient( 'http://localhost:8011', 'osa-wp', 'test-secret' );
        HttpRecorder::stub(
            'http://localhost:8011/v1/ffl/search',
            500,
            '{"detail":"internal"}'
        );

        $result = $client->search_ffls( '10001', 25.0 );
        $this->assertInstanceOf( \WP_Error::class, $result );
    }

    public function test_upstream_error_carries_the_http_status(): void {
        // Callers that only need "did it work" read the code; the settings page's
        // Test connection has to tell 401 (wrong key/client) from 403 (missing
        // scope) from 500, and the status is the only thing that distinguishes
        // them. Parsing it back out of the message would be a trap.
        $client = new ApiClient( 'http://localhost:8011', 'osa-wp', 'test-secret' );
        HttpRecorder::stub( 'http://localhost:8011/v1/sync/status', 403, '{"detail":"missing scope"}' );

        $result = $client->sync_status();

        $this->assertInstanceOf( \WP_Error::class, $result );
        $this->assertSame( 'ffl_core_upstream_error', $result->get_error_code() );
        $this->assertSame( 403, $result->get_error_data()['status'] ?? null );
    }

    public function test_a_4xx_detail_travels_with_the_error(): void {
        // 401 alone cannot tell "the key is wrong" from "this client is disabled";
        // the API says which in the body's `detail`, and callers that want to give
        // different advice need it without re-reading the response.
        $client = new ApiClient( 'http://localhost:8011', 'osa-wp', 'test-secret' );
        HttpRecorder::stub( 'http://localhost:8011/v1/sync/status', 401, '{"detail":"client disabled"}' );

        $data = $client->sync_status()->get_error_data();

        $this->assertSame( 401, $data['status'] );
        $this->assertSame( 'client disabled', $data['detail'] );
    }

    public function test_a_non_string_detail_is_ignored(): void {
        // FastAPI's validation errors put a LIST in `detail`. Anything that is not
        // a plain string is not a message and must not be treated as one.
        $client = new ApiClient( 'http://localhost:8011', 'osa-wp', 'test-secret' );
        HttpRecorder::stub( 'http://localhost:8011/v1/sync/status', 422, '{"detail":[{"loc":["header"],"msg":"nope"}]}' );

        $data = $client->sync_status()->get_error_data();

        $this->assertSame( 422, $data['status'] );
        $this->assertArrayNotHasKey( 'detail', $data );
    }

    public function test_an_oversized_detail_is_truncated(): void {
        // The endpoint is operator-configurable, so its body is untrusted input;
        // the error data is not a place to carry a kilobyte of it.
        $client = new ApiClient( 'http://localhost:8011', 'osa-wp', 'test-secret' );
        HttpRecorder::stub(
            'http://localhost:8011/v1/sync/status',
            403,
            '{"detail":"' . str_repeat( 'x', 5000 ) . '"}'
        );

        $data = $client->sync_status()->get_error_data();

        $this->assertLessThanOrEqual( 200, strlen( $data['detail'] ) );
    }

    public function test_an_unconfigured_client_never_signs_a_request(): void {
        // Signing with an empty client id or an empty secret produces a request
        // that can only come back 401 — a round trip whose only product is a
        // misleading diagnosis. Missing configuration is its own answer.
        foreach (
            array(
                'endpoint'  => new ApiClient( '', 'osa-wp', 'test-secret' ),
                'client_id' => new ApiClient( 'http://localhost:8011', '', 'test-secret' ),
                'secret'    => new ApiClient( 'http://localhost:8011', 'osa-wp', '' ),
            ) as $missing => $client
        ) {
            HttpRecorder::reset();
            $result = $client->sync_status();

            $this->assertInstanceOf( \WP_Error::class, $result );
            $this->assertSame( 'ffl_core_not_configured', $result->get_error_code(), "missing {$missing}" );
            $this->assertSame( array( $missing ), $result->get_error_data()['missing'] );
            $this->assertCount( 0, HttpRecorder::$calls, "missing {$missing} must not reach the network" );
        }
    }

    public function test_from_options_defaults_to_no_client_id(): void {
        // No option row = no identity. It must NOT fall back to a hardcoded one:
        // that is how a different shop's install ends up signing as ours.
        $GLOBALS['__ffl_test_options'] = array(
            'ffl_core_api_endpoint'    => 'http://localhost:8011',
            'ffl_core_api_hmac_secret' => 'test-secret',
        );

        $result = ApiClient::from_options()->sync_status();

        $this->assertSame( 'ffl_core_not_configured', $result->get_error_code() );
        $this->assertCount( 0, HttpRecorder::$calls );
    }

    public function test_get_ffl_signs_request(): void {
        $client = new ApiClient( 'http://localhost:8011', 'osa-wp', 'test-secret' );
        HttpRecorder::stub(
            'http://localhost:8011/v1/ffl/1-22-061-01-2A-12345',
            200,
            '{"license_number":"1-22-061-01-2A-12345","license_name":"ACME"}'
        );

        $result = $client->get_ffl( '1-22-061-01-2A-12345' );

        $this->assertSame( 'ACME', $result['license_name'] );
        $headers = HttpRecorder::$calls[0]['args']['headers'];
        $msg     = 'osa-wp' . $headers['x-timestamp'] . 'GET/v1/ffl/1-22-061-01-2A-12345';
        $this->assertSame( hash_hmac( 'sha256', $msg, 'test-secret' ), $headers['x-signature'] );
    }
}
