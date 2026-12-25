<?php
/**
 * Background job: check every installed component against the feeds.
 *
 * @package Helix
 */

namespace Helix\Features\Vulnerabilities;

use Helix\Core\Events;
use Helix\Core\Notifications;
use Helix\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Resumable: the cursor is the index of the next component. Each component costs at most two
 * cached GET requests, so a pass of ~8-20 s covers most sites.
 */
class Refresher {

	/**
	 * Job type.
	 */
	const JOB = 'vulns_refresh';

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Cursor.
	 * @param array $args     Args (force, trigger).
	 * @param float $deadline Deadline (microtime).
	 * @return array
	 */
	public static function run( $cursor, array $args, $deadline ) {
		if ( ! Settings::get( 'external_checks' ) ) {
			return array(
				'done'    => true,
				'message' => __( 'External checks are switched off, nothing was sent.', 'helix' ),
				'result'  => array( 'error' => 'external_disabled' ),
			);
		}
		$inv   = Inventory::components();
		$items = $inv['items'];
		$total = count( $items );
		$state = is_array( $cursor ) ? $cursor : array(
			'i'       => 0,
			'started' => gmdate( 'Y-m-d H:i:s' ),
			'new'     => array(),
			'failed'  => 0,
		);
		$force = ! empty( $args['force'] );

		while ( $state['i'] < $total && microtime( true ) < $deadline ) {
			$c = $items[ $state['i'] ];
			$r = self::check_component( $c, $force, $state['started'] );
			if ( ! $r['ok'] ) {
				++$state['failed'];
			}
			foreach ( $r['new'] as $n ) {
				if ( count( $state['new'] ) < 20 ) {
					$state['new'][] = $n;
				}
			}
			++$state['i'];
		}

		if ( $state['i'] < $total ) {
			return array(
				'cursor'   => $state,
				'done'     => false,
				'progress' => $state['i'],
				'total'    => $total,
				/* translators: 1: checked, 2: total */
				'message'  => sprintf( __( 'Checked %1$d of %2$d components', 'helix' ), $state['i'], $total ),
			);
		}

		$keep = array();
		foreach ( $items as $c ) {
			$keep[] = Store::ckey( $c['type'], $c['slug'] );
		}
		Store::prune_uninstalled( $keep );
		Store::save_state(
			array(
				'last_checked' => gmdate( 'c' ),
				'checked'      => $total,
				'failed'       => (int) $state['failed'],
				'skipped'      => array_slice( $inv['skipped'], 0, 100 ),
				'error'        => $state['failed'] >= $total && $total > 0 ? 'all_failed' : '',
				'trigger'      => isset( $args['trigger'] ) ? sanitize_key( (string) $args['trigger'] ) : 'manual',
			)
		);
		self::announce( $state['new'] );
		$counts = Store::counts();
		Events::emit(
			'vulnerabilities.refreshed',
			$counts['critical'] || $counts['high'] ? 'high' : 'info',
			/* translators: %d: open vulnerabilities */
			sprintf( _n( 'Vulnerability check finished: %d open vulnerability', 'Vulnerability check finished: %d open vulnerabilities', $counts['open'], 'helix' ), $counts['open'] ),
			array(
				'checked' => $total,
				'failed'  => (int) $state['failed'],
				'new'     => count( $state['new'] ),
			)
		);
		return array(
			'done'     => true,
			'progress' => $total,
			'total'    => $total,
			/* translators: %d: components */
			'message'  => sprintf( __( 'Checked %d components', 'helix' ), $total ),
			'result'   => array(
				'checked' => $total,
				'failed'  => (int) $state['failed'],
				'new'     => count( $state['new'] ),
				'open'    => $counts['open'],
			),
		);
	}

	/**
	 * Check one component and store the result.
	 *
	 * @param array  $c       Component.
	 * @param bool   $force   Skip caches.
	 * @param string $since   Run start (UTC datetime).
	 * @return array{ok:bool,new:array}
	 */
	public static function check_component( array $c, $force, $since ) {
		$info = 'core' === $c['type'] ? null : Feed::wporg_info( $c['type'], $c['slug'] );
		if ( $info && 0 === (int) $info['on_wporg'] && empty( Feature::config()['send_unlisted'] ) ) {
			// Not on wordpress.org (custom or premium): its name is not sent to the vulnerability feed.
			$feed = array(
				'ok'      => true,
				'error'   => '',
				'entries' => array(),
				'closed'  => null,
				'unsent'  => true,
			);
		} else {
			$feed = Feed::vulnerabilities( $c['type'], $c['slug'], $c['version'], $force );
		}
		$new  = array();
		if ( $feed['ok'] ) {
			$new = self::store_matches( $c, $feed['entries'] );
			Store::prune_component( $c['type'], $c['slug'], $since );
		}
		self::store_component( $c, $feed, $info );
		return array(
			'ok'  => $feed['ok'],
			'new' => $new,
		);
	}

	/**
	 * Store matching entries for a component.
	 *
	 * @param array $c       Component.
	 * @param array $entries Normalised entries.
	 * @return array New critical/high entries (for notifications).
	 */
	private static function store_matches( array $c, array $entries ) {
		$new = array();
		foreach ( $entries as $e ) {
			if ( ! Feed::affects( $e, $c['version'], $c['type'] ) ) {
				continue;
			}
			$is_new = Store::save_vuln(
				array(
					'component_type' => $c['type'],
					'slug'           => $c['slug'],
					'name'           => $c['name'],
					'version'        => $c['version'],
					'uuid'           => $e['uuid'],
					'title'          => $e['title'],
					'description'    => $e['description'],
					'cve'            => $e['cve'],
					'cvss'           => $e['cvss'],
					'severity'       => $e['severity'],
					'rated'          => $e['rated'],
					'affected'       => $e['affected'],
					'fixed_in'       => $e['fixed_in'],
					'unfixed'        => $e['unfixed'],
					'refs'           => $e['refs'],
					'published'      => $e['published'],
				)
			);
			if ( $is_new && in_array( $e['severity'], array( 'critical', 'high' ), true ) ) {
				$new[] = array(
					'name'     => $c['name'],
					'title'    => $e['title'],
					'severity' => $e['severity'],
				);
			}
		}
		return $new;
	}

	/**
	 * Store the component row.
	 *
	 * @param array      $c    Component.
	 * @param array      $feed Feed result.
	 * @param array|null $info wordpress.org info.
	 * @return void
	 */
	private static function store_component( array $c, array $feed, $info ) {
		global $wpdb;
		$table = Store::table( 'items' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$agg = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, MIN(FIELD(severity,'critical','high','medium','low')) AS worst FROM {$table} WHERE component_type = %s AND slug = %s AND ignored = 0", $c['type'], $c['slug'] ), ARRAY_A );
		$worst = isset( $agg['worst'] ) && (int) $agg['worst'] > 0 ? Store::SEVERITIES[ (int) $agg['worst'] - 1 ] : '';

		$years     = max( 1, (int) Feature::config()['abandoned_years'] );
		$abandoned = false;
		if ( $info && ! empty( $info['last_updated'] ) ) {
			$abandoned = strtotime( $info['last_updated'] . ' UTC' ) < time() - $years * YEAR_IN_SECONDS;
		}
		Store::save_component(
			array(
				'component_type' => $c['type'],
				'slug'           => $c['slug'],
				'name'           => $c['name'],
				'version'        => $c['version'],
				'active'         => $c['active'],
				'on_wporg'       => 'core' === $c['type'] ? 1 : ( $info ? (int) $info['on_wporg'] : 2 ),
				'closed'         => $info ? $info['closed'] : false,
				'closed_reason'  => $info ? $info['closed_reason'] : '',
				'closed_date'    => $info ? $info['closed_date'] : '',
				'last_updated'   => $info ? $info['last_updated'] : '',
				'latest_version' => $info ? $info['latest'] : '',
				'abandoned'      => $abandoned,
				'vuln_count'     => isset( $agg['n'] ) ? (int) $agg['n'] : 0,
				'max_severity'   => $worst,
				'error'          => ! empty( $feed['unsent'] ) ? 'not_sent' : ( $feed['ok'] ? ( $info && ! $info['ok'] ? 'wporg:' . $info['error'] : '' ) : 'feed:' . $feed['error'] ),
			)
		);
	}

	/**
	 * Re-match cached feed data after an update (no external request).
	 *
	 * @return void
	 */
	public static function rematch_local() {
		if ( ! Store::ready() || ! Store::component_count() ) {
			return;
		}
		$since = gmdate( 'Y-m-d H:i:s' );
		$inv   = Inventory::components();
		foreach ( $inv['items'] as $c ) {
			$key    = 'helix_vf_' . md5( $c['type'] . '|' . $c['slug'] . ( 'core' === $c['type'] ? '|' . $c['version'] : '' ) );
			$cached = get_transient( $key );
			if ( ! is_array( $cached ) || empty( $cached['ok'] ) ) {
				continue;
			}
			self::store_matches( $c, $cached['entries'] );
			Store::prune_component( $c['type'], $c['slug'], $since );
			$info = 'core' === $c['type'] ? null : get_transient( 'helix_vw_' . md5( $c['type'] . '|' . $c['slug'] ) );
			self::store_component( $c, $cached, is_array( $info ) ? $info : null );
		}
	}

	/**
	 * Bell notification for new critical/high vulnerabilities.
	 *
	 * @param array $new New entries.
	 * @return void
	 */
	private static function announce( array $new ) {
		if ( ! $new ) {
			return;
		}
		$first = $new[0];
		$sev   = 'high';
		foreach ( $new as $n ) {
			if ( 'critical' === $n['severity'] ) {
				$sev = 'critical';
			}
		}
		Notifications::add(
			array(
				'type'     => 'vulnerabilities.new',
				'severity' => $sev,
				/* translators: %d: count */
				'title'    => sprintf( _n( '%d new serious vulnerability found', '%d new serious vulnerabilities found', count( $new ), 'helix' ), count( $new ) ),
				/* translators: 1: component, 2: vulnerability */
				'body'     => sprintf( __( '%1$s: %2$s', 'helix' ), $first['name'], $first['title'] ),
				'link'     => admin_url( 'admin.php?page=helix&p=/vulnerabilities' ),
				'dedupe'   => 'vulns-new-' . md5( wp_json_encode( $new ) ),
			)
		);
	}
}
