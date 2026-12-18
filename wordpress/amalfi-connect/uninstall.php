<?php
/**
 * Disconnects from Amalfi (best effort) and removes everything the plugin stored.
 * Built by cyan.
 *
 * @package AmalfiConnect
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

define( 'AMALFI_CONNECT_DIR', plugin_dir_path( __FILE__ ) );
require_once AMALFI_CONNECT_DIR . 'includes/autoload.php';

try {
	// Tells Amalfi to revoke this site (design 9.6). Local state is cleared even if Amalfi is unreachable.
	\AmalfiConnect\Plugin::manager()->disconnect( false );
} catch ( \Throwable $e ) {
	unset( $e );
}

try {
	// Switch the CiviCRM extension's sending off and drop its secret, so it does not keep queueing
	// and failing against a connection that no longer exists. Best effort; the extension stays installed.
	( new \AmalfiConnect\Civi_Sync() )->stop_sending();
} catch ( \Throwable $e ) {
	unset( $e );
}

delete_option( 'amalfi_connect_settings' );
delete_option( 'amalfi_connect_state' );
delete_transient( 'amalfi_connect_features' );
// The CiviCRM extension stays installed (sending is switched off above). Uninstall it in CiviCRM
// (Administer > System Settings > Extensions) if wanted.
