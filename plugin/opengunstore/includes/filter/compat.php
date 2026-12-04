<?php
/**
 * Graceful fallbacks: when the store's own theme isn't active (or any
 * other consumer is missing), the plugin still works. The grade helpers
 * (osa_grade_chip etc.) now live in condition-helpers.php and are always
 * available when ffl-core is active, regardless of theme state.
 *
 * @package FFL_Core_Product_Filter
 */
defined( 'ABSPATH' ) || exit;
