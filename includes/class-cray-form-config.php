<?php
/**
 * What the payment form asks for: custom or fixed amount, its currency,
 * whether the payer may switch currency, suggested amounts and minimums.
 * Set on the Payment form page; [cray_payment_form] takes no attributes.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Form_Config {

	/** Suggested-amount boxes per currency. */
	const PRESETS = 4;

	/** Set by the admin preview: unsaved values standing in for the saved ones. */
	public static $override = null;

	public static function defaults() {
		return array(
			'form_amount_mode'  => 'custom',
			'form_currency'     => 'NGN',
			'form_fixed_amount' => '',
			'form_switch'       => 1,
			'form_presets'      => array(),
			'form_minimums'     => array(),
		);
	}

	public static function saved() {
		if ( is_array( self::$override ) ) {
			return self::$override;
		}
		$out = array();
		foreach ( self::defaults() as $key => $default ) {
			$value       = Cray_Settings::get( $key );
			$out[ $key ] = null === $value ? $default : $value;
		}
		return $out;
	}

	public static function sanitize( array $in ) {
		$d   = self::defaults();
		$out = array();

		$out['form_amount_mode'] = isset( $in['form_amount_mode'] ) && 'fixed' === $in['form_amount_mode'] ? 'fixed' : 'custom';
		$currency                = isset( $in['form_currency'] ) ? strtoupper( sanitize_text_field( (string) $in['form_currency'] ) ) : '';
		$out['form_currency']    = in_array( $currency, Cray_Currencies::SUPPORTED, true ) ? $currency : $d['form_currency'];
		$fixed                   = isset( $in['form_fixed_amount'] ) ? str_replace( ',', '', trim( (string) $in['form_fixed_amount'] ) ) : '';
		$out['form_fixed_amount'] = is_numeric( $fixed ) && (float) $fixed > 0 ? Cray_Currencies::normalize_amount( $fixed, $out['form_currency'] ) : '';
		$out['form_switch']      = empty( $in['form_switch'] ) ? 0 : 1;

		foreach ( array( 'form_presets', 'form_minimums' ) as $key ) {
			$out[ $key ] = array();
			$rows        = isset( $in[ $key ] ) && is_array( $in[ $key ] ) ? $in[ $key ] : array();
			foreach ( $rows as $code => $value ) {
				$code = strtoupper( sanitize_key( (string) $code ) );
				if ( ! in_array( $code, Cray_Currencies::SUPPORTED, true ) ) {
					continue;
				}
				if ( 'form_presets' === $key ) {
					// One box per amount on the settings page, so "5,000" is unambiguous:
					// commas and spaces inside a box are thousands separators.
					$boxes = is_array( $value ) ? $value : explode( ',', (string) $value );
					$list  = array();
					foreach ( $boxes as $amount ) {
						$amount = str_replace( array( ',', ' ' ), '', trim( (string) $amount ) );
						if ( is_numeric( $amount ) && (float) $amount > 0 ) {
							$list[] = Cray_Currencies::normalize_amount( $amount, $code );
						}
					}
					if ( $list ) {
						$out[ $key ][ $code ] = implode( ',', array_slice( array_values( array_unique( $list ) ), 0, self::PRESETS ) );
					}
				} else {
					$value = str_replace( ',', '', trim( (string) $value ) );
					if ( is_numeric( $value ) && (float) $value > 0 ) {
						$out[ $key ][ $code ] = Cray_Currencies::normalize_amount( $value, $code );
					}
				}
			}
		}
		return $out;
	}
}
