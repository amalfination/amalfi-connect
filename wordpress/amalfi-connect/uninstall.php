<?php
/**
 * Disconnects from Amalfi (best effort) and removes everything the plugin stored. On a multisite
 * network it does this for every site. Built by cyan.
 *
 * @package AmalfiConnect
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

define( 'AMALFI_CONNECT_DIR', plugin_dir_path( __FILE__ ) );
require_once AMALFI_CONNECT_DIR . 'includes/autoload.php';

$amalfi_uninstaller = new \AmalfiConnect\Uninstaller(
	new \AmalfiConnect\Wp_Site_Operations(),
	static function (): array {
		// Page through the network so a large one is not read in one go.
		$ids    = array();
		$offset = 0;
		do {
			$page = get_sites(
				array(
					'fields' => 'ids',
					'number' => 100,
					'offset' => $offset,
				)
			);
			$ids  = array_merge( $ids, $page );
			$offset += 100;
		} while ( count( $page ) === 100 );
		return $ids;
	},
	'switch_to_blog',
	'restore_current_blog'
);

if ( is_multisite() ) {
	// Every site: disconnect from Amalfi, switch sending off, delete that site's options. A failing
	// site does not stop the rest. (On a network sharing one CiviCRM the sending setting is one and
	// the same, so switching it off per site is harmless.)
	$amalfi_uninstaller->clean_network();
} else {
	$amalfi_uninstaller->clean_current_site();
}
// The CiviCRM extension stays installed (sending is switched off above). Uninstall it in CiviCRM
// (Administer > System Settings > Extensions) if wanted.
