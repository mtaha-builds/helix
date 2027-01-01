<?php
/**
 * Storage for profile / lab runs and real-user Web Vitals.
 *
 * @package Helix
 */

namespace Helix\Features\PerformanceLab;

defined( 'ABSPATH' ) || exit;

/**
 * Repository.
 */
final class Repository {

	/**
	 * Metrics collected from visitors.
	 */
	const METRICS = array( 'lcp', 'inp', 'cls', 'fcp', 'ttfb' );

	/**
	 * Devices.
	 */
	const DEVICES = array( 'mobile', 'tablet', 'desktop' );

	/**
	 * Raw rows read at most for one aggregate.
	 */
	const MAX_RAW = 50000;

	/**
	 * Option: last rolled-up day (Y-m-d).
	 */
	const ROLLED_OPTION = 'helix_perf_lab_rolled';

	/**
	 * Thresholds [ good <=, poor > ] (web.dev Core Web Vitals; ms, CLS unitless).
	 *
	 * @return array
	 */
	public static function thresholds() {
		return array(
			'lcp'  => array( 2500, 4000 ),
			'inp'  => array( 200, 500 ),
			'cls'  => array( 0.1, 0.25 ),
			'fcp'  => array( 1800, 3000 ),
			'ttfb' => array( 800, 1800 ),
		);
	}

	/**
	 * Rating for a value.
	 *
	 * @param string     $metric Metric.
	 * @param float|null $value  Value.
	 * @return string good|ni|poor|''
	 */
	public static function rate( $metric, $value ) {
		if ( null === $value ) {
			return '';
		}
		$t = self::thresholds();
		if ( ! isset( $t[ $metric ] ) ) {
			return '';
		}
		if ( $value <= $t[ $metric ][0] ) {
			return 'good';
		}
		return $value > $t[ $metric ][1] ? 'poor' : 'ni';
	}

	/**
	 * Table name.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hlx_' . $name;
	}

	/**
	 * Whether the tables exist (cached per request).
	 *
	 * @return bool
	 */
	public static function ready() {
		static $ready = null;
		if ( null === $ready ) {
			global $wpdb;
			$t     = self::table( 'perf_runs' );
			$ready = $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $ready;
	}

	/* ---------------------------------------------------------------- Runs */

	/**
	 * Save a run.
	 *
	 * @param string $kind     profile|lab.
	 * @param string $target   Target.
	 * @param string $url      URL.
	 * @param string $status   done|failed.
	 * @param float  $total_ms Total ms.
	 * @param array  $data     Data.
	 * @return int
	 */
	public static function save_run( $kind, $target, $url, $status, $total_ms, array $data ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table( 'perf_runs' ),
			array(
				'kind'       => substr( (string) $kind, 0, 10 ),
				'target'     => substr( (string) $target, 0, 20 ),
				'url'        => substr( (string) $url, 0, 255 ),
				'status'     => substr( (string) $status, 0, 12 ),
				'total_ms'   => (float) $total_ms,
				'data'       => wp_json_encode( $data ),
				'created_by' => get_current_user_id(),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s', '%f', '%s', '%d', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		self::trim_runs( 30, $kind );
		return $id;
	}

	/**
	 * Row → API shape.
	 *
	 * @param array $row      Row.
	 * @param bool  $with_data Include data.
	 * @return array
	 */
	private static function shape( array $row, $with_data = true ) {
		$data = json_decode( (string) $row['data'], true );
		$out  = array(
			'id'         => (int) $row['id'],
			'kind'       => (string) $row['kind'],
			'target'     => (string) $row['target'],
			'url'        => (string) $row['url'],
			'status'     => (string) $row['status'],
			'total_ms'   => (float) $row['total_ms'],
			'created_at' => mysql2date( 'c', $row['created_at'] . '+00:00', false ),
		);
		if ( $with_data ) {
			$out['data'] = is_array( $data ) ? $data : array();
		} elseif ( is_array( $data ) ) {
			// Light summary for lists.
			$out['summary'] = array_intersect_key( $data, array_flip( array( 'ttfb_ms', 'bytes', 'scripts', 'styles', 'blocking_count', 'queries', 'peak_mem_mb', 'reason', 'code' ) ) );
			if ( isset( $data['components'] ) && is_array( $data['components'] ) && $data['components'] ) {
				$top = null;
				foreach ( $data['components'] as $c ) {
					if ( 'core' !== $c['type'] && ( null === $top || $c['hook_ms'] > $top['hook_ms'] ) ) {
						$top = $c;
					}
				}
				if ( $top ) {
					$out['summary']['top'] = array(
						'name'    => $top['name'],
						'hook_ms' => $top['hook_ms'],
					);
				}
			}
		}
		return $out;
	}

	/**
	 * One run.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get_run( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'perf_runs' ) . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? self::shape( $row ) : null;
	}

	/**
	 * Latest run of a kind.
	 *
	 * @param string $kind   Kind.
	 * @param string $status Status filter ('' = any).
	 * @return array|null
	 */
	public static function latest( $kind, $status = '' ) {
		global $wpdb;
		$t = self::table( 'perf_runs' );
		if ( '' !== $status ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE kind = %s AND status = %s ORDER BY id DESC LIMIT 1", $kind, $status ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE kind = %s ORDER BY id DESC LIMIT 1", $kind ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $row ? self::shape( $row ) : null;
	}

	/**
	 * Paginated runs.
	 *
	 * @param string $kind     Kind.
	 * @param int    $page     Page.
	 * @param int    $per_page Per page.
	 * @return array [ items, total ]
	 */
	public static function runs( $kind, $page, $per_page ) {
		global $wpdb;
		$t     = self::table( 'perf_runs' );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE kind = %s", $kind ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE kind = %s ORDER BY id DESC LIMIT %d OFFSET %d", $kind, $per_page, ( $page - 1 ) * $per_page ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = self::shape( $row, false );
		}
		return array( $items, $total );
	}

	/**
	 * Delete one run.
	 *
	 * @param int $id Id.
	 * @return bool
	 */
	public static function delete_run( $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::table( 'perf_runs' ), array( 'id' => (int) $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Keep the newest N runs per kind.
	 *
	 * @param int    $keep Keep.
	 * @param string $kind Kind ('' = both).
	 * @return void
	 */
	public static function trim_runs( $keep, $kind = '' ) {
		global $wpdb;
		$t = self::table( 'perf_runs' );
		foreach ( '' === $kind ? array( 'profile', 'lab' ) : array( $kind ) as $k ) {
			$cut = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE kind = %s ORDER BY id DESC LIMIT 1 OFFSET %d", $k, max( 1, (int) $keep ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $cut > 0 ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE kind = %s AND id <= %d", $k, $cut ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}
	}

	/* ----------------------------------------------------------------- RUM */

	/**
	 * Insert one validated sample.
	 *
	 * @param array $s Sample.
	 * @return bool
	 */
	public static function insert_sample( array $s ) {
		global $wpdb;
		$row     = array(
			'created_at' => current_time( 'mysql', true ),
			'path'       => $s['path'],
			'template'   => $s['template'],
			'device'     => $s['device'],
			'conn'       => $s['conn'],
		);
		$formats = array( '%s', '%s', '%s', '%s', '%s' );
		foreach ( self::METRICS as $m ) {
			if ( null !== $s[ $m ] ) {
				$row[ $m ] = $s[ $m ];
				$formats[] = 'cls' === $m ? '%f' : '%d';
			}
		}
		return (bool) $wpdb->insert( self::table( 'perf_rum' ), $row, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Whether any daily rollup rows exist.
	 *
	 * @return bool
	 */
	public static function has_daily() {
		global $wpdb;
		return (bool) $wpdb->get_var( 'SELECT id FROM ' . self::table( 'perf_rum_daily' ) . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Whether raw samples exist.
	 *
	 * @return bool
	 */
	public static function has_raw() {
		global $wpdb;
		if ( ! self::ready() ) {
			return false;
		}
		return (bool) $wpdb->get_var( 'SELECT id FROM ' . self::table( 'perf_rum' ) . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Delete raw samples older than N days.
	 *
	 * @param int $days Days.
	 * @return int Deleted.
	 */
	public static function purge_raw( $days ) {
		global $wpdb;
		$cut = gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS );
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table( 'perf_rum' ) . ' WHERE created_at < %s', $cut ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Delete all RUM data (raw + daily).
	 *
	 * @return void
	 */
	public static function clear_rum() {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . self::table( 'perf_rum' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( 'DELETE FROM ' . self::table( 'perf_rum_daily' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		delete_option( self::ROLLED_OPTION );
	}

	/**
	 * 75th percentile (nearest rank).
	 *
	 * @param array $values Values.
	 * @return float|null
	 */
	public static function p75( array $values ) {
		$n = count( $values );
		if ( 0 === $n ) {
			return null;
		}
		sort( $values, SORT_NUMERIC );
		return (float) $values[ (int) max( 0, ceil( 0.75 * $n ) - 1 ) ];
	}

	/**
	 * Aggregate a list of raw rows into per-metric stats.
	 *
	 * @param array $rows Rows.
	 * @return array metric => [ p75, samples, good, ni, poor, rating ]
	 */
	public static function aggregate( array $rows ) {
		$vals = array_fill_keys( self::METRICS, array() );
		foreach ( $rows as $r ) {
			foreach ( self::METRICS as $m ) {
				if ( isset( $r[ $m ] ) && null !== $r[ $m ] && '' !== $r[ $m ] ) {
					$vals[ $m ][] = (float) $r[ $m ];
				}
			}
		}
		$out = array();
		foreach ( self::METRICS as $m ) {
			$counts = array(
				'good' => 0,
				'ni'   => 0,
				'poor' => 0,
			);
			foreach ( $vals[ $m ] as $v ) {
				++$counts[ self::rate( $m, $v ) ];
			}
			$p         = self::p75( $vals[ $m ] );
			$out[ $m ] = array(
				'p75'     => null === $p ? null : ( 'cls' === $m ? round( $p, 3 ) : round( $p ) ),
				'samples' => count( $vals[ $m ] ),
				'good'    => $counts['good'],
				'ni'      => $counts['ni'],
				'poor'    => $counts['poor'],
				'rating'  => self::rate( $m, $p ),
			);
		}
		return $out;
	}

	/**
	 * Raw rows since a time.
	 *
	 * @param string $since  UTC datetime.
	 * @param string $device Device filter.
	 * @param string $until  UTC datetime (exclusive) or ''.
	 * @return array [ rows, truncated ]
	 */
	private static function raw_rows( $since, $device = '', $until = '' ) {
		global $wpdb;
		$t     = self::table( 'perf_rum' );
		$where = $wpdb->prepare( 'created_at >= %s', $since );
		if ( '' !== $until ) {
			$where .= $wpdb->prepare( ' AND created_at < %s', $until );
		}
		if ( in_array( $device, self::DEVICES, true ) ) {
			$where .= $wpdb->prepare( ' AND device = %s', $device );
		}
		$rows = $wpdb->get_results( "SELECT path, device, template, lcp, inp, cls, fcp, ttfb FROM {$t} WHERE {$where} ORDER BY id DESC LIMIT " . ( self::MAX_RAW + 1 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $rows;
		$trunc = count( $rows ) > self::MAX_RAW;
		if ( $trunc ) {
			array_pop( $rows );
		}
		return array( $rows, $trunc );
	}

	/**
	 * Site-level summary.
	 *
	 * @param int    $days   Days (1, 7, 28, 90).
	 * @param string $device Device or ''.
	 * @param int    $raw_days Raw retention.
	 * @return array
	 */
	public static function summary( $days, $device, $raw_days ) {
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		if ( $days <= $raw_days ) {
			list( $rows, $trunc ) = self::raw_rows( $since, $device );
			$metrics              = self::aggregate( $rows );
			$devices              = array_fill_keys( self::DEVICES, 0 );
			foreach ( $rows as $r ) {
				if ( isset( $devices[ $r['device'] ] ) ) {
					++$devices[ $r['device'] ];
				}
			}
			return array(
				'metrics'   => $metrics,
				'samples'   => count( $rows ),
				'devices'   => $devices,
				'estimated' => false,
				'truncated' => $trunc,
			);
		}
		// Longer ranges: combine daily p75 values (sample-weighted) – an estimate.
		self::rollup_pending();
		global $wpdb;
		$t       = self::table( 'perf_rum_daily' );
		$dev     = in_array( $device, self::DEVICES, true ) ? $device : 'all';
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT metric, SUM(samples) s, SUM(p75*samples)/NULLIF(SUM(samples),0) p, SUM(good) g, SUM(ni) n, SUM(poor) po FROM {$t} WHERE path = '*' AND device = %s AND day >= %s GROUP BY metric", $dev, gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$metrics = array();
		foreach ( self::METRICS as $m ) {
			$metrics[ $m ] = array(
				'p75'     => null,
				'samples' => 0,
				'good'    => 0,
				'ni'      => 0,
				'poor'    => 0,
				'rating'  => '',
			);
		}
		$max = 0;
		foreach ( (array) $rows as $r ) {
			if ( ! isset( $metrics[ $r['metric'] ] ) ) {
				continue;
			}
			$p                        = null === $r['p'] ? null : (float) $r['p'];
			$metrics[ $r['metric'] ] = array(
				'p75'     => null === $p ? null : ( 'cls' === $r['metric'] ? round( $p, 3 ) : round( $p ) ),
				'samples' => (int) $r['s'],
				'good'    => (int) $r['g'],
				'ni'      => (int) $r['n'],
				'poor'    => (int) $r['po'],
				'rating'  => self::rate( $r['metric'], $p ),
			);
			$max                      = max( $max, (int) $r['s'] );
		}
		if ( 0 === $max ) {
			// Nothing rolled up yet: show what the raw window has, and say so.
			$out               = self::summary( $raw_days, $device, $raw_days );
			$out['limited_to'] = (int) $raw_days;
			return $out;
		}
		return array(
			'metrics'   => $metrics,
			'samples'   => $max,
			'devices'   => null,
			'estimated' => true,
			'truncated' => false,
		);
	}

	/**
	 * Daily site-level trend (path '*'), today computed live.
	 *
	 * @param int    $days   Days.
	 * @param string $device Device.
	 * @return array [ { day, samples, lcp, inp, cls, fcp, ttfb } ]
	 */
	public static function trend( $days, $device ) {
		self::rollup_pending();
		global $wpdb;
		$t     = self::table( 'perf_rum_daily' );
		$dev   = in_array( $device, self::DEVICES, true ) ? $device : 'all';
		$since = gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT day, metric, samples, p75 FROM {$t} WHERE path = '*' AND device = %s AND day >= %s ORDER BY day ASC", $dev, $since ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$by    = array();
		foreach ( (array) $rows as $r ) {
			$d = (string) $r['day'];
			if ( ! isset( $by[ $d ] ) ) {
				$by[ $d ] = array_merge(
					array(
						'day' => $d,
						'samples' => 0,
					),
					array_fill_keys( self::METRICS, null )
				);
			}
			$by[ $d ][ $r['metric'] ] = 'cls' === $r['metric'] ? round( (float) $r['p75'], 3 ) : round( (float) $r['p75'] );
			$by[ $d ]['samples']      = max( $by[ $d ]['samples'], (int) $r['samples'] );
		}
		$today                = gmdate( 'Y-m-d' );
		list( $rows_today, ) = self::raw_rows( $today . ' 00:00:00', $dev );
		if ( $rows_today ) {
			$agg  = self::aggregate( $rows_today );
			$item = array(
				'day'     => $today,
				'samples' => count( $rows_today ),
				'partial' => true,
			);
			foreach ( self::METRICS as $m ) {
				$item[ $m ] = $agg[ $m ]['p75'];
			}
			$by[ $today ] = $item;
		}
		ksort( $by );
		return array_values( $by );
	}

	/**
	 * Per-page p75 table.
	 *
	 * @param array $q days, device, search, orderby, order, page, per_page, raw_days.
	 * @return array [ items, total, estimated, truncated ]
	 */
	public static function pages( array $q ) {
		$days    = (int) $q['days'];
		$by_path = array();
		$estimated = false;
		$trunc     = false;
		if ( $days <= (int) $q['raw_days'] || ! self::has_daily() ) {
			list( $rows, $trunc ) = self::raw_rows( gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), (string) $q['device'] );
			$groups               = array();
			$templates            = array();
			foreach ( $rows as $r ) {
				$groups[ $r['path'] ][] = $r;
				if ( ! isset( $templates[ $r['path'] ] ) ) {
					$templates[ $r['path'] ] = (string) $r['template'];
				}
			}
			foreach ( $groups as $path => $list ) {
				$agg       = self::aggregate( $list );
				$item      = array(
					'path'     => (string) $path,
					'template' => $templates[ $path ],
					'samples'  => count( $list ),
				);
				foreach ( self::METRICS as $m ) {
					$item[ $m ]             = $agg[ $m ]['p75'];
					$item[ $m . '_rating' ] = $agg[ $m ]['rating'];
				}
				$by_path[] = $item;
			}
		} else {
			self::rollup_pending();
			$estimated = true;
			global $wpdb;
			$t    = self::table( 'perf_rum_daily' );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT path, metric, SUM(samples) s, SUM(p75*samples)/NULLIF(SUM(samples),0) p FROM {$t} WHERE path <> '*' AND device = 'all' AND day >= %s GROUP BY path, metric LIMIT 20000", gmdate( 'Y-m-d', time() - $days * DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$tmp  = array();
			foreach ( (array) $rows as $r ) {
				$p = (string) $r['path'];
				if ( ! isset( $tmp[ $p ] ) ) {
					$tmp[ $p ] = array(
						'path'     => $p,
						'template' => '',
						'samples'  => 0,
					);
					foreach ( self::METRICS as $m ) {
						$tmp[ $p ][ $m ]             = null;
						$tmp[ $p ][ $m . '_rating' ] = '';
					}
				}
				$v                                 = null === $r['p'] ? null : (float) $r['p'];
				$tmp[ $p ][ $r['metric'] ]             = null === $v ? null : ( 'cls' === $r['metric'] ? round( $v, 3 ) : round( $v ) );
				$tmp[ $p ][ $r['metric'] . '_rating' ] = self::rate( $r['metric'], $v );
				$tmp[ $p ]['samples']                  = max( $tmp[ $p ]['samples'], (int) $r['s'] );
			}
			$by_path = array_values( $tmp );
		}

		$search = strtolower( (string) $q['search'] );
		if ( '' !== $search ) {
			$by_path = array_values(
				array_filter(
					$by_path,
					static function ( $r ) use ( $search ) {
						return false !== strpos( strtolower( $r['path'] ), $search );
					}
				)
			);
		}
		$orderby = in_array( $q['orderby'], array_merge( self::METRICS, array( 'path', 'samples' ) ), true ) ? $q['orderby'] : 'samples';
		$desc    = 'asc' !== $q['order'];
		usort(
			$by_path,
			static function ( $a, $b ) use ( $orderby, $desc ) {
				$x = $a[ $orderby ];
				$y = $b[ $orderby ];
				if ( null === $x && null === $y ) {
					return 0;
				}
				if ( null === $x ) {
					return 1; // Missing values last.
				}
				if ( null === $y ) {
					return -1;
				}
				$c = is_string( $x ) ? strcmp( $x, $y ) : ( $x <=> $y );
				return $desc ? -$c : $c;
			}
		);
		$total = count( $by_path );
		$items = array_slice( $by_path, ( (int) $q['page'] - 1 ) * (int) $q['per_page'], (int) $q['per_page'] );
		return array( $items, $total, $estimated, $trunc );
	}

	/**
	 * Roll up every finished day that is not rolled up yet (at most 14 per call).
	 *
	 * @return void
	 */
	public static function rollup_pending() {
		if ( ! self::ready() ) {
			return;
		}
		global $wpdb;
		$today = gmdate( 'Y-m-d' );
		$last  = (string) get_option( self::ROLLED_OPTION, '' );
		if ( '' === $last ) {
			$first = $wpdb->get_var( 'SELECT MIN(created_at) FROM ' . self::table( 'perf_rum' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $first ) {
				return;
			}
			$day = substr( (string) $first, 0, 10 );
		} else {
			$day = gmdate( 'Y-m-d', strtotime( $last . ' 00:00:00 UTC' ) + DAY_IN_SECONDS );
		}
		$n = 0;
		while ( $day < $today && $n < 14 ) {
			self::rollup_day( $day );
			update_option( self::ROLLED_OPTION, $day, false );
			$day = gmdate( 'Y-m-d', strtotime( $day . ' 00:00:00 UTC' ) + DAY_IN_SECONDS );
			++$n;
		}
	}

	/**
	 * Roll up one UTC day: site-level ('*') per device + 'all', and per path ('all' devices).
	 *
	 * @param string $day Y-m-d.
	 * @return void
	 */
	public static function rollup_day( $day ) {
		global $wpdb;
		$t    = self::table( 'perf_rum_daily' );
		$next = gmdate( 'Y-m-d', strtotime( $day . ' 00:00:00 UTC' ) + DAY_IN_SECONDS );
		list( $rows, ) = self::raw_rows( $day . ' 00:00:00', '', $next . ' 00:00:00' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE day = %s", $day ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $rows ) {
			return;
		}
		$groups = array( '*|all' => $rows );
		foreach ( $rows as $r ) {
			$groups[ '*|' . $r['device'] ][]     = $r;
			$groups[ $r['path'] . '|all' ][] = $r;
		}
		// Keep the busiest 1000 paths per day.
		if ( count( $groups ) > 1004 ) {
			uasort(
				$groups,
				static function ( $a, $b ) {
					return count( $b ) <=> count( $a );
				}
			);
			$groups = array_slice( $groups, 0, 1004, true );
		}
		$values = array();
		foreach ( $groups as $key => $list ) {
			$pos    = strrpos( $key, '|' );
			$path   = substr( $key, 0, $pos );
			$device = substr( $key, $pos + 1 );
			if ( 'all' !== $device && ! in_array( $device, self::DEVICES, true ) ) {
				continue;
			}
			foreach ( self::aggregate( $list ) as $metric => $a ) {
				if ( ! $a['samples'] ) {
					continue;
				}
				$values[] = $wpdb->prepare( '(%s,%s,%s,%s,%d,%f,%d,%d,%d)', $day, $path, $device, $metric, $a['samples'], $a['p75'], $a['good'], $a['ni'], $a['poor'] );
			}
		}
		foreach ( array_chunk( $values, 200 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$t} (day, path, device, metric, samples, p75, good, ni, poor) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		}
	}
}
