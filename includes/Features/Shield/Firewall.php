<?php
/**
 * Request firewall runtime.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

defined( 'ABSPATH' ) || exit;

/**
 * Runs once per request: from the optional mu-plugin loader (early) or on plugins_loaded.
 * Order: kill switch → allow list → block list → bots → request rules → rate limits.
 * Logged-in users who can edit posts are never blocked by content rules (editors paste code).
 */
final class Firewall {

	/**
	 * Ran already this request.
	 *
	 * @var bool
	 */
	private static $ran = false;

	/**
	 * Settings.
	 *
	 * @var array
	 */
	private static $cfg = array();

	/**
	 * Entry from the mu-plugin loader (before other plugins). Requests that carry a login cookie
	 * are left to the normal run, because users cannot be verified this early.
	 *
	 * @return void
	 */
	public static function early() {
		if ( self::$ran || Feature::disabled_by_constant() || Feature::is_wpcom_host() || isset( $_GET[ Recovery::PARAM ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( 0 === strpos( sanitize_text_field( (string) $name ), 'wordpress_logged_in_' ) ) {
				return;
			}
		}
		$cfg = Feature::config();
		if ( empty( $cfg['enabled'] ) || empty( $cfg['firewall'] ) ) {
			return; // Shield switched off on the Features screen, or the firewall is off: do nothing early.
		}
		if ( ! defined( 'HELIX_SHIELD_EARLY' ) ) {
			define( 'HELIX_SHIELD_EARLY', true );
		}
		self::boot( $cfg );
	}

	/**
	 * Boot (plugins_loaded).
	 *
	 * @param array $cfg Settings.
	 * @return void
	 */
	public static function boot( array $cfg ) {
		if ( empty( $cfg['firewall'] ) || Feature::disabled_by_constant() ) {
			return;
		}
		self::$cfg = $cfg;
		if ( ! self::$ran ) {
			self::$ran = true;
			self::inspect();
		}
		// Hooks that need WordPress further along.
		if ( did_action( 'plugins_loaded' ) || doing_action( 'plugins_loaded' ) || ! defined( 'HELIX_SHIELD_EARLY' ) ) {
			self::hooks();
		} else {
			add_action( 'plugins_loaded', array( __CLASS__, 'hooks' ), 1 );
		}
	}

	/**
	 * Later hooks: REST user enumeration, REST / 404 rate limits, upload filter.
	 *
	 * @return void
	 */
	public static function hooks() {
		static $done = false;
		if ( $done || empty( self::$cfg ) ) {
			return;
		}
		$done = true;
		if ( 'off' !== self::mode( 'enum' ) ) {
			add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_enum' ), 5, 3 );
		}
		if ( 'off' !== self::mode( 'uploads' ) ) {
			add_filter( 'wp_handle_upload_prefilter', array( __CLASS__, 'upload_prefilter' ) );
		}
		if ( 'off' !== self::cfg( 'rate_rest', 'off' ) ) {
			add_filter( 'rest_pre_dispatch', array( __CLASS__, 'rest_rate' ), 4, 3 );
		}
		if ( 'off' !== self::cfg( 'rate_404', 'off' ) ) {
			add_action( 'template_redirect', array( __CLASS__, 'rate_404' ), 0 );
		}
	}

	/**
	 * Setting.
	 *
	 * @param string $key      Key.
	 * @param mixed  $fallback Fallback.
	 * @return mixed
	 */
	private static function cfg( $key, $fallback = null ) {
		return array_key_exists( $key, self::$cfg ) ? self::$cfg[ $key ] : $fallback;
	}

	/**
	 * Mode of a rule: off|log|block.
	 *
	 * @param string $rule Rule.
	 * @return string
	 */
	public static function mode( $rule ) {
		$m = (string) self::cfg( 'rule_' . $rule, 'off' );
		return in_array( $m, array( 'off', 'log', 'block' ), true ) ? $m : 'off';
	}

	/**
	 * Client IP.
	 *
	 * @return string
	 */
	public static function ip() {
		return Ip::client( self::$cfg ? self::$cfg : Feature::config() );
	}

	/**
	 * Allow list = typed allow list + admin IPs remembered when blocking was switched on.
	 *
	 * @param array $cfg Settings.
	 * @return string[]
	 */
	public static function allow_list( array $cfg ) {
		$list  = Ip::parse_list( isset( $cfg['allow_ips'] ) ? $cfg['allow_ips'] : '' );
		$state = Feature::state();
		if ( ! empty( $state['admin_ips'] ) && is_array( $state['admin_ips'] ) ) {
			foreach ( $state['admin_ips'] as $row ) {
				if ( ! empty( $row['ip'] ) ) {
					$list[] = (string) $row['ip'];
				}
			}
		}
		return $list;
	}

	/**
	 * Whether the client is allow-listed.
	 *
	 * @return bool
	 */
	public static function allowed() {
		static $cache = null;
		if ( null === $cache ) {
			$cache = Ip::in_list( self::ip(), self::allow_list( self::$cfg ) );
		}
		return $cache;
	}

	/**
	 * Inspect the request.
	 *
	 * @return void
	 */
	private static function inspect() {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}
		$ip = self::ip();
		if ( self::allowed() ) {
			return;
		}

		// Block list.
		if ( 'off' !== self::mode( 'blocklist' ) ) {
			$block = Ip::parse_list( (string) self::cfg( 'block_ips', '' ) );
			if ( $block && Ip::in_list( $ip, $block ) ) {
				self::decide( 'blocklist', __( 'IP address is on the block list', 'helix' ), false );
			}
		}

		// Bad bots.
		if ( 'off' !== self::mode( 'bots' ) ) {
			$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
			$hit = Rules::check_bot( $ua );
			if ( '' !== $hit ) {
				/* translators: %s: tool name */
				self::decide( 'bots', sprintf( __( 'Attack tool user agent: %s', 'helix' ), $hit ), false );
			}
		}

		$is_xmlrpc = self::is_xmlrpc();
		$body      = '';
		if ( $is_xmlrpc || self::is_json_request() ) {
			$body = (string) file_get_contents( 'php://input', false, null, 0, 262144 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}

		// Request content rules.
		$values = Rules::flatten( wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security
		$values = Rules::flatten( wp_unslash( $_POST ), 0, $values ); // phpcs:ignore WordPress.Security
		if ( '' !== $body && ! $is_xmlrpc ) {
			$json = json_decode( $body, true );
			if ( is_array( $json ) ) {
				$values = Rules::flatten( $json, 0, $values );
			}
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		foreach ( array( 'sqli', 'xss', 'traversal' ) as $rule ) {
			if ( 'off' === self::mode( $rule ) ) {
				continue;
			}
			$hit = Rules::check( $rule, $values );
			if ( '' === $hit && 'traversal' === $rule ) {
				$hit = Rules::check_path( $uri );
			}
			if ( '' !== $hit ) {
				self::decide( $rule, self::sample( $hit ), true );
			}
		}
		if ( 'off' !== self::mode( 'object' ) ) {
			$cookies = Rules::flatten( wp_unslash( $_COOKIE ) ); // phpcs:ignore WordPress.Security
			$hit     = Rules::check( 'object', array_merge( $values, $cookies ) );
			if ( '' !== $hit ) {
				self::decide( 'object', self::sample( $hit ), true );
			}
		}
		if ( 'off' !== self::mode( 'uploads' ) && ! empty( $_FILES ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- firewall inspects every request as data; a nonce is not meaningful here.
			$hit = Rules::check_uploads( $_FILES ); // phpcs:ignore WordPress.Security
			if ( '' !== $hit ) {
				/* translators: %s: file name */
				self::decide( 'uploads', sprintf( __( 'Upload that could run as code: %s', 'helix' ), self::sample( $hit ) ), true );
			}
		}

		// XML-RPC.
		if ( $is_xmlrpc ) {
			if ( 'off' !== self::mode( 'multicall' ) ) {
				$hit = Rules::check_multicall( $body );
				if ( '' !== $hit ) {
					self::decide( 'multicall', $hit, false );
				}
			}
			self::rate( 'xmlrpc' );
		}

		// ?author=N enumeration on the front end (logged-out visitors only; checked on cookie presence first).
		if ( 'off' !== self::mode( 'enum' ) && ! is_admin() && '' !== Rules::check_author_enum( wp_unslash( $_GET ) ) ) { // phpcs:ignore WordPress.Security
			if ( ! self::has_login_cookie() || ! self::logged_in_user() ) {
				self::decide( 'enum', __( 'Author archive probe (?author=N)', 'helix' ), false );
			}
		}

		// Rate-limit lockouts carry over to every public request of that IP for a few minutes.
		if ( 'block' === self::cfg( 'rate_404', 'off' ) || 'block' === self::cfg( 'rate_xmlrpc', 'off' ) || 'block' === self::cfg( 'rate_rest', 'off' ) ) {
			$lock = Store::active_lockout( $ip, 'rate' );
			if ( $lock && ! self::trusted_user() ) {
				self::respond( 429, 0, __( 'Too many requests from your address. Please wait a few minutes.', 'helix' ), strtotime( $lock['until_at'] . ' UTC' ) - time() );
			}
		}
	}

	/**
	 * Short, safe sample of a match for the log.
	 *
	 * @param string $hit Hit.
	 * @return string
	 */
	private static function sample( $hit ) {
		return Store::clip( preg_replace( '/[\x00-\x1f]+/', ' ', (string) $hit ), 100 );
	}

	/**
	 * Log or block for a rule.
	 *
	 * @param string $rule          Rule.
	 * @param string $detail        Detail.
	 * @param bool   $trust_editors Skip for logged-in users who can edit posts.
	 * @return void
	 */
	public static function decide( $rule, $detail, $trust_editors ) {
		$mode = 'enum' === $rule || 'blocklist' === $rule || 'bots' === $rule || 'multicall' === $rule || 'uploads' === $rule || 'sqli' === $rule || 'xss' === $rule || 'traversal' === $rule || 'object' === $rule ? self::mode( $rule ) : 'off';
		if ( 'off' === $mode ) {
			return;
		}
		if ( $trust_editors && self::has_login_cookie() && self::trusted_user() ) {
			return;
		}
		$id = Store::log(
			array(
				'kind'   => 'firewall',
				'rule'   => $rule,
				'action' => 'block' === $mode ? 'blocked' : 'logged',
				'ip'     => self::ip(),
				'detail' => $detail,
			)
		);
		if ( 'block' === $mode ) {
			self::respond( 403, $id, '' );
		}
	}

	/**
	 * Rate limit one scope (xmlrpc|rest|404).
	 *
	 * @param string $scope Scope.
	 * @return void
	 */
	public static function rate( $scope ) {
		$mode = (string) self::cfg( 'rate_' . $scope, 'off' );
		if ( 'off' === $mode || self::allowed() ) {
			return;
		}
		$ip    = self::ip();
		$limit = max( 5, (int) self::cfg( 'rate_' . $scope . '_limit', 60 ) );
		$hits  = Store::hit( $scope, $ip );
		if ( $hits <= $limit ) {
			return;
		}
		if ( $hits > $limit + 1 && 'block' !== $mode ) {
			return; // Log the first request over the limit once per window.
		}
		/* translators: 1: hits, 2: scope, 3: limit */
		$detail = sprintf( __( '%1$d %2$s requests in a minute (limit %3$d)', 'helix' ), $hits, '404' === $scope ? '404' : strtoupper( $scope ), $limit );
		if ( 'block' === $mode ) {
			if ( self::trusted_user() ) {
				return;
			}
			$minutes = max( 1, min( 1440, (int) self::cfg( 'rate_block_minutes', 10 ) ) );
			if ( ! Store::active_lockout( $ip, 'rate' ) ) {
				Store::lock( $ip, 'rate', $minutes, $detail );
				$id = Store::log(
					array(
						'kind'   => 'rate',
						'rule'   => 'rate_' . $scope,
						'action' => 'blocked',
						'ip'     => $ip,
						'detail' => $detail,
					)
				);
			} else {
				$id = 0;
			}
			self::respond( 429, $id, __( 'Too many requests from your address. Please wait a few minutes.', 'helix' ), $minutes * 60 );
		}
		Store::log(
			array(
				'kind'   => 'rate',
				'rule'   => 'rate_' . $scope,
				'action' => 'logged',
				'ip'     => $ip,
				'detail' => $detail,
			)
		);
	}

	/**
	 * REST: users endpoint for logged-out visitors.
	 *
	 * @param mixed            $result  Result.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function rest_enum( $result, $server, $request ) {
		if ( null !== $result || is_user_logged_in() || self::allowed() ) {
			return $result;
		}
		$route = (string) $request->get_route();
		if ( ! preg_match( '#^/wp/v2/users(?:/|$)#', $route ) ) {
			return $result;
		}
		$mode = self::mode( 'enum' );
		Store::log(
			array(
				'kind'   => 'firewall',
				'rule'   => 'enum',
				'action' => 'block' === $mode ? 'blocked' : 'logged',
				'ip'     => self::ip(),
				'detail' => __( 'User list requested through the REST API while logged out', 'helix' ),
			)
		);
		if ( 'block' === $mode ) {
			return new \WP_Error( 'rest_user_cannot_view', __( 'Sorry, you are not allowed to list users.', 'helix' ), array( 'status' => 401 ) );
		}
		return $result;
	}

	/**
	 * REST rate limit (logged-out requests only).
	 *
	 * @param mixed            $result  Result.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function rest_rate( $result, $server, $request ) {
		if ( null === $result && ! is_user_logged_in() ) {
			self::rate( 'rest' );
		}
		return $result;
	}

	/**
	 * 404 rate limit (logged-out visitors).
	 *
	 * @return void
	 */
	public static function rate_404() {
		if ( is_404() && ! is_user_logged_in() ) {
			self::rate( '404' );
		}
	}

	/**
	 * Media upload filter: refuse names that could run as code (block mode only).
	 *
	 * @param array $file File.
	 * @return array
	 */
	public static function upload_prefilter( $file ) {
		$name = isset( $file['name'] ) ? (string) $file['name'] : '';
		if ( '' !== $name && preg_match( Rules::UPLOAD_NAME, $name ) && 'block' === self::mode( 'uploads' ) ) {
			$file['error'] = __( 'This file type is not allowed because it could run as code on the server.', 'helix' );
		}
		return $file;
	}

	/**
	 * XML-RPC request.
	 *
	 * @return bool
	 */
	public static function is_xmlrpc() {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) {
			return true;
		}
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) : '';
		return 'xmlrpc.php' === basename( $script );
	}

	/**
	 * JSON body.
	 *
	 * @return bool
	 */
	private static function is_json_request() {
		$type = isset( $_SERVER['CONTENT_TYPE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) ) ) : '';
		return false !== strpos( $type, 'json' );
	}

	/**
	 * A WordPress login cookie is present (not verified).
	 *
	 * @return bool
	 */
	private static function has_login_cookie() {
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( 0 === strpos( sanitize_text_field( (string) $name ), 'wordpress_logged_in_' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Verified logged-in user id from the cookie (0 when none / too early).
	 *
	 * @return int
	 */
	private static function logged_in_user() {
		if ( ! function_exists( 'wp_validate_auth_cookie' ) || ! defined( 'LOGGED_IN_COOKIE' ) ) {
			return 0;
		}
		return (int) wp_validate_auth_cookie( '', 'logged_in' );
	}

	/**
	 * Logged-in user who may edit posts (content rules never block them).
	 *
	 * @return bool
	 */
	public static function trusted_user() {
		$uid = self::logged_in_user();
		return $uid > 0 && user_can( $uid, 'edit_posts' );
	}

	/**
	 * Send the block response and stop.
	 *
	 * @param int    $status  403|429.
	 * @param int    $id      Event id (reference).
	 * @param string $message Message.
	 * @param int    $retry   Retry-After seconds.
	 * @return void
	 */
	private static function respond( $status, $id, $message, $retry = 0 ) {
		$ref     = $id ? sprintf( 'HLX-SEC-%06d', (int) $id ) : '';
		$message = '' !== $message ? $message : __( 'This request was blocked by the site firewall.', 'helix' );
		if ( ! headers_sent() ) {
			status_header( $status );
			nocache_headers();
			header( 'X-Helix-Shield: blocked' );
			if ( $retry > 0 ) {
				header( 'Retry-After: ' . (int) $retry );
			}
		}
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$json = self::is_json_request() || false !== strpos( $uri, '/wp-json/' ) || isset( $_GET['rest_route'] ) || ( defined( 'DOING_AJAX' ) && DOING_AJAX ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $json ) {
			if ( ! headers_sent() ) {
				header( 'Content-Type: application/json; charset=utf-8' );
			}
			echo wp_json_encode(
				array(
					'code'    => 429 === $status ? 'helix_rate_limited' : 'helix_blocked',
					'message' => $message,
					'data'    => array(
						'status'    => $status,
						'reference' => $ref,
					),
				)
			);
			exit;
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=utf-8' );
		}
		// Standalone HTML exception: the firewall block page is served as an
		// EARLY response inside respond(), before any WordPress template or
		// wp_head() hook fires. wp_enqueue_style() has nothing to attach to
		// in this path. Inline <style> is required for the block page to
		// render at all when the firewall stops a request.
		$title = 429 === $status ? __( 'Slow down', 'helix' ) : __( 'Request blocked', 'helix' );
		echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $title ) . '</title>'
			. '<style>body{font:16px/1.5 system-ui,-apple-system,Segoe UI,sans-serif;margin:0;display:grid;place-items:center;min-height:100vh;background:#f6f7f7;color:#1d2327}main{max-width:32rem;padding:2rem}h1{font-size:1.25rem;margin:0 0 .5rem}code{background:#e7e8ea;padding:.1rem .35rem;border-radius:4px}@media (prefers-color-scheme:dark){body{background:#1d2327;color:#f0f0f1}code{background:#2c3338}}</style></head><body><main>'
			. '<h1>' . esc_html( $title ) . '</h1><p>' . esc_html( $message ) . '</p>'
			. ( $ref ? '<p>' . esc_html__( 'If you think this is a mistake, contact the site owner and quote this reference:', 'helix' ) . ' <code>' . esc_html( $ref ) . '</code></p>' : '' )
			. '</main></body></html>';
		exit;
	}
}
