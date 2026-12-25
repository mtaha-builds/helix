<?php
/**
 * Helix page cache: standalone serving code (no WordPress functions).
 *
 * Used twice: by the plugin itself on plugins_loaded, and — only if the owner clicked
 * "Install drop-in" — by wp-content/advanced-cache.php before WordPress loads.
 *
 * @package Helix
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'helix_speed_cache_file' ) ) {

	/**
	 * Cache file for the current request, or '' when the request must not be cached.
	 *
	 * @param array $cfg { dir, exclude_urls[], exclude_cookies[], mobile, ignore_params[] }.
	 * @return string
	 */
	function helix_speed_cache_file( array $cfg ) {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET'; // phpcs:ignore
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return '';
		}
		if ( empty( $cfg['dir'] ) || ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) ) {
			return '';
		}
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return '';
		}
		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/'; // phpcs:ignore
		$parts = explode( '?', $uri, 2 );
		$path  = rawurldecode( $parts[0] );
		if ( isset( $parts[1] ) && '' !== $parts[1] ) {
			parse_str( $parts[1], $query );
			$ignore = isset( $cfg['ignore_params'] ) ? (array) $cfg['ignore_params'] : array();
			foreach ( array_keys( (array) $query ) as $k ) {
				if ( ! in_array( strtolower( (string) $k ), $ignore, true ) ) {
					return ''; // Any other query string: never cached.
				}
			}
		}
		if ( preg_match( '#(^|/)(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php|wp-comments-post\.php|wp-signup\.php|wp-activate\.php|feed|trackback|embed)(/|$)#i', $path ) || preg_match( '#\.(php|xml|txt|json|xsl)$#i', $path ) ) {
			return '';
		}
		$cookies = array( 'wordpress_logged_in_', 'wp-postpass_', 'comment_author_', 'woocommerce_items_in_cart', 'woocommerce_cart_hash', 'wp_woocommerce_session_', 'edd_items_in_cart', 'wordpress_no_cache' );
		if ( ! empty( $cfg['exclude_cookies'] ) ) {
			$cookies = array_merge( $cookies, (array) $cfg['exclude_cookies'] );
		}
		foreach ( array_keys( (array) $_COOKIE ) as $name ) {
			foreach ( $cookies as $c ) {
				if ( '' !== $c && 0 === stripos( (string) $name, (string) $c ) ) {
					return '';
				}
			}
		}
		foreach ( isset( $cfg['exclude_urls'] ) ? (array) $cfg['exclude_urls'] : array() as $p ) {
			$p = (string) $p;
			if ( '' === $p ) {
				continue;
			}
			if ( false !== strpos( $p, '*' ) ) {
				if ( preg_match( '#' . str_replace( '\*', '.*', preg_quote( $p, '#' ) ) . '#i', $path ) ) {
					return '';
				}
			} elseif ( false !== stripos( $path, $p ) ) {
				return '';
			}
		}
		$host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( (string) $_SERVER['HTTP_HOST'] ) : ''; // phpcs:ignore
		if ( '' === $host || ! preg_match( '/^[a-z0-9.\-]+(:\d+)?$/', $host ) ) {
			return '';
		}
		$host = str_replace( ':', '_', $host );
		if ( strlen( $path ) > 200 || ! preg_match( '#^[A-Za-z0-9/_\-.~%]*$#', $path ) || false !== strpos( $path, '..' ) ) {
			$path = '/_h/' . md5( $path );
		}
		$path    = trim( $path, '/' );
		$https   = ( isset( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) ) || ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && 'https' === strtolower( (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ); // phpcs:ignore
		$variant = $https ? 'https' : 'http';
		if ( ! empty( $cfg['mobile'] ) && isset( $_SERVER['HTTP_USER_AGENT'] ) && preg_match( '/Mobile|Android|iPhone|iPod|BlackBerry|Opera Mini|IEMobile/i', (string) $_SERVER['HTTP_USER_AGENT'] ) ) { // phpcs:ignore
			$variant .= '-mobile';
		}
		return rtrim( (string) $cfg['dir'], '/' ) . '/' . $host . ( '' !== $path ? '/' . $path : '' ) . '/index-' . $variant . '.html';
	}

	/**
	 * Serve the cached page and exit when a fresh copy exists.
	 *
	 * @param array $cfg Config (see helix_speed_cache_file) + lifetime (seconds).
	 * @return bool False when nothing was served.
	 */
	function helix_speed_serve( array $cfg ) {
		$file = helix_speed_cache_file( $cfg );
		if ( '' === $file || ! is_file( $file ) ) {
			return false;
		}
		$age      = time() - (int) @filemtime( $file ); // phpcs:ignore
		$lifetime = isset( $cfg['lifetime'] ) ? (int) $cfg['lifetime'] : 36000;
		if ( $lifetime > 0 && $age > $lifetime ) {
			return false;
		}
		if ( headers_sent() ) {
			return false;
		}
		header( 'Content-Type: text/html; charset=' . ( isset( $cfg['charset'] ) ? preg_replace( '/[^A-Za-z0-9\-_]/', '', (string) $cfg['charset'] ) : 'UTF-8' ) );
		header( 'X-Helix-Cache: HIT' );
		header( 'Age: ' . max( 0, $age ) );
		header( 'Vary: Accept-Encoding, Cookie' );
		$mtime = gmdate( 'D, d M Y H:i:s', (int) @filemtime( $file ) ) . ' GMT'; // phpcs:ignore
		header( 'Last-Modified: ' . $mtime );
		if ( isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) && $mtime === $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) { // phpcs:ignore
			http_response_code( 304 );
			exit;
		}
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'HEAD' === strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) ) { // phpcs:ignore
			exit;
		}
		readfile( $file ); // phpcs:ignore
		exit;
	}

	/**
	 * Drop-in entry: read the JSON config written by Helix and serve.
	 *
	 * @param string $config_file Path to wp-content/cache/helix/config.php.
	 * @return void
	 */
	function helix_speed_serve_from_config( $config_file ) {
		if ( ! is_readable( $config_file ) ) {
			return; // Helix switched the cache off (or was deactivated): do nothing.
		}
		$raw = (string) file_get_contents( $config_file ); // phpcs:ignore
		$pos = strpos( $raw, "\n" );
		$cfg = false === $pos ? null : json_decode( substr( $raw, $pos + 1 ), true );
		if ( is_array( $cfg ) && ! empty( $cfg['enabled'] ) ) {
			helix_speed_serve( $cfg );
		}
	}
}
