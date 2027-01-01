<?php
/**
 * Helix page cache drop-in.
 *
 * Installed by the Helix plugin (Speed feature). Switch the page cache off in
 * Helix, or delete this file, to remove it.
 *
 * This file is shipped verbatim inside the plugin and copied to
 * wp-content/advanced-cache.php on install. It contains no generated code:
 * the cache server it hands off to lives inside the plugin, and the paths
 * it looks at are derived from WordPress core constants at runtime.
 *
 * @package Helix
 */

defined( 'ABSPATH' ) || exit;

if ( defined( 'HELIX_DISABLE_SPEED' ) && HELIX_DISABLE_SPEED ) {
	return;
}

/*
 * Locate the Helix plugin's serve.php without assuming a hard-coded install
 * path. Search, in order: an explicit HELIX_SPEED_SERVE constant, the active
 * and must-use plugin folders, and any custom WP_PLUGIN_DIR.
 */
$helix_speed_candidates = array();
if ( defined( 'HELIX_SPEED_SERVE' ) ) {
	$helix_speed_candidates[] = (string) HELIX_SPEED_SERVE;
}
if ( defined( 'WP_PLUGIN_DIR' ) ) {
	$helix_speed_candidates[] = WP_PLUGIN_DIR . '/helix/includes/Features/Speed/serve.php';
}
if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
	$helix_speed_candidates[] = WPMU_PLUGIN_DIR . '/helix/includes/Features/Speed/serve.php';
}
if ( defined( 'WP_CONTENT_DIR' ) ) {
	$helix_speed_candidates[] = WP_CONTENT_DIR . '/plugins/helix/includes/Features/Speed/serve.php';
}

foreach ( $helix_speed_candidates as $helix_speed_serve ) {
	if ( is_string( $helix_speed_serve ) && '' !== $helix_speed_serve && is_readable( $helix_speed_serve ) ) {
		include_once $helix_speed_serve;
		if ( function_exists( 'helix_speed_serve_from_config' ) && defined( 'WP_CONTENT_DIR' ) ) {
			helix_speed_serve_from_config( WP_CONTENT_DIR . '/cache/helix/config.php' );
		}
		break;
	}
}

unset( $helix_speed_candidates, $helix_speed_serve );
