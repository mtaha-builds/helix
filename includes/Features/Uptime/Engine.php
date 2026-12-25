<?php
/**
 * The monitoring loop: one WP-Cron tick per minute, time-boxed and locked.
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

defined( 'ABSPATH' ) || exit;

/**
 * Tick = sync hub sites (every 10 min) -> check due monitors in parallel batches -> SSL checks
 * (each certificate every 6 h) -> UptimeRobot sync (every 5 min) -> SSL alerts -> held alerts.
 */
final class Engine {

	/**
	 * Lock transient.
	 */
	const LOCK = 'helix_uptime_lock';

	/**
	 * State option (last hub sync, last robot sync, last tick).
	 */
	const STATE = 'helix_uptime_state';

	/**
	 * Seconds of work per tick.
	 */
	const BUDGET = 20;

	/**
	 * Parallel requests per batch.
	 */
	const BATCH = 10;

	/**
	 * State.
	 *
	 * @return array
	 */
	public static function state() {
		$s = get_option( self::STATE, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Save state keys.
	 *
	 * @param array $patch Patch.
	 * @return void
	 */
	private static function save_state( array $patch ) {
		update_option( self::STATE, array_merge( self::state(), $patch ), false );
	}

	/**
	 * Cron tick.
	 *
	 * @param Feature $feature Feature.
	 * @return array summary
	 */
	public static function tick( Feature $feature ) {
		if ( ! Repo::ready() || get_transient( self::LOCK ) ) {
			return array( 'skipped' => 'locked' );
		}
		set_transient( self::LOCK, 1, 90 );
		$s        = $feature->settings();
		$deadline = microtime( true ) + self::BUDGET;
		$out      = array(
			'checked' => 0,
			'ssl'     => 0,
			'robot'   => null,
		);
		try {
			$state = self::state();
			if ( ! empty( $s['hub_monitoring'] ) && ( empty( $state['hub_sync'] ) || time() - (int) $state['hub_sync'] > 600 ) ) {
				self::sync_hub( $s );
			}
			$sources = ! empty( $s['hub_monitoring'] ) ? array( 'hub', 'url' ) : array( 'url' );
			if ( ! empty( $s['hub_monitoring'] ) || Repo::monitors( array( 'source' => 'url' ) ) ) {
				while ( microtime( true ) < $deadline - 12 ) {
					$due = Repo::due( self::BATCH, $sources );
					if ( ! $due ) {
						break;
					}
					$out['checked'] += self::run_batch( $due, $s );
				}
				foreach ( Repo::ssl_due( 3, $sources ) as $m ) {
					if ( microtime( true ) >= $deadline - 9 ) {
						break;
					}
					self::check_ssl( $m );
					++$out['ssl'];
				}
			}
			if ( ! empty( $s['robot_enabled'] ) && ( empty( $state['robot_sync'] ) || time() - (int) $state['robot_sync'] >= 300 ) && microtime( true ) < $deadline - 5 ) {
				self::save_state( array( 'robot_sync' => time() ) );
				$out['robot'] = self::sync_robot( $s );
			}
			self::ssl_alerts( $s );
			Alerts::flush_muted( $s );
			self::save_state( array( 'tick' => time() ) );
		} finally {
			delete_transient( self::LOCK );
		}
		return $out;
	}

	/**
	 * Mirror the Hub's connected sites as monitors (adds new, removes unpaired).
	 *
	 * @param array $s Settings.
	 * @return array added, removed, total
	 */
	public static function sync_hub( array $s ) {
		$added   = 0;
		$removed = 0;
		$sites   = self::hub_sites();
		self::save_state( array( 'hub_sync' => time() ) );
		if ( null === $sites ) {
			return array(
				'added'   => 0,
				'removed' => 0,
				'total'   => 0,
				'hub'     => false,
			);
		}
		$ids = array();
		foreach ( $sites as $site ) {
			$ids[] = (int) $site['id'];
			$m     = Repo::find_by( 'hub_site_id', (int) $site['id'] );
			if ( $m ) {
				if ( $m['url'] !== $site['url'] || ( '' === (string) $m['name'] && '' !== (string) $site['name'] ) ) {
					Repo::update_monitor(
						(int) $m['id'],
						array(
							'url'  => (string) $site['url'],
							'name' => '' !== (string) $m['name'] ? (string) $m['name'] : (string) $site['name'],
						)
					);
				}
				continue;
			}
			if ( Repo::insert_monitor(
				array(
					'source'       => 'hub',
					'hub_site_id'  => (int) $site['id'],
					'name'         => Logic::clip( (string) $site['name'], 190 ),
					'url'          => (string) $site['url'],
					'interval_min' => (int) $s['default_interval'],
				)
			) ) {
				++$added;
			}
		}
		foreach ( Repo::monitors( array( 'source' => 'hub' ) ) as $m ) {
			if ( ! in_array( (int) $m['hub_site_id'], $ids, true ) ) {
				Repo::delete_monitor( (int) $m['id'] );
				++$removed;
			}
		}
		return array(
			'added'   => $added,
			'removed' => $removed,
			'total'   => count( $ids ),
			'hub'     => true,
		);
	}

	/**
	 * Connected Hub sites (id, url, name), or null when the Hub feature is not available.
	 *
	 * @return array|null
	 */
	public static function hub_sites() {
		global $wpdb;
		$table = $wpdb->prefix . 'hlx_hub_sites';
		/**
		 * Filter the sites the uptime monitor watches in Hub mode (lets the Hub feature provide
		 * its list without a direct table read; see CORE_CHANGES.md).
		 *
		 * @param array|null $sites [ [ id, url, name ] ] or null to read the Hub table.
		 */
		$sites = apply_filters( 'helix_uptime_hub_sites', null );
		if ( is_array( $sites ) ) {
			return $sites;
		}
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return null;
		}
		$rows = $wpdb->get_results( "SELECT id, url, name FROM {$table} WHERE status <> 'revoked' ORDER BY name ASC LIMIT 250", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$url = esc_url_raw( (string) $r['url'] );
			if ( '' === $url ) {
				continue;
			}
			$out[] = array(
				'id'   => (int) $r['id'],
				'url'  => trailingslashit( $url ),
				'name' => (string) $r['name'],
			);
		}
		return $out;
	}

	/**
	 * Check a batch of monitors and apply the results.
	 *
	 * @param array $monitors Rows.
	 * @param array $s        Settings.
	 * @return int Checked.
	 */
	public static function run_batch( array $monitors, array $s ) {
		// Claim the batch first so an overlapping run never checks the same monitor twice.
		foreach ( $monitors as $m ) {
			Repo::update_monitor( (int) $m['id'], array( 'next_check_at' => Repo::now( time() + max( 1, (int) $m['interval_min'] ) * 60 ) ) );
		}
		$results = Checker::probe_many( $monitors, (int) $s['timeout'] );
		foreach ( $monitors as $m ) {
			$id = (int) $m['id'];
			if ( isset( $results[ $id ] ) ) {
				self::apply( $m, $results[ $id ], $s );
			}
		}
		return count( $monitors );
	}

	/**
	 * Apply one check result: store, move the state machine, open/close incidents, alert.
	 *
	 * @param array $m Monitor row.
	 * @param array $r Result.
	 * @param array $s Settings.
	 * @return array Updated monitor row.
	 */
	public static function apply( array $m, array $r, array $s ) {
		$at = (int) $r['at'];
		Repo::add_check( (int) $m['id'], $at, (bool) $r['ok'], (int) $r['code'], (int) $r['ms'], (string) $r['cause'] );
		$t      = Logic::transition(
			array(
				'status'          => (string) $m['status'],
				'fail_streak'     => (int) $m['fail_streak'],
				'fail_started_at' => Repo::ts( $m['fail_started_at'] ),
			),
			(bool) $r['ok'],
			$at,
			(int) $s['fail_threshold']
		);
		$update = array(
			'status'          => $t['status'],
			'fail_streak'     => $t['fail_streak'],
			'fail_started_at' => $t['fail_started_at'] ? Repo::now( $t['fail_started_at'] ) : null,
			'last_check_at'   => Repo::now( $at ),
			'last_code'       => (int) $r['code'],
			'last_ms'         => (int) $r['ms'],
			'last_cause'      => substr( (string) $r['cause'], 0, 20 ),
			'last_error'      => $r['ok'] ? '' : substr( (string) $r['detail'], 0, 255 ),
			'dns_ok'          => ! empty( $r['dns_ok'] ) ? 1 : 0,
		);
		Repo::update_monitor( (int) $m['id'], $update );
		$m = array_merge( $m, $update );

		if ( $t['open'] && ! Repo::open_for( (int) $m['id'] ) ) {
			$iid      = Repo::open_incident(
				array(
					'monitor_id' => (int) $m['id'],
					'started_at' => Repo::now( $t['started_at'] ),
					'cause'      => (string) $r['cause'],
					'detail'     => substr( (string) $r['detail'], 0, 255 ),
					'code'       => (int) $r['code'],
					'source'     => 'helix',
				)
			);
			$incident = $iid ? Repo::open_for( (int) $m['id'] ) : null;
			if ( $incident ) {
				$state = Alerts::down( $m, $incident, $s );
				Repo::update_incident( $iid, array( 'alert_state' => $state ) );
			}
		} elseif ( $t['close'] ) {
			$incident = Repo::open_for( (int) $m['id'] );
			if ( $incident ) {
				$incident = Repo::close_incident( $incident, $at );
				$state    = Alerts::up( $m, $incident, $s );
				Repo::update_incident( (int) $incident['id'], array( 'recovery_state' => $state ) );
			}
		}
		return $m;
	}

	/**
	 * Check one certificate and store it.
	 *
	 * @param array $m Monitor.
	 * @return array Certificate.
	 */
	public static function check_ssl( array $m ) {
		$cert   = Checker::certificate( (string) $m['url'] );
		$update = array(
			'ssl_checked_at' => Repo::now(),
			'ssl_error'      => $cert['ok'] ? ( false === $cert['names_match'] ? 'name_mismatch' : '' ) : substr( (string) $cert['error'], 0, 190 ),
		);
		if ( $cert['ok'] && $cert['expires'] > 0 ) {
			$old                      = Repo::ts( $m['ssl_expires_at'] );
			$update['ssl_expires_at'] = Repo::now( $cert['expires'] );
			$update['ssl_issuer']     = substr( (string) $cert['issuer'], 0, 190 );
			if ( $old && $cert['expires'] > $old + DAY_IN_SECONDS ) {
				// Renewed: start the alert steps again.
				$update['ssl_alerted'] = 0;
			}
		}
		Repo::update_monitor( (int) $m['id'], $update );
		return $cert;
	}

	/**
	 * SSL expiry alerts (14/7/3/1 days; first step from the setting).
	 *
	 * @param array $s Settings.
	 * @return void
	 */
	public static function ssl_alerts( array $s ) {
		foreach ( Repo::monitors( array( 'enabled' => true ) ) as $m ) {
			if ( 'hub' === $m['source'] && empty( $s['hub_monitoring'] ) ) {
				// Paused with Hub mode: its certificate date is no longer refreshed.
				continue;
			}
			$exp = Repo::ts( $m['ssl_expires_at'] );
			if ( ! $exp ) {
				continue;
			}
			$days = (int) floor( ( $exp - time() ) / DAY_IN_SECONDS );
			$step = Logic::ssl_step( $days, (int) $m['ssl_alerted'], (int) $s['ssl_warn_days'] );
			if ( $step && Alerts::ssl( $m, $days, $s ) ) {
				Repo::update_monitor( (int) $m['id'], array( 'ssl_alerted' => $step ) );
			}
		}
	}

	/**
	 * UptimeRobot sync + alerts for changes it found.
	 *
	 * @param array $s Settings.
	 * @return array|\WP_Error
	 */
	public static function sync_robot( array $s ) {
		$res = Robot::sync( $s );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		foreach ( $res['changes'] as $change ) {
			list( $mid, $iid, $kind ) = $change;
			$m = Repo::monitor( (int) $mid );
			if ( ! $m ) {
				continue;
			}
			global $wpdb;
			$inc = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Repo::t( 'incidents' ) . ' WHERE id = %d', (int) $iid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $inc ) {
				continue;
			}
			if ( 'down' === $kind ) {
				Repo::update_incident( (int) $iid, array( 'alert_state' => Alerts::down( $m, $inc, $s ) ) );
			} elseif ( 'up' === $kind && 'none' !== (string) $inc['alert_state'] ) {
				Repo::update_incident( (int) $iid, array( 'recovery_state' => Alerts::up( $m, $inc, $s ) ) );
			}
		}
		return $res;
	}

	/**
	 * Check one monitor right now (REST "Check now").
	 *
	 * @param array $m Monitor.
	 * @param array $s Settings.
	 * @return array Updated monitor.
	 */
	public static function check_now( array $m, array $s ) {
		Repo::update_monitor( (int) $m['id'], array( 'next_check_at' => Repo::now( time() + max( 1, (int) $m['interval_min'] ) * 60 ) ) );
		$results = Checker::probe_many( array( $m ), (int) $s['timeout'] );
		$m       = self::apply( $m, $results[ (int) $m['id'] ], $s );
		if ( 0 === strpos( (string) $m['url'], 'https://' ) ) {
			self::check_ssl( $m );
		}
		return Repo::monitor( (int) $m['id'] );
	}
}
