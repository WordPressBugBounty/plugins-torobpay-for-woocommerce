<?php
/**
 * ThemeFars Gateway Fee (karmozd-dargah).
 *
 * Rules live in a custom table and become one cart fee at priority 20.
 * The fee title is whatever the merchant typed, so the block uses the
 * snapshot ThemeFars stores for that calculation: a positive TorobPay
 * total is removed, a discount is left on the cart.
 *
 * @package TorobPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TOROBPAY_THEMEFARS_KD_PLUGIN_TEXT_DOMAIN', 'karmozd-dargah' );

/**
 * Session key ThemeFars uses for the fee it just calculated.
 */
define( 'TOROBPAY_THEMEFARS_KD_SNAPSHOT_KEY', 'themefars_kd_last_snapshot' );

/**
 * Whether ThemeFars Gateway Fee is loaded (runtime signals only).
 *
 * @return bool
 */
function torobpay_themefars_kd_plugin_active() {
	if ( class_exists( 'ThemeFars_Karmozd_Dargah', false ) ) {
		return true;
	}

	return defined( 'THEMEFARS_KD_VERSION' );
}

/**
 * Display name for ThemeFars Gateway Fee.
 *
 * @return string
 */
function torobpay_themefars_kd_plugin_name() {
	return __( 'ThemeFars Gateway Fee', 'torobpay-for-woocommerce' );
}

/**
 * Whether ThemeFars just applied a TorobPay surcharge.
 *
 * fee_total is negative for a discount. Those stay.
 *
 * @param mixed $snapshot Value of themefars_kd_last_snapshot.
 * @return bool
 */
function torobpay_themefars_kd_snapshot_is_torobpay_surcharge( $snapshot ) {
	if ( ! is_array( $snapshot ) || empty( $snapshot['gateway_id'] ) ) {
		return false;
	}

	if ( ! torobpay_gateway_fee_is_torobpay_gateway_id( (string) $snapshot['gateway_id'] ) ) {
		return false;
	}

	return isset( $snapshot['fee_total'] ) && (float) $snapshot['fee_total'] > 0;
}

/**
 * Drop the TorobPay surcharge line ThemeFars added during this calculation.
 *
 * Only the fee whose name is the snapshot label is touched. Other positive
 * fees added in the same pass stay. WooCommerce merges a second fee with the
 * same name into the existing line; that increase is reversed. A discount
 * uses a negative total and never reaches this removal.
 *
 * @param array $fees             Cart fees after ThemeFars ran.
 * @param array $existing_amounts Fee amounts keyed by id before ThemeFars ran.
 * @param mixed $snapshot         ThemeFars calculation snapshot.
 * @return array
 */
function torobpay_themefars_kd_fees_without_new_surcharge( $fees, $existing_amounts, $snapshot ) {
	if ( ! is_array( $fees ) || ! torobpay_themefars_kd_snapshot_is_torobpay_surcharge( $snapshot ) ) {
		return $fees;
	}

	$label = isset( $snapshot['label'] ) ? (string) $snapshot['label'] : '';
	if ( '' === $label ) {
		return $fees;
	}

	$existing_amounts = is_array( $existing_amounts ) ? $existing_amounts : array();

	foreach ( $fees as $key => $fee ) {
		if ( ! is_object( $fee ) || ! isset( $fee->name ) || (string) $fee->name !== $label ) {
			continue;
		}

		$amount = isset( $fee->amount ) ? (float) $fee->amount : 0.0;
		if ( array_key_exists( $key, $existing_amounts ) ) {
			$previous = (float) $existing_amounts[ $key ];
			if ( $amount > ( $previous + 0.009 ) ) {
				$restored         = clone $fee;
				$restored->amount = $previous;
				if ( isset( $restored->total ) ) {
					$restored->total = $previous;
				}
				$fees[ $key ] = $restored;
			}
			continue;
		}

		if ( $amount > 0 ) {
			unset( $fees[ $key ] );
		}
	}

	return $fees;
}

/**
 * Remember cart-fee keys before ThemeFars adds its line.
 *
 * ThemeFars runs at priority 20. This runs at 19.
 *
 * @param WC_Cart $cart Cart instance.
 * @return void
 */
function torobpay_themefars_kd_remember_fee_keys( $cart ) {
	$keys = array();

	if ( $cart instanceof WC_Cart ) {
		foreach ( $cart->get_fees() as $key => $fee ) {
			$keys[ $key ] = is_object( $fee ) && isset( $fee->amount ) ? (float) $fee->amount : 0.0;
		}
	}

	torobpay_themefars_kd_fee_keys( $keys );
}

/**
 * Fee keys captured before ThemeFars runs.
 *
 * @param array|null $keys Amounts keyed by fee id. Null reads the current set.
 * @return array
 */
function torobpay_themefars_kd_fee_keys( $keys = null ) {
	static $stored = array();

	if ( is_array( $keys ) ) {
		$stored = $keys;
	}

	return $stored;
}

/**
 * Remove the TorobPay surcharge ThemeFars just added.
 *
 * Runs at priority 21, immediately after ThemeFars. A price-parity probe
 * keeps the line so the comparison still sees the surcharge.
 *
 * @param WC_Cart $cart Cart instance.
 * @return void
 */
function torobpay_themefars_kd_drop_torobpay_surcharge( $cart ) {
	if ( function_exists( 'torobpay_blocked_fee_removal_is_paused' ) && torobpay_blocked_fee_removal_is_paused() ) {
		return;
	}

	if ( ! $cart instanceof WC_Cart || ! method_exists( $cart, 'get_fees' ) || ! method_exists( $cart, 'fees_api' ) ) {
		return;
	}

	if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->session ) {
		return;
	}

	$snapshot = WC()->session->get( TOROBPAY_THEMEFARS_KD_SNAPSHOT_KEY, array() );
	$fees     = torobpay_themefars_kd_fees_without_new_surcharge( $cart->get_fees(), torobpay_themefars_kd_fee_keys(), $snapshot );

	if ( $fees === $cart->get_fees() ) {
		return;
	}

	$cart->fees_api()->set_fees( $fees );

	if ( method_exists( WC()->session, '__unset' ) ) {
		WC()->session->__unset( TOROBPAY_THEMEFARS_KD_SNAPSHOT_KEY );
	}
}

/**
 * Remove the TorobPay surcharge note under that payment method.
 *
 * ThemeFars appends the note at the end of the gateway description. The
 * discount note uses a different class and stays.
 *
 * @param string $description Gateway description HTML.
 * @param string $gateway_id  Payment method ID.
 * @return string
 */
function torobpay_themefars_kd_description_without_surcharge_note( $description, $gateway_id ) {
	if ( ! is_string( $description ) || ! torobpay_gateway_fee_is_torobpay_gateway_id( $gateway_id ) ) {
		return $description;
	}

	$marker = '<div class="themefars-kd-payment-note">';
	$pos    = strpos( $description, $marker );
	if ( false === $pos ) {
		return $description;
	}

	return rtrim( substr( $description, 0, $pos ) );
}

/**
 * Attach the fee and note hooks once ThemeFars has registered its own.
 *
 * @return void
 */
function torobpay_themefars_kd_register_hooks() {
	if ( ! torobpay_themefars_kd_plugin_active() ) {
		return;
	}

	add_action( 'woocommerce_cart_calculate_fees', 'torobpay_themefars_kd_remember_fee_keys', 19 );
	add_action( 'woocommerce_cart_calculate_fees', 'torobpay_themefars_kd_drop_torobpay_surcharge', 21 );
	add_filter( 'woocommerce_gateway_description', 'torobpay_themefars_kd_description_without_surcharge_note', 30, 2 );
}
add_action( 'plugins_loaded', 'torobpay_themefars_kd_register_hooks', 21 );

/**
 * Warning copy when ThemeFars Gateway Fee is active.
 *
 * @return string HTML-safe body (no outer wrapper).
 */
function torobpay_themefars_kd_warning_notice_body() {
	$plugin_name = torobpay_themefars_kd_plugin_name();
	$plugin_slug = TOROBPAY_THEMEFARS_KD_PLUGIN_TEXT_DOMAIN;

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

if ( function_exists( 'torobpay_register_blocked_fee_plugin' ) ) {
	torobpay_register_blocked_fee_plugin(
		array(
			'id'          => 'themefars_kd_surcharge_terms_warning',
			'dom_id'      => 'torobpay-themefars-kd-terms-notice',
			'priority'    => 18,
			'active'      => 'torobpay_themefars_kd_plugin_active',
			'notice_body' => 'torobpay_themefars_kd_warning_notice_body',
		)
	);
}
