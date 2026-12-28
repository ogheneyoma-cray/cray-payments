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
