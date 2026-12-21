<?php
/**
 * The real Handoff_EnvironmentInterface: the current request and person in WordPress. Built by cyan.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || exit;

final class Wp_Handoff_Environment implements Handoff_EnvironmentInterface {

	private Plugin $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function is_logged_in(): bool {
		return is_user_logged_in();
	}

	public function user_id(): int {
		return (int) get_current_user_id();
	}

	public function user_login(): string {
		return (string) wp_get_current_user()->user_login;
	}

	public function verify_nonce( string $nonce, string $action ): bool {
		return false !== wp_verify_nonce( $nonce, $action );
	}

	/**
	 * The user's OWN roles and capabilities on this site (Handoff_Capability::grants), never
	 * current_user_can(): a super admin passes that for every capability on every site, and the
	 * hourly audit and the revocation hooks judge by the same stored data.
	 */
	public function can_handoff(): bool {
		$uid = (int) get_current_user_id();
		return $uid > 0 && Handoff_Capability::grants( Plugin::user_caps_here( $uid ), Plugin::roles_here() );
	}

	public function is_multisite(): bool {
		return is_multisite();
	}

	public function is_member_of_site(): bool {
		return is_user_member_of_blog( get_current_user_id(), get_current_blog_id() );
	}

	public function handoff_enabled(): bool {
		return $this->plugin->handoff_info()['enabled'];
	}

	public function page_offered( string $page ): bool {
		foreach ( $this->plugin->menu_items() as $item ) {
			if ( $item['page'] === $page ) {
				return true;
			}
		}
		return false;
	}

	public function phase1_url( string $page ): string {
		$s = Plugin::manager()->state();
		if ( empty( $s['connection_id'] ) || empty( $s['base_url'] ) ) {
			return '';
		}
		return Menu_Builder::open_url( (string) $s['base_url'], (string) $s['connection_id'], $page );
	}

	public function site_url(): string {
		return home_url();
	}

	public function login_url(): string {
		return wp_login_url();
	}
}
