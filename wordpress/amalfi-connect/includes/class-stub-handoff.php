<?php
/**
 * Phase 1 hand-off: an ordinary link, no assertion. Phase 2 is later (design 9.5).
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

final class Stub_Handoff implements HandoffInterface {

	public function url_for( string $base_url, string $connection_id, string $page ): string {
		return Menu_Builder::open_url( $base_url, $connection_id, $page );
	}
}
