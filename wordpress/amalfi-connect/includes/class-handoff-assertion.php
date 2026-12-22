<?php
/**
 * The Phase 2 hand-off token (amalfi-handoff+jwt). Pure: no WordPress calls. Built by cyan.
 *
 * Minted ONLY when a signed-in user clicks an Amalfination link (Handoff_Handler), never when a
 * page is drawn. It names this site's connection and the WordPress user who clicked, lives 60
 * seconds, is single use (jti) and is posted by the browser to {BASE}/wp/handoff.
 *
 *   header   {"alg":"EdDSA","typ":"amalfi-handoff+jwt","kid":"wpk_..."}
 *   payload  {"iss","aud","iat","exp","jti","sub","page","wp_site","wp_login"?}  in this order
 *
 * The payload is exactly the server's contract. It carries no email address and no CiviCRM
 * contact id: Amalfination refuses a token that does (personal data in a token that passes through
 * browsers is not needed for anything). `wp_login` is for display on the link confirmation page
 * only, and is left out when it is not one the server would accept.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Handoff_Assertion {

	const LIFETIME  = 60;
	const PATH      = '/wp/handoff';
	const LOGIN_MAX = 60;

	/** The endpoint the token is for, and the form's action: {BASE}/wp/handoff. */
	public static function audience( string $base_url ): string {
		return rtrim( $base_url, '/' ) . self::PATH;
	}

	/**
	 * `wp_login` as the server accepts it, or '' to leave it out: at most 60 characters, not only
	 * spaces, and no control, format (bidi, zero-width), private-use, unassigned or line/paragraph
	 * separator character (any of which could make one login look like another).
	 */
	public static function clean_login( string $login ): string {
		if ( '' === $login || '' === trim( $login ) || 1 !== preg_match( '//u', $login ) ) {
			return '';
		}
		if ( preg_match_all( '/./su', $login ) > self::LOGIN_MAX ) {
			return '';
		}
		if ( 0 !== preg_match( '/[\p{Cc}\p{Cf}\p{Cs}\p{Co}\p{Cn}\p{Zl}\p{Zp}]/u', $login ) ) {
			return '';
		}
		return $login;
	}

	/**
	 * @param int    $wp_user_id The WordPress user who clicked (> 0).
	 * @param string $page       A page key from the features list.
	 * @param string $wp_site    home_url() of this site, as sent at connect.
	 * @throws \InvalidArgumentException For a user id or page key that could never be valid.
	 */
	public static function payload( string $connection_id, string $base_url, int $wp_user_id, string $page, string $wp_site, string $wp_login, int $now, string $jti ): array {
		if ( $wp_user_id < 1 ) {
			throw new \InvalidArgumentException( 'no user' );
		}
		if ( 1 !== preg_match( Menu_Builder::PAGE_KEY, $page ) ) {
			throw new \InvalidArgumentException( 'page' );
		}
		$p = array(
			'iss'     => $connection_id,
			'aud'     => self::audience( $base_url ),
			'iat'     => $now,
			'exp'     => $now + self::LIFETIME,
			'jti'     => $jti,
			'sub'     => (string) $wp_user_id,
			'page'    => $page,
			'wp_site' => $wp_site,
		);
		$login = self::clean_login( $wp_login );
		if ( '' !== $login ) {
			$p['wp_login'] = $login;
		}
		return $p;
	}

	public static function token( string $kid, string $secret_key, string $connection_id, string $base_url, int $wp_user_id, string $page, string $wp_site, string $wp_login, int $now, string $jti ): string {
		return Jws::sign( Jws::TYP_HANDOFF, $kid, self::payload( $connection_id, $base_url, $wp_user_id, $page, $wp_site, $wp_login, $now, $jti ), $secret_key );
	}
}
