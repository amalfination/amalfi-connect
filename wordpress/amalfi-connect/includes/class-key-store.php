<?php
/**
 * Seals the private key for storage (design 4.2): sodium secretbox under a key derived from
 * AMALFI_KEY if the site defines it, else from the AUTH_KEY and SECURE_AUTH_KEY salts. Pure:
 * the caller passes the constants in. Nothing here logs or returns plaintext except open().
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Key_Store {

	/** 32-byte encryption key from the site's secrets. Returns null when no usable material exists. */
	public static function derive_key( ?string $amalfi_key, string $auth_key, string $secure_auth_key ): ?string {
		if ( null !== $amalfi_key && '' !== $amalfi_key ) {
			$material = 'amalfi-connect/v1/key|' . $amalfi_key;
		} elseif ( '' !== $auth_key && '' !== $secure_auth_key ) {
			$material = 'amalfi-connect/v1/salts|' . $auth_key . '|' . $secure_auth_key;
		} else {
			return null;
		}
		return sodium_crypto_generichash( $material, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	public static function seal( string $secret_key, string $enc_key ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		return Jws::b64url( $nonce . sodium_crypto_secretbox( $secret_key, $nonce, $enc_key ) );
	}

	/** Plaintext key, or null if the sealed value is damaged or the site's key changed. */
	public static function open( string $sealed, string $enc_key ): ?string {
		$raw = Jws::b64url_decode( $sealed );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $enc_key );
		return false === $plain ? null : $plain;
	}
}
