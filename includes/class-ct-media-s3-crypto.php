<?php
/**
 * Encrypts bucket secrets before they are stored in the database.
 *
 * libsodium secretbox (XSalsa20-Poly1305). The key is derived from the WordPress
 * AUTH salt (AUTH_KEY + AUTH_SALT in wp-config.php), so a database dump or backup
 * alone does not reveal the secrets. If the salts are changed, stored secrets can
 * no longer be decrypted and must be entered again in the dashboard.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CT_Media_S3_Crypto {
	const PREFIX = 'ctenc:v1:';

	private static function key() {
		return hash( 'sha256', 'ct-media-s3-upload|' . wp_salt( 'auth' ), true ); // 32 bytes
	}

	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( $plain === '' ) {
			return '';
		}
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plain, $nonce, self::key() );
		return self::PREFIX . base64_encode( $nonce . $cipher );
	}

	/**
	 * @return string|false Plain text, or false when the value cannot be decrypted (salts changed, corrupted).
	 */
	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( $stored === '' ) {
			return '';
		}
		if ( strpos( $stored, self::PREFIX ) !== 0 ) {
			return false;
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
		if ( $raw === false || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return false;
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		try {
			$plain = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );
		} catch ( \Throwable $e ) {
			return false;
		}
		return $plain === false ? false : $plain;
	}
}
