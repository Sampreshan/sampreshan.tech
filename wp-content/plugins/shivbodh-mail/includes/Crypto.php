<?php
/**
 * Encryption for stored secrets (API keys, passwords, tokens).
 *
 * @package ShivBodh\Mail
 */

namespace ShivBodh\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Secrets are sealed with libsodium secretbox (XSalsa20-Poly1305). WordPress ships the
 * sodium_compat polyfill, so this works even where ext-sodium is missing.
 *
 * The key comes from SBM_CRYPTO_KEY when defined, otherwise from the AUTH salts in
 * wp-config.php. A copy of the database alone is therefore not enough to read secrets.
 */
final class Crypto {

	const PREFIX = 'sbm1:';

	/**
	 * 32-byte key.
	 *
	 * @return string
	 */
	private static function key() {
		if ( defined( 'SBM_CRYPTO_KEY' ) && '' !== (string) SBM_CRYPTO_KEY ) {
			$material = (string) SBM_CRYPTO_KEY;
		} else {
			$material = wp_salt( 'auth' );
		}

		return hash_hmac( 'sha256', 'shivbodh-mail/secretbox/v1', $material, true );
	}

	/**
	 * Is this value already encrypted by us?
	 *
	 * @param mixed $value Value.
	 *
	 * @return bool
	 */
	public static function is_encrypted( $value ) {
		return is_string( $value ) && 0 === strpos( $value, self::PREFIX );
	}

	/**
	 * Encrypt a string. Empty strings stay empty.
	 *
	 * @param string $plain Plain text.
	 *
	 * @return string
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;

		if ( '' === $plain || self::is_encrypted( $plain ) ) {
			return $plain;
		}

		try {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key() );

			return self::PREFIX . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		} catch ( \Throwable $e ) {
			// Never store a secret in clear text silently: refuse instead.
			return '';
		}
	}

	/**
	 * Decrypt a value produced by encrypt(). Plain (legacy/imported) values pass through.
	 * Returns an empty string when the value cannot be decrypted (e.g. salts changed).
	 *
	 * @param string $value Stored value.
	 *
	 * @return string
	 */
	public static function decrypt( $value ) {
		if ( ! self::is_encrypted( $value ) ) {
			return (string) $value;
		}

		$raw = base64_decode( substr( $value, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}

		try {
			$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );
		} catch ( \Throwable $e ) {
			return '';
		}

		return false === $plain ? '' : $plain;
	}

	/**
	 * Was this value stored by us but can no longer be opened (salts rotated)?
	 *
	 * @param string $value Stored value.
	 *
	 * @return bool
	 */
	public static function is_unreadable( $value ) {
		return self::is_encrypted( $value ) && '' === self::decrypt( $value );
	}

	/**
	 * Short HMAC used to sign tracking and webhook URLs.
	 *
	 * @param string $data   Data to sign.
	 * @param int    $length Hex characters to keep.
	 *
	 * @return string
	 */
	public static function sign( $data, $length = 20 ) {
		return substr( hash_hmac( 'sha256', (string) $data, self::key() . 'sign' ), 0, $length );
	}

	/**
	 * Constant-time signature check.
	 *
	 * @param string $data      Data.
	 * @param string $signature Signature to verify.
	 * @param int    $length    Hex characters.
	 *
	 * @return bool
	 */
	public static function verify( $data, $signature, $length = 20 ) {
		return is_string( $signature ) && hash_equals( self::sign( $data, $length ), $signature );
	}
}
