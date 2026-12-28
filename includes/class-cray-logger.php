<?php
/**
 * Logging with secret redaction. Entries appear on the payments dashboard (Logs), and
 * also go to the WooCommerce logger when present
 * (WooCommerce > Status > Logs, source "cray-payments"), otherwise error_log.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Logger {

	const SOURCE = 'cray-payments';

	/** Keys whose values are never written to a log. */
	private static $redact_keys = array( 'authorization', 'x-signature', 'pan', 'cvv', 'bvn', 'nin', 'card_data', 'token', 'subaccount_token', 'hash', 'api_key', 'private_key' );

	/** Fields that say what happened to a payment without saying who paid. */
	const IMPERSONAL_KEYS = array( 'amount', 'netamount', 'net_amount', 'expectedamount', 'charge', 'fee', 'currency', 'channel', 'type', 'status', 'success', 'code', 'event', 'customer_reference', 'transaction_reference', 'processorreference', 'processor_reference', 'provider_reference', 'merchant_reference', 'reference', 'recipient', 'address', 'deposit_address', 'craccount', 'virtualaccount', 'createdat', 'updatedat', 'created', 'created_at', 'expires_at' );

	/** Objects looked into for the fields above; anything else is hidden whole. */
	const IMPERSONAL_PARENTS = array( 'data', 'meta', 'notification' );

	/**
	 * Cray data as it may be stored under the current logging setting. Unless that is
	 * 'full', only known impersonal fields are kept: an allowlist, so a field Cray adds
	 * later cannot leak a payer's details.
	 */
	public static function storable( $data ) {
		$data = self::redact( $data );
		return 'full' === Cray_Settings::logging() ? $data : self::impersonal( $data );
	}

	private static function impersonal( $value ) {
		if ( ! is_array( $value ) ) {
			return null === $value ? null : '[hidden]';
		}
		foreach ( $value as $k => $v ) {
			$key = strtolower( (string) $k );
			if ( is_array( $v ) ) {
				$value[ $k ] = is_int( $k ) || in_array( $key, self::IMPERSONAL_PARENTS, true ) ? self::impersonal( $v ) : '[hidden]';
			} elseif ( null !== $v && ! in_array( $key, self::IMPERSONAL_KEYS, true ) ) {
				$value[ $k ] = '[hidden]';
			}
		}
		return $value;
	}

	public static function debug( $message, $context = array() ) {
		if ( ! Cray_Settings::get( 'debug' ) ) {
			return;
		}
		self::write( 'debug', $message, $context );
	}

	public static function info( $message, $context = array() ) {
		self::write( 'info', $message, $context );
	}

	public static function warning( $message, $context = array() ) {
		self::write( 'warning', $message, $context );
	}

	public static function error( $message, $context = array() ) {
		self::write( 'error', $message, $context );
	}

	public static function redact( $value ) {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $k => $v ) {
			if ( is_string( $k ) && in_array( strtolower( $k ), self::$redact_keys, true ) ) {
				$value[ $k ] = '[redacted]';
				continue;
			}
			$value[ $k ] = self::redact( $v );
		}
		return $value;
	}

	private static function write( $level, $message, $context ) {
		$line    = (string) $message;
		$context = self::redact( (array) $context );
		if ( isset( $context['body'] ) ) { // Request and response bodies carry payer details.
			$context['body'] = self::storable( $context['body'] );
		}
		if ( ! empty( $context ) ) {
			$line .= ' ' . wp_json_encode( $context );
		}
		Cray_Logs::add( 'activity', $level, $message, $context, isset( $context['reference'] ) && is_scalar( $context['reference'] ) ? $context['reference'] : '', isset( $context['env'] ) && is_scalar( $context['env'] ) ? $context['env'] : '' );
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $line, array( 'source' => self::SOURCE ) );
			return;
		}
		if ( 'debug' !== $level || ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) ) {
			error_log( '[cray-payments][' . $level . '] ' . $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
