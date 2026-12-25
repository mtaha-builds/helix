<?php
/**
 * Adapts findings to managed hosts (WordPress.com / Atomic) and Jetpack.
 *
 * @package Helix
 */

namespace Helix\Diagnostics;

use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * On WordPress.com the host manages core updates, PHP, the server, caching, backups and
 * parts of security. Findings about those become informational (severity info,
 * confidence informational) with a note, so Helix never pushes a client to change
 * something they cannot or must not change. XML-RPC is never flagged for disabling
 * while Jetpack is active (Jetpack needs it).
 */
final class HostAdapter {

	/**
	 * "category.check" keys managed by WordPress.com.
	 *
	 * @var string[]
	 */
	const WPCOM_MANAGED = array(
		'core.version',
		'core.auto_updates',
		'core.xmlrpc',
		'core.constants',
		'core.memory',
		'core.limits',
		'core.wp_cron',
		'core.site_health',
		'server.php_version',
		'server.php_memory',
		'server.php_time_limits',
		'server.php_input_vars',
		'server.php_upload_limits',
		'server.opcache',
		'server.php_extensions',
		'server.disabled_functions',
		'server.php_error_config',
		'server.php_timezone',
		'server.php_ini',
		'server.server_software',
		'server.database_server',
		'server.crypto_libraries',
		'server.disk_space',
		'server.temp_dir',
		'server.writable_dirs',
		'server.ssl_certificate',
		'security.https',
		'security.ssl_certificate',
		'security.xmlrpc',
		'security.file_editor',
		'security.security_headers',
		'security.login_protection',
		'security.db_prefix',
		'security.directory_listing',
		'files.permissions',
		'files.core_integrity',
		'files.core_unexpected',
		'files.critical_files',
		'performance.page_cache',
		'performance.object_cache',
		'performance.opcache',
		'performance.compression',
		'performance.browser_cache',
		'performance.memory',
		'cron.config',
		'cron.loopback',
		'media.disk_space',
		'compat.php_recommendation',
		'compat.db_recommendation',
		'compat.core_update_requirements',
		'config.uploads_path',
		'database.overhead',
	);

	/**
	 * Whether Jetpack is active.
	 *
	 * @return bool
	 */
	public static function jetpack_active() {
		return defined( 'JETPACK__VERSION' ) || class_exists( '\Jetpack', false );
	}

	/**
	 * Adapt a serialised finding.
	 *
	 * @param array $f Finding array (Finding::to_array()).
	 * @return array
	 */
	public static function adapt( array $f ) {
		$key   = ( isset( $f['category'] ) ? $f['category'] : '' ) . '.' . ( isset( $f['check'] ) ? $f['check'] : '' );
		$wpcom = Http::is_wpcom();
		$note  = '';

		if ( in_array( $key, array( 'core.xmlrpc', 'security.xmlrpc' ), true ) && self::jetpack_active() ) {
			$note = __( 'Jetpack is active and needs XML-RPC, so keep it on. Jetpack protects the endpoint (brute-force protection).', 'helix' );
		} elseif ( $wpcom && in_array( $key, self::WPCOM_MANAGED, true ) ) {
			$note = __( 'Managed by WordPress.com: the host handles this (core updates, PHP, server, caching, backups). Shown for information only; contact WordPress.com support if it looks wrong.', 'helix' );
		}
		if ( '' === $note ) {
			return $f;
		}
		$severities = array( 'critical', 'high', 'medium', 'low' );
		if ( isset( $f['severity'] ) && in_array( $f['severity'], $severities, true ) ) {
			$f['original_severity'] = $f['severity'];
			$f['severity']          = 'info';
		}
		$f['confidence']   = 'informational';
		$f['host_managed'] = true;
		$f['description']  = trim( ( isset( $f['description'] ) ? (string) $f['description'] : '' ) . "\n\n" . $note );
		if ( isset( $f['recommendation'] ) && is_array( $f['recommendation'] ) ) {
			$f['recommendation']['how']            = $note;
			$f['recommendation']['priority']       = 'info';
			$f['recommendation']['hosting_access'] = false;
			unset( $f['recommendation']['suggested'] );
		}
		return $f;
	}
}
