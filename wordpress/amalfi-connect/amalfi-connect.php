<?php
/**
 * Plugin Name:       Amalfi Connect
 * Description:       Connects this WordPress site to one Amalfi campaign: sets up CiviCRM to Amalfi sync and adds an Amalfi menu that opens Amalfi pages.
 * Version:           0.1.0-alpha1
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            Amalfination
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       amalfi-connect
 *
 * Built by cyan (backlog A-110). Phase 1 of the sign-in design (connect, features, sync secret, menu
 * links). The Phase 2 sign-in hand-off is later. See README.md.
 *
 * @package AmalfiConnect
 */

defined( 'ABSPATH' ) || exit;

define( 'AMALFI_CONNECT_VERSION', '0.1.0-alpha1' );
define( 'AMALFI_CONNECT_FILE', __FILE__ );
define( 'AMALFI_CONNECT_DIR', plugin_dir_path( __FILE__ ) );

require_once AMALFI_CONNECT_DIR . 'includes/autoload.php';

register_activation_hook( __FILE__, array( \AmalfiConnect\Plugin::class, 'activate' ) );

add_action(
	'plugins_loaded',
	static function () {
		\AmalfiConnect\Plugin::instance()->boot();
	}
);
