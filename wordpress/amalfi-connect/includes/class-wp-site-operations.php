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

	public function is_connected(): bool {
		$s = get_option( Option_State_Store::OPTION, array() );
		return is_array( $s ) && ! empty( $s );
	}

	public function disconnect(): void {
		// Tells Amalfi to revoke this site (design 9.6). Local state is cleared even if Amalfi is unreachable.
		Plugin::manager()->disconnect( false );
	}

	public function stop_sending(): void {
		// Switch the CiviCRM extension's sending off and drop its secret, so it does not keep queueing
		// and failing against a connection that no longer exists. The extension stays installed.
		( new Civi_Sync() )->stop_sending();
	}

	public function delete_options(): void {
		delete_option( Plugin::OPTION_SETTINGS );
		delete_option( Option_State_Store::OPTION );
		delete_transient( Plugin::TRANSIENT_FEAT );
	}
}
