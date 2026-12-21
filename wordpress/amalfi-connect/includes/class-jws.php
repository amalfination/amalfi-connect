<?php
/**
 * Compact JWS (EdDSA / Ed25519) signing per design section 9.2. Pure: needs only ext-sodium.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Jws {

	const TYP_POP    = 'amalfi-pop+jwt';
	const TYP_CLIENT = 'amalfi-client+jwt';
	/** Phase 2: the browser hand-off, minted when a signed-in user clicks (Handoff_Assertion). */
	const TYP_HANDOFF = 'amalfi-handoff+jwt';

	public static function b64url( string $raw ): string {
		return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
	}

	public static function b64url_decode( string $s ): string|false {
		return base64_decode( strtr( $s, '-_', '+/' ), true );
	}

	/** Header is exactly {"alg","typ","kid"} in that order; kid is omitted when empty (proof of possession). */
	public static function sign( string $typ, string $kid, array $payload, string $secret_key ): string {
		$header = array(
			'alg' => 'EdDSA',
			'typ' => $typ,
		);
		if ( '' !== $kid ) {
			$header['kid'] = $kid;
		}
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
		$input = self::b64url( json_encode( $header, $flags ) ) . '.' . self::b64url( json_encode( $payload, $flags ) );
		return $input . '.' . self::b64url( sodium_crypto_sign_detached( $input, $secret_key ) );
	}

	/** Verify a token (used by tests and vectors; the server is the real verifier). */
	public static function verify( string $jws, string $public_key ): ?array {
		$parts = explode( '.', $jws );
		if ( 3 !== count( $parts ) ) {
			return null;
		}
		$sig = self::b64url_decode( $parts[2] );
		if ( false === $sig || 64 !== strlen( $sig ) || ! sodium_crypto_sign_verify_detached( $sig, $parts[0] . '.' . $parts[1], $public_key ) ) {
			return null;
		}
		$payload = json_decode( (string) self::b64url_decode( $parts[1] ), true );
		return is_array( $payload ) ? $payload : null;
	}
}
