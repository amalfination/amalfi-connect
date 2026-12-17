<?php
/**
 * Where the connection state lives (a WordPress option in production, an array in tests).
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

interface State_StoreInterface {

	public function load(): array;

	public function save( array $state ): void;

	public function clear(): void;
}
