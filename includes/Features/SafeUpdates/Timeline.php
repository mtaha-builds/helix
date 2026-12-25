<?php
/**
 * Timeline: activity log + Helix events (scans, score changes, vulnerabilities, file changes)
 * + captured PHP errors, merged by time with a cursor. "What changed before this?" ranks the
 * changes made shortly before an entry with a simple, disclosed heuristic.
 *
 * @package Helix
 */

namespace Helix\Features\SafeUpdates;

defined( 'ABSPATH' ) || exit;

/**
 * Merged timeline.
 */
final class Timeline {

	/**
	 * Look-back window for "what changed before" (hours).
	 */
	const WINDOW_HOURS = 72;

	/**
	 * Whether a core table exists (cached per request).
	 *
	 * @param string $short Short name.
	 * @return string|null Full name.
	 */
	private static function core_table( $short ) {
		static $cache = array();
		global $wpdb;
		if ( ! array_key_exists( $short, $cache ) ) {
			$t = $wpdb->prefix . 'hlx_' . $short;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$cache[ $short ] = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ) ? $t : null;
		}
		return $cache[ $short ];
	}

	/**
	 * Helix events between two times.
	 *
	 * @param string $since Since (UTC).
	 * @param string $until Until (UTC, exclusive).
	 * @param int    $limit Limit.
	 * @return array
	 */
	private static function helix_events( $since, $until, $limit ) {
		global $wpdb;
		$t = self::core_table( 'activity' );
		if ( ! $t ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		// Background job start/finish rows are bookkeeping, not changes: left out of the timeline.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE created_at >= %s AND created_at < %s AND type NOT LIKE %s ORDER BY created_at DESC, id DESC LIMIT %d", $since, $until, 'job.%', (int) $limit ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$data  = json_decode( (string) $r['data'], true );
			$type  = (string) $r['type'];
			$out[] = array(
				'key'      => 'event-' . (int) $r['id'],
				'source'   => 'event',
				'id'       => (int) $r['id'],
				'kind'     => self::event_kind( $type ),
				'type'     => $type,
				'severity' => (string) $r['severity'],
				'title'    => (string) $r['title'],
				'detail'   => '',
				'user_id'  => (int) $r['user_id'],
				'at'       => mysql2date( 'c', $r['created_at'] . '+00:00', false ),
				'ts'       => strtotime( $r['created_at'] . ' UTC' ),
				'data'     => is_array( $data ) ? $data : array(),
				'count'    => 1,
			);
		}
		return $out;
	}

	/**
	 * Group for a Helix event type.
	 *
	 * @param string $type Type.
	 * @return string
	 */
	private static function event_kind( $type ) {
		$map = array(
			'scan.'         => 'scan',
			'issue.'        => 'scan',
			'rating.'       => 'score',
			'score.'        => 'score',
			'vuln'          => 'vulnerability',
			'file'          => 'files',
			'integrity.'    => 'files',
			'uptime.'       => 'uptime',
			'safe-updates.' => 'update',
		);
		foreach ( $map as $prefix => $kind ) {
			if ( 0 === strpos( $type, $prefix ) ) {
				return $kind;
			}
		}
		return 'helix';
	}

	/**
	 * Captured PHP errors (critical/high only) whose last occurrence is in the window.
	 *
	 * @param string $since Since.
	 * @param string $until Until (exclusive).
	 * @param int    $limit Limit.
	 * @return array
	 */
	private static function errors( $since, $until, $limit ) {
		global $wpdb;
		$t = self::core_table( 'events' );
		if ( ! $t ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, type, severity, message, count, first_at, last_at FROM {$t} WHERE severity IN ('critical','high') AND last_at >= %s AND last_at < %s ORDER BY last_at DESC LIMIT %d", $since, $until, (int) $limit ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'key'      => 'error-' . (int) $r['id'],
				'source'   => 'error',
				'id'       => (int) $r['id'],
				'kind'     => 'error',
				'type'     => 'php.' . $r['type'],
				'severity' => (string) $r['severity'],
				'title'    => wp_html_excerpt( (string) $r['message'], 200, '…' ),
				'detail'   => '',
				'user_id'  => 0,
				'at'       => mysql2date( 'c', $r['last_at'] . '+00:00', false ),
				'first_at' => mysql2date( 'c', $r['first_at'] . '+00:00', false ),
				'ts'       => strtotime( $r['last_at'] . ' UTC' ),
				'data'     => array(),
				'count'    => (int) $r['count'],
			);
		}
		return $out;
	}

	/**
	 * Activity rows as timeline entries.
	 *
	 * @param string $since Since.
	 * @param string $until Until (exclusive).
	 * @param int    $limit Limit.
	 * @return array
	 */
	private static function activity( $since, $until, $limit ) {
		$rows = ActivityLog::between( $since, gmdate( 'Y-m-d H:i:s', strtotime( $until . ' UTC' ) - 1 ), $limit );
		$out  = array();
		foreach ( $rows as $r ) {
			$out[] = array(
				'key'         => 'activity-' . $r['id'],
				'source'      => 'activity',
				'id'          => $r['id'],
				'kind'        => $r['category'],
				'type'        => $r['action'],
				'severity'    => $r['severity'],
				'title'       => $r['object_name'],
				'detail'      => '',
				'user_id'     => $r['user_id'],
				'user_name'   => $r['user_name'],
				'object_type' => $r['object_type'],
				'object_id'   => $r['object_id'],
				'at'          => $r['created_at'],
				'ts'          => strtotime( $r['created_at'] ),
				'data'        => $r['details'],
				'count'       => $r['count'],
			);
		}
		return $out;
	}

	/**
	 * Merged page, newest first.
	 *
	 * @param array $args before (ISO, cursor), per_page, sources (csv: activity,event,error), days.
	 * @return array items, next (cursor or null).
	 */
	public static function page( array $args ) {
		$per     = isset( $args['per_page'] ) ? max( 5, min( 100, (int) $args['per_page'] ) ) : 40;
		$before  = ! empty( $args['before'] ) ? strtotime( (string) $args['before'] ) : 0;
		$until   = gmdate( 'Y-m-d H:i:s', $before ? $before : time() + 60 );
		$days    = isset( $args['days'] ) ? max( 1, min( 365, (int) $args['days'] ) ) : 90;
		$since   = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$sources = ! empty( $args['sources'] ) ? array_map( 'sanitize_key', explode( ',', (string) $args['sources'] ) ) : array( 'activity', 'event', 'error' );
		$items   = array();
		if ( in_array( 'activity', $sources, true ) ) {
			$items = array_merge( $items, self::activity( $since, $until, $per + 1 ) );
		}
		if ( in_array( 'event', $sources, true ) ) {
			$items = array_merge( $items, self::helix_events( $since, $until, $per + 1 ) );
		}
		if ( in_array( 'error', $sources, true ) ) {
			$items = array_merge( $items, self::errors( $since, $until, $per + 1 ) );
		}
		usort(
			$items,
			static function ( $a, $b ) {
				return $b['ts'] - $a['ts'];
			}
		);
		$more  = count( $items ) > $per;
		$items = array_slice( $items, 0, $per );
		$next  = null;
		if ( $more && $items ) {
			$last = end( $items );
			$next = gmdate( 'c', (int) $last['ts'] );
			// Drop the entries that share the cursor second so the next page starts cleanly.
			$cut = array();
			foreach ( $items as $it ) {
				if ( $it['ts'] > $last['ts'] ) {
					$cut[] = $it;
				}
			}
			if ( $cut ) {
				$items = $cut;
			} else {
				$next = gmdate( 'c', (int) $last['ts'] - 1 );
			}
		}
		return array(
			'items' => array_values( $items ),
			'next'  => $next,
		);
	}

	/**
	 * Find one entry.
	 *
	 * @param string $source activity|event|error.
	 * @param int    $id     Id.
	 * @return array|null
	 */
	public static function find( $source, $id ) {
		global $wpdb;
		$id = (int) $id;
		if ( 'activity' === $source ) {
			$r = ActivityLog::get( $id );
			if ( ! $r ) {
				return null;
			}
			$items = self::activity( gmdate( 'Y-m-d H:i:s', strtotime( $r['created_at'] ) ), gmdate( 'Y-m-d H:i:s', strtotime( $r['created_at'] ) + 1 ), 50 );
		} elseif ( 'event' === $source && self::core_table( 'activity' ) ) {
			$t = self::core_table( 'activity' );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$at = $wpdb->get_var( $wpdb->prepare( "SELECT created_at FROM {$t} WHERE id = %d", $id ) );
			if ( ! $at ) {
				return null;
			}
			$items = self::helix_events( $at, gmdate( 'Y-m-d H:i:s', strtotime( $at . ' UTC' ) + 1 ), 50 );
		} elseif ( 'error' === $source && self::core_table( 'events' ) ) {
			$t = self::core_table( 'events' );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$at = $wpdb->get_var( $wpdb->prepare( "SELECT last_at FROM {$t} WHERE id = %d", $id ) );
			if ( ! $at ) {
				return null;
			}
			$items = self::errors( $at, gmdate( 'Y-m-d H:i:s', strtotime( $at . ' UTC' ) + 1 ), 50 );
		} else {
			return null;
		}
		foreach ( $items as $it ) {
			if ( (int) $it['id'] === $id ) {
				return $it;
			}
		}
		return null;
	}

	/**
	 * Weight of a change by action (how likely such a change is to cause a problem).
	 *
	 * @param array $c Change.
	 * @return float
	 */
	private static function weight( array $c ) {
		$type = (string) $c['type'];
		$map  = array(
			'plugin.updated'     => 1.0,
			'plugin.activated'   => 1.0,
			'plugin.installed'   => 0.6,
			'plugin.rolled_back' => 0.7,
			'plugin.deactivated' => 0.6,
			'plugin.deleted'     => 0.5,
			'theme.updated'      => 0.9,
			'theme.switched'     => 1.0,
			'theme.rolled_back'  => 0.7,
			'core.updated'       => 0.9,
			'option.changed'     => 0.7,
			'user.role_changed'  => 0.3,
			'user.created'       => 0.1,
			'user.deleted'       => 0.2,
			'content.published'  => 0.15,
			'content.trashed'    => 0.15,
			'content.deleted'    => 0.15,
		);
		if ( isset( $map[ $type ] ) ) {
			return $map[ $type ];
		}
		if ( 0 === strpos( $type, 'safe-updates.completed' ) ) {
			return 0.9;
		}
		if ( 0 === strpos( $type, 'helix.' ) || 0 === strpos( $type, 'settings.' ) || 0 === strpos( $type, 'feature.' ) ) {
			return 0.3;
		}
		return 0.0;
	}

	/**
	 * Component slug a change is about (for matching against the entry text).
	 *
	 * @param array $c Change.
	 * @return string
	 */
	private static function component( array $c ) {
		if ( 'plugin' === ( isset( $c['object_type'] ) ? $c['object_type'] : '' ) ) {
			$dir = dirname( (string) $c['object_id'] );
			return '.' === $dir ? basename( (string) $c['object_id'], '.php' ) : $dir;
		}
		if ( 'theme' === ( isset( $c['object_type'] ) ? $c['object_type'] : '' ) ) {
			return (string) $c['object_id'];
		}
		if ( 'option' === ( isset( $c['object_type'] ) ? $c['object_type'] : '' ) ) {
			return isset( $c['data']['option'] ) ? (string) $c['data']['option'] : '';
		}
		return '';
	}

	/**
	 * Changes in the window before an entry, ranked.
	 *
	 * @param array $anchor Timeline entry.
	 * @return array anchor, items[{ change, score, likelihood, reasons[] }], window_hours, method.
	 */
	public static function before( array $anchor ) {
		$at = isset( $anchor['first_at'] ) ? strtotime( $anchor['first_at'] ) : (int) $anchor['ts'];
		if ( 'error' === $anchor['source'] ) {
			// Errors: anchor on first occurrence, which is when the problem started.
			$at = isset( $anchor['first_at'] ) ? strtotime( $anchor['first_at'] ) : $at;
		}
		$since = gmdate( 'Y-m-d H:i:s', $at - self::WINDOW_HOURS * HOUR_IN_SECONDS );
		$until = gmdate( 'Y-m-d H:i:s', $at + 1 );
		$pool  = array_merge( self::activity( $since, $until, 300 ), self::helix_events( $since, $until, 300 ) );
		$text  = strtolower( (string) $anchor['title'] . ' ' . wp_json_encode( isset( $anchor['data'] ) ? $anchor['data'] : array() ) );
		$out   = array();
		foreach ( $pool as $c ) {
			if ( $c['key'] === $anchor['key'] ) {
				continue;
			}
			$w = self::weight( $c );
			if ( $w <= 0 ) {
				continue;
			}
			$hours   = max( 0, ( $at - (int) $c['ts'] ) / HOUR_IN_SECONDS );
			$recency = exp( -$hours / 24 );
			$score   = $w * $recency;
			$reasons = array();
			/* translators: %s: human time difference */
			$reasons[] = sprintf( __( '%s before', 'helix' ), human_time_diff( (int) $c['ts'], $at ) );
			$comp      = self::component( $c );
			if ( '' !== $comp && strlen( $comp ) > 2 && false !== strpos( $text, strtolower( $comp ) ) ) {
				$score    += 1.5;
				$reasons[] = __( 'The entry mentions this component', 'helix' );
			}
			if ( $w >= 0.9 ) {
				$reasons[] = __( 'Code change (update, activation or theme switch)', 'helix' );
			} elseif ( 'option.changed' === $c['type'] ) {
				$reasons[] = __( 'Site setting changed', 'helix' );
			}
			$out[] = array(
				'change'     => $c,
				'score'      => round( $score, 3 ),
				'likelihood' => $score >= 1.2 ? 'likely' : ( $score >= 0.4 ? 'possible' : 'unlikely' ),
				'reasons'    => $reasons,
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['score'] <=> $a['score'];
			}
		);
		return array(
			'anchor'       => $anchor,
			'items'        => array_slice( $out, 0, 15 ),
			'window_hours' => self::WINDOW_HOURS,
			'method'       => __( 'Estimated: changes in the 72 hours before are ranked by type (code changes first), how close in time they are, and whether the entry mentions the component. This is a hint, not proof.', 'helix' ),
		);
	}
}
