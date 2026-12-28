<?php
/**
 * Thin HTTP client for the Cray v2 API. Every request carries the Bearer API
 * key and, unless signing is switched off in settings, an X-Signature header.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Api_Exception extends Exception {

	/** @var int */
	public $http_status;

	/** @var string Cray's error `code`, e.g. SIGNATURE_INVALID or SCOPE_DENIED. */
	public $error_code;

	/** @var mixed */
	public $body;

	public function __construct( $message, $http_status = 0, $error_code = '', $body = null ) {
		parent::__construct( $message );
		$this->http_status = (int) $http_status;
		$this->error_code  = (string) $error_code;
		$this->body        = $body;
	}

	/**
	 * True only when Cray answered explicitly that it has no such transaction:
	 * success/status false, no data, and a "not found" message, e.g.
	 * {"success": false, "data": null, "message": "Transaction not found."}.
	 * Anything else (wrong route, auth, signing errors, 5xx) is transient, so a
	 * real payment is never expired because of a configuration problem.
	 */
	public function is_not_found() {
		if ( in_array( $this->http_status, array( 0, 401, 403 ), true ) || $this->http_status >= 500 ) {
			return false;
		}
		$body = $this->body;
		if ( ! is_array( $body ) || ! empty( $body['code'] ) ) {
			return false;
		}
		$failed = ( array_key_exists( 'success', $body ) && false === $body['success'] ) || ( array_key_exists( 'status', $body ) && in_array( $body['status'], array( false, 'false' ), true ) );
		if ( ! $failed ) {
			return false;
		}
		if ( ! empty( $body['data'] ) ) {
			return false;
		}
		return isset( $body['message'] ) && is_string( $body['message'] ) && false !== stripos( $body['message'], 'not found' );
	}
}

class Cray_Client {

	/** Mobile money for MZN can take up to a minute to return. */
	const TIMEOUT = 75;

	/** @var string */
	private $base_url;

	/** @var string */
	private $api_key;

	/** @var Cray_Signer|null */
	private $signer;

	public function __construct( $base_url, $api_key, $signer = null ) {
		$this->base_url = untrailingslashit( (string) $base_url );
		$this->api_key  = trim( (string) $api_key );
		$this->signer   = $signer;
	}

	/** Client for the active environment. */
	public static function from_settings() {
		return self::for_env( Cray_Settings::environment() );
	}

	/** Client for a given environment ('sandbox' or 'live'). */
	public static function for_env( $env ) {
		$signer = null;
		if ( Cray_Settings::get_for( $env, 'sign_requests' ) ) {
			$signer = new Cray_Signer( Cray_Settings::get_for( $env, 'signing_key' ), Cray_Settings::get_for( $env, 'signing_key_id' ) );
		}
		return new self( Cray_Settings::base_url( $env ), Cray_Settings::get_for( $env, 'api_key' ), $signer );
	}

	// ---------------------------------------------------------------- endpoints

	public function balance() {
		return $this->request( 'GET', '/balance' );
	}

	public function subaccounts() {
		return $this->request( 'GET', '/get-subaccount' );
	}

	/** Hosted checkout: card (and optionally transfer / mobile money). */
	public function checkout_initialize( array $body ) {
		return $this->request( 'POST', '/checkout/initialize', $body );
	}

	public function checkout_query( $reference ) {
		return $this->request( 'GET', '/checkout/query/' . rawurlencode( $reference ) );
	}

	/** One-time or permanent virtual account. */
	public function create_virtual_account( array $body ) {
		return $this->request( 'POST', '/virtual-accounts/create', $body );
	}

	/** Cray API v1 documents mobile money under /api/v2/momo (the "v2" is part of the v1 path). */
	public function momo_initiate( array $body ) {
		return $this->request( 'POST', '/v2/momo/initiate', $body );
	}

	/** South African EFT (ZAR): the same v1 path family as mobile money (/api/v2/eft). */
	public function eft_initiate( array $body ) {
		return $this->request( 'POST', '/v2/eft/initiate', $body );
	}

	/** Takes the customer_reference sent on initiate. */
	public function eft_requery( $customer_reference ) {
		return $this->request( 'GET', '/v2/eft/requery/' . rawurlencode( $customer_reference ) );
	}

	public function momo_requery( $customer_reference ) {
		return $this->request( 'GET', '/v2/momo/requery/' . rawurlencode( $customer_reference ) );
	}

	public function crypto_supported_assets() {
		return $this->request( 'GET', '/virtual-accounts/crypto/supported-assets' );
	}

	public function crypto_create_vault( $name, $asset_id ) {
		return $this->request(
			'POST',
			'/accounts/crypto/vault',
			array(
				'name'    => $name,
				'assetId' => $asset_id,
			)
		);
	}

	/** Generic inflow lookup by reference (virtual account, card and crypto collections). */
	public function query( $reference ) {
		return $this->request( 'GET', '/query/' . rawurlencode( $reference ) );
	}

	// ---------------------------------------------------------------- transport

	/**
	 * @return array Decoded JSON body.
	 * @throws Cray_Api_Exception On transport errors, non-2xx answers, or a 2xx
	 *                            that Cray marks as failed (status/success false).
	 */
	public function request( $method, $path, $body = null, array $query = array() ) {
		if ( '' === $this->base_url || '' === $this->api_key ) {
			throw new Cray_Api_Exception( __( 'Cray is not configured: add your API key in Cray Payments settings.', 'cray-payments' ) );
		}

		$method       = strtoupper( $method );
		$query_string = empty( $query ) ? '' : http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		// Serialise once: these exact bytes are hashed for the signature and sent.
		$raw_body = null === $body ? '' : wp_json_encode( $body );
		$url      = $this->base_url . $path . ( '' === $query_string ? '' : '?' . $query_string );

		$headers = array(
			'Authorization' => 'Bearer ' . $this->api_key,
			'Accept'        => 'application/json',
		);
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		if ( $this->signer ) {
			try {
				$headers['X-Signature'] = $this->signer->header( $method, $path, $query_string, $raw_body );
			} catch ( RuntimeException $e ) {
				throw new Cray_Api_Exception( $e->getMessage() );
			}
		}

		Cray_Logger::debug( 'Cray request', array( 'method' => $method, 'path' => $path, 'body' => $body ) );

		$response = wp_remote_request(
			$url,
			array(
				'method'  => $method,
				'headers' => $headers,
				'body'    => null === $body ? null : $raw_body,
				'timeout' => self::TIMEOUT,
			)
		);

		if ( is_wp_error( $response ) ) {
			Cray_Logger::error( 'Cray transport error', array( 'path' => $path, 'error' => $response->get_error_message() ) );
			throw new Cray_Api_Exception( $response->get_error_message() );
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$raw     = wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );

		Cray_Logger::debug( 'Cray response', array( 'path' => $path, 'status' => $status, 'body' => is_array( $decoded ) ? $decoded : substr( (string) $raw, 0, 500 ) ) );

		if ( $status < 200 || $status >= 300 ) {
			$message = self::error_message( $decoded, $status );
			$code    = is_array( $decoded ) && isset( $decoded['code'] ) ? (string) $decoded['code'] : '';
			$error   = new Cray_Api_Exception( $message, $status, $code, $decoded );
			$details = array( 'path' => $path, 'status' => $status, 'code' => $code, 'message' => $message );
			if ( $error->is_not_found() ) {
				Cray_Logger::debug( 'Cray has no such transaction yet', $details ); // Normal while a payer has not paid: every status check would log it.
			} else {
				Cray_Logger::warning( 'Cray API error', $details );
			}
			throw $error;
		}

		if ( ! is_array( $decoded ) ) {
			throw new Cray_Api_Exception( __( 'Cray returned a response that could not be read.', 'cray-payments' ), $status );
		}

		// Cray reports some business failures as HTTP 200 with status/success false.
		if ( ( array_key_exists( 'status', $decoded ) && false === $decoded['status'] ) || ( array_key_exists( 'success', $decoded ) && false === $decoded['success'] ) ) {
			$message = self::error_message( $decoded, $status );
			Cray_Logger::warning( 'Cray rejected request', array( 'path' => $path, 'message' => $message ) );
			throw new Cray_Api_Exception( $message, $status, '', $decoded );
		}

		return $decoded;
	}

	/** Pull Cray's own wording out of an error body, including 422 field errors. */
	public static function error_message( $decoded, $status ) {
		if ( is_array( $decoded ) ) {
			$parts = array();
			if ( ! empty( $decoded['errors'] ) && is_array( $decoded['errors'] ) ) {
				foreach ( $decoded['errors'] as $field_errors ) {
					foreach ( (array) $field_errors as $err ) {
						if ( is_string( $err ) ) {
							$parts[] = $err;
						}
					}
				}
			}
			if ( ! empty( $parts ) ) {
				return implode( ' ', $parts );
			}
			if ( ! empty( $decoded['message'] ) && is_string( $decoded['message'] ) ) {
				return $decoded['message'];
			}
		}
		/* translators: %d: HTTP status code */
		return sprintf( __( 'Cray returned HTTP %d.', 'cray-payments' ), (int) $status );
	}
}
