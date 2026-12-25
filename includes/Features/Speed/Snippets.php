<?php
/**
 * Browser caching header snippets to copy (never written automatically).
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Long cache lifetimes for static files (versioned by WordPress with ?ver=), short for HTML.
 */
final class Snippets {

	/**
	 * Detected web server.
	 *
	 * @return string apache|nginx|litespeed|iis|unknown
	 */
	public static function server() {
		$s = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		if ( false !== strpos( $s, 'litespeed' ) ) {
			return 'litespeed';
		}
		if ( false !== strpos( $s, 'apache' ) ) {
			return 'apache';
		}
		if ( false !== strpos( $s, 'nginx' ) ) {
			return 'nginx';
		}
		if ( false !== strpos( $s, 'iis' ) ) {
			return 'iis';
		}
		return 'unknown';
	}

	/**
	 * All snippets.
	 *
	 * @return array
	 */
	public static function all() {
		$apache = <<<'HTACCESS'
# BEGIN Helix browser caching
<IfModule mod_expires.c>
	ExpiresActive On
	ExpiresDefault "access plus 1 hour"
	ExpiresByType text/html "access plus 0 seconds"
	ExpiresByType text/css "access plus 1 year"
	ExpiresByType application/javascript "access plus 1 year"
	ExpiresByType text/javascript "access plus 1 year"
	ExpiresByType image/jpeg "access plus 1 year"
	ExpiresByType image/png "access plus 1 year"
	ExpiresByType image/gif "access plus 1 year"
	ExpiresByType image/webp "access plus 1 year"
	ExpiresByType image/avif "access plus 1 year"
	ExpiresByType image/svg+xml "access plus 1 year"
	ExpiresByType image/x-icon "access plus 1 year"
	ExpiresByType font/woff2 "access plus 1 year"
	ExpiresByType font/woff "access plus 1 year"
	ExpiresByType font/ttf "access plus 1 year"
	ExpiresByType video/mp4 "access plus 1 year"
</IfModule>
<IfModule mod_headers.c>
	<FilesMatch "\.(css|js|mjs|jpe?g|png|gif|webp|avif|svg|ico|woff2?|ttf|otf|mp4|webm)$">
		Header set Cache-Control "public, max-age=31536000, immutable"
	</FilesMatch>
</IfModule>
<IfModule mod_deflate.c>
	AddOutputFilterByType DEFLATE text/html text/plain text/css text/xml application/javascript text/javascript application/json image/svg+xml application/xml
</IfModule>
# END Helix browser caching
HTACCESS;

		$nginx = <<<'NGINX'
# Helix browser caching: add inside the server { } block, then reload nginx.
location ~* \.(css|js|mjs|jpe?g|png|gif|webp|avif|svg|ico|woff2?|ttf|otf|mp4|webm)$ {
	expires 1y;
	add_header Cache-Control "public, max-age=31536000, immutable";
	access_log off;
	try_files $uri =404;
}
gzip on;
gzip_vary on;
gzip_types text/plain text/css application/javascript text/javascript application/json image/svg+xml application/xml;
NGINX;

		$out = array(
			'server'   => self::server(),
			'snippets' => array(
				array(
					'id'       => 'apache',
					'label'    => __( 'Apache or LiteSpeed (.htaccess)', 'helix' ),
					'where'    => __( 'Paste at the top of the .htaccess file in the WordPress folder, above "# BEGIN WordPress". Keep a copy of the file first.', 'helix' ),
					'language' => 'apacheconf',
					'code'     => $apache,
				),
				array(
					'id'       => 'nginx',
					'label'    => __( 'nginx (server block)', 'helix' ),
					'where'    => __( 'Add to the site\'s server block in the nginx configuration, then test with "nginx -t" and reload. Usually done by the host.', 'helix' ),
					'language' => 'nginx',
					'code'     => $nginx,
				),
			),
			'note'     => __( 'Helix never edits .htaccess or server configuration. Long lifetimes are safe because WordPress adds a version number (?ver=) to theme and plugin files; if you switch on "Remove query strings", keep lifetimes shorter.', 'helix' ),
		);
		if ( Http::is_wpcom() ) {
			$out['managed'] = __( 'WordPress.com already sends long browser-cache headers for static files and does not allow .htaccess or nginx changes. Nothing to do here.', 'helix' );
		}
		return $out;
	}
}
