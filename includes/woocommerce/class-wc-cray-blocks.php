<?php
/**
 * Registers the gateway with the WooCommerce Checkout block.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class WC_Cray_Blocks extends AbstractPaymentMethodType {

	protected $name = 'cray';

	/** @var WC_Gateway_Cray|null */
	private $gateway;

	public function initialize() {
		$this->settings = get_option( 'woocommerce_cray_settings', array() );
		$gateways       = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		$this->gateway  = isset( $gateways['cray'] ) ? $gateways['cray'] : null;
	}

	public function is_active() {
		return $this->gateway && $this->gateway->is_available();
	}

	public function get_payment_method_script_handles() {
		wp_register_script(
			'cray-payments-wc-blocks',
			CRAY_PAYMENTS_URL . 'assets/js/wc-blocks.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n' ),
			CRAY_PAYMENTS_VERSION,
			true
		);
		wp_enqueue_style( 'cray-payments', CRAY_PAYMENTS_URL . 'assets/css/cray-payments.css', array(), CRAY_PAYMENTS_VERSION );
		return array( 'cray-payments-wc-blocks' );
	}

	public function get_payment_method_data() {
		$currency = strtoupper( get_woocommerce_currency() );
		$labels   = Cray_Currencies::method_labels();
		$methods  = array();
		foreach ( Cray_Currencies::methods_for( $currency ) as $m ) {
			$methods[] = array(
				'value' => $m,
				'label' => Cray_Frontend::method_title( $m ),
			);
		}
		return array(
			'title'        => $this->gateway ? $this->gateway->title : __( 'Cray', 'cray-payments' ),
			'description'  => $this->gateway ? $this->gateway->description : '',
			'currency'     => $currency,
			'methods'      => $methods,
			'momo'         => array(
				'providers'    => Cray_Currencies::momo_providers(),
				'xofCountries' => Cray_Currencies::momo_xof_countries(),
			),
			'texts'        => Cray_Texts::js(),
			'style'        => Cray_Appearance::style( Cray_Appearance::resolve() ),
			'wallet'       => Cray_Settings::usdt_wallet() ? array(
				'address' => Cray_Settings::usdt_wallet()['address'],
				'network' => Cray_Settings::usdt_wallet()['network_label'],
			) : null,
			'supports'     => array( 'products' ),
		);
	}
}
