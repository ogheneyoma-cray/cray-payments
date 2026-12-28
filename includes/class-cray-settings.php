<?php
/**
 * Plugin settings.
 *
 * Sandbox (Cray staging) and Live each have their own connection settings:
 * base URL, API key (which also verifies webhooks), request signing, card subaccount and USDT
 * network. The "environment" switch decides which set every request uses, so
 * get( 'api_key' ) always returns the key of the active environment.
 *
 * Secrets can also be set in wp-config.php; a constant wins over the saved value:
 *
 *   define( 'CRAY_PAYMENTS_SANDBOX_API_KEY', '...' );
 *   define( 'CRAY_PAYMENTS_LIVE_API_KEY', '...' );
 *   define( 'CRAY_PAYMENTS_LIVE_WEBHOOK_KEY', '...' ); // optional: previous Secret Key during a rotation
 *   define( 'CRAY_PAYMENTS_LIVE_SIGNING_KEY', "-----BEGIN EC PRIVATE KEY-----\n..." );
 *   define( 'CRAY_PAYMENTS_LIVE_SIGNING_KEY_ID', '...' );
 *   define( 'CRAY_PAYMENTS_LIVE_SUBACCOUNT_TOKEN', '...' );
 *   (same names with SANDBOX for the sandbox environment)
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Settings {

	const OPTION = 'cray_payments_settings';

	const ENVIRONMENTS = array( 'sandbox', 'live' );

	/** Settings kept separately for each environment. */
	const ENV_KEYS = array( 'base_url', 'api_key', 'sign_requests', 'signing_key', 'signing_key_id', 'webhook_keys', 'subaccount_token', 'usdt_network' );

	/** Per-environment settings that may come from a wp-config.php constant, with the constant's suffix. */
	const SECRET_CONSTANTS = array(
		'api_key'          => 'API_KEY',
		'webhook_keys'     => 'WEBHOOK_KEY',
		'signing_key'      => 'SIGNING_KEY',
		'signing_key_id'   => 'SIGNING_KEY_ID',
		'subaccount_token' => 'SUBACCOUNT_TOKEN',
	);

	/** Per-environment settings stored encrypted (see Cray_Crypto). */
	const ENCRYPTED_KEYS = array( 'api_key', 'webhook_keys', 'signing_key', 'signing_key_id', 'subaccount_token' );

	/** @var array|null */
	private static $cache = null;

	/** Option names whose secret fields are encrypted. */
	private static function secret_names() {
		$names = array();
		foreach ( self::ENVIRONMENTS as $env ) {
			foreach ( self::ENCRYPTED_KEYS as $key ) {
				$names[] = $env . '_' . $key;
			}
		}
		return $names;
	}

	/** Encrypts every secret field that is not encrypted yet. */
	private static function seal( array $values ) {
		foreach ( self::secret_names() as $name ) {
			if ( isset( $values[ $name ] ) && is_string( $values[ $name ] ) ) {
				$values[ $name ] = Cray_Crypto::encrypt( $values[ $name ] );
			}
		}
		return $values;
	}

	public static function defaults() {
		return array(
			'environment'              => 'sandbox',

			// Sandbox = Cray staging. Requests go to base URL + endpoint path.
			'sandbox_base_url'         => 'https://dev-gateman.v3.connectramp.com/api',
			'sandbox_api_key'          => '',
			'sandbox_sign_requests'    => 0,
			'sandbox_signing_key'      => '',
			'sandbox_signing_key_id'   => '',
			'sandbox_webhook_keys'     => '',
			'sandbox_subaccount_token' => '',
			'sandbox_usdt_network'     => 'bep20',

			// Live = Cray production.
			'live_base_url'            => 'https://pay.connectramp.com/api',
			'live_api_key'             => '',
			'live_sign_requests'       => 0,
			'live_signing_key'         => '',
			'live_signing_key_id'      => '',
			'live_webhook_keys'        => '',
			'live_subaccount_token'    => '',
			'live_usdt_network'        => 'trc20',

			'methods'                  => array( 'card', 'bank_transfer', 'mobile_money', 'usdt' ), // EFT is off until Cray enables it for the account.
			'currencies'               => Cray_Currencies::SUPPORTED,
			'card_currencies'          => implode( ',', Cray_Currencies::FIAT ),
			'va_provider'              => 'bloc',
			'va_expiry_seconds'        => 1800,
			'usdt_rates'               => 'USD=1',
			'fee_bearer'               => 'merchant',
			'business_name'            => get_bloginfo( 'name' ),
			'success_page_id'          => 0,
			'logging'                  => 'full',
			'debug'                    => 0,
			'dashboard_slug'           => 'payments-dashboard',
			'texts'                    => array(),
		) + Cray_Appearance::defaults() + Cray_Form_Config::defaults();
	}

	/** What the dashboard's Logs keep: 'full', 'private' (no personal details) or 'off'. */
	public static function logging() {
		$mode = self::get( 'logging' );
		return in_array( $mode, array( 'private', 'off' ), true ) ? $mode : 'full';
	}

	/** USDT networks Cray can provision, and how to recognise each in the supported-assets list. */
	public static function usdt_networks() {
		return array(
			'trc20' => array(
				'label' => 'TRON (TRC-20)',
				'match' => array( 'TRON', 'TRC', 'TRX' ),
			),
			'bep20' => array(
				'label' => 'BNB Smart Chain (BEP-20)',
				'match' => array( 'BEP20', 'BSC', 'BNB' ),
			),
			'erc20' => array(
				'label' => 'Ethereum (ERC-20)',
				'match' => array( 'ERC20', 'ETH' ),
			),
		);
	}

	private static function constant_name( $env, $key ) {
		return isset( self::SECRET_CONSTANTS[ $key ] ) ? 'CRAY_PAYMENTS_' . strtoupper( $env ) . '_' . self::SECRET_CONSTANTS[ $key ] : '';
	}

	/** @var array Per secret option name: saved, unreadable or empty. */
	private static $states = array();

	private static function saved() {
		if ( null === self::$cache ) {
			$raw   = get_option( self::OPTION, array() );
			$raw   = is_array( $raw ) ? $raw : array();
			$saved = $raw;
			$plain = false;
			foreach ( self::secret_names() as $name ) {
				self::$states[ $name ] = 'empty';
				if ( ! isset( $raw[ $name ] ) || ! is_string( $raw[ $name ] ) || '' === $raw[ $name ] ) {
					continue;
				}
				if ( Cray_Crypto::is_encrypted( $raw[ $name ] ) ) {
					$saved[ $name ]        = Cray_Crypto::decrypt( $raw[ $name ] );
					self::$states[ $name ] = '' === $saved[ $name ] ? 'unreadable' : 'saved';
				} else {
					$plain                 = true; // Saved before encryption existed.
					self::$states[ $name ] = 'saved';
				}
			}
			if ( $plain ) {
				// Seal the stored values, not the decrypted copy: a value that cannot be
				// decrypted right now must keep its ciphertext, never become ''.
				update_option( self::OPTION, self::seal( $raw ), false );
			}
			self::$cache = wp_parse_args( $saved, self::defaults() );
		}
		return self::$cache;
	}

	/** State of a secret: constant, saved, unreadable (wrong encryption key) or empty. */
	public static function secret_state( $env, $key ) {
		if ( self::is_constant( $env, $key ) ) {
			return 'constant';
		}
		self::saved();
		$name = $env . '_' . $key;
		return isset( self::$states[ $name ] ) ? self::$states[ $name ] : ( '' !== (string) self::get_for( $env, $key ) ? 'saved' : 'empty' );
	}

	public static function environment() {
		$env = self::saved()['environment'];
		return in_array( $env, self::ENVIRONMENTS, true ) ? $env : 'sandbox';
	}

	/** A per-environment setting for a given environment (constants win). */
	public static function get_for( $env, $key ) {
		$env      = in_array( $env, self::ENVIRONMENTS, true ) ? $env : 'sandbox';
		$constant = self::constant_name( $env, $key );
		if ( $constant && defined( $constant ) && '' !== (string) constant( $constant ) ) {
			return (string) constant( $constant );
		}
		$saved = self::saved();
		$name  = $env . '_' . $key;
		return isset( $saved[ $name ] ) ? $saved[ $name ] : null;
	}

	/** Any setting; per-environment ones resolve to the active environment. */
	public static function get( $key ) {
		if ( in_array( $key, self::ENV_KEYS, true ) ) {
			return self::get_for( self::environment(), $key );
		}
		$saved = self::saved();
		return isset( $saved[ $key ] ) ? $saved[ $key ] : null;
	}

	/** Flat view for admin screens. */
	public static function all() {
		$values = self::saved();
		foreach ( self::ENVIRONMENTS as $env ) {
			foreach ( self::ENV_KEYS as $key ) {
				$values[ $env . '_' . $key ] = self::get_for( $env, $key );
			}
		}
		return $values;
	}

	public static function is_constant( $env, $key ) {
		$constant = self::constant_name( $env, $key );
		return $constant && defined( $constant ) && '' !== (string) constant( $constant );
	}

	public static function constant_for( $env, $key ) {
		return self::constant_name( $env, $key );
	}

	public static function update( array $values ) {
		$current = get_option( self::OPTION, array() );
		$current = is_array( $current ) ? $current : array();
		update_option( self::OPTION, self::seal( array_merge( $current, $values ) ), false );
		self::$cache = null;
	}

	/** Subaccounts fetched from Cray for an environment: list of token/name/email. */
	public static function subaccounts( $env ) {
		$stored = get_option( 'cray_payments_subaccounts_' . $env, array() );
		if ( is_array( $stored ) ) {
			if ( $stored ) {
				self::save_subaccounts( $env, $stored ); // Saved before encryption existed.
			}
			return $stored;
		}
		$list = json_decode( (string) Cray_Crypto::decrypt( $stored ), true );
		return is_array( $list ) ? $list : array();
	}

	public static function save_subaccounts( $env, array $list ) {
		update_option( 'cray_payments_subaccounts_' . $env, $list ? Cray_Crypto::encrypt( wp_json_encode( $list ) ) : array(), false );
	}

	public static function base_url( $env = null ) {
		$env = null === $env ? self::environment() : $env;
		return untrailingslashit( trim( (string) self::get_for( $env, 'base_url' ) ) );
	}

	public static function is_live() {
		return 'live' === self::environment();
	}

	public static function usdt_network( $env = null ) {
		$env      = null === $env ? self::environment() : $env;
		$network  = (string) self::get_for( $env, 'usdt_network' );
		$networks = self::usdt_networks();
		return isset( $networks[ $network ] ) ? $network : 'trc20';
	}

	/**
	 * Label of the USDT network customers must use. Once a permanent address
	 * exists, its own network is shown, never the (changeable) dropdown value.
	 */
	public static function usdt_network_label( $env = null ) {
		$wallet = self::usdt_wallet( $env );
		if ( $wallet && ! empty( $wallet['network_label'] ) ) {
			return $wallet['network_label'];
		}
		$networks = self::usdt_networks();
		return $networks[ self::usdt_network( $env ) ]['label'];
	}

	/**
	 * The permanent USDT deposit address the admin generated for an environment.
	 *
	 * @return array{address:string,asset_id:string,network:string,network_label:string,vault_name:string,created_at:string}|null
	 */
	public static function usdt_wallet( $env = null ) {
		$env    = null === $env ? self::environment() : $env;
		$wallet = get_option( 'cray_payments_usdt_wallet_' . $env );
		return is_array( $wallet ) && ! empty( $wallet['address'] ) ? $wallet : null;
	}

	public static function save_usdt_wallet( $env, $wallet ) {
		if ( null === $wallet ) {
			delete_option( 'cray_payments_usdt_wallet_' . $env );
			return;
		}
		update_option( 'cray_payments_usdt_wallet_' . $env, $wallet, false );
	}

	/** Environment whose permanent USDT address this is, or '' if none. */
	public static function env_for_usdt_address( $address ) {
		$address = trim( (string) $address );
		if ( '' === $address ) {
			return '';
		}
		foreach ( self::ENVIRONMENTS as $env ) {
			$wallet = self::usdt_wallet( $env );
			if ( $wallet && 0 === strcasecmp( $wallet['address'], $address ) ) {
				return $env;
			}
		}
		return '';
	}

	/** @return string[] Currencies the admin offers on payment forms. */
	public static function offered_currencies() {
		$list = self::get( 'currencies' );
		$list = is_array( $list ) ? array_map( 'strtoupper', $list ) : Cray_Currencies::SUPPORTED;
		return array_values( array_intersect( Cray_Currencies::SUPPORTED, $list ) );
	}

	/**
	 * Keys that can verify a webhook, indexed by their last four characters.
	 *
	 * Cray signs webhooks with the account's Secret Key (the API key); there is no
	 * separate webhook secret. So the environment's API key always counts, plus any
	 * previous key kept in "webhook_keys" while a key rotation is in progress.
	 *
	 * @param string|null $env 'sandbox', 'live', null for the active one, or 'all' for both
	 *                         (webhooks from either environment arrive at the same URL).
	 */
	public static function webhook_keys_by_hint( $env = null ) {
		if ( 'all' === $env ) {
			$out = array();
			foreach ( self::ENVIRONMENTS as $e ) {
				$out += self::webhook_keys_by_hint( $e );
			}
			return $out;
		}
		$env  = null === $env ? self::environment() : $env;
		$raw  = (string) self::get_for( $env, 'api_key' ) . "\n" . (string) self::get_for( $env, 'webhook_keys' );
		$keys = array_filter( array_map( 'trim', preg_split( '/[\s,]+/', $raw ) ) );
		$out  = array();
		foreach ( $keys as $key ) {
			$out[ substr( $key, -4 ) ] = $key;
		}
		return $out;
	}

	/** @return string[] Enabled payment method ids. */
	public static function enabled_methods() {
		$methods = self::get( 'methods' );
		return is_array( $methods ) ? array_values( $methods ) : array();
	}

	/** @return string[] Upper-case currency codes card payments are offered in. */
	public static function card_currencies() {
		$list = strtoupper( (string) self::get( 'card_currencies' ) );
		return array_values( array_filter( array_map( 'trim', explode( ',', $list ) ) ) );
	}

	/**
	 * Rates are entered as "units of currency per 1 USDT", e.g. NGN=1600.
	 *
	 * @return array<string,string> currency => units per USDT
	 */
	public static function usdt_rates() {
		$out = array();
		foreach ( preg_split( '/[\r\n,]+/', (string) self::get( 'usdt_rates' ) ) as $line ) {
			if ( ! preg_match( '/^\s*([A-Za-z]{3,4})\s*[=:]\s*([0-9]+(?:\.[0-9]+)?)\s*$/', $line, $m ) ) {
				continue;
			}
			if ( (float) $m[2] > 0 ) {
				$out[ strtoupper( $m[1] ) ] = $m[2];
			}
		}
		$out['USDT'] = '1';
		return $out;
	}

	public static function is_configured( $env = null ) {
		$env = null === $env ? self::environment() : $env;
		return '' !== trim( (string) self::get_for( $env, 'api_key' ) )
			&& '' !== self::base_url( $env )
			&& ( ! self::get_for( $env, 'sign_requests' ) || '' !== trim( (string) self::get_for( $env, 'signing_key' ) ) );
	}

	public static function webhook_url() {
		return rest_url( 'cray-payments/v1/webhook' );
	}
}
