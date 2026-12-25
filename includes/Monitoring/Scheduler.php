<?php
/**
 * Monitoring cron schedules.
 *
 * @package Helix
 */

namespace Helix\Monitoring;

use Helix\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the plugin's recurring WP-Cron events in line with the settings.
 *
 * WP-Cron only runs when the site receives traffic (or a real server cron calls wp-cron.php),
 * so "daily" means "at the first request after the scheduled time", never real time.
 */
final class Scheduler {

	/**
	 * Daily light scan hook.
	 */
	const DAILY_HOOK = 'helix_daily_scan';

	/**
	 * Weekly full scan hook.
	 */
	const WEEKLY_HOOK = 'helix_weekly_scan';

	/**
	 * Daily retention cleanup hook.
	 */
	const RETENTION_HOOK = 'helix_retention';

	/**
	 * Local hour (site timezone) for the daily scan.
	 */
	const DAILY_HOUR = 3;

	/**
	 * Local hour (site timezone) for the weekly scan (Sunday).
	 */
	const WEEKLY_HOUR = 4;

	/**
	 * Local hour (site timezone) for the retention cleanup.
	 */
	const RETENTION_HOUR = 2;

	/**
	 * Add the 'weekly' recurrence when core or another plugin did not register it.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$schedules = is_array( $schedules ) ? $schedules : array();
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => WEEK_IN_SECONDS,
				'display'  => __( 'Once Weekly', 'helix' ),
			);
		}
		return $schedules;
	}

	/**
	 * Whether the daily scan should be scheduled.
	 *
	 * @return bool
	 */
	public static function daily_wanted() {
		return (bool) Settings::get( 'monitoring_enabled' ) && (bool) Settings::get( 'schedule_daily' );
	}

	/**
	 * Whether the weekly scan should be scheduled.
	 *
	 * @return bool
	 */
	public static function weekly_wanted() {
		return (bool) Settings::get( 'monitoring_enabled' ) && (bool) Settings::get( 'schedule_weekly' );
	}

	/**
	 * Schedule or unschedule the recurring events so they match the settings.
	 *
	 * Idempotent: only writes the cron option when something must change.
	 *
	 * @param bool $reschedule Clear and re-create the wanted events (new run times).
	 * @return array next_runs()
	 */
	public static function sync( $reschedule = false ) {
		Settings::flush();
		self::ensure( self::DAILY_HOOK, self::daily_wanted(), 'daily', self::next_local( self::DAILY_HOUR ), $reschedule );
		self::ensure( self::WEEKLY_HOOK, self::weekly_wanted(), 'weekly', self::next_local( self::WEEKLY_HOUR, 0 ), $reschedule );
		// Retention is a plain data-retention setting, independent of monitoring.
		self::ensure( self::RETENTION_HOOK, true, 'daily', self::next_local( self::RETENTION_HOUR ), $reschedule );
		return self::next_runs();
	}

	/**
	 * Remove every monitoring event (retention included).
	 *
	 * @return void
	 */
	public static function clear_all() {
		foreach ( array( self::DAILY_HOOK, self::WEEKLY_HOOK, self::RETENTION_HOOK ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * Make one recurring hook match the wanted state.
	 *
	 * @param string $hook       Hook.
	 * @param bool   $wanted     Whether it should exist.
	 * @param string $recurrence Recurrence slug.
	 * @param int    $first      First run timestamp.
	 * @param bool   $reschedule Force re-creation.
	 * @return void
	 */
	private static function ensure( $hook, $wanted, $recurrence, $first, $reschedule ) {
		if ( ! $wanted ) {
			if ( self::has_events( $hook ) ) {
				// Removes the recurring event and any single retry events (with args).
				wp_unschedule_hook( $hook );
			}
			return;
		}
		$next = wp_next_scheduled( $hook );
		if ( $next && ! $reschedule && wp_get_schedule( $hook ) === $recurrence ) {
			return;
		}
		if ( $next ) {
			wp_clear_scheduled_hook( $hook );
		}
		wp_schedule_event( (int) $first, $recurrence, $hook );
	}

	/**
	 * Whether any event (with or without args) exists for a hook.
	 *
	 * @param string $hook Hook.
	 * @return bool
	 */
	public static function has_events( $hook ) {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		foreach ( (array) $crons as $events ) {
			if ( isset( $events[ $hook ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Next occurrence of a local wall-clock hour as a UTC timestamp.
	 *
	 * @param int      $hour    Hour 0–23 in the site timezone.
	 * @param int|null $weekday Optional weekday (0 = Sunday … 6 = Saturday).
	 * @return int
	 */
	public static function next_local( $hour, $weekday = null ) {
		try {
			$tz  = wp_timezone();
			$now = new \DateTimeImmutable( 'now', $tz );
			$at  = $now->setTime( (int) $hour, 0, 0 );
			if ( null !== $weekday ) {
				$diff = ( (int) $weekday - (int) $at->format( 'w' ) + 7 ) % 7;
				if ( $diff > 0 ) {
					$at = $at->modify( '+' . $diff . ' days' );
				}
				if ( $at->getTimestamp() <= $now->getTimestamp() ) {
					$at = $at->modify( '+7 days' );
				}
			} elseif ( $at->getTimestamp() <= $now->getTimestamp() ) {
				$at = $at->modify( '+1 day' );
			}
			return (int) $at->getTimestamp();
		} catch ( \Exception $e ) {
			return time() + ( null === $weekday ? DAY_IN_SECONDS : WEEK_IN_SECONDS );
		}
	}

	/**
	 * Next run timestamps (null when not scheduled). Used by SettingsController.
	 *
	 * @return array { daily_next, weekly_next, retention_next }
	 */
	public static function next_runs() {
		$out = array();
		foreach (
			array(
				'daily_next'     => self::DAILY_HOOK,
				'weekly_next'    => self::WEEKLY_HOOK,
				'retention_next' => self::RETENTION_HOOK,
			) as $key => $hook
		) {
			$ts          = wp_next_scheduled( $hook );
			$out[ $key ] = $ts ? (int) $ts : null;
		}
		return $out;
	}

	/**
	 * Detailed schedule info for the Monitoring page.
	 *
	 * @return array { daily: {...}, weekly: {...}, retention: {...} }
	 */
	public static function details() {
		$map = array(
			'daily'     => array( self::DAILY_HOOK, self::daily_wanted() ),
			'weekly'    => array( self::WEEKLY_HOOK, self::weekly_wanted() ),
			'retention' => array( self::RETENTION_HOOK, true ),
		);
		$out = array();
		foreach ( $map as $key => $info ) {
			$ts          = wp_next_scheduled( $info[0] );
			$retry       = self::next_retry( $info[0] );
			$out[ $key ] = array(
				'hook'       => $info[0],
				'enabled'    => (bool) $info[1],
				'scheduled'  => (bool) $ts,
				'recurrence' => $ts ? (string) wp_get_schedule( $info[0] ) : null,
				'next_run'   => $ts ? gmdate( 'c', (int) $ts ) : null,
				'next_retry' => $retry ? gmdate( 'c', $retry ) : null,
			);
		}
		$out['cron_disabled']  = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$out['alternate_cron'] = defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON;
		return $out;
	}

	/**
	 * Earliest pending retry (single event with args) of a hook.
	 *
	 * @param string $hook Hook.
	 * @return int 0 when none.
	 */
	private static function next_retry( $hook ) {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		foreach ( (array) $crons as $ts => $events ) {
			if ( empty( $events[ $hook ] ) ) {
				continue;
			}
			foreach ( (array) $events[ $hook ] as $event ) {
				if ( ! empty( $event['args'] ) && empty( $event['schedule'] ) ) {
					return (int) $ts;
				}
			}
		}
		return 0;
	}

	/**
	 * Schedule a retry of a scan hook (e.g. another scan was running).
	 *
	 * @param string $hook    Hook.
	 * @param int    $attempt Attempt number passed to the callback.
	 * @param int    $delay   Seconds.
	 * @return bool
	 */
	public static function schedule_retry( $hook, $attempt, $delay = 900 ) {
		$args = array( (int) $attempt );
		if ( wp_next_scheduled( $hook, $args ) ) {
			return true;
		}
		$ok = wp_schedule_single_event( time() + max( 60, (int) $delay ), $hook, $args );
		return true === $ok || null === $ok;
	}
}
