<?php
/**
 * What the settings screens do, shared by wp-admin and the front-end dashboard.
 *
 * Every function takes unslashed input and returns plain data:
 * array( 'type' => success|warning|error|info, 'message' => plain text, ... ).
 * Callers escape and present it. Saves change only the keys present in the
 * input, so a screen that shows part of the settings cannot reset the rest.
 *
 * @package Cray_Payments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Settings_Actions {

	const SECRETS = array( 'api_key', 'webhook_keys', 'signing_key' );

	private static function result( $type, $message, array $extra = array() ) {
		return array_merge( array( 'type' => $type, 'message' => $message ), $extra );
	}

	/** Scheme + host (+ port) + path, no trailing slash. */
	public static function clean_base_url( $url, $fallback ) {
		$url   = esc_url_raw( trim( (string) $url ) );
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return $fallback;
		}
		$path = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
		return $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . $path;
	}

	public static function clean_pem( $pem ) {
		$pem = str_replace( array( "\r\n", "\r" ), "\n", trim( (string) $pem ) );
		return preg_replace( "/[^A-Za-z0-9+\/=\n \-]/", '', $pem );
	}

	/** Opaque id for a subaccount, so the browser never needs its token. */
	public static function subaccount_id( $token ) {
		return substr( hash( 'sha256', 'cray-sub|' . $token ), 0, 16 );
	}

	/**
	 * Saves the settings present in $in. Keys absent from $in are left alone.
	 * Secrets: a non-empty value replaces the saved one; clear_{env}_{key} removes it.
	 */
	public static function apply_settings( array $in ) {
		$out      = array();
		$defaults = Cray_Settings::defaults();
		$notes    = array();
		$type     = 'success';

		if ( isset( $in['environment'] ) ) {
			$out['environment'] = 'live' === $in['environment'] ? 'live' : 'sandbox';
		}

		foreach ( Cray_Settings::ENVIRONMENTS as $env ) {
			$p = $env . '_';

			if ( isset( $in[ $p . 'base_url' ] ) ) {
				$out[ $p . 'base_url' ] = self::clean_base_url( $in[ $p . 'base_url' ], $defaults[ $p . 'base_url' ] );
			}
			if ( isset( $in[ $p . 'sign_requests' ] ) ) {
				$out[ $p . 'sign_requests' ] = empty( $in[ $p . 'sign_requests' ] ) ? 0 : 1;
			}
			if ( isset( $in[ $p . 'usdt_network' ] ) ) {
				$network = sanitize_key( $in[ $p . 'usdt_network' ] );
				$wallet  = Cray_Settings::usdt_wallet( $env );
				if ( $wallet ) {
					$network = $wallet['network']; // The address exists on its own chain; the network cannot change under it.
				}
				$out[ $p . 'usdt_network' ] = array_key_exists( $network, Cray_Settings::usdt_networks() ) ? $network : $defaults[ $p . 'usdt_network' ];
			}
			if ( isset( $in[ $p . 'signing_key_id' ] ) && ! Cray_Settings::is_constant( $env, 'signing_key_id' ) ) {
				$out[ $p . 'signing_key_id' ] = sanitize_text_field( $in[ $p . 'signing_key_id' ] );
			}
			if ( ! Cray_Settings::is_constant( $env, 'subaccount_token' ) ) {
				if ( isset( $in[ $p . 'subaccount_id' ] ) ) {
					// The dashboard picks by opaque id; resolve it to the token here.
					// '' means none; an id that matches nothing (a stale list) changes nothing.
					$pick = (string) $in[ $p . 'subaccount_id' ];
					if ( '' === $pick ) {
						$out[ $p . 'subaccount_token' ] = '';
					}
					foreach ( Cray_Settings::subaccounts( $env ) as $sub ) {
						if ( '' !== $pick && hash_equals( self::subaccount_id( $sub['token'] ), $pick ) ) {
							$out[ $p . 'subaccount_token' ] = $sub['token'];
						}
					}
				} elseif ( isset( $in[ $p . 'subaccount_token' ] ) ) {
					$out[ $p . 'subaccount_token' ] = sanitize_text_field( $in[ $p . 'subaccount_token' ] );
				}
			}

			foreach ( self::SECRETS as $secret ) {
				if ( Cray_Settings::is_constant( $env, $secret ) ) {
					continue;
				}
				if ( ! empty( $in[ 'clear_' . $p . $secret ] ) ) {
					$out[ $p . $secret ] = '';
					continue;
				}
				$value = isset( $in[ $p . $secret ] ) ? trim( (string) $in[ $p . $secret ] ) : '';
				if ( '' === $value ) {
					continue;
				}
				if ( 'signing_key' === $secret ) {
					$value = self::clean_pem( $value );
					if ( false === openssl_pkey_get_private( $value ) ) {
						/* translators: %s: environment name */
						$notes[] = sprintf( __( 'The signing key for %s was not a valid PEM private key and was not stored.', 'cray-payments' ), Cray_Admin::env_label( $env ) );
						$type    = 'error';
						continue;
					}
					$out[ $p . $secret ] = $value;
				} else {
					$out[ $p . $secret ] = sanitize_textarea_field( $value );
				}
			}
		}

		if ( isset( $in['methods'] ) ) {
			$out['methods'] = array_values( array_intersect( (array) $in['methods'], array_keys( Cray_Currencies::method_labels() ) ) );
		}
		if ( isset( $in['currencies'] ) ) {
			$out['currencies'] = array_values( array_intersect( Cray_Currencies::SUPPORTED, array_map( 'strtoupper', (array) $in['currencies'] ) ) );
		}
		if ( isset( $in['card_currencies'] ) ) {
			$list                   = is_array( $in['card_currencies'] ) ? $in['card_currencies'] : explode( ',', (string) $in['card_currencies'] );
			$out['card_currencies'] = implode( ',', array_values( array_intersect( array_map( 'trim', array_map( 'strtoupper', array_map( 'sanitize_text_field', $list ) ) ), Cray_Currencies::SUPPORTED ) ) );
		}
		if ( isset( $in['va_provider'] ) ) {
			$out['va_provider'] = 'palmpay' === $in['va_provider'] ? 'palmpay' : 'bloc';
		}
		if ( isset( $in['va_expiry_seconds'] ) ) {
			$out['va_expiry_seconds'] = max( 1800, min( 86400, (int) $in['va_expiry_seconds'] ) );
		}
		if ( isset( $in['usdt_rates'] ) ) {
			$out['usdt_rates'] = sanitize_textarea_field( $in['usdt_rates'] );
		}
		if ( isset( $in['fee_bearer'] ) ) {
			$out['fee_bearer'] = 'customer' === $in['fee_bearer'] ? 'customer' : 'merchant';
		}
		if ( isset( $in['business_name'] ) ) {
			$out['business_name'] = sanitize_text_field( $in['business_name'] );
		}
		if ( isset( $in['success_page_id'] ) ) {
			$page                   = absint( $in['success_page_id'] );
			$out['success_page_id'] = $page && 'page' === get_post_type( $page ) ? $page : 0;
		}
		if ( isset( $in['logging'] ) && in_array( $in['logging'], array( 'full', 'private', 'off' ), true ) ) {
			$out['logging'] = $in['logging'];
		}
		if ( isset( $in['debug'] ) ) {
			$out['debug'] = empty( $in['debug'] ) ? 0 : 1;
		}
		if ( isset( $in['dashboard_slug'] ) ) {
			$slug = sanitize_title( $in['dashboard_slug'] );
			if ( $slug !== Cray_Dashboard::slug() ) {
				$problem = Cray_Dashboard::slug_problem( $slug );
				if ( '' === $problem ) {
					$out['dashboard_slug'] = $slug;
				} else {
					/* translators: %s: reason */
					$notes[] = sprintf( __( 'The dashboard address was not changed: %s', 'cray-payments' ), $problem );
					$type    = 'error' === $type ? $type : 'warning';
				}
			}
		}

		Cray_Settings::update( $out );

		$env = Cray_Settings::environment();
		/* translators: %s: environment name */
		$message = sprintf( __( 'Settings saved. Payments use the %s environment.', 'cray-payments' ), Cray_Admin::env_label( $env ) );
		if ( ! Cray_Settings::is_configured( $env ) ) {
			$message .= ' ' . __( 'Its API key is not set yet, so the payment form and checkout stay hidden until it is.', 'cray-payments' );
			$type     = 'error' === $type ? $type : 'warning';
		}
		if ( $notes ) {
			$message .= ' ' . implode( ' ', $notes );
		}
		return self::result( $type, $message, array( 'changed' => array_keys( $out ) ) );
	}

	/**
	 * Saves the payment form keys present in $in: look, amount settings and texts.
	 * Missing keys keep their saved values. In texts, an empty value means "default".
	 */
	public static function apply_form( array $in ) {
		$look   = array_merge( Cray_Appearance::saved(), array_intersect_key( $in, Cray_Appearance::defaults() ) );
		$form   = array_merge( Cray_Form_Config::saved(), array_intersect_key( $in, Cray_Form_Config::defaults() ) );
		// Saved presets are "1000.00,5000.00" per currency; sanitize() accepts that too.
		$values = Cray_Appearance::sanitize( $look ) + Cray_Form_Config::sanitize( $form );
		$type   = 'success';
		$msg    = __( 'Payment form saved. Every page with [cray_payment_form] now uses it.', 'cray-payments' );

		if ( isset( $in['texts'] ) && is_array( $in['texts'] ) ) {
			$old    = Cray_Settings::get( 'texts' );
			$old    = is_array( $old ) ? $old : array();
			$merged = array_merge( $old, $in['texts'] );
			list( $texts, $rejected ) = Cray_Texts::sanitize( $merged );
			if ( $rejected ) {
				// A rejected text keeps its previously saved value rather than silently reverting.
				foreach ( Cray_Texts::groups() as $group ) {
					foreach ( $group['fields'] as $key => $field ) {
						if ( in_array( $field[0], $rejected, true ) && isset( $old[ $key ] ) ) {
							$texts[ $key ] = $old[ $key ];
						}
					}
				}
				$type = 'warning';
				/* translators: %s: list of text field names */
				$msg = sprintf( __( 'Payment form saved, except: %s. Those texts must keep their %%s exactly once (it is replaced by an amount, phone number or network), and no other %% sign.', 'cray-payments' ), implode( ', ', $rejected ) );
			}
			$values['texts'] = $texts;
		}
		Cray_Settings::update( $values );
		return self::result( $type, $msg );
	}

	public static function hint_for( Cray_Api_Exception $e ) {
		switch ( $e->error_code ) {
			case 'SIGNATURE_REQUIRED':
				return __( 'This environment requires request signing: turn on request signing and add the signing key.', 'cray-payments' );
			case 'SIGNATURE_INVALID':
				return __( 'Check the key ID and that the private key matches the public key registered in the dashboard.', 'cray-payments' );
			case 'SIGNING_KEY_NOT_FOUND':
				return __( 'The key is pending, revoked, or belongs to the other environment.', 'cray-payments' );
			case 'SIGNATURE_EXPIRED':
				return __( 'The server clock is off by more than five minutes. Sync it with NTP.', 'cray-payments' );
			case 'SCOPE_DENIED':
				return __( 'Use an API key with the collection scope.', 'cray-payments' );
		}
		if ( 404 === $e->http_status ) {
			return __( 'The route was not found: check the base URL (it must include any path prefix such as /api).', 'cray-payments' );
		}
		if ( 401 === $e->http_status ) {
			return __( 'Check the API key and that it belongs to this environment (Test keys only work on Test).', 'cray-payments' );
		}
		if ( 403 === $e->http_status ) {
			return __( 'If IP whitelisting is on, add this server\'s IP in the Cray dashboard (Settings → Security).', 'cray-payments' );
		}
		return '';
	}

	public static function test_connection( $env ) {
		$label = Cray_Admin::env_label( $env );
		if ( ! Cray_Settings::is_configured( $env ) ) {
			/* translators: %s: environment */
			return self::result( 'error', sprintf( __( '%s has no API key saved yet.', 'cray-payments' ), $label ) );
		}
		try {
			$resp     = Cray_Client::for_env( $env )->balance();
			$balances = array();
			$wallets  = isset( $resp['data']['accounts'] ) && is_array( $resp['data']['accounts'] ) ? $resp['data']['accounts'] : ( isset( $resp['data'] ) && is_array( $resp['data'] ) ? $resp['data'] : array() );
			foreach ( $wallets as $wallet ) {
				if ( is_array( $wallet ) && isset( $wallet['currency'] ) ) {
					$balances[] = $wallet['currency'] . ' ' . ( isset( $wallet['available_balance'] ) ? $wallet['available_balance'] : '' );
				}
			}
			/* translators: 1: environment, 2: base URL, 3: wallet balances */
			return self::result( 'success', sprintf( __( '%1$s connected (%2$s). Wallets: %3$s', 'cray-payments' ), $label, Cray_Settings::base_url( $env ), $balances ? implode( ', ', array_unique( $balances ) ) : '—' ), array( 'ok' => true ) );
		} catch ( Cray_Api_Exception $e ) {
			/* translators: 1: environment, 2: HTTP status, 3: Cray error code, 4: message, 5: hint */
			return self::result( 'error', trim( sprintf( __( '%1$s connection failed (HTTP %2$s %3$s): %4$s %5$s', 'cray-payments' ), $label, $e->http_status ? (int) $e->http_status : '—', $e->error_code, $e->getMessage(), self::hint_for( $e ) ) ), array( 'ok' => false ) );
		}
	}

	public static function load_subaccounts( $env ) {
		$label = Cray_Admin::env_label( $env );
		if ( ! Cray_Settings::is_configured( $env ) ) {
			/* translators: %s: environment */
			return self::result( 'error', sprintf( __( '%s has no API key saved yet.', 'cray-payments' ), $label ) );
		}
		try {
			$resp = Cray_Client::for_env( $env )->subaccounts();
			$list = array();
			if ( isset( $resp['data'] ) && is_array( $resp['data'] ) ) {
				foreach ( $resp['data'] as $sub ) {
					if ( is_array( $sub ) && ! empty( $sub['subaccount_token'] ) ) {
						$list[] = array(
							'token' => (string) $sub['subaccount_token'],
							'name'  => isset( $sub['company_name'] ) ? (string) $sub['company_name'] : '',
							'email' => isset( $sub['company_email'] ) ? (string) $sub['company_email'] : '',
						);
					}
				}
			}
			Cray_Settings::save_subaccounts( $env, $list );
			if ( 1 === count( $list ) && '' === (string) Cray_Settings::get_for( $env, 'subaccount_token' ) ) {
				Cray_Settings::update( array( $env . '_subaccount_token' => $list[0]['token'] ) );
			}
			if ( empty( $list ) ) {
				/* translators: %s: environment */
				return self::result( 'warning', sprintf( __( '%s has no subaccounts, so card payments cannot be offered there. Create a subaccount in the Cray dashboard, then load again.', 'cray-payments' ), $label ) );
			}
			/* translators: 1: number of subaccounts, 2: environment */
			return self::result( 'success', sprintf( _n( 'Found %1$d subaccount in %2$s.', 'Found %1$d subaccounts in %2$s.', count( $list ), 'cray-payments' ), count( $list ), $label ) );
		} catch ( Cray_Api_Exception $e ) {
			return self::result( 'error', trim( __( 'Could not load subaccounts:', 'cray-payments' ) . ' ' . $e->getMessage() . ' ' . self::hint_for( $e ) ) );
		}
	}

	public static function request_usdt( $env ) {
		try {
			$wallet = Cray_Payment_Service::generate_usdt_wallet( $env );
			/* translators: 1: environment, 2: network, 3: address */
			return self::result( 'success', sprintf( __( '%1$s USDT address on %2$s: %3$s', 'cray-payments' ), Cray_Admin::env_label( $env ), $wallet['network_label'], $wallet['address'] ) );
		} catch ( Cray_Api_Exception $e ) {
			return self::result( 'error', trim( __( 'Cray could not create the USDT address:', 'cray-payments' ) . ' ' . $e->getMessage() . ' ' . self::hint_for( $e ) ) );
		} catch ( Cray_Payment_Exception $e ) {
			return self::result( 'error', $e->getMessage() );
		}
	}

	public static function forget_usdt( $env ) {
		$wallet = Cray_Settings::usdt_wallet( $env );
		if ( $wallet ) {
			// Keep a record so old deposits can still be traced.
			$history   = (array) get_option( 'cray_payments_usdt_wallet_history', array() );
			$history[] = array_merge( $wallet, array( 'env' => $env, 'removed_at' => gmdate( 'c' ) ) );
			update_option( 'cray_payments_usdt_wallet_history', $history, false );
			Cray_Settings::save_usdt_wallet( $env, null );
		}
		/* translators: %s: environment */
		return self::result( 'warning', sprintf( __( '%s USDT address removed from the plugin. It still exists in Cray; deposits to it will no longer be matched here.', 'cray-payments' ), Cray_Admin::env_label( $env ) ) );
	}
}
