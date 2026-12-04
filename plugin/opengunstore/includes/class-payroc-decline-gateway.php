<?php
/**
 * Payroc_Gateway with a non-null process_payment(); see PayrocDeclineNotice.
 * Loaded only once Payroc_Gateway exists.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

class PayrocDeclineGateway extends \Payroc_Gateway {

	public function process_payment( $order_id, $retry = true, $force_customer = false ) {
		$result = parent::process_payment( $order_id, $retry, $force_customer );
		if ( is_array( $result ) ) {
			return $result;
		}
		return PayrocDeclineNotice::handle_null_result( wc_get_order( $order_id ) );
	}
}
