<?php
/**
 * Cache preload: visits the site's sitemap URLs in the background so visitors get cached pages.
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

use Helix\Core\Jobs;
use Helix\Helpers\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Job "speed_preload". URLs come from WordPress core's sitemap providers (the same list as
 * /wp-sitemap.xml) without fetching the XML; if sitemaps are off, published posts and pages
 * are used. One anonymous request at a time, time-boxed per tick.
 */
final class Preloader {

	/**
	 * Job type.
	 */
	const JOB = 'speed_preload';

	/**
	 * Start a preload.
	 *
	 * @param string $source Why (manual|purge|settings).
	 * @return string|\WP_Error
	 */
	public static function start( $source = 'manual' ) {
		if ( ! PageCache::active() ) {
			return new \WP_Error( 'helix_speed_cache_off', __( 'Switch the page cache on before preloading.', 'helix' ), array( 'status' => 409 ) );
		}
		return Jobs::start( self::JOB, array( 'source' => sanitize_key( $source ) ) );
	}

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Cursor.
	 * @param array $args     Args.
	 * @param float $deadline Deadline.
	 * @return array
	 */
	public static function handle( $cursor, array $args, $deadline ) {
		if ( ! PageCache::active() ) {
			return array(
				'cursor'  => null,
				'done'    => true,
				'message' => __( 'Page cache is off; preload stopped.', 'helix' ),
				'result'  => array( 'warmed' => 0 ),
			);
		}
		if ( ! is_array( $cursor ) || ! isset( $cursor['urls'] ) ) {
			$cursor = array(
				'urls'   => self::urls( max( 10, min( 2000, (int) Opt::get( 'cache_preload_limit' ) ) ) ),
				'i'      => 0,
				'warmed' => 0,
				'failed' => 0,
			);
		}
		$total = count( $cursor['urls'] );
		while ( $cursor['i'] < $total && microtime( true ) < $deadline - 2 ) {
			$url = $cursor['urls'][ $cursor['i'] ];
			++$cursor['i'];
			$res = wp_remote_get(
				$url,
				array(
					'timeout'     => 10,
					'redirection' => 0,
					'sslverify'   => ! Environment::is_local(),
					'user-agent'  => 'Helix cache preload; ' . home_url( '/' ),
					'headers'     => array( 'Accept' => 'text/html' ),
				)
			);
			if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
				++$cursor['failed'];
			} else {
				++$cursor['warmed'];
			}
		}
		$done = $cursor['i'] >= $total;
		return array(
			'cursor'   => $done ? null : $cursor,
			'done'     => $done,
			'progress' => $cursor['i'],
			'total'    => $total,
			/* translators: 1: done, 2: total */
			'message'  => sprintf( __( 'Preloaded %1$d of %2$d pages', 'helix' ), $cursor['i'], $total ),
			'result'   => $done ? array(
				'warmed' => $cursor['warmed'],
				'failed' => $cursor['failed'],
			) : null,
		);
	}

	/**
	 * Sitemap URLs (core providers), falling back to recent published content.
	 *
	 * @param int $limit Limit.
	 * @return string[]
	 */
	public static function urls( $limit ) {
		$urls = array( home_url( '/' ) );
		if ( function_exists( 'wp_sitemaps_get_server' ) && wp_sitemaps_get_server()->sitemaps_enabled() ) {
			foreach ( wp_sitemaps_get_server()->registry->get_providers() as $provider ) {
				if ( ! $provider instanceof \WP_Sitemaps_Provider ) {
					continue;
				}
				$subtypes = $provider->get_object_subtypes();
				$subtypes = $subtypes ? array_keys( $subtypes ) : array( '' );
				foreach ( $subtypes as $sub ) {
					for ( $page = 1; $page <= 5 && count( $urls ) < $limit; $page++ ) {
						$list = $provider->get_url_list( $page, (string) $sub );
						if ( ! $list ) {
							break;
						}
						foreach ( $list as $entry ) {
							if ( ! empty( $entry['loc'] ) ) {
								$urls[] = (string) $entry['loc'];
							}
						}
					}
				}
			}
		} else {
			$ids = get_posts(
				array(
					'post_type'      => get_post_types( array( 'public' => true ) ),
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'orderby'        => 'modified',
					'fields'         => 'ids',
					'has_password'   => false,
				)
			);
			foreach ( $ids as $id ) {
				$urls[] = get_permalink( $id );
			}
		}
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$out  = array();
		foreach ( array_unique( array_filter( $urls ) ) as $u ) {
			$p = wp_parse_url( $u );
			if ( empty( $p['host'] ) || strtolower( $p['host'] ) !== $host || ! empty( $p['query'] ) ) {
				continue;
			}
			if ( Opt::url_excluded( isset( $p['path'] ) ? $p['path'] : '/' ) ) {
				continue;
			}
			$out[] = $u;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}
}
