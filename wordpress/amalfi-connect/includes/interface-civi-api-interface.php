<?php
/**
 * The few CiviCRM API calls the plugin makes, behind a seam so tests can fake them.
 *
 * APIv4 `Extension` only has get/getFields/getActions (CiviCRM 6.21); refresh and install exist
 * only in APIv3, so extension management uses v3 and status reading uses v4.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

interface Civi_ApiInterface {

	/** Is CiviCRM loaded and are both API entry points available? */
	public function ready(): bool;

	/** @return array<int,array<string,mixed>> Rows. Throws on error. */
	public function v4( string $entity, string $action, array $params = array() ): array;

	/** @return array<string,mixed> Throws on error. */
	public function v3( string $entity, string $action, array $params = array() ): array;
}
