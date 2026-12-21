<?php
/**
 * The real Revocation_EnvironmentInterface. Built by cyan.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || exit;

final class Wp_Revocation_Environment implements Revocation_EnvironmentInterface {

	private Plugin $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function current_site_id(): int {
		return (int) get_current_blog_id();
	}

	public function caps_meta_key(): string {
		global $wpdb;
		return $wpdb->get_blog_prefix() . 'capabilities';
	}

	public function roles_option_name(): string {
		global $wpdb;
		return $wpdb->get_blog_prefix() . 'user_roles';
	}

	public function roles(): array {
		$r = get_option( $this->roles_option_name(), array() );
		return is_array( $r ) ? $r : array();
	}

	public function user_caps( int $user_id ): array {
		$caps = get_user_meta( $user_id, $this->caps_meta_key(), true );
		return is_array( $caps ) ? $caps : array();
	}

	public function users_with_role( string $role ): array {
		return array_map(
			'intval',
			get_users(
				array(
					'role'    => $role,
					'fields'  => 'ID',
					'blog_id' => get_current_blog_id(),
				)
			)
		);
	}

	public function sites_of_user( int $user_id ): array {
		if ( ! is_multisite() ) {
			return array( (int) get_current_blog_id() );
		}
		return array_map( 'intval', array_keys( get_blogs_of_user( $user_id, true ) ) );
	}

	/** Queued only where that site is actively connected: elsewhere there is no link to revoke. */
	public function revoke_later( int $site_id, int $user_id ): void {
		$switched = is_multisite() && $site_id !== (int) get_current_blog_id();
		if ( $switched ) {
			switch_to_blog( $site_id );
		}
		try {
			if ( 'active' === Plugin::manager()->status() ) {
				( new Revocation_Queue( new Option_Array_Store( Revocation_Queue::OPTION ) ) )->add( $user_id );
				$this->plugin->revocations_touched( $site_id );
			}
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}
}
