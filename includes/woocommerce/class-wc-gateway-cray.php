<?php
/**
 * WooCommerce gateway. A thin adapter: the payment itself is started and
 * confirmed by Cray_Payment_Service, and the order follows the transaction
 * through the cray_payments_transaction_* actions.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class WC_Gateway_Cray extends WC_Payment_Gateway {

	const ID = 'cray';

	public static function bootstrap() {
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register' ) );
		add_action( 'cray_payments_transaction_paid', array( __CLASS__, 'on_paid' ) );
		add_action( 'cray_payments_transaction_failed', array( __CLASS__, 'on_failed' ), 10, 2 );
		add_action( 'cray_payments_transaction_review', array( __CLASS__, 'on_review' ), 10, 2 );
		add_action( 'woocommerce_thankyou_' . self::ID, array( __CLASS__, 'thankyou' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( __CLASS__, 'register_block' ) );
	}

	public static function register( $gateways ) {
		$gateways[] = __CLASS__;
		return $gateways;
	}

	public static function register_block( $registry ) {
		require_once __DIR__ . '/class-wc-cray-blocks.php';
		$registry->register( new WC_Cray_Blocks() );
	}

	public function __construct() {
		$this->id                 = self::ID;
		$this->method_title       = __( 'Cray', 'cray-payments' );
		$this->method_description = __( 'Card, bank transfer, mobile money and USDT through Cray. API keys and payment methods are set under Cray Payments → Settings.', 'cray-payments' );
		$this->has_fields         = true;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable', 'cray-payments' ),
				'type'    => 'checkbox',
				'label'   => __( 'Accept payments with Cray', 'cray-payments' ),
				'default' => 'no',
			),
			'title'       => array(
				'title'   => __( 'Title', 'cray-payments' ),
				'type'    => 'text',
				'default' => __( 'Card, bank transfer, mobile money or USDT', 'cray-payments' ),
			),
			'description' => array(
				'title'   => __( 'Description', 'cray-payments' ),
				'type'    => 'textarea',
				'default' => __( 'Pay securely with Cray.', 'cray-payments' ),
			),
			'settings'    => array(
				'title'       => __( 'Cray settings', 'cray-payments' ),
				'type'        => 'title',
				/* translators: %s: settings page URL */
				'description' => sprintf( __( 'API keys, request signing, webhooks and the methods offered are configured on the <a href="%s">Cray Payments settings page</a>.', 'cray-payments' ), esc_url( admin_url( 'admin.php?page=cray-payments' ) ) ),
			),
		);
	}

	private static function store_currency() {
		return strtoupper( get_woocommerce_currency() );
	}

	public function is_available() {
		if ( ! parent::is_available() || ! Cray_Settings::is_configured() ) {
			return false;
		}
		return ! empty( Cray_Currencies::methods_for( self::store_currency() ) );
	}

	public function payment_fields() {
		if ( $this->description ) {
			echo wpautop( wp_kses_post( $this->description ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		$currency = self::store_currency();
		Cray_Frontend::enqueue();
		echo '<div class="cray-pay cray-pay--wc" style="' . esc_attr( Cray_Appearance::style( Cray_Appearance::resolve() ) ) . '">';
		Cray_Frontend::method_fields( $currency, Cray_Currencies::methods_for( $currency ), 'cray-wc' );
		echo '</div>';
	}

	/** Reads method fields from the classic form or the Store API (blocks put paymentMethodData in $_POST). */
	private static function posted( $key ) {
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	public function validate_fields() {
		$method = self::posted( 'cray_method' );
		if ( ! in_array( $method, Cray_Currencies::methods_for( self::store_currency() ), true ) ) {
			wc_add_notice( __( 'Please choose how you would like to pay.', 'cray-payments' ), 'error' );
			return false;
		}
		return true;
	}

	public function process_payment( $order_id ) {
		$order  = wc_get_order( $order_id );
		$method = self::posted( 'cray_method' );
		$phone  = self::posted( 'cray_phone' );
		if ( '' === $phone ) {
			$phone = $order->get_billing_phone();
		}

		try {
			$service = new Cray_Payment_Service();
			$txn     = $service->start(
				array(
					'method'        => $method,
					'amount'        => $order->get_total(),
					'currency'      => $order->get_currency(),
					'email'         => $order->get_billing_email(),
					'name'          => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
					'phone'         => $phone,
					'momo_provider' => self::posted( 'cray_momo_provider' ),
					'momo_country'  => self::posted( 'cray_momo_country' ),
					/* translators: %s: order number */
					'description'   => sprintf( __( 'Order %s', 'cray-payments' ), $order->get_order_number() ),
					'return_url'    => $this->get_return_url( $order ),
					'source'        => 'woocommerce',
					'order_id'      => $order->get_id(),
				)
			);
		} catch ( Cray_Payment_Exception $e ) {
			wc_add_notice( $e->getMessage(), 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( '_cray_reference', $txn['reference'] );
		$order->update_meta_data( '_cray_method', $txn['method'] );
		$labels = Cray_Currencies::method_labels();
		/* translators: 1: method, 2: Cray reference */
		$order->add_order_note( sprintf( __( 'Cray %1$s payment started. Reference: %2$s', 'cray-payments' ), $labels[ $txn['method'] ], $txn['reference'] ) );

		$ins = $txn['instructions'];
		if ( isset( $ins['type'] ) && 'redirect' === $ins['type'] && ! empty( $ins['redirect_url'] ) ) {
			$order->update_status( 'pending' );
			$order->save();
			return array(
				'result'   => 'success',
				'redirect' => $ins['redirect_url'],
			);
		}

		// Bank transfer, USDT and phone-prompt mobile money: show instructions on the order-received page.
		$order->update_status( 'on-hold', __( 'Awaiting Cray payment.', 'cray-payments' ) );
		$order->save();
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/** Order-received page: live status and payment instructions. */
	public static function thankyou( $order_id ) {
		$txn = Cray_Transactions::latest_for_order( (int) $order_id );
		if ( ! $txn ) {
			return;
		}
		if ( Cray_Transactions::STATUS_PENDING === $txn['status'] ) {
			$service = new Cray_Payment_Service();
			$txn     = $service->confirm( $txn );
		}
		$markup = Cray_Frontend::status_markup( $txn );
		echo str_replace( 'class="cray-pay-status"', 'class="cray-pay-status" data-context="woocommerce"', $markup ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
	}

	private static function order_for( $txn ) {
		if ( empty( $txn['order_id'] ) || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $txn['order_id'] );
		if ( ! $order || self::ID !== $order->get_payment_method() ) {
			return null;
		}
		// Only the order's current attempt may move it.
		if ( $order->get_meta( '_cray_reference' ) !== $txn['reference'] ) {
			return null;
		}
		return $order;
	}

	public static function on_paid( $txn ) {
		$order = self::order_for( $txn );
		if ( ! $order || $order->is_paid() ) {
			return;
		}
		/* translators: 1: amount, 2: Cray transaction reference */
		$order->add_order_note( sprintf( __( 'Cray payment confirmed: %1$s. Cray reference: %2$s', 'cray-payments' ), $txn['amount_received'] . ' ' . $txn['pay_currency'], $txn['provider_reference'] ? $txn['provider_reference'] : $txn['reference'] ) );
		$order->payment_complete( $txn['provider_reference'] ? $txn['provider_reference'] : $txn['reference'] );
	}

	public static function on_failed( $txn, $reason ) {
		$order = self::order_for( $txn );
		if ( ! $order || $order->is_paid() ) {
			return;
		}
		/* translators: %s: reason */
		$order->update_status( 'failed', sprintf( __( 'Cray payment not completed: %s', 'cray-payments' ), $reason ) );
	}

	public static function on_review( $txn, $problem ) {
		$order = self::order_for( $txn );
		if ( ! $order || $order->is_paid() ) {
			return;
		}
		/* translators: %s: what is wrong with the payment */
		$order->update_status( 'on-hold', sprintf( __( 'Cray payment needs review: %s Check the transaction in the Cray dashboard before fulfilling.', 'cray-payments' ), $problem ) );
	}
}
