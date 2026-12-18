<?php
/**
 * What uninstall does for ONE WordPress site, behind a seam so the multisite loop can be tested.
 * Built by cyan.
 *
 * @package AmalfiConnect
 */

namespace AmalfiConnect;

defined( 'ABSPATH' ) || defined( 'AMALFI_CONNECT_TESTS' ) || exit;

interface Site_OperationsInterface {

	/** Does the current site hold any of the plugin's options? */
	public function has_options(): bool;

	/** Does the current site hold a connection to Amalfi, in any status (pending, active or revoked)? */
	public function is_connected(): bool;

	/** Tell Amalfi (best effort) and clear local connection state. */
	public function disconnect(): void;

	/** Switch the CiviCRM extension's sending off. */
	public function stop_sending(): void;

	/** Delete the plugin's options and transient on the current site. */
	public function delete_options(): void;
}
