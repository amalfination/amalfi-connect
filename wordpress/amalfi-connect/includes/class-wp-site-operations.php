<?php
/**
 * The real per-site uninstall steps, for whichever site WordPress is currently on. Built by cyan.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || exit;

final class Wp_Site_Operations implements Site_OperationsInterface {

	public function has_options(): bool {
		return false !== get_option( Plugin::OPTION_SETTINGS, false ) || false !== get_option( Option_State_Store::OPTION, false );
	}

	/** Any stored connection, whatever its status (pending, active or revoked). */
	public function is_connected(): bool {
		$s = get_option( Option_State_Store::OPTION, array() );
		return is_array( $s ) && ! empty( $s['connection_id'] );
	}

	public function disconnect(): void {
		// Tells Amalfi to revoke this site (design 9.6). Local state is cleared even if Amalfi is unreachable.
		Plugin::manager()->disconnect( false );
	}

	public function stop_sending(): void {
		// Switch the CiviCRM extension's sending off and drop its secret, so it does not keep queueing
		// and failing against a connection that no longer exists, but ONLY when it sends to this
		// site's own campaign: on a CiviCRM shared with another site the sending may be that site's.
		// Runs before disconnect(), which clears the stored campaign. The extension stays installed.
		$s = get_option( Option_State_Store::OPTION, array() );
		if ( ! is_array( $s ) || empty( $s['base_url'] ) || empty( $s['division_id'] ) ) {
			return;
		}
		$sync = new Civi_Sync();
		if ( $sync->targets( Settings_Validator::webhook_url( (string) $s['base_url'], (string) $s['division_id'] ) ) ) {
			$sync->stop_sending();
		}
	}

	public function delete_options(): void {
		delete_option( Plugin::OPTION_SETTINGS );
		delete_option( Option_State_Store::OPTION );
		delete_transient( Plugin::TRANSIENT_FEAT );
		// Phase 2. The disconnect above revoked every link of the connection in Amalfi, so the
		// revocation queue and the capability can simply go (no hooks run during uninstall).
		delete_transient( Plugin::TRANSIENT_HANDOFF );
		delete_option( Plugin::OPTION_HANDOFF_ROLES );
		( new Option_Row_Store( Revocation_Queue::PREFIX ) )->clear();
		( new Option_Row_Store( Handoff_Audit::PREFIX ) )->clear();
		wp_clear_scheduled_hook( Plugin::CRON_REVOKE );
		foreach ( array_keys( wp_roles()->roles ) as $role ) {
			$r = get_role( (string) $role );
			if ( $r && $r->has_cap( Handoff_Capability::CAP ) ) {
				$r->remove_cap( Handoff_Capability::CAP );
			}
		}
	}
}
