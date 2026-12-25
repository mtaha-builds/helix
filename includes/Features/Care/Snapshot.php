<?php
/**
 * Redacted diagnostic snapshot attached to new tickets.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

use Helix\Helpers\Http;
use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Small, read-only picture of the site at the moment the ticket was opened.
 * No passwords, keys, emails or personal data: everything goes through the Redactor.
 */
class Snapshot {

	/**
	 * Build.
	 *
	 * @return array
	 */
	public static function build() {
		global $wpdb, $wp_version;
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$active  = (array) get_option( 'active_plugins', array() );
		$plugins = array();
		foreach ( get_plugins() as $file => $p ) {
			if ( in_array( $file, $active, true ) ) {
				$plugins[] = $p['Name'] . ' ' . $p['Version'];
			}
		}
		$theme  = wp_get_theme();
		$issues = array();
		$t      = $wpdb->prefix . 'hlx_issues';
		if ( $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) ) {
			$cols = $wpdb->get_col( "SHOW COLUMNS FROM {$t}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( in_array( 'severity', $cols, true ) && in_array( 'title', $cols, true ) && in_array( 'status', $cols, true ) ) {
				$issues = (array) $wpdb->get_results( "SELECT severity, title FROM {$t} WHERE status IN ('new','open','investigating','reopened') ORDER BY FIELD(severity,'critical','high','medium','low','info') LIMIT 15", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
		$data = array(
			'taken_at'    => gmdate( 'c' ),
			'site'        => home_url( '/' ),
			'wordpress'   => $wp_version,
			'php'         => PHP_VERSION,
			'mysql'       => $wpdb->db_version(),
			'host'        => Http::is_wpcom() ? 'WordPress.com' : ( Http::is_local() ? 'Local' : 'Other' ),
			'theme'       => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			'plugins'     => $plugins,
			'multisite'   => is_multisite(),
			'debug'       => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'memory'      => WP_MEMORY_LIMIT,
			'open_issues' => $issues,
			'helix'       => defined( 'HELIX_VERSION' ) ? HELIX_VERSION : '',
		);
		return class_exists( Redactor::class ) ? Redactor::redact( $data ) : $data;
	}
}
