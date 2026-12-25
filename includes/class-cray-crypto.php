<?php
/**
 * Encryption at rest for the Cray keys the plugin keeps in the database.
 *
 * libsodium secretbox (XSalsa20-Poly1305): authenticated, so a tampered or
 * wrongly keyed value fails to open instead of decrypting to garbage.
 *
 * The encryption key never lives in the database. In order of preference it is
 *   1. CRAY_PAYMENTS_ENCRYPTION_KEY, if defined in wp-config.php (recommended:
 *      it survives a change of WordPress security keys);
 *   2. derived from AUTH_KEY and SECURE_AUTH_KEY in wp-config.php;
 *   3. WordPress's own salt, which WordPress keeps in the database when the
 *      wp-config.php keys are missing. That is flagged as weak in the admin.
 *
 * Stored form: "cray-enc:v1:<key id>:<base64 nonce + ciphertext>". The key id
 * (first 8 hex of a hash of the key) tells "wrong key" apart from damage.
 *
 * @package Cray_Payments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Crypto {

	const PREFIX = 'cray-enc:v1:';

	/** @var string|null */
	private static $key = null;

	/** @var string */
	private static $source = '';

	/** @var bool Set when a stored value could not be opened with the current key. */
	public static $failed = false;

	private static function usable( $value ) {
		return is_string( $value ) && strlen( $value ) >= 16 && false === strpos( $value, 'put your unique phrase here' );
	}

	private static function key() {
		if ( null !== self::$key ) {
			return self::$key;
		}
		$context = 'cray-payments settings v1';
		if ( defined( 'CRAY_PAYMENTS_ENCRYPTION_KEY' ) && self::usable( (string) CRAY_PAYMENTS_ENCRYPTION_KEY ) ) {
			$material     = (string) CRAY_PAYMENTS_ENCRYPTION_KEY;
			self::$source = 'constant';
		} elseif ( defined( 'AUTH_KEY' ) && defined( 'SECURE_AUTH_KEY' ) && self::usable( AUTH_KEY ) && self::usable( SECURE_AUTH_KEY ) ) {
			$material     = AUTH_KEY . '|' . SECURE_AUTH_KEY;
			self::$source = 'wp-config';
		} else {
			$material     = wp_salt( 'auth' ) . '|' . wp_salt( 'secure_auth' );
			self::$source = 'database';
		}
		self::$key = sodium_crypto_generichash( $context . '|' . $material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
		return self::$key;
	}

	/** Where the key comes from: constant, wp-config or database (weak). */
	public static function key_source() {
		self::key();
		return self::$source;
	}

	private static function key_id() {
		return substr( bin2hex( sodium_crypto_generichash( 'id|' . self::key(), '', 16 ) ), 0, 8 );
	}

	public static function is_encrypted( $value ) {
		return is_string( $value ) && 0 === strpos( $value, self::PREFIX );
	}

	/** Encrypts a non-empty string; empty and already-encrypted values pass through. */
	public static function encrypt( $plain ) {
		if ( ! is_string( $plain ) || '' === $plain || self::is_encrypted( $plain ) ) {
			return $plain;
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( $plain, $nonce, self::key() );
		return self::PREFIX . self::key_id() . ':' . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Opens an encrypted value. Plain values (from before encryption) are returned
	 * as they are. A value that cannot be opened returns '' and sets $failed.
	 */
	public static function decrypt( $value ) {
		if ( ! self::is_encrypted( $value ) ) {
			return $value;
		}
		$parts = explode( ':', substr( $value, strlen( self::PREFIX ) ), 2 );
		$raw   = 2 === count( $parts ) ? base64_decode( $parts[1], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			self::$failed = true;
			return '';
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key() );
		if ( false === $plain ) {
			self::$failed = true;
			return '';
		}
		return $plain;
	}

	/** For tests: forget the cached key so a changed constant takes effect. */
	public static function reset() {
		self::$key    = null;
		self::$source = '';
		self::$failed = false;
	}
}
