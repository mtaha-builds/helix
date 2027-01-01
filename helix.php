<?php
/**
 * Plugin Name:       Helix
 * Plugin URI:        https://github.com/mtaha-builds/helix
 * Description:       Site care for WordPress: diagnostics, health rating, security, performance, SEO, accessibility, content and maintenance tools in one read-only-by-default dashboard.
 * Version:           2.0.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Muhammad Taha
 * Author URI:        https://github.com/mtaha-builds
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       helix
 * Domain Path:       /languages
 *
 * @package Helix
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'HELIX_VERSION' ) ) {
	return;
}

define( 'HELIX_VERSION', '2.0.0' );
// 4: Renamed malware_actions.stored → stored_path (the previous column name
// collided with a MySQL reserved word in some environments). Bumping this
// forces dbDelta to re-evaluate the schema on upgrade so existing installs
// receive the new column without any manual intervention.
define( 'HELIX_DB_VERSION', '4' );
define( 'HELIX_FILE', __FILE__ );
define( 'HELIX_DIR', plugin_dir_path( __FILE__ ) );
define( 'HELIX_URL', plugin_dir_url( __FILE__ ) );
define( 'HELIX_PREFIX', 'HLX' );

require_once HELIX_DIR . 'includes/Autoloader.php';

\Helix\Autoloader::register();

register_activation_hook( __FILE__, array( '\Helix\Core\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\Helix\Core\Deactivator', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		\Helix\Core\Plugin::instance()->boot();
	}
);
