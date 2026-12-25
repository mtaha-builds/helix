<?php
/**
 * Loopback fetches for the SEO crawl (visitor view, no redirects followed).
 *
 * @package Helix
 */

namespace Helix\Features\Audits;

use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Thin adapter over Helix\Helpers\Http so the crawler stays testable.
 */
final class Fetcher {

	/**
	 * GET a same-site URL as an anonymous visitor.
	 *
	 * @param string $url     URL (must be on this site).
	 * @param int    $timeout Seconds.
	 * @return array ok, code, headers, body, time_ms, ttfb_ms, error.
	 */
	public static function get( $url, $timeout = 8 ) {
		if ( ! SeoCrawler::same_host( $url ) ) {
			return Http::empty_result( 'not_same_site' );
		}
		$res = Http::loopback(
			$url,
			array(
				'timeout'     => (int) $timeout,
				'redirection' => 0,
				'no_cache'    => true,
			)
		);
		if ( ! empty( $res['headers']['location'] ) ) {
			$res['headers']['location'] = remove_query_arg( 'hlx_nc', (string) $res['headers']['location'] );
		}
		return $res;
	}

	/**
	 * WordPress.com / Atomic.
	 *
	 * @return bool
	 */
	public static function is_wpcom() {
		return Http::is_wpcom();
	}
}
