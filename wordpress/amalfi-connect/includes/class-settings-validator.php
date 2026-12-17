<?php
/**
 * Pure logic (no WordPress calls): validate the settings and connect forms.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Settings_Validator {

	const DEFAULT_BASE_URL = 'https://amalfination.com';

	/** Empty input means the default. Returns null when invalid (https only, no path, user info, query). */
	public static function normalise_base_url( string $url ): ?string {
		$url = trim( $url );
		if ( '' === $url ) {
			return self::DEFAULT_BASE_URL;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || ( $parts['scheme'] ?? '' ) !== 'https' || empty( $parts['host'] ) ) {
			return null;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}
		if ( isset( $parts['path'] ) && '' !== trim( $parts['path'], '/' ) ) {
			return null;
		}
		return 'https://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	/**
	 * This site's own address as Amalfi accepts it: https, or http only for a machine-local or .test
	 * host (plugin development). Mirrors the server's rule, so a refusal is explained before any call.
	 */
	public static function site_url_ok( string $url ): bool {
		$parts = parse_url( trim( $url ) );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( rtrim( (string) $parts['host'], '.' ) );
		if ( 'https' === $scheme ) {
			return true;
		}
		return 'http' === $scheme && ( 'localhost' === $host || '127.0.0.1' === $host || substr( $host, -10 ) === '.localhost' || substr( $host, -5 ) === '.test' );
	}

	/** AMC- plus 24 base32 characters (RFC 4648, case-insensitive). Spaces are tolerated around it. */
	public static function is_connection_code( string $code ): bool {
		return 1 === preg_match( '/^AMC-[A-Z2-7]{24}$/', self::normalise_code( $code ) );
	}

	public static function normalise_code( string $code ): string {
		return strtoupper( trim( $code ) );
	}

	public static function is_division_id( string $id ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id );
	}

	/** The webhook receiver address Amalfi must return for a campaign. '' if the division id is malformed. */
	public static function webhook_url( string $base_url, string $division_id ): string {
		if ( '' === $base_url || ! self::is_division_id( $division_id ) ) {
			return '';
		}
		return rtrim( $base_url, '/' ) . '/api/v1/webhooks/civicrm/cib/' . $division_id;
	}
}
