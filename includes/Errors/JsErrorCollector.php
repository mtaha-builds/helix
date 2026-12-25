<?php
/**
 * Optional browser JavaScript error capture for administrators (setting capture_js_errors).
 *
 * @package Helix
 */

namespace Helix\Errors;

use Helix\Core\Schema;
use Helix\Core\Settings;
use Helix\Helpers\Environment;
use Helix\Issues\Fingerprint;
use Helix\Rest\RestController;
use Helix\Security\Capabilities;
use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Prints a tiny inline listener on wp-admin pages for users with the Helix capability and
 * stores reported errors in hlx_events (type js_error), de-duplicated and rate-limited.
 */
final class JsErrorCollector {

	/**
	 * Event type.
	 *
	 * @var string
	 */
	const TYPE = 'js_error';

	/**
	 * Script handle.
	 *
	 * @var string
	 */
	const HANDLE = 'helix-js-errors';

	/**
	 * Max reports per user per window.
	 *
	 * @var int
	 */
	const USER_MAX = 30;

	/**
	 * Max reports per site per window.
	 *
	 * @var int
	 */
	const SITE_MAX = 200;

	/**
	 * Rate window (seconds).
	 *
	 * @var int
	 */
	const WINDOW = 600;

	/**
	 * Booted flag.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Boot (from ErrorCatcher::boot()).
	 *
	 * @return void
	 */
	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		if ( ! Settings::get( 'capture_js_errors' ) ) {
			return;
		}
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ), 1 );
	}

	/**
	 * Enqueue the inline listener in the admin <head>.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( ! Settings::get( 'capture_js_errors' ) || ! Capabilities::can() ) {
			return;
		}
		wp_register_script( self::HANDLE, false, array(), HELIX_VERSION, false ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.NotInFooter
		wp_enqueue_script( self::HANDLE );
		wp_add_inline_script( self::HANDLE, self::script() );
	}

	/**
	 * The inline listener. Max 10 distinct errors per page, de-duplicated client side.
	 *
	 * @return string
	 */
	public static function script() {
		$config = array(
			'url'   => esc_url_raw( rest_url( RestController::NS . '/errors/js' ) ),
			'nonce' => wp_create_nonce( 'wp_rest' ),
		);
		return '(function(){if(window.__hlxJsCapture||!window.addEventListener){return;}window.__hlxJsCapture=true;'
			. 'var c=' . wp_json_encode( $config ) . ',seen={},sent=0,MAX=10;'
			. 'function t(s,n){return String(s==null?"":s).slice(0,n);}'
			. 'function send(p){var k=p.message+"|"+p.source+"|"+p.line;if(sent>=MAX||seen[k]){return;}seen[k]=1;sent++;'
			. 'try{if(window.fetch){window.fetch(c.url,{method:"POST",credentials:"same-origin",keepalive:true,headers:{"Content-Type":"application/json","X-WP-Nonce":c.nonce},body:JSON.stringify(p)}).catch(function(){});}}catch(x){}}'
			. 'function u(){return t(window.location.pathname+window.location.search,500);}'
			. 'window.addEventListener("error",function(e){if(!e||!e.message){return;}send({message:t(e.message,1000),source:t(e.filename,500),line:e.lineno||0,column:e.colno||0,stack:t(e.error&&e.error.stack,4000),url:u(),kind:"error"});});'
			. 'window.addEventListener("unhandledrejection",function(e){var r=e&&e.reason;send({message:t(r&&r.message?r.message:r,1000),source:"",line:0,column:0,stack:t(r&&r.stack,4000),url:u(),kind:"unhandledrejection"});});'
			. '})();';
	}

	/**
	 * Whether a report should be ignored (browser extensions, known benign browser noise).
	 *
	 * @param string $message Message.
	 * @param string $source  Script URL.
	 * @return bool
	 */
	public static function is_noise( $message, $source ) {
		if ( preg_match( '#^(?:chrome|moz|safari|safari-web|ms-browser)-extension://#i', (string) $source ) ) {
			return true;
		}
		if ( preg_match( '/^ResizeObserver loop (?:limit exceeded|completed with undelivered notifications)/i', (string) $message ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Script URL → site-relative path (same origin) or "host/path" (external). Query removed.
	 *
	 * @param string $url URL.
	 * @return array { path, external }
	 */
	public static function script_path( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return array(
				'path'     => '',
				'external' => false,
			);
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return array(
				'path'     => substr( preg_replace( '/[?#].*$/', '', $url ), 0, 300 ),
				'external' => false,
			);
		}
		$home      = wp_parse_url( home_url( '/' ) );
		$site      = wp_parse_url( site_url( '/' ) );
		$home_host = isset( $home['host'] ) ? strtolower( $home['host'] ) : '';
		$path      = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		if ( strtolower( $parts['host'] ) === $home_host ) {
			foreach ( array( $site, $home ) as $base ) {
				$base_path = isset( $base['path'] ) ? rtrim( (string) $base['path'], '/' ) . '/' : '/';
				if ( '/' !== $base_path && 0 === strpos( $path, $base_path ) ) {
					$path = substr( $path, strlen( $base_path ) );
					break;
				}
			}
			return array(
				'path'     => substr( ltrim( $path, '/' ), 0, 300 ),
				'external' => false,
			);
		}
		return array(
			'path'     => substr( strtolower( $parts['host'] ) . $path, 0, 300 ),
			'external' => true,
		);
	}

	/**
	 * Page path, keeping only the admin "page" / "post_type" / "taxonomy" query arguments.
	 *
	 * @param string $url Path + query.
	 * @return string
	 */
	public static function page_path( $url ) {
		$url   = (string) $url;
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$keep  = array();
		if ( '' !== $query ) {
			parse_str( $query, $args );
			foreach ( array( 'page', 'post_type', 'taxonomy' ) as $key ) {
				if ( isset( $args[ $key ] ) && is_string( $args[ $key ] ) ) {
					$keep[ $key ] = sanitize_key( $args[ $key ] );
				}
			}
		}
		$out = $path . ( $keep ? '?' . http_build_query( $keep ) : '' );
		return substr( sanitize_text_field( $out ), 0, 300 );
	}

	/**
	 * Rate limit (per user and per site). Increments when allowed.
	 *
	 * @param int $user_id User.
	 * @return bool Allowed.
	 */
	public static function rate_ok( $user_id ) {
		$now = time();
		foreach ( array(
			'helix_jsrate_u' . (int) $user_id => self::USER_MAX,
			'helix_jsrate_site'               => self::SITE_MAX,
		) as $key => $max ) {
			$bucket = get_transient( $key );
			if ( ! is_array( $bucket ) || empty( $bucket['start'] ) || ( $now - (int) $bucket['start'] ) > self::WINDOW ) {
				continue;
			}
			if ( (int) $bucket['count'] >= $max ) {
				return false;
			}
		}
		foreach ( array( 'helix_jsrate_u' . (int) $user_id, 'helix_jsrate_site' ) as $key ) {
			$bucket = get_transient( $key );
			if ( ! is_array( $bucket ) || empty( $bucket['start'] ) || ( $now - (int) $bucket['start'] ) > self::WINDOW ) {
				$bucket = array(
					'start' => $now,
					'count' => 0,
				);
			}
			++$bucket['count'];
			set_transient( $key, $bucket, self::WINDOW );
		}
		return true;
	}

	/**
	 * Store one report.
	 *
	 * @param array $payload Sanitised payload: message, source, line, column, stack, url, kind.
	 * @param int   $user_id Reporting user.
	 * @return array { stored: bool, reason: string, id?: int }
	 */
	public static function record( array $payload, $user_id ) {
		global $wpdb;
		$message = trim( (string) ( isset( $payload['message'] ) ? $payload['message'] : '' ) );
		$source  = (string) ( isset( $payload['source'] ) ? $payload['source'] : '' );
		$kind    = isset( $payload['kind'] ) && 'unhandledrejection' === $payload['kind'] ? 'unhandledrejection' : 'error';
		if ( '' === $message ) {
			return array(
				'stored' => false,
				'reason' => 'empty',
			);
		}
		if ( self::is_noise( $message, $source ) ) {
			return array(
				'stored' => false,
				'reason' => 'ignored',
			);
		}
		if ( ! self::rate_ok( $user_id ) ) {
			return array(
				'stored' => false,
				'reason' => 'rate_limited',
			);
		}

		$script    = self::script_path( $source );
		$component = array(
			'type' => 'other',
			'slug' => '',
		);
		if ( '' !== $script['path'] && ! $script['external'] ) {
			$component = Environment::component_for_path( $script['path'] );
		}
		$message_r = LogParser::cut( Redactor::redact_string( wp_strip_all_tags( $message ) ), 1000 );
		$severity  = ( 'unhandledrejection' === $kind || 'script error.' === strtolower( $message ) ) ? 'low' : 'medium';
		$norm      = LogReader::safe_norm( LogParser::normalize_message( $message, 'js' ) );
		$fp        = Fingerprint::from_parts( array( 'errors', 'js', $norm, $script['path'] ) );
		$now       = gmdate( 'Y-m-d H:i:s' );
		$stack     = isset( $payload['stack'] ) ? (string) $payload['stack'] : '';
		$origin    = untrailingslashit( home_url() );
		if ( '' !== $stack ) {
			$stack = str_replace( $origin . '/', '', $stack );
		}
		$context = array(
			'kind'      => $kind,
			'source'    => $script['path'],
			'external'  => $script['external'],
			'line'      => isset( $payload['line'] ) ? absint( $payload['line'] ) : 0,
			'column'    => isset( $payload['column'] ) ? absint( $payload['column'] ) : 0,
			'page'      => self::page_path( isset( $payload['url'] ) ? (string) $payload['url'] : '' ),
			'stack'     => LogParser::cut( Redactor::redact_string( $stack ), 4000 ),
			'component' => $component,
			'key'       => array( $norm, $script['path'] ),
			'user_id'   => (int) $user_id,
		);
		$table   = Schema::table( 'events' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (type, severity, fingerprint, message, context, count, first_at, last_at) VALUES (%s, %s, %s, %s, %s, 1, %s, %s) ON DUPLICATE KEY UPDATE count = count + 1, last_at = VALUES(last_at), message = VALUES(message), context = VALUES(context)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::TYPE,
				$severity,
				$fp,
				$message_r,
				(string) wp_json_encode( Redactor::redact( $context ) ),
				$now,
				$now
			)
		);
		if ( false === $ok ) {
			return array(
				'stored' => false,
				'reason' => 'db_error',
			);
		}
		return array(
			'stored'      => true,
			'reason'      => '',
			'fingerprint' => $fp,
		);
	}
}
