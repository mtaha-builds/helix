<?php
/**
 * Unit-test bootstrap: loads the plugin autoloader and stubs the handful of WordPress
 * functions the tested (pure) classes use. No WordPress test suite is needed.
 *
 * @package Helix
 */

// phpcs:disable

define( 'ABSPATH', '/var/www/html/' );
define( 'WP_CONTENT_DIR', '/var/www/html/wp-content' );
define( 'WP_PLUGIN_DIR', '/var/www/html/wp-content/plugins' );
define( 'WPMU_PLUGIN_DIR', '/var/www/html/wp-content/mu-plugins' );
define( 'HELIX_VERSION', '2.0.0' );
define( 'HELIX_DB_VERSION', '1' );
define( 'HELIX_PREFIX', 'HLX' );
define( 'HELIX_FILE', dirname( __DIR__ ) . '/helix.php' );
define( 'HELIX_DIR', dirname( __DIR__ ) . '/' );
define( 'HELIX_URL', 'https://example.org/wp-content/plugins/helix/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['hlx_test_home']    = 'https://example.org';
$GLOBALS['hlx_test_filters'] = array();

function __( $text, $domain = 'default' ) {
	return $text;
}
function _x( $text, $context, $domain = 'default' ) {
	return $text;
}
function _n( $single, $plural, $number, $domain = 'default' ) {
	return 1 === (int) $number ? $single : $plural;
}
function esc_html__( $text, $domain = 'default' ) {
	return htmlspecialchars( $text, ENT_QUOTES );
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function number_format_i18n( $n, $d = 0 ) {
	return number_format( (float) $n, $d );
}
function wp_json_encode( $data, $options = 0, $depth = 512 ) {
	return json_encode( $data, $options, $depth );
}
function untrailingslashit( $s ) {
	return rtrim( (string) $s, '/\\' );
}
function trailingslashit( $s ) {
	return untrailingslashit( $s ) . '/';
}
function wp_normalize_path( $path ) {
	$path = str_replace( '\\', '/', (string) $path );
	$path = preg_replace( '|(?<=.)/+|', '/', $path );
	if ( ':' === substr( $path, 1, 1 ) ) {
		$path = ucfirst( $path );
	}
	return $path;
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function home_url( $path = '' ) {
	return rtrim( $GLOBALS['hlx_test_home'], '/' ) . '/' . ltrim( $path, '/' );
}
function site_url( $path = '' ) {
	return home_url( $path );
}
function apply_filters( $hook, $value, ...$args ) {
	if ( isset( $GLOBALS['hlx_test_filters'][ $hook ] ) ) {
		return call_user_func( $GLOBALS['hlx_test_filters'][ $hook ], $value, ...$args );
	}
	return $value;
}
function do_action( $hook, ...$args ) {
}
function is_multisite() {
	return false;
}
function get_option( $name, $default = false ) {
	return $default;
}
function wp_timezone_string() {
	return 'UTC';
}
function get_bloginfo( $what = '' ) {
	return 'Test site';
}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function sanitize_text_field( $s ) {
	return trim( strip_tags( (string) $s ) );
}
function wp_strip_all_tags( $s ) {
	return trim( strip_tags( (string) $s ) );
}
function is_wp_error( $thing ) {
	return false;
}
function mysql2date( $format, $date ) {
	return gmdate( $format, strtotime( $date . ' UTC' ) );
}
function wp_date( $format, $ts = null ) {
	return gmdate( $format, null === $ts ? time() : $ts );
}

require dirname( __DIR__ ) . '/includes/Autoloader.php';
if ( class_exists( 'Helix\\Autoloader' ) && method_exists( 'Helix\\Autoloader', 'register' ) ) {
	Helix\Autoloader::register();
}
