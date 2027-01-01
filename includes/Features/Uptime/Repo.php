<?php
/**
 * Storage for monitors, checks, hourly roll-ups and incidents.
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Tables: hlx_uptime_monitors, hlx_uptime_checks (raw, 48 h), hlx_uptime_hourly (90 days),
 * hlx_uptime_incidents (kept 400 days).
 */
final class Repo {

	/**
	 * Raw check retention (hours).
	 */
	const RAW_HOURS = 48;

	/**
	 * Hourly roll-up retention (days).
	 */
	const HOURLY_DAYS = 92;

	/**
	 * Incident retention (days).
	 */
	const INCIDENT_DAYS = 400;

	/**
	 * Most monitors one site handles.
	 */
	const MAX_MONITORS = 250;

	/**
	 * Table name.
	 *
	 * @param string $name monitors|checks|hourly|incidents.
	 * @return string
	 */
	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hlx_uptime_' . $name;
	}

	/**
	 * Whether tables exist (cached per request).
	 *
	 * @return bool
	 */
	public static function ready() {
		static $ready = null;
		if ( null === $ready ) {
			global $wpdb;
			$table = self::t( 'monitors' );
			$ready = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}
		return $ready;
	}

	/**
	 * Now (UTC MySQL).
	 *
	 * @param int|null $ts Timestamp.
	 * @return string
	 */
	public static function now( $ts = null ) {
		return gmdate( 'Y-m-d H:i:s', null === $ts ? time() : (int) $ts );
	}

	/**
	 * MySQL UTC to unix (0 when empty).
	 *
	 * @param string|null $mysql Datetime.
	 * @return int
	 */
	public static function ts( $mysql ) {
		if ( empty( $mysql ) || '0000-00-00 00:00:00' === $mysql ) {
			return 0;
		}
		return (int) strtotime( $mysql . ' UTC' );
	}

	/**
	 * ISO 8601 or null.
	 *
	 * @param string|null $mysql Datetime.
	 * @return string|null
	 */
	public static function iso( $mysql ) {
		$ts = self::ts( $mysql );
		return $ts ? gmdate( 'c', $ts ) : null;
	}

	/**
	 * URL hash.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function url_hash( $url ) {
		return md5( strtolower( untrailingslashit( (string) $url ) ) );
	}

	/* ---------------------------------------------------------------- monitors */

	/**
	 * One monitor.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function monitor( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'monitors' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * All monitors (ordered by status then name).
	 *
	 * @param array $args source, enabled, public.
	 * @return array
	 */
	public static function monitors( array $args = array() ) {
		global $wpdb;
		$where  = array( '1=1' );
		$params = array();
		if ( ! empty( $args['source'] ) ) {
			$where[]  = 'source = %s';
			$params[] = (string) $args['source'];
		}
		if ( isset( $args['enabled'] ) ) {
			$where[]  = 'enabled = %d';
			$params[] = $args['enabled'] ? 1 : 0;
		}
		if ( ! empty( $args['public'] ) ) {
			$where[] = 'is_public = 1';
		}
		$sql = 'SELECT * FROM ' . self::t( 'monitors' ) . ' WHERE ' . implode( ' AND ', $where ) . " ORDER BY FIELD(status,'down','pending','up','paused'), name ASC LIMIT " . (int) self::MAX_MONITORS;
		$rows = $params ? $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count monitors.
	 *
	 * @return int
	 */
	public static function count_monitors() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::t( 'monitors' ) );
	}

	/**
	 * Find by source + url.
	 *
	 * @param string $source Source.
	 * @param string $url    URL.
	 * @return array|null
	 */
	public static function find_url( $source, $url ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'monitors' ) . ' WHERE source = %s AND url_hash = %s LIMIT 1', (string) $source, self::url_hash( $url ) ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Find by a source-specific external id column.
	 *
	 * @param string $column hub_site_id|robot_id.
	 * @param int    $value  Value.
	 * @return array|null
	 */
	public static function find_by( $column, $value ) {
		global $wpdb;
		if ( ! in_array( $column, array( 'hub_site_id', 'robot_id' ), true ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'monitors' ) . " WHERE {$column} = %d LIMIT 1", (int) $value ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Insert a monitor.
	 *
	 * @param array $data Data.
	 * @return int
	 */
	public static function insert_monitor( array $data ) {
		global $wpdb;
		if ( self::count_monitors() >= self::MAX_MONITORS ) {
			return 0;
		}
		$now  = self::now();
		$data = array_merge(
			array(
				'source'        => 'url',
				'hub_site_id'   => 0,
				'robot_id'      => 0,
				'name'          => '',
				'url'           => '',
				'interval_min'  => 5,
				'keyword'       => '',
				'keyword_mode'  => 'none',
				'enabled'       => 1,
				'is_public'     => 0,
				'public_label'  => '',
				'status'        => 'pending',
				'next_check_at' => $now,
				'created_at'    => $now,
				'updated_at'    => $now,
			),
			$data
		);
		$data['url_hash'] = self::url_hash( $data['url'] );
		$ok               = $wpdb->insert( self::t( 'monitors' ), $data );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update a monitor.
	 *
	 * @param int   $id   Id.
	 * @param array $data Data.
	 * @return bool
	 */
	public static function update_monitor( $id, array $data ) {
		global $wpdb;
		if ( isset( $data['url'] ) ) {
			$data['url_hash'] = self::url_hash( $data['url'] );
		}
		$data['updated_at'] = self::now();
		return false !== $wpdb->update( self::t( 'monitors' ), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * Delete a monitor and all its data.
	 *
	 * @param int $id Id.
	 * @return void
	 */
	public static function delete_monitor( $id ) {
		global $wpdb;
		$id = (int) $id;
		$wpdb->delete( self::t( 'monitors' ), array( 'id' => $id ) );
		$wpdb->delete( self::t( 'checks' ), array( 'monitor_id' => $id ) );
		$wpdb->delete( self::t( 'hourly' ), array( 'monitor_id' => $id ) );
		$wpdb->delete( self::t( 'incidents' ), array( 'monitor_id' => $id ) );
	}

	/**
	 * Monitors due for a check (own checks only: hub + url sources).
	 *
	 * @param int      $limit   Limit.
	 * @param string[] $sources Sources to check (hub, url).
	 * @return array
	 */
	public static function due( $limit, array $sources = array( 'hub', 'url' ) ) {
		global $wpdb;
		$in = self::sources_in( $sources );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::t( 'monitors' ) . ' WHERE enabled = 1 AND source IN (' . $in . ') AND ( next_check_at IS NULL OR next_check_at <= %s ) ORDER BY next_check_at ASC LIMIT %d',
				self::now(),
				max( 1, (int) $limit )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Monitors whose certificate should be checked again.
	 *
	 * @param int      $limit   Limit.
	 * @param string[] $sources Sources.
	 * @return array
	 */
	public static function ssl_due( $limit, array $sources = array( 'hub', 'url' ) ) {
		global $wpdb;
		$in = self::sources_in( $sources );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::t( 'monitors' ) . ' WHERE enabled = 1 AND source IN (' . $in . ') AND url LIKE %s AND ( ssl_checked_at IS NULL OR ssl_checked_at <= %s ) ORDER BY ssl_checked_at ASC LIMIT %d',
				'https://%',
				self::now( time() - 6 * HOUR_IN_SECONDS ),
				max( 1, (int) $limit )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Safe IN() list of known sources.
	 *
	 * @param string[] $sources Sources.
	 * @return string
	 */
	private static function sources_in( array $sources ) {
		$sources = array_values( array_intersect( array( 'hub', 'url' ), $sources ) );
		return $sources ? "'" . implode( "','", $sources ) . "'" : "''";
	}

	/* ------------------------------------------------------------------ checks */

	/**
	 * Record a check (raw row + hourly roll-up).
	 *
	 * @param int    $monitor_id Monitor.
	 * @param int    $at         Unix time.
	 * @param bool   $ok         Up.
	 * @param int    $code       HTTP code.
	 * @param int    $ms         Response time.
	 * @param string $cause      Cause.
	 * @return void
	 */
	public static function add_check( $monitor_id, $at, $ok, $code, $ms, $cause ) {
		global $wpdb;
		$wpdb->insert(
			self::t( 'checks' ),
			array(
				'monitor_id' => (int) $monitor_id,
				'checked_at' => self::now( $at ),
				'ok'         => $ok ? 1 : 0,
				'code'       => max( 0, min( 999, (int) $code ) ),
				'ms'         => max( 0, (int) $ms ),
				'cause'      => substr( (string) $cause, 0, 20 ),
			),
			array( '%d', '%s', '%d', '%d', '%d', '%s' )
		);
		$hour = gmdate( 'Y-m-d H:00:00', (int) $at );
		$ms   = $ok ? max( 0, (int) $ms ) : 0;
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . self::t( 'hourly' ) . ' (monitor_id, hour, checks, up, ms_sum, ms_count, ms_max) VALUES (%d, %s, 1, %d, %d, %d, %d)
				ON DUPLICATE KEY UPDATE checks = checks + 1, up = up + VALUES(up), ms_sum = ms_sum + VALUES(ms_sum), ms_count = ms_count + VALUES(ms_count), ms_max = GREATEST(ms_max, VALUES(ms_max))',
				(int) $monitor_id,
				$hour,
				$ok ? 1 : 0,
				$ms,
				$ok ? 1 : 0,
				$ms
			)
		);
	}

	/**
	 * Recent raw checks.
	 *
	 * @param int $monitor_id Monitor.
	 * @param int $limit      Limit.
	 * @return array
	 */
	public static function recent_checks( $monitor_id, $limit = 30 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT checked_at, ok, code, ms, cause FROM ' . self::t( 'checks' ) . ' WHERE monitor_id = %d ORDER BY checked_at DESC LIMIT %d', (int) $monitor_id, (int) $limit ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'at'    => self::iso( $r['checked_at'] ),
				'ok'    => (bool) $r['ok'],
				'code'  => (int) $r['code'],
				'ms'    => (int) $r['ms'],
				'cause' => (string) $r['cause'],
			);
		}
		return $out;
	}

	/**
	 * Response-time series: hourly points (24h, 7d) or daily points (30d, 90d).
	 *
	 * @param int    $monitor_id Monitor.
	 * @param string $range      24h|7d|30d|90d.
	 * @return array [ { at, avg_ms, max_ms, checks, up } ]
	 */
	public static function series( $monitor_id, $range ) {
		global $wpdb;
		$days  = array(
			'24h' => 1,
			'7d'  => 7,
			'30d' => 30,
			'90d' => 90,
		);
		$d     = isset( $days[ $range ] ) ? $days[ $range ] : 1;
		$since = gmdate( 'Y-m-d H:00:00', time() - $d * DAY_IN_SECONDS );
		$table = self::t( 'hourly' );
		if ( $d <= 7 ) {
			$sql = $wpdb->prepare( "SELECT hour AS bucket, checks, up, ms_sum, ms_count, ms_max FROM {$table} WHERE monitor_id = %d AND hour >= %s ORDER BY hour ASC", (int) $monitor_id, $since );
		} else {
			$sql = $wpdb->prepare( "SELECT DATE(hour) AS bucket, SUM(checks) AS checks, SUM(up) AS up, SUM(ms_sum) AS ms_sum, SUM(ms_count) AS ms_count, MAX(ms_max) AS ms_max FROM {$table} WHERE monitor_id = %d AND hour >= %s GROUP BY DATE(hour) ORDER BY bucket ASC", (int) $monitor_id, $since );
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$bucket = strlen( (string) $r['bucket'] ) <= 10 ? $r['bucket'] . ' 00:00:00' : $r['bucket'];
			$out[]  = array(
				'at'     => self::iso( $bucket ),
				'avg_ms' => (int) $r['ms_count'] > 0 ? (int) round( (int) $r['ms_sum'] / (int) $r['ms_count'] ) : null,
				'max_ms' => (int) $r['ms_max'],
				'checks' => (int) $r['checks'],
				'up'     => (int) $r['up'],
			);
		}
		return $out;
	}

	/**
	 * Average response time over the last N hours (successful checks only).
	 *
	 * @param int $monitor_id Monitor.
	 * @param int $hours      Hours.
	 * @return array avg (int|null), checks (int)
	 */
	public static function avg_ms( $monitor_id, $hours = 24 ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT SUM(ms_sum) AS s, SUM(ms_count) AS c, SUM(checks) AS n FROM ' . self::t( 'hourly' ) . ' WHERE monitor_id = %d AND hour >= %s', (int) $monitor_id, gmdate( 'Y-m-d H:00:00', time() - (int) $hours * HOUR_IN_SECONDS ) ), ARRAY_A );
		$c   = $row ? (int) $row['c'] : 0;
		return array(
			'avg'    => $c > 0 ? (int) round( (int) $row['s'] / $c ) : null,
			'checks' => $row ? (int) $row['n'] : 0,
		);
	}

	/**
	 * Hourly averages for a sparkline (last 24 h).
	 *
	 * @param int[] $ids Monitor ids.
	 * @return array id => int[]
	 */
	public static function sparklines( array $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', $ids );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT monitor_id, hour, ms_sum, ms_count FROM ' . self::t( 'hourly' ) . " WHERE monitor_id IN ({$in}) AND hour >= %s ORDER BY hour ASC", gmdate( 'Y-m-d H:00:00', time() - DAY_IN_SECONDS ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			if ( (int) $r['ms_count'] > 0 ) {
				$out[ (int) $r['monitor_id'] ][] = (int) round( (int) $r['ms_sum'] / (int) $r['ms_count'] );
			}
		}
		return $out;
	}

	/* --------------------------------------------------------------- incidents */

	/**
	 * Open an incident.
	 *
	 * @param array $data Data.
	 * @return int
	 */
	public static function open_incident( array $data ) {
		global $wpdb;
		$data = array_merge(
			array(
				'monitor_id'     => 0,
				'started_at'     => self::now(),
				'ended_at'       => null,
				'duration_s'     => 0,
				'cause'          => 'error',
				'detail'         => '',
				'code'           => 0,
				'source'         => 'helix',
				'ext_id'         => '',
				'alert_state'    => 'none',
				'recovery_state' => 'none',
			),
			$data
		);
		$ok   = $wpdb->insert( self::t( 'incidents' ), $data );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update an incident.
	 *
	 * @param int   $id   Id.
	 * @param array $data Data.
	 * @return void
	 */
	public static function update_incident( $id, array $data ) {
		global $wpdb;
		$wpdb->update( self::t( 'incidents' ), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * Open incident of a monitor.
	 *
	 * @param int $monitor_id Monitor.
	 * @return array|null
	 */
	public static function open_for( $monitor_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'incidents' ) . ' WHERE monitor_id = %d AND ended_at IS NULL ORDER BY id DESC LIMIT 1', (int) $monitor_id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Incident by external id (UptimeRobot log id).
	 *
	 * @param int    $monitor_id Monitor.
	 * @param string $ext_id     External id.
	 * @return array|null
	 */
	public static function incident_by_ext( $monitor_id, $ext_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'incidents' ) . ' WHERE monitor_id = %d AND ext_id = %s LIMIT 1', (int) $monitor_id, (string) $ext_id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Close an incident.
	 *
	 * @param array $incident Incident row.
	 * @param int   $at       End time (unix).
	 * @return array Updated row.
	 */
	public static function close_incident( array $incident, $at ) {
		$start                  = self::ts( $incident['started_at'] );
		$incident['ended_at']   = self::now( $at );
		$incident['duration_s'] = max( 0, (int) $at - $start );
		self::update_incident(
			(int) $incident['id'],
			array(
				'ended_at'   => $incident['ended_at'],
				'duration_s' => $incident['duration_s'],
			)
		);
		return $incident;
	}

	/**
	 * Incidents that still need an alert (quiet hours or deferred).
	 *
	 * @return array
	 */
	public static function pending_alerts() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::t( 'incidents' ) . " WHERE alert_state = 'muted' OR recovery_state = 'muted' ORDER BY id ASC LIMIT 50", ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Incident ranges for uptime maths.
	 *
	 * @param int $monitor_id Monitor.
	 * @param int $days       Days back.
	 * @return array [ [ start, end|null ] ]
	 */
	public static function ranges( $monitor_id, $days = 90 ) {
		global $wpdb;
		$since = self::now( time() - (int) $days * DAY_IN_SECONDS );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT started_at, ended_at FROM ' . self::t( 'incidents' ) . ' WHERE monitor_id = %d AND ( ended_at IS NULL OR ended_at >= %s )', (int) $monitor_id, $since ), ARRAY_A );
		$out   = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array( self::ts( $r['started_at'] ), empty( $r['ended_at'] ) ? null : self::ts( $r['ended_at'] ) );
		}
		return $out;
	}

	/**
	 * Paged incident list.
	 *
	 * @param array $args page, per_page, monitor, state open|closed, since.
	 * @return array items, total
	 */
	public static function incidents( array $args ) {
		global $wpdb;
		$page     = max( 1, (int) ( isset( $args['page'] ) ? $args['page'] : 1 ) );
		$per_page = min( 100, max( 1, (int) ( isset( $args['per_page'] ) ? $args['per_page'] : 25 ) ) );
		$where    = array( '1=1' );
		$params   = array();
		if ( ! empty( $args['monitor'] ) ) {
			$where[]  = 'i.monitor_id = %d';
			$params[] = (int) $args['monitor'];
		}
		if ( isset( $args['state'] ) && 'open' === $args['state'] ) {
			$where[] = 'i.ended_at IS NULL';
		} elseif ( isset( $args['state'] ) && 'closed' === $args['state'] ) {
			$where[] = 'i.ended_at IS NOT NULL';
		}
		if ( ! empty( $args['cause'] ) && in_array( $args['cause'], Logic::CAUSES, true ) ) {
			$where[]  = 'i.cause = %s';
			$params[] = (string) $args['cause'];
		}
		$w     = implode( ' AND ', $where );
		$it    = self::t( 'incidents' );
		$mt    = self::t( 'monitors' );
		$count = "SELECT COUNT(*) FROM {$it} i WHERE {$w}";
		$total = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count, $params ) ) : $wpdb->get_var( $count ) );
		$sql   = "SELECT i.*, m.name AS monitor_name, m.url AS monitor_url FROM {$it} i LEFT JOIN {$mt} m ON m.id = i.monitor_id WHERE {$w} ORDER BY i.started_at DESC LIMIT %d OFFSET %d";
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A );
		$items = array();
		foreach ( (array) $rows as $r ) {
			$items[] = self::present_incident( $r );
		}
		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * Public shape of an incident.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function present_incident( array $r ) {
		$open = empty( $r['ended_at'] );
		return array(
			'id'           => (int) $r['id'],
			'monitor_id'   => (int) $r['monitor_id'],
			'monitor_name' => isset( $r['monitor_name'] ) ? (string) $r['monitor_name'] : '',
			'monitor_url'  => isset( $r['monitor_url'] ) ? (string) $r['monitor_url'] : '',
			'started_at'   => self::iso( $r['started_at'] ),
			'ended_at'     => $open ? null : self::iso( $r['ended_at'] ),
			'open'         => $open,
			'duration_s'   => $open ? max( 0, time() - self::ts( $r['started_at'] ) ) : (int) $r['duration_s'],
			'cause'        => (string) $r['cause'],
			'detail'       => (string) $r['detail'],
			'code'         => (int) $r['code'],
			'source'       => (string) $r['source'],
			'alert_state'  => (string) $r['alert_state'],
		);
	}

	/**
	 * Count open incidents.
	 *
	 * @return int
	 */
	public static function open_count() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::t( 'incidents' ) . ' WHERE ended_at IS NULL' );
	}

	/**
	 * Delete old data.
	 *
	 * @return void
	 */
	public static function prune() {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		// Raw checks grow fastest (250 monitors at 1 minute = 360,000 rows a day): delete in
		// chunks of 20,000 until nothing old is left or 20 seconds have passed.
		$deadline = microtime( true ) + 20;
		do {
			$deleted = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'checks' ) . ' WHERE checked_at < %s LIMIT 20000', self::now( time() - self::RAW_HOURS * HOUR_IN_SECONDS ) ) );
		} while ( $deleted >= 20000 && microtime( true ) < $deadline );
		$next = wp_next_scheduled( Feature::PRUNE_HOOK );
		if ( $deleted >= 20000 && ( ! $next || $next > time() + 2 * HOUR_IN_SECONDS ) ) {
			// Still behind: run one extra pass in an hour instead of waiting a day.
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, Feature::PRUNE_HOOK );
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'hourly' ) . ' WHERE hour < %s LIMIT 20000', self::now( time() - self::HOURLY_DAYS * DAY_IN_SECONDS ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'incidents' ) . ' WHERE ended_at IS NOT NULL AND ended_at < %s LIMIT 5000', self::now( time() - self::INCIDENT_DAYS * DAY_IN_SECONDS ) ) );
	}

	/* ------------------------------------------------------------ presentation */

	/**
	 * Uptime for all four windows.
	 *
	 * @param array $m Monitor row.
	 * @return array 24h, 7d, 30d, 90d => { pct, down_s, partial }
	 */
	public static function uptime_windows( array $m ) {
		$meta = self::meta( $m );
		if ( 'robot' === $m['source'] && isset( $meta['ratios'] ) && is_array( $meta['ratios'] ) ) {
			$out = array();
			foreach ( array( '24h', '7d', '30d', '90d' ) as $k ) {
				$out[ $k ] = array(
					'pct'     => isset( $meta['ratios'][ $k ] ) ? $meta['ratios'][ $k ] : null,
					'down_s'  => null,
					'partial' => false,
				);
			}
			return $out;
		}
		$ranges = self::ranges( (int) $m['id'], 90 );
		$since  = self::ts( $m['created_at'] );
		$now    = time();
		$out    = array();
		foreach ( array(
			'24h' => DAY_IN_SECONDS,
			'7d'  => 7 * DAY_IN_SECONDS,
			'30d' => 30 * DAY_IN_SECONDS,
			'90d' => 90 * DAY_IN_SECONDS,
		) as $k => $win ) {
			$u         = Logic::uptime( $ranges, $win, $now, $since );
			$out[ $k ] = array(
				'pct'     => $u['pct'],
				'down_s'  => $u['down_s'],
				'partial' => $u['partial'],
			);
		}
		return $out;
	}

	/**
	 * Decoded meta.
	 *
	 * @param array $m Row.
	 * @return array
	 */
	public static function meta( array $m ) {
		$meta = isset( $m['meta'] ) ? json_decode( (string) $m['meta'], true ) : array();
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Public shape of a monitor.
	 *
	 * @param array      $m     Row.
	 * @param array|null $spark Sparkline values.
	 * @return array
	 */
	public static function present( array $m, $spark = null ) {
		$ssl_ts = self::ts( $m['ssl_expires_at'] );
		$meta   = self::meta( $m );
		return array(
			'id'              => (int) $m['id'],
			'source'          => (string) $m['source'],
			'hub_site_id'     => (int) $m['hub_site_id'],
			'robot_id'        => (int) $m['robot_id'],
			'name'            => (string) $m['name'],
			'url'             => (string) $m['url'],
			'interval'        => (int) $m['interval_min'],
			'keyword'         => (string) $m['keyword'],
			'keyword_mode'    => (string) $m['keyword_mode'],
			'enabled'         => (bool) $m['enabled'],
			'is_public'       => (bool) $m['is_public'],
			'public_label'    => (string) $m['public_label'],
			'status'          => (bool) $m['enabled'] ? (string) $m['status'] : 'paused',
			'fail_streak'     => (int) $m['fail_streak'],
			'last_check_at'   => self::iso( $m['last_check_at'] ),
			'next_check_at'   => self::iso( $m['next_check_at'] ),
			'last_code'       => (int) $m['last_code'],
			'last_ms'         => (int) $m['last_ms'],
			'last_cause'      => (string) $m['last_cause'],
			'last_error'      => (string) $m['last_error'],
			'ssl_expires_at'  => $ssl_ts ? gmdate( 'c', $ssl_ts ) : null,
			'ssl_days'        => $ssl_ts ? (int) floor( ( $ssl_ts - time() ) / DAY_IN_SECONDS ) : null,
			'ssl_issuer'      => (string) $m['ssl_issuer'],
			'ssl_error'       => (string) $m['ssl_error'],
			'ssl_checked_at'  => self::iso( $m['ssl_checked_at'] ),
			'dns_ok'          => (bool) $m['dns_ok'],
			'uptime'          => self::uptime_windows( $m ),
			'spark'           => is_array( $spark ) ? $spark : ( isset( $meta['spark'] ) ? array_map( 'intval', (array) $meta['spark'] ) : array() ),
			'created_at'      => self::iso( $m['created_at'] ),
			'robot_interval'  => isset( $meta['interval'] ) ? (int) $meta['interval'] : null,
		);
	}
}
