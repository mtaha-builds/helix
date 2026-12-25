<?php
/**
 * Checks one URL: HEAD then GET fallback, manual redirect following, SSRF-safe.
 *
 * @package Helix
 */

namespace Helix\Features\Links;

use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Result shape: status ok|redirect|warning|broken|skipped, code, error_type, error_message,
 * final_url, redirects, time_ms, retry_after (seconds, 0 = none).
 */
final class Checker {

	/**
	 * User agent for external requests.
	 */
	const UA = 'Helix link checker (WordPress)';

	/**
	 * Max redirect hops followed.
	 */
	const MAX_HOPS = 5;

	/**
	 * Check a URL.
	 *
	 * @param string $url        URL.
	 * @param int    $timeout    Seconds.
	 * @param int    $prev_fails Consecutive failures before this check.
	 * @return array
	 */
	public static function check( $url, $timeout = 10, $prev_fails = 0 ) {
		$start   = microtime( true );
		$current = (string) $url;
		$visited = array( $current => true );
		$hops    = 0;
		$last    = null;

		while ( true ) {
			$res  = self::request_once( $current, $timeout, 0 === $hops );
			$last = $res;
			if ( '' !== $res['error_type'] ) {
				break;
			}
			$code = (int) $res['code'];
			if ( $code >= 300 && $code < 400 && '' !== $res['location'] ) {
				$next = \WP_Http::make_absolute_url( $res['location'], $current );
				$next = self::strip_nc( $next );
				if ( isset( $visited[ $next ] ) ) {
					$last['error_type']    = 'loop';
					$last['error_message'] = __( 'Redirect loop', 'helix' );
					break;
				}
				if ( microtime( true ) - $start > $timeout * 1.5 ) {
					$last['error_type']    = 'timeout';
					$last['error_message'] = __( 'Redirect chain took too long', 'helix' );
					break;
				}
				if ( $hops >= self::MAX_HOPS ) {
					$last['error_type']    = 'redirects';
					$last['error_message'] = sprintf( /* translators: %d: hops */ __( 'More than %d redirects', 'helix' ), self::MAX_HOPS );
					break;
				}
				$visited[ $next ] = true;
				$current          = $next;
				++$hops;
				continue;
			}
			break;
		}

		$out = array(
			'status'        => 'ok',
			'code'          => (int) $last['code'],
			'error_type'    => (string) $last['error_type'],
			'error_message' => (string) $last['error_message'],
			'final_url'     => $hops > 0 ? $current : '',
			'redirects'     => $hops,
			'time_ms'       => (int) round( ( microtime( true ) - $start ) * 1000 ),
			'retry_after'   => (int) $last['retry_after'],
		);
		return self::classify( $out, (string) $url, (string) $last['body'], (int) $prev_fails );
	}

	/**
	 * Map raw outcome to a status.
	 *
	 * @param array  $out        Result.
	 * @param string $original   Original URL.
	 * @param string $body       Body (GET only, may be '').
	 * @param int    $prev_fails Previous failures.
	 * @return array
	 */
	private static function classify( array $out, $original, $body, $prev_fails ) {
		$code    = $out['code'];
		$err     = $out['error_type'];
		$repeat  = $prev_fails >= 1;
		$broken  = array( 'loop' );
		$warning = array( 'timeout', 'ssl', 'redirects', 'network' );

		if ( 'private' === $err || 'external_disabled' === $err ) {
			$out['status'] = 'skipped';
			return $out;
		}
		if ( in_array( $err, $broken, true ) ) {
			$out['status'] = 'broken';
			return $out;
		}
		if ( 'connect' === $err || 'dns' === $err ) {
			// One failed lookup or refused connection can be a blip: broken only when it repeats.
			$out['status'] = $repeat ? 'broken' : 'warning';
			return $out;
		}
		if ( in_array( $err, $warning, true ) ) {
			// Repeated timeouts become broken: one slow response is not proof.
			$out['status'] = ( 'timeout' === $err && $prev_fails >= 2 ) ? 'broken' : 'warning';
			return $out;
		}
		if ( 429 === $code ) {
			$out['status']     = 'warning';
			$out['error_type'] = 'rate_limited';
			if ( '' === $out['error_message'] ) {
				$out['error_message'] = __( 'The server asked us to slow down (429). Checked again on the next run.', 'helix' );
			}
			return $out;
		}
		if ( in_array( $code, array( 401, 402, 403, 406, 451 ), true ) ) {
			$out['status']        = 'warning';
			$out['error_type']    = 'denied';
			$out['error_message'] = __( 'Access denied to automated checks. The page may work in a browser; open it to confirm.', 'helix' );
			return $out;
		}
		if ( $code >= 400 && $code < 500 ) {
			$out['status']     = 'broken';
			$out['error_type'] = '4xx';
			if ( '' === $out['error_message'] ) {
				$out['error_message'] = 404 === $code || 410 === $code ? __( 'Page not found', 'helix' ) : get_status_header_desc( $code );
			}
			return $out;
		}
		if ( $code >= 500 ) {
			$out['status']     = $repeat ? 'broken' : 'warning';
			$out['error_type'] = '5xx';
			if ( '' === $out['error_message'] ) {
				$out['error_message'] = $repeat ? __( 'Server error on consecutive checks', 'helix' ) : __( 'Server error (checked again on the next run before it is marked broken)', 'helix' );
			}
			return $out;
		}
		if ( $code < 200 ) {
			$out['status']     = 'warning';
			$out['error_type'] = 'network';
			return $out;
		}

		// 2xx: soft-404 heuristic (possible, not certain).
		if ( self::looks_like_soft_404( $original, $out['final_url'], $body ) ) {
			$out['status']        = 'warning';
			$out['error_type']    = 'soft404';
			$out['error_message'] = __( 'Possible soft 404: the page answers 200 but looks like a "not found" page.', 'helix' );
			return $out;
		}
		$out['status'] = $out['redirects'] > 0 ? 'redirect' : 'ok';
		return $out;
	}

	/**
	 * Soft-404 heuristic: "not found" title/heading, or a deep link redirected to the home page.
	 *
	 * @param string $original Original URL.
	 * @param string $final    Final URL ('' = no redirect).
	 * @param string $body     Body.
	 * @return bool
	 */
	private static function looks_like_soft_404( $original, $final, $body ) {
		if ( '' !== $body ) {
			$head = substr( $body, 0, 65536 );
			if ( preg_match( '#<title[^>]*>(.*?)</title>#is', $head, $t ) && preg_match( '/\b(404|page not found|not found|page introuvable|introuvable|no encontrada|nicht gefunden)\b/iu', html_entity_decode( $t[1], ENT_QUOTES, 'UTF-8' ) ) ) {
				return true;
			}
			if ( preg_match( '#<body[^>]*class=["\'][^"\']*\berror404\b#i', $head ) ) {
				return true;
			}
		}
		if ( '' !== $final ) {
			$from = trim( (string) wp_parse_url( $original, PHP_URL_PATH ), '/' );
			$to   = trim( (string) wp_parse_url( $final, PHP_URL_PATH ), '/' );
			$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
			$same = strtolower( (string) wp_parse_url( $original, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( $final, PHP_URL_HOST ) );
			$root = 'internal' === Extractor::kind( $final ) ? $home : '';
			if ( $same && '' !== $from && $from !== $root && $from !== $to && $to === $root ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * One request (no redirect following).
	 *
	 * @param string $url     URL.
	 * @param int    $timeout Timeout.
	 * @param bool   $first   First hop (HEAD allowed for external).
	 * @return array code, location, body, error_type, error_message, retry_after
	 */
	private static function request_once( $url, $timeout, $first ) {
		$res = array(
			'code'          => 0,
			'location'      => '',
			'body'          => '',
			'error_type'    => '',
			'error_message' => '',
			'retry_after'   => 0,
		);
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			$res['error_type']    = 'network';
			$res['error_message'] = __( 'Not an http(s) URL', 'helix' );
			return $res;
		}

		if ( 'internal' === Extractor::kind( $url ) ) {
			// Files (PDF, images, archives) only need the status line: HEAD. Pages need GET for the soft-404 heuristic.
			$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
			$is_doc = (bool) preg_match( '/\.(pdf|jpe?g|png|gif|webp|svg|zip|docx?|xlsx?|pptx?|mp4|mp3|webm|dwg|csv|txt)$/i', $path );
			$r      = Http::loopback(
				$url,
				array(
					'method'      => $is_doc ? 'HEAD' : 'GET',
					'redirection' => 0,
					'timeout'     => $timeout,
				)
			);
			return self::from_http_result( $r, $res );
		}

		if ( ! self::external_allowed() ) {
			$res['error_type']    = 'external_disabled';
			$res['error_message'] = __( 'External checks are switched off', 'helix' );
			return $res;
		}
		// SSRF guard: resolve, refuse private / loopback / reserved targets.
		$ip = self::resolve( $host );
		if ( '' === $ip ) {
			$res['error_type']    = 'dns';
			$res['error_message'] = __( 'Domain does not resolve (DNS)', 'helix' );
			return $res;
		}
		if ( ! wp_http_validate_url( $url ) ) {
			$res['error_type']    = 'private';
			$res['error_message'] = __( 'Skipped: points to a private or reserved address', 'helix' );
			return $res;
		}

		$args = array(
			'timeout'             => max( 3, min( 20, (int) $timeout ) ),
			'redirection'         => 0,
			'reject_unsafe_urls'  => true,
			'user-agent'          => self::UA,
			'limit_response_size' => 65536,
			'headers'             => array( 'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8' ),
		);
		if ( $first ) {
			$head = wp_remote_request( $url, array_merge( $args, array( 'method' => 'HEAD' ) ) );
			$out  = self::from_wp_response( $head, $res );
			// HEAD is often unsupported or answered differently: fall back to GET on 4xx/5xx or network errors other than DNS/timeouts.
			$fallback = ( '' === $out['error_type'] && $out['code'] >= 400 && 429 !== $out['code'] ) || in_array( $out['error_type'], array( 'network', 'connect' ), true );
			if ( ! $fallback ) {
				return $out;
			}
		}
		$get = wp_remote_request( $url, array_merge( $args, array( 'method' => 'GET' ) ) );
		return self::from_wp_response( $get, $res );
	}

	/**
	 * Whether external checks may run (global setting + feature setting).
	 *
	 * @return bool
	 */
	public static function external_allowed() {
		$feature = \Helix\Core\Settings::feature( 'links', array( 'check_external' => true ) );
		return (bool) \Helix\Core\Settings::get( 'external_checks' ) && ! empty( $feature['check_external'] );
	}

	/**
	 * Resolve a host to IPv4 ('' when it does not resolve). Literal IPs pass through.
	 *
	 * @param string $host Host.
	 * @return string
	 */
	private static function resolve( $host ) {
		$host = trim( $host, '[].' );
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return $host;
		}
		$ip = gethostbyname( $host );
		return ( $ip && $ip !== $host ) ? $ip : '';
	}

	/**
	 * Map a Helix Http result.
	 *
	 * @param array $r   Http result.
	 * @param array $res Base.
	 * @return array
	 */
	private static function from_http_result( array $r, array $res ) {
		if ( (int) $r['code'] <= 0 ) {
			list( $type, $msg )   = self::classify_error( (string) $r['error'] );
			$res['error_type']    = $type;
			$res['error_message'] = $msg;
			return $res;
		}
		$res['code']     = (int) $r['code'];
		$res['location'] = isset( $r['headers']['location'] ) ? self::strip_nc( (string) $r['headers']['location'] ) : '';
		$res['body']     = substr( (string) $r['body'], 0, 65536 );
		if ( 429 === $res['code'] && isset( $r['headers']['retry-after'] ) ) {
			$res['retry_after'] = self::retry_after( (string) $r['headers']['retry-after'] );
		}
		return $res;
	}

	/**
	 * Map a wp_remote_request() response.
	 *
	 * @param array|\WP_Error $response Response.
	 * @param array           $res      Base.
	 * @return array
	 */
	private static function from_wp_response( $response, array $res ) {
		if ( is_wp_error( $response ) ) {
			list( $type, $msg )   = self::classify_error( $response->get_error_message() );
			$res['error_type']    = $type;
			$res['error_message'] = $msg;
			return $res;
		}
		$res['code']     = (int) wp_remote_retrieve_response_code( $response );
		$location        = wp_remote_retrieve_header( $response, 'location' );
		$res['location'] = is_array( $location ) ? (string) reset( $location ) : (string) $location;
		$res['body']     = substr( (string) wp_remote_retrieve_body( $response ), 0, 65536 );
		if ( 429 === $res['code'] ) {
			$res['retry_after'] = self::retry_after( (string) wp_remote_retrieve_header( $response, 'retry-after' ) );
		}
		return $res;
	}

	/**
	 * Error type from a transport message (message kept short, no paths).
	 *
	 * @param string $message Message.
	 * @return array [ type, message ]
	 */
	public static function classify_error( $message ) {
		$m = strtolower( $message );
		if ( false !== strpos( $m, 'curl error 6:' ) || false !== strpos( $m, 'resolve host' ) ) {
			return array( 'dns', __( 'Domain does not resolve (DNS)', 'helix' ) );
		}
		if ( false !== strpos( $m, 'curl error 28' ) || false !== strpos( $m, 'timed out' ) ) {
			return array( 'timeout', __( 'Timed out', 'helix' ) );
		}
		if ( preg_match( '/curl error (35|51|53|54|58|59|60|66|77|80|82|83|90|91):/', $m ) || false !== strpos( $m, 'ssl' ) || false !== strpos( $m, 'certificate' ) ) {
			return array( 'ssl', __( 'SSL/TLS certificate problem', 'helix' ) );
		}
		if ( false !== strpos( $m, 'curl error 7:' ) || false !== strpos( $m, 'failed to connect' ) || false !== strpos( $m, 'connection refused' ) ) {
			return array( 'connect', __( 'Could not connect to the server', 'helix' ) );
		}
		if ( false !== strpos( $m, 'valid url' ) ) {
			return array( 'private', __( 'Skipped: URL refused by the WordPress HTTP safety check', 'helix' ) );
		}
		return array( 'network', Repository::clip( sanitize_text_field( $message ), 200 ) );
	}

	/**
	 * Retry-After header in seconds (capped at 1 hour).
	 *
	 * @param string $value Header.
	 * @return int
	 */
	private static function retry_after( $value ) {
		$value = trim( $value );
		if ( '' === $value ) {
			return 60;
		}
		if ( ctype_digit( $value ) ) {
			return min( HOUR_IN_SECONDS, max( 1, (int) $value ) );
		}
		$ts = strtotime( $value );
		return $ts ? min( HOUR_IN_SECONDS, max( 1, $ts - time() ) ) : 60;
	}

	/**
	 * Remove the cache-busting arg Helix adds to loopbacks.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function strip_nc( $url ) {
		return (string) remove_query_arg( 'hlx_nc', $url );
	}
}
