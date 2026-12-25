<?php
/**
 * Storage for templates, report history, channels, deliveries and schedules.
 *
 * @package Helix
 */

namespace Helix\Features\Agency;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- table names come from self::t(); values are prepared.

/**
 * Thin data layer over the hlx_agency_* tables.
 */
final class Repo {

	/**
	 * Max delivery rows kept.
	 */
	const MAX_DELIVERIES = 2000;

	/**
	 * Max report history rows kept.
	 */
	const MAX_REPORTS = 500;

	/**
	 * Table name.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hlx_agency_' . $name;
	}

	/**
	 * Whether the tables exist (feature schema installed).
	 *
	 * @return bool
	 */
	public static function ready() {
		global $wpdb;
		static $ready = null;
		if ( null === $ready ) {
			$ready = self::t( 'channels' ) === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::t( 'channels' ) ) ) );
		}
		return $ready;
	}

	/**
	 * UTC now.
	 *
	 * @return string
	 */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * ISO date or null.
	 *
	 * @param string|null $dt UTC datetime.
	 * @return string|null
	 */
	public static function iso( $dt ) {
		if ( empty( $dt ) || '0000-00-00 00:00:00' === $dt ) {
			return null;
		}
		return gmdate( 'c', strtotime( $dt . ' UTC' ) );
	}

	/**
	 * Paged list helper.
	 *
	 * @param string $table  Table.
	 * @param string $where  WHERE (prepared).
	 * @param int    $page   Page.
	 * @param int    $per    Per page.
	 * @param string $order  ORDER BY clause.
	 * @return array items (raw rows), total.
	 */
	private static function paged( $table, $where, $page, $per, $order = 'id DESC' ) {
		global $wpdb;
		$per   = max( 1, min( 100, (int) $per ) );
		$page  = max( 1, (int) $page );
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY {$order} LIMIT %d OFFSET %d", $per, ( $page - 1 ) * $per ), ARRAY_A );
		return array(
			'items' => (array) $rows,
			'total' => $total,
		);
	}

	// Templates.

	/**
	 * Template API shape.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function template_api( array $row ) {
		$config = json_decode( (string) $row['config'], true );
		return array(
			'id'             => (int) $row['id'],
			'name'           => (string) $row['name'],
			'config'         => is_array( $config ) ? $config : array(),
			'created_at'     => self::iso( $row['created_at'] ),
			'updated_at'     => self::iso( $row['updated_at'] ),
			'last_report_at' => self::iso( self::last_report_at( (int) $row['id'] ) ),
		);
	}

	/**
	 * Templates (all, small table).
	 *
	 * @return array
	 */
	public static function templates() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::t( 'templates' ) . ' ORDER BY updated_at DESC LIMIT 200', ARRAY_A );
		return array_map( array( __CLASS__, 'template_api' ), (array) $rows );
	}

	/**
	 * One template.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function template( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'templates' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
		return $row ? self::template_api( $row ) : null;
	}

	/**
	 * Save a template.
	 *
	 * @param int    $id     Id (0 = new).
	 * @param string $name   Name.
	 * @param array  $config Config.
	 * @return int Id.
	 */
	public static function save_template( $id, $name, array $config ) {
		global $wpdb;
		$data = array(
			'name'       => substr( $name, 0, 120 ),
			'config'     => wp_json_encode( $config ),
			'updated_at' => self::now(),
		);
		if ( $id > 0 ) {
			$wpdb->update( self::t( 'templates' ), $data, array( 'id' => (int) $id ) );
			return (int) $id;
		}
		$data['created_at'] = self::now();
		$data['created_by'] = get_current_user_id();
		$wpdb->insert( self::t( 'templates' ), $data );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Delete a template.
	 *
	 * @param int $id Id.
	 * @return bool
	 */
	public static function delete_template( $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::t( 'templates' ), array( 'id' => (int) $id ) );
	}

	// Reports history.

	/**
	 * Record a generated report.
	 *
	 * @param array  $report      Built report.
	 * @param array  $cfg         Config.
	 * @param string $format     Format.
	 * @param int    $schedule_id Schedule.
	 * @return int
	 */
	public static function log_report( array $report, array $cfg, $format, $schedule_id = 0 ) {
		global $wpdb;
		$summary = array(
			'score'    => isset( $report['meta']['score'] ) ? $report['meta']['score'] : null,
			'sections' => wp_list_pluck( $report['sections'], 'id' ),
		);
		$wpdb->insert(
			self::t( 'reports' ),
			array(
				'template_id'  => (int) $cfg['template_id'],
				'schedule_id'  => (int) $schedule_id,
				'title'        => substr( (string) $report['meta']['title'], 0, 190 ),
				'format'       => substr( (string) $format, 0, 10 ),
				'period_start' => $report['meta']['period_start'],
				'period_end'   => $report['meta']['period_end'],
				'summary'      => wp_json_encode( $summary ),
				'created_by'   => get_current_user_id(),
				'created_at'   => self::now(),
			)
		);
		$id  = (int) $wpdb->insert_id;
		$cut = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'reports' ) . ' ORDER BY id DESC LIMIT 1 OFFSET %d', self::MAX_REPORTS ) );
		if ( $cut > 0 ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'reports' ) . ' WHERE id <= %d', $cut ) );
		}
		return $id;
	}

	/**
	 * Last report time (UTC) for a template (0 = any).
	 *
	 * @param int $template_id Template.
	 * @return string|null
	 */
	public static function last_report_at( $template_id = 0 ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return null;
		}
		$t = self::t( 'reports' );
		if ( $template_id > 0 ) {
			$v = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(created_at) FROM {$t} WHERE template_id = %d", (int) $template_id ) );
		} else {
			$v = $wpdb->get_var( "SELECT MAX(created_at) FROM {$t}" );
		}
		return $v ? (string) $v : null;
	}

	/**
	 * Report history.
	 *
	 * @param int $page Page.
	 * @param int $per  Per page.
	 * @return array
	 */
	public static function reports( $page, $per ) {
		$res   = self::paged( self::t( 'reports' ), '1=1', $page, $per );
		$items = array();
		foreach ( $res['items'] as $r ) {
			$summary = json_decode( (string) $r['summary'], true );
			$user    = $r['created_by'] ? get_userdata( (int) $r['created_by'] ) : null;
			$items[] = array(
				'id'           => (int) $r['id'],
				'title'        => (string) $r['title'],
				'format'       => (string) $r['format'],
				'template_id'  => (int) $r['template_id'],
				'schedule_id'  => (int) $r['schedule_id'],
				'period_start' => self::iso( $r['period_start'] ),
				'period_end'   => self::iso( $r['period_end'] ),
				'score'        => is_array( $summary ) && isset( $summary['score'] ) ? $summary['score'] : null,
				'sections'     => is_array( $summary ) && isset( $summary['sections'] ) ? (array) $summary['sections'] : array(),
				'created_by'   => $user ? $user->display_name : ( $r['schedule_id'] ? __( 'Schedule', 'helix' ) : '' ),
				'created_at'   => self::iso( $r['created_at'] ),
			);
		}
		return array(
			'items' => $items,
			'total' => $res['total'],
		);
	}

	// Channels.

	/**
	 * Mask a secret URL: scheme + host + last 4 characters.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function mask_url( $url ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return '';
		}
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$sch  = (string) wp_parse_url( $url, PHP_URL_SCHEME );
		return ( $sch ? $sch . '://' : '' ) . $host . '/…' . substr( $url, -4 );
	}

	/**
	 * Channel API shape (secrets masked).
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function channel_api( array $row ) {
		$events = json_decode( (string) $row['events'], true );
		return array(
			'id'           => (int) $row['id'],
			'name'         => (string) $row['name'],
			'type'         => (string) $row['type'],
			'url_masked'   => self::mask_url( $row['url'] ),
			'has_secret'   => '' !== (string) $row['secret'],
			'min_severity' => (string) $row['min_severity'],
			'events'       => is_array( $events ) ? array_values( $events ) : array(),
			'rate_limit'   => (int) $row['rate_limit'],
			'enabled'      => (bool) $row['enabled'],
			'last_status'  => (string) $row['last_status'],
			'last_sent_at' => self::iso( $row['last_sent_at'] ),
			'created_at'   => self::iso( $row['created_at'] ),
			'sent_24h'     => self::count_deliveries( (int) $row['id'], 'sent', DAY_IN_SECONDS ),
			'failed_24h'   => self::count_deliveries( (int) $row['id'], 'failed', DAY_IN_SECONDS ),
		);
	}

	/**
	 * Raw channel row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function channel_row( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'channels' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * All channels (raw).
	 *
	 * @param bool $enabled_only Only enabled.
	 * @return array
	 */
	public static function channel_rows( $enabled_only = false ) {
		global $wpdb;
		$where = $enabled_only ? 'WHERE enabled = 1' : '';
		return (array) $wpdb->get_results( 'SELECT * FROM ' . self::t( 'channels' ) . " {$where} ORDER BY id ASC LIMIT 100", ARRAY_A );
	}

	/**
	 * Save a channel.
	 *
	 * @param int   $id   Id (0 = new).
	 * @param array $data Clean data.
	 * @return int
	 */
	public static function save_channel( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = self::now();
		if ( isset( $data['events'] ) && is_array( $data['events'] ) ) {
			$data['events'] = wp_json_encode( array_values( $data['events'] ) );
		}
		if ( $id > 0 ) {
			$wpdb->update( self::t( 'channels' ), $data, array( 'id' => (int) $id ) );
		} else {
			$data['created_at'] = self::now();
			$wpdb->insert( self::t( 'channels' ), $data );
			$id = (int) $wpdb->insert_id;
		}
		delete_transient( Dispatcher::CACHE );
		return (int) $id;
	}

	/**
	 * Delete a channel and its deliveries.
	 *
	 * @param int $id Id.
	 * @return bool
	 */
	public static function delete_channel( $id ) {
		global $wpdb;
		$ok = (bool) $wpdb->delete( self::t( 'channels' ), array( 'id' => (int) $id ) );
		$wpdb->delete( self::t( 'deliveries' ), array( 'channel_id' => (int) $id ) );
		delete_transient( Dispatcher::CACHE );
		return $ok;
	}

	// Deliveries.

	/**
	 * Count deliveries of a channel in a window.
	 *
	 * @param int    $channel_id Channel.
	 * @param string $status     Status ('' = sent or failed attempts).
	 * @param int    $seconds    Window.
	 * @return int
	 */
	public static function count_deliveries( $channel_id, $status, $seconds ) {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - (int) $seconds );
		$t     = self::t( 'deliveries' );
		if ( '' === $status ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE channel_id = %d AND created_at >= %s AND status IN ('sent','failed','retrying','queued')", (int) $channel_id, $since ) );
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE channel_id = %d AND created_at >= %s AND status = %s", (int) $channel_id, $since, $status ) );
	}

	/**
	 * Failed deliveries (all channels) in a window.
	 *
	 * @param int $seconds Window.
	 * @return int
	 */
	public static function failed_since( $seconds ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t( 'deliveries' ) . ' WHERE status = %s AND updated_at >= %s', 'failed', gmdate( 'Y-m-d H:i:s', time() - (int) $seconds ) ) );
	}

	/**
	 * Insert a delivery.
	 *
	 * @param array $data Data.
	 * @return int
	 */
	public static function add_delivery( array $data ) {
		global $wpdb;
		$data = array_merge(
			array(
				'created_at' => self::now(),
				'updated_at' => self::now(),
			),
			$data
		);
		$wpdb->insert( self::t( 'deliveries' ), $data );
		$id = (int) $wpdb->insert_id;
		if ( $id > 0 && 0 === $id % 50 ) {
			$cut = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'deliveries' ) . ' ORDER BY id DESC LIMIT 1 OFFSET %d', self::MAX_DELIVERIES ) );
			if ( $cut > 0 ) {
				$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::t( 'deliveries' ) . ' WHERE id <= %d', $cut ) );
			}
		}
		return $id;
	}

	/**
	 * Update a delivery.
	 *
	 * @param int   $id   Id.
	 * @param array $data Data.
	 * @return void
	 */
	public static function update_delivery( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = self::now();
		$wpdb->update( self::t( 'deliveries' ), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * Due queued/retrying deliveries.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public static function due_deliveries( $limit = 20 ) {
		global $wpdb;
		$t = self::t( 'deliveries' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status IN ('queued','retrying') AND ( next_attempt_at IS NULL OR next_attempt_at <= %s ) ORDER BY id ASC LIMIT %d", self::now(), (int) $limit ), ARRAY_A );
	}

	/**
	 * Whether anything is waiting (for re-scheduling the queue).
	 *
	 * @return string|null Earliest next attempt or null.
	 */
	public static function next_pending() {
		global $wpdb;
		$t   = self::t( 'deliveries' );
		$row = $wpdb->get_row( "SELECT COUNT(*) AS n, MIN(COALESCE(next_attempt_at, created_at)) AS at FROM {$t} WHERE status IN ('queued','retrying')", ARRAY_A );
		return $row && (int) $row['n'] > 0 ? (string) $row['at'] : null;
	}

	/**
	 * Delivery log.
	 *
	 * @param array $args channel, status, page, per_page.
	 * @return array
	 */
	public static function deliveries( array $args ) {
		global $wpdb;
		$where = array( '1=1' );
		if ( ! empty( $args['channel'] ) ) {
			$where[] = $wpdb->prepare( 'channel_id = %d', (int) $args['channel'] );
		}
		if ( ! empty( $args['schedule'] ) ) {
			$where[] = $wpdb->prepare( 'schedule_id = %d', (int) $args['schedule'] );
		}
		if ( ! empty( $args['status'] ) && in_array( $args['status'], array( 'queued', 'sent', 'failed', 'retrying', 'skipped' ), true ) ) {
			$where[] = $wpdb->prepare( 'status = %s', $args['status'] );
		}
		$res   = self::paged( self::t( 'deliveries' ), implode( ' AND ', $where ), isset( $args['page'] ) ? $args['page'] : 1, isset( $args['per_page'] ) ? $args['per_page'] : 25 );
		$names = array();
		foreach ( self::channel_rows() as $c ) {
			$names[ (int) $c['id'] ] = $c['name'];
		}
		$items = array();
		foreach ( $res['items'] as $r ) {
			$items[] = array(
				'id'            => (int) $r['id'],
				'channel_id'    => (int) $r['channel_id'],
				'channel'       => isset( $names[ (int) $r['channel_id'] ] ) ? $names[ (int) $r['channel_id'] ] : '',
				'schedule_id'   => (int) $r['schedule_id'],
				'target'        => (string) $r['target'],
				'event_type'    => (string) $r['event_type'],
				'severity'      => (string) $r['severity'],
				'title'         => (string) $r['title'],
				'status'        => (string) $r['status'],
				'attempts'      => (int) $r['attempts'],
				'response_code' => (int) $r['response_code'],
				'error'         => (string) $r['error'],
				'duration_ms'   => (int) $r['duration_ms'],
				'created_at'    => self::iso( $r['created_at'] ),
				'updated_at'    => self::iso( $r['updated_at'] ),
			);
		}
		return array(
			'items' => $items,
			'total' => $res['total'],
		);
	}

	// Schedules.

	/**
	 * Schedule API shape.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function schedule_api( array $row ) {
		$recipients = json_decode( (string) $row['recipients'], true );
		return array(
			'id'          => (int) $row['id'],
			'name'        => (string) $row['name'],
			'template_id' => (int) $row['template_id'],
			'frequency'   => (string) $row['frequency'],
			'weekday'     => (int) $row['weekday'],
			'monthday'    => (int) $row['monthday'],
			'hour'        => (int) $row['hour'],
			'target'      => (string) $row['target'],
			'recipients'  => is_array( $recipients ) ? array_values( $recipients ) : array(),
			'channel_id'  => (int) $row['channel_id'],
			'format'      => (string) $row['format'],
			'enabled'     => (bool) $row['enabled'],
			'next_run_at' => self::iso( $row['next_run_at'] ),
			'last_run_at' => self::iso( $row['last_run_at'] ),
			'last_status' => (string) $row['last_status'],
		);
	}

	/**
	 * Schedules (raw).
	 *
	 * @return array
	 */
	public static function schedule_rows() {
		global $wpdb;
		return (array) $wpdb->get_results( 'SELECT * FROM ' . self::t( 'schedules' ) . ' ORDER BY id ASC LIMIT 100', ARRAY_A );
	}

	/**
	 * One schedule (raw).
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function schedule_row( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'schedules' ) . ' WHERE id = %d', (int) $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * Due schedules.
	 *
	 * @return array
	 */
	public static function due_schedules() {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'schedules' ) . ' WHERE enabled = 1 AND next_run_at IS NOT NULL AND next_run_at <= %s ORDER BY next_run_at ASC LIMIT 5', self::now() ), ARRAY_A );
	}

	/**
	 * Any enabled schedule?
	 *
	 * @return bool
	 */
	public static function has_enabled_schedules() {
		global $wpdb;
		return (bool) $wpdb->get_var( 'SELECT id FROM ' . self::t( 'schedules' ) . ' WHERE enabled = 1 LIMIT 1' );
	}

	/**
	 * Save a schedule.
	 *
	 * @param int   $id   Id.
	 * @param array $data Data.
	 * @return int
	 */
	public static function save_schedule( $id, array $data ) {
		global $wpdb;
		$data['updated_at'] = self::now();
		if ( isset( $data['recipients'] ) && is_array( $data['recipients'] ) ) {
			$data['recipients'] = wp_json_encode( array_values( $data['recipients'] ) );
		}
		if ( $id > 0 ) {
			$wpdb->update( self::t( 'schedules' ), $data, array( 'id' => (int) $id ) );
			return (int) $id;
		}
		$data['created_at'] = self::now();
		$wpdb->insert( self::t( 'schedules' ), $data );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Delete a schedule.
	 *
	 * @param int $id Id.
	 * @return bool
	 */
	public static function delete_schedule( $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::t( 'schedules' ), array( 'id' => (int) $id ) );
	}
}
// phpcs:enable
