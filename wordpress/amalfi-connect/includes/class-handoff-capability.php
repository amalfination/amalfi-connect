<?php
/**
 * The `amalfi_handoff` capability: who may be handed off to Amalfination. Pure. Built by cyan.
 *
 * Nobody holds it until a site administrator picks roles on the settings page. These helpers
 * mirror how WordPress works out a user's capabilities (role capabilities first, then the user's
 * own capability entries, which can grant or deny), so the plugin can tell, from the stored data
 * alone, whether a change took the capability away from someone. A super admin's blanket pass is
 * deliberately NOT counted: the click handler also requires membership of the site.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Handoff_Capability {

	const CAP = 'amalfi_handoff';

	/**
	 * @param mixed $roles A roles option: role => array{capabilities: array<string,bool>, ...}.
	 * @return array<string,bool> role => grants the capability.
	 */
	public static function roles_granting( $roles ): array {
		$out = array();
		if ( ! is_array( $roles ) ) {
			return $out;
		}
		foreach ( $roles as $role => $def ) {
			$caps         = is_array( $def ) && isset( $def['capabilities'] ) && is_array( $def['capabilities'] ) ? $def['capabilities'] : array();
			$out[ (string) $role ] = ! empty( $caps[ self::CAP ] );
		}
		return $out;
	}

	/**
	 * Whether a user's capabilities entry (the `<prefix>capabilities` user meta: role => true and
	 * capability => bool) grants amalfi_handoff under the given roles option.
	 *
	 * @param mixed $user_caps
	 * @param mixed $roles
	 */
	public static function grants( $user_caps, $roles ): bool {
		if ( ! is_array( $user_caps ) ) {
			return false;
		}
		$granting = self::roles_granting( $roles );
		$all      = array();
		foreach ( $user_caps as $name => $on ) {
			if ( $on && isset( $granting[ (string) $name ] ) ) {
				$all[ self::CAP ] = ( $all[ self::CAP ] ?? false ) || $granting[ (string) $name ];
			}
		}
		// The user's own entries override the roles', as in WP_User::get_role_caps().
		if ( array_key_exists( self::CAP, $user_caps ) ) {
			$all[ self::CAP ] = (bool) $user_caps[ self::CAP ];
		}
		return ! empty( $all[ self::CAP ] );
	}

	/**
	 * May this user be handed off from this site? The one rule for the click handler, the menus
	 * and the hourly audit: the user exists, on multisite is a member of this site, and their OWN
	 * roles and capabilities grant amalfi_handoff. A super admin's blanket pass and capabilities
	 * added on the fly by filters do not count, so minting and revocation always agree.
	 *
	 * @param mixed $user_caps
	 * @param mixed $roles
	 */
	public static function allowed( bool $exists, bool $multisite, bool $member, $user_caps, $roles ): bool {
		return $exists && ( ! $multisite || $member ) && self::grants( $user_caps, $roles );
	}

	/**
	 * Roles that granted the capability in $old and do not in $new (taken away, or the role deleted).
	 *
	 * @param mixed $old
	 * @param mixed $new
	 * @return string[]
	 */
	public static function roles_that_lost( $old, $new ): array {
		$before = self::roles_granting( $old );
		$after  = self::roles_granting( $new );
		$lost   = array();
		foreach ( $before as $role => $granted ) {
			if ( $granted && empty( $after[ $role ] ) ) {
				$lost[] = $role;
			}
		}
		return $lost;
	}

	/**
	 * What the settings form asks for: the capability added to exactly the chosen roles and taken
	 * from every other. Unknown role names in the choice are ignored.
	 *
	 * @param string[] $chosen
	 * @param mixed    $roles
	 * @return array{add:string[],remove:string[]}
	 */
	public static function plan( array $chosen, $roles ): array {
		$granting = self::roles_granting( $roles );
		$chosen   = array_flip( array_map( 'strval', $chosen ) );
		$add      = array();
		$remove   = array();
		foreach ( $granting as $role => $granted ) {
			if ( isset( $chosen[ $role ] ) && ! $granted ) {
				$add[] = $role;
			} elseif ( ! isset( $chosen[ $role ] ) && $granted ) {
				$remove[] = $role;
			}
		}
		return array(
			'add'    => $add,
			'remove' => $remove,
		);
	}
}
