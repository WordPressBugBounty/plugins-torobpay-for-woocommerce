<?php
/**
 * Admin styles, scripts, and display-toggle AJAX.
 *
 * @package TorobPay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueue admin styles for TorobPay (order notes, menu icon, order status field)
 */
add_action( 'admin_enqueue_scripts', 'torobpay_enqueue_admin_styles' );
function torobpay_enqueue_admin_styles( $hook ) {
	$version = defined( 'TOROBPAY_VERSION' ) ? TOROBPAY_VERSION : '1.0.0';

	$current_page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin page slug for asset enqueue.

	wp_enqueue_style(
		'torobpay-admin-order',
		plugins_url( 'assets/css/admin-order.css', TOROBPAY_PLUGIN_FILE ),
		array(),
		$version
	);

	$plugin_url  = plugin_dir_url( TOROBPAY_PLUGIN_FILE );
	$logo_url    = esc_url( $plugin_url . 'assets/images/logo_favicon.svg' );
	$dynamic_css = sprintf(
		'.note_content:has(.torobpay-success) { background-image: url("%1$s") !important; }
         .note_content:has(.torobpay-notice) { background-image: url("%1$s") !important; }',
		$logo_url
	);
	wp_add_inline_style( 'torobpay-admin-order', wp_strip_all_tags( $dynamic_css ) );

	$torobpay_pages = array(
		'toplevel_page_torobpay-orders',
		'torobpay_page_torobpay-orders',
		'torobpay-orders_page_torobpay-campaign',
		'torobpay-orders_page_torobpay-support',
		'torobpay-orders_page_torobpay-widget',
		'torobpay-orders_page_torobpay-settings',
	);

	if ( in_array( $hook, $torobpay_pages, true ) || strpos( $hook, 'torobpay' ) !== false ) {
		wp_enqueue_style(
			'torobpay-admin-shared',
			plugins_url( 'assets/css/admin-shared.css', TOROBPAY_PLUGIN_FILE ),
			array(),
			$version
		);
		torobpay_enqueue_admin_toast_assets();
	}

	// Submenu under torobpay-orders → hook is torobpay-orders_page_torobpay-campaign, not torobpay_page_*.
	if ( 'torobpay-campaign' === $current_page || false !== strpos( (string) $hook, 'torobpay-campaign' ) ) {
		wp_enqueue_style(
			'torobpay-admin-campaign',
			plugins_url( 'assets/css/admin-campaign.css', TOROBPAY_PLUGIN_FILE ),
			array( 'dashicons', 'torobpay-admin-shared' ),
			$version
		);
	}

	if ( $hook === 'woocommerce_page_wc-settings' ) {
		wp_enqueue_style(
			'torobpay-admin-shared',
			plugins_url( 'assets/css/admin-shared.css', TOROBPAY_PLUGIN_FILE ),
			array(),
			$version
		);
	}

	$wc_section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only WC settings section for asset enqueue.
	if ( $hook === 'woocommerce_page_wc-settings'
		&& in_array( strtolower( $wc_section ), array( 'wc_gateway_torobpay' ), true ) ) {
		wp_enqueue_style(
			'torobpay-admin-gateway',
			plugins_url( 'assets/css/admin-gateway.css', TOROBPAY_PLUGIN_FILE ),
			array(),
			$version
		);
		wp_enqueue_script(
			'torobpay-admin-gateway',
			plugins_url( 'assets/js/admin-gateway.js', TOROBPAY_PLUGIN_FILE ),
			array( 'jquery', 'torobpay-admin-toast', 'wp-i18n' ),
			$version,
			true
		);
		wp_set_script_translations( 'torobpay-admin-gateway', 'torobpay-for-woocommerce', dirname( TOROBPAY_PLUGIN_FILE ) . '/languages' );
		torobpay_enqueue_admin_toast_assets();
	}

	if ( $hook === 'index.php' ) {
		wp_enqueue_style(
			'torobpay-dashboard-widget',
			plugins_url( 'assets/css/admin-dashboard-widget.css', TOROBPAY_PLUGIN_FILE ),
			array(),
			$version
		);
	}

	$orders_hooks = array( 'toplevel_page_torobpay-orders', 'torobpay_page_torobpay-orders' );
	if ( in_array( $hook, $orders_hooks, true ) ) {
		wp_enqueue_style(
			'torobpay-jalalidatepicker',
			plugins_url( 'assets/vendor/jalalidatepicker/jalalidatepicker.css', TOROBPAY_PLUGIN_FILE ),
			array(),
			$version
		);
		wp_enqueue_script(
			'torobpay-jalalidatepicker',
			plugins_url( 'assets/vendor/jalalidatepicker/jalalidatepicker.js', TOROBPAY_PLUGIN_FILE ),
			array(),
			$version,
			true
		);
		wp_enqueue_style(
			'torobpay-admin-orders-table',
			plugins_url( 'assets/css/admin-orders-table.css', TOROBPAY_PLUGIN_FILE ),
			array( 'torobpay-jalalidatepicker', 'torobpay-admin-shared' ),
			$version
		);
		torobpay_enqueue_admin_toast_assets();
		wp_enqueue_script(
			'torobpay-admin-orders-table',
			plugins_url( 'assets/js/admin-orders-table.js', TOROBPAY_PLUGIN_FILE ),
			array( 'jquery', 'torobpay-jalalidatepicker', 'torobpay-admin-toast', 'wp-i18n' ),
			$version,
			true
		);
		wp_set_script_translations( 'torobpay-admin-orders-table', 'torobpay-for-woocommerce', dirname( TOROBPAY_PLUGIN_FILE ) . '/languages' );
		wp_localize_script(
			'torobpay-admin-orders-table',
			'torobpayAdmin',
			torobpay_get_admin_order_actions_localize_data()
		);
		if ( function_exists( 'torobpay_enqueue_admin_instore_assets' ) ) {
			torobpay_enqueue_admin_instore_assets();
		}
	}

	wp_enqueue_style(
		'torobpay-admin-notification-center',
		plugins_url( 'assets/css/admin-notification-center.css', TOROBPAY_PLUGIN_FILE ),
		array( 'torobpay-admin-order' ),
		$version
	);
	$notif_icon_url = esc_url( plugins_url( 'assets/images/icon.png', TOROBPAY_PLUGIN_FILE ) );
	wp_add_inline_style(
		'torobpay-admin-notification-center',
		wp_strip_all_tags(
			'#wpadminbar #wp-admin-bar-torobpay-notifications > .ab-item .ab-icon:before,'
			. '#wpadminbar #wp-admin-bar-torobpay-notifications > .ab-item .torobpay-notif-logo-wrap:before{'
			. 'content:""!important;'
			. 'display:block!important;'
			. 'width:20px!important;'
			. 'height:20px!important;'
			. 'margin:0!important;'
			. 'padding:0!important;'
			. 'background-color:transparent!important;'
			. 'background-image:url("' . $notif_icon_url . '")!important;'
			. 'background-repeat:no-repeat!important;'
			. 'background-position:center!important;'
			. 'background-size:contain!important;'
			. '}'
		)
	);
	wp_enqueue_script(
		'torobpay-admin-notification-center',
		plugins_url( 'assets/js/admin-notification-center.js', TOROBPAY_PLUGIN_FILE ),
		array( 'jquery', 'wp-i18n' ),
		$version,
		true
	);
	if ( function_exists( 'wp_set_script_translations' ) ) {
		wp_set_script_translations( 'torobpay-admin-notification-center', 'torobpay-for-woocommerce', dirname( TOROBPAY_PLUGIN_FILE ) . '/languages' );
	}
	wp_localize_script(
		'torobpay-admin-notification-center',
		'torobpayNotifCenter',
		array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'torobpay-dismiss-notification' ),
		)
	);

	if ( $current_page === 'torobpay-widget' ) {
		wp_enqueue_style(
			'torobpay-widget-style',
			plugins_url( 'assets/css/widget.css', TOROBPAY_PLUGIN_FILE ),
			array(),
			$version
		);
		wp_enqueue_style(
			'torobpay-jalalidatepicker',
			plugins_url( 'assets/vendor/jalalidatepicker/jalalidatepicker.css', TOROBPAY_PLUGIN_FILE ),
			array(),
			$version
		);
		wp_enqueue_script(
			'torobpay-jalalidatepicker',
			plugins_url( 'assets/vendor/jalalidatepicker/jalalidatepicker.js', TOROBPAY_PLUGIN_FILE ),
			array(),
			$version,
			true
		);
		wp_enqueue_style(
			'torobpay-widget-settings',
			plugins_url( 'assets/css/widget-settings.css', TOROBPAY_PLUGIN_FILE ),
			array( 'torobpay-widget-style', 'torobpay-jalalidatepicker' ),
			$version
		);
		wp_enqueue_media();
		wp_enqueue_script(
			'torobpay-widget-settings',
			plugins_url( 'assets/js/widget-settings.js', TOROBPAY_PLUGIN_FILE ),
			array( 'torobpay-admin-toast', 'wp-i18n', 'torobpay-jalalidatepicker' ),
			$version,
			true
		);
		wp_set_script_translations( 'torobpay-widget-settings', 'torobpay-for-woocommerce', dirname( TOROBPAY_PLUGIN_FILE ) . '/languages' );
		wp_localize_script(
			'torobpay-widget-settings',
			'torobpayDisplayToggles',
			array(
				'ajaxurl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'torobpay_display_toggles' ),
			)
		);
		$layout_presets_js = array();
		if ( function_exists( 'torobpay_widget_layout_presets' ) ) {
			foreach ( torobpay_widget_layout_presets() as $slug => $preset ) {
				$accents = function_exists( 'torobpay_get_widget_layout_accent_colors' )
					? torobpay_get_widget_layout_accent_colors( $slug )
					: array(
						'accent'      => '#9CE76A',
						'accent_dark' => '#003D01',
					);
				$layout_presets_js[ $slug ] = array(
					'defaults' => isset( $preset['defaults'] ) ? $preset['defaults'] : array(),
					'swatch'   => array(
						'accent'      => $accents['accent'],
						'accent_dark' => $accents['accent_dark'],
					),
				);
			}
		}
		wp_localize_script(
			'torobpay-widget-settings',
			'torobpayWidgetLayouts',
			array(
				'presets' => $layout_presets_js,
			)
		);
		wp_localize_script(
			'torobpay-widget-settings',
			'torobpayGreenColor',
			torobpay_green_color_limits()
		);

		$loader_js = '( function () {
				var wrap = document.querySelector( \'.torobpay-visual-settings-wrap\' );
				if ( wrap ) {
					wrap.dataset.loaderStartedAt = String( Date.now() );
				}
			} )();';
		wp_add_inline_script( 'torobpay-widget-settings', $loader_js, 'before' );

		$hook_toggle_js = "( function () {
					var hookSelect = document.getElementById('widget_display_hook');
					if ( ! hookSelect ) {
						return;
					}
					hookSelect.addEventListener('change', function() {
						var customRow = document.getElementById('custom_hook_row');
						if ( customRow ) {
							customRow.style.display = this.value === 'custom' ? '' : 'none';
						}
					});
				} )();";
		wp_add_inline_script( 'torobpay-widget-settings', $hook_toggle_js );

		$topbar_bg_js = <<<'JS'
( function () {
	var bgSelect = document.getElementById( 'topbar_bg_animation' );
	if ( ! bgSelect ) {
		return;
	}
	var rows = document.querySelectorAll( '.torobpay-topbar-bg-control' );
	var canvasModes = { perlin: true, rain: true, float: true };

	function syncTopbarBgControls() {
		var anim = bgSelect.value;
		var showBg = anim !== 'none';
		var showCanvas = !! canvasModes[ anim ];
		for ( var i = 0; i < rows.length; i++ ) {
			if ( rows[ i ].classList.contains( 'torobpay-topbar-bg-canvas-control' ) ) {
				rows[ i ].style.display = showCanvas ? '' : 'none';
			} else {
				rows[ i ].style.display = showBg ? '' : 'none';
			}
		}
	}

	bgSelect.addEventListener( 'change', syncTopbarBgControls );
	syncTopbarBgControls();
} )();
JS;
		wp_add_inline_script( 'torobpay-widget-settings', $topbar_bg_js );

		$topbar_position_js = <<<'JS'
( function () {
	var positionSelect = document.getElementById( 'topbar_position' );
	var offsetRow = document.getElementById( 'topbar_sticky_offset_row' );
	var selectorRow = document.getElementById( 'topbar_sticky_header_selector_row' );
	var zIndexRow = document.getElementById( 'topbar_z_index_row' );
	if ( positionSelect && offsetRow && selectorRow ) {
		positionSelect.addEventListener( 'change', function () {
			var rowDisplay = this.value === 'normal' ? 'none' : '';
			offsetRow.style.display = rowDisplay;
			selectorRow.style.display = rowDisplay;
			if ( zIndexRow ) {
				zIndexRow.style.display = rowDisplay;
			}
		} );
	}
} )();
JS;
		wp_add_inline_script( 'torobpay-widget-settings', $topbar_position_js );

		$topbar_placement_js = <<<'JS'
( function () {
	var placementRadios = document.querySelectorAll( 'input[name="topbar_placement"]' );
	var behaviorBlock   = document.getElementById( 'topbar-automatic-behavior' );
	if ( ! placementRadios.length || ! behaviorBlock ) {
		return;
	}

	function syncTopbarPlacementUi() {
		var mode = 'automatic';
		for ( var i = 0; i < placementRadios.length; i++ ) {
			if ( placementRadios[ i ].checked ) {
				mode = placementRadios[ i ].value;
				break;
			}
		}
		behaviorBlock.style.display = mode === 'manual' ? 'none' : '';
	}

	for ( var j = 0; j < placementRadios.length; j++ ) {
		placementRadios[ j ].addEventListener( 'change', syncTopbarPlacementUi );
	}
	syncTopbarPlacementUi();
} )();
JS;
		wp_add_inline_script( 'torobpay-widget-settings', $topbar_placement_js );
	}
}

/**
 * Enqueue shared toast helper used by order-action scripts.
 */
function torobpay_enqueue_admin_toast_assets() {
	wp_enqueue_script(
		'torobpay-admin-toast',
		plugins_url( 'assets/js/admin-toast.js', TOROBPAY_PLUGIN_FILE ),
		array( 'jquery', 'wp-i18n' ),
		defined( 'TOROBPAY_VERSION' ) ? TOROBPAY_VERSION : '1.0.0',
		true
	);
	if ( function_exists( 'wp_set_script_translations' ) ) {
		wp_set_script_translations( 'torobpay-admin-toast', 'torobpay-for-woocommerce', dirname( TOROBPAY_PLUGIN_FILE ) . '/languages' );
	}
}

/**
 * BCP 47 locale for admin UI number formatting.
 */
function torobpay_admin_ui_locale() {
	$locale = function_exists( 'determine_locale' ) ? determine_locale() : ( function_exists( 'get_locale' ) ? get_locale() : 'en_US' );
	return str_replace( '_', '-', (string) $locale );
}

/**
 * Shared admin UI helpers (number format, modal a11y, product combobox).
 */
function torobpay_enqueue_admin_ui_assets() {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;

	wp_enqueue_script(
		'torobpay-admin-ui',
		plugins_url( 'assets/js/admin-ui.js', TOROBPAY_PLUGIN_FILE ),
		array( 'jquery', 'wp-i18n' ),
		defined( 'TOROBPAY_VERSION' ) ? TOROBPAY_VERSION : '1.0.0',
		true
	);
	if ( function_exists( 'wp_set_script_translations' ) ) {
		wp_set_script_translations( 'torobpay-admin-ui', 'torobpay-for-woocommerce', dirname( TOROBPAY_PLUGIN_FILE ) . '/languages' );
	}
	wp_localize_script(
		'torobpay-admin-ui',
		'torobpayAdminUi',
		array(
			'locale' => torobpay_admin_ui_locale(),
		)
	);
}

/**
 * Enqueue JS for TorobPay order-page actions (refund, edit-sync, action modal).
 */
function torobpay_enqueue_admin_order_actions_assets() {
	torobpay_enqueue_admin_toast_assets();
	torobpay_enqueue_admin_ui_assets();
	wp_enqueue_script(
		'torobpay-admin-order-actions',
		plugins_url( 'assets/js/admin-order-actions.js', TOROBPAY_PLUGIN_FILE ),
		array( 'jquery', 'wp-i18n', 'torobpay-admin-toast', 'torobpay-admin-ui' ),
		defined( 'TOROBPAY_VERSION' ) ? TOROBPAY_VERSION : '1.0.0',
		true
	);
	if ( function_exists( 'wp_set_script_translations' ) ) {
		wp_set_script_translations( 'torobpay-admin-order-actions', 'torobpay-for-woocommerce', dirname( TOROBPAY_PLUGIN_FILE ) . '/languages' );
	}
	wp_localize_script(
		'torobpay-admin-order-actions',
		'torobpayAdmin',
		torobpay_get_admin_order_actions_localize_data()
	);
	if ( function_exists( 'torobpay_enqueue_admin_instore_assets' ) ) {
		torobpay_enqueue_admin_instore_assets();
	}
}

/**
 * Enqueue in-store order modal + QR library on TorobPay order screens.
 */
function torobpay_enqueue_admin_instore_assets() {
	if ( ! function_exists( 'torobpay_merchant_has_instore_payments' ) || ! torobpay_merchant_has_instore_payments() ) {
		return;
	}

	$version = defined( 'TOROBPAY_VERSION' ) ? TOROBPAY_VERSION : '1.0.0';

	torobpay_enqueue_admin_ui_assets();
	wp_enqueue_script(
		'torobpay-qrcode',
		plugins_url( 'assets/vendor/qrcodejs/qrcode.js', TOROBPAY_PLUGIN_FILE ),
		array(),
		'1.0.0',
		true
	);
	wp_enqueue_script(
		'torobpay-admin-instore',
		plugins_url( 'assets/js/admin-instore.js', TOROBPAY_PLUGIN_FILE ),
		array( 'jquery', 'wp-i18n', 'torobpay-admin-toast', 'torobpay-qrcode', 'torobpay-admin-ui' ),
		$version,
		true
	);
	if ( function_exists( 'wp_set_script_translations' ) ) {
		wp_set_script_translations( 'torobpay-admin-instore', 'torobpay-for-woocommerce', dirname( TOROBPAY_PLUGIN_FILE ) . '/languages' );
	}

	$tax_enabled = function_exists( 'wc_tax_enabled' ) && wc_tax_enabled();
	wp_localize_script(
		'torobpay-admin-instore',
		'torobpayInstore',
		array(
			'nonce'      => wp_create_nonce( 'torobpay-instore-order' ),
			'iconUrl'    => plugins_url( 'assets/images/icon.png', TOROBPAY_PLUGIN_FILE ),
			'taxEnabled' => $tax_enabled,
		)
	);
}

add_action( 'wp_ajax_torobpay_save_display_toggles', 'torobpay_ajax_save_display_toggles' );
function torobpay_ajax_save_display_toggles() {
	check_ajax_referer( 'torobpay_display_toggles', 'nonce' );

	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( array( 'message' => __( 'Unauthorized', 'torobpay-for-woocommerce' ) ), 403 );
		return;
	}

	update_option( 'torobpay_widget_enabled', ( isset( $_POST['widget_enabled'] ) && '1' === $_POST['widget_enabled'] ) ? 'yes' : 'no' );
	if ( isset( $_POST['live_price_preview'] ) ) {
		$live_price_preview = '1' === $_POST['live_price_preview'] ? 'yes' : 'no';
		update_option( 'torobpay_live_price_preview', $live_price_preview );
	}
	update_option( 'torobpay_badge_enabled', ( isset( $_POST['badge_enabled'] ) && '1' === $_POST['badge_enabled'] ) ? 'yes' : 'no' );
	update_option( 'torobpay_marquee_enabled', ( isset( $_POST['marquee_enabled'] ) && '1' === $_POST['marquee_enabled'] ) ? 'yes' : 'no' );
	update_option( 'torobpay_topbar_enabled', ( isset( $_POST['topbar_enabled'] ) && '1' === $_POST['topbar_enabled'] ) ? 'yes' : 'no' );
	$slider_enabled = ( isset( $_POST['slider_enabled'] ) && '1' === $_POST['slider_enabled'] ) ? 'yes' : 'no';
	update_option( 'torobpay_slider_enabled', $slider_enabled );
	if ( 'yes' === $slider_enabled ) {
		torobpay_slider_reset_visibility_if_none_visible();
	}

	wp_send_json_success( array( 'message' => __( 'Saved', 'torobpay-for-woocommerce' ) ) );
}
