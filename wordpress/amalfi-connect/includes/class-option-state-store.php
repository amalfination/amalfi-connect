<?php
/**
 * State in one non-autoloaded option. Holds the SEALED private key, never the plain one.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || exit;

final class Option_State_Store implements State_StoreInterface {

	const OPTION = 'amalfi_connect_state';

	public function load(): array {
		$s = get_option( self::OPTION, array() );
		return is_array( $s ) ? $s : array();
	}

	public function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	public function clear(): void {
		delete_option( self::OPTION );
	}
}
