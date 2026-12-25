<?php
/**
 * Public REST routes used by the payment form and status screen.
 *
 *   POST /wp-json/cray-payments/v1/payments          start a payment from a [cray_payment_form]
 *   GET  /wp-json/cray-payments/v1/payments/{token}  status of an attempt (checks Cray, throttled)
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Rest {

	/** Minimum seconds between Cray status checks triggered by a browser. */
	const POLL_CHECK_INTERVAL = 8;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		register_rest_route(
			'cray-payments/v1',
			'/payments',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'create_payment' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			'cray-payments/v1',
			'/payments/(?P<token>[a-f0-9]{40})',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_payment' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/** Sign a form's fixed settings so the browser cannot change them. */
	public static function sign_config( array $config ) {
		$json = wp_json_encode( $config );
		return array(
			'config' => $json,
			'sig'    => hash_hmac( 'sha256', $json, wp_salt( 'auth' ) . 'cray-payments-form' ),
		);
	}

	private static function read_config( $json, $sig ) {
		$expected = hash_hmac( 'sha256', (string) $json, wp_salt( 'auth' ) . 'cray-payments-form' );
		if ( ! is_string( $sig ) || ! hash_equals( $expected, $sig ) ) {
			return null;
		}
		$config = json_decode( (string) $json, true );
		return is_array( $config ) ? $config : null;
	}

	/** Simple per-IP limit on starting payments. */
	private static function rate_limited() {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = 'cray_payments_rl_' . md5( $ip );
		$hit = (int) get_transient( $key );
		if ( $hit >= 15 ) {
			return true;
		}
		set_transient( $key, $hit + 1, 10 * MINUTE_IN_SECONDS );
		return false;
	}

	public static function create_payment( WP_REST_Request $request ) {
		if ( self::rate_limited() ) {
			return new WP_REST_Response( array( 'message' => __( 'Too many payment attempts. Please wait a few minutes and try again.', 'cray-payments' ) ), 429 );
		}

		$config = self::read_config( $request->get_param( 'config' ), $request->get_param( 'sig' ) );
		if ( ! $config ) {
			return new WP_REST_Response( array( 'message' => __( 'This payment form has expired. Please reload the page.', 'cray-payments' ) ), 400 );
		}

		// The payer may only pick a currency the signed form allows (and only on custom-amount forms).
		$currency = strtoupper( (string) $config['currency'] );
		$allowed  = isset( $config['currencies'] ) ? (array) $config['currencies'] : array( $currency );
		$picked   = strtoupper( sanitize_text_field( (string) $request->get_param( 'currency' ) ) );
		if ( ! empty( $config['custom'] ) && '' !== $picked ) {
			if ( ! in_array( $picked, $allowed, true ) ) {
				return new WP_REST_Response( array( 'message' => __( 'That currency is not available on this form.', 'cray-payments' ) ), 400 );
			}
			$currency = $picked;
		}
		$amount = (string) $config['amount'];
		if ( ! empty( $config['custom'] ) ) {
			$amount = (string) $request->get_param( 'amount' );
			$amount = preg_replace( '/[^0-9.]/', '', str_replace( ',', '', $amount ) );
			$min    = isset( $config['mins'][ $currency ] ) ? (float) $config['mins'][ $currency ] : ( isset( $config['min'] ) ? (float) $config['min'] : 0 );
			if ( '' === $amount || (float) $amount < $min ) {
				/* translators: 1: minimum amount, 2: currency */
				return new WP_REST_Response( array( 'message' => sprintf( __( 'Please enter at least %1$s %2$s.', 'cray-payments' ), $min, $currency ) ), 400 );
			}
		}

		$method = sanitize_key( (string) $request->get_param( 'method' ) );
		if ( ! empty( $config['methods'] ) && ! in_array( $method, (array) $config['methods'], true ) ) {
			return new WP_REST_Response( array( 'message' => __( 'That payment method is not available on this form.', 'cray-payments' ) ), 400 );
		}

		$return_url = wp_validate_redirect( esc_url_raw( (string) $request->get_param( 'return_url' ) ), home_url( '/' ) );
		$return_url = remove_query_arg( 'cray_txn', $return_url );

		try {
			$service = new Cray_Payment_Service();
			$txn     = $service->start(
				array(
					'method'        => $method,
					'amount'        => $amount,
					'currency'      => $currency,
					'email'         => (string) $request->get_param( 'email' ),
					'name'          => (string) $request->get_param( 'name' ),
					'phone'         => (string) $request->get_param( 'phone' ),
					'momo_provider' => (string) $request->get_param( 'momo_provider' ),
					'momo_country'  => (string) $request->get_param( 'momo_country' ),
					'description'   => isset( $config['description'] ) ? (string) $config['description'] : '',
					'return_url'    => $return_url,
					'source'        => 'form',
				)
			);
		} catch ( Cray_Payment_Exception $e ) {
			return new WP_REST_Response( array( 'message' => $e->getMessage() ), 400 );
		}

		return new WP_REST_Response( array( 'transaction' => Cray_Payment_Service::public_view( $txn ) ), 201 );
	}

	public static function get_payment( WP_REST_Request $request ) {
		$txn = Cray_Transactions::get_by_token( (string) $request['token'] );
		if ( ! $txn ) {
			return new WP_REST_Response( array( 'message' => __( 'Payment not found.', 'cray-payments' ) ), 404 );
		}

		if ( Cray_Transactions::STATUS_PENDING === $txn['status'] ) {
			$last = $txn['last_checked_at'] ? strtotime( $txn['last_checked_at'] . ' UTC' ) : 0;
			if ( time() - $last >= self::POLL_CHECK_INTERVAL ) {
				$service = new Cray_Payment_Service();
				$txn     = $service->confirm( $txn );
			}
		}

		$response = new WP_REST_Response( array( 'transaction' => Cray_Payment_Service::public_view( $txn ) ), 200 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
