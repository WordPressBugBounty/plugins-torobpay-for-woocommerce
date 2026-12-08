<?php
/**
 * Arvan Pay (arvan-extra-fees). Surcharge on TorobPay only.
 *
 * 5.x stores every gateway rule in arvan_wc_gateway_fees. 7.0.1 migrates
 * that row to novira_wc_gateway_fees and, after cart fees are calculated,
 * Novira_Runtime_Integrity::reconcile() puts a removed TorobPay fee back.
 * Checkout reads of either option omit the TorobPay keys, so the fee, its
 * rounding, the coupon block, and the sale-price change are not applied.
 * The stored option is not changed. The wp-admin screen still shows the rule.
 *
 * @package TorobPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TOROBPAY_ARVAN_PLUGIN_TEXT_DOMAIN', 'arvan-extra-fees' );

define( 'TOROBPAY_ARVAN_FEES_OPTION', 'arvan_wc_gateway_fees' );

define( 'TOROBPAY_ARVAN_FEES_OPTION_V7', 'novira_wc_gateway_fees' );

/**
 * Whether Arvan Pay is loaded (runtime signals only).
 *
 * The fee callback is defined when the settings file has booted, which is
 * when cart fees and coupon blocks can run.
 *
 * @return bool
 */
function torobpay_arvan_plugin_active() {
	if ( function_exists( 'arvan_add_payment_gateway_fee_to_cart' ) ) {
		return true;
	}

	if ( function_exists( 'arvan_get_gateway_fees' ) ) {
		return true;
	}

	if ( defined( 'NOVIRA_VERSION' ) ) {
		return true;
	}

	if ( function_exists( 'arvan_render_payment_gateway_fees_page' ) ) {
		return true;
	}

	return function_exists( 'arvan_output_gateway_badges_data' );
}

/**
 * Display name for Arvan Pay.
 *
 * @return string
 */
function torobpay_arvan_plugin_name() {
	return __( 'Arvan Pay', 'torobpay-for-woocommerce' );
}

/**
 * Whether one Arvan rule key belongs to TorobPay.
 *
 * 5.x and 7.0.1 both key rules as "{gateway_id}:{role}". The rule body also
 * carries gateway_id.
 *
 * @param string $key  Rule key.
 * @param mixed  $rule Rule body.
 * @return bool
 */
function torobpay_arvan_rule_key_is_torobpay( $key, $rule ) {
	$key        = (string) $key;
	$colon      = strpos( $key, ':' );
	$gateway_id = ( false === $colon ) ? $key : substr( $key, 0, $colon );

	if ( torobpay_gateway_fee_is_torobpay_gateway_id( $gateway_id ) ) {
		return true;
	}

	return is_array( $rule )
		&& isset( $rule['gateway_id'] )
		&& torobpay_gateway_fee_is_torobpay_gateway_id( (string) $rule['gateway_id'] );
}

/**
 * Drop TorobPay rules from an Arvan gateway-fees array.
 *
 * Other gateways stay. Discounts on those gateways stay with their rules.
 *
 * @param mixed $rules Value of arvan_wc_gateway_fees or novira_wc_gateway_fees.
 * @return mixed
 */
function torobpay_arvan_rules_without_torobpay( $rules ) {
	if ( ! is_array( $rules ) ) {
		return $rules;
	}

	foreach ( $rules as $key => $rule ) {
		if ( torobpay_arvan_rule_key_is_torobpay( $key, $rule ) ) {
			unset( $rules[ $key ] );
		}
	}

	return $rules;
}

/**
 * Whether this read of Arvan's fee option should omit TorobPay.
 *
 * The settings screen is a normal wp-admin request and still receives the
 * saved rule. Checkout, the cart, and checkout AJAX do not. A price-parity
 * probe also keeps the rule so the comparison can see the surcharge.
 *
 * @return bool
 */
function torobpay_arvan_checkout_reads_fees() {
	if ( function_exists( 'torobpay_blocked_fee_removal_is_paused' ) && torobpay_blocked_fee_removal_is_paused() ) {
		return false;
	}

	if ( function_exists( 'is_admin' ) && is_admin() && ( ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() ) ) {
		return false;
	}

	if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
		$action = '';
		if ( isset( $_REQUEST['wc-ajax'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Route name only.
			$action = (string) wp_unslash( $_REQUEST['wc-ajax'] );
		}
		if ( function_exists( 'sanitize_key' ) ) {
			$action = sanitize_key( $action );
		}

		// Any WooCommerce storefront ajax recalculates the cart, including
		// coupons and shipping. Arvan's own admin-ajax save has no wc-ajax
		// name, so that read still sees the saved rule.
		return '' !== $action;
	}

	return true;
}

/**
 * Omit TorobPay from Arvan Pay fee settings on storefront reads.
 *
 * The stored option is not changed.
 *
 * @param mixed $rules Option value.
 * @return mixed
 */
function torobpay_arvan_filter_gateway_fees_option( $rules ) {
	if ( ! torobpay_arvan_checkout_reads_fees() ) {
		return $rules;
	}

	return torobpay_arvan_rules_without_torobpay( $rules );
}
add_filter( 'option_arvan_wc_gateway_fees', 'torobpay_arvan_filter_gateway_fees_option', 100 );
add_filter( 'option_novira_wc_gateway_fees', 'torobpay_arvan_filter_gateway_fees_option', 100 );

/**
 * Warning copy when Arvan Pay is active.
 *
 * @return string HTML-safe body (no outer wrapper).
 */
function torobpay_arvan_warning_notice_body() {
	$plugin_name = torobpay_arvan_plugin_name();
	$plugin_slug = TOROBPAY_ARVAN_PLUGIN_TEXT_DOMAIN;

	$lines   = array();
	$lines[] = sprintf(
		/* translators: 1: plugin name, 2: plugin text domain / slug */
		__( 'Plugin "%1$s" (<code>%2$s</code>) is active.', 'torobpay-for-woocommerce' ),
		esc_html( $plugin_name ),
		esc_html( $plugin_slug )
	);
	$lines[] = __( 'Under TorobPay terms, charging a fee on the TorobPay gateway is not allowed.', 'torobpay-for-woocommerce' );
	$lines[] = __( 'TorobPay automatically removes the surcharge/fee on its payment method. Discounts and fees on other gateways are not changed.', 'torobpay-for-woocommerce' );

	return '<p>' . implode( '</p><p>', $lines ) . '</p>';
}

torobpay_register_blocked_fee_plugin(
	array(
		'id'          => 'arvan_surcharge_terms_warning',
		'dom_id'      => 'torobpay-arvan-terms-notice',
		'priority'    => 19,
		'active'      => 'torobpay_arvan_plugin_active',
		'notice_body' => 'torobpay_arvan_warning_notice_body',
	)
);
