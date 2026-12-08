<?php
/**
 * Shared eligibility helper for TorobPay WooCommerce gateway.
 *
 * This centralises the logic so both classic checkout filters and
 * WooCommerce Blocks integration call the same code — keeping behaviour
 * consistent and API-call count to a minimum (one per request).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

require_once __DIR__ . '/torobpay-error-codes.php';

/**
 * Option holding merchant-level eligibility failures, keyed by error code.
 *
 * Shape: array<code, array{first_seen:int, last_seen:int}>.
 * The merchant-facing copy comes from the error catalog, not from this option.
 */
if ( ! defined( 'TOROBPAY_ELIGIBILITY_ERROR_OPTION' ) ) {
	define( 'TOROBPAY_ELIGIBILITY_ERROR_OPTION', 'torobpay_eligibility_error' );
}

/**
 * Fixed Rial amount for the manual contract check. The eligibility minimum, so
 * a healthy contract answers 200 instead of 1011.
 */
if ( ! defined( 'TOROBPAY_ELIGIBILITY_CONTRACT_PROBE_AMOUNT' ) ) {
	define( 'TOROBPAY_ELIGIBILITY_CONTRACT_PROBE_AMOUNT', 200000 );
}

/**
 * How long a stored eligibility error may go without a refresh before the next
 * failure rewrites it. Keeps a busy checkout from writing the option on every
 * page load while still keeping `last_seen` roughly current.
 */
if ( ! defined( 'TOROBPAY_ELIGIBILITY_ERROR_REFRESH' ) ) {
	define( 'TOROBPAY_ELIGIBILITY_ERROR_REFRESH', HOUR_IN_SECONDS );
}

/**
 * Collapse description_type to a value this plugin presents.
 *
 * The API may add values later. Anything else is shown as installment.
 * assets/js/blocks/torobpay-blocks.js repeats the known list.
 *
 * @param mixed $type Raw description_type from the eligible response.
 * @return string installment, discount, or first_order_discount.
 */
function torobpay_normalize_description_type( $type ) {
	$type = strtolower( trim( (string) $type ) );
	if ( in_array( $type, array( 'installment', 'discount', 'first_order_discount' ), true ) ) {
		return $type;
	}

	return 'installment';
}

/**
 * Whether this type is a discount highlight rather than the payment-method description.
 *
 * @param mixed $type Raw or normalized description_type.
 * @return bool
 */
function torobpay_description_type_is_offer( $type ) {
	$type = torobpay_normalize_description_type( $type );

	return 'discount' === $type || 'first_order_discount' === $type;
}

/**
 * Inline tags the eligibility description may render.
 *
 * assets/js/blocks/torobpay-blocks.js repeats this list. No attributes: style,
 * href, and event handlers are removed with every other tag.
 *
 * @return array<string, array<string, array<int, string>>>
 */
function torobpay_eligibility_description_allowed_html() {
	$allowed = array();
	$tags    = array( 'strong', 'b', 'em', 'i', 'u', 's', 'del', 'ins', 'mark', 'small', 'sub', 'sup', 'br', 'span' );
	foreach ( $tags as $tag ) {
		$allowed[ $tag ] = array();
	}

	return $allowed;
}

/**
 * Keep inline text formatting in an eligibility description and drop the rest.
 *
 * @param mixed $description API description.
 * @return string
 */
function torobpay_sanitize_eligibility_description( $description ) {
	$description = trim( (string) $description );
	if ( '' === $description ) {
		return '';
	}

	$stripped = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $description );
	if ( is_string( $stripped ) ) {
		$description = $stripped;
	}
	$stripped = preg_replace( '#<(script|style)\b[^>]*>.*$#is', '', $description );
	if ( is_string( $stripped ) ) {
		$description = $stripped;
	}

	if ( function_exists( 'wp_kses' ) ) {
		$description = wp_kses( $description, torobpay_eligibility_description_allowed_html() );
	}

	return trim( $description );
}

/**
 * Highlight markup for a discount description. Empty for installment and unknown types.
 *
 * Inline formatting in the description is kept. The sentence itself is not rebuilt.
 *
 * @param mixed $description API description.
 * @param mixed $type        description_type.
 * @return string
 */
function torobpay_checkout_offer_html( $description, $type ) {
	if ( ! torobpay_description_type_is_offer( $type ) ) {
		return '';
	}

	$description = torobpay_sanitize_eligibility_description( $description );
	if ( '' === $description ) {
		return '';
	}

	return '<span class="torobpay-offer">' . $description . '</span>';
}

/**
 * Check merchant + amount eligibility via TorobPay API.
 *
 * @param float       $amount    Raw cart or order amount.
 * @param string|null $currency  Optional currency; defaults to store currency.
 *
 * @return array {
 *   @type bool       $eligible          Whether merchant is eligible for the given amount.
 *   @type string      $title             Title message to show customers (may be empty).
 *   @type string      $description       Description sentence (may be empty). Inline formatting is kept.
 *   @type string      $description_type  installment, discount, or first_order_discount.
 *   @type WP_Error|null $wp_error        Error object if API call failed, otherwise null.
 *   @type mixed       $raw_response      Full raw API response when available.
 * }
 */
function torobpay_resolve_eligibility( $amount, $currency = null ) {
	// Mid-probe stub: calculate_totals() can re-enter available-gateways /
	// Blocks is_active; never start another eligibility HTTP call or probe.
	if ( function_exists( 'torobpay_is_payment_price_parity_probing' )
		&& torobpay_is_payment_price_parity_probing() ) {
		return [
			'eligible'         => true,
			'title'            => '',
			'description'      => '',
			'description_type' => 'installment',
			'wp_error'         => null,
			'raw_response'     => null,
		];
	}

	// Skip external request in admin / CLI / zero-amount contexts.
	if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) || floatval( $amount ) <= 0 ) {
		return [
			'eligible'         => true,
			'title'            => '',
			'description'      => '',
			'description_type' => 'installment',
			'wp_error'         => null,
			'raw_response'     => null,
		];
	}

	// Thank-you / order-received is still is_checkout() in WooCommerce, but
	// payment methods are not shown there — skip the eligibility API.
	$is_thankyou = ( function_exists( 'is_order_received_page' ) && is_order_received_page() )
		|| ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) );
	$on_checkout = function_exists( 'torobpay_is_checkout_request' )
		? torobpay_is_checkout_request()
		: ( function_exists( 'is_checkout' ) && is_checkout() );

	if ( $is_thankyou || ( ! $on_checkout && ! is_wc_endpoint_url( 'order-pay' ) ) ) {
		return [
			'eligible'         => true,
			'title'            => '',
			'description'      => '',
			'description_type' => 'installment',
			'wp_error'         => null,
			'raw_response'     => null,
		];
	}

	$currency     = $currency ?: get_woocommerce_currency();
	$final_amount = torobpay_get_amount_by_currency( $amount, $currency );
	$phone        = function_exists( 'torobpay_eligibility_phone_number' ) ? torobpay_eligibility_phone_number() : '';

	// Request-level cache to avoid duplicate external calls within the same page load.
	// Phone is part of the key so a different number cannot reuse another response.
	static $cache = [];
	$cache_key    = $currency . '|' . $final_amount . '|' . $phone;
	if ( isset( $cache[ $cache_key ] ) ) {
		return $cache[ $cache_key ];
	}

	// Perform API request. Omit phone_number when we have no normalized mobile.
	if ( '' !== $phone ) {
		$api_response = ( new TorobPayAPI() )->is_merchant_eligible(
			$final_amount,
			array(
				'phone_number' => $phone,
			)
		);
	} else {
		$api_response = ( new TorobPayAPI() )->is_merchant_eligible( $final_amount );
	}

	// Error handling. A cached bearer token skips OAuth, so this is often
	// the only request that hits a changed or unreachable host.
	if ( is_wp_error( $api_response ) ) {
		if ( torobpay_should_record_eligibility_connection_error( $api_response ) ) {
			torobpay_record_connection_error( $api_response->get_error_message() );
		}
		$result = [
			'eligible'         => false,
			'title'            => '',
			'description'      => '',
			'description_type' => 'installment',
			'wp_error'         => $api_response,
			'raw_response'     => null,
		];
		// Request-scoped only — do not persist a negative cache across requests.
		$cache[ $cache_key ] = $result;
		return $result;
	}

	torobpay_record_eligibility_api_error( $api_response );

	$resp_arr         = $api_response['response'] ?? [];
	$eligible         = ! empty( $resp_arr['eligible'] );
	$title            = $resp_arr['title_message'] ?? '';
	$description      = torobpay_sanitize_eligibility_description( $resp_arr['description'] ?? '' );
	$description_type = torobpay_normalize_description_type( $resp_arr['description_type'] ?? '' );

	$result = [
		'eligible'         => $eligible,
		'title'            => $title,
		'description'      => $description,
		'description_type' => $description_type,
		'wp_error'         => null,
		'raw_response'     => $resp_arr,
	];

	$cache[ $cache_key ] = $result;

	return $result;
}

/**
 * Whether this eligibility failure should be stored as a connection error.
 *
 * torobpay_auth_missing means OAuth already stored the transport or credential
 * text. Recording the translated follow-up would replace that text.
 *
 * @param mixed $error WP_Error from is_merchant_eligible().
 * @return bool
 */
function torobpay_should_record_eligibility_connection_error( $error ) {
	if ( is_object( $error ) && is_callable( array( $error, 'get_error_code' ) ) ) {
		return 'torobpay_auth_missing' !== (string) $error->get_error_code();
	}

	return true;
}

/**
 * Store a transport failure for the merchant auth notice.
 *
 * Credential and missing-field errors stay as they are. Repeating the same
 * connection message does not rewrite the option on every checkout load.
 *
 * @param string $message Error text from the failed request.
 * @return void
 */
function torobpay_record_connection_error( $message ) {
	$message  = trim( (string) $message );
	$existing = get_option( 'torobpay_auth_error' );

	if ( is_array( $existing ) && isset( $existing['type'] ) && in_array( $existing['type'], array( 'api_error', 'missing_credentials' ), true ) ) {
		return;
	}

	if ( '' === $message ) {
		$message = __( 'Error connecting to TorobPay. Please check the settings.', 'torobpay-for-woocommerce' );
	}

	$existing_message = ( is_array( $existing ) && isset( $existing['message'] ) ) ? (string) $existing['message'] : '';
	if ( is_array( $existing ) && isset( $existing['type'] ) && 'wp_error' === $existing['type'] && $existing_message === $message ) {
		return;
	}

	update_option(
		'torobpay_auth_error',
		array(
			'type'      => 'wp_error',
			'message'   => $message,
			'timestamp' => time(),
		)
	);
}

/**
 * Drop a stored connection failure after TorobPay answers again.
 *
 * @return void
 */
function torobpay_clear_connection_error() {
	$existing = get_option( 'torobpay_auth_error' );
	if ( is_array( $existing ) && isset( $existing['type'] ) && 'wp_error' === $existing['type'] ) {
		delete_option( 'torobpay_auth_error' );
	}
}

/**
 * Persist a merchant-level eligibility failure, or clear one the response has
 * actually ruled out.
 *
 * Eligibility checks the contract before the amount, so:
 *   - 200 clears every stored eligibility error
 *   - 1011, and 400/1000 ("no amount found"), mean the contract check passed,
 *     so only 1100 is dropped
 *   - 1099 and 1100 are stored side by side; a later 1099 does not drop 1100,
 *     because the contract was not re-checked
 *   - 401/1000, a 1000 with no HTTP status, a body with no code, a transport
 *     error or a 5xx leave 1100 in place
 *
 * @param  mixed $api_response Decoded eligibility response, or WP_Error.
 * @return void
 */
function torobpay_record_eligibility_api_error( $api_response ) {
	if ( ! is_array( $api_response ) ) {
		return;
	}

	// Any decoded body means the host answered, so a stored cURL/DNS notice is stale.
	torobpay_clear_connection_error();

	if ( ! empty( $api_response['successful'] ) ) {
		torobpay_clear_eligibility_api_error();
		return;
	}

	$code = torobpay_extract_api_error_code( $api_response );

	// 1011 and 400/1000 are only returned after the contract check has passed.
	// 401/1000 is "not authenticated" and says nothing about the contract.
	$status = torobpay_extract_api_http_status( $api_response );
	if ( '1011' === $code || ( '1000' === $code && 400 === $status ) ) {
		torobpay_forget_eligibility_error_codes( array( '1100' ) );
		return;
	}

	if ( '' === $code ) {
		return;
	}

	$definition = torobpay_get_api_error_definition( 'eligibility', $code );
	if ( ! $definition || empty( $definition['notify'] ) ) {
		return;
	}

	$entries = torobpay_get_eligibility_error_entries();
	$now     = time();

	if ( isset( $entries[ $code ] )
		&& ( $now - (int) $entries[ $code ]['last_seen'] ) < TOROBPAY_ELIGIBILITY_ERROR_REFRESH ) {
		return;
	}

	$first_seen = isset( $entries[ $code ]['first_seen'] ) ? (int) $entries[ $code ]['first_seen'] : $now;

	$entries[ $code ] = array(
		'first_seen' => $first_seen,
		'last_seen'  => $now,
	);

	torobpay_save_eligibility_error_entries( $entries );
}

/**
 * Stored eligibility failures, keyed by code.
 *
 * @return array<string,array{first_seen:int,last_seen:int}>
 */
function torobpay_get_eligibility_error_entries() {
	$stored = get_option( TOROBPAY_ELIGIBILITY_ERROR_OPTION );
	if ( ! is_array( $stored ) || empty( $stored ) ) {
		return array();
	}

	$entries = array();
	foreach ( $stored as $code => $row ) {
		$code = torobpay_normalize_api_error_code( $code );
		if ( '' === $code || ! is_array( $row ) ) {
			continue;
		}
		$entries[ $code ] = array(
			'first_seen' => isset( $row['first_seen'] ) ? (int) $row['first_seen'] : time(),
			'last_seen'  => isset( $row['last_seen'] ) ? (int) $row['last_seen'] : time(),
		);
	}

	return $entries;
}

/**
 * @param  array<string,array{first_seen:int,last_seen:int}> $entries
 * @return void
 */
function torobpay_save_eligibility_error_entries( array $entries ) {
	if ( empty( $entries ) ) {
		torobpay_clear_eligibility_api_error();
		return;
	}

	update_option( TOROBPAY_ELIGIBILITY_ERROR_OPTION, $entries, false );
}

/**
 * Drop specific stored eligibility codes and leave the rest in place.
 *
 * @param  string[] $codes
 * @return void
 */
function torobpay_forget_eligibility_error_codes( array $codes ) {
	$entries = torobpay_get_eligibility_error_entries();
	$changed = false;

	foreach ( $codes as $code ) {
		$code = torobpay_normalize_api_error_code( $code );
		if ( '' !== $code && isset( $entries[ $code ] ) ) {
			unset( $entries[ $code ] );
			$changed = true;
		}
	}

	if ( $changed ) {
		torobpay_save_eligibility_error_entries( $entries );
	}
}

/**
 * Drop every stored eligibility failure.
 *
 * @return void
 */
function torobpay_clear_eligibility_api_error() {
	if ( get_option( TOROBPAY_ELIGIBILITY_ERROR_OPTION ) ) {
		delete_option( TOROBPAY_ELIGIBILITY_ERROR_OPTION );
	}
}

/**
 * Ask eligibility once, with a known-valid amount, and apply the usual clear rules.
 *
 * Called from the contract notice's Check again button. A 200 clears every
 * stored eligibility error. 1011 and 400/1000 clear only 1100. 1099, 401/1000,
 * transport errors and 5xx leave 1100 in place.
 *
 * @return array{cleared:bool,message:string}
 */
function torobpay_probe_eligibility_contract() {
	$response = torobpay_request_eligibility_contract_probe();
	if ( null === $response || ! is_array( $response ) ) {
		return array(
			'cleared' => false,
			'message' => __( 'TorobPay could not be reached. Try again.', 'torobpay-for-woocommerce' ),
		);
	}

	torobpay_record_eligibility_api_error( $response );

	$entries = torobpay_get_eligibility_error_entries();
	if ( ! isset( $entries['1100'] ) ) {
		return array(
			'cleared' => true,
			'message' => '',
		);
	}

	$code = torobpay_extract_api_error_code( $response );
	if ( '1100' === $code ) {
		$message = __( 'The contract is still inactive.', 'torobpay-for-woocommerce' );
	} elseif ( '1099' === $code ) {
		$message = __( 'The account is inactive, so the contract was not re-checked.', 'torobpay-for-woocommerce' );
	} else {
		$message = __( 'The contract could not be confirmed.', 'torobpay-for-woocommerce' );
	}

	return array(
		'cleared' => false,
		'message' => $message,
	);
}

/**
 * Eligibility response for the manual contract check, or null when it cannot be sent.
 *
 * `torobpay_eligibility_contract_probe_response` may replace the HTTP call.
 * Returning null falls through to TorobPayAPI.
 *
 * @return mixed|null
 */
function torobpay_request_eligibility_contract_probe() {
	if ( function_exists( 'apply_filters' ) ) {
		$filtered = apply_filters( 'torobpay_eligibility_contract_probe_response', null );
		if ( null !== $filtered ) {
			return $filtered;
		}
	}

	if ( ! class_exists( 'TorobPayAPI' ) ) {
		return null;
	}

	return ( new TorobPayAPI() )->is_merchant_eligible( TOROBPAY_ELIGIBILITY_CONTRACT_PROBE_AMOUNT );
}

