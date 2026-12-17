<?php
/**
 * Builds the server-to-server bearer token (design 9.4): bound to one request by htm, htu and bh,
 * single use (jti), 60 seconds. Pure.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Client_Assertion {

	const LIFETIME = 60;

	/** base64url sha256 of the exact body ('' for GET). */
	public static function body_hash( string $body ): string {
		return Jws::b64url( hash( 'sha256', $body, true ) );
	}

	/**
	 * @param string $base_url      Amalfi origin.
	 * @param string $method        GET or POST.
	 * @param string $url           Full request URL (only its path is signed).
	 */
	public static function payload( string $connection_id, string $base_url, string $method, string $url, string $body, int $now, string $jti ): array {
		return array(
			'iss' => $connection_id,
			'aud' => rtrim( $base_url, '/' ) . '/api/v1/wp',
			'iat' => $now,
			'exp' => $now + self::LIFETIME,
			'jti' => $jti,
			'htm' => strtoupper( $method ),
			'htu' => (string) parse_url( $url, PHP_URL_PATH ),
			'bh'  => self::body_hash( $body ),
		);
	}

	public static function token( string $kid, string $secret_key, string $connection_id, string $base_url, string $method, string $url, string $body, int $now, string $jti ): string {
		return Jws::sign( Jws::TYP_CLIENT, $kid, self::payload( $connection_id, $base_url, $method, $url, $body, $now, $jti ), $secret_key );
	}

	/** Proof of possession: connect (code_sha256, site_url) or rotate (iss = the connection id, no code). */
	public static function pop( string $secret_key, string $aud, ?string $code, ?string $site_url, int $now, ?string $iss = null ): string {
		$p = array( 'aud' => $aud );
		if ( null !== $code ) {
			$p['code_sha256'] = hash( 'sha256', $code );
		}
		if ( null !== $site_url ) {
			$p['site_url'] = $site_url;
		}
		if ( null !== $iss ) {
			$p['iss'] = $iss;
		}
		$p['iat'] = $now;
		$p['exp'] = $now + self::LIFETIME;
		return Jws::sign( Jws::TYP_POP, '', $p, $secret_key );
	}
}
