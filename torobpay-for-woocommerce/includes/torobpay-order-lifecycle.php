<?php
/**
 * Order lifecycle hooks: activation, item sync, refund notes, and stock restore.
 *
 * @package TorobPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Log when the checkout order's customer does not match the current user or session.
 */
add_action( 'woocommerce_checkout_order_created', 'torobpay_detect_order_session_mismatch', 5, 1 );
function torobpay_detect_order_session_mismatch( $order ) {
	if ( ! $order || ! function_exists( 'WC' ) || ! WC()->session ) {
		return;
	}

	$order_customer_id   = $order->get_customer_id();
	$current_user_id     = get_current_user_id();
	$session_customer_id = WC()->session->get( 'customer_id' );

	$mismatch_detected = false;
	$mismatch_details  = array();

	if ( $current_user_id > 0 && $order_customer_id > 0 && $current_user_id !== $order_customer_id ) {
		$mismatch_detected  = true;
		$mismatch_details[] = sprintf(
			'Logged-in user %d but order assigned to customer %d',
			$current_user_id,
			$order_customer_id
		);
	}

	if ( $session_customer_id && $current_user_id > 0 && absint( $session_customer_id ) !== $current_user_id ) {
		$mismatch_detected  = true;
		$mismatch_details[] = sprintf(
			'Session customer_id %s but logged-in user is %d',
			$session_customer_id,
			$current_user_id
		);
	}

	if ( $mismatch_detected ) {
		$log_message = sprintf(
			'TorobPay SECURITY WARNING: Potential session contamination detected for order #%d. Details: %s. IP: %s, User-Agent: %s',
			$order->get_id(),
			implode( '; ', $mismatch_details ),
			isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown',
			isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : 'unknown'
		);

		torobpay_debug_log( $log_message );
	}
}

register_activation_hook( TOROBPAY_PLUGIN_FILE, 'torobpay_wc_gateway_activate' );
function torobpay_wc_gateway_activate() {
	/**
	 * Fires after TorobPay gateway activation tasks complete.
	 */
	do_action( 'torobpay_wc_gateway_activated' );
}

register_deactivation_hook( TOROBPAY_PLUGIN_FILE, 'torobpay_wc_gateway_deactivate' );
function torobpay_wc_gateway_deactivate() {
	if ( function_exists( 'torobpay_clear_provision_schedules' ) ) {
		torobpay_clear_provision_schedules();
	}
}


add_action( 'woocommerce_order_status_changed', 'torobpay_order_status_update_items', 99, 4 );

function torobpay_order_status_update_items( $order_id, $from_status, $to_status, $order ) {
	return torobpay_sync_order_items_to_torobpay( $order_id, $from_status, $to_status, $order );
}

/**
 * Sync changed order items to TorobPay and report the result.
 *
 * @param int      $order_id The order ID.
 * @param string   $from_status The old status.
 * @param string   $to_status The new status.
 * @param WC_Order $order The order object.
 * @param bool     $force When true, skip status-transition guards (edit-sync modal save).
 * @return true|WP_Error True when synced or intentionally skipped; WP_Error on failed sync.
 */
function torobpay_sync_order_items_to_torobpay( $order_id, $from_status, $to_status, $order, $force = false ) {
	// Marketplace vendor sub-orders have no payment token.
	if ( torobpay_should_bypass_order( $order, __FUNCTION__ ) ) {
		return true;
	}

	torobpay_debug_log( sprintf( 'TorobPay Debug: order_status_changed fired for order %d: from=%s to=%s payment_method=%s', $order_id, $from_status, $to_status, method_exists( $order, 'get_payment_method' ) ? $order->get_payment_method() : 'N/A' ) );
	$order_payment_method = $order->get_payment_method();
	if ( ! torobpay_is_torobpay_payment_method( $order_payment_method ) ) {
		return true;
	}

	// In-store POS never goes through process_payment(). Completing that payment
	// (pending → completed) is not an item edit; calling update() fails with API 1012
	// ("new amount must be less than the original amount"). Edit-sync still uses $force.
	if ( ! $force && function_exists( 'torobpay_is_instore_order' ) && torobpay_is_instore_order( $order ) ) {
		torobpay_debug_log( sprintf( 'TorobPay Debug: Skipping item update() for in-store order %d', $order_id ) );
		return true;
	}

	// Skip the unlock transition (any paid status → on-hold) during edit-sync flow.
	if ( ! $force && $order->get_meta( '_torobpay_editing_items' ) === 'yes' && $to_status === 'on-hold' ) {
		return true;
	}

	// Status-change hook only syncs on pending/on-hold → processing/completed.
	// The edit-sync modal passes $force so custom restore targets still reach TorobPay.
	if ( ! $force ) {
		if ( ! in_array( $to_status, array( 'processing', 'completed' ), true ) ) {
			return true;
		}

		if ( ! in_array( $from_status, array( 'pending', 'on-hold' ), true ) ) {
			return true;
		}
	}

	$order_data    = [
		'items'    => $order->get_items(),
		'total'    => $order->get_total(),
		'discount' => $order->get_discount_total(),
	];
	$items_hash    = md5( json_encode( $order_data ) );
	$previous_hash = $order->get_meta( '_torobpay_items_hash' );
	$item_count = is_array( $order_data['items'] ) ? count( $order_data['items'] ) : ( $order_data['items'] instanceof Countable ? count( $order_data['items'] ) : 'n/a' );
	torobpay_debug_log( sprintf( 'TorobPay Debug: order %d hash check previous=%s current=%s item_count=%s total=%s discount=%s', $order_id, $previous_hash ? $previous_hash : 'none', $items_hash, $item_count, $order_data['total'], $order_data['discount'] ) );

	if ( $previous_hash && $previous_hash === $items_hash ) {
		torobpay_debug_log( sprintf( 'TorobPay Debug: Skipping order %d because items hash unchanged', $order_id ) );
		return true;
	}

	$order_payment_token = torobpay_get_order_payment_token( $order );
	if ( ! $order_payment_token ) {
		return new WP_Error( 'torobpay_missing_payment_token', __( 'TorobPay payment token was not found for this order.', 'torobpay-for-woocommerce' ) );
	}

	torobpay_debug_log( sprintf( 'TorobPay Debug: Sending update() for order %d', $order_id ) );

	$torobPayAPI = new TorobPayAPI();
	$response    = torobpay_retry_api_call(
		function () use ( $torobPayAPI, $order, $order_payment_token ) {
			return $torobPayAPI->update( $order, $order_payment_token );
		},
		3,
		'Update',
		$order_id
	);

	torobpay_handle_response( $order, $response, 'update' );
	if ( is_wp_error( $response ) ) {
		torobpay_debug_log( sprintf( 'TorobPay Debug: update() response error for order %d: %s', $order_id, $response->get_error_message() ) );
	} else {
		$successful = isset( $response['successful'] ) && $response['successful'] ? 'true' : 'false';
		torobpay_debug_log( sprintf( 'TorobPay Debug: update() response for order %d successful=%s', $order_id, $successful ) );
	}

	if ( ! torobpay_api_response_is_successful( $response ) ) {
		return new WP_Error(
			'torobpay_update_failed',
			torobpay_get_api_response_error_message( $response, __( 'Updating the order in TorobPay failed.', 'torobpay-for-woocommerce' ) )
		);
	}

	$order->update_meta_data( '_torobpay_items_hash', $items_hash );
	$order->save();
	torobpay_debug_log( sprintf( 'TorobPay Debug: Stored new items hash for order %d: %s', $order_id, $items_hash ) );

	return true;
}

add_action( 'wp_insert_comment', 'torobpay_remove_redundant_refund_note_after_insert', PHP_INT_MAX, 2 );
function torobpay_remove_redundant_refund_note_after_insert( $comment_id, $comment ) {
	if ( is_object( $comment ) ) {
		$comment_type = $comment->comment_type ?? '';
		$order_id     = isset( $comment->comment_post_ID ) ? absint( $comment->comment_post_ID ) : 0;
		$content      = isset( $comment->comment_content ) ? wp_strip_all_tags( $comment->comment_content ) : '';
	} else {
		$comment_type = isset( $comment['comment_type'] ) ? $comment['comment_type'] : '';
		$order_id     = isset( $comment['comment_post_ID'] ) ? absint( $comment['comment_post_ID'] ) : 0;
		$content      = isset( $comment['comment_content'] ) ? wp_strip_all_tags( $comment['comment_content'] ) : '';
	}

	if ( $comment_type !== 'order_note' ) {
		return;
	}

	if ( ! $order_id ) {
		return;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return;
	}

	if ( ! torobpay_is_torobpay_payment_method( $order->get_payment_method() ) ) {
		return;
	}

	if ( $content === '' ) {
		return;
	}

	if ( stripos( $content, __( 'TorobPay', 'torobpay-for-woocommerce' ) ) !== false ) {
		return;
	}

	$matches_redundant = (
		stripos( $content, __( 'Order status is set for refund', 'torobpay-for-woocommerce' ) ) !== false ||
		stripos( $content, 'Order status set to refunded' ) !== false
	);

	if ( $matches_redundant ) {
		wp_delete_comment( $comment_id, true );
	}
}

// Note: When wc_create_refund() is used (via the Refund button), it already handles
// stock restoration. This hook ensures stock is restored when order status is manually
// changed to failed/refunded without using the refund button.
add_action( 'woocommerce_order_status_failed', 'torobpay_handle_restore_stock', 10, 2 );
add_action( 'woocommerce_order_status_refunded', 'torobpay_handle_restore_stock', 10, 2 );

function torobpay_handle_restore_stock( $order_id, $order ) {
	if ( ! torobpay_is_torobpay_payment_method( $order->get_payment_method() ) ) {
		return;
	}
	// Sub-orders duplicate the parent's line items; restocking both over-restocks.
	if ( torobpay_should_bypass_order( $order, __FUNCTION__ ) ) {
		return;
	}
	torobpay_clear_order_cache( $order );
	torobpay_restore_stock( $order );
}

function torobpay_clear_order_cache( $order ) {
	$order->delete_meta_data( '_torobpay_verification_status' );
	$order->delete_meta_data( '_torobpay_verification_timestamp' );
	$order->delete_meta_data( '_torobpay_verification_hash' );
	$order->delete_meta_data( '_torobpay_api_transaction_id' );
	$order->delete_meta_data( '_torobpay_cached_status' );
	$order->delete_meta_data( '_torobpay_cached_status_time' );
	$order->save_meta_data();
}
