<?php
/**
 * Self heartbeat: records when this site's own scheduled tasks last ran.
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * A site cannot report its own outage, but it can tell you when it was last alive: each
 * WP-Cron run (every 5 minutes) stores a timestamp. Gaps longer than 15 minutes are kept
 * (last 30) so you can see when the site or its scheduler stopped.
 */
final class Heartbeat {

	/**
	 * Option.
	 */
	const OPTION = 'helix_uptime_heartbeat';

	/**
	 * Expected interval.
	 */
	const INTERVAL = 300;

	/**
	 * Gap worth recording.
	 */
	const GAP = 900;

	/**
	 * Raw state.
	 *
	 * @return array
	 */
	public static function raw() {
		$v = get_option( self::OPTION, array() );
		return is_array( $v ) ? $v : array();
	}

	/**
	 * Cron callback.
	 *
	 * @return void
	 */
	public static function beat() {
		$s    = self::raw();
		$now  = time();
		$last = isset( $s['last'] ) ? (int) $s['last'] : 0;
		$gaps = isset( $s['gaps'] ) && is_array( $s['gaps'] ) ? $s['gaps'] : array();
		if ( $last > 0 && ( $now - $last ) >= self::GAP ) {
			$gaps[] = array( $last, $now );
			$gaps   = array_slice( $gaps, -30 );
		}
		$s['last']  = $now;
		$s['first'] = isset( $s['first'] ) ? (int) $s['first'] : $now;
		$s['gaps']  = $gaps;
		$s['beats'] = isset( $s['beats'] ) ? (int) $s['beats'] + 1 : 1;
		$s['real']  = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		// Own certificate, once a day (not on local installs).
		if ( empty( $s['ssl_checked'] ) || $now - (int) $s['ssl_checked'] > DAY_IN_SECONDS ) {
			$s['ssl_checked'] = $now;
			if ( ! Http::is_local() && 0 === strpos( home_url( '/' ), 'https://' ) ) {
				$cert            = Checker::certificate( home_url( '/' ) );
				$s['ssl_expires'] = $cert['ok'] ? (int) $cert['expires'] : 0;
				$s['ssl_issuer']  = $cert['ok'] ? (string) $cert['issuer'] : '';
				$s['ssl_error']   = $cert['ok'] ? '' : (string) $cert['error'];
			}
		}
		update_option( self::OPTION, $s, false );
	}

	/**
	 * Public state.
	 *
	 * @param bool $enabled Setting.
	 * @return array
	 */
	public static function state( $enabled ) {
		$s    = self::raw();
		$last = isset( $s['last'] ) ? (int) $s['last'] : 0;
		$gaps = array();
		foreach ( array_reverse( isset( $s['gaps'] ) && is_array( $s['gaps'] ) ? $s['gaps'] : array() ) as $g ) {
			$gaps[] = array(
				'from'       => gmdate( 'c', (int) $g[0] ),
				'to'         => gmdate( 'c', (int) $g[1] ),
				'duration_s' => (int) $g[1] - (int) $g[0],
			);
		}
		$age = $last ? time() - $last : null;
		return array(
			'enabled'     => (bool) $enabled,
			'last_seen'   => $last ? gmdate( 'c', $last ) : null,
			'age_s'       => $age,
			'state'       => ! $enabled ? 'off' : ( ! $last ? 'waiting' : ( $age > 1800 ? 'stale' : ( $age > 600 ? 'late' : 'ok' ) ) ),
			'since'       => ! empty( $s['first'] ) ? gmdate( 'c', (int) $s['first'] ) : null,
			'gaps'        => array_slice( $gaps, 0, 10 ),
			'gaps_7d'     => count(
				array_filter(
					$gaps,
					function ( $g ) {
						return strtotime( $g['to'] ) >= time() - 7 * DAY_IN_SECONDS;
					}
				)
			),
			'real_cron'   => ! empty( $s['real'] ),
			'next'        => wp_next_scheduled( Feature::HEARTBEAT_HOOK ) ? gmdate( 'c', (int) wp_next_scheduled( Feature::HEARTBEAT_HOOK ) ) : null,
			'ssl_expires' => ! empty( $s['ssl_expires'] ) ? gmdate( 'c', (int) $s['ssl_expires'] ) : null,
			'ssl_days'    => ! empty( $s['ssl_expires'] ) ? (int) floor( ( (int) $s['ssl_expires'] - time() ) / DAY_IN_SECONDS ) : null,
			'ssl_issuer'  => isset( $s['ssl_issuer'] ) ? (string) $s['ssl_issuer'] : '',
			'ssl_error'   => isset( $s['ssl_error'] ) ? (string) $s['ssl_error'] : '',
		);
	}

	/**
	 * Data added to the Hub child summary (needs the helix_hub_child_summary filter, see CORE_CHANGES).
	 *
	 * @param array $summary Summary.
	 * @return array
	 */
	public static function hub_summary( $summary ) {
		if ( ! is_array( $summary ) ) {
			return $summary;
		}
		$s                  = self::raw();
		$summary['uptime']  = array(
			'heartbeat_last' => ! empty( $s['last'] ) ? gmdate( 'c', (int) $s['last'] ) : null,
			'ssl_expires'    => ! empty( $s['ssl_expires'] ) ? gmdate( 'c', (int) $s['ssl_expires'] ) : null,
		);
		return $summary;
	}
}
