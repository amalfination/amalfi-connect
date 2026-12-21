<?php
/**
 * An array kept in one non-autoloaded option of the current site (used for the revocation queue).
 * Built by cyan.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || exit;

final class Option_Array_Store implements State_StoreInterface {

	private string $option;

	public function __construct( string $option ) {
		$this->option = $option;
	}

	public function load(): array {
		$s = get_option( $this->option, array() );
		return is_array( $s ) ? $s : array();
	}

	public function save( array $state ): void {
		update_option( $this->option, $state, false );
	}

	public function clear(): void {
		delete_option( $this->option );
	}
}
