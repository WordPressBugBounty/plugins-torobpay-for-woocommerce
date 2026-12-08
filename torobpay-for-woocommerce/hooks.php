<?php
/**
 * TorobPay hook loader.
 *
 * Domain hooks live under includes/. This file only loads them.
 *
 * @package TorobPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/torobpay-checkout-hooks.php';
require_once __DIR__ . '/includes/torobpay-order-lifecycle.php';
require_once __DIR__ . '/includes/admin/torobpay-admin-notices.php';
require_once __DIR__ . '/includes/admin/torobpay-admin-assets.php';
require_once __DIR__ . '/includes/admin/torobpay-order-actions.php';
require_once __DIR__ . '/includes/admin/torobpay-admin-menu.php';
