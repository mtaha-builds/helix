<?php
/**
 * REST API & integrations diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\Modules\Cron\CallbackInspector;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Environment;
use Helix\Security\Redactor;

/**
 * Module "rest": REST API and admin-ajax availability, route inventory, external connectivity,
 * WooCommerce REST and webhooks.
 *
 * Read-only. Loopback requests only use GET, or POST to the module's own harmless ping action.
 */
class RestModule extends Module {

	/**
	 * AJAX action answered by ajax_ping().
	 */
	const PING_ACTION = 'helix_ping';

	/**
	 * Most per-namespace findings.
	 */
	const FINDING_LIMIT = 20;

	/**
	 * Namespaces registered by WordPress core.
	 *
	 * @var string[]
	 */
	const CORE_NAMESPACES = array( 'oembed/1.0', 'wp/v2', 'wp-site-health/v1', 'wp-block-editor/v1', 'wp-abilities/v1', 'batch/v1', 'batch' );

	/**
	 * Register the admin-ajax ping used by the admin_ajax check (called by Core\Plugin on load).
	 *
	 * @return void
	 */
	public function boot() {
		add_action( 'wp_ajax_' . self::PING_ACTION, array( __CLASS__, 'ajax_ping' ) );
		add_action( 'wp_ajax_nopriv_' . self::PING_ACTION, array( __CLASS__, 'ajax_ping' ) );
	}

	/**
	 * Answer the admin-ajax ping. Returns no site data.
	 *
	 * @return void
	 */
	public static function ajax_ping() {
		wp_send_json_success( array( 'pong' => true ) );
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'rest';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'REST API & integrations', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'REST API availability for visitors and logged-in users, common endpoints, route inventory, admin-ajax, connectivity to WordPress.org, WooCommerce REST and webhooks.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'availability'  => __( 'REST API availability', 'helix' ),
			'authenticated' => __( 'Authenticated REST request', 'helix' ),
			'endpoints'     => __( 'Common REST endpoints', 'helix' ),
			'routes'        => __( 'REST route inventory', 'helix' ),
			'admin_ajax'    => __( 'admin-ajax.php loopback', 'helix' ),
			'external'      => __( 'Connectivity to WordPress.org', 'helix' ),
			'woocommerce'   => __( 'WooCommerce REST API', 'helix' ),
			'webhooks'      => __( 'Webhooks', 'helix' ),
		);
	}

	/**
	 * Run one check.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		switch ( $check ) {
			case 'availability':
				return $this->check_availability( $ctx );
			case 'authenticated':
				return $this->check_authenticated( $ctx );
			case 'endpoints':
				return $this->check_endpoints( $ctx );
			case 'routes':
				return $this->check_routes( $ctx );
			case 'admin_ajax':
				return $this->check_admin_ajax( $ctx );
			case 'external':
				return $this->check_external( $ctx );
			case 'woocommerce':
				return $this->check_woocommerce( $ctx );
			case 'webhooks':
				return $this->check_webhooks( $ctx );
		}
		return $this->unknown_check( $check );
	}

	/**
	 * Build a finding with stable identity.
	 *
	 * @param string $check       Check slug.
	 * @param string $key         Stable key.
	 * @param string $severity    Severity.
	 * @param string $confidence  Confidence.
	 * @param string $title       Title.
	 * @param string $description Description.
	 * @param array  $rec         Recommendation.
	 * @param array  $evidence    Evidence.
	 * @param array  $component   Component {type, slug}.
	 * @return Finding
	 */
	private function make( $check, $key, $severity, $confidence, $title, $description, array $rec, array $evidence = array(), array $component = array() ) {
		if ( ! isset( $rec['priority'] ) ) {
			$rec['priority'] = $severity;
		}
		$f    = $this->finding( $check, $severity, $title )
			->confidence( $confidence )
			->description( $description )
			->evidence( $evidence )
			->recommendation( $rec )
			->fingerprint_parts( array( 'rest', $check, $key ) );
		$type = isset( $component['type'] ) ? (string) $component['type'] : '';
		if ( in_array( $type, array( 'plugin', 'mu-plugin', 'theme', 'core', 'dropin', 'server', 'config' ), true ) ) {
			$f->source( $type, isset( $component['slug'] ) ? (string) $component['slug'] : '' );
		} else {
			$f->source( 'other', 'rest-api' );
		}
		return $f;
	}

	/**
	 * Path + query of a URL (for display without the host).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function display_path( $url ) {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		return '' === $query ? $path : $path . '?' . $query;
	}

	/**
	 * Short, redacted excerpt of a response body.
	 *
	 * @param string $body Body.
	 * @param int    $max  Max length.
	 * @return string
	 */
	private static function excerpt( $body, $max = 300 ) {
		$text = trim( wp_strip_all_tags( (string) $body ) );
		$text = (string) preg_replace( '/\s+/', ' ', $text );
		if ( strlen( $text ) > $max ) {
			$text = substr( $text, 0, $max ) . '…';
		}
		return Redactor::redact_string( $text );
	}

	/**
	 * Components hooked into rest_authentication_errors (excluding core).
	 *
	 * @return array[]
	 */
	private static function auth_filters() {
		return array_values( CallbackInspector::hook_components( 'rest_authentication_errors', true ) );
	}

	/**
	 * Check: unauthenticated REST index.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_availability( ScanContext $ctx ) {
		$r      = $this->result( 'availability' );
		$url    = get_rest_url();
		$res    = $ctx->http()->loopback_request( $url, array( 'timeout' => 8 ) );
		$json   = json_decode( (string) $res['body'], true );
		$valid  = is_array( $json ) && isset( $json['namespaces'] );
		$code   = (int) $res['code'];
		$auth   = self::auth_filters();
		$pretty = '' !== (string) get_option( 'permalink_structure' );

		$data = array(
			'url'                  => self::display_path( $url ),
			'code'                 => $code,
			'time_ms'              => $res['time_ms'],
			'ttfb_ms'              => $res['ttfb_ms'],
			'valid_json'           => $valid,
			'namespaces'           => $valid ? count( (array) $json['namespaces'] ) : 0,
			'error'                => (string) $res['error'],
			'pretty_permalinks'    => $pretty,
			'auth_filters'         => $auth,
			'link_header_disabled' => ! has_action( 'template_redirect', 'rest_output_link_header' ),
		);

		if ( $valid && 200 === $code ) {
			$r->data( $data )->status( 'pass' )
				/* translators: 1: number of namespaces, 2: time in ms */
				->message( sprintf( __( 'The REST API answers visitors (%1$d namespaces, %2$s ms).', 'helix' ), count( (array) $json['namespaces'] ), number_format_i18n( (float) $res['time_ms'] ) ) );
			if ( (float) $res['time_ms'] > 3000 ) {
				$r->message( $r->get_message() . ' ' . __( 'The response is slow; see the Performance module for page timing.', 'helix' ) );
			}
			return $r;
		}

		// Pretty URL failing: does the ?rest_route= form work? Then rewrites are the problem.
		$fallback_ok = false;
		if ( $pretty && ( 404 === $code || '' !== $res['error'] || ! $valid ) ) {
			$fb               = $ctx->http()->loopback_request( add_query_arg( 'rest_route', '/', home_url( '/' ) ), array( 'timeout' => 8 ) );
			$fb_json          = json_decode( (string) $fb['body'], true );
			$fallback_ok      = 200 === (int) $fb['code'] && is_array( $fb_json ) && isset( $fb_json['namespaces'] );
			$data['fallback'] = array(
				'url'  => '?rest_route=/',
				'code' => (int) $fb['code'],
				'ok'   => $fallback_ok,
			);
		}
		if ( ! $valid && '' === $res['error'] ) {
			$data['body_excerpt'] = self::excerpt( $res['body'] );
		}
		$r->data( $data );

		$hosting = false;
		$dev     = false;
		$where   = __( 'Security plugin settings or server configuration', 'helix' );
		$comp    = array();
		if ( $fallback_ok ) {
			$key   = 'rewrite';
			$title = __( 'The /wp-json/ address does not work (rewrite problem)', 'helix' );
			/* translators: %d: HTTP code */
			$desc    = sprintf( __( 'The REST API answers at ?rest_route=/ but the pretty address /wp-json/ returned HTTP %d. The web server is not passing /wp-json/ to WordPress, usually because of missing or broken rewrite rules.', 'helix' ), $code );
			$sev     = 'high';
			$conf    = 'confirmed';
			$how     = __( 'Re-save Settings › Permalinks. On Apache check that .htaccess contains the WordPress rules and AllowOverride is enabled; on Nginx add "try_files $uri $uri/ /index.php?$args;".', 'helix' );
			$where   = __( '.htaccess or the Nginx server block', 'helix' );
			$hosting = true;
		} elseif ( '' !== $res['error'] ) {
			$key   = 'loopback_failed';
			$title = __( 'The REST API could not be reached by a loopback request', 'helix' );
			/* translators: %s: error */
			$desc    = sprintf( __( 'The server could not request its own REST API: %s. This also breaks Site Health checks and some plugin features.', 'helix' ), $res['error'] );
			$sev     = 'medium';
			$conf    = 'possible';
			$how     = __( 'Check that the site\'s domain resolves to the server from the server itself, that the firewall allows loopback requests and that the SSL certificate is valid.', 'helix' );
			$hosting = true;
		} elseif ( 401 === $code || 403 === $code ) {
			$key   = 'restricted';
			$title = __( 'The REST API is blocked for visitors', 'helix' );
			/* translators: %d: HTTP code */
			$desc = sprintf( __( 'The REST API index returned HTTP %d to an anonymous request.', 'helix' ), $code );
			if ( ! empty( $auth ) ) {
				/* translators: %s: component names */
				$desc .= ' ' . sprintf( __( 'Code from %s filters REST authentication and is the likely cause.', 'helix' ), implode( ', ', wp_list_pluck( $auth, 'name' ) ) );
				$comp  = $auth[0];
				$where = $auth[0]['name'];
			}
			$desc .= ' ' . __( 'Blocking anonymous access can be intentional, but it breaks features that call the API without logging in (embeds, some forms, headless front ends, contact and booking widgets).', 'helix' );
			$sev   = 'low';
			$conf  = 'likely';
			$how   = __( 'If this is intentional, allow the namespaces that public features need. Otherwise review the REST settings of the security plugin or server rules.', 'helix' );
		} else {
			$key   = 'broken';
			$title = __( 'The REST API is not responding correctly', 'helix' );
			/* translators: %d: HTTP code */
			$desc = sprintf( __( 'The REST API index returned HTTP %d or a response that is not valid JSON. PHP errors or extra output from a plugin or theme often cause this.', 'helix' ), $code );
			$sev  = 'high';
			$conf = ( $code >= 500 || 404 === $code || ( 200 === $code && ! $valid ) ) ? 'confirmed' : 'likely';
			$how  = __( 'Open the REST URL in a browser and look for PHP errors before the JSON, check Errors & logs, and temporarily switch plugins off on a staging copy to find the cause.', 'helix' );
			$dev  = true;
		}
		$r->status( 'restricted' === $key ? 'warn' : 'fail' )->message( $title );
		$r->finding(
			$this->make(
				'availability',
				$key,
				$sev,
				$conf,
				$title,
				$desc,
				array(
					'what'               => __( 'The WordPress REST API is unavailable or restricted for visitors.', 'helix' ),
					'why'                => __( 'The block editor, Site Health, many plugins and integrations depend on the REST API.', 'helix' ),
					'impact'             => __( '"Updating failed" errors in the editor, broken plugin features and failing integrations.', 'helix' ),
					'how'                => $how,
					'current'            => '' !== $res['error'] ? (string) $res['error'] : 'HTTP ' . $code . ( $valid ? '' : ' (no JSON)' ),
					'suggested'          => 'HTTP 200 + JSON',
					'where'              => $where,
					'hosting_access'     => $hosting,
					'developer_required' => $dev,
				),
				array(
					'url'   => self::display_path( $url ),
					'code'  => $code,
					'error' => (string) $res['error'],
				),
				$comp
			)
		);
		return $r;
	}

	/**
	 * Check: cookie-authenticated REST request (Site Health style).
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_authenticated( ScanContext $ctx ) {
		$r = $this->result( 'authenticated' );
		if ( ! is_user_logged_in() || ! defined( 'LOGGED_IN_COOKIE' ) || empty( $_COOKIE[ LOGGED_IN_COOKIE ] ) ) {
			$r->status( 'skip' )
				->message( __( 'Skipped: this scan was not started from a logged-in browser session.', 'helix' ) )
				->limitation( __( 'The authenticated REST test reuses the administrator\'s login cookies, like Site Health. Scheduled scans and command-line scans have no cookies, so the test can only run from the dashboard.', 'helix' ) );
			return $r;
		}
		$url     = add_query_arg( 'context', 'edit', rest_url( 'wp/v2/types/post' ) );
		$headers = array( 'X-WP-Nonce' => wp_create_nonce( 'wp_rest' ) );
		if ( isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
			// Pass HTTP basic authentication through to the site itself, as Site Health does.
			$headers['Authorization'] = 'Basic ' . base64_encode( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) . ':' . wp_unslash( $_SERVER['PHP_AUTH_PW'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		$res  = $ctx->http()->loopback_request(
			$url,
			array(
				'authenticated' => true,
				'headers'       => $headers,
				'timeout'       => 8,
			)
		);
		$code = (int) $res['code'];
		$json = json_decode( (string) $res['body'], true );
		$err  = is_array( $json ) && isset( $json['code'] ) ? (string) $json['code'] : '';
		$ok   = 200 === $code && is_array( $json ) && isset( $json['slug'] ) && 'post' === $json['slug'];
		$r->data(
			array(
				'url'        => self::display_path( $url ),
				'code'       => $code,
				'time_ms'    => $res['time_ms'],
				'error'      => (string) $res['error'],
				'error_code' => $err,
			)
		);
		if ( $ok ) {
			$r->status( 'pass' )
				/* translators: %s: time in ms */
				->message( sprintf( __( 'Logged-in REST requests work (edit context, %s ms).', 'helix' ), number_format_i18n( (float) $res['time_ms'] ) ) );
			return $r;
		}
		if ( '' !== $res['error'] ) {
			$r->status( 'skip' )
				/* translators: %s: error */
				->message( sprintf( __( 'Skipped: the loopback request failed (%s); see "REST API availability".', 'helix' ), $res['error'] ) );
			return $r;
		}
		if ( 'rest_cookie_invalid_nonce' === $err ) {
			$key  = 'nonce';
			$desc = __( 'The REST API rejected the logged-in request with "rest_cookie_invalid_nonce". A page cache serving stale nonces, a cookie domain/path mismatch or a plugin changing the user session can cause this.', 'helix' );
			$how  = __( 'Exclude logged-in users and /wp-json/ from page caching, check COOKIE_DOMAIN / COOKIEPATH in wp-config.php and that Site and Home URLs use the same domain and protocol.', 'helix' );
		} elseif ( 401 === $code || 403 === $code ) {
			$key = 'denied';
			/* translators: 1: HTTP code, 2: error code */
			$desc = sprintf( __( 'A request with the administrator\'s cookies and a valid nonce returned HTTP %1$d (%2$s). Logged-in REST requests are being blocked, which breaks the block editor and admin features of many plugins.', 'helix' ), $code, '' === $err ? 'no code' : $err );
			$how  = __( 'Check security plugin REST restrictions, server rules that strip cookies on /wp-json/, and whether the Authorization header reaches PHP.', 'helix' );
		} else {
			$key = 'error';
			/* translators: %d: HTTP code */
			$desc = sprintf( __( 'The logged-in REST request returned HTTP %d instead of the post type description.', 'helix' ), $code );
			$how  = __( 'Open /wp-json/wp/v2/types/post?context=edit while logged in and look for PHP errors; check Errors & logs.', 'helix' );
		}
		$auth  = self::auth_filters();
		$title = __( 'Logged-in REST API requests fail', 'helix' );
		$r->status( 'fail' )->message( $title )->finding(
			$this->make(
				'authenticated',
				$key,
				'high',
				'confirmed',
				$title,
				$desc,
				array(
					'what'               => __( 'Authenticated REST requests do not work.', 'helix' ),
					'why'                => __( 'The block editor and most admin screens built with JavaScript use cookie-authenticated REST requests.', 'helix' ),
					'impact'             => __( 'Posts cannot be saved in the block editor, plugin settings pages fail to load.', 'helix' ),
					'how'                => $how,
					'current'            => 'HTTP ' . $code . ( '' === $err ? '' : ' ' . $err ),
					'suggested'          => 'HTTP 200',
					'where'              => empty( $auth ) ? __( 'Caching, security plugin or server configuration', 'helix' ) : $auth[0]['name'],
					'hosting_access'     => false,
					'developer_required' => 'error' === $key,
				),
				array(
					'code'         => $code,
					'error_code'   => $err,
					'auth_filters' => wp_list_pluck( $auth, 'name' ),
				),
				empty( $auth ) ? array() : $auth[0]
			)
		);
		return $r;
	}

	/**
	 * Check: common endpoints dispatched internally.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_endpoints( ScanContext $ctx ) {
		$r         = $this->result( 'endpoints' );
		$endpoints = array(
			'/wp/v2/types'      => array(),
			'/wp/v2/taxonomies' => array(),
			'/wp/v2/posts'      => array(
				'per_page' => 1,
				'_fields'  => 'id',
			),
			'/wp/v2/pages'      => array(
				'per_page' => 1,
				'_fields'  => 'id',
			),
			'/wp/v2/categories' => array(
				'per_page' => 1,
				'_fields'  => 'id',
			),
			'/wp/v2/media'      => array(
				'per_page' => 1,
				'_fields'  => 'id',
			),
			'/wp/v2/search'     => array(
				'per_page' => 1,
				'search'   => 'a',
			),
		);
		$results   = array();
		$failed    = array();
		$stop_at   = max( $ctx->deadline(), microtime( true ) + 2.5 );
		// Core endpoints call setup_postdata(), which overwrites the $post and $id globals: restore them afterwards.
		$saved_globals = array();
		foreach ( array( 'post', 'id', 'authordata', 'pages', 'multipage', 'more', 'numpages', 'page' ) as $global_name ) {
			if ( array_key_exists( $global_name, $GLOBALS ) ) {
				$saved_globals[ $global_name ] = $GLOBALS[ $global_name ];
			}
		}
		foreach ( $endpoints as $route => $params ) {
			$request = new \WP_REST_Request( 'GET', $route );
			$request->set_query_params( $params );
			$start  = microtime( true );
			$output = '';
			$status = 0;
			$code   = '';
			ob_start();
			try {
				$response = rest_do_request( $request );
				$status   = (int) $response->get_status();
				if ( $response->is_error() ) {
					$err  = $response->as_error();
					$code = (string) $err->get_error_code();
				}
			} catch ( \Throwable $e ) {
				$status = 500;
				$code   = 'exception';
				$output = Redactor::redact_string( get_class( $e ) . ': ' . $e->getMessage() );
			}
			$printed = (string) ob_get_clean();
			if ( '' !== trim( $printed ) && '' === $output ) {
				$output = self::excerpt( $printed, 200 );
			}
			$row       = array(
				'route'      => $route,
				'status'     => $status,
				'error_code' => $code,
				'time_ms'    => round( ( microtime( true ) - $start ) * 1000, 1 ),
				'output'     => $output,
			);
			$results[] = $row;
			if ( $status >= 500 || 404 === $status || ( '' !== $output && $status < 400 ) ) {
				$failed[] = $row;
			}
			if ( microtime( true ) > $stop_at ) {
				break;
			}
		}
		foreach ( $saved_globals as $global_name => $global_value ) {
			$GLOBALS[ $global_name ] = $global_value; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- restoring core globals.
		}
		$r->data(
			array(
				'endpoints' => $results,
				'method'    => 'internal dispatch (rest_do_request) as the scanning user',
			)
		);
		$r->limitation( __( 'Endpoints are dispatched inside this request, which tests the route handlers but not the web server; HTTP reachability is covered by "REST API availability".', 'helix' ) );
		if ( count( $results ) < count( $endpoints ) ) {
			$r->limitation( __( 'Some endpoints were not tested because the step time budget ran out.', 'helix' ) );
		}

		if ( empty( $failed ) ) {
			$slowest = 0.0;
			foreach ( $results as $row ) {
				$slowest = max( $slowest, (float) $row['time_ms'] );
			}
			$r->status( 'pass' )
				/* translators: 1: number of endpoints, 2: time in ms */
				->message( sprintf( __( '%1$d common endpoints respond correctly (slowest %2$s ms).', 'helix' ), count( $results ), number_format_i18n( $slowest ) ) );
			return $r;
		}
		foreach ( $failed as $row ) {
			if ( 404 === $row['status'] ) {
				/* translators: %s: route */
				$desc = sprintf( __( 'The core endpoint %s is not registered (rest_no_route). A plugin or theme probably removes core routes, which can break the block editor and integrations.', 'helix' ), $row['route'] );
				$sev  = 'medium';
				$conf = 'likely';
				$key  = 'missing|' . $row['route'];
			} elseif ( $row['status'] >= 500 ) {
				/* translators: 1: route, 2: HTTP code */
				$desc = sprintf( __( 'The endpoint %1$s failed with HTTP %2$d when dispatched internally.', 'helix' ), $row['route'], $row['status'] );
				$sev  = 'high';
				$conf = 'confirmed';
				$key  = 'error|' . $row['route'];
			} else {
				/* translators: %s: route */
				$desc = sprintf( __( 'The endpoint %s printed output (PHP notices or stray text) while handling the request. Over HTTP this output corrupts the JSON response.', 'helix' ), $row['route'] );
				$sev  = 'medium';
				$conf = 'confirmed';
				$key  = 'output|' . $row['route'];
			}
			$r->finding(
				$this->make(
					'endpoints',
					$key,
					$sev,
					$conf,
					/* translators: %s: route */
					sprintf( __( 'REST endpoint %s is not working', 'helix' ), $row['route'] ),
					$desc,
					array(
						'what'               => __( 'A core REST endpoint does not respond correctly.', 'helix' ),
						'why'                => __( 'The editor, search and integrations request these endpoints.', 'helix' ),
						'impact'             => __( 'Editor errors and broken features that list posts, pages or media.', 'helix' ),
						'how'                => __( 'Check Errors & logs for messages at the time of the scan and look for plugins that filter rest_endpoints or the affected post type.', 'helix' ),
						'current'            => 'HTTP ' . $row['status'] . ( '' === $row['error_code'] ? '' : ' ' . $row['error_code'] ),
						'suggested'          => 'HTTP 200',
						'where'              => __( 'The plugin or theme that changes this endpoint', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => true,
					),
					$row
				)
			);
		}
		$r->status( 'fail' )
			/* translators: %d: number of endpoints */
			->message( sprintf( _n( '%d common endpoint does not respond correctly.', '%d common endpoints do not respond correctly.', count( $failed ), 'helix' ), count( $failed ) ) );
		return $r;
	}

	/**
	 * Check: route inventory by namespace, routes without permission callbacks.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_routes( ScanContext $ctx ) {
		$r               = $this->result( 'routes' );
		$server          = rest_get_server();
		$routes          = $server->get_routes();
		$nss             = $server->get_namespaces();
		$by_ns           = array();
		$missing         = array();
		$public_write    = 0;
		$total_endpoints = 0;

		foreach ( $nss as $ns ) {
			$by_ns[ $ns ] = array(
				'namespace' => $ns,
				'routes'    => 0,
				'endpoints' => 0,
				'methods'   => array(),
				'owner'     => null,
				'core'      => in_array( $ns, self::CORE_NAMESPACES, true ),
			);
		}
		foreach ( $routes as $route => $handlers ) {
			$options = $server->get_route_options( $route );
			$ns      = isset( $options['namespace'] ) ? (string) $options['namespace'] : '';
			if ( '' === $ns ) {
				// Root index or a route registered without a namespace (legacy).
				$ns = '/' === $route ? '' : trim( (string) strtok( ltrim( $route, '/' ), '/' ) );
			}
			if ( '' === $ns ) {
				continue;
			}
			if ( ! isset( $by_ns[ $ns ] ) ) {
				$by_ns[ $ns ] = array(
					'namespace' => $ns,
					'routes'    => 0,
					'endpoints' => 0,
					'methods'   => array(),
					'owner'     => null,
					'core'      => in_array( $ns, self::CORE_NAMESPACES, true ),
				);
			}
			$is_index = ( '/' . $ns === $route );
			foreach ( (array) $handlers as $h ) {
				// Index and batch routes are built by WP_REST_Server itself.
				if ( isset( $h['callback'] ) && is_array( $h['callback'] ) && reset( $h['callback'] ) instanceof \WP_REST_Server ) {
					$is_index = true;
				}
			}
			++$by_ns[ $ns ]['routes'];
			foreach ( (array) $handlers as $h ) {
				++$by_ns[ $ns ]['endpoints'];
				++$total_endpoints;
				$methods = isset( $h['methods'] ) ? array_keys( array_filter( (array) $h['methods'] ) ) : array();
				foreach ( $methods as $m ) {
					$by_ns[ $ns ]['methods'][ $m ] = isset( $by_ns[ $ns ]['methods'][ $m ] ) ? $by_ns[ $ns ]['methods'][ $m ] + 1 : 1;
				}
				if ( null === $by_ns[ $ns ]['owner'] && ! $is_index && isset( $h['callback'] ) ) {
					$comp = CallbackInspector::component( $h['callback'] );
					if ( 'unknown' !== $comp['type'] ) {
						$by_ns[ $ns ]['owner'] = array(
							'type' => $comp['type'],
							'slug' => $comp['slug'],
							'name' => $comp['name'],
						);
					}
				}
				if ( $is_index ) {
					continue;
				}
				$writes = array_intersect( $methods, array( 'POST', 'PUT', 'PATCH', 'DELETE' ) );
				if ( ! isset( $h['permission_callback'] ) || null === $h['permission_callback'] ) {
					$missing[ $ns ][] = array(
						'route'   => $route,
						'methods' => $methods,
						'write'   => ! empty( $writes ),
					);
				} elseif ( '__return_true' === $h['permission_callback'] && ! empty( $writes ) ) {
					++$public_write;
				}
			}
		}
		foreach ( $by_ns as $ns => $row ) {
			ksort( $by_ns[ $ns ]['methods'] );
		}
		uasort(
			$by_ns,
			static function ( $a, $b ) {
				return $b['routes'] - $a['routes'];
			}
		);
		$missing_count = 0;
		foreach ( $missing as $list ) {
			$missing_count += count( $list );
		}
		$r->data(
			array(
				'namespaces'                  => array_values( $by_ns ),
				'namespace_count'             => count( $by_ns ),
				'route_count'                 => count( $routes ),
				'endpoint_count'              => $total_endpoints,
				'missing_permission_callback' => $missing_count,
				'public_write_endpoints'      => $public_write,
			)
		);
		$r->limitation( __( 'Endpoints deliberately public (permission callback "__return_true") are counted, not judged: many contact, search and checkout routes must be public. Each permission callback\'s logic is not evaluated.', 'helix' ) );

		$emitted = 0;
		foreach ( $missing as $ns => $list ) {
			if ( $emitted >= self::FINDING_LIMIT ) {
				break;
			}
			$owner  = isset( $by_ns[ $ns ]['owner'] ) ? $by_ns[ $ns ]['owner'] : null;
			$writes = array_filter(
				$list,
				static function ( $row ) {
					return $row['write'];
				}
			);
			$sev    = empty( $writes ) ? 'low' : 'medium';
			$r->finding(
				$this->make(
					'routes',
					'no_permission|' . $ns,
					$sev,
					'possible',
					/* translators: %s: namespace */
					sprintf( __( 'REST routes without a permission check in "%s"', 'helix' ), $ns ),
					sprintf(
						/* translators: 1: count, 2: namespace, 3: owner, 4: count of write routes */
						__( '%1$d endpoint(s) in the namespace "%2$s" (registered by %3$s) have no permission_callback, so anyone can call them; %4$d of them accept write methods. The handler may still check permissions itself, so this needs a manual review.', 'helix' ),
						count( $list ),
						$ns,
						null === $owner ? __( 'an unknown component', 'helix' ) : $owner['name'],
						count( $writes )
					),
					array(
						'what'               => __( 'REST endpoints are registered without a permission callback.', 'helix' ),
						'why'                => __( 'Since WordPress 5.5 every route must declare who may call it; a missing callback makes the endpoint public.', 'helix' ),
						'impact'             => __( 'If the handler does not check capabilities itself, visitors could read or change data.', 'helix' ),
						'how'                => __( 'Update the plugin. A developer should add a permission_callback (current_user_can(...) or "__return_true" for intentionally public routes).', 'helix' ),
						'current'            => __( 'permission_callback missing', 'helix' ),
						'suggested'          => __( 'Explicit permission_callback', 'helix' ),
						'where'              => null === $owner ? $ns : $owner['name'],
						'hosting_access'     => false,
						'developer_required' => true,
					),
					array(
						'namespace' => $ns,
						'routes'    => array_slice( wp_list_pluck( $list, 'route' ), 0, 10 ),
						'count'     => count( $list ),
						'write'     => count( $writes ),
					),
					null === $owner ? array() : $owner
				)
			);
			++$emitted;
		}

		$msg = sprintf(
			/* translators: 1: number of routes, 2: number of namespaces */
			__( '%1$d routes in %2$d namespaces.', 'helix' ),
			count( $routes ),
			count( $by_ns )
		);
		if ( $emitted > 0 ) {
			/* translators: %d: number of endpoints */
			$r->status( 'warn' )->message( $msg . ' ' . sprintf( _n( '%d endpoint has no permission callback.', '%d endpoints have no permission callback.', $missing_count, 'helix' ), $missing_count ) );
		} else {
			$r->status( 'pass' )->message( $msg . ' ' . __( 'Every endpoint declares a permission callback.', 'helix' ) );
		}
		return $r;
	}

	/**
	 * Check: admin-ajax.php loopback with the module's own ping action.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_admin_ajax( ScanContext $ctx ) {
		$r     = $this->result( 'admin_ajax' );
		$url   = admin_url( 'admin-ajax.php' );
		$local = Environment::is_local();
		$res   = $ctx->http()->loopback_request(
			$url,
			array(
				'method'      => 'POST',
				'body'        => array( 'action' => self::PING_ACTION ),
				'timeout'     => 8,
				'redirection' => 0,
			)
		);
		$code  = (int) $res['code'];
		$body  = (string) $res['body'];
		$trim  = ltrim( $body, "\xEF\xBB\xBF \t\r\n" );
		$json  = json_decode( $body, true );
		$ok    = 200 === $code && is_array( $json ) && ! empty( $json['success'] );
		$pos   = strpos( $body, '{"success"' );
		$extra = ( false !== $pos && $pos > 0 ) ? substr( $body, 0, $pos ) : '';
		$r->data(
			array(
				'url'          => self::display_path( $url ),
				'action'       => self::PING_ACTION,
				'code'         => $code,
				'time_ms'      => $res['time_ms'],
				'error'        => (string) $res['error'],
				'valid_json'   => is_array( $json ),
				'extra_output' => '' === $extra ? '' : self::excerpt( $extra, 200 ),
				'bom'          => 0 === strpos( $body, "\xEF\xBB\xBF" ),
			)
		);

		if ( $ok ) {
			$r->status( 'pass' )
				/* translators: %s: time in ms */
				->message( sprintf( __( 'admin-ajax.php answers loopback requests (%s ms).', 'helix' ), number_format_i18n( (float) $res['time_ms'] ) ) );
			if ( (float) $res['time_ms'] > 2000 && ! $local ) {
				$r->status( 'warn' )->finding(
					$this->make(
						'admin_ajax',
						'slow',
						'low',
						'likely',
						__( 'admin-ajax.php is slow', 'helix' ),
						/* translators: %s: time in ms */
						sprintf( __( 'A minimal admin-ajax.php request took %s ms. Every AJAX request loads all plugins, so this time is added to every AJAX feature on the site (cart fragments, forms, live search).', 'helix' ), number_format_i18n( (float) $res['time_ms'] ) ),
						array(
							'what'               => __( 'The baseline AJAX response time is high.', 'helix' ),
							'why'                => __( 'admin-ajax.php boots the full WordPress stack for every call.', 'helix' ),
							'impact'             => __( 'Slow forms, carts and admin screens; high server load from frequent AJAX polling.', 'helix' ),
							'how'                => __( 'Review the Performance module (object cache, OPcache, heavy plugins) and limit Heartbeat/AJAX polling.', 'helix' ),
							'current'            => number_format_i18n( (float) $res['time_ms'] ) . ' ms',
							'suggested'          => '< 1000 ms',
							'where'              => __( 'Hosting and plugin configuration', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
						),
						array( 'time_ms' => $res['time_ms'] )
					)
				);
			}
			if ( '' !== trim( $extra ) || 0 === strpos( $body, "\xEF\xBB\xBF" ) ) {
				$r->status( 'warn' )->message( __( 'admin-ajax.php works but prints extra output before the JSON response.', 'helix' ) )
					->finding( $this->extra_output_finding( $extra, $body ) );
			}
			return $r;
		}

		if ( 400 === $code && '0' === trim( $trim ) ) {
			$r->status( 'error' )
				->message( __( 'admin-ajax.php answered but the Helix ping action was not registered, so the result cannot be interpreted.', 'helix' ) )
				->limitation( __( 'The ping action is registered when Helix loads; another plugin may be short-circuiting admin-ajax.php.', 'helix' ) );
			return $r;
		}

		if ( 200 === $code && false !== $pos && '' !== trim( $extra ) ) {
			$r->status( 'fail' )->message( __( 'admin-ajax.php responses contain extra output before the JSON.', 'helix' ) )
				->finding( $this->extra_output_finding( $extra, $body ) );
			return $r;
		}

		if ( '' !== $res['error'] ) {
			$key = 'unreachable';
			/* translators: %s: error */
			$desc = sprintf( __( 'The server could not reach its own admin-ajax.php: %s.', 'helix' ), $res['error'] );
			$sev  = 'medium';
			$conf = 'possible';
		} elseif ( 401 === $code || 403 === $code ) {
			$key = 'blocked';
			/* translators: %d: HTTP code */
			$desc = sprintf( __( 'admin-ajax.php answered HTTP %d to an anonymous request. Many themes and plugins call admin-ajax.php for visitors (forms, carts, filters), and those features fail when it is blocked.', 'helix' ), $code );
			$sev  = 'medium';
			$conf = 'likely';
		} else {
			$key = 'error';
			/* translators: %d: HTTP code */
			$desc = sprintf( __( 'admin-ajax.php answered HTTP %d or a response that is not the expected JSON. A fatal error or a plugin interrupting AJAX requests is likely.', 'helix' ), $code );
			$sev  = 'high';
			$conf = $code >= 500 ? 'confirmed' : 'likely';
		}
		if ( $local && 'error' !== $key ) {
			$sev = 'low';
		}
		$title = __( 'admin-ajax.php is not working for visitors', 'helix' );
		$r->status( 'fail' )->message( $title )->finding(
			$this->make(
				'admin_ajax',
				$key,
				$sev,
				$conf,
				$title,
				$desc,
				array(
					'what'               => __( 'AJAX requests to admin-ajax.php fail.', 'helix' ),
					'why'                => __( 'admin-ajax.php is the classic endpoint for AJAX features in themes and plugins.', 'helix' ),
					'impact'             => __( 'Forms, filters, carts and admin features that use AJAX stop working.', 'helix' ),
					'how'                => __( 'Check firewall or security-plugin rules for /wp-admin/admin-ajax.php (it must stay reachable for visitors), and Errors & logs for fatal errors.', 'helix' ),
					'current'            => '' !== $res['error'] ? (string) $res['error'] : 'HTTP ' . $code,
					'suggested'          => 'HTTP 200 + JSON',
					'where'              => __( 'Security plugin, server or firewall configuration', 'helix' ),
					'hosting_access'     => 'unreachable' === $key,
					'developer_required' => 'error' === $key,
				),
				array(
					'code'         => $code,
					'error'        => (string) $res['error'],
					'body_excerpt' => self::excerpt( $body, 200 ),
				)
			)
		);
		return $r;
	}

	/**
	 * Finding for output printed before AJAX JSON.
	 *
	 * @param string $extra Output before the JSON.
	 * @param string $body  Full body.
	 * @return Finding
	 */
	private function extra_output_finding( $extra, $body ) {
		$bom = 0 === strpos( $body, "\xEF\xBB\xBF" );
		return $this->make(
			'admin_ajax',
			'extra_output',
			'medium',
			'confirmed',
			__( 'Extra output corrupts AJAX responses', 'helix' ),
			$bom
				? __( 'admin-ajax.php responses start with a UTF-8 byte order mark (BOM). A PHP file in a plugin, the theme or wp-config.php was saved with a BOM, which breaks JSON parsing in strict clients.', 'helix' )
				: __( 'admin-ajax.php printed text (often PHP notices or whitespace after a closing ?> tag) before the JSON response. JavaScript that parses the response fails.', 'helix' ),
			array(
				'what'               => __( 'AJAX responses contain unexpected output.', 'helix' ),
				'why'                => __( 'Clients expect pure JSON; anything before it is a parse error.', 'helix' ),
				'impact'             => __( 'AJAX features fail with "Unexpected token" errors.', 'helix' ),
				'how'                => $bom
					? __( 'Find the PHP file saved with a BOM (recently edited files first) and re-save it as UTF-8 without BOM.', 'helix' )
					: __( 'Turn off display_errors on production and fix the notices shown in the excerpt; remove whitespace after closing ?> tags.', 'helix' ),
				'current'            => $bom ? 'BOM' : self::excerpt( $extra, 120 ),
				'suggested'          => __( 'JSON only', 'helix' ),
				'where'              => __( 'The file named in the output, or the most recently edited plugin/theme file', 'helix' ),
				'hosting_access'     => false,
				'developer_required' => true,
			),
			array(
				'excerpt' => self::excerpt( $extra, 300 ),
				'bom'     => $bom,
			)
		);
	}

	/**
	 * Check: connectivity to api.wordpress.org.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_external( ScanContext $ctx ) {
		$r             = $this->result( 'external' );
		$blocked       = defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL;
		$allowed       = defined( 'WP_ACCESSIBLE_HOSTS' ) ? (string) WP_ACCESSIBLE_HOSTS : '';
		$wporg_allowed = ! $blocked || ( '' !== $allowed && ( false !== strpos( $allowed, 'api.wordpress.org' ) || false !== strpos( $allowed, '*.wordpress.org' ) ) );
		$transport     = array(
			'curl'    => function_exists( 'curl_version' ),
			'openssl' => extension_loaded( 'openssl' ),
		);
		if ( function_exists( 'curl_version' ) ) {
			$cv                        = curl_version();
			$transport['curl_version'] = isset( $cv['version'] ) ? (string) $cv['version'] : '';
			$transport['ssl_version']  = isset( $cv['ssl_version'] ) ? (string) $cv['ssl_version'] : '';
		}

		$base = array(
			'WP_HTTP_BLOCK_EXTERNAL' => $blocked,
			'WP_ACCESSIBLE_HOSTS'    => $allowed,
			'transport'              => $transport,
		);

		if ( ! $ctx->external_allowed() ) {
			$r->data( $base )->status( 'skip' )
				->message( __( 'Skipped: external reference checks are turned off in Helix settings.', 'helix' ) )
				->limitation( __( 'Enable "External reference checks" to test connectivity to api.wordpress.org.', 'helix' ) );
			return $r;
		}
		if ( ! $wporg_allowed ) {
			$r->data( $base )->status( 'warn' )
				->message( __( 'WP_HTTP_BLOCK_EXTERNAL blocks api.wordpress.org.', 'helix' ) )
				->finding(
					$this->make(
						'external',
						'blocked_constant',
						Environment::is_production() ? 'medium' : 'low',
						'confirmed',
						__( 'Outgoing requests to WordPress.org are blocked', 'helix' ),
						__( 'WP_HTTP_BLOCK_EXTERNAL is enabled and api.wordpress.org is not in WP_ACCESSIBLE_HOSTS, so WordPress cannot check for core, plugin, theme or translation updates, including security releases.', 'helix' ),
						array(
							'what'               => __( 'WordPress cannot reach the update servers.', 'helix' ),
							'why'                => __( 'Update checks and one-click updates download from api.wordpress.org and downloads.wordpress.org.', 'helix' ),
							'impact'             => __( 'Security updates go unnoticed.', 'helix' ),
							'how'                => __( 'Add "api.wordpress.org,downloads.wordpress.org" (or "*.wordpress.org") to WP_ACCESSIBLE_HOSTS in wp-config.php, or make sure updates are handled another way.', 'helix' ),
							'current'            => '' === $allowed ? __( 'blocked', 'helix' ) : $allowed,
							'suggested'          => '*.wordpress.org',
							'where'              => 'wp-config.php',
							'hosting_access'     => true,
							'developer_required' => false,
						),
						array( 'WP_ACCESSIBLE_HOSTS' => $allowed ),
						array(
							'type' => 'config',
							'slug' => 'wp-config.php',
						)
					)
				);
			return $r;
		}

		$res  = $ctx->http()->remote( 'https://api.wordpress.org/core/version-check/1.7/', array( 'timeout' => 8 ) );
		$code = (int) $res['code'];
		$json = json_decode( (string) $res['body'], true );
		$ok   = 200 === $code && is_array( $json ) && isset( $json['offers'] );
		$r->data(
			$base + array(
				'endpoint' => 'https://api.wordpress.org/core/version-check/1.7/',
				'code'     => $code,
				'time_ms'  => $res['time_ms'],
				'ttfb_ms'  => $res['ttfb_ms'],
				'error'    => (string) $res['error'],
				'valid'    => $ok,
			)
		);
		$r->limitation( __( 'Only WordPress.org is tested. Connectivity to other third-party APIs used by plugins is not tested.', 'helix' ) );

		if ( $ok ) {
			$slow = (float) $res['time_ms'] > 5000;
			$r->status( $slow ? 'warn' : 'pass' )
				/* translators: %s: time in ms */
				->message( sprintf( __( 'api.wordpress.org is reachable (%s ms).', 'helix' ), number_format_i18n( (float) $res['time_ms'] ) ) );
			if ( $slow ) {
				$r->finding(
					$this->make(
						'external',
						'slow',
						'low',
						'likely',
						__( 'Outgoing HTTP requests are slow', 'helix' ),
						/* translators: %s: time in ms */
						sprintf( __( 'A request to api.wordpress.org took %s ms. Slow DNS or outgoing connections delay update checks and every plugin feature that calls an external API during page loads.', 'helix' ), number_format_i18n( (float) $res['time_ms'] ) ),
						array(
							'what'               => __( 'Outgoing connections from the server are slow.', 'helix' ),
							'why'                => __( 'External API calls during a request block the page until they finish.', 'helix' ),
							'impact'             => __( 'Slow admin screens and possible timeouts in integrations.', 'helix' ),
							'how'                => __( 'Ask the host to check DNS resolvers and outgoing connectivity (IPv6 misconfiguration is a common cause).', 'helix' ),
							'current'            => number_format_i18n( (float) $res['time_ms'] ) . ' ms',
							'suggested'          => '< 2000 ms',
							'where'              => __( 'Server network / DNS configuration', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => false,
						),
						array( 'time_ms' => $res['time_ms'] ),
						array(
							'type' => 'server',
							'slug' => 'network',
						)
					)
				);
			}
			return $r;
		}

		$timeout = '' !== $res['error'] && ( false !== stripos( $res['error'], 'timed out' ) || false !== stripos( $res['error'], 'timeout' ) );
		$ssl     = '' !== $res['error'] && ( false !== stripos( $res['error'], 'ssl' ) || false !== stripos( $res['error'], 'certificate' ) );
		$key     = $timeout ? 'timeout' : ( $ssl ? 'ssl' : ( '' !== $res['error'] ? 'unreachable' : 'http_' . $code ) );
		$sev     = Environment::is_production() ? 'medium' : 'low';
		$title   = __( 'WordPress cannot reach api.wordpress.org', 'helix' );
		if ( $timeout ) {
			$desc = __( 'The request to api.wordpress.org timed out. Update checks and plugin/theme installs depend on this connection.', 'helix' );
			$how  = __( 'Ask the host whether outgoing HTTPS connections are allowed and whether DNS works on the server.', 'helix' );
		} elseif ( $ssl ) {
			$desc = __( 'The secure connection to api.wordpress.org failed. The server\'s CA certificates or OpenSSL may be outdated.', 'helix' );
			$how  = __( 'Ask the host to update the CA certificate bundle and OpenSSL/cURL.', 'helix' );
		} else {
			/* translators: %s: error or HTTP status */
			$desc = sprintf( __( 'The request to api.wordpress.org failed (%s).', 'helix' ), '' !== $res['error'] ? $res['error'] : 'HTTP ' . $code );
			$how  = __( 'Check firewall rules for outgoing HTTPS and any plugin filtering pre_http_request.', 'helix' );
		}
		$r->status( 'fail' )->message( $title )->finding(
			$this->make(
				'external',
				$key,
				$sev,
				'confirmed',
				$title,
				$desc,
				array(
					'what'               => __( 'Outgoing connection to WordPress.org failed.', 'helix' ),
					'why'                => __( 'WordPress checks for updates, translations and security releases through api.wordpress.org.', 'helix' ),
					'impact'             => __( 'Updates (including security fixes) are not shown or cannot be installed.', 'helix' ),
					'how'                => $how,
					'current'            => '' !== $res['error'] ? (string) $res['error'] : 'HTTP ' . $code,
					'suggested'          => 'HTTP 200',
					'where'              => __( 'Server network / firewall', 'helix' ),
					'hosting_access'     => true,
					'developer_required' => false,
				),
				array(
					'code'    => $code,
					'error'   => (string) $res['error'],
					'time_ms' => $res['time_ms'],
				),
				array(
					'type' => 'server',
					'slug' => 'network',
				)
			)
		);
		return $r;
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	private static function woo_active() {
		return class_exists( 'WooCommerce' ) || function_exists( 'WC' );
	}

	/**
	 * Check: WooCommerce REST API.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_woocommerce( ScanContext $ctx ) {
		global $wpdb;
		$r = $this->result( 'woocommerce' );
		if ( ! self::woo_active() ) {
			$r->status( 'na' )->message( __( 'WooCommerce is not active.', 'helix' ) );
			return $r;
		}
		$nss        = rest_get_server()->get_namespaces();
		$expected   = array( 'wc/v3', 'wc/store/v1' );
		$missing    = array_values( array_diff( $expected, $nss ) );
		$wc_ns      = array_values(
			array_filter(
				$nss,
				static function ( $ns ) {
					return 0 === strpos( $ns, 'wc/' ) || 0 === strpos( $ns, 'wc-' );
				}
			)
		);
		$keys_table = $wpdb->prefix . 'woocommerce_api_keys';
		$keys       = array();
		if ( $keys_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $keys_table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( "SELECT permissions, COUNT(*) AS n, SUM( last_access IS NULL ) AS never_used FROM `{$keys_table}` GROUP BY permissions", ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$keys[ (string) $row['permissions'] ] = array(
					'count'      => (int) $row['n'],
					'never_used' => (int) $row['never_used'],
				);
			}
		}
		$r->data(
			array(
				'wc_version' => defined( 'WC_VERSION' ) ? (string) WC_VERSION : '',
				'namespaces' => $wc_ns,
				'missing'    => $missing,
				'api_keys'   => $keys,
				'legacy_api' => 'yes' === get_option( 'woocommerce_api_enabled' ),
			)
		);
		if ( empty( $missing ) ) {
			$total_keys = 0;
			foreach ( $keys as $k ) {
				$total_keys += $k['count'];
			}
			$r->status( 'pass' )
				/* translators: 1: namespaces, 2: number of API keys */
				->message( sprintf( __( 'WooCommerce REST namespaces are registered (%1$s); %2$d REST API keys exist.', 'helix' ), implode( ', ', $expected ), $total_keys ) );
			return $r;
		}
		$title = __( 'WooCommerce REST API routes are missing', 'helix' );
		$r->status( 'fail' )->message( $title )->finding(
			$this->make(
				'woocommerce',
				'missing|' . implode( ',', $missing ),
				in_array( 'wc/store/v1', $missing, true ) ? 'high' : 'medium',
				'confirmed',
				$title,
				/* translators: %s: namespaces */
				sprintf( __( 'WooCommerce is active but the REST namespaces %s are not registered. The block-based cart and checkout use the Store API (wc/store/v1); integrations use wc/v3.', 'helix' ), implode( ', ', $missing ) ),
				array(
					'what'               => __( 'WooCommerce REST routes are not available.', 'helix' ),
					'why'                => __( 'Checkout blocks, mobile apps and integrations call these routes.', 'helix' ),
					'impact'             => __( 'Cart/checkout blocks and connected services fail.', 'helix' ),
					'how'                => __( 'Update WooCommerce and look for plugins that remove REST routes or disable the REST API.', 'helix' ),
					'current'            => implode( ', ', $missing ) . ' ' . __( 'missing', 'helix' ),
					'suggested'          => implode( ', ', $expected ),
					'where'              => 'WooCommerce',
					'hosting_access'     => false,
					'developer_required' => true,
				),
				array( 'missing' => $missing ),
				array(
					'type' => 'plugin',
					'slug' => 'woocommerce',
				)
			)
		);
		return $r;
	}

	/**
	 * Check: webhooks (WooCommerce is the discoverable source).
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_webhooks( ScanContext $ctx ) {
		global $wpdb;
		$r = $this->result( 'webhooks' );
		if ( ! self::woo_active() ) {
			$r->status( 'na' )
				->message( __( 'No webhook source detected.', 'helix' ) )
				->limitation( __( 'Webhooks are discoverable for WooCommerce only. Other plugins store outgoing webhooks in their own formats, which are not inspected.', 'helix' ) );
			return $r;
		}
		$table = $wpdb->prefix . 'wc_webhooks';
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$r->status( 'na' )->message( __( 'WooCommerce webhook table not found.', 'helix' ) );
			return $r;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows   = $wpdb->get_results( "SELECT webhook_id, status, name, delivery_url, topic, failure_count FROM `{$table}` ORDER BY webhook_id ASC LIMIT 200", ARRAY_A );
		$list   = array();
		$failed = array();
		foreach ( (array) $rows as $row ) {
			$host   = (string) wp_parse_url( (string) $row['delivery_url'], PHP_URL_HOST );
			$item   = array(
				'id'            => (int) $row['webhook_id'],
				'name'          => sanitize_text_field( (string) $row['name'] ),
				'status'        => (string) $row['status'],
				'topic'         => (string) $row['topic'],
				'delivery_host' => $host,
				'failure_count' => (int) $row['failure_count'],
			);
			$list[] = $item;
			if ( 'disabled' === $item['status'] && $item['failure_count'] > 0 ) {
				$failed[] = $item;
			} elseif ( 'active' === $item['status'] && $item['failure_count'] > 0 ) {
				$failed[] = $item;
			}
		}
		$r->data(
			array(
				'webhooks' => $list,
				'count'    => count( $list ),
			)
		);
		if ( empty( $list ) ) {
			$r->status( 'pass' )->message( __( 'No WooCommerce webhooks are configured.', 'helix' ) );
			return $r;
		}
		if ( empty( $failed ) ) {
			/* translators: %d: number of webhooks */
			$r->status( 'pass' )->message( sprintf( _n( '%d WooCommerce webhook, no delivery failures recorded.', '%d WooCommerce webhooks, no delivery failures recorded.', count( $list ), 'helix' ), count( $list ) ) );
			return $r;
		}
		foreach ( array_slice( $failed, 0, self::FINDING_LIMIT ) as $item ) {
			$disabled = 'disabled' === $item['status'];
			$r->finding(
				$this->make(
					'webhooks',
					'failing|' . $item['id'],
					$disabled ? 'medium' : 'low',
					'confirmed',
					/* translators: %s: webhook name */
					sprintf( __( 'WooCommerce webhook "%s" is failing', 'helix' ), $item['name'] ),
					$disabled
						/* translators: 1: host, 2: failures */
						? sprintf( __( 'The webhook to %1$s was disabled by WooCommerce after %2$d consecutive delivery failures. The receiving service no longer gets these events.', 'helix' ), $item['delivery_host'], $item['failure_count'] )
						/* translators: 1: host, 2: failures */
						: sprintf( __( 'Deliveries to %1$s have failed %2$d time(s) in a row. WooCommerce disables a webhook after 5 consecutive failures.', 'helix' ), $item['delivery_host'], $item['failure_count'] ),
					array(
						'what'               => __( 'A webhook cannot deliver its events.', 'helix' ),
						'why'                => __( 'Connected services (ERP, CRM, fulfilment) rely on webhook events.', 'helix' ),
						'impact'             => __( 'Orders or customers missing in the connected service.', 'helix' ),
						'how'                => __( 'Check the delivery URL and the receiving service, then re-enable the webhook under WooCommerce › Settings › Advanced › Webhooks.', 'helix' ),
						'current'            => $item['status'] . ', ' . $item['failure_count'] . ' failures',
						'suggested'          => 'active, 0 failures',
						'where'              => __( 'WooCommerce › Settings › Advanced › Webhooks', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
					),
					$item,
					array(
						'type' => 'plugin',
						'slug' => 'woocommerce',
					)
				)
			);
		}
		$r->status( 'warn' )
			/* translators: %d: number of webhooks */
			->message( sprintf( _n( '%d WooCommerce webhook has delivery failures.', '%d WooCommerce webhooks have delivery failures.', count( $failed ), 'helix' ), count( $failed ) ) );
		return $r;
	}
}
