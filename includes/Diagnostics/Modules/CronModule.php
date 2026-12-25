<?php
/**
 * Cron & scheduled tasks diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\Modules\Cron\CallbackInspector;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Environment;

/**
 * Module "cron": WP-Cron events, schedules, callbacks and wp-cron.php reachability.
 *
 * Read-only: never runs, reschedules or deletes events. The reachability probe sends a POST with a
 * body to wp-cron.php, which makes wp-cron.php exit before loading WordPress, so no event runs.
 */
class CronModule extends Module {

	/**
	 * Event count above which the cron array is considered excessive.
	 */
	const EXCESSIVE_EVENTS = 1000;

	/**
	 * Event count above which a low-severity notice is raised.
	 */
	const MANY_EVENTS = 400;

	/**
	 * Serialized cron option size (bytes) considered large.
	 */
	const LARGE_OPTION = 512000;

	/**
	 * Seconds an event must be late to count as missed.
	 */
	const OVERDUE_GRACE = 3600;

	/**
	 * Most events listed in the inventory data.
	 */
	const LIST_LIMIT = 300;

	/**
	 * Most per-hook findings emitted by one check.
	 */
	const FINDING_LIMIT = 25;

	/**
	 * Queue runners that legitimately run every minute.
	 *
	 * @var string[]
	 */
	const KNOWN_FREQUENT = array( 'action_scheduler_run_queue', 'action_scheduler_run_queue_rpc', 'woocommerce_cleanup_sessions', 'jetpack_sync_cron', 'jetpack_sync_full_cron', 'wp_queue_connections_databaseconnection', 'wpforms_process_forms_locator_scan' );

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'cron';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Cron & scheduled tasks', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Scheduled events with their owner, missed and duplicate events, frequent schedules, events without callbacks, WP-Cron configuration and wp-cron.php reachability.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'events'     => __( 'Scheduled events inventory', 'helix' ),
			'overdue'    => __( 'Missed (overdue) events', 'helix' ),
			'duplicates' => __( 'Duplicate events', 'helix' ),
			'frequency'  => __( 'Very frequent schedules', 'helix' ),
			'orphaned'   => __( 'Events without a registered callback', 'helix' ),
			'schedules'  => __( 'Unknown recurrence schedules', 'helix' ),
			'config'     => __( 'WP-Cron configuration', 'helix' ),
			'loopback'   => __( 'wp-cron.php reachability', 'helix' ),
		);
	}

	/**
	 * Run one check.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		switch ( $check ) {
			case 'events':
				return $this->check_events( $ctx );
			case 'overdue':
				return $this->check_overdue( $ctx );
			case 'duplicates':
				return $this->check_duplicates( $ctx );
			case 'frequency':
				return $this->check_frequency( $ctx );
			case 'orphaned':
				return $this->check_orphaned( $ctx );
			case 'schedules':
				return $this->check_schedules( $ctx );
			case 'config':
				return $this->check_config( $ctx );
			case 'loopback':
				return $this->check_loopback( $ctx );
		}
		return $this->unknown_check( $check );
	}

	/**
	 * Build a finding with stable identity.
	 *
	 * @param string $check       Check slug.
	 * @param string $key         Stable key.
	 * @param string $severity    Severity.
	 * @param string $confidence  Confidence.
	 * @param string $title       Title.
	 * @param string $description Description.
	 * @param array  $rec         Recommendation.
	 * @param array  $evidence    Evidence.
	 * @param array  $component   Component {type, slug}.
	 * @return Finding
	 */
	private function make( $check, $key, $severity, $confidence, $title, $description, array $rec, array $evidence = array(), array $component = array() ) {
		if ( ! isset( $rec['priority'] ) ) {
			$rec['priority'] = $severity;
		}
		$f    = $this->finding( $check, $severity, $title )
			->confidence( $confidence )
			->description( $description )
			->evidence( $evidence )
			->recommendation( $rec )
			->fingerprint_parts( array( 'cron', $check, $key ) );
		$type = isset( $component['type'] ) ? (string) $component['type'] : '';
		if ( in_array( $type, array( 'plugin', 'mu-plugin', 'theme', 'core', 'dropin' ), true ) ) {
			$f->source( $type, isset( $component['slug'] ) ? (string) $component['slug'] : '' );
		} else {
			$f->source( 'config', 'wp-cron' );
		}
		return $f;
	}

	/**
	 * Flattened list of events.
	 *
	 * @param ScanContext $ctx Context.
	 * @return array[] [ {hook, timestamp, schedule, interval, args_count, key} ]
	 */
	private function events( ScanContext $ctx ) {
		return $ctx->cache(
			'cron_events',
			static function () {
				$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
				$out   = array();
				foreach ( (array) $crons as $ts => $hooks ) {
					if ( ! is_array( $hooks ) ) {
						continue;
					}
					foreach ( $hooks as $hook => $instances ) {
						foreach ( (array) $instances as $sig => $event ) {
							$args  = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
							$out[] = array(
								'hook'       => (string) $hook,
								'timestamp'  => (int) $ts,
								'schedule'   => isset( $event['schedule'] ) && false !== $event['schedule'] ? (string) $event['schedule'] : '',
								'interval'   => isset( $event['interval'] ) ? (int) $event['interval'] : 0,
								'args_count' => count( $args ),
								'key'        => (string) $sig,
							);
						}
					}
				}
				return $out;
			}
		);
	}

	/**
	 * Component (owner) of a hook, from its callbacks; null when nothing is attached.
	 *
	 * @param string $hook Hook.
	 * @return array{type:string,slug:string,name:string}|null
	 */
	private static function hook_owner( $hook ) {
		$comps = CallbackInspector::hook_components( $hook, false );
		if ( empty( $comps ) ) {
			return null;
		}
		// Prefer a non-core owner when a plugin also hooks a core event.
		foreach ( $comps as $comp ) {
			if ( 'core' !== $comp['type'] ) {
				return $comp;
			}
		}
		return reset( $comps );
	}

	/**
	 * Translated recurrence label.
	 *
	 * @param string $schedule  Schedule name.
	 * @param array  $schedules Registered schedules.
	 * @return string
	 */
	private static function recurrence_label( $schedule, array $schedules ) {
		if ( '' === $schedule ) {
			return __( 'Once', 'helix' );
		}
		if ( isset( $schedules[ $schedule ]['display'] ) ) {
			return (string) $schedules[ $schedule ]['display'];
		}
		return $schedule;
	}

	/**
	 * Human interval.
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	private static function human_interval( $seconds ) {
		$seconds = (int) $seconds;
		if ( $seconds <= 0 ) {
			return '';
		}
		if ( $seconds < MINUTE_IN_SECONDS ) {
			/* translators: %d: seconds */
			return sprintf( _n( '%d second', '%d seconds', $seconds, 'helix' ), $seconds );
		}
		return human_time_diff( 0, $seconds );
	}

	/**
	 * Check: inventory of events.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_events( ScanContext $ctx ) {
		$r         = $this->result( 'events' );
		$events    = $this->events( $ctx );
		$schedules = function_exists( 'wp_get_schedules' ) ? wp_get_schedules() : array();
		$now       = time();
		$total     = count( $events );
		$crons     = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		$size      = strlen( (string) maybe_serialize( $crons ) );

		usort(
			$events,
			static function ( $a, $b ) {
				return $a['timestamp'] - $b['timestamp'];
			}
		);

		$list       = array();
		$owners     = array();
		$hooks      = array();
		$recurring  = 0;
		$owner_memo = array();
		foreach ( $events as $e ) {
			if ( ! isset( $owner_memo[ $e['hook'] ] ) ) {
				$owner                    = self::hook_owner( $e['hook'] );
				$owner_memo[ $e['hook'] ] = null === $owner ? array(
					'type' => 'unknown',
					'slug' => '',
					'name' => __( 'No callback registered', 'helix' ),
				) : $owner;
			}
			$owner = $owner_memo[ $e['hook'] ];
			$okey  = $owner['type'] . ':' . $owner['slug'];
			if ( ! isset( $owners[ $okey ] ) ) {
				$owners[ $okey ] = array(
					'type'   => $owner['type'],
					'slug'   => $owner['slug'],
					'name'   => $owner['name'],
					'events' => 0,
				);
			}
			++$owners[ $okey ]['events'];
			$hooks[ $e['hook'] ] = true;
			if ( '' !== $e['schedule'] ) {
				++$recurring;
			}
			if ( count( $list ) < self::LIST_LIMIT ) {
				$list[] = array(
					'hook'       => $e['hook'],
					'next_run'   => gmdate( 'c', $e['timestamp'] ),
					'due_in_s'   => $e['timestamp'] - $now,
					'overdue'    => $e['timestamp'] < $now,
					'schedule'   => '' === $e['schedule'] ? 'single' : $e['schedule'],
					'recurrence' => self::recurrence_label( $e['schedule'], $schedules ),
					'interval_s' => $e['interval'],
					'args_count' => $e['args_count'],
					'owner'      => array(
						'type' => $owner['type'],
						'slug' => $owner['slug'],
						'name' => $owner['name'],
					),
				);
			}
		}
		uasort(
			$owners,
			static function ( $a, $b ) {
				return $b['events'] - $a['events'];
			}
		);

		$r->data(
			array(
				'total'           => $total,
				'recurring'       => $recurring,
				'single'          => $total - $recurring,
				'distinct_hooks'  => count( $hooks ),
				'option_bytes'    => $size,
				'option_size'     => Environment::format_bytes( $size ),
				'by_owner'        => array_values( $owners ),
				'events'          => $list,
				'events_listed'   => count( $list ),
				'schedules_count' => count( $schedules ),
			)
		);
		if ( $total > self::LIST_LIMIT ) {
			/* translators: %d: number of events listed */
			$r->limitation( sprintf( __( 'Only the first %d events (by next run) are listed; counts cover all events.', 'helix' ), self::LIST_LIMIT ) );
		}

		if ( 0 === $total ) {
			$r->status( 'warn' )->message( __( 'No scheduled events exist. WordPress normally schedules several core events (update checks, cleanup), so the cron option may have been emptied.', 'helix' ) );
			$r->finding(
				$this->make(
					'events',
					'empty',
					'low',
					'likely',
					__( 'No scheduled events found', 'helix' ),
					__( 'The WP-Cron event list is empty. WordPress core schedules update checks and cleanup tasks on every site, so their absence suggests the cron option was cleared or cannot be saved.', 'helix' ),
					array(
						'what'               => __( 'The cron option contains no events.', 'helix' ),
						'why'                => __( 'Core maintenance tasks (update checks, trash and transient cleanup) and plugin tasks run through WP-Cron.', 'helix' ),
						'impact'             => __( 'Update notifications, scheduled posts and plugin maintenance may not run.', 'helix' ),
						'how'                => __( 'Load any admin page (core reschedules its events) and run the scan again. If events stay missing, check that the options table accepts writes and that no plugin clears the cron option.', 'helix' ),
						'current'            => '0',
						'suggested'          => __( 'Core events present', 'helix' ),
						'where'              => __( 'Database option "cron"', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
					)
				)
			);
			return $r;
		}

		if ( $total > self::EXCESSIVE_EVENTS || $size > self::LARGE_OPTION ) {
			$top = array_slice( array_values( $owners ), 0, 5 );
			$r->status( 'warn' )
				/* translators: 1: number of events, 2: option size */
				->message( sprintf( __( '%1$s scheduled events (cron option %2$s). The list is unusually large.', 'helix' ), number_format_i18n( $total ), Environment::format_bytes( $size ) ) )
				->finding(
					$this->make(
						'events',
						'excessive',
						'medium',
						'confirmed',
						__( 'Excessive number of scheduled events', 'helix' ),
						/* translators: 1: number of events, 2: option size */
						sprintf( __( 'WP-Cron holds %1$s events in one autoloaded option of %2$s. The whole list is loaded, unserialised and re-saved on every cron run, which slows requests and risks lost updates.', 'helix' ), number_format_i18n( $total ), Environment::format_bytes( $size ) ),
						array(
							'what'               => __( 'The cron event list is very large.', 'helix' ),
							'why'                => __( 'The "cron" option is autoloaded on every request and rewritten whenever an event runs or is scheduled.', 'helix' ),
							'impact'             => __( 'Slower page loads, high database writes and events overwriting each other under load.', 'helix' ),
							'how'                => __( 'Identify the plugin creating most events (see "by owner"), update or reconfigure it, or move its jobs to a queue such as Action Scheduler. Clean up leftover events with WP Crontrol after taking a backup.', 'helix' ),
							'current'            => (string) $total,
							/* translators: %d: threshold */
							'suggested'          => sprintf( __( 'Fewer than %d events', 'helix' ), self::MANY_EVENTS ),
							'where'              => __( 'Plugins that schedule events; Tools › Cron Events (WP Crontrol)', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => true,
						),
						array(
							'events'       => $total,
							'option_bytes' => $size,
							'top_owners'   => $top,
						)
					)
				);
			return $r;
		}

		if ( $total > self::MANY_EVENTS ) {
			$r->status( 'warn' )
				/* translators: %s: number of events */
				->message( sprintf( __( '%s scheduled events; more than a typical site.', 'helix' ), number_format_i18n( $total ) ) )
				->finding(
					$this->make(
						'events',
						'many',
						'low',
						'confirmed',
						__( 'Large number of scheduled events', 'helix' ),
						/* translators: %s: number of events */
						sprintf( __( 'WP-Cron holds %s events. Most sites have fewer than 100; a growing list usually means a plugin schedules one event per item.', 'helix' ), number_format_i18n( $total ) ),
						array(
							'what'               => __( 'More scheduled events than usual.', 'helix' ),
							'why'                => __( 'The cron list is stored in one autoloaded option that is rewritten often.', 'helix' ),
							'impact'             => __( 'Gradual slowdown and a risk of the list growing without limit.', 'helix' ),
							'how'                => __( 'Check which plugin owns most events (see "by owner") and whether the number keeps growing between scans.', 'helix' ),
							'current'            => (string) $total,
							/* translators: %d: threshold */
							'suggested'          => sprintf( __( 'Fewer than %d events', 'helix' ), self::MANY_EVENTS ),
							'where'              => __( 'Plugins that schedule events', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
						),
						array(
							'events'     => $total,
							'top_owners' => array_slice( array_values( $owners ), 0, 5 ),
						)
					)
				);
			return $r;
		}

		$r->status( 'pass' )
			/* translators: 1: number of events, 2: number of distinct hooks, 3: option size */
			->message( sprintf( __( '%1$d scheduled events across %2$d hooks (cron option %3$s).', 'helix' ), $total, count( $hooks ), Environment::format_bytes( $size ) ) );
		return $r;
	}

	/**
	 * Check: overdue events.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_overdue( ScanContext $ctx ) {
		$r        = $this->result( 'overdue' );
		$events   = $this->events( $ctx );
		$now      = time();
		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$local    = Environment::is_local();
		$overdue  = array();
		$late_any = 0;
		$oldest   = 0;
		foreach ( $events as $e ) {
			if ( $e['timestamp'] < $now ) {
				++$late_any;
			}
			if ( $e['timestamp'] < $now - self::OVERDUE_GRACE ) {
				$overdue[] = $e;
				if ( 0 === $oldest || $e['timestamp'] < $oldest ) {
					$oldest = $e['timestamp'];
				}
			}
		}
		$by_hook = array();
		foreach ( $overdue as $e ) {
			if ( ! isset( $by_hook[ $e['hook'] ] ) ) {
				$owner                 = self::hook_owner( $e['hook'] );
				$by_hook[ $e['hook'] ] = array(
					'hook'         => $e['hook'],
					'count'        => 0,
					'oldest'       => gmdate( 'c', $e['timestamp'] ),
					'late_by_s'    => $now - $e['timestamp'],
					'late_by'      => human_time_diff( $e['timestamp'], $now ),
					'has_callback' => null !== $owner,
					'owner'        => null === $owner ? null : $owner['name'],
				);
			}
			++$by_hook[ $e['hook'] ]['count'];
		}
		$doing = get_transient( 'doing_cron' );
		$r->data(
			array(
				'overdue'         => count( $overdue ),
				'due_now'         => $late_any,
				'grace_s'         => self::OVERDUE_GRACE,
				'oldest'          => $oldest ? gmdate( 'c', $oldest ) : null,
				'oldest_late_by'  => $oldest ? human_time_diff( $oldest, $now ) : '',
				'hooks'           => array_values( array_slice( $by_hook, 0, 50 ) ),
				'disable_wp_cron' => $disabled,
				'cron_running'    => false !== $doing && (float) $doing > $now - 600,
			)
		);

		if ( empty( $overdue ) ) {
			$r->status( 'pass' );
			if ( $late_any > 0 ) {
				/* translators: %d: number of events */
				$r->message( sprintf( _n( 'No missed events. %d event is due and will run on the next cron spawn.', 'No missed events. %d events are due and will run on the next cron spawn.', $late_any, 'helix' ), $late_any ) );
			} else {
				$r->message( __( 'No missed events: every event is scheduled in the future.', 'helix' ) );
			}
			return $r;
		}

		$count = count( $overdue );
		/* translators: 1: number of events, 2: time like "3 hours" */
		$message = sprintf( _n( '%1$d event is more than an hour overdue (oldest late by %2$s).', '%1$d events are more than an hour overdue (oldest late by %2$s).', $count, 'helix' ), $count, human_time_diff( $oldest, $now ) );

		// Events whose hook has no callback never "run" usefully; they are reported by "orphaned".
		if ( $local ) {
			$r->status( 'info' )
				->message( $message . ' ' . __( 'This is expected on a local site, where WP-Cron only runs while pages are being visited.', 'helix' ) )
				->limitation( __( 'Missed events are not reported as an issue on local development sites.', 'helix' ) );
			return $r;
		}

		$prod     = Environment::is_production();
		$days     = ( $now - $oldest ) / DAY_IN_SECONDS;
		$severity = ( $count >= 5 || $days >= 1 ) ? 'medium' : 'low';
		if ( ! $prod ) {
			$severity = 'low';
		}
		$confidence = $disabled ? 'likely' : 'confirmed';
		$title      = $disabled ? __( 'Scheduled events are not running (server cron may be missing)', 'helix' ) : __( 'Scheduled events are being missed', 'helix' );
		$desc       = $disabled
			/* translators: %s: summary sentence */
			? sprintf( __( '%s DISABLE_WP_CRON is set, so events only run when a server cron job calls wp-cron.php; that job appears to be missing, failing or running too rarely.', 'helix' ), $message )
			/* translators: %s: summary sentence */
			: sprintf( __( '%s WP-Cron runs on page visits; long delays point to low traffic, a failing loopback request to wp-cron.php, a stuck cron lock or an event that crashes while running.', 'helix' ), $message );

		$r->status( 'warn' )
			->message( $message )
			->finding(
				$this->make(
					'overdue',
					$disabled ? 'missed_server_cron' : 'missed',
					$severity,
					$confidence,
					$title,
					$desc,
					array(
						'what'               => __( 'Scheduled tasks are running late or not at all.', 'helix' ),
						'why'                => __( 'Core and plugins rely on cron for updates checks, scheduled posts, backups, emails and cleanup.', 'helix' ),
						'impact'             => __( 'Missed scheduled posts, backups and notifications; growing queues.', 'helix' ),
						'how'                => $disabled
							? __( 'Add a server cron job that requests wp-cron.php (or runs "wp cron event run --due-now") every 5 minutes, and confirm it succeeds.', 'helix' )
							: __( 'Check the wp-cron.php reachability result, look for fatal errors while cron runs (Errors & logs), and consider DISABLE_WP_CRON with a real server cron job on low-traffic sites.', 'helix' ),
						'current'            => sprintf(
							/* translators: 1: number of events, 2: time */
							__( '%1$d overdue, oldest late by %2$s', 'helix' ),
							$count,
							human_time_diff( $oldest, $now )
						),
						'suggested'          => __( 'No events more than an hour late', 'helix' ),
						'where'              => $disabled ? __( 'Server crontab / hosting control panel', 'helix' ) : __( 'wp-config.php and hosting cron settings', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array(
						'overdue'         => $count,
						'oldest'          => gmdate( 'Y-m-d H:i:s', $oldest ),
						'hooks'           => array_slice( array_keys( $by_hook ), 0, 15 ),
						'disable_wp_cron' => $disabled,
					)
				)
			);
		return $r;
	}

	/**
	 * Check: duplicate events (same hook and arguments scheduled more than once).
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_duplicates( ScanContext $ctx ) {
		$r      = $this->result( 'duplicates' );
		$groups = array();
		foreach ( $this->events( $ctx ) as $e ) {
			$id = $e['hook'] . '|' . $e['key'] . '|' . ( '' === $e['schedule'] ? 'single' : 'recurring' );
			if ( ! isset( $groups[ $id ] ) ) {
				$groups[ $id ] = array(
					'hook'      => $e['hook'],
					'recurring' => '' !== $e['schedule'],
					'schedule'  => $e['schedule'],
					'count'     => 0,
				);
			}
			++$groups[ $id ]['count'];
		}
		$dupes = array_filter(
			$groups,
			static function ( $g ) {
				return $g['count'] > 1;
			}
		);
		uasort(
			$dupes,
			static function ( $a, $b ) {
				return $b['count'] - $a['count'];
			}
		);

		$recurring_dupes = 0;
		$single_dupes    = 0;
		foreach ( $dupes as $g ) {
			if ( $g['recurring'] ) {
				$recurring_dupes += $g['count'] - 1;
			} else {
				$single_dupes += $g['count'] - 1;
			}
		}

		$r->data(
			array(
				'duplicate_groups'       => count( $dupes ),
				'extra_recurring_copies' => $recurring_dupes,
				'extra_single_copies'    => $single_dupes,
				'groups'                 => array_values( array_slice( $dupes, 0, 50 ) ),
			)
		);

		if ( empty( $dupes ) ) {
			$r->status( 'pass' )->message( __( 'No event is scheduled more than once with the same arguments.', 'helix' ) );
			return $r;
		}

		$emitted = 0;
		foreach ( $dupes as $g ) {
			// One-off events with the same arguments at different times are legitimate in small numbers.
			if ( ! $g['recurring'] && $g['count'] < 20 ) {
				continue;
			}
			if ( $emitted >= self::FINDING_LIMIT ) {
				break;
			}
			$owner = self::hook_owner( $g['hook'] );
			if ( null === $owner ) {
				$owner = CallbackInspector::guess_owner( $g['hook'] );
			}
			$severity   = $g['recurring'] ? ( $g['count'] >= 10 ? 'medium' : 'low' ) : 'low';
			$confidence = $g['recurring'] ? 'confirmed' : 'possible';
			$owner_name = null === $owner ? __( 'an unknown component', 'helix' ) : $owner['name'];
			$r->finding(
				$this->make(
					'duplicates',
					$g['hook'] . ( $g['recurring'] ? '' : '|single' ),
					$severity,
					$confidence,
					/* translators: %s: hook name */
					sprintf( __( 'Duplicate scheduled event: %s', 'helix' ), $g['hook'] ),
					$g['recurring']
						/* translators: 1: hook, 2: count, 3: owner name */
						? sprintf( __( 'The recurring event "%1$s" is scheduled %2$d times with identical arguments (registered by %3$s). Each copy runs the same task, multiplying its load. This usually means the code schedules the event without checking wp_next_scheduled() first.', 'helix' ), $g['hook'], $g['count'], $owner_name )
						/* translators: 1: hook, 2: count, 3: owner name */
						: sprintf( __( 'The one-off event "%1$s" is queued %2$d times with identical arguments (registered by %3$s). This may be intentional batching, but often indicates a scheduling loop.', 'helix' ), $g['hook'], $g['count'], $owner_name ),
					array(
						'what'               => __( 'The same event is scheduled several times.', 'helix' ),
						'why'                => __( 'Every copy runs the task again and enlarges the cron option.', 'helix' ),
						'impact'             => __( 'Repeated work (duplicate emails, API calls, imports) and slower cron runs.', 'helix' ),
						'how'                => __( 'Update the plugin that owns the hook. A developer can fix the code by guarding wp_schedule_event() with wp_next_scheduled(); extra copies can be removed with WP Crontrol after a backup.', 'helix' ),
						'current'            => (string) $g['count'],
						'suggested'          => '1',
						'where'              => null === $owner ? __( 'The code that schedules this hook', 'helix' ) : $owner['name'],
						'hosting_access'     => false,
						'developer_required' => true,
					),
					array(
						'hook'     => $g['hook'],
						'copies'   => $g['count'],
						'schedule' => '' === $g['schedule'] ? 'single' : $g['schedule'],
						'owner'    => null === $owner ? '' : $owner['name'],
					),
					null === $owner ? array() : $owner
				)
			);
			++$emitted;
		}

		if ( 0 === $emitted ) {
			$r->status( 'info' )
				/* translators: %d: number of groups */
				->message( sprintf( _n( '%d one-off event is queued more than once with the same arguments (normal in small numbers).', '%d one-off events are queued more than once with the same arguments (normal in small numbers).', count( $dupes ), 'helix' ), count( $dupes ) ) );
			return $r;
		}
		$r->status( 'warn' )
			/* translators: %d: number of hooks */
			->message( sprintf( _n( '%d event is scheduled more than once with identical arguments.', '%d events are scheduled more than once with identical arguments.', $emitted, 'helix' ), $emitted ) );
		return $r;
	}

	/**
	 * Check: very frequent recurring schedules.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_frequency( ScanContext $ctx ) {
		$r         = $this->result( 'frequency' );
		$schedules = function_exists( 'wp_get_schedules' ) ? wp_get_schedules() : array();
		$frequent  = array();
		foreach ( $this->events( $ctx ) as $e ) {
			if ( '' === $e['schedule'] ) {
				continue;
			}
			$interval = $e['interval'] > 0 ? $e['interval'] : ( isset( $schedules[ $e['schedule'] ]['interval'] ) ? (int) $schedules[ $e['schedule'] ]['interval'] : 0 );
			if ( $interval <= 0 || $interval >= 5 * MINUTE_IN_SECONDS ) {
				continue;
			}
			if ( ! isset( $frequent[ $e['hook'] ] ) || $frequent[ $e['hook'] ]['interval_s'] > $interval ) {
				$frequent[ $e['hook'] ] = array(
					'hook'       => $e['hook'],
					'schedule'   => $e['schedule'],
					'interval_s' => $interval,
					'interval'   => self::human_interval( $interval ),
					'known'      => in_array( $e['hook'], self::KNOWN_FREQUENT, true ),
				);
			}
		}
		$short = array();
		foreach ( $schedules as $name => $s ) {
			if ( isset( $s['interval'] ) && (int) $s['interval'] < 5 * MINUTE_IN_SECONDS ) {
				$short[] = array(
					'name'       => (string) $name,
					'interval_s' => (int) $s['interval'],
					'display'    => isset( $s['display'] ) ? (string) $s['display'] : (string) $name,
				);
			}
		}
		$r->data(
			array(
				'frequent_events' => array_values( $frequent ),
				'short_schedules' => $short,
				'threshold_s'     => 5 * MINUTE_IN_SECONDS,
				'schedules'       => array_map(
					static function ( $name, $s ) {
						return array(
							'name'       => (string) $name,
							'interval_s' => isset( $s['interval'] ) ? (int) $s['interval'] : 0,
							'display'    => isset( $s['display'] ) ? (string) $s['display'] : (string) $name,
						);
					},
					array_keys( $schedules ),
					array_values( $schedules )
				),
			)
		);

		$emitted = 0;
		foreach ( $frequent as $f ) {
			if ( $f['known'] || $emitted >= self::FINDING_LIMIT ) {
				continue;
			}
			$owner = self::hook_owner( $f['hook'] );
			$sev   = $f['interval_s'] < MINUTE_IN_SECONDS ? 'medium' : 'low';
			$r->finding(
				$this->make(
					'frequency',
					$f['hook'],
					$sev,
					$f['interval_s'] < MINUTE_IN_SECONDS ? 'likely' : 'possible',
					/* translators: %s: hook name */
					sprintf( __( 'Very frequent scheduled event: %s', 'helix' ), $f['hook'] ),
					/* translators: 1: hook, 2: interval, 3: owner */
					sprintf( __( 'The event "%1$s" recurs every %2$s (registered by %3$s). WP-Cron cannot run tasks more often than visits arrive, and each run adds a background request and rewrites the cron option.', 'helix' ), $f['hook'], $f['interval'], null === $owner ? __( 'an unknown component', 'helix' ) : $owner['name'] ),
					array(
						'what'               => __( 'A recurring event runs more often than every 5 minutes.', 'helix' ),
						'why'                => __( 'Each cron run is a full WordPress request; very short intervals multiply server load.', 'helix' ),
						'impact'             => __( 'Higher CPU and database load, especially on shared hosting.', 'helix' ),
						'how'                => __( 'Check the owning plugin\'s settings for a sync/refresh interval and raise it, or move the task to a real server cron if it must run that often.', 'helix' ),
						'current'            => $f['interval'],
						'suggested'          => __( '5 minutes or more', 'helix' ),
						'where'              => null === $owner ? __( 'The code that schedules this hook', 'helix' ) : $owner['name'],
						'hosting_access'     => false,
						'developer_required' => false,
					),
					array(
						'hook'       => $f['hook'],
						'schedule'   => $f['schedule'],
						'interval_s' => $f['interval_s'],
					),
					null === $owner ? array() : $owner
				)
			);
			++$emitted;
		}

		if ( empty( $frequent ) ) {
			$r->status( 'pass' )->message( __( 'No recurring event runs more often than every 5 minutes.', 'helix' ) );
		} elseif ( 0 === $emitted ) {
			$r->status( 'info' )->message( __( 'Only known queue runners (such as Action Scheduler) recur more often than every 5 minutes.', 'helix' ) );
		} else {
			$r->status( 'warn' )
				/* translators: %d: number of events */
				->message( sprintf( _n( '%d event recurs more often than every 5 minutes.', '%d events recur more often than every 5 minutes.', $emitted, 'helix' ), $emitted ) );
		}
		return $r;
	}

	/**
	 * Check: events whose hook has no callback.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_orphaned( ScanContext $ctx ) {
		$r        = $this->result( 'orphaned' );
		$orphaned = array();
		foreach ( $this->events( $ctx ) as $e ) {
			if ( has_action( $e['hook'] ) ) {
				continue;
			}
			if ( ! isset( $orphaned[ $e['hook'] ] ) ) {
				$orphaned[ $e['hook'] ] = array(
					'hook'     => $e['hook'],
					'count'    => 0,
					'schedule' => '' === $e['schedule'] ? 'single' : $e['schedule'],
					'next_run' => gmdate( 'c', $e['timestamp'] ),
				);
			}
			++$orphaned[ $e['hook'] ]['count'];
		}

		$active_dirs = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			$dir                 = false !== strpos( $file, '/' ) ? strtok( $file, '/' ) : preg_replace( '/\.php$/', '', $file );
			$active_dirs[ $dir ] = true;
		}
		if ( is_multisite() ) {
			foreach ( array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) as $file ) {
				$dir                 = false !== strpos( $file, '/' ) ? strtok( $file, '/' ) : preg_replace( '/\.php$/', '', $file );
				$active_dirs[ $dir ] = true;
			}
		}
		foreach ( $orphaned as $hook => $row ) {
			$guess                             = CallbackInspector::guess_owner( $hook );
			$orphaned[ $hook ]['guess']        = null === $guess ? null : $guess['name'];
			$orphaned[ $hook ]['guess_slug']   = null === $guess ? '' : $guess['slug'];
			$orphaned[ $hook ]['owner_active'] = null === $guess ? null : isset( $active_dirs[ $guess['slug'] ] );
		}

		$r->data(
			array(
				'orphaned_hooks'  => count( $orphaned ),
				'orphaned_events' => array_sum( wp_list_pluck( $orphaned, 'count' ) ),
				'hooks'           => array_values( array_slice( $orphaned, 0, 100 ) ),
				'context'         => wp_doing_cron() ? 'cron' : ( is_admin() ? 'admin' : 'rest' ),
			)
		);
		$r->limitation( __( 'Some plugins attach cron callbacks only while cron runs or only in the admin area, so an event listed here may still work. Treat these as candidates to investigate.', 'helix' ) );

		if ( empty( $orphaned ) ) {
			$r->status( 'pass' )->message( __( 'Every scheduled event has a registered callback.', 'helix' ) );
			return $r;
		}

		$emitted = 0;
		foreach ( $orphaned as $hook => $row ) {
			if ( $emitted >= self::FINDING_LIMIT ) {
				break;
			}
			$inactive_owner = null !== $row['guess'] && false === $row['owner_active'];
			if ( $inactive_owner ) {
				/* translators: 1: hook, 2: plugin name */
				$desc = sprintf( __( 'The event "%1$s" is scheduled but nothing handles it. Its name matches the inactive plugin "%2$s", so it is probably left over from that plugin: it does nothing when it runs.', 'helix' ), $hook, $row['guess'] );
			} elseif ( null !== $row['guess'] ) {
				/* translators: 1: hook, 2: plugin name */
				$desc = sprintf( __( 'The event "%1$s" is scheduled but no callback was registered during this scan. Its name matches the active plugin "%2$s", which may only attach the callback while cron runs.', 'helix' ), $hook, $row['guess'] );
			} else {
				/* translators: %s: hook */
				$desc = sprintf( __( 'The event "%s" is scheduled but no callback was registered during this scan. It may be left over from a removed plugin or theme, or its callback may be registered only while cron runs.', 'helix' ), $hook );
			}
			$r->finding(
				$this->make(
					'orphaned',
					$hook,
					'low',
					$inactive_owner ? 'likely' : 'possible',
					/* translators: %s: hook name */
					sprintf( __( 'Scheduled event without a callback: %s', 'helix' ), $hook ),
					$desc,
					array(
						'what'               => __( 'A cron event has no function attached to it.', 'helix' ),
						'why'                => __( 'Orphaned events run without doing anything and keep the cron list growing.', 'helix' ),
						'impact'             => __( 'Wasted cron runs; if the callback should exist, the related task silently never happens.', 'helix' ),
						'how'                => $inactive_owner
							? __( 'If the plugin is no longer needed, delete it properly (its uninstall routine may remove its events) or remove the leftover event with WP Crontrol after a backup.', 'helix' )
							: __( 'Confirm whether the owning plugin still needs this event. Leftover events from removed plugins can be removed with WP Crontrol after a backup.', 'helix' ),
						'current'            => __( 'No callback', 'helix' ),
						'suggested'          => __( 'Callback registered, or event removed', 'helix' ),
						'where'              => null === $row['guess'] ? __( 'Tools › Cron Events (WP Crontrol)', 'helix' ) : $row['guess'],
						'hosting_access'     => false,
						'developer_required' => false,
					),
					array(
						'hook'         => $hook,
						'events'       => $row['count'],
						'schedule'     => $row['schedule'],
						'likely_owner' => null === $row['guess'] ? '' : $row['guess'],
						'owner_active' => $row['owner_active'],
					),
					null === $row['guess'] ? array() : array(
						'type' => 'plugin',
						'slug' => $row['guess_slug'],
					)
				)
			);
			++$emitted;
		}
		$r->status( 'warn' )
			/* translators: %d: number of hooks */
			->message( sprintf( _n( '%d scheduled hook has no registered callback.', '%d scheduled hooks have no registered callback.', count( $orphaned ), 'helix' ), count( $orphaned ) ) );
		return $r;
	}

	/**
	 * Check: events using a recurrence that is not registered.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_schedules( ScanContext $ctx ) {
		$r         = $this->result( 'schedules' );
		$schedules = function_exists( 'wp_get_schedules' ) ? wp_get_schedules() : array();
		$unknown   = array();
		foreach ( $this->events( $ctx ) as $e ) {
			if ( '' === $e['schedule'] || isset( $schedules[ $e['schedule'] ] ) ) {
				continue;
			}
			$id = $e['hook'] . '|' . $e['schedule'];
			if ( ! isset( $unknown[ $id ] ) ) {
				$unknown[ $id ] = array(
					'hook'     => $e['hook'],
					'schedule' => $e['schedule'],
					'count'    => 0,
				);
			}
			++$unknown[ $id ]['count'];
		}
		$r->data(
			array(
				'registered_schedules' => array_keys( $schedules ),
				'unknown'              => array_values( $unknown ),
			)
		);
		if ( empty( $unknown ) ) {
			$r->status( 'pass' )
				/* translators: %d: number of schedules */
				->message( sprintf( __( 'Every recurring event uses one of the %d registered schedules.', 'helix' ), count( $schedules ) ) );
			return $r;
		}
		$emitted = 0;
		foreach ( $unknown as $u ) {
			if ( $emitted >= self::FINDING_LIMIT ) {
				break;
			}
			$owner = self::hook_owner( $u['hook'] );
			if ( null === $owner ) {
				$owner = CallbackInspector::guess_owner( $u['hook'] );
			}
			$r->finding(
				$this->make(
					'schedules',
					$u['hook'] . '|' . $u['schedule'],
					'low',
					'likely',
					/* translators: 1: hook, 2: schedule name */
					sprintf( __( 'Event "%1$s" uses unregistered schedule "%2$s"', 'helix' ), $u['hook'], $u['schedule'] ),
					/* translators: 1: hook, 2: schedule name */
					sprintf( __( 'The recurring event "%1$s" uses the schedule "%2$s", which no code registers through the cron_schedules filter at the moment. When the event runs WordPress cannot reschedule it, so it runs once more and then disappears.', 'helix' ), $u['hook'], $u['schedule'] ),
					array(
						'what'               => __( 'A recurring event refers to a schedule that does not exist.', 'helix' ),
						'why'                => __( 'wp_reschedule_event() fails with "invalid_schedule" for unknown recurrences.', 'helix' ),
						'impact'             => __( 'The recurring task stops after its next run.', 'helix' ),
						'how'                => __( 'Check that the plugin registering this schedule is active and up to date; the schedule may only be registered in some contexts. A developer should register custom schedules unconditionally.', 'helix' ),
						'current'            => $u['schedule'],
						'suggested'          => __( 'A registered schedule', 'helix' ),
						'where'              => null === $owner ? __( 'The code that schedules this hook', 'helix' ) : $owner['name'],
						'hosting_access'     => false,
						'developer_required' => true,
					),
					$u,
					null === $owner ? array() : $owner
				)
			);
			++$emitted;
		}
		$r->status( 'warn' )
			/* translators: %d: number of events */
			->message( sprintf( _n( '%d recurring event uses a schedule that is not registered.', '%d recurring events use schedules that are not registered.', count( $unknown ), 'helix' ), count( $unknown ) ) );
		return $r;
	}

	/**
	 * Check: WP-Cron constants and lock.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_config( ScanContext $ctx ) {
		$r         = $this->result( 'config' );
		$disabled  = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$alternate = defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON;
		$lock_to   = defined( 'WP_CRON_LOCK_TIMEOUT' ) ? (int) WP_CRON_LOCK_TIMEOUT : 60;
		$doing     = get_transient( 'doing_cron' );
		$lock_age  = false !== $doing && (float) $doing > 0 ? max( 0, (int) round( microtime( true ) - (float) $doing ) ) : null;
		$blocked   = defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL;

		$r->data(
			array(
				'DISABLE_WP_CRON'        => $disabled,
				'ALTERNATE_WP_CRON'      => $alternate,
				'WP_CRON_LOCK_TIMEOUT'   => $lock_to,
				'lock_present'           => null !== $lock_age,
				'lock_age_s'             => $lock_age,
				'wp_http_block_external' => $blocked,
				'doing_cron_now'         => wp_doing_cron(),
				'cron_url'               => (string) wp_parse_url( site_url( 'wp-cron.php' ), PHP_URL_PATH ),
			)
		);

		if ( $disabled ) {
			$r->status( 'info' )
				->message( __( 'DISABLE_WP_CRON is set: events run only when a server cron job (or WP-CLI) triggers them.', 'helix' ) )
				->limitation( __( 'Whether a real server cron job exists cannot be detected from inside WordPress. The "Missed events" check is the best indicator.', 'helix' ) );
			return $r;
		}
		if ( $alternate ) {
			$r->status( 'info' )
				->message( __( 'ALTERNATE_WP_CRON is set: cron is triggered by redirecting a visitor request instead of a background loopback. This is a workaround for hosts that block loopback requests and adds a redirect to some page views.', 'helix' ) );
			return $r;
		}
		if ( $lock_to > 10 * MINUTE_IN_SECONDS ) {
			$r->status( 'warn' )
				/* translators: %d: seconds */
				->message( sprintf( __( 'WP_CRON_LOCK_TIMEOUT is %d seconds; a crashed cron run blocks the next one for that long.', 'helix' ), $lock_to ) )
				->finding(
					$this->make(
						'config',
						'lock_timeout',
						'low',
						'confirmed',
						__( 'WP-Cron lock timeout is very long', 'helix' ),
						/* translators: %d: seconds */
						sprintf( __( 'WP_CRON_LOCK_TIMEOUT is set to %d seconds. If a cron run dies, no other run can start until the lock expires, so events are delayed.', 'helix' ), $lock_to ),
						array(
							'what'               => __( 'The cron lock timeout is longer than 10 minutes.', 'helix' ),
							'why'                => __( 'The lock prevents overlapping cron runs; a long timeout delays recovery after a failed run.', 'helix' ),
							'impact'             => __( 'Scheduled tasks can be delayed by the full timeout.', 'helix' ),
							'how'                => __( 'Remove the constant or lower it in wp-config.php unless a long-running task needs it.', 'helix' ),
							'current'            => (string) $lock_to,
							'suggested'          => '60',
							'where'              => 'wp-config.php',
							'hosting_access'     => true,
							'developer_required' => false,
						),
						array( 'WP_CRON_LOCK_TIMEOUT' => $lock_to )
					)
				);
			return $r;
		}
		$msg = __( 'WP-Cron runs on page visits (default configuration).', 'helix' );
		if ( null !== $lock_age && $lock_age <= $lock_to ) {
			$msg .= ' ' . __( 'A cron run is in progress.', 'helix' );
		}
		$r->status( 'pass' )->message( $msg );
		return $r;
	}

	/**
	 * Check: wp-cron.php is reachable over HTTP.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_loopback( ScanContext $ctx ) {
		$r        = $this->result( 'loopback' );
		$url      = site_url( 'wp-cron.php' );
		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$local    = Environment::is_local();
		// A POST with a body makes wp-cron.php exit immediately: proves reachability, runs no event.
		$res  = $ctx->http()->loopback_request(
			$url,
			array(
				'method'      => 'POST',
				'body'        => array( 'helix_probe' => '1' ),
				'timeout'     => 8,
				'redirection' => 0,
			)
		);
		$code = (int) $res['code'];
		$r->data(
			array(
				'url'      => (string) wp_parse_url( $url, PHP_URL_PATH ),
				'method'   => 'POST (probe, no events run)',
				'code'     => $code,
				'time_ms'  => $res['time_ms'],
				'error'    => (string) $res['error'],
				'body_len' => strlen( (string) $res['body'] ),
			)
		);
		$r->limitation( __( 'The probe confirms wp-cron.php answers HTTP requests from the server itself. It does not run events, so it cannot prove that events complete without errors.', 'helix' ) );

		if ( '' === $res['error'] && $code >= 200 && $code < 300 ) {
			$r->status( 'pass' )
				/* translators: 1: HTTP code, 2: time in ms */
				->message( sprintf( __( 'wp-cron.php is reachable by loopback (HTTP %1$d in %2$s ms).', 'helix' ), $code, number_format_i18n( (float) $res['time_ms'] ) ) );
			return $r;
		}

		if ( '' !== $res['error'] ) {
			$key = 'unreachable';
			/* translators: %s: error */
			$desc = sprintf( __( 'The server could not reach its own wp-cron.php: %s. WordPress triggers cron with exactly this kind of loopback request, so events only run if a server cron job exists.', 'helix' ), $res['error'] );
			$sev  = 'medium';
			$conf = 'likely';
		} elseif ( 401 === $code || 403 === $code ) {
			$key = 'blocked';
			/* translators: %d: HTTP code */
			$desc = sprintf( __( 'wp-cron.php answered HTTP %d to a loopback request. Password protection, a firewall or a security plugin is blocking it, which stops WP-Cron from spawning.', 'helix' ), $code );
			$sev  = 'medium';
			$conf = 'likely';
		} elseif ( 404 === $code ) {
			$key  = 'missing';
			$desc = __( 'wp-cron.php returned HTTP 404. The file may be missing or a rewrite rule may hide it.', 'helix' );
			$sev  = 'high';
			$conf = 'likely';
		} elseif ( $code >= 300 && $code < 400 ) {
			$key = 'redirect';
			/* translators: %d: HTTP code */
			$desc = sprintf( __( 'wp-cron.php answered with a redirect (HTTP %d). WordPress does not follow redirects when spawning cron, so events may not be triggered.', 'helix' ), $code );
			$sev  = 'low';
			$conf = 'possible';
		} else {
			$key = 'error';
			/* translators: %d: HTTP code */
			$desc = sprintf( __( 'wp-cron.php answered HTTP %d to a loopback request.', 'helix' ), $code );
			$sev  = 'medium';
			$conf = 'likely';
		}
		if ( $disabled ) {
			// Server cron can call wp-cron.php through CLI, so HTTP reachability matters less.
			$sev  = 'low';
			$conf = 'possible';
		}
		if ( $local && 'missing' !== $key ) {
			$sev = 'low';
		}
		$title = __( 'wp-cron.php cannot be reached by loopback', 'helix' );
		$r->status( 'fail' )
			->message( $title . ( '' !== $res['error'] ? ' (' . $res['error'] . ')' : ' (HTTP ' . $code . ')' ) )
			->finding(
				$this->make(
					'loopback',
					$key,
					$sev,
					$conf,
					$title,
					$desc,
					array(
						'what'               => __( 'The site cannot call its own wp-cron.php.', 'helix' ),
						'why'                => __( 'WP-Cron starts by sending a background HTTP request to wp-cron.php on every eligible page load.', 'helix' ),
						'impact'             => __( 'Scheduled posts, update checks, backups and plugin tasks do not run.', 'helix' ),
						'how'                => __( 'Allow requests from the server\'s own IP to wp-cron.php (firewall, HTTP authentication, security plugin), check that the site\'s domain resolves on the server, or set DISABLE_WP_CRON and add a real server cron job.', 'helix' ),
						'current'            => '' !== $res['error'] ? (string) $res['error'] : 'HTTP ' . $code,
						'suggested'          => 'HTTP 200',
						'where'              => __( 'Server / firewall configuration or security plugin', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array(
						'code'            => $code,
						'error'           => (string) $res['error'],
						'disable_wp_cron' => $disabled,
					),
					array(
						'type' => 'core',
						'slug' => 'wp-cron',
					)
				)
			);
		return $r;
	}
}
