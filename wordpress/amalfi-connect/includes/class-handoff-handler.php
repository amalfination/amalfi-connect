<?php
/**
 * The click handler for Phase 2's one-click hand-off: home_url( '/' )?amalfi_handoff=<page>&_wpnonce=...
 * It is served from the SITE's own address, never wp-admin, so the page that posts the token has
 * the connected site's origin, which is what Amalfi checks the form's Origin against.
 * Pure: everything it needs from WordPress comes through Handoff_EnvironmentInterface, and the
 * token is made by the $mint callable, so it is unit-tested. Built by cyan.
 *
 * In order, stopping at the first failure:
 *   1. signed in to this site                                   else 403, with a sign-in link
 *   2. the page key is well formed and one Amalfi offers        else 404
 *   3. the WordPress nonce for THIS page and person             else 403 (CSRF)
 *   4. current_user_can( 'amalfi_handoff' )                     else 403
 *   5. on multisite, a member of THIS site (a super admin passes every current_user_can on every
 *      site, so 4 alone would let a network operator mint hand-offs on any campaign's site)
 *                                                               else 403
 *   6. Amalfi has the hand-off switched on for this connection  else 302 to the Phase 1 link
 *   7. mint the token NOW (60 s life) and answer a page that posts it to Amalfi at once
 *
 * The token exists only in the answer to this one request. Every answer carries
 * `Cache-Control: no-store` (the token must never be cached or come back with the Back button),
 * `Referrer-Policy: strict-origin-when-cross-origin` (also as a meta tag; never `no-referrer`,
 * which makes browsers send `Origin: null`, and Amalfi refuses that), no framing, and a CSP that
 * allows only the one inline script, by hash. All output is escaped.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Handoff_Handler {

	const ACTION          = 'amalfi_handoff';
	const PAGE_PARAM      = 'amalfi_handoff';
	const NONCE_PARAM     = '_wpnonce';
	const REFERRER_POLICY = 'strict-origin-when-cross-origin';
	const FORM_ID         = 'amalfi-handoff';

	private Handoff_EnvironmentInterface $env;
	/** @var callable(int,string,string,string):Connection_Result (user id, login, page, site) */
	private $mint;

	public function __construct( Handoff_EnvironmentInterface $env, callable $mint ) {
		$this->env  = $env;
		$this->mint = $mint;
	}

	/** The nonce action for one page: a nonce for one page cannot open another. */
	public static function nonce_action( string $page ): string {
		return self::ACTION . ':' . $page;
	}

	/** @param array<string,mixed> $query The request's query ($_GET, unslashed). */
	public function handle( array $query ): Handoff_Response {
		if ( ! $this->env->is_logged_in() || $this->env->user_id() < 1 ) {
			return $this->page( 403, 'Sign in first', 'Sign in to this website, then use the link again.', $this->env->login_url(), 'Sign in' );
		}
		$page = isset( $query[ self::PAGE_PARAM ] ) && is_string( $query[ self::PAGE_PARAM ] ) ? $query[ self::PAGE_PARAM ] : '';
		if ( 1 !== preg_match( Menu_Builder::PAGE_KEY, $page ) || ! $this->env->page_offered( $page ) ) {
			return $this->page( 404, 'Not available', 'That Amalfination page is not available from this website.' );
		}
		$nonce = isset( $query[ self::NONCE_PARAM ] ) && is_string( $query[ self::NONCE_PARAM ] ) ? $query[ self::NONCE_PARAM ] : '';
		if ( '' === $nonce || ! $this->env->verify_nonce( $nonce, self::nonce_action( $page ) ) ) {
			return $this->page( 403, 'Link expired', 'This link has expired or did not come from this website. Go back, reload the page and use the link again.' );
		}
		if ( ! $this->env->can_handoff() ) {
			return $this->page( 403, 'Not allowed', 'Your account on this website is not allowed to open Amalfination pages. Ask the website administrator.' );
		}
		if ( $this->env->is_multisite() && ! $this->env->is_member_of_site() ) {
			return $this->page( 403, 'Not allowed', 'Your account is not a member of this website, so it cannot open this campaign\'s Amalfination pages.' );
		}
		if ( ! $this->env->handoff_enabled() ) {
			$url = $this->env->phase1_url( $page );
			if ( '' === $url ) {
				return $this->page( 503, 'Not connected', 'This website is not connected to Amalfination.' );
			}
			return $this->redirect( $url );
		}
		$r = ( $this->mint )( $this->env->user_id(), $this->env->user_login(), $page, $this->env->site_url() );
		if ( ! $r->ok || ! isset( $r->data['action'], $r->data['assertion'] ) ) {
			return $this->page( 503, 'Cannot open Amalfination', $r->message );
		}
		return $this->form( (string) $r->data['action'], (string) $r->data['assertion'] );
	}

	/* ---- answers ---- */

	public static function esc( string $s ): string {
		return htmlspecialchars( $s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
	}

	private static function script(): string {
		return 'document.getElementById("' . self::FORM_ID . '").submit();';
	}

	/** @return array<string,string> */
	private static function headers(): array {
		$script_hash = base64_encode( hash( 'sha256', self::script(), true ) );
		return array(
			'Content-Type'            => 'text/html; charset=utf-8',
			'Cache-Control'           => 'no-store, no-cache, must-revalidate, max-age=0, private',
			'Pragma'                  => 'no-cache',
			'Expires'                 => '0',
			'Referrer-Policy'         => self::REFERRER_POLICY,
			'X-Frame-Options'         => 'DENY',
			'X-Content-Type-Options'  => 'nosniff',
			'X-Robots-Tag'            => 'noindex, nofollow',
			'Content-Security-Policy' => "default-src 'none'; script-src 'sha256-" . $script_hash . "'; frame-ancestors 'none'; base-uri 'none'",
		);
	}

	private static function head( string $title ): string {
		return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
			. '<meta name="referrer" content="' . self::esc( self::REFERRER_POLICY ) . '">'
			. '<meta name="robots" content="noindex, nofollow">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . self::esc( $title ) . '</title></head><body>';
	}

	private function form( string $action, string $assertion ): Handoff_Response {
		$body = self::head( 'Opening Amalfination' )
			. '<form id="' . self::FORM_ID . '" method="post" action="' . self::esc( $action ) . '">'
			. '<input type="hidden" name="assertion" value="' . self::esc( $assertion ) . '">'
			. '<p>' . self::esc( 'Opening Amalfination. If nothing happens, press the button (it works for one minute).' ) . '</p>'
			. '<button type="submit">' . self::esc( 'Continue to Amalfination' ) . '</button>'
			. '</form><script>' . self::script() . '</script></body></html>';
		return new Handoff_Response( 200, self::headers(), $body );
	}

	private function page( int $status, string $title, string $message, string $link = '', string $link_text = '' ): Handoff_Response {
		$body = self::head( $title ) . '<h1>' . self::esc( $title ) . '</h1><p>' . self::esc( $message ) . '</p>';
		if ( '' !== $link ) {
			$body .= '<p><a href="' . self::esc( $link ) . '">' . self::esc( $link_text ) . '</a></p>';
		}
		return new Handoff_Response( $status, self::headers(), $body . '</body></html>' );
	}

	private function redirect( string $url ): Handoff_Response {
		$h             = self::headers();
		$h['Location'] = $url;
		return new Handoff_Response( 302, $h, '' );
	}
}
