<?php
/**
 * This plugin's own Mailgun API key (for reading events).
 *
 * Preferred: define MGLOG_APIKEY in wp-config.php, which keeps the key out of
 * the database entirely. Otherwise it's saved from the settings form,
 * encrypted with libsodium using a key derived from the site's auth salts,
 * so a database dump or backup alone doesn't expose it. Anyone holding both
 * the database and wp-config.php can still decrypt it.
 *
 * @package Mailgun_Email_Log
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MGLog_Key {

	const OPTION = 'mglog_api_key';
	const PREFIX = 'enc1:';

	public static function from_constant() {
		return defined( 'MGLOG_APIKEY' ) && MGLOG_APIKEY;
	}

	/**
	 * The plaintext key, or '' if none is set (or it can't be decrypted).
	 */
	public static function get() {
		if ( self::from_constant() ) {
			return trim( (string) MGLOG_APIKEY );
		}

		$stored = (string) get_option( self::OPTION, '' );
		return '' === $stored ? '' : (string) self::decrypt( $stored );
	}

	public static function is_saved() {
		return '' !== (string) get_option( self::OPTION, '' );
	}

	/**
	 * A key is saved but won't decrypt: the site's salts changed since.
	 */
	public static function is_unreadable() {
		return ! self::from_constant() && self::is_saved() && null === self::decrypt( (string) get_option( self::OPTION, '' ) );
	}

	/**
	 * Last 4 characters, for "a key ending in …" hints. Never the full key.
	 */
	public static function hint() {
		$key = self::get();
		return strlen( $key ) > 8 ? substr( $key, -4 ) : '';
	}

	public static function save( $plain ) {
		$plain = trim( (string) $plain );
		if ( '' === $plain ) {
			return;
		}
		update_option( self::OPTION, self::encrypt( $plain ), false );
	}

	public static function delete() {
		delete_option( self::OPTION );
	}

	private static function cipher_key() {
		return sodium_crypto_generichash( wp_salt( 'auth' ) . '|mglog_api_key', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	private static function encrypt( $plain ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( $plain, $nonce, self::cipher_key() );
		return self::PREFIX . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Storing binary ciphertext.
	}

	/**
	 * @return string|null Plaintext, or null if it can't be decrypted.
	 */
	private static function decrypt( $stored ) {
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return null;
		}

		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Reading binary ciphertext.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}

		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::cipher_key()
		);

		return false === $plain ? null : $plain;
	}
}
