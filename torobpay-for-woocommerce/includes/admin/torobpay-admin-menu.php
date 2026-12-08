<?php
/**
 * Admin menu, orders screen, notification bar, and plugin action links.
 *
 * @package TorobPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'plugin_action_links_' . TOROBPAY_PLUGIN, 'torobpay_plugin_action_links' );
function torobpay_plugin_action_links( $links ) {
	$params = array(
		'page'    => 'wc-settings',
		'tab'     => 'checkout',
		'section' => 'WC_Gateway_TorobPay',
	);

	$admin_url    = add_query_arg( $params, 'admin.php' );
	$plugin_links = array(
		"<a href='" . esc_url( $admin_url ) . "'>" . esc_html__( 'Settings', 'torobpay-for-woocommerce' ) . '</a>',
		"<a href='https://torobpay.com/'>" . esc_html__( 'Support', 'torobpay-for-woocommerce' ) . '</a>',
	);

	return array_merge( $plugin_links, $links );
}

add_action( 'admin_menu', 'torobpay_admin_menu' );
function torobpay_admin_menu() {
	$torobpay_plugin_path = plugin_dir_path( TOROBPAY_PLUGIN_FILE );

	$campaign_page_file        = $torobpay_plugin_path . 'campaign-page.php';
	$support_page_file         = $torobpay_plugin_path . 'support-page.php';
	$widget_settings_page_file = $torobpay_plugin_path . 'includes/widget-settings-page.php';

	if ( file_exists( $campaign_page_file ) ) {
		require_once $campaign_page_file;
	}

	if ( file_exists( $support_page_file ) ) {
		require_once $support_page_file;
	}

	if ( file_exists( $widget_settings_page_file ) ) {
		require_once $widget_settings_page_file;
	}

	$icon_url = plugin_dir_url( TOROBPAY_PLUGIN_FILE ) . 'assets/images/icon.png';

	$orders_page = add_menu_page(
		__( 'TorobPay', 'torobpay-for-woocommerce' ),
		__( 'TorobPay', 'torobpay-for-woocommerce' ),
		'manage_woocommerce',
		'torobpay-orders',
		'torobpay_orders_page',
		$icon_url,
		26
	);

	add_action( "load-$orders_page", 'torobpay_orders_screen_options' );

	add_submenu_page(
		'torobpay-orders',
		__( 'Orders', 'torobpay-for-woocommerce' ),
		__( 'Orders', 'torobpay-for-woocommerce' ),
		'manage_woocommerce',
		'torobpay-orders',
		'torobpay_orders_page'
	);

	add_submenu_page(
		'torobpay-orders',
		__( 'Join campaign', 'torobpay-for-woocommerce' ),
		__( 'Join campaign', 'torobpay-for-woocommerce' ),
		'manage_woocommerce',
		'torobpay-campaign',
		'torobpay_campaign_page'
	);

	add_submenu_page(
		'torobpay-orders',
		__( 'Support', 'torobpay-for-woocommerce' ),
		__( 'Support', 'torobpay-for-woocommerce' ),
		'manage_woocommerce',
		'torobpay-support',
		'torobpay_support_page'
	);

	add_submenu_page(
		'torobpay-orders',
		__( 'TorobPay visual settings', 'torobpay-for-woocommerce' ),
		__( 'TorobPay visual settings', 'torobpay-for-woocommerce' ),
		'manage_woocommerce',
		'torobpay-widget',
		'torobpay_widget_settings_page'
	);

	add_submenu_page(
		'torobpay-orders',
		__( 'Gateway settings', 'torobpay-for-woocommerce' ),
		__( 'Gateway settings', 'torobpay-for-woocommerce' ),
		'manage_woocommerce',
		'torobpay-settings',
		'torobpay_gateway_settings_page'
	);
}

add_action( 'admin_bar_menu', 'torobpay_add_admin_bar_notification_node', 100 );
function torobpay_add_admin_bar_notification_node( $wp_admin_bar ) {
	if ( ! is_admin() || ! is_admin_bar_showing() || ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	if ( ! function_exists( 'torobpay_get_notification_badge_count' ) ) {
		return;
	}

	$badge_count = torobpay_get_notification_badge_count();
	$tier        = torobpay_get_notification_tier();

	$badge_html = '<span class="torobpay-notif-badge"'
		. ( $badge_count > 0 ? '' : ' style="display:none;"' )
		. '>'
		. ( $badge_count > 0 ? intval( $badge_count ) : '' )
		. '</span>';

	// CSS background on .ab-icon (icon.png) — img/svg inside the admin bar
	// is stripped or hidden by kses / admin-bar CSS.
	$bell_icon = '<span class="ab-icon torobpay-notif-logo-wrap" aria-hidden="true"></span>';

	$title_html   = wp_kses(
		$bell_icon . '<span class="torobpay-notif-label">' . esc_html__( 'TorobPay notifications', 'torobpay-for-woocommerce' ) . '</span>' . $badge_html,
		torobpay_kses_allowed_html()
	);
	$parent_class = 'torobpay-notifications-bar-node';
	if ( 'critical' === $tier ) {
		$parent_class .= ' has-attention-critical';
	} elseif ( 'notice' === $tier ) {
		$parent_class .= ' has-attention-notice';
	}

	$wp_admin_bar->add_node(
		array(
			'id'    => 'torobpay-notifications',
			'title' => $title_html,
			'href'  => '#',
			'meta'  => array(
				'class' => $parent_class,
				'title' => __( 'TorobPay notifications', 'torobpay-for-woocommerce' ),
			),
		)
	);

	// Each opens the notification modal pre-filtered to that category
	// (handled in admin-notification-center.js by parsing the node id).
	if ( function_exists( 'torobpay_get_notification_category_map' )
		&& function_exists( 'torobpay_get_notification_category_stats' ) ) {

		$category_map   = torobpay_get_notification_category_map();
		$category_stats = torobpay_get_notification_category_stats();

		foreach ( $category_map as $cat_id => $cat ) {
			$count    = isset( $category_stats[ $cat_id ] ) ? (int) $category_stats[ $cat_id ]['count'] : 0;
			$cat_tier = isset( $category_stats[ $cat_id ] ) ? $category_stats[ $cat_id ]['tier'] : '';

			if ( $count < 1 ) {
				continue;
			}

			$count_html = '<span class="torobpay-notif-cat-count">' . intval( $count ) . '</span>';

			$item_class = 'torobpay-notif-cat-item';
			if ( 'critical' === $cat_tier ) {
				$item_class .= ' torobpay-notif-cat-item--critical';
			} elseif ( 'notice' === $cat_tier ) {
				$item_class .= ' torobpay-notif-cat-item--notice';
			}

			$item_title = '<span class="dashicons dashicons-' . esc_attr( $cat['icon'] ) . '" aria-hidden="true"></span> '
				. '<span class="torobpay-notif-cat-label">' . esc_html( $cat['label'] ) . '</span>'
				. $count_html;

			$wp_admin_bar->add_node(
				array(
					'parent' => 'torobpay-notifications',
					'id'     => 'torobpay-notif-cat-' . $cat_id,
					'title'  => $item_title,
					'href'   => '#',
					'meta'   => array(
						'class' => $item_class,
					),
				)
			);
		}
	}

	$wp_admin_bar->add_node(
		array(
			'parent' => 'torobpay-notifications',
			'id'     => 'torobpay-notif-cat-all',
			'title'  => '<span class="dashicons dashicons-bell" aria-hidden="true"></span> '
				. '<span class="torobpay-notif-cat-label">' . esc_html__( 'All notifications', 'torobpay-for-woocommerce' ) . '</span>',
			'href'   => '#',
			'meta'   => array(
				'class' => 'torobpay-notif-cat-item torobpay-notif-cat-item--all',
			),
		)
	);
}

add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', 'torobpay_filter_cpt_order_channel_query', 10, 2 );

function torobpay_orders_screen_options() {
	global $torobpay_orders_screen;

	$screen     = get_current_screen();
	$screen->id = 'torobpay_orders'; // Set a unique screen ID for saving column preferences

	$option = 'per_page';
	$args   = array(
		'label'   => __( 'Orders', 'torobpay-for-woocommerce' ),
		'default' => 20,
		'option'  => 'torobpay_orders_per_page',
	);
	add_screen_option( $option, $args );

	require_once plugin_dir_path( TOROBPAY_PLUGIN_FILE ) . 'class-torobpay-orders-table.php';

	$torobpay_orders_screen = new TorobPay_Orders_Table();

	$torobpay_orders_screen->get_columns();
}

function torobpay_orders_page() {
	// Enqueue edit-sync script and modal so the button in the actions column works.
	torobpay_enqueue_admin_order_actions_assets();

	require_once plugin_dir_path( TOROBPAY_PLUGIN_FILE ) . 'class-torobpay-orders-table.php';

	if ( isset( $_GET['refunds_processed'] ) && 'true' === $_GET['refunds_processed'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin notice flags from redirect.
		$refunded_count = isset( $_GET['refunded'] ) ? absint( $_GET['refunded'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin notice flags from redirect.
		$failed_orders  = isset( $_GET['failed_orders'] ) ? sanitize_text_field( wp_unslash( $_GET['failed_orders'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin notice flags from redirect.

		if ( $refunded_count > 0 ) {
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html(
				sprintf(
					/* translators: %d: number of refunded orders */
					__( '✓ %d order(s) refunded successfully.', 'torobpay-for-woocommerce' ),
					(int) $refunded_count
				)
			);
			echo '</p></div>';
		}

		if ( ! empty( $failed_orders ) ) {
			$failed_order_ids = explode( ',', $failed_orders );
			echo '<div class="notice notice-error is-dismissible"><p>';
			echo '<span class="dashicons dashicons-warning"></span> ' . esc_html__( 'Error refunding orders: #', 'torobpay-for-woocommerce' ) . esc_html( implode( ', #', $failed_order_ids ) );
			echo '</p></div>';
		}

		if ( $refunded_count == 0 && empty( $failed_orders ) ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'No refundable orders were found.', 'torobpay-for-woocommerce' ) . '</p></div>';
		}
	}
	if ( isset( $_GET['verification_refreshed'] ) && 'true' === $_GET['verification_refreshed'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin notice flag from redirect.
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Payment status was successfully queried from TorobPay.', 'torobpay-for-woocommerce' ) . '</p></div>';
	}

	$orders_table = new TorobPay_Orders_Table();
	$orders_table->prepare_items();

	echo '<div class="wrap">';
	echo '<h1 class="wp-heading-inline">' . esc_html__( 'TorobPay orders', 'torobpay-for-woocommerce' ) . '</h1>';
	if ( function_exists( 'torobpay_merchant_has_instore_payments' ) && torobpay_merchant_has_instore_payments() ) {
		echo '<a href="#" class="page-title-action" id="torobpay-add-instore-order">' . esc_html__( 'Add in-store order', 'torobpay-for-woocommerce' ) . '</a>';
	}
	echo '<hr class="wp-header-end" />';

	echo '<form method="get">';
	echo '<input type="hidden" name="page" value="torobpay-orders" />';
	$orders_table->display_filter_box();
	echo '</form>';

	echo '<form method="post">';
	wp_nonce_field( 'bulk-' . $orders_table->_args['plural'] );
	echo '<input type="hidden" name="page" value="torobpay-orders" />';
	$orders_table->display();
	echo '</form>';

	echo '</div>';
}

add_filter( 'set-screen-option', 'torobpay_set_screen_option', 10, 3 );
function torobpay_set_screen_option( $status, $option, $value ) {
	if ( 'torobpay_orders_per_page' === $option ) {
		return $value;
	}
	return $status;
}

function torobpay_gateway_settings_page() {
	wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=WC_Gateway_TorobPay' ) );
	exit;
}
