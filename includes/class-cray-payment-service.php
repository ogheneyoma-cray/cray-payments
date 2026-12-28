<?php
/**
 * Starts payments with Cray and confirms their outcome.
 *
 * Trust model: nothing is marked paid on the strength of a webhook, a browser
 * redirect or a query parameter. Each of those only triggers confirm(), which
 * asks Cray for the transaction's status and checks the amount and currency
 * against what was stored when the payment started.
 *
 * Bank transfers need one more thing: Cray cannot find a deposit by our reference, so its
 * signed webhook (or an admin with the transaction ID) says which deposit paid which account.
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Payment_Exception extends Exception {}

class Cray_Payment_Service {

	/** How long a pending attempt is checked before it is marked expired. */
	const PENDING_WINDOWS = array(
		'card'          => DAY_IN_SECONDS,
		'mobile_money'  => 2 * HOUR_IN_SECONDS,
		'bank_transfer' => 0, // Uses the account's own expires_at.
		'usdt'          => DAY_IN_SECONDS,
	);

	/** How many of the lowest free cent offsets a USDT amount is picked from. */
	const USDT_CENT_CHOICES = 20;

	/** How long Cray's query endpoint may lag a webhook before "not found" is believed. */
	const NOT_FOUND_GRACE = 10 * MINUTE_IN_SECONDS;

	/** How long Cray may take to confirm a deposit its signed webhook reported, before a person must look. */
	const DEPOSIT_GRACE = HOUR_IN_SECONDS;

	/** Clock difference allowed between this site and Cray when comparing times. */
	const CLOCK_TOLERANCE = 5 * MINUTE_IN_SECONDS;

	/** @var Cray_Client Client for the active environment (new payments). */
	private $client;

	/** @var bool True when a client was injected (tests): used for every environment. */
	private $injected;

	/** @var Cray_Client[] Clients per environment, for status checks. */
	private $env_clients = array();

	public function __construct( $client = null ) {
		$this->injected = (bool) $client;
		$this->client   = $client ? $client : Cray_Client::from_settings();
	}

	/** A payment is always checked in the environment it was created in, even after a switch. */
	private function client_for( array $txn ) {
		$env = isset( $txn['environment'] ) && in_array( $txn['environment'], Cray_Settings::ENVIRONMENTS, true ) ? $txn['environment'] : Cray_Settings::environment();
		if ( $this->injected || Cray_Settings::environment() === $env ) {
			return $this->client;
		}
		if ( ! isset( $this->env_clients[ $env ] ) ) {
			$this->env_clients[ $env ] = Cray_Client::for_env( $env );
		}
		return $this->env_clients[ $env ];
	}

	// =============================================================== starting

	/**
	 * Start a payment attempt.
	 *
	 * @param array $args {
	 *     @type string $method         card|bank_transfer|mobile_money|usdt
	 *     @type string $amount         Amount in major units of $currency.
	 *     @type string $currency       ISO code.
	 *     @type string $email          Customer email.
	 *     @type string $name           Customer full name.
	 *     @type string $phone          Customer phone (mobile money).
	 *     @type string $momo_provider  Mobile money provider.
	 *     @type string $momo_country   Mobile money country (XOF / XAF only).
	 *     @type string $description    Shown to the customer and sent as narration.
	 *     @type string $return_url     Where Cray sends the customer back to (token appended).
	 *     @type string $source         form|woocommerce
	 *     @type int    $order_id       WooCommerce order id, if any.
	 * }
	 * @return array Transaction row, with instructions describing what the customer does next.
	 * @throws Cray_Payment_Exception With a message that is safe to show the customer.
	 */
	public function start( array $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'method'        => '',
				'amount'        => '0',
				'currency'      => '',
				'email'         => '',
				'name'          => '',
				'phone'         => '',
				'momo_provider' => '',
				'momo_country'  => '',
				'description'   => '',
				'return_url'    => home_url( '/' ),
				'source'        => 'form',
				'order_id'      => 0,
			)
		);

		if ( ! Cray_Settings::is_configured() ) {
			throw new Cray_Payment_Exception( __( 'Payments are not available right now. Please try again later.', 'cray-payments' ) );
		}

		$method   = sanitize_key( $args['method'] );
		$currency = strtoupper( sanitize_text_field( $args['currency'] ) );
		$email    = sanitize_email( $args['email'] );
		$name     = trim( sanitize_text_field( $args['name'] ) );

		if ( ! in_array( $currency, Cray_Currencies::SUPPORTED, true ) ) {
			/* translators: %s: currency code */
			throw new Cray_Payment_Exception( sprintf( __( '%s payments are not supported.', 'cray-payments' ), $currency ) );
		}
		if ( ! in_array( $method, Cray_Currencies::methods_for( $currency ), true ) ) {
			throw new Cray_Payment_Exception( __( 'That payment method is not available for this currency.', 'cray-payments' ) );
		}
		if ( ! is_email( $email ) ) {
			throw new Cray_Payment_Exception( __( 'Please enter a valid email address.', 'cray-payments' ) );
		}
		if ( '' === $name ) {
			throw new Cray_Payment_Exception( __( 'Please enter your name.', 'cray-payments' ) );
		}

		$amount = Cray_Currencies::normalize_amount( $args['amount'], $currency );
		if ( (float) $amount <= 0 ) {
			throw new Cray_Payment_Exception( __( 'Please enter an amount greater than zero.', 'cray-payments' ) );
		}
		$minimum = Cray_Currencies::minimum( $method, $currency, $args['momo_provider'] );
		if ( $minimum > 0 && (float) $amount < $minimum ) {
			/* translators: 1: minimum amount, 2: currency */
			throw new Cray_Payment_Exception( sprintf( __( 'The minimum for this payment method is %1$s %2$s.', 'cray-payments' ), $minimum, $currency ) );
		}

		$txn = Cray_Transactions::create(
			array(
				'method'         => $method,
				'amount'         => $amount,
				'currency'       => $currency,
				'pay_amount'     => $amount,
				'pay_currency'   => $currency,
				'source'         => sanitize_key( $args['source'] ),
				'order_id'       => (int) $args['order_id'],
				'customer_name'  => substr( $name, 0, 190 ),
				'customer_email' => $email,
				'customer_phone' => substr( sanitize_text_field( $args['phone'] ), 0, 32 ),
				'description'    => substr( sanitize_text_field( $args['description'] ), 0, 255 ),
				'meta'           => array( 'return_url' => esc_url_raw( $args['return_url'] ) ),
			)
		);
		if ( ! $txn ) {
			throw new Cray_Payment_Exception( __( 'Could not start the payment. Please try again.', 'cray-payments' ) );
		}

		$callback = $this->callback_url( $txn );

		try {
			switch ( $method ) {
				case 'card':
					$this->start_card( $txn, $callback );
					break;
				case 'bank_transfer':
					$this->start_bank_transfer( $txn, $callback );
					break;
				case 'mobile_money':
					$this->start_mobile_money( $txn, $args, $callback );
					break;
				case 'eft':
					$this->start_eft( $txn, $callback );
					break;
				case 'usdt':
					$this->start_usdt( $txn );
					break;
			}
		} catch ( Cray_Api_Exception $e ) {
			Cray_Transactions::transition( $txn['id'], Cray_Transactions::STATUS_FAILED, array( Cray_Transactions::STATUS_PENDING ), $e->getMessage() );
			Cray_Logger::error( 'Could not start payment', array( 'reference' => $txn['reference'], 'method' => $method, 'error' => $e->getMessage(), 'code' => $e->error_code ) );
			throw new Cray_Payment_Exception( $this->customer_message( $e ) );
		} catch ( Cray_Payment_Exception $e ) {
			Cray_Transactions::transition( $txn['id'], Cray_Transactions::STATUS_FAILED, array( Cray_Transactions::STATUS_PENDING ), $e->getMessage() );
			throw $e;
		}

		return Cray_Transactions::get( $txn['id'] );
	}

	/** The URL Cray returns the customer to: the caller's page plus our token. */
	public function callback_url( array $txn ) {
		$base = isset( $txn['meta']['return_url'] ) && $txn['meta']['return_url'] ? $txn['meta']['return_url'] : home_url( '/' );
		return add_query_arg( 'cray_txn', $txn['public_token'], $base );
	}

	/** Errors from Cray about input are worth showing; auth/config errors are not. */
	private function customer_message( Cray_Api_Exception $e ) {
		// Account set-up problems on Cray's side (e.g. "no active URL-compatible channel found
		// for KES/collection") mean nothing to a payer: say the method is unavailable instead.
		if ( preg_match( '/\b(channel|not enabled|not configured|not activated|no active|feature not available)\b/i', $e->getMessage() ) || 404 === $e->http_status ) {
			return __( 'This payment method is not available for this currency right now. Please choose another method.', 'cray-payments' );
		}
		if ( in_array( $e->http_status, array( 400, 422 ), true ) || ( 200 === $e->http_status && '' !== $e->getMessage() ) ) {
			return $e->getMessage();
		}
		return __( 'The payment provider could not start this payment. Please try again or choose another method.', 'cray-payments' );
	}

	private function narration( array $txn ) {
		if ( '' !== $txn['description'] ) {
			return $txn['description'];
		}
		/* translators: %s: site name */
		return sprintf( __( 'Payment to %s', 'cray-payments' ), Cray_Settings::get( 'business_name' ) );
	}

	/** A redirect target from Cray: an absolute http(s) URL with a host. */
	private static function is_redirect_url( $url ) {
		if ( ! is_string( $url ) || '' === $url || false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return false;
		}
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		return in_array( $scheme, array( 'https', 'http' ), true ) && '' !== (string) wp_parse_url( $url, PHP_URL_HOST );
	}

	/** JSON number for endpoints that take a numeric amount. */
	private function numeric_amount( $amount, $currency ) {
		return 0 === Cray_Currencies::decimals( $currency ) ? (int) $amount : (float) $amount;
	}

	private function start_card( array $txn, $callback ) {
		$body = array(
			'amount'               => $this->numeric_amount( $txn['amount'], $txn['currency'] ),
			'currency'             => $txn['currency'],
			'token'                => (string) Cray_Settings::get( 'subaccount_token' ),
			'reference'            => $txn['reference'],
			'defaultPaymentMethod' => 'card',
			'paymentMethods'       => array( 'card' ),
			'feeBearer'            => 'customer' === Cray_Settings::get( 'fee_bearer' ) ? 'customer' : 'merchant',
			'narration'            => $this->narration( $txn ),
			'callback_url'         => $callback,
			'customer'             => array(
				'name'  => $txn['customer_name'],
				'email' => $txn['customer_email'],
			),
			'metadata'             => array_filter(
				array(
					'source'   => $txn['source'],
					'order_id' => $txn['order_id'] ? (string) $txn['order_id'] : '',
				)
			),
		);

		$resp = $this->client->checkout_initialize( $body );
		$link = isset( $resp['data']['link'] ) ? (string) $resp['data']['link'] : '';
		if ( '' === $link || ! self::is_redirect_url( $link ) ) {
			throw new Cray_Payment_Exception( __( 'The payment page could not be created. Please try again.', 'cray-payments' ) );
		}

		Cray_Transactions::update(
			$txn['id'],
			array(
				'instructions' => array(
					'type'         => 'redirect',
					'redirect_url' => $link,
				),
				'meta'         => array_merge( $txn['meta'], array( 'pay_code' => isset( $resp['data']['payCode'] ) ? (string) $resp['data']['payCode'] : '' ) ),
			)
		);
	}

	private function start_bank_transfer( array $txn, $callback ) {
		$provider = 'palmpay' === Cray_Settings::get( 'va_provider' ) ? 'palmpay' : 'bloc';
		$name     = substr( (string) Cray_Settings::get( 'business_name' ), 0, 190 );

		if ( 'palmpay' === $provider ) {
			$expiry = max( 1800, min( 86400, (int) Cray_Settings::get( 'va_expiry_seconds' ) ) );
			$body   = array(
				'provider'             => 'palmpay',
				'currency'             => 'NGN',
				'account_type'         => 'onetime',
				'reference'            => $txn['reference'],
				'amount'               => number_format( (float) $txn['amount'], 2, '.', '' ),
				'account_name'         => $name,
				'customer_email'       => $txn['customer_email'],
				'return_url'           => $callback,
				'order_expire_seconds' => $expiry,
			);
		} else {
			$body = array(
				'account_type'   => 'onetime',
				'currency'       => 'NGN',
				'provider'       => 'Bloc',
				'amount'         => (float) $txn['amount'],
				'account_name'   => $name,
				'reference'      => $txn['reference'],
				'customer_email' => $txn['customer_email'],
			);
		}

		// A timeout is retried once with the same reference: Cray treats it as the same request.
		try {
			$resp = $this->client->create_virtual_account( $body );
		} catch ( Cray_Api_Exception $e ) {
			if ( 0 !== $e->http_status ) {
				throw $e;
			}
			$resp = $this->client->create_virtual_account( $body );
		}

		$data   = isset( $resp['data'] ) && is_array( $resp['data'] ) ? $resp['data'] : array();
		$number = isset( $data['account_number'] ) ? trim( (string) $data['account_number'] ) : '';
		if ( '' === $number ) {
			// An HTTP success does not guarantee the account is ready; never ask for a transfer without one.
			throw new Cray_Payment_Exception( __( 'A bank account could not be created for this payment. Please try again.', 'cray-payments' ) );
		}

		$expires_at = null;
		if ( ! empty( $data['expires_at'] ) ) {
			$ts = strtotime( (string) $data['expires_at'] );
			if ( $ts ) {
				$expires_at = gmdate( 'Y-m-d H:i:s', $ts );
			}
		} elseif ( ! empty( $data['expires_at_unix'] ) ) {
			$expires_at = gmdate( 'Y-m-d H:i:s', (int) $data['expires_at_unix'] );
		}

		Cray_Transactions::update(
			$txn['id'],
			array(
				'provider'     => $provider,
				'pay_to'       => $number,
				'expires_at'   => $expires_at,
				'instructions' => array(
					'type'           => 'bank_transfer',
					'bank'           => isset( $data['bank'] ) ? (string) $data['bank'] : '',
					'account_number' => $number,
					// Always show the name Cray returns: it can carry a prefix.
					'account_name'   => isset( $data['account_name'] ) ? (string) $data['account_name'] : '',
					'amount'         => $txn['amount'],
					'currency'       => 'NGN',
					'expires_at'     => $expires_at ? gmdate( 'c', strtotime( $expires_at . ' UTC' ) ) : '',
				),
			)
		);
	}

	private function start_mobile_money( array $txn, array $args, $callback ) {
		$currency = $txn['currency'];
		$country  = strtolower( trim( sanitize_text_field( $args['momo_country'] ) ) );
		$provider = trim( sanitize_text_field( $args['momo_provider'] ) );
		$phone    = Cray_Currencies::normalize_phone( $args['phone'] );

		if ( '' === $phone ) {
			throw new Cray_Payment_Exception( __( 'Enter the mobile money number in international format, digits only (for example 233201234567).', 'cray-payments' ) );
		}

		$countries = Cray_Currencies::momo_countries_for( $currency );
		if ( ! empty( $countries ) ) {
			if ( 'XAF' === $currency ) {
				$country = 'cameroon';
			}
			if ( ! isset( $countries[ $country ] ) ) {
				throw new Cray_Payment_Exception( __( 'Please choose your country.', 'cray-payments' ) );
			}
		} else {
			// Cray rejects `country` outside XOF/XAF.
			$country = '';
		}

		$providers = Cray_Currencies::momo_providers_for( $currency, $country );
		if ( ! isset( $providers[ $provider ] ) ) {
			throw new Cray_Payment_Exception( __( 'Please choose your mobile money provider.', 'cray-payments' ) );
		}

		$name_parts = preg_split( '/\s+/', $txn['customer_name'], 2 );
		$first      = $name_parts[0];
		$last       = isset( $name_parts[1] ) && '' !== $name_parts[1] ? $name_parts[1] : $name_parts[0];

		$body = array(
			'customer_reference' => $txn['reference'],
			'amount'             => $txn['amount'],
			'currency'           => $currency,
			'phone_no'           => $phone,
			'payment_provider'   => $provider,
			'firstname'          => $first,
			'lastname'           => $last,
			'return_url'         => $callback,
			'callback_url'       => $callback,
		);
		if ( '' !== $country ) {
			$body['country'] = $country;
		}
		if ( 'opay' === $provider ) {
			$body['display_name'] = substr( (string) Cray_Settings::get( 'business_name' ), 0, 60 );
		}

		$resp     = $this->client->momo_initiate( $body );
		$data     = isset( $resp['data'] ) && is_array( $resp['data'] ) ? $resp['data'] : array();
		$redirect = isset( $data['redirect_url'] ) && is_string( $data['redirect_url'] ) && self::is_redirect_url( $data['redirect_url'] ) ? $data['redirect_url'] : '';

		$instructions = array(
			'type'     => '' !== $redirect ? 'redirect' : 'mobile_money_prompt',
			'provider' => $providers[ $provider ],
			'phone'    => $phone,
		);
		if ( '' !== $redirect ) {
			$instructions['redirect_url'] = $redirect;
		}
		if ( ! empty( $data['other_urls'] ) && is_array( $data['other_urls'] ) ) {
			$instructions['other_urls'] = array_filter( array_map( 'esc_url_raw', $data['other_urls'] ) );
		}

		Cray_Transactions::update(
			$txn['id'],
			array(
				'provider'       => $provider,
				'customer_phone' => $phone,
				'instructions'   => $instructions,
				'meta'           => array_merge(
					$txn['meta'],
					array(
						'country'         => $country,
						'cray_reference'  => isset( $data['reference'] ) ? (string) $data['reference'] : '',
					)
				),
			)
		);
	}

	/**
	 * South African EFT: Cray returns a bank page (Ozow) where the payer logs in to
	 * their own bank and approves the payment; they then come back to $callback.
	 */
	private function start_eft( array $txn, $callback ) {
		$parts = preg_split( '/\s+/', trim( $txn['customer_name'] ), 2 );
		$body  = array_filter(
			array(
				'customer_reference' => $txn['reference'],
				'amount'             => $this->numeric_amount( $txn['amount'], $txn['currency'] ),
				'currency'           => $txn['currency'],
				'email'              => $txn['customer_email'],
				'firstname'          => isset( $parts[0] ) ? $parts[0] : '',
				'lastname'           => isset( $parts[1] ) ? $parts[1] : '',
				'return_url'         => $callback,
				'callback_url'       => $callback,
				'display_name'       => substr( (string) Cray_Settings::get( 'business_name' ), 0, 60 ),
			),
			'strlen'
		);

		$resp     = $this->client->eft_initiate( $body );
		$data     = isset( $resp['data'] ) && is_array( $resp['data'] ) ? $resp['data'] : array();
		$redirect = isset( $data['redirect_url'] ) && is_string( $data['redirect_url'] ) && self::is_redirect_url( $data['redirect_url'] ) ? $data['redirect_url'] : '';
		if ( '' === $redirect ) {
			throw new Cray_Payment_Exception( __( 'The bank payment page could not be created. Please try again.', 'cray-payments' ) );
		}

		Cray_Transactions::update(
			$txn['id'],
			array(
				'provider'     => isset( $data['payment_provider'] ) && is_string( $data['payment_provider'] ) ? sanitize_key( $data['payment_provider'] ) : '',
				'instructions' => array(
					'type'         => 'redirect',
					'redirect_url' => $redirect,
				),
				'meta'         => array_merge( $txn['meta'], array( 'cray_reference' => isset( $data['reference'] ) ? (string) $data['reference'] : '' ) ),
			)
		);
	}

	/**
	 * USDT goes to the site's one permanent address (generated by the admin).
	 * Many payers share it, so each attempt gets a USDT amount no other open
	 * attempt has (a few cents above the price); the deposit amount then tells
	 * the attempts apart.
	 */
	private function start_usdt( array $txn ) {
		$env    = $txn['environment'];
		$wallet = Cray_Settings::usdt_wallet( $env );
		if ( ! $wallet ) {
			throw new Cray_Payment_Exception( __( 'USDT payments are not available right now.', 'cray-payments' ) );
		}
		$base = Cray_Currencies::usdt_amount( $txn['amount'], $txn['currency'] );
		if ( null === $base || (float) $base <= 0 ) {
			throw new Cray_Payment_Exception( __( 'USDT is not available for this currency.', 'cray-payments' ) );
		}

		$taken = array();
		foreach ( Cray_Transactions::recent_usdt_amounts( $env, $wallet['address'] ) as $amount ) {
			$taken[ number_format( (float) $amount, 2, '.', '' ) ] = true;
		}
		unset( $taken[ number_format( (float) $txn['pay_amount'], 2, '.', '' ) ] ); // This attempt's own row, if it already has one.
		// The payer sends the base plus a few extra cents (1-99), random among the lowest
		// free offsets so it stays small. Never 0: the bare base amount is what anyone
		// would type, so it could not tell payers apart. Amounts asked in the last two
		// days stay reserved even after their attempt expired, since a late transfer
		// must not be credited to someone else.
		$free = array();
		for ( $cents = 1; $cents < 100 && count( $free ) < self::USDT_CENT_CHOICES; $cents++ ) {
			$candidate = number_format( ( round( (float) $base * 100 ) + $cents ) / 100, 2, '.', '' );
			if ( ! isset( $taken[ $candidate ] ) ) {
				$free[] = $candidate;
			}
		}
		$usdt = $free ? $free[ wp_rand( 0, count( $free ) - 1 ) ] : null;
		if ( null === $usdt ) {
			throw new Cray_Payment_Exception( __( 'Too many USDT payments are open right now. Please try again in a few minutes or choose another method.', 'cray-payments' ) );
		}

		Cray_Transactions::update(
			$txn['id'],
			array(
				'pay_amount'   => $usdt,
				'pay_currency' => 'USDT',
				'provider'     => substr( $wallet['asset_id'], 0, 40 ),
				'pay_to'       => $wallet['address'],
				'instructions' => array(
					'type'    => 'crypto',
					'asset'   => 'USDT',
					'network' => $wallet['network_label'],
					'address' => $wallet['address'],
					'amount'  => $usdt,
				),
			)
		);
	}

	/**
	 * Create the site's permanent USDT deposit address in Cray for an
	 * environment, on the network chosen for it. Never replaces an existing one.
	 *
	 * @return array The stored wallet.
	 * @throws Cray_Payment_Exception|Cray_Api_Exception On failure.
	 */
	public static function generate_usdt_wallet( $env, $client = null ) {
		$existing = Cray_Settings::usdt_wallet( $env );
		if ( $existing ) {
			return $existing;
		}
		$client  = $client ? $client : Cray_Client::for_env( $env );
		$network = Cray_Settings::usdt_network( $env );
		$asset   = self::find_usdt_asset( $client, $network );
		if ( ! $asset ) {
			$labels = Cray_Settings::usdt_networks();
			/* translators: %s: network name */
			throw new Cray_Payment_Exception( sprintf( __( 'Cray does not offer USDT on %s for this account. Pick another network and try again.', 'cray-payments' ), $labels[ $network ]['label'] ) );
		}

		$host       = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		$vault_name = substr( 'wp-' . $host . '-' . $env . '-' . strtolower( wp_generate_password( 6, false, false ) ), 0, 64 );
		$resp       = $client->crypto_create_vault( $vault_name, $asset['id'] );
		$data       = isset( $resp['data'] ) && is_array( $resp['data'] ) ? $resp['data'] : $resp;
		$address    = self::first_string( $data, array( 'address', 'depositAddress', 'deposit_address' ) );
		if ( '' === $address ) {
			throw new Cray_Payment_Exception( __( 'Cray did not return a deposit address. Please try again.', 'cray-payments' ) );
		}

		$wallet = array(
			'address'       => $address,
			'asset_id'      => $asset['id'],
			'network'       => $network,
			'network_label' => $asset['network'],
			'vault_name'    => self::first_string( $data, array( 'vaultName', 'vault_name' ) ) ?: $vault_name,
			'status'        => self::first_string( $data, array( 'status' ) ),
			'created_at'    => gmdate( 'c' ),
		);
		Cray_Settings::save_usdt_wallet( $env, $wallet );
		return $wallet;
	}

	/**
	 * USDT on a network from Cray's supported-assets list. Asset ids must never
	 * be hard-coded.
	 *
	 * @return array{id:string,network:string}|null
	 */
	public static function find_usdt_asset( Cray_Client $client, $wanted ) {
		$networks = Cray_Settings::usdt_networks();
		if ( ! isset( $networks[ $wanted ] ) ) {
			return null;
		}
		$resp = $client->crypto_supported_assets();
		$list = array();
		if ( isset( $resp['data'] ) && is_array( $resp['data'] ) ) {
			$list = isset( $resp['data']['data'] ) && is_array( $resp['data']['data'] ) ? $resp['data']['data'] : $resp['data'];
		}
		foreach ( $list as $asset ) {
			if ( ! is_array( $asset ) ) {
				continue;
			}
			$id     = self::first_string( $asset, array( 'assetId', 'asset_id', 'id' ) );
			$symbol = strtoupper( self::first_string( $asset, array( 'symbol', 'ticker', 'code' ) ) );
			// Every field that may name the chain, plus the id itself (e.g. TRX_USDT_S2UZ, USDT_BSC_TEST).
			$haystack = strtoupper( $id . ' ' . self::first_string( $asset, array( 'network' ) ) . ' ' . self::first_string( $asset, array( 'networkProtocol' ) ) . ' ' . self::first_string( $asset, array( 'blockchain' ) ) . ' ' . self::first_string( $asset, array( 'chainType', 'chain_type' ) ) . ' ' . self::first_string( $asset, array( 'type' ) ) );
			$is_usdt  = 'USDT' === $symbol || false !== strpos( strtoupper( $id ), 'USDT' );
			if ( '' === $id || ! $is_usdt ) {
				continue;
			}
			foreach ( $networks[ $wanted ]['match'] as $needle ) {
				if ( false !== strpos( $haystack, $needle ) ) {
					return array(
						'id'      => $id,
						'network' => $networks[ $wanted ]['label'],
					);
				}
			}
		}
		return null;
	}

	/**
	 * A deposit into a permanent USDT address, reported by a verified webhook.
	 * Confirmed with Cray, then credited to the single open attempt with that
	 * exact amount. Zero or several matches are recorded for review, never guessed.
	 *
	 * @param string $env      Environment the address belongs to.
	 * @param array  $data     Webhook `data`.
	 * @param bool   $verified Webhook signature verified.
	 * @return string Outcome for the webhook response / logs.
	 */
	public function handle_usdt_deposit( $env, array $data, $verified ) {
		if ( ! $verified ) {
			Cray_Logger::warning( 'Unsigned or unverified USDT deposit webhook ignored. Check this environment API key: Cray signs webhooks with it.', array( 'env' => $env ) );
			return 'unverified';
		}
		$wallet = Cray_Settings::usdt_wallet( $env );
		$cref   = self::first_string( $data, array( 'customer_reference' ) );
		$tref   = self::first_string( $data, array( 'transaction_reference' ) );
		if ( ! $wallet || '' === $cref || '' === $tref ) {
			return 'missing_reference';
		}
		if ( Cray_Transactions::get_by_provider_reference( $tref ) ) {
			return 'duplicate';
		}

		try {
			$client = $this->injected ? $this->client : Cray_Client::for_env( $env );
			$resp   = $client->query( $cref );
		} catch ( Cray_Api_Exception $e ) {
			Cray_Logger::warning( 'USDT deposit check failed; will retry', array( 'error' => $e->getMessage() ) );
			return 'retry';
		}
		$cray = isset( $resp['data'] ) && is_array( $resp['data'] ) ? $resp['data'] : array();
		if ( 'paid' !== self::classify( isset( $cray['status'] ) ? (string) $cray['status'] : '' ) ) {
			return 'failed' === self::classify( isset( $cray['status'] ) ? (string) $cray['status'] : '' ) ? 'failed' : 'retry';
		}

		// Cray's record must carry this deposit's references and the amount the webhook reported.
		$amount      = isset( $cray['amount'] ) && is_numeric( $cray['amount'] ) ? (float) $cray['amount'] : 0.0;
		$hook_amount = isset( $data['amount'] ) && is_numeric( $data['amount'] ) ? (float) $data['amount'] : null;
		$currency    = strtoupper( self::first_string( $cray, array( 'currency' ) ) );
		$problem     = '';
		if ( self::first_string( $cray, array( 'reference', 'customer_reference' ) ) !== $cref ) {
			$problem = __( 'Cray\'s record of this deposit has a different reference.', 'cray-payments' );
		} elseif ( self::first_string( $cray, array( 'provider_reference', 'transaction_reference' ) ) !== $tref ) {
			$problem = __( 'Cray\'s record of this deposit has a different transaction reference.', 'cray-payments' );
		} elseif ( null !== $hook_amount && abs( $hook_amount - $amount ) >= 0.005 ) {
			$problem = __( 'The webhook amount does not match Cray\'s record.', 'cray-payments' );
		} elseif ( '' !== $currency && false === strpos( $currency, 'USDT' ) && strtoupper( $wallet['asset_id'] ) !== $currency ) {
			/* translators: %s: currency */
			$problem = sprintf( __( 'Expected a USDT deposit but Cray reports %s.', 'cray-payments' ), $currency );
		} elseif ( $amount <= 0 ) {
			$problem = __( 'Cray did not report the amount received.', 'cray-payments' );
		}

		$matches = array();
		if ( '' === $problem ) {
			foreach ( Cray_Transactions::pending_usdt( $env, $wallet['address'] ) as $open ) {
				if ( abs( (float) $open['pay_amount'] - $amount ) < 0.005 ) {
					$matches[] = $open;
				}
			}
			if ( 1 === count( $matches ) ) {
				$txn = $matches[0];
				Cray_Transactions::merge_meta( $txn['id'], array( 'deposit_reference' => $cref ) );
				if ( Cray_Transactions::mark_paid( $txn['id'], $tref, (string) $amount ) ) {
					Cray_Logger::info( 'USDT deposit matched', array( 'reference' => $txn['reference'] ) );
					do_action( 'cray_payments_transaction_paid', Cray_Transactions::get( $txn['id'] ) );
				}
				return 'paid';
			}
			$problem = empty( $matches )
				? __( 'USDT received, but no open payment asked for this exact amount. Match it by hand.', 'cray-payments' )
				: __( 'USDT received, but more than one open payment asked for this amount. Match it by hand.', 'cray-payments' );
		}

		$amount_str = number_format( $amount, 2, '.', '' );
		Cray_Transactions::create(
			array(
				'method'             => 'usdt',
				'status'             => Cray_Transactions::STATUS_REVIEW,
				'environment'        => $env,
				'amount'             => $amount_str,
				'currency'           => 'USDT',
				'pay_amount'         => $amount_str,
				'pay_currency'       => 'USDT',
				'amount_received'    => $amount_str,
				'pay_to'             => $wallet['address'],
				'provider'           => substr( $wallet['asset_id'], 0, 40 ),
				'provider_reference' => $tref,
				'source'             => 'usdt_deposit',
				'status_note'        => substr( $problem, 0, 255 ),
				'meta'               => array(
					'deposit_reference' => $cref,
					'candidates'        => wp_list_pluck( $matches, 'reference' ),
				),
			)
		);
		Cray_Logger::warning( 'USDT deposit needs review', array( 'problem' => $problem ) );
		return 'review';
	}

	/**
	 * Admin confirmed by hand that a USDT payment arrived (e.g. after checking
	 * the wallet in the Cray dashboard).
	 */
	public static function mark_received_manually( array $txn, $user_id ) {
		if ( 'usdt' !== $txn['method'] || ! in_array( $txn['status'], array( Cray_Transactions::STATUS_PENDING, Cray_Transactions::STATUS_REVIEW, Cray_Transactions::STATUS_EXPIRED ), true ) ) {
			return false;
		}
		/* translators: %d: user id */
		$note = sprintf( __( 'Marked as received by admin user #%d.', 'cray-payments' ), (int) $user_id );
		if ( Cray_Transactions::mark_paid( $txn['id'], $txn['provider_reference'], '' !== $txn['amount_received'] ? $txn['amount_received'] : $txn['pay_amount'], $note ) ) {
			if ( 'usdt_deposit' !== $txn['source'] ) {
				do_action( 'cray_payments_transaction_paid', Cray_Transactions::get( $txn['id'] ) );
			}
			return true;
		}
		return false;
	}

	/**
	 * A deposit into a one-time bank account, reported by a webhook whose signature
	 * verified with this payment's environment key. The deposit's IDs are kept so
	 * every later check can use them, then the deposit is confirmed with Cray.
	 *
	 * In these webhooks `customer_reference` is Cray's `reference` for the deposit and
	 * `transaction_reference` is its `provider_reference`; neither is our reference.
	 *
	 * @return array The updated row.
	 */
	public function handle_bank_deposit( array $txn, array $data ) {
		if ( in_array( $txn['status'], array( Cray_Transactions::STATUS_PAID, Cray_Transactions::STATUS_CANCELLED ), true ) ) {
			$tref = self::first_string( $data, array( 'transaction_reference' ) );
			if ( '' !== $tref && $tref !== (string) $txn['provider_reference'] ) {
				Cray_Logger::warning( 'Another deposit arrived for a payment that is already closed', array( 'reference' => $txn['reference'], 'deposit' => $tref ) );
			}
			return $txn;
		}
		$cref = self::first_string( $data, array( 'customer_reference' ) );
		$tref = self::first_string( $data, array( 'transaction_reference' ) );
		if ( '' === $cref || '' === $tref ) {
			Cray_Logger::warning( 'Bank deposit webhook without its references', array( 'reference' => $txn['reference'] ) );
			return $this->confirm( $txn );
		}
		Cray_Transactions::merge_meta(
			$txn['id'],
			array(
				'bank_deposit' => array(
					'reference'          => $cref,
					'provider_reference' => $tref,
					'amount'             => self::first_string( $data, array( 'amount' ) ),
					'linked_at'          => time(),
				),
			)
		);
		return $this->confirm( Cray_Transactions::get( $txn['id'] ) );
	}

	/**
	 * An admin says which Cray transaction paid a bank transfer, for when no webhook
	 * reached the site. Cray must confirm it. Its answer does not name the account that
	 * was paid, so matching the deposit to the account is the admin's responsibility.
	 *
	 * @return array|WP_Error The updated row, or why it was refused.
	 */
	public function confirm_by_transaction_id( array $txn, $transaction_id, $user_id ) {
		$transaction_id = trim( (string) $transaction_id );
		if ( ! self::can_link_deposit( $txn ) ) {
			return new WP_Error( 'cray_no_link', __( 'Only an unpaid bank transfer can be confirmed with a transaction ID.', 'cray-payments' ), array( 'status' => 400 ) );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{6,100}$/', $transaction_id ) ) {
			return new WP_Error( 'cray_bad_id', __( 'Enter the transaction ID exactly as your Cray dashboard shows it.', 'cray-payments' ), array( 'status' => 400 ) );
		}

		try {
			$resp = $this->client_for( $txn )->query( $transaction_id );
		} catch ( Cray_Api_Exception $e ) {
			$message = $e->is_not_found()
				? __( 'Cray has no transaction with that ID in this environment.', 'cray-payments' )
				/* translators: %s: error message */
				: sprintf( __( 'Could not check with Cray: %s', 'cray-payments' ), $e->getMessage() );
			return new WP_Error( 'cray_lookup', $message, array( 'status' => 400 ) );
		}
		$data = isset( $resp['data'] ) && is_array( $resp['data'] ) ? $resp['data'] : array();

		if ( 'paid' !== self::classify( self::first_string( $data, array( 'status' ) ) ) ) {
			return new WP_Error( 'cray_not_paid', __( 'Cray does not show that transaction as successful.', 'cray-payments' ), array( 'status' => 400 ) );
		}
		// Several IDs open the same deposit, so duplicates are found by the one Cray returns.
		$provider_ref = self::first_string( $data, array( 'provider_reference' ) );
		if ( '' === $provider_ref ) {
			return new WP_Error( 'cray_no_reference', __( 'Cray did not return a reference for that transaction, so it cannot be used.', 'cray-payments' ), array( 'status' => 400 ) );
		}
		$other = Cray_Transactions::get_by_provider_reference( $provider_ref );
		if ( $other && (int) $other['id'] !== (int) $txn['id'] ) {
			/* translators: %s: payment reference */
			return new WP_Error( 'cray_used', sprintf( __( 'That transaction is already recorded on payment %s.', 'cray-payments' ), $other['reference'] ), array( 'status' => 400 ) );
		}
		$created = strtotime( self::first_string( $data, array( 'created' ) ) );
		if ( ! $created || $created + self::CLOCK_TOLERANCE < strtotime( $txn['created_at'] . ' UTC' ) ) {
			return new WP_Error( 'cray_too_old', __( 'That transaction was made before this payment started, so it cannot be for it.', 'cray-payments' ), array( 'status' => 400 ) );
		}

		$this->apply(
			$txn,
			array(
				'outcome'            => 'paid',
				'amount'             => self::first_string( $data, array( 'amount' ) ),
				'currency'           => strtoupper( self::first_string( $data, array( 'currency' ) ) ),
				'provider_reference' => $provider_ref,
				'message'            => '',
				/* translators: %d: user id */
				'note'               => sprintf( __( 'Matched to its Cray transaction by admin user #%d.', 'cray-payments' ), (int) $user_id ),
			)
		);
		return Cray_Transactions::get( $txn['id'] );
	}

	/** Can an admin confirm this payment with a Cray transaction ID? */
	public static function can_link_deposit( array $txn ) {
		return 'bank_transfer' === $txn['method'] && ! in_array( $txn['status'], array( Cray_Transactions::STATUS_PAID, Cray_Transactions::STATUS_CANCELLED ), true );
	}

	private static function first_string( array $row, array $keys ) {
		foreach ( $keys as $key ) {
			if ( isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && '' !== trim( (string) $row[ $key ] ) ) {
				return trim( (string) $row[ $key ] );
			}
		}
		return '';
	}

	// ============================================================ confirming

	/**
	 * Ask Cray where a payment stands and apply the answer.
	 *
	 * @param array $txn Transaction row.
	 * @return array The updated row.
	 */
	public function confirm( array $txn ) {
		if ( Cray_Transactions::STATUS_PAID === $txn['status'] || Cray_Transactions::STATUS_CANCELLED === $txn['status'] ) {
			return $txn;
		}

		Cray_Transactions::touch_checked( $txn['id'] );

		try {
			$result = $this->lookup( $txn );
		} catch ( Cray_Api_Exception $e ) {
			if ( $e->is_not_found() ) {
				$result = array( 'outcome' => 'not_found' );
			} else {
				// Transient (network, 5xx, auth): leave it pending and try again later.
				Cray_Logger::warning( 'Status check failed; will retry', array( 'reference' => $txn['reference'], 'error' => $e->getMessage() ) );
				return Cray_Transactions::get( $txn['id'] );
			}
		}

		$this->apply( $txn, $result );
		return Cray_Transactions::get( $txn['id'] );
	}

	/**
	 * @return array{outcome:string,amount?:string,currency?:string,provider_reference?:string,message?:string}
	 */
	private function lookup( array $txn ) {
		$client  = $this->client_for( $txn );
		$deposit = 'bank_transfer' === $txn['method'] && ! empty( $txn['meta']['bank_deposit']['reference'] ) ? $txn['meta']['bank_deposit'] : null;
		switch ( $txn['method'] ) {
			case 'card':
				$resp = $client->checkout_query( $txn['reference'] );
				break;
			case 'mobile_money':
				$resp = $client->momo_requery( $txn['reference'] );
				break;
			case 'eft':
				$resp = $client->eft_requery( $txn['reference'] );
				break;
			case 'usdt':
				// Deposits into the shared address are credited by handle_usdt_deposit();
				// our own reference never reaches Cray, so there is nothing to query.
				if ( empty( $txn['meta']['deposit_reference'] ) ) {
					return array( 'outcome' => 'not_found' );
				}
				$resp = $client->query( (string) $txn['meta']['deposit_reference'] );
				break;
			default: // bank_transfer: Cray knows the deposit by its own reference, learnt from the signed webhook.
				$resp = $client->query( $deposit ? (string) $deposit['reference'] : $txn['reference'] );
		}

		$data = isset( $resp['data'] ) && is_array( $resp['data'] ) ? $resp['data'] : null;
		if ( null === $data ) {
			return array( 'outcome' => 'not_found' );
		}

		// The answer must be about this attempt, not another one that shares a lookup key.
		if ( in_array( $txn['method'], array( 'mobile_money', 'eft' ), true ) && ! empty( $data['customer_reference'] ) && (string) $data['customer_reference'] !== $txn['reference'] ) {
			Cray_Logger::warning( 'Requery answered for a different reference', array( 'reference' => $txn['reference'] ) );
			return array( 'outcome' => 'not_found' );
		}

		// Cray's record must be the very deposit the signed webhook described.
		if ( $deposit ) {
			$amount  = self::first_string( $data, array( 'amount' ) );
			$problem = '';
			if ( self::first_string( $data, array( 'reference' ) ) !== $deposit['reference'] || self::first_string( $data, array( 'provider_reference' ) ) !== $deposit['provider_reference'] ) {
				$problem = __( 'Cray\'s record of this deposit has different references from its webhook.', 'cray-payments' );
			} elseif ( ! is_numeric( $amount ) || ! is_numeric( $deposit['amount'] ) || abs( (float) $amount - (float) $deposit['amount'] ) >= 0.005 ) {
				$problem = __( 'The webhook amount does not match Cray\'s record.', 'cray-payments' );
			}
			if ( '' !== $problem ) {
				return array(
					'outcome'            => 'review',
					'message'            => $problem,
					'provider_reference' => '',
					'amount'             => '',
				);
			}
		}

		$provider_ref = '';
		foreach ( array( 'provider_reference', 'transaction_reference', 'reference' ) as $key ) {
			if ( ! empty( $data[ $key ] ) && is_scalar( $data[ $key ] ) && (string) $data[ $key ] !== $txn['reference'] ) {
				$provider_ref = (string) $data[ $key ];
				break;
			}
		}

		return array(
			'outcome'            => self::classify( isset( $data['status'] ) ? (string) $data['status'] : '' ),
			'amount'             => isset( $data['amount'] ) && is_scalar( $data['amount'] ) ? (string) $data['amount'] : '',
			'currency'           => isset( $data['currency'] ) && is_string( $data['currency'] ) ? strtoupper( $data['currency'] ) : '',
			'provider_reference' => $provider_ref,
			'message'            => isset( $data['provider_message'] ) && is_string( $data['provider_message'] ) ? $data['provider_message'] : '',
			'recipient'          => self::first_string( $data, array( 'recipient', 'recipient_account_number', 'address', 'deposit_address', 'wallet_address' ) ),
		);
	}

	public static function classify( $status ) {
		$status = strtolower( trim( (string) $status ) );
		if ( in_array( $status, array( 'successful', 'success', 'succeeded', 'completed', 'complete', 'paid' ), true ) ) {
			return 'paid';
		}
		if ( in_array( $status, array( 'failed', 'failure', 'unsuccessful', 'declined', 'rejected', 'cancelled', 'canceled', 'abandoned', 'expired', 'reversed' ), true ) ) {
			return 'failed';
		}
		return 'pending';
	}

	private function apply( array $txn, array $result ) {
		$pending = array( Cray_Transactions::STATUS_PENDING );

		if ( 'paid' === $result['outcome'] ) {
			$problem = $this->amount_problem( $txn, $result );
			if ( '' !== $problem ) {
				// Money arrived but not as expected: hold for a person to decide.
				$this->hold_for_review( $txn, $problem, $result['provider_reference'], $result['amount'] );
				return;
			}
			if ( Cray_Transactions::mark_paid( $txn['id'], $result['provider_reference'], $result['amount'], isset( $result['note'] ) ? $result['note'] : '' ) ) {
				Cray_Logger::info( 'Payment confirmed', array( 'reference' => $txn['reference'], 'method' => $txn['method'] ) );
				do_action( 'cray_payments_transaction_paid', Cray_Transactions::get( $txn['id'] ) );
			}
			return;
		}

		if ( 'review' === $result['outcome'] ) {
			$this->hold_for_review( $txn, $result['message'], $result['provider_reference'], $result['amount'] );
			return;
		}

		if ( 'failed' === $result['outcome'] ) {
			$note = '' !== $result['message'] ? $result['message'] : __( 'The payment was not completed.', 'cray-payments' );
			if ( Cray_Transactions::transition( $txn['id'], Cray_Transactions::STATUS_FAILED, $pending, $note ) ) {
				do_action( 'cray_payments_transaction_failed', Cray_Transactions::get( $txn['id'] ), $note );
			}
			return;
		}

		// A signed webhook reported money for this payment: never let it quietly expire.
		if ( ! empty( $txn['meta']['bank_deposit']['linked_at'] ) ) {
			if ( time() - (int) $txn['meta']['bank_deposit']['linked_at'] > self::DEPOSIT_GRACE ) {
				$this->hold_for_review( $txn, __( 'Cray reported a deposit for this payment but has not confirmed it. Check it in the Cray dashboard.', 'cray-payments' ), '', '' );
			}
			return;
		}

		// Still pending (or Cray has no record yet): expire it once its window has passed.
		$age = time() - strtotime( $txn['created_at'] . ' UTC' );
		if ( 'not_found' === $result['outcome'] && $age < self::NOT_FOUND_GRACE ) {
			return;
		}
		if ( $this->window_passed( $txn, $age ) ) {
			if ( Cray_Transactions::transition( $txn['id'], Cray_Transactions::STATUS_EXPIRED, $pending, __( 'No payment was received in time.', 'cray-payments' ) ) ) {
				do_action( 'cray_payments_transaction_failed', Cray_Transactions::get( $txn['id'] ), 'expired' );
			}
		}
	}

	/** Money may have arrived, but a person has to decide what to do with it. */
	private function hold_for_review( array $txn, $problem, $provider_reference, $amount ) {
		$extra = array( 'provider_reference' => $provider_reference );
		if ( '' !== $amount ) {
			$extra['amount_received'] = $amount;
		}
		$changed = Cray_Transactions::transition(
			$txn['id'],
			Cray_Transactions::STATUS_REVIEW,
			array( Cray_Transactions::STATUS_PENDING, Cray_Transactions::STATUS_EXPIRED, Cray_Transactions::STATUS_FAILED ),
			$problem,
			$extra
		);
		if ( $changed ) {
			Cray_Logger::warning( 'Payment held for review', array( 'reference' => $txn['reference'], 'problem' => $problem ) );
			do_action( 'cray_payments_transaction_review', Cray_Transactions::get( $txn['id'] ), $problem );
		}
	}

	private function window_passed( array $txn, $age ) {
		if ( 'bank_transfer' === $txn['method'] ) {
			if ( empty( $txn['expires_at'] ) ) {
				return $age > DAY_IN_SECONDS;
			}
			// Allow 30 minutes for a transfer made just before expiry to land.
			return time() > strtotime( $txn['expires_at'] . ' UTC' ) + 30 * MINUTE_IN_SECONDS;
		}
		$window = isset( self::PENDING_WINDOWS[ $txn['method'] ] ) ? self::PENDING_WINDOWS[ $txn['method'] ] : DAY_IN_SECONDS;
		return $age > $window;
	}

	/** Empty string when the amount and currency Cray reports match the attempt. */
	private function amount_problem( array $txn, array $result ) {
		if ( '' === $result['amount'] || ! is_numeric( $result['amount'] ) ) {
			return __( 'Cray did not report the amount received.', 'cray-payments' );
		}
		$received = (float) $result['amount'];

		if ( 'usdt' === $txn['method'] ) {
			// The deposit looked up must be a USDT deposit into this attempt's own address.
			if ( '' !== $result['currency'] && false === strpos( $result['currency'], 'USDT' ) && strtoupper( $txn['provider'] ) !== $result['currency'] ) {
				/* translators: %s: currency reported by Cray */
				return sprintf( __( 'Expected a USDT deposit but Cray reports %s.', 'cray-payments' ), $result['currency'] );
			}
			if ( '' !== $result['recipient'] && $result['recipient'] !== $txn['pay_to'] ) {
				return __( 'The deposit went to a different address than this payment.', 'cray-payments' );
			}
			if ( $received + 0.005 < (float) $txn['pay_amount'] ) {
				/* translators: 1: amount received, 2: amount expected */
				return sprintf( __( 'Underpaid: received %1$s USDT, expected %2$s USDT.', 'cray-payments' ), $result['amount'], $txn['pay_amount'] );
			}
			return '';
		}

		if ( '' !== $result['currency'] && strlen( $result['currency'] ) === 3 && $result['currency'] !== $txn['currency'] ) {
			/* translators: 1: currency received, 2: currency expected */
			return sprintf( __( 'Currency mismatch: received %1$s, expected %2$s.', 'cray-payments' ), $result['currency'], $txn['currency'] );
		}
		if ( $received + 0.009 < (float) $txn['amount'] ) {
			/* translators: 1: amount received, 2: amount expected, 3: currency */
			return sprintf( __( 'Underpaid: received %1$s, expected %2$s %3$s.', 'cray-payments' ), $result['amount'], $txn['amount'], $txn['currency'] );
		}
		return '';
	}

	/**
	 * Public view of an attempt, safe to send to the browser.
	 */
	public static function public_view( array $txn ) {
		$labels = Cray_Currencies::method_labels();
		return array(
			'token'        => $txn['public_token'],
			'status'       => $txn['status'],
			'method'       => $txn['method'],
			'method_label' => isset( $labels[ $txn['method'] ] ) ? $labels[ $txn['method'] ] : $txn['method'],
			'amount'       => $txn['amount'],
			'currency'     => $txn['currency'],
			'pay_amount'   => $txn['pay_amount'],
			'pay_currency' => $txn['pay_currency'],
			'reference'    => $txn['reference'],
			'instructions' => $txn['instructions'],
			'message'      => in_array( $txn['status'], array( Cray_Transactions::STATUS_FAILED, Cray_Transactions::STATUS_EXPIRED ), true ) ? $txn['status_note'] : '',
			'return_url'   => isset( $txn['meta']['return_url'] ) ? $txn['meta']['return_url'] : '',
		);
	}
}
