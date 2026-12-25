<?php
/**
 * Hub side: optional 6-hourly background refresh.
 *
 * @package Helix
 */

namespace Helix\Features\Hub;

defined( 'ABSPATH' ) || exit;

/**
 * Throttled: each pass refreshes at most BATCH sites within BUDGET seconds, then schedules
 * a follow-up pass two minutes later while sites are still due.
 */
final class Cron {

	/**
	 * Recurring hook.
	 */
	const HOOK = 'helix_hub_refresh';

	/**
	 * Follow-up hook.
	 */
	const HOOK_MORE = 'helix_hub_refresh_more';

	/**
	 * Schedule name.
	 */
	const SCHEDULE = 'helix_six_hours';

	/**
	 * Sites per pass.
	 */
	const BATCH = 20;

	/**
	 * Seconds per pass.
	 */
	const BUDGET = 40;

	/**
	 * Register hooks.
	 *
	 * @param bool $enabled Whether auto refresh is on.
	 * @return void
	 */
	public static function boot( $enabled ) {
		add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::HOOK_MORE, array( __CLASS__, 'run' ) );
		// Self-heal the schedule in admin only (cheap check, never on public pages).
		add_action(
			'admin_init',
			static function () use ( $enabled ) {
				$has = (bool) wp_next_scheduled( self::HOOK );
				if ( $has !== $enabled ) {
					self::sync( $enabled );
				}
			}
		);
	}

	/**
	 * Add the 6-hour schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function schedules( $schedules ) {
		if ( ! isset( $schedules[ self::SCHEDULE ] ) ) {
			$schedules[ self::SCHEDULE ] = array(
				'interval' => 6 * HOUR_IN_SECONDS,
				'display'  => __( 'Every 6 hours (Helix Hub)', 'helix' ),
			);
		}
		return $schedules;
	}

	/**
	 * Schedule or clear.
	 *
	 * @param bool $enabled Enabled.
	 * @return void
	 */
	public static function sync( $enabled ) {
		if ( $enabled ) {
			if ( ! wp_next_scheduled( self::HOOK ) ) {
				add_filter( 'cron_schedules', array( __CLASS__, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.ChangeDetected
				wp_schedule_event( time() + 300, self::SCHEDULE, self::HOOK );
			}
		} else {
			wp_clear_scheduled_hook( self::HOOK );
			wp_clear_scheduled_hook( self::HOOK_MORE );
		}
	}

	/**
	 * Clear everything (deactivation/uninstall).
	 *
	 * @return void
	 */
	public static function clear() {
		self::sync( false );
	}

	/**
	 * Next run (ISO) or null.
	 *
	 * @return string|null
	 */
	public static function next_run() {
		$ts = wp_next_scheduled( self::HOOK );
		return $ts ? gmdate( 'c', (int) $ts ) : null;
	}

	/**
	 * One throttled pass.
	 *
	 * @return array { refreshed, failed, remaining }
	 */
	public static function run() {
		$start     = time();
		$refreshed = 0;
		$failed    = 0;
		// Anything not checked in the last 5 hours is due.
		$ids = Sites::due( self::BATCH, 5 * HOUR_IN_SECONDS );
		foreach ( $ids as $id ) {
			if ( time() - $start >= self::BUDGET ) {
				break;
			}
			$res = Service::refresh( $id );
			if ( is_wp_error( $res ) ) {
				++$failed;
			} else {
				++$refreshed;
			}
		}
		$remaining = count( Sites::due( 1, 5 * HOUR_IN_SECONDS ) );
		if ( $remaining && ( $refreshed || $failed ) && ! wp_next_scheduled( self::HOOK_MORE ) ) {
			wp_schedule_single_event( time() + 120, self::HOOK_MORE );
		}
		return array(
			'refreshed' => $refreshed,
			'failed'    => $failed,
			'remaining' => $remaining,
		);
	}
}
