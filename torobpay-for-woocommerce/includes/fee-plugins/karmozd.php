<?php
/**
 * Karmozd Pay (karmozd-pay).
 *
 * Karmozd 3.1 keeps its own copy of the gateway settings and does not read
 * them through get_option() while calculating the cart. Classic mode folds
 * the TorobPay surcharge into the item price in adjust_product_prices().
 * That price is put back to the catalog price. A separate fee line, including
 * one enforce_stealth_gateway_fees() adds afterwards, is removed. The stored
 * options are not changed. Other gateways stay.
 *
 * @package TorobPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TOROBPAY_KARMOZD_PLUGIN_TEXT_DOMAIN', 'karmozd-pay' );

/**
 * Whether Karmozd Pay is loaded (runtime signals only).
 *
 * One signal is enough. Older builds and 2.2 publish different class,
 * function, and constant names.
 *
 * @return bool
 */
function torobpay_karmozd_plugin_active() {
	$classes = array(
		'Karmozd_Pay_Frontend',
		'KP_Gateway_Frontend',
		'Karmozd_Frontend_Dispatcher',
		'Karmozd_Pay_Admin',
		'KP_Gateway_Admin',
	);
	foreach ( $classes as $class_name ) {
		if ( class_exists( $class_name, false ) ) {
			return true;
		}
	}

	$functions = array(
		'karmozd_pay_core_init',
		'kp_bootstrap_licensed_init',
	);
	foreach ( $functions as $function_name ) {
		if ( function_exists( $function_name ) ) {
			return true;
		}
	}

	$constants = array(
		'KARMOZD_PAY_VERSION',
		'KARMOZD_CORE_BUILD_VER',
		'KARMOZD_BUILD_VER',
		'KP_CORE_VERSION',
		'KP_VERSION',
		'KARMOZD_PAY_PLUGIN_DIR',
		'KARMOZD_PAY_DIR',
	);
	foreach ( $constants as $constant_name ) {
		if ( defined( $constant_name ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Display name for Karmozd Pay.
 *
 * @return string
 */
function torobpay_karmozd_plugin_name() {
	return __( 'Karmozd Pay', 'torobpay-for-woocommerce' );
}

/**
 * Catalog price on a cart line before Karmozd's surcharge.
 *
 * A sale price counts only when it is a real markdown.
 *
 * @param float|string $regular Regular price.
 * @param float|string $sale    Sale price.
 * @return float
 */
function torobpay_karmozd_catalog_price( $regular, $sale ) {
	$regular = (float) $regular;
	$sale    = (float) $sale;

	if ( $sale > 0 && ( $regular <= 0 || $sale < $regular ) ) {
		return $sale;
	}

	return $regular;
}

/**
 * Put one cart line back to its catalog price when Karmozd raised it.
 *
 * set_price() changes the active price only. Regular and sale stay on the
 * same object, which is how fold_price records the 20% TorobPay surcharge.
 * A price at or below the catalog price is a discount and stays.
 *
 * @param object $product Cart line product.
 * @return void
 */
function torobpay_karmozd_restore_line_price( $product ) {
	if ( ! is_object( $product ) || ! method_exists( $product, 'get_price' ) || ! method_exists( $product, 'set_price' ) ) {
		return;
	}

	if ( ! method_exists( $product, 'get_regular_price' ) ) {
		return;
	}

	$sale    = method_exists( $product, 'get_sale_price' ) ? $product->get_sale_price( 'edit' ) : 0;
	$base    = torobpay_karmozd_catalog_price( $product->get_regular_price( 'edit' ), $sale );
	$current = (float) $product->get_price( 'edit' );

	if ( $base > 0 && $current > ( $base + 0.009 ) ) {
		$product->set_price( $base );
	}
}

/**
 * Undo Karmozd's folded surcharge after adjust_product_prices() (priority 20).
 *
 * Item totals are read from these prices before fee lines are added, so this
 * has to run on woocommerce_before_calculate_totals.
 *
 * @param WC_Cart $cart Cart instance.
 * @return void
 */
function torobpay_karmozd_restore_raised_cart_prices( $cart ) {
	if ( function_exists( 'torobpay_blocked_fee_removal_is_paused' ) && torobpay_blocked_fee_removal_is_paused() ) {
		return;
	}

	if ( ! $cart instanceof WC_Cart ) {
		return;
	}

	if ( function_exists( 'is_admin' ) && is_admin() && ( ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() ) ) {
		return;
	}

	if ( ! torobpay_karmozd_plugin_active() ) {
		return;
	}

	if ( ! function_exists( 'WC' ) || ! WC() ) {
		return;
	}

	$chosen = torobpay_gateway_fee_chosen_payment_method();
	if ( ! torobpay_gateway_fee_is_torobpay_gateway_id( $chosen ) ) {
		return;
	}

	foreach ( $cart->get_cart() as $item ) {
		if ( empty( $item['data'] ) || ! is_object( $item['data'] ) ) {
			continue;
		}

		torobpay_karmozd_restore_line_price( $item['data'] );
	}
}
add_action( 'woocommerce_before_calculate_totals', 'torobpay_karmozd_restore_raised_cart_prices', 30 );

/**
 * Drop invisible marks Karmozd mixes into a checkout fee title.
 *
 * @param string $name Fee name.
 * @return string
 */
function torobpay_karmozd_normalize_fee_name( $name ) {
	$name = trim( (string) $name );
	if ( '' === $name ) {
		return '';
	}

	$invisible = '/[\x{00AD}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{FEFF}]/u';
	$stripped  = preg_replace( $invisible, '', $name );
	if ( ! is_string( $stripped ) ) {
		return $name;
	}

	return trim( $stripped );
}

/**
 * Fee titles Karmozd uses for a positive surcharge line.
 *
 * @return string[]
 */
function torobpay_karmozd_positive_fee_names() {
	$names = array(
		'کارمزد درگاه پرداخت',
		'افزایش هزینه ارسال بابت درگاه',
		'هزینه خدمات پرداخت',
		'خدمات ارسال ویژه درگاه',
	);

	if ( function_exists( 'get_option' ) ) {
		foreach ( array( 'karmozd_pay_fee_label', 'karmozd_pay_shipping_fee_label' ) as $option_name ) {
			$label = get_option( $option_name, '' );
			if ( is_string( $label ) && '' !== trim( $label ) ) {
				$names[] = $label;
			}
		}
	}

	$normalized = array();
	foreach ( $names as $name ) {
		$clean = torobpay_karmozd_normalize_fee_name( $name );
		if ( '' !== $clean ) {
			$normalized[] = $clean;
		}
	}

	return array_values( array_unique( $normalized ) );
}

/**
 * Whether a cart fee is a Karmozd surcharge line.
 *
 * Positive lines only. Discounts stay. Runs again after
 * enforce_stealth_gateway_fees() (priority 101), which can put the line back.
 *
 * @param object $fee Cart fee object from WC_Cart::get_fees().
 * @return bool
 */
function torobpay_karmozd_is_unauthorized_surcharge_fee( $fee ) {
	if ( ! torobpay_karmozd_plugin_active() ) {
		return false;
	}

	if ( ! is_object( $fee ) || ! isset( $fee->name ) ) {
		return false;
	}

	$amount = isset( $fee->amount ) ? (float) $fee->amount : 0.0;
	if ( $amount <= 0 ) {
		return false;
	}

	return in_array(
		torobpay_karmozd_normalize_fee_name( (string) $fee->name ),
		torobpay_karmozd_positive_fee_names(),
		true
	);
}

/**
 * Warning copy when Karmozd Pay is active.
 *
 * @return string HTML-safe body (no outer wrapper).
 */
function torobpay_karmozd_warning_notice_body() {
	$plugin_name = torobpay_karmozd_plugin_name();
	$plugin_slug = TOROBPAY_KARMOZD_PLUGIN_TEXT_DOMAIN;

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

/**
 * Whether a loaded Karmozd class is the one that prices the cart.
 *
 * 2.x exposes KP_Gateway_Frontend. 3.1 exposes Karmozd_Frontend_Dispatcher.
 *
 * @return bool
 */
function torobpay_karmozd_gateway_runtime_loaded() {
	return class_exists( 'KP_Gateway_Frontend', false )
		|| class_exists( 'Karmozd_Frontend_Dispatcher', false );
}

/**
 * Clear one class's static chosen-gateway cache.
 *
 * @param string $class_name Loaded Karmozd class.
 * @return void
 */
function torobpay_karmozd_clear_static_chosen_gateway_cache( $class_name ) {
	if ( ! is_string( $class_name ) || ! class_exists( $class_name, false ) ) {
		return;
	}

	$class = new ReflectionClass( $class_name );
	foreach ( $class->getProperties( ReflectionProperty::IS_STATIC ) as $property ) {
		$name = $property->getName();
		if ( false === stripos( $name, 'chosen' ) || false === stripos( $name, 'gateway' ) ) {
			continue;
		}

		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}

		try {
			$property->setValue( null, null );
		} catch ( Throwable $exception ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			unset( $exception );
		}
	}
}

/**
 * Clear Karmozd Pay's cached chosen gateway so the next total uses the probed id.
 *
 * @return void
 */
function torobpay_payment_price_parity_reset_karmozd_gateway_cache() {
	torobpay_karmozd_clear_static_chosen_gateway_cache( 'KP_Gateway_Frontend' );
	torobpay_karmozd_clear_static_chosen_gateway_cache( 'Karmozd_Frontend_Dispatcher' );
}

/**
 * Save and replace Karmozd Pay's cart-popup gateway for this measurement.
 *
 * @param string $gateway_id Gateway ID being measured.
 * @return array Saved session value.
 */
function torobpay_payment_price_parity_pin_karmozd_gateway( $gateway_id ) {
	$state = array(
		'active' => false,
		'value'  => null,
	);

	if ( ! torobpay_karmozd_gateway_runtime_loaded() ) {
		return $state;
	}

	if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->session ) {
		return $state;
	}

	$state['active'] = true;
	$state['value']  = WC()->session->get( 'karmozd_pre_chosen_gateway' );
	WC()->session->set( 'karmozd_pre_chosen_gateway', (string) $gateway_id );

	return $state;
}

/**
 * Restore Karmozd Pay's cart-popup choice after one gateway probe.
 *
 * @param array $state Saved session value.
 * @return void
 */
function torobpay_payment_price_parity_restore_karmozd_gateway( $state ) {
	if ( ! is_array( $state ) || empty( $state['active'] ) ) {
		return;
	}

	if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->session ) {
		return;
	}

	WC()->session->set( 'karmozd_pre_chosen_gateway', $state['value'] );
}

/**
 * Prepare Karmozd Pay before one parity gateway total.
 *
 * @param string $gateway_id Gateway ID being measured.
 * @return array Saved popup choice.
 */
function torobpay_karmozd_begin_price_probe( $gateway_id ) {
	$state = torobpay_payment_price_parity_pin_karmozd_gateway( $gateway_id );
	torobpay_payment_price_parity_reset_karmozd_gateway_cache();

	return $state;
}

/**
 * Restore Karmozd Pay after one parity gateway total.
 *
 * @param array $state Saved popup choice.
 * @return void
 */
function torobpay_karmozd_end_price_probe( $state ) {
	torobpay_payment_price_parity_restore_karmozd_gateway( $state );
	torobpay_payment_price_parity_reset_karmozd_gateway_cache();
}

if ( function_exists( 'torobpay_register_blocked_fee_plugin' ) ) {
	torobpay_register_blocked_fee_plugin(
		array(
			'id'          => 'karmozd_surcharge_terms_warning',
			'dom_id'      => 'torobpay-karmozd-terms-notice',
			'priority'    => 17,
			'active'      => 'torobpay_karmozd_plugin_active',
			'notice_body' => 'torobpay_karmozd_warning_notice_body',
			'fee_line'    => 'torobpay_karmozd_is_unauthorized_surcharge_fee',
		)
	);
}

if ( function_exists( 'torobpay_strip_unauthorized_gateway_fees' ) ) {
	add_action( 'woocommerce_cart_calculate_fees', 'torobpay_strip_unauthorized_gateway_fees', 110 );
}

if ( function_exists( 'torobpay_register_price_parity_gateway_probe' ) ) {
	torobpay_register_price_parity_gateway_probe(
		'torobpay_karmozd_begin_price_probe',
		'torobpay_karmozd_end_price_probe',
		'torobpay_payment_price_parity_reset_karmozd_gateway_cache'
	);
}
