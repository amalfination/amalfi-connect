<?php
/**
 * Turns "open this Amalfi page" into the URL the browser should visit.
 *
 * Phase 1 (this version): a plain link, Amalfi uses its normal sign-in. Phase 2 (design 9.5, later)
 * replaces the implementation with a nonce- and capability-checked handler that mints a signed
 * hand-off assertion at click time. Keep it behind this interface.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

interface HandoffInterface {

	/** @return string URL for the browser to open. */
	public function url_for( string $base_url, string $connection_id, string $page ): string;
}
