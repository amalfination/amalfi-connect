<?php
/**
 * Rows kept one per key, so writers touching different keys never overwrite each other (a
 * WordPress option per row in production, an array in tests). Built by cyan.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

interface Row_StoreInterface {

	/** @return array<string,array<string,mixed>> key => row, oldest first. */
	public function all(): array;

	/** Create the row unless one exists already (an existing row is kept as it is). */
	public function add( string $key, array $row ): void;

	/** Create or replace the row. */
	public function put( string $key, array $row ): void;

	public function delete( string $key ): void;
}
