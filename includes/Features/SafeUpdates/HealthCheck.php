<?php
/**
 * Before/after health checks for an update: home, wp-admin, REST, 3 recent posts, fatal count.
 *
 * Loopbacks bypass edge caches (Http::loopback adds a random arg + no-cache). 401/403 from host
 * protection are recorded as "could not test", never as a failure.
 *
 * @package Helix
 */

namespace Helix\Features\SafeUpdates;

use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Health probes + comparison.
 */
final class HealthCheck {

	/**
	 * Markers of a broken page.
	 *
	 * @var string[]
	 */
	const FATAL_MARKERS = array( 'There has been a critical error on this website', 'Fatal error</b>:', 'Parse error</b>:', 'Fatal error: ', 'Parse error: ' );

	/**
	 * Targets to probe.
	 *
	 * @return array [ key => [ label, url ] ]
	 */
	public static function targets() {
		$t = array(
			'home'  => array( __( 'Home page', 'helix' ), home_url( '/' ) ),
			'admin' => array( __( 'Dashboard (wp-admin)', 'helix' ), admin_url( '/' ) ),
			'rest'  => array( __( 'REST API', 'helix' ), rest_url() ),
		);
		$posts = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => 'publish',
				'numberposts'      => 3,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'suppress_filters' => false,
				'fields'           => 'ids',
			)
		);
		if ( count( $posts ) < 3 ) {
			$pages = get_posts(
				array(
					'post_type'   => 'page',
					'post_status' => 'publish',
					'numberposts' => 3 - count( $posts ),
					'fields'      => 'ids',
				)
			);
			$posts = array_merge( $posts, $pages );
		}
		foreach ( $posts as $i => $id ) {
			$t[ 'post' . ( $i + 1 ) ] = array( wp_strip_all_tags( get_the_title( $id ) ), get_permalink( $id ) );
		}
		return $t;
	}

	/**
	 * Run all probes.
	 *
	 * @param array|null $targets Targets (reuse the "before" list for the "after" pass).
	 * @return array checks, fatal_count, at.
	 */
	public static function run( $targets = null ) {
		$targets = is_array( $targets ) ? $targets : self::targets();
		$checks  = array();
		foreach ( $targets as $key => $t ) {
			list( $label, $url ) = $t;
			$res                 = Http::loopback(
				$url,
				array(
					'timeout'       => 15,
					'redirection'   => 3,
					'authenticated' => 'admin' === $key,
				)
			);
			$code  = isset( $res['code'] ) ? (int) $res['code'] : 0;
			$body  = isset( $res['body'] ) ? (string) $res['body'] : '';
			$fatal = false;
			foreach ( self::FATAL_MARKERS as $m ) {
				if ( '' !== $body && false !== stripos( $body, $m ) ) {
					$fatal = true;
					break;
				}
			}
			$state = 'ok';
			if ( 401 === $code || 403 === $code ) {
				$state = 'untested';
			} elseif ( $fatal || $code >= 500 || 0 === $code ) {
				$state = 'fail';
			} elseif ( $code >= 400 ) {
				$state = 'warn';
			}
			$checks[ $key ] = array(
				'key'     => $key,
				'label'   => $label,
				'url'     => $url,
				'code'    => $code,
				'time_ms' => isset( $res['time_ms'] ) ? (int) $res['time_ms'] : 0,
				'fatal'   => $fatal,
				'state'   => $state,
				'error'   => isset( $res['error'] ) ? substr( (string) $res['error'], 0, 200 ) : '',
			);
		}
		return array(
			'targets'     => $targets,
			'checks'      => $checks,
			'fatal_count' => self::fatal_count(),
			'at'          => gmdate( 'c' ),
		);
	}

	/**
	 * Total fatal/parse error occurrences recorded by Helix's error catcher.
	 *
	 * @return int|null Null when error capture has no table.
	 */
	public static function fatal_count() {
		global $wpdb;
		$table = $wpdb->prefix . 'hlx_events';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return null;
		}
		return (int) $wpdb->get_var( "SELECT COALESCE(SUM(count),0) FROM {$table} WHERE type IN ('fatal','parse','exception')" );
		// phpcs:enable
	}

	/**
	 * Compare before/after into an impact report.
	 *
	 * @param array $before Before.
	 * @param array $after  After.
	 * @return array verdict healthy|degraded|broken, notes[], rows[]
	 */
	public static function compare( array $before, array $after ) {
		$rows    = array();
		$notes   = array();
		$verdict = 'healthy';
		foreach ( $after['checks'] as $key => $a ) {
			$b      = isset( $before['checks'][ $key ] ) ? $before['checks'][ $key ] : null;
			$change = 'same';
			if ( $b && 'ok' === $b['state'] && 'fail' === $a['state'] ) {
				$change  = 'broke';
				$verdict = 'broken';
				/* translators: %s: page label */
				$notes[] = sprintf( __( '%s worked before the update and fails now.', 'helix' ), $a['label'] );
			} elseif ( $b && 'fail' === $b['state'] && 'ok' === $a['state'] ) {
				$change = 'fixed';
			} elseif ( $b && 'ok' === $b['state'] && 'warn' === $a['state'] ) {
				$change = 'worse';
				if ( 'healthy' === $verdict ) {
					$verdict = 'degraded';
				}
				/* translators: 1: page label, 2: HTTP code */
				$notes[] = sprintf( __( '%1$s now answers with HTTP %2$d.', 'helix' ), $a['label'], $a['code'] );
			} elseif ( $b && $b['time_ms'] > 0 && $a['time_ms'] > 2 * $b['time_ms'] && $a['time_ms'] - $b['time_ms'] > 500 ) {
				$change = 'slower';
				if ( 'healthy' === $verdict ) {
					$verdict = 'degraded';
				}
				/* translators: 1: page label, 2: before ms, 3: after ms */
				$notes[] = sprintf( __( '%1$s got slower: %2$d ms before, %3$d ms after (one sample each, may be noise).', 'helix' ), $a['label'], $b['time_ms'], $a['time_ms'] );
			}
			$rows[] = array(
				'key'    => $key,
				'label'  => $a['label'],
				'url'    => $a['url'],
				'before' => $b,
				'after'  => $a,
				'change' => $change,
			);
		}
		$new_fatals = null;
		if ( null !== $before['fatal_count'] && null !== $after['fatal_count'] ) {
			$new_fatals = max( 0, (int) $after['fatal_count'] - (int) $before['fatal_count'] );
			if ( $new_fatals > 0 ) {
				$verdict = 'broken';
				/* translators: %d: number */
				$notes[] = sprintf( _n( '%d new fatal error was logged during the checks.', '%d new fatal errors were logged during the checks.', $new_fatals, 'helix' ), $new_fatals );
			}
		}
		$untested = 0;
		foreach ( $after['checks'] as $a ) {
			if ( 'untested' === $a['state'] ) {
				++$untested;
			}
		}
		if ( $untested ) {
			/* translators: %d: number */
			$notes[] = sprintf( _n( '%d page could not be tested (the host answered 401/403 to the check).', '%d pages could not be tested (the host answered 401/403 to the check).', $untested, 'helix' ), $untested );
		}
		return array(
			'verdict'    => $verdict,
			'notes'      => $notes,
			'rows'       => $rows,
			'new_fatals' => $new_fatals,
		);
	}
}
