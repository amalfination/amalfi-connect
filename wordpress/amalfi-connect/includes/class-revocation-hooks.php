<?php
/**
 * Decides, for each WordPress event, whose Amalfination link must be revoked. Pure: WordPress is
 * reached only through Revocation_EnvironmentInterface. Built by cyan.
 *
 * A link is revoked (POST /api/v1/wp/links/revoke, through the Revocation_Queue) when a WordPress
 * user:
 *   - is deleted                                    delete_user, wpmu_delete_user (every site)
 *   - is removed from a site                        remove_user_from_blog (that site)
 *   - no longer holds amalfi_handoff after a change set_user_role, remove_user_role, and any
 *     to their own roles or capabilities            write of their capabilities meta (which is
 *                                                   how WP_User::remove_cap, add_role, set_role,
 *                                                   remove_role and remove_all_caps all store it)
 *   - loses it because their ROLE lost it           updated_option on the roles option: every
 *     (or the role was deleted)                     user of that role who no longer holds it
 *
 * Revoking someone who had no link is harmless (Amalfi answers revoked: 0), so where the previous
 * state is unknown the hooks lean to revoking. Only a change from holding to not holding counts.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Revocation_Hooks {

	/**
	 * Every WordPress action this class listens to: hook => [method, priority, accepted args].
	 * Plugin::boot() registers exactly these.
	 */
	const HOOKS = array(
		'delete_user'           => array( 'on_delete_user', 10, 1 ),
		'wpmu_delete_user'      => array( 'on_wpmu_delete_user', 10, 1 ),
		'remove_user_from_blog' => array( 'on_remove_user_from_blog', 10, 2 ),
		'set_user_role'         => array( 'on_set_user_role', 10, 3 ),
		'remove_user_role'      => array( 'on_remove_user_role', 10, 2 ),
		'update_user_meta'      => array( 'before_caps_change', 10, 3 ),
		'delete_user_meta'      => array( 'before_caps_change', 10, 3 ),
		'updated_user_meta'     => array( 'after_caps_change', 10, 4 ),
		'deleted_user_meta'     => array( 'after_caps_deleted', 10, 3 ),
		'updated_option'        => array( 'on_option_updated', 10, 3 ),
	);

	private Revocation_EnvironmentInterface $env;
	/** @var array<int,bool> user id => held the capability before the meta write in flight */
	private array $before = array();

	public function __construct( Revocation_EnvironmentInterface $env ) {
		$this->env = $env;
	}

	public function on_delete_user( $user_id ): void {
		$this->env->revoke_later( $this->env->current_site_id(), (int) $user_id );
	}

	/** Network deletion: the user's link on every site of the network they belonged to. */
	public function on_wpmu_delete_user( $user_id ): void {
		foreach ( $this->env->sites_of_user( (int) $user_id ) as $site_id ) {
			$this->env->revoke_later( (int) $site_id, (int) $user_id );
		}
	}

	public function on_remove_user_from_blog( $user_id, $site_id = 0 ): void {
		$site = (int) $site_id > 0 ? (int) $site_id : $this->env->current_site_id();
		$this->env->revoke_later( $site, (int) $user_id );
	}

	/** @param string[] $old_roles */
	public function on_set_user_role( $user_id, $role = '', $old_roles = array() ): void {
		$uid   = (int) $user_id;
		$now   = $this->env->user_caps( $uid );
		$roles = $this->env->roles();
		// Before: the old roles plus the user's own capability entries (set_role keeps those).
		$was = array_fill_keys( array_map( 'strval', is_array( $old_roles ) ? $old_roles : array() ), true );
		foreach ( $now as $name => $on ) {
			if ( ! isset( $roles[ $name ] ) ) {
				$was[ $name ] = $on;
			}
		}
		$this->revoke_if_lost( $uid, Handoff_Capability::grants( $was, $roles ), $now, $roles );
	}

	public function on_remove_user_role( $user_id, $role = '' ): void {
		$uid   = (int) $user_id;
		$now   = $this->env->user_caps( $uid );
		$roles = $this->env->roles();
		$was   = array_merge( $now, array( (string) $role => true ) );
		$this->revoke_if_lost( $uid, Handoff_Capability::grants( $was, $roles ), $now, $roles );
	}

	/** update_user_meta / delete_user_meta (before the write): remember whether they held it. */
	public function before_caps_change( $meta_id, $user_id, $meta_key ): void {
		if ( $meta_key !== $this->env->caps_meta_key() ) {
			return;
		}
		$uid                  = (int) $user_id;
		$this->before[ $uid ] = Handoff_Capability::grants( $this->env->user_caps( $uid ), $this->env->roles() );
	}

	/** updated_user_meta (after the write), with the new value. */
	public function after_caps_change( $meta_id, $user_id, $meta_key, $value = null ): void {
		if ( $meta_key !== $this->env->caps_meta_key() ) {
			return;
		}
		$uid = (int) $user_id;
		$now = is_array( $value ) ? $value : $this->env->user_caps( $uid );
		$had = $this->before[ $uid ] ?? true; // unknown: lean to revoking.
		unset( $this->before[ $uid ] );
		$this->revoke_if_lost( $uid, $had, $now, $this->env->roles() );
	}

	/** deleted_user_meta: the capabilities entry is gone, so they hold nothing on this site. */
	public function after_caps_deleted( $meta_ids, $user_id, $meta_key ): void {
		$this->after_caps_change( $meta_ids, $user_id, $meta_key, array() );
	}

	/** The roles option changed: every user of a role that lost the capability, who no longer holds it. */
	public function on_option_updated( $option, $old_value = null, $new_value = null ): void {
		if ( $option !== $this->env->roles_option_name() ) {
			return;
		}
		$site = $this->env->current_site_id();
		foreach ( Handoff_Capability::roles_that_lost( $old_value, $new_value ) as $role ) {
			foreach ( $this->env->users_with_role( $role ) as $uid ) {
				if ( ! Handoff_Capability::grants( $this->env->user_caps( (int) $uid ), $new_value ) ) {
					$this->env->revoke_later( $site, (int) $uid );
				}
			}
		}
	}

	/** @param array<string,mixed> $now_caps */
	private function revoke_if_lost( int $user_id, bool $had, array $now_caps, $roles ): void {
		if ( $had && ! Handoff_Capability::grants( $now_caps, $roles ) ) {
			$this->env->revoke_later( $this->env->current_site_id(), $user_id );
		}
	}
}
