<?php
/**
 * Admin-side runner: starts a profiling loopback, runs lab tests, enriches and stores results.
 *
 * @package Helix
 */

namespace Helix\Features\PerformanceLab;

use Helix\Core\Events;
use Helix\Diagnostics\Modules\Performance\PageAnalyzer;
use Helix\Diagnostics\Modules\Plugins\AssetScanner;
use Helix\Helpers\Environment;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Runner.
 */
final class Runner {

	/**
	 * Targets a profile can run against.
	 */
	const TARGETS = array( 'home', 'post', 'admin', 'url' );

	/**
	 * Resolve a same-site URL from a target. Returns WP_Error when not allowed.
	 *
	 * @param string $target Target.
	 * @param string $url    URL or path (for target=url).
	 * @return string|\WP_Error
	 */
	public static function resolve( $target, $url = '' ) {
		switch ( $target ) {
			case 'home':
				return home_url( '/' );
			case 'admin':
				return admin_url( 'index.php' );
			case 'post':
				$ids = get_posts(
					array(
						'post_type'        => 'post',
						'post_status'      => 'publish',
						'numberposts'      => 1,
						'fields'           => 'ids',
						'suppress_filters' => true,
						'no_found_rows'    => true,
					)
				);
				if ( empty( $ids ) ) {
					$ids = get_posts(
						array(
							'post_type'        => 'page',
							'post_status'      => 'publish',
							'numberposts'      => 1,
							'fields'           => 'ids',
							'suppress_filters' => true,
							'no_found_rows'    => true,
						)
					);
				}
				if ( empty( $ids ) ) {
					return new \WP_Error( 'no_post', __( 'There is no published post or page to profile.', 'helix' ), array( 'status' => 400 ) );
				}
				return (string) get_permalink( (int) $ids[0] );
			default:
				return self::same_site_url( $url );
		}
	}

	/**
	 * Validate a URL or path as same-site http(s). Only this site's host is accepted, so a lab
	 * test can never be pointed at another server (SSRF-safe).
	 *
	 * @param string $url URL or path.
	 * @return string|\WP_Error
	 */
	public static function same_site_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return new \WP_Error( 'invalid_url', __( 'Enter a page address on this site.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( '/' === $url[0] && ( ! isset( $url[1] ) || '/' !== $url[1] ) ) {
			$url = home_url( $url );
		}
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return new \WP_Error( 'invalid_url', __( 'Use a full http(s) address or a path that starts with /.', 'helix' ), array( 'status' => 400 ) );
		}
		$port      = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
		$home_port = isset( $home['port'] ) ? (int) $home['port'] : 0;
		if ( empty( $home['host'] ) || strtolower( $parts['host'] ) !== strtolower( $home['host'] ) || $port !== $home_port ) {
			return new \WP_Error( 'not_same_site', __( 'Only pages on this site can be tested.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return new \WP_Error( 'invalid_url', __( 'Addresses with credentials are not allowed.', 'helix' ), array( 'status' => 400 ) );
		}
		$clean = esc_url_raw( $url, array( 'http', 'https' ) );
		$clean = remove_query_arg( array( Profiler::PARAM, 'hlx_nc' ), $clean );
		return '' === $clean ? new \WP_Error( 'invalid_url', __( 'That address is not valid.', 'helix' ), array( 'status' => 400 ) ) : $clean;
	}

	/**
	 * Same-site request with edge-cache bypass and optional admin cookies (current session only;
	 * no new session is created).
	 *
	 * @param string $url     URL.
	 * @param array  $cookies Cookies.
	 * @param int    $timeout Timeout.
	 * @return array ok, code, headers, body, time_ms, ttfb_ms, error.
	 */
	private static function fetch( $url, array $cookies = array(), $timeout = 30 ) {
		$url  = add_query_arg( 'hlx_nc', wp_generate_password( 8, false, false ), $url );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$args = array(
			'timeout'             => $timeout,
			'redirection'         => 0,
			'headers'             => array(
				'Cache-Control' => 'no-cache',
				'X-Helix-Scan'  => '1',
			),
			'limit_response_size' => 3 * MB_IN_BYTES,
			'user-agent'          => 'Helix/' . HELIX_VERSION . '; ' . home_url( '/' ),
			'cookies'             => $cookies,
			/** This filter is documented in wp-includes/class-wp-http-streams.php */
			'sslverify'           => ( Environment::is_local_host( $host ) || Environment::is_local() ) ? false : apply_filters( 'https_local_ssl_verify', true ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		);
		$ttfb     = null;
		$listener = static function ( $headers_ref, $info ) use ( &$ttfb ) {
			unset( $headers_ref );
			if ( is_array( $info ) && isset( $info['starttransfer_time'] ) && $info['starttransfer_time'] > 0 ) {
				$ttfb = round( (float) $info['starttransfer_time'] * 1000, 1 );
			}
		};
		add_action( 'requests-curl.after_request', $listener, 10, 2 );
		$start    = microtime( true );
		$response = wp_remote_get( $url, $args );
		$elapsed  = round( ( microtime( true ) - $start ) * 1000, 1 );
		remove_action( 'requests-curl.after_request', $listener, 10 );
		if ( is_wp_error( $response ) ) {
			$out            = Http::empty_result( $response->get_error_message() );
			$out['time_ms'] = $elapsed;
			return $out;
		}
		$headers = array();
		$raw     = wp_remote_retrieve_headers( $response );
		if ( is_object( $raw ) && method_exists( $raw, 'getAll' ) ) {
			$raw = $raw->getAll();
		}
		foreach ( (array) $raw as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		return array(
			'ok'      => $code >= 200 && $code < 400,
			'code'    => $code,
			'headers' => $headers,
			'body'    => (string) wp_remote_retrieve_body( $response ),
			'time_ms' => $elapsed,
			'ttfb_ms' => $ttfb,
			'error'   => '',
		);
	}

	/**
	 * Cookies for an authenticated admin loopback, reusing the current session token.
	 *
	 * @return array|\WP_Error
	 */
	private static function admin_cookies() {
		$user  = get_current_user_id();
		$token = function_exists( 'wp_get_session_token' ) ? wp_get_session_token() : '';
		if ( ! $user || '' === $token ) {
			return new \WP_Error( 'no_session', __( 'Profiling an admin page needs a signed-in browser session. Start it from the Helix screen.', 'helix' ), array( 'status' => 400 ) );
		}
		$expire = time() + 5 * MINUTE_IN_SECONDS;
		$secure = is_ssl();
		$scheme = $secure ? 'secure_auth' : 'auth';
		$name   = $secure ? SECURE_AUTH_COOKIE : AUTH_COOKIE;
		return array(
			$name             => wp_generate_auth_cookie( $user, $expire, $scheme, $token ),
			LOGGED_IN_COOKIE => wp_generate_auth_cookie( $user, $expire, 'logged_in', $token ),
		);
	}

	/**
	 * Run a profile.
	 *
	 * @param string $target Target.
	 * @param string $url    URL for target=url.
	 * @return array|\WP_Error Stored run.
	 */
	public static function profile( $target, $url = '' ) {
		$target = in_array( $target, self::TARGETS, true ) ? $target : 'home';
		$page   = self::resolve( $target, $url );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$cookies = array();
		if ( 'admin' === $target || 0 === strpos( $page, admin_url() ) ) {
			$cookies = self::admin_cookies();
			if ( is_wp_error( $cookies ) ) {
				return $cookies;
			}
		}
		$token = Profiler::issue_token( $target );
		$res   = self::fetch( add_query_arg( Profiler::PARAM, $token, $page ), $cookies, 45 );
		$data  = get_transient( Profiler::key( $token, 'res' ) );
		delete_transient( Profiler::key( $token, 'res' ) );
		delete_transient( Profiler::key( $token, 'tok' ) );

		$run = array(
			'target'   => $target,
			'url'      => $page,
			'http'     => array(
				'code'    => (int) $res['code'],
				'time_ms' => (float) $res['time_ms'],
				'ttfb_ms' => $res['ttfb_ms'],
				'bytes'   => strlen( (string) $res['body'] ),
				'error'   => (string) $res['error'],
			),
			'caveats'  => array(),
		);

		if ( ! is_array( $data ) ) {
			$code = (int) $res['code'];
			if ( 401 === $code || 403 === $code ) {
				$reason = sprintf( /* translators: %d: HTTP status */ __( 'The host answered HTTP %d to the loopback request, so Helix could not profile this page. This is host protection, not a fault on the site.', 'helix' ), $code );
			} elseif ( '' !== $res['error'] ) {
				$reason = sprintf( /* translators: %s: error */ __( 'The loopback request failed: %s', 'helix' ), $res['error'] );
			} elseif ( $code >= 300 && $code < 400 ) {
				$reason = __( 'The page redirected before the profiler could finish. Profile the final address instead.', 'helix' );
			} else {
				$reason = __( 'The page answered, but the profiler did not run. A full-page cache or a security layer may have answered first.', 'helix' );
			}
			$run['reason'] = $reason;
			$id            = Repository::save_run( 'profile', $target, $page, 'failed', 0, $run );
			return Repository::get_run( $id );
		}

		$components = self::enrich( $data['components'], self::assets( (string) $res['body'], $page ) );
		$run        = array_merge(
			$run,
			array(
				'total_ms'        => (float) $data['total_ms'],
				'bootstrap_ms'    => (float) $data['bootstrap_ms'],
				'callback_ms'     => (float) $data['callback_ms'],
				'unattributed_ms' => (float) $data['unattributed_ms'],
				'peak_mem_mb'     => (float) $data['peak_mem_mb'],
				'queries'         => (int) $data['queries'],
				'query_ms'        => (float) $data['query_ms'],
				'timed_queries'   => ! empty( $data['timed_queries'] ),
				'files'           => (int) $data['files'],
				'status'          => (int) $data['status'],
				'object_cache'    => ! empty( $data['object_cache'] ),
				'components'      => $components,
				'slow_queries'    => self::label_slow( $data['slow_queries'], $components ),
			)
		);
		if ( empty( $data['timed_queries'] ) ) {
			$run['caveats'][] = 'no_query_times';
		}
		$id = Repository::save_run( 'profile', $target, $page, 'done', (float) $data['total_ms'], $run );
		Events::emit(
			'performance-lab.profiled',
			'info',
			__( 'Plugin cost profile completed', 'helix' ),
			array(
				'target'   => $target,
				'total_ms' => (float) $data['total_ms'],
			)
		);
		return Repository::get_run( $id );
	}

	/**
	 * Front-end assets of a page, grouped by component.
	 *
	 * @param string $html HTML.
	 * @param string $url  URL.
	 * @return array comp => [ scripts, styles, asset_kb, blocking ]
	 */
	public static function assets( $html, $url ) {
		$out = array();
		if ( '' === $html || false === stripos( $html, '<html' ) ) {
			return $out;
		}
		$a = PageAnalyzer::analyze( $html, $url );
		foreach ( array( 'scripts', 'styles' ) as $kind ) {
			foreach ( (array) $a[ $kind ] as $item ) {
				if ( empty( $item['url'] ) ) {
					continue;
				}
				$src = AssetScanner::source_of( (string) $item['url'] );
				$key = ( 'external' === $src['type'] ) ? 'external:' . $src['slug'] : $src['type'] . ':' . $src['slug'];
				if ( 'plugin' === $src['type'] && in_array( $src['slug'], array( 'stethoscope', 'helix' ), true ) ) {
					$key = 'plugin:helix';
				}
				if ( ! isset( $out[ $key ] ) ) {
					$out[ $key ] = array(
						'scripts'  => 0,
						'styles'   => 0,
						'asset_kb' => 0.0,
						'blocking' => 0,
						'list'     => array(),
					);
				}
				++$out[ $key ][ $kind ];
				$size = ( ! empty( $src['path'] ) && is_file( $src['path'] ) ) ? (int) filesize( $src['path'] ) : 0;
				$out[ $key ]['asset_kb'] += $size / 1024;
				if ( self::blocking( $kind, $item ) ) {
					++$out[ $key ]['blocking'];
				}
				if ( count( $out[ $key ]['list'] ) < 25 ) {
					$out[ $key ]['list'][] = array(
						'kind'     => 'scripts' === $kind ? 'script' : 'style',
						'url'      => remove_query_arg( array( 'hlx_nc', Profiler::PARAM ), (string) $item['url'] ),
						'kb'       => round( $size / 1024, 1 ),
						'blocking' => self::blocking( $kind, $item ),
					);
				}
			}
		}
		foreach ( $out as $k => $v ) {
			$out[ $k ]['asset_kb'] = round( $v['asset_kb'], 1 );
		}
		return $out;
	}

	/**
	 * Merge callback stats with assets, add names, rank by hook time.
	 *
	 * @param array $comps  Components from the profiler.
	 * @param array $assets Assets per component.
	 * @return array List.
	 */
	private static function enrich( $comps, array $assets ) {
		$comps = is_array( $comps ) ? $comps : array();
		$names = self::names();
		$rows  = array();
		$keys  = array_unique( array_merge( array_keys( $comps ), array_keys( $assets ) ) );
		foreach ( $keys as $key ) {
			$key = (string) $key;
			if ( 'other:' === $key && empty( $comps[ $key ]['hook_ms'] ) && empty( $assets[ $key ] ) ) {
				continue;
			}
			list( $type, $slug ) = array_pad( explode( ':', $key, 2 ), 2, '' );
			$c                   = isset( $comps[ $key ] ) ? $comps[ $key ] : array();
			$a                   = isset( $assets[ $key ] ) ? $assets[ $key ] : array();
			$rows[]              = array(
				'id'        => $key,
				'type'      => $type,
				'slug'      => $slug,
				'name'      => isset( $names[ $key ] ) ? $names[ $key ] : self::fallback_name( $type, $slug ),
				'hook_ms'   => isset( $c['hook_ms'] ) ? (float) $c['hook_ms'] : 0.0,
				'calls'     => isset( $c['calls'] ) ? (int) $c['calls'] : 0,
				'mem_kb'    => isset( $c['mem_kb'] ) ? (float) $c['mem_kb'] : 0.0,
				'callbacks' => isset( $c['callbacks'] ) ? (int) $c['callbacks'] : 0,
				'hooks'     => isset( $c['hooks'] ) ? (int) $c['hooks'] : 0,
				'queries'   => isset( $c['queries'] ) ? (int) $c['queries'] : 0,
				'query_ms'  => isset( $c['query_ms'] ) ? (float) $c['query_ms'] : 0.0,
				'files'     => isset( $c['files'] ) ? (int) $c['files'] : 0,
				'file_kb'   => isset( $c['file_kb'] ) ? (float) $c['file_kb'] : 0.0,
				'scripts'   => isset( $a['scripts'] ) ? (int) $a['scripts'] : 0,
				'styles'    => isset( $a['styles'] ) ? (int) $a['styles'] : 0,
				'asset_kb'  => isset( $a['asset_kb'] ) ? (float) $a['asset_kb'] : 0.0,
				'blocking'  => isset( $a['blocking'] ) ? (int) $a['blocking'] : 0,
				'assets'    => isset( $a['list'] ) ? $a['list'] : array(),
			);
		}
		usort(
			$rows,
			static function ( $x, $y ) {
				return $y['hook_ms'] <=> $x['hook_ms'];
			}
		);
		return $rows;
	}

	/**
	 * Human names for plugins, mu-plugins and themes.
	 *
	 * @return array key => name
	 */
	private static function names() {
		$names = array(
			'core:wordpress' => __( 'WordPress core', 'helix' ),
			'plugin:helix'   => 'Helix',
			'other:'         => __( 'Other code', 'helix' ),
		);
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( (array) get_plugins() as $file => $data ) {
			$slug = false !== strpos( $file, '/' ) ? strtok( $file, '/' ) : preg_replace( '/\.php$/', '', $file );
			if ( ! empty( $data['Name'] ) && ! isset( $names[ 'plugin:' . $slug ] ) ) {
				$names[ 'plugin:' . $slug ] = wp_strip_all_tags( (string) $data['Name'] );
			}
		}
		foreach ( (array) get_mu_plugins() as $file => $data ) {
			$slug = preg_replace( '/\.php$/', '', (string) $file );
			if ( ! empty( $data['Name'] ) ) {
				$names[ 'mu-plugin:' . $slug ] = wp_strip_all_tags( (string) $data['Name'] );
			}
		}
		foreach ( array( get_stylesheet(), get_template() ) as $slug ) {
			$theme = wp_get_theme( $slug );
			if ( $theme->exists() ) {
				$names[ 'theme:' . $slug ] = wp_strip_all_tags( (string) $theme->get( 'Name' ) );
			}
		}
		return $names;
	}

	/**
	 * Fallback label.
	 *
	 * @param string $type Type.
	 * @param string $slug Slug.
	 * @return string
	 */
	private static function fallback_name( $type, $slug ) {
		if ( 'external' === $type ) {
			return $slug;
		}
		if ( 'dropin' === $type ) {
			/* translators: %s: drop-in file name */
			return sprintf( __( 'Drop-in %s', 'helix' ), $slug );
		}
		return '' !== $slug ? $slug : __( 'Other code', 'helix' );
	}

	/**
	 * Add component names to slow queries.
	 *
	 * @param array $slow  Slow queries.
	 * @param array $comps Component rows.
	 * @return array
	 */
	private static function label_slow( $slow, array $comps ) {
		$names = array();
		foreach ( $comps as $c ) {
			$names[ $c['id'] ] = $c['name'];
		}
		$out = array();
		foreach ( (array) $slow as $q ) {
			$q['name'] = isset( $names[ $q['comp'] ] ) ? $names[ $q['comp'] ] : $q['comp'];
			$out[]     = $q;
		}
		return $out;
	}

	/**
	 * Lab test of a same-site URL: server response timing and page weight (cache bypassed).
	 *
	 * @param string $url URL or path.
	 * @return array|\WP_Error Stored run.
	 */
	public static function lab( $url ) {
		$page = self::same_site_url( $url );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		$res  = self::fetch( $page, array(), 30 );
		$html = (string) $res['body'];
		$run  = array(
			'url'     => $page,
			'code'    => (int) $res['code'],
			'ttfb_ms' => null !== $res['ttfb_ms'] ? (float) $res['ttfb_ms'] : null,
			'time_ms' => (float) $res['time_ms'],
			'bytes'   => strlen( $html ),
			'error'   => (string) $res['error'],
			'headers' => array_intersect_key(
				(array) $res['headers'],
				array_flip( array( 'content-type', 'content-encoding', 'cache-control', 'x-cache', 'x-ac', 'server-timing', 'age', 'location' ) )
			),
		);
		$status = 'done';
		if ( ! $res['ok'] ) {
			$status = 'failed';
			$code   = (int) $res['code'];
			if ( 401 === $code || 403 === $code ) {
				/* translators: %d: HTTP status */
				$run['reason'] = sprintf( __( 'The host answered HTTP %d to the loopback request. Helix could not test this page from the server; this is host protection, not a fault on the site.', 'helix' ), $code );
			} elseif ( '' !== $res['error'] ) {
				/* translators: %s: error */
				$run['reason'] = sprintf( __( 'The request failed: %s', 'helix' ), $res['error'] );
			} else {
				/* translators: %d: HTTP status */
				$run['reason'] = sprintf( __( 'The page answered HTTP %d.', 'helix' ), $code );
			}
		}
		if ( $res['code'] >= 300 && $res['code'] < 400 ) {
			$status        = 'failed';
			$run['reason'] = sprintf(
				/* translators: %s: redirect target */
				__( 'The page redirects to %s. Test that address instead.', 'helix' ),
				isset( $res['headers']['location'] ) ? $res['headers']['location'] : '?'
			);
		}
		if ( 'done' === $status && false !== stripos( $html, '<html' ) ) {
			$a        = PageAnalyzer::analyze( $html, $page );
			$blocking = array();
			$scripts  = 0;
			$styles   = 0;
			foreach ( array( 'scripts', 'styles' ) as $kind ) {
				foreach ( (array) $a[ $kind ] as $item ) {
					if ( 'scripts' === $kind ) {
						++$scripts;
					} else {
						++$styles;
					}
					if ( self::blocking( $kind, $item ) && count( $blocking ) < 60 ) {
						$src        = AssetScanner::source_of( (string) $item['url'] );
						$blocking[] = array(
							'kind'   => 'scripts' === $kind ? 'script' : 'style',
							'url'    => (string) $item['url'],
							'source' => 'core' === $src['type'] ? __( 'WordPress core', 'helix' ) : ( '' !== $src['slug'] ? $src['slug'] : $src['type'] ),
							'type'   => $src['type'],
						);
					}
				}
			}
			$run['scripts']       = $scripts;
			$run['styles']        = $styles;
			$run['images']        = count( (array) $a['images'] );
			$run['inline_kb']     = round( ( (int) $a['inline_script_bytes'] + (int) $a['inline_style_bytes'] ) / 1024, 1 );
			$run['blocking']      = $blocking;
			$run['blocking_count'] = count( $blocking );
			$run['truncated']     = ! empty( $a['truncated'] );
		}
		$id = Repository::save_run( 'lab', 'url', $page, $status, (float) $res['time_ms'], $run );
		return Repository::get_run( $id );
	}

	/**
	 * Whether a script or stylesheet blocks first render.
	 *
	 * @param string $kind scripts|styles.
	 * @param array  $item Analyzer item.
	 * @return bool
	 */
	private static function blocking( $kind, array $item ) {
		if ( 'scripts' === $kind ) {
			return ! empty( $item['blocking'] );
		}
		$media = isset( $item['media'] ) ? strtolower( trim( (string) $item['media'] ) ) : 'all';
		return ! empty( $item['in_head'] ) && in_array( $media, array( '', 'all', 'screen' ), true );
	}
}
