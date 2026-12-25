<?php
/**
 * Builds the X-Signature header Cray requires on every API request.
 *
 * Spec (docs.crayfi.com/v2/cray-docs/request-signing):
 *   canonical = METHOD \n canonical-path[?canonical-query] \n t(ms) \n uuid-nonce \n sha256-hex(raw body)
 *   v1        = base64( DER ECDSA-P256-SHA256 signature over canonical )
 *   header    = t=<ms>,n=<uuid>,kid=<key id>,v1=<sig>
 *
 * @package CrayPayments
 */

defined( 'ABSPATH' ) || exit;

class Cray_Signer {

	/** SHA-256 of the empty string: the body hash for GETs and empty POSTs. */
	const EMPTY_BODY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

	/** @var string */
	private $private_key_pem;

	/** @var string */
	private $key_id;

	public function __construct( $private_key_pem, $key_id ) {
		$this->private_key_pem = (string) $private_key_pem;
		$this->key_id          = trim( (string) $key_id );
	}

	/**
	 * Canonicalise a query string: decode then rawurlencode each key and value,
	 * sort the pairs, and join them with '&'.
	 */
	public static function canonical_query( $query ) {
		$query = (string) $query;
		if ( '' === $query ) {
			return '';
		}
		$pairs = array();
		foreach ( explode( '&', $query ) as $pair ) {
			$parts   = explode( '=', $pair, 2 );
			$key     = $parts[0];
			$value   = isset( $parts[1] ) ? $parts[1] : '';
			$pairs[] = rawurlencode( rawurldecode( $key ) ) . '=' . rawurlencode( rawurldecode( $value ) );
		}
		sort( $pairs, SORT_STRING );
		return implode( '&', $pairs );
	}

	/** Remove a trailing slash, except for the root path. */
	public static function canonical_path( $path ) {
		$path = '/' . ltrim( (string) $path, '/' );
		$trim = rtrim( $path, '/' );
		return '' === $trim ? '/' : $trim;
	}

	/**
	 * The five-line string that gets signed. Kept public so it can be checked
	 * against the worked example in the docs.
	 */
	public static function canonical_string( $method, $path, $query, $body, $t, $n ) {
		$q        = self::canonical_query( $query );
		$path     = self::canonical_path( $path );
		$with_q   = '' === $q ? $path : $path . '?' . $q;
		$body_hex = hash( 'sha256', (string) $body );
		return implode( "\n", array( strtoupper( $method ), $with_q, (string) $t, (string) $n, $body_hex ) );
	}

	public static function uuid4() {
		$b    = random_bytes( 16 );
		$b[6] = chr( ( ord( $b[6] ) & 0x0f ) | 0x40 );
		$b[8] = chr( ( ord( $b[8] ) & 0x3f ) | 0x80 );
		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $b ), 4 ) );
	}

	/** Unix time in milliseconds (Cray rejects seconds). */
	public static function now_ms() {
		return (string) (int) floor( microtime( true ) * 1000 );
	}

	/**
	 * Build the X-Signature header value. A new timestamp and nonce are used on
	 * every call, so retries never replay a nonce.
	 *
	 * @return string
	 * @throws RuntimeException When the key is missing or signing fails.
	 */
	public function header( $method, $path, $query, $body ) {
		if ( '' === trim( $this->private_key_pem ) ) {
			throw new RuntimeException( 'Request signing key is not configured.' );
		}
		$key = openssl_pkey_get_private( $this->private_key_pem );
		if ( false === $key ) {
			throw new RuntimeException( 'Request signing key could not be read. Paste the full PEM private key, including the BEGIN/END lines.' );
		}

		$t         = self::now_ms();
		$n         = self::uuid4();
		$canonical = self::canonical_string( $method, $path, $query, $body, $t, $n );

		$signature = '';
		// openssl_sign produces the DER encoding Cray expects.
		if ( ! openssl_sign( $canonical, $signature, $key, OPENSSL_ALGO_SHA256 ) ) {
			throw new RuntimeException( 'Request signing failed: ' . openssl_error_string() );
		}

		$parts = array( 't=' . $t, 'n=' . $n );
		if ( '' !== $this->key_id ) {
			$parts[] = 'kid=' . $this->key_id;
		}
		$parts[] = 'v1=' . base64_encode( $signature ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return implode( ',', $parts );
	}
}
