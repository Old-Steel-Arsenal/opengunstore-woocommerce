<?php
/**
 * osa/order-tracking — server render.
 *
 * Dynamic-block output bypasses wpautop (a shortcode block would get its
 * markup mangled with stray <p>/<br> that break the grid layouts).
 *
 * @package FflCore
 */

defined( 'ABSPATH' ) || exit;

echo \FflCore\OrderTracking::render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer escapes internally.
