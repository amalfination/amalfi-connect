<?php
/**
 * What Revocation_Hooks needs from WordPress, so it is testable without it. Built by cyan.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

interface Revocation_EnvironmentInterface {

	public function current_site_id(): int;

	/** The user meta key holding capabilities on the current site (`<prefix>capabilities`). */
	public function caps_meta_key(): string;

	/** The option holding the current site's roles (`<prefix>user_roles`). */
	public function roles_option_name(): string;

	/** @return array<string,mixed> the current site's roles option. */
	public function roles(): array;

	/** @return array<string,bool> the user's capabilities meta on the current site. */
	public function user_caps( int $user_id ): array;

	/** @return int[] users who have the role on the current site. */
	public function users_with_role( string $role ): array;

	/** @return int[] the sites a user belongs to (multisite; [current] otherwise). */
	public function sites_of_user( int $user_id ): array;

	/** Queue a revocation on that site's connection (only when that site is actively connected). */
	public function revoke_later( int $site_id, int $user_id ): void;
}
