<?php
declare( strict_types=1 );

namespace FflCore\Tests;

/**
 * Records mock HTTP calls and lets tests stub responses.
 */
final class HttpRecorder {

    /** @var array<int, array{method:string,url:string,args:array}> */
    public static array $calls = array();

    /** @var array<string, mixed> URL → response (or WP_Error) */
    public static array $responses = array();

    public static function reset(): void {
        self::$calls     = array();
        self::$responses = array();
    }

    public static function record( string $method, string $url, array $args ) {
        self::$calls[] = compact( 'method', 'url', 'args' );
        $resp          = self::$responses[ $url ] ?? null;
        if ( $resp === null ) {
            return array( 'response' => array( 'code' => 200 ), 'body' => '{}' );
        }
        return $resp;
    }

    public static function stub( string $url, int $code, string $body ): void {
        self::$responses[ $url ] = array(
            'response' => array( 'code' => $code ),
            'body'     => $body,
        );
    }
}
