<?php
/**
 * Plugin Name: Helix staging guard
 * Description: Added by Helix to this staging copy only. Requires login, blocks search engines and outgoing email, and marks the admin bar. Deleting the staging copy removes it.
 * Author: Muhammad Taha
 *
 * This file is SHIPPED VERBATIM inside the plugin package and copied
 * (never generated) into each staging copy's wp-content/mu-plugins/ folder.
 *
 * The two per-copy values the guard needs — the staging name and the live
 * site's URL — come from constants the staging builder writes into the
 * staging copy's wp-config.php (HELIX_STAGING, HELIX_STAGING_LIVE). That way
 * no code is generated at runtime, in keeping with WordPress.org's
 * "no creating executable PHP" guideline.
 *
 * @package Helix
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'HELIX_STAGING' ) ) {
	return; // Never active outside a staging copy.
}

if ( ! defined( 'HELIX_STAGING_LIVE' ) ) {
	define( 'HELIX_STAGING_LIVE', '' );
}

// Search engines: noindex everywhere, robots.txt disallows everything.
add_filter( 'pre_option_blog_public', static function () { return '0'; } );
add_filter( 'wp_robots', static function ( $robots ) {
	$robots['noindex']  = true;
	$robots['nofollow'] = true;
	return $robots;
} );
add_filter( 'robots_txt', static function () { return "User-agent: *\nDisallow: /\n"; }, 999 );
add_action( 'send_headers', static function () { header( 'X-Robots-Tag: noindex, nofollow', true ); } );

// Login required for every front-end and REST request.
add_action( 'template_redirect', static function () {
	if ( ! is_user_logged_in() && ! is_robots() && ! is_favicon() ) {
		auth_redirect();
	}
}, 0 );
add_filter( 'rest_authentication_errors', static function ( $result ) {
	if ( null === $result && ! is_user_logged_in() ) {
		return new WP_Error( 'helix_staging_login', 'Log in to use this staging copy.', array( 'status' => 401 ) );
	}
	return $result;
} );
add_filter( 'xmlrpc_enabled', '__return_false' );

// No email leaves a staging copy.
add_filter( 'pre_wp_mail', static function () { return false; }, 999 );

// STAGING badge in the admin bar, front end and admin.
add_action( 'admin_bar_menu', static function ( $bar ) {
	$name  = defined( 'HELIX_STAGING' ) ? (string) HELIX_STAGING : '';
	$title = 'STAGING' . ( '' !== $name ? ' — ' . $name : '' );
	$bar->add_node(
		array(
			'id'    => 'helix-staging',
			'title' => $title,
			'href'  => HELIX_STAGING_LIVE,
			'meta'  => array(
				'title' => 'This is a staging copy. Changes here do not affect the live site until you push them from Helix on the live site.',
			),
		)
	);
}, 1 );

$helix_staging_css = static function () {
	echo '<style id="helix-staging-guard">#wpadminbar{background:#b32d2e}#wpadminbar #wp-admin-bar-helix-staging>.ab-item{background:#8a1f1f;color:#fff;font-weight:600;letter-spacing:.04em}</style>';
};
add_action( 'wp_head', $helix_staging_css );
add_action( 'admin_head', $helix_staging_css );
add_action( 'login_head', $helix_staging_css );
add_filter( 'login_message', static function ( $m ) {
	return '<p class="message"><strong>Staging copy.</strong> Log in with your live-site account.</p>' . $m;
} );
