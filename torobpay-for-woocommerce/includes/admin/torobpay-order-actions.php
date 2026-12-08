<?php
/**
 * Admin order actions, status field, and related AJAX.
 *
 * @package TorobPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Build the shared data object localized to the admin order-actions script.
 *
 * Used on both the WooCommerce order edit page and the TorobPay orders table so
 * the nonce set, modal icon, and action metadata stay in sync from one source.
 *
 * @return array
 */
function torobpay_get_admin_order_actions_localize_data() {
	return array(
		'refundNonce'    => wp_create_nonce( 'torobpay-refund-order' ),
		'probeNonce'     => wp_create_nonce( 'torobpay-probe-payment' ),
		'editSyncNonce'  => wp_create_nonce( 'torobpay-edit-sync-items' ),
		'preflightNonce' => wp_create_nonce( 'torobpay-action-preflight' ),
		'failNonce'      => wp_create_nonce( 'torobpay-fail-order' ),
		'dismissNonce'   => wp_create_nonce( 'torobpay-dismiss-action' ),
		'modalIconUrl'   => plugins_url( 'assets/images/icon.png', TOROBPAY_PLUGIN_FILE ),
		'actionMeta'     => function_exists( 'torobpay_get_action_meta' ) ? torobpay_get_action_meta() : array(),
	);
}

/**
 * Build compact action icon markup for a TorobPay order (order edit page).
 *
 * @param WC_Order $order Order object.
 * @return string Button HTML or empty string.
 */
function torobpay_build_order_actions_buttons_html( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return '';
	}

	if ( torobpay_should_bypass_order( $order, 'torobpay_build_order_actions_buttons_html' ) ) {
		return '';
	}

	$order_payment_method = $order->get_payment_method();
	if ( ! torobpay_is_torobpay_payment_method( $order_payment_method ) ) {
		return '';
	}

	$order_id            = $order->get_id();
	$_trb_is_paid        = torobpay_is_order_paid_for_actions( $order );
	$order_payment_token = torobpay_get_order_payment_token( $order );
	$buttons             = '';

	if ( $_trb_is_paid ) {
		$buttons .= sprintf(
			'<button type="button" class="trb-action-btn trb-btn-danger refund-order" data-order-id="%d" data-tooltip="%s">'
			. '<span class="dashicons dashicons-undo"></span>'
			. '</button>',
			$order_id,
			esc_attr__( 'Refund order', 'torobpay-for-woocommerce' )
		);
	}

	$edit_sync_token = $order_payment_token;
	$is_interrupted  = $order->get_meta( '_torobpay_editing_items' ) === 'yes' && $order->get_status() === 'on-hold';

	if ( $edit_sync_token && $is_interrupted ) {
		$buttons .= sprintf(
			'<button type="button" class="trb-action-btn trb-btn-warning edit-sync-items" data-order-id="%d" data-order-status="on-hold" data-tooltip="%s">'
			. '<span class="dashicons dashicons-update"></span>'
			. '</button>',
			$order_id,
			esc_attr__( 'Resume edit — item editing is incomplete', 'torobpay-for-woocommerce' )
		);
	} elseif ( $edit_sync_token && $_trb_is_paid ) {
		$buttons .= sprintf(
			'<button type="button" class="trb-action-btn trb-btn-primary edit-sync-items" data-order-id="%d" data-order-status="%s" data-tooltip="%s">'
			. '<span class="dashicons dashicons-edit"></span>'
			. '</button>',
			$order_id,
			esc_attr( $order->get_status() ),
			esc_attr__( 'Edit items', 'torobpay-for-woocommerce' )
		);
	}

	$needs_action = function_exists( 'torobpay_order_needs_action' ) && torobpay_order_needs_action( $order );

	if ( $needs_action ) {
		$action_code  = (string) $order->get_meta( '_torobpay_action_code' );
		$action_meta  = torobpay_get_action_meta( $action_code !== '' ? $action_code : '_unknown_' );
		$is_dismissed = function_exists( 'torobpay_order_action_dismissed' ) && torobpay_order_action_dismissed( $order );
		$buttons     .= sprintf(
			'<button type="button" class="trb-action-btn trb-btn-attention torobpay-action-alert severity-%s%s" data-order-id="%d" data-action-code="%s" data-action-reason="%s" data-tooltip="%s">'
			. '<span class="dashicons dashicons-warning"></span>'
			. '</button>',
			esc_attr( $action_meta['severity'] ),
			$is_dismissed ? ' is-dismissed' : '',
			$order_id,
			esc_attr( $action_code ),
			esc_attr( (string) $order->get_meta( '_torobpay_action_reason' ) ),
			esc_attr( $action_meta['label'] )
		);
	}

	if ( function_exists( 'torobpay_merchant_has_instore_payments' )
		&& torobpay_merchant_has_instore_payments()
		&& function_exists( 'torobpay_instore_order_allows_payment_qr' )
		&& torobpay_instore_order_allows_payment_qr( $order ) ) {
		$buttons .= sprintf(
			'<button type="button" class="trb-action-btn trb-btn-primary torobpay-show-instore-qr" data-order-id="%d" data-tooltip="%s">'
			. '<span class="dashicons dashicons-smartphone"></span>'
			. '</button>',
			$order_id,
			esc_attr__( 'Show payment QR', 'torobpay-for-woocommerce' )
		);
	}

	return $buttons;
}

/**
 * Render the TorobPay actions block for the order edit page (below status).
 *
 * @param WC_Order $order Order object.
 * @return string Block HTML or empty string.
 */
function torobpay_render_order_actions_group( $order ) {
	$buttons = torobpay_build_order_actions_buttons_html( $order );
	if ( $buttons === '' ) {
		return '';
	}

	return '<div class="torobpay-order-actions-block">'
		. '<h3>' . esc_html__( 'TorobPay actions:', 'torobpay-for-woocommerce' ) . '</h3>'
		. '<div class="trb-actions trb-order-actions">' . $buttons . '</div>'
		. '</div>';
}

add_action( 'wp_ajax_torobpay_refund_order', 'torobpay_ajax_refund_order' );
function torobpay_ajax_refund_order() {
	check_ajax_referer( 'torobpay-refund-order', 'security' );

	if ( ! current_user_can( 'edit_shop_orders' ) || empty( $_POST['order_id'] ) ) {
		wp_send_json_error( array( 'message' => __( 'An error occurred.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$order = wc_get_order( (int) $_POST['order_id'] );
	if ( ! $order ) {
		wp_send_json_error( array( 'message' => __( 'Order not found.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$order_payment_method = $order->get_payment_method();
	if ( ! torobpay_is_torobpay_payment_method( $order_payment_method ) ) {
		wp_send_json_error( array( 'message' => __( 'This order does not belong to TorobPay.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	if ( torobpay_should_bypass_order( $order, __FUNCTION__ ) ) {
		wp_send_json_error( array( 'message' => __( 'This order is a marketplace vendor sub-order and has no independent payment token.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	// Confirm remote cancel before creating a local refund.
	$from_status = $order->get_status();
	$cancel_ok   = torobpay_cancel_order( $order->get_id(), $from_status );

	$fresh_for_guard = torobpay_get_fresh_order( $order->get_id() ) ?: $order;
	$confirmed       = torobpay_has_confirmed_cancellation(
		$fresh_for_guard,
		torobpay_get_order_payment_token( $fresh_for_guard )
	);

	if ( ! $cancel_ok || ! $confirmed ) {
		wp_send_json_error( array( 'message' => __( 'Refund was not confirmed in TorobPay; local refund was not recorded to avoid a financial mismatch. Please check the payment status in the TorobPay panel.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$order = $fresh_for_guard;

	torobpay_clear_order_cache( $order );

	$line_items = array();
	foreach ( $order->get_items() as $item_id => $item ) {
		$line_items[ $item_id ] = array(
			'qty'          => $item->get_quantity(),
			'refund_total' => $item->get_total(),
			'refund_tax'   => $item->get_total_tax(),
		);
	}

	$refund = wc_create_refund(
		array(
			'order_id'      => $order->get_id(),
			'amount'        => $order->get_total(),
			'reason'        => __( 'TorobPay refund', 'torobpay-for-woocommerce' ),
			'line_items'    => $line_items,
			'restock_items' => true,
		)
	);

	if ( is_wp_error( $refund ) ) {
		wp_send_json_error( array( 'message' => __( 'Error creating refund: ', 'torobpay-for-woocommerce' ) . $refund->get_error_message() ) );
		return;
	}

	torobpay_mark_refund_torobpay_confirmed( $refund );

	$order->update_meta_data( '_torobpay_stock_restored', 'yes' );
	$order->save();

	$fresh_order = torobpay_get_fresh_order( $order->get_id() );
	if ( $fresh_order ) {
		torobpay_cache_payment_status( $fresh_order, 'REVERT' );
		if ( function_exists( 'torobpay_clear_action_required' ) ) {
			torobpay_clear_action_required( $fresh_order );
		}
	}

	wp_send_json_success( array( 'message' => __( 'Order refunded successfully.', 'torobpay-for-woocommerce' ) ) );
}

/**
 * Action Needed probe. VERIFY may settle and heal; otherwise suggest the next action.
 */
add_action( 'wp_ajax_torobpay_probe_payment', 'torobpay_ajax_probe_payment' );
function torobpay_ajax_probe_payment() {
	check_ajax_referer( 'torobpay-probe-payment', 'security' );

	if ( ! current_user_can( 'edit_shop_orders' ) || empty( $_POST['order_id'] ) ) {
		wp_send_json_error( array( 'message' => __( 'An error occurred.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$order_id = (int) $_POST['order_id'];
	$order    = wc_get_order( $order_id );
	if ( ! $order ) {
		wp_send_json_error( array( 'message' => __( 'Order not found.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	if ( ! torobpay_is_torobpay_payment_method( $order->get_payment_method() ) ) {
		wp_send_json_error( array( 'message' => __( 'This order does not belong to TorobPay.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	if ( torobpay_should_bypass_order( $order, __FUNCTION__ ) ) {
		wp_send_json_error( array( 'message' => __( 'This order is a marketplace vendor sub-order and has no independent payment token.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$was_flagged = torobpay_order_needs_action( $order );
	$probe_status = function_exists( 'torobpay_get_cached_payment_status' ) ? torobpay_get_cached_payment_status( $order ) : '';

	$probe_cooldown = 60;
	$last_probe     = (int) $order->get_meta( '_torobpay_last_modal_probe' );
	$on_cooldown    = $last_probe > 0 && ( time() - $last_probe ) < $probe_cooldown;

	if ( ! $on_cooldown && torobpay_get_order_payment_token( $order ) ) {
		$order->update_meta_data( '_torobpay_last_modal_probe', time() );
		$order->save_meta_data();
		$probe_status = torobpay_reconcile_order( $order, 'modal_probe' );
		$order = torobpay_get_fresh_order( $order_id ) ?: wc_get_order( $order_id );
		if ( $order && '' === $probe_status && function_exists( 'torobpay_get_cached_payment_status' ) ) {
			$probe_status = torobpay_get_cached_payment_status( $order );
		}
	}

	if ( $order && torobpay_remote_status_is_paid( $probe_status ) ) {
		if ( torobpay_flag_remote_wc_status_downgrade_divergence( $order, $probe_status ) ) {
			$order = torobpay_get_fresh_order( $order_id ) ?: $order;
		} elseif ( torobpay_flag_local_refund_divergence( $order, $probe_status ) ) {
			$order = torobpay_get_fresh_order( $order_id ) ?: $order;
		} elseif ( ! torobpay_order_wc_is_paid_for_reconcile( $order )
			&& ! in_array( $order->get_status(), array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			if ( 'VERIFY' === strtoupper( (string) $probe_status ) ) {
				torobpay_set_action_required( $order, 'settle_pending' );
			} else {
				torobpay_set_action_required( $order, torobpay_get_settle_divergence_code( $order ) );
			}
			$order = torobpay_get_fresh_order( $order_id ) ?: $order;
		}
	}

	$needs_action = $order && torobpay_order_needs_action( $order );
	$resolved     = $was_flagged && ! $needs_action;

	if ( ! $needs_action ) {
		wp_send_json_success(
			array(
				'needs_action' => false,
				'resolved'     => $resolved,
				'reload'       => $resolved,
				'message'      => $resolved
					? __( 'Payment status was synced with TorobPay and no further action is needed.', 'torobpay-for-woocommerce' )
					: __( 'No mismatch was found between WooCommerce and TorobPay status.', 'torobpay-for-woocommerce' ),
			)
		);
		return;
	}

	$code = (string) $order->get_meta( '_torobpay_action_code' );
	$reason = (string) $order->get_meta( '_torobpay_action_reason' );

	if ( 'REVERT' === $probe_status ) {
		// The live probe already confirmed REVERT, so do not offer another
		// auto-heal here. The merchant can only mark the order failed or dismiss.
		$code   = 'revert_divergence';
		$reason = '';
	}

	$meta = torobpay_get_action_meta( $code !== '' ? $code : '_unknown_' );

	wp_send_json_success(
		array(
			'needs_action' => true,
			'resolved'     => false,
			'reload'       => false,
			'remote_status' => $probe_status,
			'code'         => $code,
			'reason'       => $reason,
			'label'        => $meta['label'],
			'description'  => $meta['description'],
			'severity'     => $meta['severity'],
			'actions'      => array_values( $meta['actions'] ),
		)
	);
}

/**
 * AJAX handler: mark a flagged TorobPay order as failed.
 *
 * Used by the "Action Needed" modal when TorobPay reports the payment was
 * reverted/cancelled (REVERT) and the merchant confirms no money was captured.
 * Sets the order to "failed" and clears the action-required projection.
 */
add_action( 'wp_ajax_torobpay_fail_order', 'torobpay_ajax_fail_order' );
function torobpay_ajax_fail_order() {
	check_ajax_referer( 'torobpay-fail-order', 'security' );

	if ( ! current_user_can( 'edit_shop_orders' ) || empty( $_POST['order_id'] ) ) {
		wp_send_json_error( array( 'message' => __( 'An error occurred.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$order = wc_get_order( (int) $_POST['order_id'] );
	if ( ! $order ) {
		wp_send_json_error( array( 'message' => __( 'Order not found.', 'torobpay-for-woocommerce' ) ) );
		return;
	}
	if ( ! torobpay_is_torobpay_payment_method( $order->get_payment_method() ) ) {
		wp_send_json_error( array( 'message' => __( 'This order does not belong to TorobPay.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	if ( torobpay_should_bypass_order( $order, __FUNCTION__ ) ) {
		wp_send_json_error( array( 'message' => __( 'This order is a marketplace vendor sub-order and has no independent payment token.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	if ( ! $order->has_status( 'failed' ) ) {
		$order->update_status(
			'failed',
			__( 'TorobPay: With admin confirmation, and because payment was cancelled/incomplete in TorobPay, the order was marked as "Failed".', 'torobpay-for-woocommerce' )
		);
	}

	// Re-read fresh and clear the flag last so the passive status hook can't
	// re-flag the order during the update above.
	$fresh = function_exists( 'torobpay_get_fresh_order' ) ? ( torobpay_get_fresh_order( $order->get_id() ) ?: $order ) : $order;
	if ( function_exists( 'torobpay_clear_action_required' ) ) {
		torobpay_clear_action_required( $fresh );
	}

	wp_send_json_success( array( 'message' => __( 'The order was marked as "Failed" and the warning was cleared.', 'torobpay-for-woocommerce' ) ) );
}

/**
 * Dismiss the Action Needed alert. The list row stays until the order is resolved.
 */
add_action( 'wp_ajax_torobpay_dismiss_action', 'torobpay_ajax_dismiss_action' );
function torobpay_ajax_dismiss_action() {
	check_ajax_referer( 'torobpay-dismiss-action', 'security' );

	if ( ! current_user_can( 'edit_shop_orders' ) || empty( $_POST['order_id'] ) ) {
		wp_send_json_error( array( 'message' => __( 'An error occurred.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$order = wc_get_order( (int) $_POST['order_id'] );
	if ( ! $order ) {
		wp_send_json_error( array( 'message' => __( 'Order not found.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	if ( ! torobpay_is_torobpay_payment_method( $order->get_payment_method() ) ) {
		wp_send_json_error( array( 'message' => __( 'This order does not belong to TorobPay.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	if ( torobpay_should_bypass_order( $order, __FUNCTION__ ) ) {
		wp_send_json_error( array( 'message' => __( 'This order is a marketplace vendor sub-order and has no independent payment token.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$order->add_order_note( '<span class="torobpay-notice">' . esc_html__( 'TorobPay: The "Action required" warning was reviewed and dismissed by an admin; the order remains listed until fully resolved.', 'torobpay-for-woocommerce' ) . '</span>' );
	if ( function_exists( 'torobpay_dismiss_action_required' ) ) {
		torobpay_dismiss_action_required( $order );
	}

	wp_send_json_success( array( 'message' => __( 'Warning removed from notices; the order remains in the list until fully resolved.', 'torobpay-for-woocommerce' ) ) );
}

add_action( 'woocommerce_admin_order_data_after_shipping_address', 'torobpay_add_order_status_field', 10, 1 );
function torobpay_add_order_status_field( $order ) {
	if ( torobpay_should_bypass_order( $order, __FUNCTION__ ) ) {
		return;
	}

	$order_payment_method = $order->get_payment_method();
	if ( ! torobpay_is_torobpay_payment_method( $order_payment_method ) ) {
		return;
	}

	$payment_token = torobpay_get_order_payment_token( $order );
	$token_history = $order->get_meta( '_torobpay_token_history' );
	$has_any_token = ! empty( $payment_token ) || ( is_array( $token_history ) && count( $token_history ) > 0 );

	// Empty cache = unknown until AJAX refresh; VERIFY→settle heal is via Action Needed probe.
	if ( ! $has_any_token ) {
		$status_text = 'TOKEN_MISSING';
	} else {
		$cached_status = $order->get_meta( '_torobpay_cached_status' );
		$cached_time   = $order->get_meta( '_torobpay_cached_status_time' );

		$use_cache = false;
		if ( $cached_status && $cached_time ) {
			$time_diff = time() - intval( $cached_time );
			if ( $time_diff < 300 ) {
				$use_cache = true;
			}
		}

		if ( $use_cache ) {
			$status_text = $cached_status;
			if ( function_exists( 'torobpay_flag_divergence_from_status' ) ) {
				torobpay_flag_divergence_from_status( $order, $cached_status );
			}
		} else {
			$status_text = __( 'Loading...', 'torobpay-for-woocommerce' );
		}
	}

	$formatted_status = torobpay_format_payment_status( $status_text );

	$hide_refresh = ! $has_any_token;

	$actions_html = torobpay_render_order_actions_group( $order );

	echo '<div class="order_data_column torobpay_order_status">';
	echo '<h3>' . esc_html__( 'Order status in TorobPay:', 'torobpay-for-woocommerce' );
	if ( function_exists( 'torobpay_is_instore_order' ) && torobpay_is_instore_order( $order ) ) {
		echo ' <span class="torobpay-instore-badge">' . esc_html__( 'In-store', 'torobpay-for-woocommerce' ) . '</span>';
	}
	echo '</h3>';
	echo '<div class="address">';
	echo '<div id="torobpay-status-display">';
	echo '<span id="torobpay-status-value" class="' . esc_attr( $formatted_status['class'] ) . '">' . esc_html( $formatted_status['text'] ) . '</span>';
	if ( ! $hide_refresh ) {
		echo '<a href="#" id="torobpay-refresh-status" class="torobpay-refresh-link" title="' . esc_attr__( 'Refresh status', 'torobpay-for-woocommerce' ) . '"><span class="dashicons dashicons-update"></span></a>';
	}
	echo '</div>';
	if ( $actions_html !== '' ) {
		echo wp_kses( $actions_html, torobpay_kses_allowed_html() );
	}
	echo '</div>';
	echo '</div>';

	torobpay_enqueue_admin_order_actions_assets();

	if ( ! $hide_refresh ) {
		$auto_refresh = $use_cache ? '' : "\n\t\ttorobpayRefreshStatus();\n";
		$js           = 'jQuery(document).ready(function($) {' . $auto_refresh . '
		$(\'#torobpay-refresh-status\').on(\'click\', function(e) {
			e.preventDefault();
			torobpayRefreshStatus();
		});

		function torobpayRefreshStatus() {
			var $link = $(\'#torobpay-refresh-status\');
			var $statusValue = $(\'#torobpay-status-value\');
			
			$link.addClass(\'disabled\');
			$statusValue
				.removeClass(\'status-success status-pending status-failed status-unknown\')
				.addClass(\'status-loading\')
				.html(' . wp_json_encode( __( 'Loading...', 'torobpay-for-woocommerce' ) ) . ');

			$.ajax({
				url: ajaxurl,
				type: \'POST\',
				data: {
					action: \'torobpay_get_order_status\',
					order_id: ' . (int) $order->get_id() . ',
					security: ' . wp_json_encode( wp_create_nonce( 'torobpay_order_status_' . $order->get_id() ) ) . '
				},
				success: function(response) {
					if (response.success) {
						$statusValue
							.removeClass(\'status-success status-pending status-failed status-unknown status-loading\')
							.addClass(response.data.status_class)
							.html(response.data.status_text);
					} else {
						$statusValue
							.removeClass(\'status-success status-pending status-loading status-unknown\')
							.addClass(\'status-failed\')
							.html(' . wp_json_encode( __( '✕ Error loading', 'torobpay-for-woocommerce' ) ) . ');
					}
				},
				error: function() {
					$statusValue
						.removeClass(\'status-success status-pending status-loading status-unknown\')
						.addClass(\'status-failed\')
						.html(' . wp_json_encode( __( '✕ Error loading', 'torobpay-for-woocommerce' ) ) . ');
				},
				complete: function() {
					$link.removeClass(\'disabled\');
				}
			});
		}
	});';

		wp_add_inline_script( 'torobpay-admin-order-actions', $js );
	}
}

add_action( 'wp_ajax_torobpay_get_order_status', 'torobpay_ajax_get_order_status' );
function torobpay_ajax_get_order_status() {
	$order_id = isset( $_POST['order_id'] ) ? intval( $_POST['order_id'] ) : 0;
	if ( ! $order_id || ! check_ajax_referer( 'torobpay_order_status_' . $order_id, 'security', false ) ) {
		wp_send_json_error( array( 'message' => __( 'Invalid request', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	if ( ! current_user_can( 'edit_shop_orders' ) ) {
		wp_send_json_error( array( 'message' => __( 'Unauthorized', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		wp_send_json_error( array( 'message' => __( 'Order not found', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$order_payment_method = $order->get_payment_method();
	if ( ! torobpay_is_torobpay_payment_method( $order_payment_method ) ) {
		wp_send_json_error( array( 'message' => __( 'This order is not a TorobPay order', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$payment_token = torobpay_get_order_payment_token( $order );
	if ( ! $payment_token ) {
		wp_send_json_error( array( 'message' => __( 'Payment token not found', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$api      = new TorobPayAPI();
	$response = $api->status( $payment_token );

	if ( is_wp_error( $response ) || ! isset( $response['successful'] ) || ! $response['successful'] ) {
		torobpay_debug_log( 'TorobPay: Order status refresh failed for order ' . $order_id . '. Trying token history fallback.' );

		if ( ! torobpay_rescue_payment_status( $order, $order_id, $order->get_status() ) ) {
			$error_message = is_wp_error( $response )
				? $response->get_error_message()
				: ( isset( $response['message'] ) ? $response['message'] : __( 'Unknown error', 'torobpay-for-woocommerce' ) );
			wp_send_json_error( array( 'message' => __( 'API error: ', 'torobpay-for-woocommerce' ) . $error_message ) );
			return;
		}

		$order = torobpay_get_fresh_order( $order_id ) ?: wc_get_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'The order could not be loaded after restoring history.', 'torobpay-for-woocommerce' ) ) );
			return;
		}

		$payment_token = torobpay_get_order_payment_token( $order );
		if ( ! $payment_token ) {
			wp_send_json_error( array( 'message' => __( 'Payment token not found', 'torobpay-for-woocommerce' ) ) );
			return;
		}

		$response = $api->status( $payment_token );
		if ( is_wp_error( $response ) || ! isset( $response['successful'] ) || ! $response['successful'] ) {
			$error_message = is_wp_error( $response )
				? $response->get_error_message()
				: ( isset( $response['message'] ) ? $response['message'] : __( 'Unknown error', 'torobpay-for-woocommerce' ) );
			wp_send_json_error( array( 'message' => __( 'API error: ', 'torobpay-for-woocommerce' ) . $error_message ) );
			return;
		}
	}

	$status = isset( $response['response']['status'] ) ? $response['response']['status'] : '';

	$formatted_status = torobpay_format_payment_status( $status );

	$api_txn = isset( $response['response']['transactionId'] ) ? (string) $response['response']['transactionId'] : '';
	torobpay_cache_payment_status( $order, $status, $api_txn );

	if ( function_exists( 'torobpay_flag_divergence_from_status' ) ) {
		torobpay_flag_divergence_from_status( $order, $status );
	}

	wp_send_json_success(
		array(
			'status_class' => $formatted_status['class'],
			'status_text'  => $formatted_status['text'],
			'raw_status'   => $status,
		)
	);
}

/**
 * Preflight for refund / edit-sync: refresh status, settle if VERIFY, then succeed or error.
 */
add_action( 'wp_ajax_torobpay_preflight_action', 'torobpay_ajax_preflight_action' );
function torobpay_ajax_preflight_action() {
	check_ajax_referer( 'torobpay-action-preflight', 'security' );

	if ( ! current_user_can( 'edit_shop_orders' ) ) {
		wp_send_json_error( array( 'message' => __( 'Unauthorized', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$order_id = isset( $_POST['order_id'] ) ? intval( $_POST['order_id'] ) : 0;
	if ( ! $order_id ) {
		wp_send_json_error( array( 'message' => __( 'Invalid order ID', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		wp_send_json_error( array( 'message' => __( 'Order not found', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	if ( torobpay_should_bypass_order( $order, __FUNCTION__ ) ) {
		wp_send_json_error( array( 'message' => __( 'This order is a marketplace vendor sub-order and has no independent payment token.', 'torobpay-for-woocommerce' ) ) );
		return;
	}

	$preflight_result = torobpay_run_action_preflight( $order );

	if ( $preflight_result['success'] ) {
		wp_send_json_success( array( 'raw_status' => $preflight_result['raw_status'] ) );
		return;
	}

	wp_send_json_error(
		array(
			'message'    => $preflight_result['message'],
			'raw_status' => $preflight_result['raw_status'],
		)
	);
}

function torobpay_format_payment_status( $status ) {
	if ( __( 'Loading...', 'torobpay-for-woocommerce' ) === $status ) {
		return array(
			'class' => 'status-loading',
			'text'  => $status,
		);
	}

	$meta = torobpay_get_payment_status_meta( $status );

	return array(
		'class' => $meta['css_class'],
		'text'  => $meta['text'],
	);
}
