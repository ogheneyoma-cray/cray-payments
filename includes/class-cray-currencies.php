<?php
/**
 * What Cray supports per currency, and the amount rules that go with it.
 * Source: Cray API v1 docs (docs.crayfi.com/v1: Overview, Collections, Mobile money, Hosted checkout).
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Currencies {

	/** Every currency Cray processes (v1 Overview). */
	const SUPPORTED = array( 'NGN', 'USD', 'GBP', 'EUR', 'CAD', 'GHS', 'KES', 'ZAR', 'ZMW', 'XOF', 'XAF', 'MZN', 'USDT' );

	/** The fiat ones (everything but USDT). */
	const FIAT = array( 'NGN', 'USD', 'GBP', 'EUR', 'CAD', 'GHS', 'KES', 'ZAR', 'ZMW', 'XOF', 'XAF', 'MZN' );

	public static function names() {
		return array(
			'NGN'  => __( 'Nigerian naira', 'cray-payments' ),
			'USD'  => __( 'US dollar', 'cray-payments' ),
			'GBP'  => __( 'British pound', 'cray-payments' ),
			'EUR'  => __( 'Euro', 'cray-payments' ),
			'CAD'  => __( 'Canadian dollar', 'cray-payments' ),
			'GHS'  => __( 'Ghanaian cedi', 'cray-payments' ),
			'KES'  => __( 'Kenyan shilling', 'cray-payments' ),
			'ZAR'  => __( 'South African rand', 'cray-payments' ),
			'ZMW'  => __( 'Zambian kwacha', 'cray-payments' ),
			'XOF'  => __( 'West African CFA franc', 'cray-payments' ),
			'XAF'  => __( 'Central African CFA franc', 'cray-payments' ),
			'MZN'  => __( 'Mozambican metical', 'cray-payments' ),
			'USDT' => __( 'Tether (USDT)', 'cray-payments' ),
		);
	}

	public static function symbols() {
		return array(
			'NGN'  => '₦',
			'USD'  => '$',
			'GBP'  => '£',
			'EUR'  => '€',
			'CAD'  => 'CA$',
			'GHS'  => 'GH₵',
			'KES'  => 'KSh',
			'ZAR'  => 'R',
			'ZMW'  => 'K',
			'XOF'  => 'CFA',
			'XAF'  => 'FCFA',
			'MZN'  => 'MT',
			'USDT' => '₮',
		);
	}

	/** Currencies with no sub-unit: Cray rejects "500.00" for these. */
	const ZERO_DECIMAL = array( 'XOF', 'XAF' );

	public static function method_labels() {
		return array(
			'card'          => __( 'Card', 'cray-payments' ),
			'bank_transfer' => __( 'Bank transfer', 'cray-payments' ),
			'mobile_money'  => __( 'Mobile money', 'cray-payments' ),
			'eft'           => __( 'Instant EFT', 'cray-payments' ),
			/* translators: %s: blockchain network, e.g. TRON (TRC-20) */
			'usdt'          => sprintf( __( 'USDT on %s', 'cray-payments' ), Cray_Settings::usdt_network_label() ),
		);
	}

	/**
	 * Mobile money providers per currency. For XOF the list depends on country.
	 * Values are what Cray's payment_provider field accepts.
	 */
	public static function momo_providers() {
		return array(
			'NGN' => array(
				'opay'    => 'OPay',
				'palmpay' => 'PalmPay',
			),
			'GHS' => array(
				'MTN'      => 'MTN',
				'AIRTEL'   => 'AirtelTigo',
				'TELECEL'  => 'Telecel',
				'VODAFONE' => 'Vodafone',
			),
			'KES' => array(
				'mpesa'  => 'M-Pesa',
				'AIRTEL' => 'Airtel',
				'tkash'  => 'T-Kash',
			),
			'ZMW' => array(
				'MTN'    => 'MTN',
				'AIRTEL' => 'Airtel',
			),
			'MZN' => array(
				'mpesa' => 'M-Pesa (Vodacom)',
				'emola' => 'e-Mola (Movitel)',
				'mkesh' => 'mKesh (Tmcel)',
			),
			'XAF' => array(
				'mtn' => 'MTN',
			),
			'XOF' => array(), // Depends on country: see momo_xof_countries().
		);
	}

	/** XOF countries and the providers each accepts. */
	public static function momo_xof_countries() {
		return array(
			'senegal'      => array(
				'label'     => 'Senegal',
				'providers' => array(
					'orange'   => 'Orange Money',
					'wave'     => 'Wave',
					'wizall'   => 'Wizall',
					'free'     => 'Free Money',
					'expresso' => 'E-Money (Expresso)',
				),
			),
			'ivory coast'  => array(
				'label'     => "Côte d'Ivoire",
				'providers' => array(
					'orange' => 'Orange Money',
					'mtn'    => 'MTN',
					'moov'   => 'Moov',
					'wave'   => 'Wave',
				),
			),
			'benin'        => array(
				'label'     => 'Benin',
				'providers' => array(
					'mtn'  => 'MTN',
					'moov' => 'Moov',
				),
			),
			'togo'         => array(
				'label'     => 'Togo',
				'providers' => array(
					'moov'    => 'Moov',
					't-money' => 'T-Money',
				),
			),
			'mali'         => array(
				'label'     => 'Mali',
				'providers' => array(
					'orange' => 'Orange Money',
					'moov'   => 'Moov',
				),
			),
			'burkina faso' => array(
				'label'     => 'Burkina Faso',
				'providers' => array(
					'orange' => 'Orange Money',
					'moov'   => 'Moov',
				),
			),
		);
	}

	/** Countries that must be sent for a currency ("country" must be absent otherwise). */
	public static function momo_countries_for( $currency ) {
		$currency = strtoupper( $currency );
		if ( 'XOF' === $currency ) {
			$out = array();
			foreach ( self::momo_xof_countries() as $key => $row ) {
				$out[ $key ] = $row['label'];
			}
			return $out;
		}
		if ( 'XAF' === $currency ) {
			return array( 'cameroon' => 'Cameroon' );
		}
		return array();
	}

	/** Providers valid for a currency (and, for XOF, a country). */
	public static function momo_providers_for( $currency, $country = '' ) {
		$currency = strtoupper( $currency );
		if ( 'XOF' === $currency ) {
			$countries = self::momo_xof_countries();
			$country   = strtolower( trim( $country ) );
			return isset( $countries[ $country ] ) ? $countries[ $country ]['providers'] : array();
		}
		$all = self::momo_providers();
		return isset( $all[ $currency ] ) ? $all[ $currency ] : array();
	}

	public static function momo_requires_names( $currency ) {
		return in_array( strtoupper( $currency ), array( 'XOF', 'XAF' ), true );
	}

	/**
	 * Payment methods Cray can take for a currency, limited to what the admin enabled.
	 *
	 * @return string[]
	 */
	public static function methods_for( $currency ) {
		$currency = strtoupper( (string) $currency );
		$out      = array();
		foreach ( self::availability( $currency ) as $method => $reason ) {
			if ( '' === $reason ) {
				$out[] = $method;
			}
		}
		return $out;
	}

	/**
	 * Every method for a currency, with why it is unavailable ('' = available).
	 * Used by checkout and by the admin's currency table.
	 *
	 * @return array<string,string>
	 */
	public static function availability( $currency, $env = null ) {
		$currency = strtoupper( (string) $currency );
		$enabled  = Cray_Settings::enabled_methods();
		$out      = array();
		$off      = __( 'Turned off in Payment methods', 'cray-payments' );

		if ( 'USDT' !== $currency ) {
			$reason = '';
			if ( ! in_array( 'card', $enabled, true ) ) {
				$reason = $off;
			} elseif ( ! in_array( $currency, Cray_Settings::card_currencies(), true ) ) {
				$reason = __( 'Not in Card currencies', 'cray-payments' );
			} elseif ( '' === trim( (string) Cray_Settings::get_for( null === $env ? Cray_Settings::environment() : $env, 'subaccount_token' ) ) ) {
				$reason = __( 'No card subaccount selected', 'cray-payments' );
			}
			$out['card'] = $reason;
		}

		// One-time virtual accounts are NGN only.
		if ( 'NGN' === $currency ) {
			$out['bank_transfer'] = in_array( 'bank_transfer', $enabled, true ) ? '' : $off;
		}

		if ( array_key_exists( $currency, self::momo_providers() ) ) {
			$out['mobile_money'] = in_array( 'mobile_money', $enabled, true ) ? '' : $off;
		}

		// South African EFT: ZAR only, through the payer's own bank (Cray uses Ozow).
		if ( 'ZAR' === $currency ) {
			$out['eft'] = in_array( 'eft', $enabled, true ) ? '' : $off;
		}

		$reason = '';
		if ( ! in_array( 'usdt', $enabled, true ) ) {
			$reason = $off;
		} elseif ( ! Cray_Settings::usdt_wallet( $env ) ) {
			$reason = __( 'No USDT address generated yet', 'cray-payments' );
		} elseif ( ! array_key_exists( $currency, Cray_Settings::usdt_rates() ) ) {
			$reason = __( 'No USDT rate for this currency', 'cray-payments' );
		}
		$out['usdt'] = $reason;

		return $out;
	}

	public static function decimals( $currency ) {
		return in_array( strtoupper( $currency ), self::ZERO_DECIMAL, true ) ? 0 : 2;
	}

	/** "₦1,000.00" style display. */
	public static function format( $amount, $currency ) {
		$currency = strtoupper( $currency );
		$symbols  = self::symbols();
		$number   = number_format_i18n( (float) $amount, self::decimals( $currency ) );
		return isset( $symbols[ $currency ] ) ? $symbols[ $currency ] . $number : $currency . ' ' . $number;
	}

	/**
	 * Normalise a user/order amount to the currency's precision. Zero-decimal
	 * currencies are rounded up so the merchant is never short.
	 */
	public static function normalize_amount( $amount, $currency ) {
		$amount = (float) $amount;
		if ( 0 === self::decimals( $currency ) ) {
			return (string) (int) ceil( $amount - 0.0000001 );
		}
		return number_format( round( $amount, 2 ), 2, '.', '' );
	}

	/** Minimum amounts Cray enforces, keyed by method and currency (and provider when relevant). */
	public static function minimum( $method, $currency, $provider = '' ) {
		$currency = strtoupper( $currency );
		if ( 'mobile_money' === $method ) {
			if ( in_array( $currency, array( 'XOF', 'XAF' ), true ) ) {
				return 200;
			}
			if ( 'NGN' === $currency && 'palmpay' === strtolower( $provider ) ) {
				return 100;
			}
		}
		if ( 'eft' === $method ) {
			return 1; // Cray: "Must be at least 1".
		}
		if ( 'bank_transfer' === $method && 'palmpay' === Cray_Settings::get( 'va_provider' ) ) {
			return 100;
		}
		return 0;
	}

	/** Phone number in the shape Cray accepts: optional +, then 8-15 digits. */
	public static function normalize_phone( $phone ) {
		$phone  = preg_replace( '/[\s\-().]/', '', (string) $phone );
		$digits = ltrim( $phone, '+' );
		if ( ! preg_match( '/^[0-9]{8,15}$/', $digits ) ) {
			return '';
		}
		return $digits;
	}

	/** USDT amount for a payment, or null when no rate is configured. */
	public static function usdt_amount( $amount, $currency ) {
		$rates    = Cray_Settings::usdt_rates();
		$currency = strtoupper( $currency );
		if ( ! isset( $rates[ $currency ] ) ) {
			return null;
		}
		$usdt = (float) $amount / (float) $rates[ $currency ];
		// Round up to the cent so conversion never shorts the merchant.
		return number_format( ceil( $usdt * 100 - 0.0000001 ) / 100, 2, '.', '' );
	}
}
