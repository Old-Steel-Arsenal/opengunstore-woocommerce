<?php
/**
 * Compatibility shim: PosClient now lives in includes/pos/class-client.php as
 * FflCore\Pos\Client. This file keeps the old require path and the old class
 * name (`FflCore\Dropship\PosClient`) working for existing callers.
 *
 * @package FflCore
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/pos/class-client.php';

class_alias( \FflCore\Pos\Client::class, 'FflCore\Dropship\PosClient' );
