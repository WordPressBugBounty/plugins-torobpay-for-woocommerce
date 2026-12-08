<?php
/**
 * Admin notices for missing WooCommerce, auth errors, HTTP blocks, and gateway conflicts.
 *
 * @package TorobPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_init', 'torobpay_check_if_woocommerce_installed' );
function torobpay_check_if_woocommerce_installed() {
	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( is_admin() && current_user_can( 'activate_plugins' ) && ! is_plugin_active( 'woocommerce/woocommerce.php' ) && ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'torobpay_woo_active_notice' );

		deactivate_plugins( TOROBPAY_PLUGIN );
		if ( isset( $_GET['activate'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Clearing WP activate notice flag after forced deactivation.
			unset( $_GET['activate'] );
		}
	}
}

add_action( 'admin_notices', 'torobpay_show_auth_error_notice' );
function torobpay_show_auth_error_notice() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	// Guideline 11: keep operational notices on TorobPay / WooCommerce screens.
	// Clears itself when auth succeeds (see class-torobpay-api.php).
	if ( ! torobpay_should_render_scoped_admin_notice() ) {
		return;
	}

	$auth_error = get_option( 'torobpay_auth_error' );

	if ( empty( $auth_error ) || ! is_array( $auth_error ) ) {
		return;
	}

	$is_missing_credentials = isset( $auth_error['type'] ) && 'missing_credentials' === $auth_error['type'];

	// Auth failures only apply when the gateway is fully configured; missing-credential
	// notices must still show when one or more fields are empty.
	if ( ! $is_missing_credentials && ( ! function_exists( 'torobpay_is_configured' ) || ! torobpay_is_configured() ) ) {
		return;
	}

	$message = isset( $auth_error['friendly_message'] ) ? $auth_error['friendly_message'] : '';

	if ( empty( $message ) ) {
		$message = __( 'Error connecting to TorobPay. Please check the settings.', 'torobpay-for-woocommerce' );
		if ( ! empty( $auth_error['message'] ) ) {
			$message .= ' (' . $auth_error['message'] . ')';
		}
	}

	$settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=wc_gateway_torobpay' );
	$dismiss_url  = wp_nonce_url( admin_url( 'admin-post.php?action=torobpay_dismiss_auth_error' ), 'torobpay_dismiss_auth_error' );
	$show_fetch   = function_exists( 'torobpay_should_show_manual_fetch' ) && torobpay_should_show_manual_fetch();
	$notice_class = $is_missing_credentials ? 'notice-warning' : 'notice-error';

	if ( $show_fetch && function_exists( 'torobpay_enqueue_provision_fetch_assets' ) ) {
		torobpay_enqueue_provision_fetch_assets();
	}

	echo '<div class="notice ' . esc_attr( $notice_class ) . ' is-dismissible torobpay-auth-notice">';
	echo '<p><strong>' . esc_html__( 'TorobPay:', 'torobpay-for-woocommerce' ) . '</strong> ' . esc_html( $message ) . '</p>';
	echo '<p>';
	echo '<a href="' . esc_url( $settings_url ) . '" class="button button-primary torobpay-button-primary">' . esc_html__( 'Review settings', 'torobpay-for-woocommerce' ) . '</a> ';

	if ( $show_fetch && function_exists( 'torobpay_get_manual_fetch_button_html' ) ) {
		echo wp_kses(
			torobpay_get_manual_fetch_button_html( 'button-primary torobpay-button-primary', __( 'Fetch account details from TorobPay', 'torobpay-for-woocommerce' ) ),
			torobpay_kses_allowed_html()
		) . ' ';
	}

	echo '<a href="' . esc_url( $dismiss_url ) . '" class="button">' . esc_html__( 'Dismiss this message', 'torobpay-for-woocommerce' ) . '</a>';
	echo '</p>';
	echo '</div>';
}

add_action( 'admin_post_torobpay_dismiss_auth_error', 'torobpay_handle_dismiss_auth_error' );
function torobpay_handle_dismiss_auth_error() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'Unauthorized', 'torobpay-for-woocommerce' ) );
	}

	check_admin_referer( 'torobpay_dismiss_auth_error' );

	delete_option( 'torobpay_auth_error' );

	$redirect = wp_get_referer();
	if ( ! $redirect ) {
		$redirect = admin_url();
	}

	wp_safe_redirect( $redirect );
	exit;
}

/**
 * Show an admin notice when WP_HTTP_BLOCK_EXTERNAL blocks TorobPay.
 *
 * wp-config.php stays the durable fix. The gateway checkbox is the quick fix.
 * A previous dismiss of this notice stays dismissed.
 */
add_action( 'admin_notices', 'torobpay_show_http_block_notice' );
function torobpay_show_http_block_notice() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	if ( ! torobpay_should_render_scoped_admin_notice() ) {
		return;
	}

	if ( torobpay_is_http_unblock_opted_in() ) {
		return;
	}

	$dismissed = get_option( 'torobpay_http_block_notice_dismissed', false );
	if ( $dismissed ) {
		return;
	}

	$host = torobpay_http_allow_request_host();
	if ( ! torobpay_http_constant_blocks_host( $host ) ) {
		return;
	}

	$dismiss_url  = wp_nonce_url(
		admin_url( 'admin-post.php?action=torobpay_dismiss_http_block_notice' ),
		'torobpay_dismiss_http_block_notice'
	);
	$settings_url = torobpay_http_unblock_settings_url();
	$snippet      = torobpay_http_block_hosts_snippet( $host );
	$define_line  = "define('WP_ACCESSIBLE_HOSTS', '" . $snippet . "');";
	$append_hint  = ( 'cpg.torobpay.com,*.torobpay.com' === $snippet )
		? __( 'If <code>WP_ACCESSIBLE_HOSTS</code> is already defined, append the TorobPay domains to it.', 'torobpay-for-woocommerce' )
		: __( 'If <code>WP_ACCESSIBLE_HOSTS</code> is already defined, append this host to it.', 'torobpay-for-woocommerce' );
	?>
	<div class="torobpay-promo-notice torobpay-promo-notice--error">
		<span class="dashicons dashicons-warning torobpay-promo-notice-icon"></span>
		<div class="torobpay-promo-notice-body">
			<strong><?php echo esc_html__( 'TorobPay — required setting', 'torobpay-for-woocommerce' ); ?></strong>
			<p><?php echo wp_kses_post( __( 'The <code>WP_HTTP_BLOCK_EXTERNAL</code> setting is enabled on your WordPress site and blocks API requests to TorobPay.', 'torobpay-for-woocommerce' ) ); ?></p>
			<p><?php echo wp_kses_post( __( 'To fix this, add the following code to your <code>wp-config.php</code> file:', 'torobpay-for-woocommerce' ) ); ?></p>
			<pre class="torobpay-promo-code-block"><?php echo esc_html( $define_line ); ?></pre>
			<p class="description">
				<span class="dashicons dashicons-lightbulb"></span>
				<?php echo wp_kses_post( $append_hint ); ?>
			</p>
			<p class="description">
				<span class="dashicons dashicons-lightbulb"></span>
				<?php echo esc_html__( 'Quick fix (beta): under Advanced settings, enable “Allow TorobPay API calls when WordPress or another plugin blocks them” and save.', 'torobpay-for-woocommerce' ); ?>
				<a href="<?php echo esc_url( $settings_url ); ?>"><?php echo esc_html__( 'Open Advanced settings', 'torobpay-for-woocommerce' ); ?></a>
			</p>
		</div>
		<a href="<?php echo esc_url( $dismiss_url ); ?>" class="torobpay-notice-dismiss" title="<?php echo esc_attr__( 'Dismiss', 'torobpay-for-woocommerce' ); ?>">
			<span class="dashicons dashicons-no"></span>
		</a>
	</div>
	<?php
}

add_action( 'admin_post_torobpay_dismiss_http_block_notice', 'torobpay_handle_dismiss_http_block_notice' );
function torobpay_handle_dismiss_http_block_notice() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'Unauthorized', 'torobpay-for-woocommerce' ) );
	}

	check_admin_referer( 'torobpay_dismiss_http_block_notice' );

	update_option( 'torobpay_http_block_notice_dismissed', true );

	$redirect = wp_get_referer();
	if ( ! $redirect ) {
		$redirect = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=wc_gateway_torobpay' );
	}

	wp_safe_redirect( $redirect );
	exit;
}

add_action( 'admin_init', 'torobpay_check_gateway_conflicts' );
function torobpay_check_gateway_conflicts() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	$torobpay_settings = get_option( 'woocommerce_WC_Gateway_TorobPay_settings', array() );
	$torobpay_enabled  = isset( $torobpay_settings['enabled'] ) && $torobpay_settings['enabled'] === 'yes';
	$torobpay_default  = isset( $torobpay_settings['default_gateway'] ) && $torobpay_settings['default_gateway'] === 'yes';

	$has_conflict = false;

	if ( class_exists( 'WC_Gateway_SnappPay' ) ) {
		$snapppay_settings = get_option( 'woocommerce_WC_Gateway_SnappPay_settings', array() );
		$snapppay_enabled  = isset( $snapppay_settings['enabled'] ) && $snapppay_settings['enabled'] === 'yes';
		$snapppay_default  = isset( $snapppay_settings['default_gateway'] ) && $snapppay_settings['default_gateway'] === 'yes';

		if ( $torobpay_enabled && $torobpay_default && $snapppay_enabled && $snapppay_default ) {
			$has_conflict = true;
		}
	}

	if ( $has_conflict ) {
		update_option( 'torobpay_snapppay_default_conflict', true );
	} else {
		delete_option( 'torobpay_snapppay_default_conflict' );
	}
}

add_action( 'admin_notices', 'torobpay_show_default_gateway_conflict_notice' );
function torobpay_show_default_gateway_conflict_notice() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	// Guideline 11: TorobPay, WooCommerce, and Plugins screens only.
	// Clears when torobpay_check_gateway_conflicts() deletes the option.
	if ( ! torobpay_should_render_scoped_admin_notice( true ) ) {
		return;
	}

	if ( ! get_option( 'torobpay_snapppay_default_conflict' ) ) {
		return;
	}

	?>
	<div class="torobpay-promo-notice torobpay-promo-notice--warning">
		<span class="dashicons dashicons-warning torobpay-promo-notice-icon"></span>
		<div class="torobpay-promo-notice-body">
			<strong><?php echo esc_html__( 'Payment gateway settings conflict', 'torobpay-for-woocommerce' ); ?></strong>
			<p><?php echo esc_html__( 'To avoid conflicts between payment plugins, enable only the TorobPay default-gateway option. Select only one gateway as default:', 'torobpay-for-woocommerce' ); ?></p>
			<div class="torobpay-promo-notice-actions">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=wc_gateway_torobpay' ) ); ?>" class="torobpay-promo-cta torobpay-promo-cta--ghost">
					<span class="dashicons dashicons-admin-settings"></span>
					<?php echo esc_html__( 'TorobPay settings', 'torobpay-for-woocommerce' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=wc_gateway_snapppay' ) ); ?>" class="torobpay-promo-cta torobpay-promo-cta--ghost">
					<span class="dashicons dashicons-admin-settings"></span>
					<?php echo esc_html__( 'SnappPay settings', 'torobpay-for-woocommerce' ); ?>
				</a>
			</div>
		</div>
	</div>
	<?php
}
