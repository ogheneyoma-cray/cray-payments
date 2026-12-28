<?php
/**
 * Plugin Name:       Cray Payments
 * Description:       Accept payments through the Cray Finance API: cards (hosted checkout), NGN bank transfer to one-time virtual accounts, mobile money and USDT to a permanent wallet address, in every currency Cray supports. Uses Cray API v1. Works as a standalone payment form and as a WooCommerce gateway.
 * Version:           1.6.5
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Cray
 * License:           GPL-2.0-or-later
 * Text Domain:       cray-payments
 * WC requires at least: 8.0
 * WC tested up to:   9.5
 */

defined( 'ABSPATH' ) || exit;

define( 'CRAY_PAYMENTS_VERSION', '1.6.5' );
define( 'CRAY_PAYMENTS_FILE', __FILE__ );
define( 'CRAY_PAYMENTS_DIR', plugin_dir_path( __FILE__ ) );
define( 'CRAY_PAYMENTS_URL', plugin_dir_url( __FILE__ ) );
define( 'CRAY_PAYMENTS_DB_VERSION', '2' );

require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-logs.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-logger.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-crypto.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-settings.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-signer.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-client.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-currencies.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-transactions.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-payment-service.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-webhook.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-rest.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-appearance.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-texts.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-form-config.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-frontend.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-cron.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-dashboard.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-settings-actions.php';
require_once CRAY_PAYMENTS_DIR . 'includes/admin/class-cray-admin.php';
require_once CRAY_PAYMENTS_DIR . 'includes/class-cray-updater.php';

register_activation_hook( __FILE__, array( 'Cray_Payments_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Cray_Payments_Plugin', 'deactivate' ) );

/**
 * Wires the plugin together.
 */
final class Cray_Payments_Plugin {

	public static function activate() {
		Cray_Logs::install();
		Cray_Transactions::install();
		Cray_Cron::schedule();
	}

	public static function deactivate() {
		Cray_Cron::unschedule();
	}

	public static function boot() {
		if ( get_option( 'cray_payments_db_version' ) !== CRAY_PAYMENTS_DB_VERSION ) {
			Cray_Logs::install();
			Cray_Transactions::install();
		}

		Cray_Webhook::init();
		Cray_Rest::init();
		Cray_Frontend::init();
		Cray_Cron::init();
		Cray_Dashboard::init();
		Cray_Updater::init();

		// The Appearance page's preview is a front-end URL (admins only, nonce-checked).
		add_action( 'template_redirect', array( 'Cray_Admin', 'render_preview' ) );
		if ( is_admin() ) {
			Cray_Admin::init();
		}

		// WooCommerce adapter: loaded only when WooCommerce is active.
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_load_woocommerce' ), 20 );

		add_action(
			'before_woocommerce_init',
			function () {
				if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CRAY_PAYMENTS_FILE, true );
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CRAY_PAYMENTS_FILE, true );
				}
			}
		);
	}

	public static function maybe_load_woocommerce() {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}
		require_once CRAY_PAYMENTS_DIR . 'includes/woocommerce/class-wc-gateway-cray.php';
		WC_Gateway_Cray::bootstrap();
	}
}

Cray_Payments_Plugin::boot();
