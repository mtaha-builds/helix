<?php
/**
 * Plugin Name: Helix Shield early loader
 * Description: Runs the Helix firewall before other plugins. Installed from Helix > Shield; delete this file to stop it.
 *
 * Shipped verbatim inside the plugin and copied to wp-content/mu-plugins/
 * on explicit user consent. No code is generated at install time.
 *
 * @package Helix
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'HELIX_DISABLE_SHIELD' ) && HELIX_DISABLE_SHIELD ) {
	return;
}

if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	return;
}

$helix_shield_plugin   = WP_PLUGIN_DIR . '/helix/helix.php';
$helix_shield_basename = 'helix/helix.php';

$helix_shield_active = (array) get_option( 'active_plugins', array() );
if ( ! is_readable( $helix_shield_plugin ) || ! in_array( $helix_shield_basename, $helix_shield_active, true ) ) {
	unset( $helix_shield_plugin, $helix_shield_basename, $helix_shield_active );
	return;
}
unset( $helix_shield_active );

require_once dirname( $helix_shield_plugin ) . '/includes/Autoloader.php';
\Helix\Autoloader::register();

if ( class_exists( '\\Helix\\Features\\Shield\\Firewall' ) ) {
	\Helix\Features\Shield\Firewall::early();
}

unset( $helix_shield_plugin, $helix_shield_basename );
