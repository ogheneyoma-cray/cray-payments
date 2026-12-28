<?php
/**
 * Receives Cray webhooks at /wp-json/cray-payments/v1/webhook.
 *
 * Signed events carry `hash` = base64(HMAC-SHA256(json_encode(data), Secret Key)) in the body.
 * The key is the environment's API (Secret) key: Cray has no separate webhook secret.
 * `payin` / `payout` events are unsigned. A webhook never marks anything paid by itself:
 * the attempt is confirmed by querying Cray first. For bank transfers a signed webhook also
 * supplies the deposit's IDs, because Cray cannot look a deposit up by our own reference.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Webhook {

	/** @var string Reference of the payment the current webhook was matched to, for the log. */
	private static $matched = '';

	/** The only event that can link a deposit to a bank transfer payment. */
	const BANK_DEPOSIT_EVENT = 'collection.virtualaccount.successful';

	/** Seconds to wait before each follow-up check of a payment a webhook could not settle. */
	const CONFIRM_DELAYS = array( 60, 240, 600, 900, 2400 );

	const CONFIRM_HOOK = 'cray_payments_confirm';

	/** Re-check of a verified USDT deposit Cray had not finalised yet. */
	const DEPOSIT_HOOK = 'cray_payments_usdt_deposit';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_action( self::CONFIRM_HOOK, array( __CLASS__, 'scheduled_confirm' ), 10, 2 );
		add_action( self::DEPOSIT_HOOK, array( __CLASS__, 'scheduled_deposit' ), 10, 3 );
	}

	public static function register_route() {
		register_rest_route(
			'cray-payments/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true', // Authenticity is checked from the payload hash.
			)
		);
	}

	/**
	 * Verify `hash` against the `data` object. Cray signs its own serialisation
	 * of `data`, so several faithful serialisations are tried: the raw bytes as
	 * received, then PHP's json_encode with and without escaped slashes.
	 *
	 * @param string $raw_body Raw request body.
	 * @param string $hint     Optional last 4 chars of the key, to try that key first; every key is tried otherwise.
	 * @return bool
	 */
	public static function verify( $raw_body, $hint, $env = 'all' ) {
		$keys = Cray_Settings::webhook_keys_by_hint( $env );
		if ( empty( $keys ) ) {
			return false;
		}
		$payload = json_decode( $raw_body ); // Objects, not arrays: keeps {} distinct from [].
		if ( ! is_object( $payload ) || ! isset( $payload->hash ) || ! is_string( $payload->hash ) || ! property_exists( $payload, 'data' ) ) {
			return false;
		}

		$candidates = array();
		$raw_data   = self::raw_data_slice( $raw_body );
		if ( null !== $raw_data ) {
			$candidates[] = $raw_data;
		}
		$candidates[] = json_encode( $payload->data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- must match PHP's default escaping.
		$candidates[] = json_encode( $payload->data, JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$candidates[] = json_encode( $payload->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		$candidates   = array_unique( array_filter( $candidates, 'is_string' ) );

		$try_keys = isset( $keys[ $hint ] ) ? array( $keys[ $hint ] ) : array_values( $keys );
		foreach ( $try_keys as $key ) {
			foreach ( $candidates as $candidate ) {
				$expected = base64_encode( hash_hmac( 'sha256', $candidate, $key, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				if ( hash_equals( $expected, $payload->hash ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The exact bytes of the top-level "data" value, found by scanning the JSON
	 * so string contents and nesting are respected. Null if it cannot be found.
	 */
	public static function raw_data_slice( $raw ) {
		$len   = strlen( $raw );
		$depth = 0;
		$i     = 0;
		while ( $i < $len ) {
			$c = $raw[ $i ];
			if ( '"' === $c ) {
				$end = self::string_end( $raw, $i );
				if ( null === $end ) {
					return null;
				}
				if ( 1 === $depth && '"data"' === substr( $raw, $i, $end - $i + 1 ) ) {
					$j = $end + 1;
					while ( $j < $len && ctype_space( $raw[ $j ] ) ) {
						$j++;
					}
					if ( $j < $len && ':' === $raw[ $j ] ) {
						$j++;
						while ( $j < $len && ctype_space( $raw[ $j ] ) ) {
							$j++;
						}
						$value_end = self::value_end( $raw, $j );
						return null === $value_end ? null : substr( $raw, $j, $value_end - $j + 1 );
					}
				}
				$i = $end + 1;
				continue;
			}
			if ( '{' === $c || '[' === $c ) {
				$depth++;
			} elseif ( '}' === $c || ']' === $c ) {
				$depth--;
			}
			$i++;
		}
		return null;
	}

	private static function string_end( $raw, $start ) {
		$len = strlen( $raw );
		for ( $i = $start + 1; $i < $len; $i++ ) {
			if ( '\\' === $raw[ $i ] ) {
				$i++;
				continue;
			}
			if ( '"' === $raw[ $i ] ) {
				return $i;
			}
		}
		return null;
	}

	private static function value_end( $raw, $start ) {
		$len = strlen( $raw );
		if ( $start >= $len ) {
			return null;
		}
		$c = $raw[ $start ];
		if ( '"' === $c ) {
			return self::string_end( $raw, $start );
		}
		if ( '{' === $c || '[' === $c ) {
			$depth = 0;
			for ( $i = $start; $i < $len; $i++ ) {
				$ch = $raw[ $i ];
				if ( '"' === $ch ) {
					$i = self::string_end( $raw, $i );
					if ( null === $i ) {
						return null;
					}
					continue;
				}
				if ( '{' === $ch || '[' === $ch ) {
					$depth++;
				} elseif ( '}' === $ch || ']' === $ch ) {
					$depth--;
					if ( 0 === $depth ) {
						return $i;
					}
				}
			}
			return null;
		}
		// Scalar: runs until a delimiter.
		for ( $i = $start; $i < $len; $i++ ) {
			if ( in_array( $raw[ $i ], array( ',', '}', ']' ), true ) || ctype_space( $raw[ $i ] ) ) {
				return $i - 1;
			}
		}
		return $len - 1;
	}

	/** Handle a webhook and record it, whatever its outcome, for the dashboard's Logs. */
	public static function handle( WP_REST_Request $request ) {
		self::$matched = '';
		try {
			$response = self::process( $request );
		} catch ( Throwable $e ) {
			self::record( $request, null, $e->getMessage() );
			throw $e;
		}
		self::record( $request, $response );
		return $response;
	}

	/** Store what arrived, whether its signature was valid, and what the plugin did with it. */
	private static function record( WP_REST_Request $request, $response, $error = '' ) {
		$raw     = (string) $request->get_body();
		$payload = json_decode( $raw, true );
		$payload = is_array( $payload ) ? $payload : array();
		$hint    = (string) $request->get_header( 'cray_webhook_key' );
		$env     = '';
		foreach ( Cray_Settings::ENVIRONMENTS as $candidate ) {
			if ( self::verify( $raw, $hint, $candidate ) ) {
				$env = $candidate;
				break;
			}
		}
		$signature = '' !== $env ? 'valid' : ( empty( $payload['hash'] ) ? 'missing' : 'invalid' );
		$result    = $response ? (array) $response->get_data() : array();
		$level     = 'info';
		if ( '' !== $error ) {
			$outcome = __( 'Error while handling it', 'cray-payments' );
			$level   = 'error';
		} elseif ( isset( $result['error'] ) ) {
			$outcome = __( 'Not readable as JSON', 'cray-payments' );
			$level   = 'warning';
		} elseif ( isset( $result['ignored'] ) ) {
			$outcome = 'payout' === $result['ignored'] ? __( 'Payout, ignored', 'cray-payments' ) : __( 'No matching payment', 'cray-payments' );
		} else {
			$status  = isset( $result['usdt'] ) ? (string) $result['usdt'] : ( isset( $result['status'] ) ? (string) $result['status'] : '' );
			$labels  = Cray_Dashboard::status_labels() + array(
				'unverified'        => __( 'USDT deposit ignored: signature not valid', 'cray-payments' ),
				'duplicate'         => __( 'Already recorded', 'cray-payments' ),
				'retry'             => __( 'Waiting for Cray to confirm the USDT deposit', 'cray-payments' ),
				'missing_reference' => __( 'USDT deposit without its references', 'cray-payments' ),
			);
			/* translators: %s: payment status */
			$outcome = isset( Cray_Dashboard::status_labels()[ $status ] ) ? sprintf( __( 'Payment: %s', 'cray-payments' ), $labels[ $status ] ) : ( isset( $labels[ $status ] ) ? $labels[ $status ] : $status );
			$level   = in_array( $status, array( 'review', 'unverified', 'missing_reference' ), true ) ? 'warning' : 'info';
		}
		if ( 'invalid' === $signature && 'error' !== $level ) {
			$level = 'warning';
		}
		$event = isset( $payload['event'] ) && is_string( $payload['event'] ) && '' !== $payload['event'] ? $payload['event'] : __( 'Webhook without an event name', 'cray-payments' );
		Cray_Logs::add(
			'valid' === $signature ? 'webhook' : 'unverified',
			$level,
			$event,
			array_filter(
				array(
					'signature' => $signature,
					'outcome'   => $outcome,
					'error'     => $error,
					'data'      => isset( $payload['data'] ) ? Cray_Logger::storable( $payload['data'] ) : null,
					'body'      => $payload ? null : Cray_Logger::storable( substr( wp_check_invalid_utf8( $raw, true ), 0, 500 ) ),
				),
				function ( $v ) {
					return null !== $v && '' !== $v;
				}
			),
			self::$matched,
			$env
		);
	}

	private static function process( WP_REST_Request $request ) {
		$raw     = (string) $request->get_body();
		$payload = json_decode( $raw, true );
		if ( ! is_array( $payload ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'error' => 'invalid_json' ), 400 );
		}

		$event    = isset( $payload['event'] ) ? (string) $payload['event'] : '';
		$data     = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
		$signed   = isset( $payload['hash'] ) && '' !== (string) $payload['hash'];
		$verified = $signed && self::verify( $raw, (string) $request->get_header( 'cray_webhook_key' ) );

		if ( $signed && ! $verified ) {
			// Not trusted, but still a useful prompt: the attempt is checked with Cray
			// using only our own reference, so a forged body cannot change the outcome.
			Cray_Logger::warning( 'Webhook signature did not verify (or no API key is set); checking status with our own reference only', array( 'event' => $event ) );
		}

		if ( 'payout' === $event ) {
			return new WP_REST_Response( array( 'ok' => true, 'ignored' => 'payout' ), 200 );
		}

		// Deposits into a permanent USDT address: many payers share it, so it is
		// matched by amount, never by "latest attempt for this address".
		$wallet_env = self::wallet_env( $data );
		if ( '' !== $wallet_env ) {
			// Only the key of the environment that owns this address can vouch for it.
			$verified = $signed && self::verify( $raw, (string) $request->get_header( 'cray_webhook_key' ), $wallet_env );
			$service  = new Cray_Payment_Service();
			$outcome  = $service->handle_usdt_deposit( $wallet_env, $data, $verified );
			if ( 'retry' === $outcome ) {
				self::schedule_deposit( $wallet_env, $data, 1 );
			}
			return new WP_REST_Response( array( 'ok' => true, 'usdt' => $outcome ), 200 );
		}

		// Cray does not know a bank transfer by our reference, only by the deposit's own
		// IDs. A signed webhook is what ties those IDs to the account that was paid.
		if ( $signed && self::BANK_DEPOSIT_EVENT === $event ) {
			$paid_into = self::bank_transfer_for( $data, $raw, (string) $request->get_header( 'cray_webhook_key' ) );
			if ( $paid_into ) {
				self::$matched = $paid_into['reference'];
				$service = new Cray_Payment_Service();
				$after   = $service->handle_bank_deposit( $paid_into, $data );
				self::schedule_confirm( $after, 1 );
				return new WP_REST_Response( array( 'ok' => true, 'status' => $after['status'] ), 200 );
			}
		}

		$txn = self::locate( $data );
		if ( ! $txn ) {
			Cray_Logger::info( 'Webhook for an unknown transaction', array( 'event' => $event, 'customer_reference' => isset( $data['customer_reference'] ) ? $data['customer_reference'] : '' ) );
			return new WP_REST_Response( array( 'ok' => true, 'ignored' => 'unknown_transaction' ), 200 );
		}

		self::$matched = $txn['reference'];
		// Nothing from the payload is used in the lookup, so this is safe even when unsigned.
		$service = new Cray_Payment_Service();
		$after   = $service->confirm( $txn );
		self::schedule_confirm( $after, 1 );

		return new WP_REST_Response( array( 'ok' => true, 'status' => $after['status'] ), 200 );
	}

	/**
	 * The bank transfer payment a signed deposit webhook paid into. The signature
	 * must verify with the key of the environment the payment belongs to.
	 */
	private static function bank_transfer_for( array $data, $raw, $hint ) {
		foreach ( Cray_Settings::ENVIRONMENTS as $env ) {
			if ( ! self::verify( $raw, $hint, $env ) ) {
				continue;
			}
			foreach ( self::targets( $data ) as $target ) {
				$txn = Cray_Transactions::get_by_pay_to( $target, $env, 'bank_transfer' );
				if ( $txn ) {
					return $txn;
				}
			}
		}
		return null;
	}

	/** Cray's query index can lag its webhook: check again later while the payment is unsettled. */
	private static function schedule_confirm( array $txn, $attempt ) {
		if ( $attempt > count( self::CONFIRM_DELAYS ) || ! self::needs_confirm( $txn ) ) {
			return;
		}
		// The attempt number keeps the arguments distinct: WordPress drops identical events close together.
		wp_schedule_single_event( time() + self::CONFIRM_DELAYS[ $attempt - 1 ], self::CONFIRM_HOOK, array( (int) $txn['id'], (int) $attempt ) );
	}

	/** Pending, or expired although a signed webhook reported a deposit for it. */
	private static function needs_confirm( array $txn ) {
		return Cray_Transactions::STATUS_PENDING === $txn['status']
			|| ( Cray_Transactions::STATUS_EXPIRED === $txn['status'] && ! empty( $txn['meta']['bank_deposit'] ) );
	}

	/** Find the attempt a webhook is about. */
	private static function locate( array $data ) {
		foreach ( array( 'customer_reference', 'merchant_reference', 'reference' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
				$txn = Cray_Transactions::get_by_reference( (string) $data[ $key ] );
				if ( $txn ) {
					return $txn;
				}
			}
		}
		// Deposits into a virtual account or crypto address: match on where the money went.
		$targets = self::targets( $data );
		foreach ( $targets as $target ) {
			$txn = Cray_Transactions::get_by_pay_to( $target );
			// A USDT address is shared by many attempts: never credit "the latest one".
			if ( $txn && 'usdt' !== $txn['method'] ) {
				return $txn;
			}
		}
		return null;
	}

	/** Account numbers / addresses a webhook says the money went to. */
	private static function targets( array $data ) {
		$targets = array();
		foreach ( array( 'recipient', 'recipient_account_number', 'address', 'deposit_address', 'wallet_address' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && is_string( $data[ $key ] ) ) {
				$targets[] = $data[ $key ];
			}
		}
		if ( isset( $data['meta']['notification'] ) && is_array( $data['meta']['notification'] ) ) {
			foreach ( array( 'craccount', 'virtualAccount', 'address' ) as $key ) {
				if ( ! empty( $data['meta']['notification'][ $key ] ) && is_string( $data['meta']['notification'][ $key ] ) ) {
					$targets[] = $data['meta']['notification'][ $key ];
				}
			}
		}
		return $targets;
	}

	/** Environment of the permanent USDT address a webhook paid into, or ''. */
	private static function wallet_env( array $data ) {
		foreach ( self::targets( $data ) as $target ) {
			$env = Cray_Settings::env_for_usdt_address( $target );
			if ( '' !== $env ) {
				return $env;
			}
		}
		return '';
	}

	private static function schedule_deposit( $env, array $data, $attempt ) {
		if ( $attempt > 6 ) {
			Cray_Logger::warning( 'USDT deposit still not final at Cray after several checks', array( 'env' => $env ) );
			return;
		}
		$keep = array(
			'customer_reference'    => isset( $data['customer_reference'] ) ? (string) $data['customer_reference'] : '',
			'transaction_reference' => isset( $data['transaction_reference'] ) ? (string) $data['transaction_reference'] : '',
			'amount'                => isset( $data['amount'] ) && is_scalar( $data['amount'] ) ? (string) $data['amount'] : '',
		);
		wp_schedule_single_event( time() + 120 * $attempt, self::DEPOSIT_HOOK, array( $env, $keep, $attempt ) );
	}

	/** Only scheduled after the webhook's signature was verified. */
	public static function scheduled_deposit( $env, $data, $attempt = 1 ) {
		$service = new Cray_Payment_Service();
		if ( 'retry' === $service->handle_usdt_deposit( (string) $env, (array) $data, true ) ) {
			self::schedule_deposit( (string) $env, (array) $data, (int) $attempt + 1 );
		}
	}

	public static function scheduled_confirm( $id, $attempt = 1 ) {
		$txn = Cray_Transactions::get( (int) $id );
		if ( ! $txn || ! self::needs_confirm( $txn ) ) {
			return;
		}
		$service = new Cray_Payment_Service();
		self::schedule_confirm( $service->confirm( $txn ), max( 1, (int) $attempt ) + 1 );
	}
}
