<?php
/**
 * Hardening rules: definitions, detection, state and runtime hooks.
 *
 * @package Helix
 */

namespace Helix\Features\Maintenance\Hardening;

use Helix\Core\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Every rule is off by default, applied with WordPress hooks only (no file edits), and reverts the
 * moment it is switched off. Emergency off switch: define( 'HELIX_DISABLE_HARDENING', true ).
 */
final class Hardening {

	/**
	 * State option (small, autoloaded: read on every request to know which hooks to add).
	 */
	const OPTION = 'helix_hardening';

	/**
	 * Security headers sent by the headers rule.
	 */
	const HEADERS = array(
		'X-Content-Type-Options' => 'nosniff',
		'Referrer-Policy'        => 'strict-origin-when-cross-origin',
		'X-Frame-Options'        => 'SAMEORIGIN',
		'Permissions-Policy'     => 'camera=(), microphone=(), usb=()',
	);

	/**
	 * Rules applied on this request.
	 *
	 * @var array
	 */
	private static $applied = array();

	/**
	 * Stored state.
	 *
	 * @return array { rules: id => bool, changed: id => [at, user], login: settings }
	 */
	public static function state() {
		$s = get_option( self::OPTION, array() );
		$s = is_array( $s ) ? $s : array();
		return array(
			'rules'   => isset( $s['rules'] ) && is_array( $s['rules'] ) ? $s['rules'] : array(),
			'changed' => isset( $s['changed'] ) && is_array( $s['changed'] ) ? $s['changed'] : array(),
			'login'   => isset( $s['login'] ) && is_array( $s['login'] ) ? $s['login'] : LoginGuard::DEFAULTS,
		);
	}

	/**
	 * Save state.
	 *
	 * @param array $state State.
	 * @return void
	 */
	private static function save( array $state ) {
		update_option( self::OPTION, $state, true );
	}

	/**
	 * Whether a rule is switched on.
	 *
	 * @param string $id Rule.
	 * @return bool
	 */
	public static function is_on( $id ) {
		$s = self::state();
		return ! empty( $s['rules'][ $id ] );
	}

	/**
	 * WordPress.com / Atomic.
	 *
	 * @return bool
	 */
	public static function is_wpcom() {
		return defined( 'IS_ATOMIC' ) || defined( 'WPCOMSH_VERSION' ) || defined( 'ATOMIC_SITE_ID' ) || defined( 'IS_WPCOM' );
	}

	/**
	 * Jetpack active.
	 *
	 * @return bool
	 */
	public static function jetpack_active() {
		return defined( 'JETPACK__VERSION' ) || class_exists( 'Jetpack', false ) || self::is_wpcom();
	}

	/**
	 * Rule ids.
	 *
	 * @return string[]
	 */
	public static function ids() {
		return array( 'xmlrpc', 'user_enum', 'hide_version', 'file_editor', 'headers', 'app_passwords', 'login_limit', 'pingbacks' );
	}

	/**
	 * Boot: add hooks for enabled rules.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( defined( 'HELIX_DISABLE_HARDENING' ) && HELIX_DISABLE_HARDENING ) {
			return;
		}
		$state = self::state();
		foreach ( self::ids() as $id ) {
			if ( ! empty( $state['rules'][ $id ] ) && ! self::blocked_reason( $id, true ) ) {
				self::apply( $id );
			}
		}
	}

	/**
	 * Add one rule's hooks.
	 *
	 * @param string $id Rule.
	 * @return void
	 */
	private static function apply( $id ) {
		self::$applied[ $id ] = true;
		switch ( $id ) {
			case 'xmlrpc':
				add_filter( 'xmlrpc_enabled', '__return_false', 99 );
				add_filter( 'xmlrpc_methods', array( __CLASS__, 'filter_no_methods' ), 99 );
				add_filter( 'wp_headers', array( __CLASS__, 'filter_no_pingback_header' ), 99 );
				remove_action( 'wp_head', 'rsd_link' );
				break;
			case 'pingbacks':
				add_filter( 'xmlrpc_methods', array( __CLASS__, 'filter_no_pingback_methods' ), 99 );
				add_filter( 'wp_headers', array( __CLASS__, 'filter_no_pingback_header' ), 99 );
				break;
			case 'user_enum':
				add_action( 'parse_request', array( __CLASS__, 'block_author_query' ), 1 );
				add_filter( 'rest_pre_dispatch', array( __CLASS__, 'block_rest_users' ), 10, 3 );
				add_filter( 'wp_sitemaps_add_provider', array( __CLASS__, 'filter_sitemap_users' ), 10, 2 );
				add_filter( 'oembed_response_data', array( __CLASS__, 'filter_oembed_author' ), 10, 1 );
				break;
			case 'hide_version':
				remove_action( 'wp_head', 'wp_generator' );
				add_filter( 'the_generator', '__return_empty_string', 99 );
				add_filter( 'style_loader_src', array( __CLASS__, 'filter_asset_version' ), 99 );
				add_filter( 'script_loader_src', array( __CLASS__, 'filter_asset_version' ), 99 );
				break;
			case 'file_editor':
				add_filter( 'map_meta_cap', array( __CLASS__, 'filter_editor_caps' ), 99, 2 );
				break;
			case 'headers':
				add_action( 'send_headers', array( __CLASS__, 'send_security_headers' ), 99 );
				break;
			case 'app_passwords':
				add_filter( 'wp_is_application_passwords_available', '__return_false', 99 );
				break;
			case 'login_limit':
				LoginGuard::boot();
				break;
		}
	}

	/**
	 * Why a rule cannot be switched on here ('' when it can).
	 *
	 * @param string $id      Rule.
	 * @param bool   $runtime Skip checks that need a query (public requests).
	 * @return string
	 */
	public static function blocked_reason( $id, $runtime = false ) {
		if ( 'xmlrpc' === $id && self::jetpack_active() ) {
			return __( 'Jetpack is active and talks to WordPress.com through XML-RPC. Turning XML-RPC off would disconnect Jetpack (stats, backups, security scans and the WordPress.com dashboard).', 'helix' );
		}
		if ( 'login_limit' === $id ) {
			if ( self::is_wpcom() ) {
				return __( 'WordPress.com already protects logins against password guessing at the network edge. A second limiter behind its proxy could lock out real visitors who share an address.', 'helix' );
			}
			if ( self::behind_proxy() ) {
				return __( 'This site appears to sit behind a proxy or CDN that hides visitor addresses. A login limiter would see every visitor as the same address and could lock everyone out. Use the protection your proxy or host offers.', 'helix' );
			}
			if ( ! $runtime && ! LoginGuard::ready() ) {
				return __( 'The Helix login table is missing. Deactivate and reactivate Helix to create it.', 'helix' );
			}
		}
		return '';
	}

	/**
	 * REMOTE_ADDR is private while forwarded headers exist (reverse proxy without real-IP setup).
	 *
	 * @return bool
	 */
	private static function behind_proxy() {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$fwd = ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) || ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) || ! empty( $_SERVER['HTTP_X_REAL_IP'] );
		if ( ! $fwd || ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$public = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		$local  = in_array( $ip, array( '127.0.0.1', '::1' ), true );
		return ! $public && ! $local;
	}

	/* ------------------------------------------------------------------ runtime callbacks */

	/**
	 * No XML-RPC methods.
	 *
	 * @return array
	 */
	public static function filter_no_methods() {
		return array();
	}

	/**
	 * Remove pingback methods.
	 *
	 * @param array $methods Methods.
	 * @return array
	 */
	public static function filter_no_pingback_methods( $methods ) {
		unset( $methods['pingback.ping'], $methods['pingback.extensions.getPingbacks'] );
		return $methods;
	}

	/**
	 * Remove X-Pingback.
	 *
	 * @param array $headers Headers.
	 * @return array
	 */
	public static function filter_no_pingback_header( $headers ) {
		unset( $headers['X-Pingback'] );
		return $headers;
	}

	/**
	 * Logged-out ?author=N requests go to the home page instead of revealing the username.
	 *
	 * @return void
	 */
	public static function block_author_query() {
		if ( is_admin() || is_user_logged_in() || ! isset( $_GET['author'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$author = sanitize_text_field( wp_unslash( $_GET['author'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( preg_match( '/^\s*-?\d/', $author ) ) {
			wp_safe_redirect( home_url( '/' ), 302, 'Helix' );
			exit;
		}
	}

	/**
	 * Logged-out requests to /wp/v2/users get a 401.
	 *
	 * @param mixed            $result  Result.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function block_rest_users( $result, $server, $request ) {
		if ( null !== $result || is_user_logged_in() ) {
			return $result;
		}
		if ( preg_match( '#^/wp/v2/users(/|$)#', (string) $request->get_route() ) ) {
			return new \WP_Error( 'rest_user_cannot_view', __( 'Sorry, you are not allowed to list users.', 'helix' ), array( 'status' => 401 ) );
		}
		return $result;
	}

	/**
	 * Remove the users sitemap.
	 *
	 * @param mixed  $provider Provider.
	 * @param string $name     Name.
	 * @return mixed
	 */
	public static function filter_sitemap_users( $provider, $name ) {
		return 'users' === $name ? false : $provider;
	}

	/**
	 * Remove author fields from oEmbed responses.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	public static function filter_oembed_author( $data ) {
		unset( $data['author_name'], $data['author_url'] );
		return $data;
	}

	/**
	 * Replace ?ver=<WordPress version> with a site-specific hash (keeps cache busting).
	 *
	 * @param string $src Source.
	 * @return string
	 */
	public static function filter_asset_version( $src ) {
		if ( is_admin() || ! is_string( $src ) || false === strpos( $src, 'ver=' ) ) {
			return $src;
		}
		$wp = get_bloginfo( 'version' );
		if ( false === strpos( $src, 'ver=' . $wp ) ) {
			return $src;
		}
		return add_query_arg( 'ver', substr( md5( $wp . wp_salt( 'nonce' ) ), 0, 8 ), $src );
	}

	/**
	 * Remove the theme and plugin file editors.
	 *
	 * @param array  $caps Caps.
	 * @param string $cap  Cap.
	 * @return array
	 */
	public static function filter_editor_caps( $caps, $cap ) {
		if ( in_array( $cap, array( 'edit_themes', 'edit_plugins', 'edit_files' ), true ) ) {
			return array( 'do_not_allow' );
		}
		return $caps;
	}

	/**
	 * Send missing security headers on front-end responses.
	 *
	 * @return void
	 */
	public static function send_security_headers() {
		if ( headers_sent() ) {
			return;
		}
		$present = array();
		foreach ( headers_list() as $line ) {
			$present[ strtolower( trim( strtok( $line, ':' ) ) ) ] = true;
		}
		foreach ( self::HEADERS as $name => $value ) {
			if ( ! isset( $present[ strtolower( $name ) ] ) ) {
				header( $name . ': ' . $value );
			}
		}
	}

	/* ------------------------------------------------------------------ admin side */

	/**
	 * Rule definitions (static text).
	 *
	 * @return array
	 */
	public static function definitions() {
		$wpcom_note = self::is_wpcom() ? __( 'WordPress.com manages the web server, so server snippets do not apply on this site. They are shown for reference only.', 'helix' ) : '';
		$headers_ap = '';
		$headers_ng = '';
		foreach ( self::HEADERS as $n => $v ) {
			$headers_ap .= "\tHeader always set {$n} \"{$v}\"\n";
			$headers_ng .= "add_header {$n} \"{$v}\" always;\n";
		}
		return array(
			'xmlrpc'        => array(
				'title'    => __( 'Disable XML-RPC', 'helix' ),
				'summary'  => __( 'Turns off the legacy xmlrpc.php remote-publishing interface.', 'helix' ),
				'why'      => __( 'XML-RPC lets a single request try hundreds of passwords and is used for pingback abuse. The REST API has replaced it for nearly everything.', 'helix' ),
				'changes'  => __( 'xmlrpc.php answers every call with an error, the RSD link is removed from the page head and the X-Pingback header is no longer sent.', 'helix' ),
				'risk'     => 'medium',
				'risk_text' => __( 'Breaks Jetpack, the old WordPress mobile apps and desktop blogging tools that publish through XML-RPC.', 'helix' ),
				'snippets' => array(
					array( 'apache', '.htaccess', "<Files xmlrpc.php>\n\tRequire all denied\n</Files>" ),
					array( 'nginx', 'nginx', "location = /xmlrpc.php {\n\tdeny all;\n}" ),
				),
				'snippet_note' => $wpcom_note,
				'code'     => 'maintenance.hardening.xmlrpc',
			),
			'user_enum'     => array(
				'title'    => __( 'Block user enumeration', 'helix' ),
				'summary'  => __( 'Stops anonymous visitors from listing usernames.', 'helix' ),
				'why'      => __( 'Bots read usernames from ?author=1, the public users endpoint of the REST API and the users sitemap, then try passwords against them.', 'helix' ),
				'changes'  => __( 'For logged-out visitors: ?author=N redirects to the home page, /wp-json/wp/v2/users returns 401, the users sitemap and oEmbed author fields are removed. Logged-in users and the editor are not affected.', 'helix' ),
				'risk'     => 'low',
				'risk_text' => __( 'Headless front ends or apps that read author data without logging in will no longer get it. Author archive pages keep working.', 'helix' ),
				'snippets' => array(
					array( 'apache', '.htaccess', "RewriteEngine On\nRewriteCond %{QUERY_STRING} (^|&)author=\\d+ [NC]\nRewriteRule ^ - [F]" ),
					array( 'nginx', 'nginx', "if (\$args ~* \"(^|&)author=\\d+\") {\n\treturn 403;\n}" ),
				),
				'snippet_note' => $wpcom_note,
				'code'     => 'maintenance.hardening.user_enum',
			),
			'hide_version'  => array(
				'title'    => __( 'Hide the WordPress version', 'helix' ),
				'summary'  => __( 'Removes the version number from the page head, feeds and asset URLs.', 'helix' ),
				'why'      => __( 'The version number lets scanners pick known exploits quickly. Hiding it does not replace updating, but removes an easy signal.', 'helix' ),
				'changes'  => __( 'The generator meta tag and feed generator are removed, and ?ver= on core CSS and JavaScript files is replaced by a site-specific code so browser caching still works.', 'helix' ),
				'risk'     => 'low',
				'risk_text' => __( 'Very low. Page caches may show the old markup until they are cleared.', 'helix' ),
				'snippets' => array(),
				'snippet_note' => '',
				'code'     => 'maintenance.hardening.hide_version',
			),
			'file_editor'   => array(
				'title'    => __( 'Disable the file editor', 'helix' ),
				'summary'  => __( 'Removes Appearance and Plugins file editors from wp-admin.', 'helix' ),
				'why'      => __( 'If an admin account is ever compromised, the built-in editor lets the attacker write PHP into the theme or a plugin in seconds.', 'helix' ),
				'changes'  => __( 'Nobody, including administrators, gets the edit_themes, edit_plugins or edit_files capability. Updates and installs are not affected.', 'helix' ),
				'risk'     => 'low',
				'risk_text' => __( 'Editing theme files from wp-admin stops working; use SFTP, Git or your host\'s file manager instead.', 'helix' ),
				'snippets' => array(
					array( 'php', 'wp-config.php', "define( 'DISALLOW_FILE_EDIT', true );" ),
				),
				'snippet_note' => '',
				'code'     => 'maintenance.hardening.file_editor',
			),
			'headers'       => array(
				'title'    => __( 'Send security headers', 'helix' ),
				'summary'  => __( 'Adds four widely supported browser security headers to front-end pages.', 'helix' ),
				'why'      => __( 'These headers stop MIME sniffing, limit what is shared in the Referer header, prevent other sites from framing your pages (clickjacking) and switch off camera, microphone and USB access.', 'helix' ),
				'changes'  => __( 'Front-end responses get X-Content-Type-Options, Referrer-Policy, X-Frame-Options SAMEORIGIN and Permissions-Policy, unless the theme, a plugin or the server already sends that header.', 'helix' ),
				'risk'     => 'medium',
				'risk_text' => self::is_wpcom()
					? __( 'X-Frame-Options stops other sites from showing your pages in a frame, which can include previews shown inside the WordPress.com dashboard. Embeds of your pages on other sites stop working.', 'helix' )
					: __( 'X-Frame-Options stops other sites from showing your pages in a frame; embeds of your pages on other sites stop working. Pages served from a full-page cache get the headers after the cache is cleared.', 'helix' ),
				'snippets' => array(
					array( 'apache', '.htaccess', "<IfModule mod_headers.c>\n" . $headers_ap . '</IfModule>' ),
					array( 'nginx', 'nginx', rtrim( $headers_ng ) ),
				),
				'snippet_note' => $wpcom_note,
				'code'     => 'maintenance.hardening.headers',
			),
			'app_passwords' => array(
				'title'    => __( 'Disable application passwords', 'helix' ),
				'summary'  => __( 'Turns off the per-app passwords used by REST API integrations.', 'helix' ),
				'why'      => __( 'Application passwords never expire and skip two-factor login. If none of your tools need them, switching them off removes a long-lived credential type.', 'helix' ),
				'changes'  => __( 'The Application Passwords section disappears from user profiles and existing application passwords stop working immediately. They are not deleted and work again when this is switched off.', 'helix' ),
				'risk'     => 'high',
				'risk_text' => __( 'Any integration that signs in with an application password (automation tools, mobile apps, deployment scripts, the WordPress mobile app on self-hosted sites) stops working.', 'helix' ),
				'snippets' => array(),
				'snippet_note' => '',
				'code'     => 'maintenance.hardening.app_passwords',
			),
			'login_limit'   => array(
				'title'    => __( 'Limit login attempts', 'helix' ),
				'summary'  => __( 'Temporarily blocks an address after repeated failed logins.', 'helix' ),
				'why'      => __( 'Password-guessing bots try thousands of combinations. A short lockout after a few failures makes that impractical.', 'helix' ),
				'changes'  => __( 'Failed logins (wp-login.php and XML-RPC) are counted per address. Addresses are stored only as a one-way hash. After the limit, that address cannot log in until the lockout ends or an administrator unlocks it.', 'helix' ),
				'risk'     => 'medium',
				'risk_text' => __( 'People sharing one network (an office) share a counter. If you lock yourself out, add define( \'HELIX_DISABLE_LOGIN_GUARD\', true ); to wp-config.php, or rename the helix plugin folder over SFTP, or wait for the lockout to end.', 'helix' ),
				'snippets' => array(
					array( 'php', 'wp-config.php (lockout escape)', "define( 'HELIX_DISABLE_LOGIN_GUARD', true );" ),
				),
				'snippet_note' => '',
				'code'     => 'maintenance.hardening.login_limit',
			),
			'pingbacks'     => array(
				'title'    => __( 'Disable incoming pingbacks', 'helix' ),
				'summary'  => __( 'Stops other sites from sending pingbacks through XML-RPC.', 'helix' ),
				'why'      => __( 'Pingbacks are mostly used for spam and to make your site send requests to other servers (reflection attacks).', 'helix' ),
				'changes'  => __( 'The pingback XML-RPC methods and the X-Pingback header are removed. The rest of XML-RPC, including Jetpack, keeps working.', 'helix' ),
				'risk'     => 'low',
				'risk_text' => __( 'You no longer receive pingback notifications when other blogs link to you.', 'helix' ),
				'snippets' => array(),
				'snippet_note' => '',
				'code'     => 'maintenance.hardening.pingbacks',
			),
		);
	}

	/**
	 * Detection: is the protection already provided by something else? Runs with this rule's
	 * own hooks removed so only third-party behaviour is measured.
	 *
	 * @param string $id       Rule.
	 * @param bool   $external Allow a loopback request (headers / REST users).
	 * @return array|null { by: theme|plugin|host|config|server, note }
	 */
	public static function handled_elsewhere( $id, $external = true ) {
		switch ( $id ) {
			case 'xmlrpc':
				if ( ! file_exists( ABSPATH . 'xmlrpc.php' ) ) {
					return array(
						'by'   => 'server',
						'note' => __( 'xmlrpc.php is not present on this server.', 'helix' ),
					);
				}
				if ( isset( self::$applied['xmlrpc'] ) ) {
					remove_filter( 'xmlrpc_enabled', '__return_false', 99 );
				}
				$enabled = (bool) apply_filters( 'xmlrpc_enabled', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
				if ( isset( self::$applied['xmlrpc'] ) ) {
					add_filter( 'xmlrpc_enabled', '__return_false', 99 );
				}
				return $enabled ? null : array(
					'by'   => 'plugin',
					'note' => __( 'Another plugin or the theme already turns XML-RPC authentication off.', 'helix' ),
				);
			case 'pingbacks':
				$on = isset( self::$applied['pingbacks'] ) || isset( self::$applied['xmlrpc'] );
				if ( $on ) {
					remove_filter( 'xmlrpc_methods', array( __CLASS__, 'filter_no_pingback_methods' ), 99 );
					remove_filter( 'xmlrpc_methods', array( __CLASS__, 'filter_no_methods' ), 99 );
				}
				$methods = apply_filters( 'xmlrpc_methods', array( 'pingback.ping' => 'this:pingback_ping' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
				if ( isset( self::$applied['pingbacks'] ) ) {
					add_filter( 'xmlrpc_methods', array( __CLASS__, 'filter_no_pingback_methods' ), 99 );
				}
				if ( isset( self::$applied['xmlrpc'] ) ) {
					add_filter( 'xmlrpc_methods', array( __CLASS__, 'filter_no_methods' ), 99 );
				}
				return isset( $methods['pingback.ping'] ) ? null : array(
					'by'   => 'plugin',
					'note' => __( 'Another plugin or the theme already removes the pingback method.', 'helix' ),
				);
			case 'hide_version':
				if ( ! isset( self::$applied['hide_version'] ) && ! has_action( 'wp_head', 'wp_generator' ) ) {
					return array(
						'by'   => 'theme',
						'note' => __( 'The theme or another plugin already removes the generator tag.', 'helix' ),
					);
				}
				return null;
			case 'file_editor':
				if ( defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT ) {
					return array(
						'by'   => 'config',
						'note' => __( 'DISALLOW_FILE_EDIT is already set in wp-config.php.', 'helix' ),
					);
				}
				if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
					return array(
						'by'   => 'config',
						'note' => __( 'DISALLOW_FILE_MODS is set, which already removes the editors.', 'helix' ),
					);
				}
				return null;
			case 'app_passwords':
				if ( isset( self::$applied['app_passwords'] ) ) {
					remove_filter( 'wp_is_application_passwords_available', '__return_false', 99 );
				}
				$available = function_exists( 'wp_is_application_passwords_available' ) ? wp_is_application_passwords_available() : false;
				if ( isset( self::$applied['app_passwords'] ) ) {
					add_filter( 'wp_is_application_passwords_available', '__return_false', 99 );
				}
				return $available ? null : array(
					'by'   => 'site',
					'note' => __( 'Application passwords are already unavailable on this site (another plugin, or the site is not served over HTTPS).', 'helix' ),
				);
			case 'login_limit':
				if ( self::is_wpcom() ) {
					return array(
						'by'   => 'host',
						'note' => __( 'WordPress.com provides brute-force login protection for every site.', 'helix' ),
					);
				}
				if ( class_exists( 'Jetpack', false ) && method_exists( 'Jetpack', 'is_module_active' ) && \Jetpack::is_module_active( 'protect' ) ) {
					return array(
						'by'   => 'plugin',
						'note' => __( 'Jetpack brute-force protection is active.', 'helix' ),
					);
				}
				foreach ( array(
					'LLAR\\Core\\LimitLoginAttempts' => 'Limit Login Attempts Reloaded',
					'Limit_Login_Attempts' => 'Limit Login Attempts',
					'wordfence' => 'Wordfence',
					'ITSEC_Core' => 'Solid Security',
					'AIO_WP_Security' => 'All In One WP Security',
				) as $class => $name ) {
					if ( class_exists( $class, false ) ) {
						return array(
							'by'   => 'plugin',
							/* translators: %s: plugin name */
							'note' => sprintf( __( '%s is active and already limits login attempts.', 'helix' ), $name ),
						);
					}
				}
				return null;
			case 'headers':
				$found = $external ? self::probe_headers() : get_transient( 'helix_mnt_hdr_probe' );
				if ( ! is_array( $found ) ) {
					return null;
				}
				if ( null === $found ) {
					return null;
				}
				$mine = isset( self::$applied['headers'] );
				// When our rule is on we cannot tell ours from theirs on the wire; report only when off.
				if ( $mine ) {
					return null;
				}
				$have = array_keys( array_filter( $found ) );
				if ( count( $have ) === count( self::HEADERS ) ) {
					return array(
						'by'   => 'server',
						'note' => __( 'All four headers are already sent by the server, host or theme.', 'helix' ),
					);
				}
				if ( $have ) {
					return array(
						'by'      => 'server',
						'partial' => true,
						/* translators: %s: header names */
						'note'    => sprintf( __( 'Already sent by the server, host or theme: %s. Helix would only add the missing ones.', 'helix' ), implode( ', ', $have ) ),
					);
				}
				return null;
			case 'user_enum':
				if ( isset( self::$applied['user_enum'] ) ) {
					return null;
				}
				$code = get_transient( 'helix_mnt_users_probe' );
				if ( false === $code && $external ) {
					$res  = self::loopback( rest_url( 'wp/v2/users' ) );
					$code = $res ? (int) $res['code'] : 0;
					set_transient( 'helix_mnt_users_probe', $code, 10 * MINUTE_IN_SECONDS );
				}
				if ( in_array( (int) $code, array( 401, 403, 404 ), true ) ) {
					return array(
						'by'   => 'theme',
						'note' => __( 'The public users endpoint is already blocked by the theme, a plugin or the host.', 'helix' ),
					);
				}
				return null;
		}
		return null;
	}

	/**
	 * Which security headers the home page sends (null when the probe failed).
	 *
	 * @return array|null name => bool
	 */
	private static function probe_headers() {
		$cache = get_transient( 'helix_mnt_hdr_probe' );
		if ( is_array( $cache ) ) {
			return $cache;
		}
		$res = self::loopback( home_url( '/' ) );
		if ( ! $res || $res['code'] <= 0 ) {
			return null;
		}
		$out = array();
		foreach ( self::HEADERS as $name => $value ) {
			$out[ $name ] = isset( $res['headers'][ strtolower( $name ) ] );
		}
		set_transient( 'helix_mnt_hdr_probe', $out, 10 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Unauthenticated loopback that bypasses edge caches. Tolerates 401/403 from host protection.
	 *
	 * @param string $url Same-site URL.
	 * @return array|null { code, headers }
	 */
	private static function loopback( $url ) {
		$home = wp_parse_url( home_url() );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( empty( $home['host'] ) || strtolower( (string) $host ) !== strtolower( $home['host'] ) ) {
			return null;
		}
		$url = add_query_arg( 'helix_nc', wp_rand( 100000, 999999 ), $url );
		$res = wp_remote_get(
			$url,
			array(
				'timeout'     => 6,
				'redirection' => 0,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
				'headers'     => array(
					'Cache-Control' => 'no-cache',
					'Pragma'        => 'no-cache',
				),
				'user-agent'  => 'Helix site check',
				'cookies'     => array(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return null;
		}
		$headers = array();
		foreach ( (array) wp_remote_retrieve_headers( $res ) as $k => $v ) {
			$headers[ strtolower( (string) $k ) ] = $v;
		}
		if ( is_object( wp_remote_retrieve_headers( $res ) ) && method_exists( wp_remote_retrieve_headers( $res ), 'getAll' ) ) {
			foreach ( wp_remote_retrieve_headers( $res )->getAll() as $k => $v ) {
				$headers[ strtolower( (string) $k ) ] = $v;
			}
		}
		return array(
			'code'    => (int) wp_remote_retrieve_response_code( $res ),
			'headers' => $headers,
		);
	}

	/**
	 * Users with at least one application password (count only).
	 *
	 * @return int
	 */
	private static function app_password_users() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value NOT IN ('', 'a:0:{}')", '_application_passwords' ) );
	}

	/**
	 * Full status for the admin screen.
	 *
	 * @param bool $probe Allow loopback probes.
	 * @return array
	 */
	public static function status( $probe = true ) {
		$state = self::state();
		$out   = array();
		$off   = defined( 'HELIX_DISABLE_HARDENING' ) && HELIX_DISABLE_HARDENING;
		foreach ( self::definitions() as $id => $def ) {
			$on       = ! empty( $state['rules'][ $id ] );
			$blocked  = self::blocked_reason( $id );
			$warnings = array();
			if ( 'app_passwords' === $id ) {
				$n = self::app_password_users();
				if ( $n ) {
					/* translators: %d: users */
					$warnings[] = sprintf( _n( '%d user has application passwords that would stop working.', '%d users have application passwords that would stop working.', $n, 'helix' ), $n );
				}
			}
			if ( 'login_limit' === $id && defined( 'HELIX_DISABLE_LOGIN_GUARD' ) && HELIX_DISABLE_LOGIN_GUARD ) {
				$warnings[] = __( 'HELIX_DISABLE_LOGIN_GUARD is set in wp-config.php, so the limiter is paused even when switched on.', 'helix' );
			}
			if ( $on && $blocked ) {
				$warnings[] = __( 'This rule is switched on but not applied, because of the reason shown.', 'helix' );
			}
			$changed = isset( $state['changed'][ $id ] ) ? $state['changed'][ $id ] : null;
			$who     = $changed ? get_userdata( (int) $changed['user'] ) : null;
			$out[]   = array_merge(
				$def,
				array(
					'id'       => $id,
					'enabled'  => $on,
					'applied'  => $on && ! $blocked && ! $off,
					'blocked'  => $blocked,
					'handled'  => self::handled_elsewhere( $id, $probe ),
					'warnings' => $warnings,
					'changed'  => $changed ? array(
						'at'   => gmdate( 'c', (int) $changed['at'] ),
						'user' => $who ? $who->display_name : '',
					) : null,
					'snippets' => array_map(
						static function ( $s ) {
							return array(
								'lang'  => $s[0],
								'label' => $s[1],
								'code'  => $s[2],
							);
						},
						$def['snippets']
					),
				)
			);
		}
		return array(
			'rules'     => $out,
			'killed'    => $off,
			'wpcom'     => self::is_wpcom(),
			'jetpack'   => self::jetpack_active(),
			'login'     => LoginGuard::settings(),
			'on_count'  => count( array_filter( $state['rules'] ) ),
		);
	}

	/**
	 * Switch a rule.
	 *
	 * @param string $id Rule.
	 * @param bool   $on On.
	 * @return true|\WP_Error
	 */
	public static function set( $id, $on ) {
		if ( ! in_array( $id, self::ids(), true ) ) {
			return new \WP_Error( 'helix_rule', __( 'Unknown hardening rule.', 'helix' ), array( 'status' => 400 ) );
		}
		$on = (bool) $on;
		if ( $on ) {
			$blocked = self::blocked_reason( $id );
			if ( $blocked ) {
				return new \WP_Error( 'helix_rule_blocked', $blocked, array( 'status' => 409 ) );
			}
		}
		$state = self::state();
		if ( (bool) ! empty( $state['rules'][ $id ] ) === $on ) {
			return true;
		}
		if ( $on ) {
			$state['rules'][ $id ] = true;
		} else {
			unset( $state['rules'][ $id ] );
		}
		$state['changed'][ $id ] = array(
			'at'   => time(),
			'user' => get_current_user_id(),
		);
		self::save( $state );
		delete_transient( 'helix_mnt_hdr_probe' );
		delete_transient( 'helix_mnt_users_probe' );
		$defs = self::definitions();
		Events::emit(
			$on ? 'maintenance.hardening.enabled' : 'maintenance.hardening.disabled',
			$on ? 'info' : 'low',
			sprintf(
				/* translators: %s: rule title */
				$on ? __( 'Hardening rule switched on: %s', 'helix' ) : __( 'Hardening rule switched off: %s', 'helix' ),
				$defs[ $id ]['title']
			),
			array( 'rule' => $id )
		);
		return true;
	}

	/**
	 * Switch every rule off.
	 *
	 * @return int Rules switched off.
	 */
	public static function revert_all() {
		$state = self::state();
		$n     = 0;
		foreach ( array_keys( array_filter( $state['rules'] ) ) as $id ) {
			if ( true === self::set( $id, false ) ) {
				++$n;
			}
		}
		if ( $n ) {
			Events::emit( 'maintenance.hardening.reverted', 'low', __( 'All hardening rules switched off', 'helix' ), array( 'count' => $n ) );
		}
		return $n;
	}

	/**
	 * Save login limiter settings.
	 *
	 * @param array $values attempts, window, lockout.
	 * @return array
	 */
	public static function save_login_settings( array $values ) {
		$state          = self::state();
		$cur            = LoginGuard::settings();
		$state['login'] = array(
			'attempts' => isset( $values['attempts'] ) ? max( 3, min( 20, (int) $values['attempts'] ) ) : $cur['attempts'],
			'window'   => isset( $values['window'] ) ? max( 5, min( 120, (int) $values['window'] ) ) : $cur['window'],
			'lockout'  => isset( $values['lockout'] ) ? max( 5, min( 1440, (int) $values['lockout'] ) ) : $cur['lockout'],
		);
		self::save( $state );
		return LoginGuard::settings();
	}
}
