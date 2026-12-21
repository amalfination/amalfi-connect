<?php
/**
 * What the click handler needs to know about the request and the person, so Handoff_Handler is
 * testable without WordPress. Wp_Handoff_Environment is the real one. Built by cyan.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

interface Handoff_EnvironmentInterface {

	public function is_logged_in(): bool;

	public function user_id(): int;

	public function user_login(): string;

	/** wp_verify_nonce for this person and action. */
	public function verify_nonce( string $nonce, string $action ): bool;

	/**
	 * Whether the current user holds amalfi_handoff from their OWN roles and capabilities
	 * (Handoff_Capability::grants). Never current_user_can(): that gives a super admin the blanket
	 * pass on every site, which would mint hand-offs the site's chosen roles do not allow.
	 */
	public function can_handoff(): bool;

	public function is_multisite(): bool;

	/** is_user_member_of_blog() for the current user and this site. */
	public function is_member_of_site(): bool;

	/** Amalfi says the hand-off is switched on for this connection (cached /connection answer). */
	public function handoff_enabled(): bool;

	/** The page is one of the features Amalfi switched on for the campaign. */
	public function page_offered( string $page ): bool;

	/** The Phase 1 link for a page, or '' when the site is not connected. */
	public function phase1_url( string $page ): string;

	/** home_url(), exactly as sent at connect. */
	public function site_url(): string;

	/** Where a signed-out person signs in to this site. */
	public function login_url(): string;
}
