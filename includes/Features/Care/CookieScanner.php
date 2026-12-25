<?php
/**
 * Cookie scanner: loopback fetches of the site's own pages as a first-time visitor.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

use Helix\Core\Jobs;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Reads Set-Cookie headers and the third-party scripts and iframes in the HTML. The loopback
 * request carries no cookies, so everything found is what a new visitor gets before any choice.
 * The browser-side scan (admin, same-origin iframe) adds cookies set by JavaScript.
 */
class CookieScanner {

	const JOB      = 'care_cookie_scan';
	const OPTION   = 'helix_care_scan';
	const PROGRESS = 'helix_care_scan_progress';

	/**
	 * Start a scan.
	 *
	 * @return int|\WP_Error Job id.
	 */
	public static function start() {
		delete_option( self::PROGRESS );
		return Jobs::start( self::JOB, array( 'urls' => self::urls() ) );
	}

	/**
	 * Pages to scan: home, privacy policy, shop pages and recent content (max 15).
	 *
	 * @return string[]
	 */
	public static function urls() {
		$urls   = array( home_url( '/' ) );
		$policy = (int) get_option( 'wp_page_for_privacy_policy' );
		if ( $policy && 'publish' === get_post_status( $policy ) ) {
			$urls[] = get_permalink( $policy );
		}
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'shop', 'cart', 'myaccount' ) as $wc ) {
				$id = (int) wc_get_page_id( $wc );
				if ( $id > 0 ) {
					$urls[] = get_permalink( $id );
				}
			}
		}
		$recent = get_posts(
			array(
				'post_type'      => array( 'page', 'post' ),
				'post_status'    => 'publish',
				'posts_per_page' => 10,
				'orderby'        => 'modified',
				'has_password'   => false,
				'fields'         => 'ids',
			)
		);
		foreach ( $recent as $id ) {
			$urls[] = get_permalink( $id );
		}
		$urls = array_values( array_unique( array_filter( $urls ) ) );
		return array_slice( (array) apply_filters( 'helix_care_scan_urls', $urls ), 0, 15 );
	}

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Index.
	 * @param array $args     Args.
	 * @param float $deadline Deadline.
	 * @return array
	 */
	public static function handle( $cursor, array $args, $deadline ) {
		$urls  = isset( $args['urls'] ) ? (array) $args['urls'] : array();
		$i     = (int) $cursor;
		$state = get_option( self::PROGRESS, array() );
		if ( ! is_array( $state ) || empty( $state['started_at'] ) ) {
			$state = array(
				'started_at' => gmdate( 'c' ),
				'cookies'    => array(),
				'scripts'    => array(),
				'pages'      => array(),
			);
		}
		$total = count( $urls );
		while ( $i < $total && microtime( true ) < $deadline - 3 ) {
			$url = $urls[ $i ];
			$res = Http::loopback( $url, array( 'timeout' => 12 ) );
			self::merge_page( $state, $url, $res );
			++$i;
		}
		$done = $i >= $total;
		if ( $done ) {
			$final = array(
				'finished_at' => gmdate( 'c' ),
				'started_at'  => $state['started_at'],
				'pages'       => $state['pages'],
				'server'      => array_values( $state['cookies'] ),
				'scripts'     => array_values( $state['scripts'] ),
				'browser'     => self::previous_browser(),
				'banner_on'   => (bool) ( Feature::instance() && Feature::instance()->setting( 'banner_enabled', false ) ),
			);
			update_option( self::OPTION, $final, false );
			delete_option( self::PROGRESS );
		} else {
			update_option( self::PROGRESS, $state, false );
		}
		return array(
			'cursor'   => $i,
			'done'     => $done,
			'progress' => $i,
			'total'    => $total,
			/* translators: 1: pages done, 2: total pages */
			'message'  => $done ? __( 'Cookie scan finished.', 'helix' ) : sprintf( __( 'Checked %1$d of %2$d pages', 'helix' ), $i, $total ),
			'result'   => $done ? array( 'pages' => $total ) : null,
		);
	}

	/**
	 * Keep the last browser-side scan when the server scan re-runs.
	 *
	 * @return array
	 */
	private static function previous_browser() {
		$prev = get_option( self::OPTION, array() );
		return is_array( $prev ) && isset( $prev['browser'] ) && is_array( $prev['browser'] ) ? $prev['browser'] : array();
	}

	/**
	 * Merge one page result into the running state.
	 *
	 * @param array  $state State (by reference).
	 * @param string $url   URL.
	 * @param array  $res   Http result.
	 * @return void
	 */
	public static function merge_page( array &$state, $url, array $res ) {
		$path              = wp_parse_url( $url, PHP_URL_PATH );
		$path              = $path ? $path : '/';
		$state['pages'][]  = array(
			'url'  => $url,
			'code' => isset( $res['code'] ) ? (int) $res['code'] : 0,
			'ok'   => ! empty( $res['ok'] ),
		);
		$headers = isset( $res['headers'] ) && is_array( $res['headers'] ) ? $res['headers'] : array();
		$raw     = isset( $headers['set-cookie'] ) ? (string) $headers['set-cookie'] : '';
		foreach ( self::parse_set_cookie( $raw ) as $c ) {
			$key = $c['name'];
			if ( ! isset( $state['cookies'][ $key ] ) ) {
				$state['cookies'][ $key ] = self::describe( $c['name'], 'server', $c );
			}
			if ( count( $state['cookies'][ $key ]['pages'] ) < 5 ) {
				$state['cookies'][ $key ]['pages'][] = $path;
			}
		}
		$body = isset( $res['body'] ) ? (string) $res['body'] : '';
		foreach ( self::find_trackers( $body ) as $t ) {
			$key = $t['provider'] . '|' . $t['kind'];
			if ( ! isset( $state['scripts'][ $key ] ) ) {
				$t['pages']               = array();
				$state['scripts'][ $key ] = $t;
			}
			// Held back only if held back on every page: one unblocked copy means it runs.
			if ( empty( $t['blocked'] ) ) {
				$state['scripts'][ $key ]['blocked'] = false;
			}
			if ( count( $state['scripts'][ $key ]['pages'] ) < 5 && ! in_array( $path, $state['scripts'][ $key ]['pages'], true ) ) {
				$state['scripts'][ $key ]['pages'][] = $path;
			}
		}
	}

	/**
	 * Describe a cookie with the database match.
	 *
	 * @param string $name   Name.
	 * @param string $source server|browser.
	 * @param array  $extra  Parsed attributes.
	 * @return array
	 */
	public static function describe( $name, $source, array $extra = array() ) {
		$m = CookieDb::match_cookie( $name );
		return array(
			'name'     => (string) $name,
			'source'   => $source,
			'known'    => (bool) $m,
			'provider' => $m ? $m['provider'] : '',
			'category' => $m ? $m['category'] : 'unknown',
			'purpose'  => $m ? $m['purpose'] : '',
			'duration' => $m ? $m['duration'] : ( isset( $extra['expires'] ) ? $extra['expires'] : '' ),
			'secure'   => ! empty( $extra['secure'] ),
			'httponly' => ! empty( $extra['httponly'] ),
			'samesite' => isset( $extra['samesite'] ) ? $extra['samesite'] : '',
			'pages'    => array(),
		);
	}

	/**
	 * Parse a Set-Cookie header (several cookies may be joined with ", ").
	 * Commas inside Expires dates are not split because the next part has no "name=" before ";".
	 *
	 * @param string $raw Header value.
	 * @return array[] { name, expires, secure, httponly, samesite }
	 */
	public static function parse_set_cookie( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return array();
		}
		$parts = preg_split( '/,\s*(?=[^;,=\s]+=[^;]*)/', $raw );
		$out   = array();
		foreach ( (array) $parts as $part ) {
			$attrs = array_map( 'trim', explode( ';', $part ) );
			$first = array_shift( $attrs );
			$eq    = strpos( (string) $first, '=' );
			if ( false === $eq || 0 === $eq ) {
				continue;
			}
			$name = substr( $first, 0, $eq );
			if ( ! preg_match( '/^[A-Za-z0-9!#$%&\'*+\-.^_`|~]+$/', $name ) ) {
				continue;
			}
			$c = array(
				'name'     => $name,
				'expires'  => '',
				'secure'   => false,
				'httponly' => false,
				'samesite' => '',
			);
			foreach ( $attrs as $a ) {
				$kv = explode( '=', $a, 2 );
				$k  = strtolower( trim( $kv[0] ) );
				$v  = isset( $kv[1] ) ? trim( $kv[1] ) : '';
				if ( 'secure' === $k ) {
					$c['secure'] = true;
				} elseif ( 'httponly' === $k ) {
					$c['httponly'] = true;
				} elseif ( 'samesite' === $k ) {
					$c['samesite'] = $v;
				} elseif ( 'max-age' === $k ) {
					$c['expires'] = self::human_age( (int) $v );
				} elseif ( 'expires' === $k && '' === $c['expires'] ) {
					$ts           = strtotime( $v );
					$c['expires'] = $ts ? self::human_age( $ts - time() ) : '';
				}
			}
			if ( '' === $c['expires'] ) {
				$c['expires'] = 'Session';
			}
			$out[] = $c;
		}
		return $out;
	}

	/**
	 * Seconds to a rough duration.
	 *
	 * @param int $sec Seconds.
	 * @return string
	 */
	public static function human_age( $sec ) {
		$sec = (int) $sec;
		if ( $sec <= 0 ) {
			return 'Expired';
		}
		if ( $sec < 3600 ) {
			return max( 1, (int) round( $sec / 60 ) ) . ' minutes';
		}
		if ( $sec < 86400 * 2 ) {
			return (int) round( $sec / 3600 ) . ' hours';
		}
		if ( $sec < 86400 * 60 ) {
			return (int) round( $sec / 86400 ) . ' days';
		}
		if ( $sec < 86400 * 730 ) {
			return (int) round( $sec / ( 86400 * 30 ) ) . ' months';
		}
		return (int) round( $sec / ( 86400 * 365 ) ) . ' years';
	}

	/**
	 * Find known tracker scripts and embeds in HTML.
	 *
	 * @param string $html HTML.
	 * @return array[] { provider, category, kind, needle, blocked }
	 */
	public static function find_trackers( $html ) {
		$out = array();
		if ( '' === $html ) {
			return $out;
		}
		if ( preg_match_all( '#<script\b([^>]*)>(.*?)</script>#is', $html, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $tag ) {
				$attrs   = $tag[1];
				$blocked = (bool) preg_match( '#data-helix-category=#i', $attrs ) && (bool) preg_match( '#type=["\']text/plain#i', $attrs );
				if ( preg_match( '#type=["\'](application/(ld\+)?json|text/template|text/x-template)#i', $attrs ) ) {
					continue;
				}
				$src = preg_match( '#\ssrc=["\']([^"\']+)#i', $attrs, $sm ) ? $sm[1] : '';
				$hit = $src ? CookieDb::match_script( $src, false ) : CookieDb::match_script( $tag[2], true );
				if ( $hit ) {
					$hit['blocked'] = $blocked;
					$out[]          = $hit;
				}
			}
		}
		if ( preg_match_all( '#<iframe\b([^>]*)>#is', $html, $m ) ) {
			foreach ( $m[1] as $attrs ) {
				$src = preg_match( '#\s(?:data-helix-)?src=["\']([^"\']+)#i', $attrs, $sm ) ? $sm[1] : '';
				$hit = $src ? CookieDb::match_script( $src, false ) : null;
				if ( $hit ) {
					$hit['blocked'] = (bool) preg_match( '#data-helix-src=#i', $attrs ) && ! preg_match( '#\ssrc=["\']http#i', $attrs );
					$out[]          = $hit;
				}
			}
		}
		return $out;
	}

	/**
	 * Store the browser-side scan sent by the admin app.
	 *
	 * @param array $cookies Cookie names.
	 * @param array $scripts Script/iframe srcs.
	 * @param array $pages   Pages scanned.
	 * @return array Stored scan.
	 */
	public static function save_browser( array $cookies, array $scripts, array $pages ) {
		$scan = self::last();
		if ( ! $scan ) {
			$scan = array(
				'finished_at' => null,
				'server'      => array(),
				'scripts'     => array(),
				'pages'       => array(),
			);
		}
		$items = array();
		foreach ( array_slice( $cookies, 0, 200 ) as $name ) {
			$name = preg_replace( '/[^A-Za-z0-9!#$%&\'*+\-.^_`|~:]/', '', (string) $name );
			if ( '' === $name || isset( $items[ $name ] ) ) {
				continue;
			}
			// Skip the admin's own sign-in cookies: visitors never have them.
			if ( 0 === strpos( $name, 'wordpress_logged_in' ) || 0 === strpos( $name, 'wp-settings' ) ) {
				continue;
			}
			$items[ $name ] = self::describe( $name, 'browser' );
		}
		$found = array();
		foreach ( array_slice( $scripts, 0, 300 ) as $src ) {
			$hit = CookieDb::match_script( esc_url_raw( (string) $src ), false );
			if ( $hit ) {
				$key           = $hit['provider'] . '|' . $hit['kind'];
				$hit['pages']  = array();
				$found[ $key ] = $hit;
			}
		}
		$scan['browser'] = array(
			'at'      => gmdate( 'c' ),
			'cookies' => array_values( $items ),
			'scripts' => array_values( $found ),
			'pages'   => array_slice( array_map( 'esc_url_raw', $pages ), 0, 20 ),
		);
		update_option( self::OPTION, $scan, false );
		return $scan;
	}

	/**
	 * Last finished scan.
	 *
	 * @return array|null
	 */
	public static function last() {
		$scan = get_option( self::OPTION, null );
		return is_array( $scan ) ? $scan : null;
	}

	/**
	 * Merged cookie list for the table (server + browser, de-duplicated).
	 *
	 * @return array
	 */
	public static function cookie_list() {
		$scan = self::last();
		if ( ! $scan ) {
			return array();
		}
		$all = array();
		foreach ( (array) $scan['server'] as $c ) {
			$all[ $c['name'] ] = $c;
		}
		if ( ! empty( $scan['browser']['cookies'] ) ) {
			foreach ( $scan['browser']['cookies'] as $c ) {
				if ( isset( $all[ $c['name'] ] ) ) {
					$all[ $c['name'] ]['source'] = 'both';
				} else {
					$all[ $c['name'] ] = $c;
				}
			}
		}
		// Re-apply database and overrides so edits show without a rescan.
		foreach ( $all as $name => $c ) {
			$m = CookieDb::match_cookie( $name );
			if ( $m ) {
				$all[ $name ]['known']    = true;
				$all[ $name ]['provider'] = $m['provider'];
				$all[ $name ]['category'] = $m['category'];
				$all[ $name ]['purpose']  = $m['purpose'];
				if ( $m['duration'] ) {
					$all[ $name ]['duration'] = $m['duration'];
				}
			}
		}
		uasort(
			$all,
			function ( $a, $b ) {
				$order = array(
					'necessary'   => 0,
					'preferences' => 1,
					'statistics'  => 2,
					'marketing'   => 3,
					'unknown'     => 4,
				);
				$x     = isset( $order[ $a['category'] ] ) ? $order[ $a['category'] ] : 9;
				$y     = isset( $order[ $b['category'] ] ) ? $order[ $b['category'] ] : 9;
				return $x === $y ? strcmp( $a['name'], $b['name'] ) : $x - $y;
			}
		);
		return array_values( $all );
	}

	/**
	 * Tracking cookies a first-time visitor gets before making a choice (server side only:
	 * the loopback carries no consent cookie).
	 *
	 * @return array
	 */
	public static function pre_consent_tracking() {
		$scan = self::last();
		if ( ! $scan || empty( $scan['server'] ) ) {
			return array();
		}
		$out = array();
		foreach ( $scan['server'] as $c ) {
			$m = CookieDb::match_cookie( $c['name'] );
			if ( $m && in_array( $m['category'], array( 'statistics', 'marketing' ), true ) ) {
				$out[] = $c['name'] . ' (' . $m['provider'] . ')';
			}
		}
		return $out;
	}

	/**
	 * Tracker scripts that load without being held back.
	 *
	 * @return array
	 */
	public static function unblocked_trackers() {
		$scan = self::last();
		if ( ! $scan || empty( $scan['scripts'] ) ) {
			return array();
		}
		$out = array();
		foreach ( $scan['scripts'] as $s ) {
			if ( empty( $s['blocked'] ) && in_array( $s['category'], array( 'statistics', 'marketing' ), true ) ) {
				$out[] = $s['provider'];
			}
		}
		return array_values( array_unique( $out ) );
	}
}
