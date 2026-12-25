<?php
/**
 * Issue lifecycle.
 *
 * @package Helix
 */

namespace Helix\Issues;

use Helix\Core\Schema;
use Helix\Diagnostics\ModuleRegistry;
use Helix\Helpers\Json;
use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Upserts findings into issues by fingerprint and keeps status history.
 */
final class IssueManager {

	/**
	 * Statuses a user set that a scan never changes.
	 *
	 * @var string[]
	 */
	const STICKY = array( 'ignored', 'false_positive', 'accepted_risk' );

	/**
	 * Maximum history entries kept per issue.
	 */
	const MAX_HISTORY = 100;

	/**
	 * Sync findings of a snapshot into issues.
	 *
	 * Each finding array may contain 'module' (set by ScanManager). Issues of checks that ran
	 * successfully in this snapshot but were not detected are resolved.
	 *
	 * @param int   $snapshot_id Snapshot id.
	 * @param array $findings    Finding arrays.
	 * @param array $ran_checks  Optional [ module => [ check, … ] ] of checks that completed
	 *                           (status not error). Default: read from the snapshot results.
	 * @return array { new, reopened, resolved, open }
	 */
	public static function sync( $snapshot_id, array $findings, $ran_checks = null ) {
		global $wpdb;
		$snapshot_id = (int) $snapshot_id;
		$now         = gmdate( 'Y-m-d H:i:s' );
		$stats       = array(
			'new'      => 0,
			'reopened' => 0,
			'resolved' => 0,
			'open'     => 0,
		);

		if ( null === $ran_checks ) {
			$ran_checks = self::ran_checks_from_snapshot( $snapshot_id );
		}

		// Merge duplicates within this scan.
		$grouped = array();
		foreach ( $findings as $finding ) {
			if ( ! is_array( $finding ) || empty( $finding['title'] ) ) {
				continue;
			}
			$fp                     = ! empty( $finding['fingerprint'] ) && preg_match( '/^[a-f0-9]{40}$/', $finding['fingerprint'] ) ? $finding['fingerprint'] : Fingerprint::from_finding( $finding );
			$finding['fingerprint'] = $fp;
			if ( isset( $grouped[ $fp ] ) ) {
				$grouped[ $fp ]['occurrences'] = (int) $grouped[ $fp ]['occurrences'] + max( 1, (int) ( isset( $finding['occurrences'] ) ? $finding['occurrences'] : 1 ) );
				if ( SeverityManager::rank( $finding['severity'] ) < SeverityManager::rank( $grouped[ $fp ]['severity'] ) ) {
					$grouped[ $fp ]['severity'] = $finding['severity'];
				}
				continue;
			}
			$grouped[ $fp ] = $finding;
		}

		$si_table = Schema::table( 'snapshot_issues' );
		$seen_ids = array();

		foreach ( $grouped as $fp => $finding ) {
			$finding  = Redactor::redact( $finding );
			$category = sanitize_key( isset( $finding['category'] ) ? $finding['category'] : '' );
			$module   = sanitize_key( isset( $finding['module'] ) ? $finding['module'] : $category );
			$type     = isset( $finding['type'] ) && in_array( $finding['type'], Numbering::TYPES, true ) && 'SNP' !== $finding['type'] ? $finding['type'] : ModuleRegistry::default_type( $category );
			$severity = SeverityManager::normalize_severity( isset( $finding['severity'] ) ? $finding['severity'] : 'info' );
			$conf     = SeverityManager::normalize_confidence( isset( $finding['confidence'] ) ? $finding['confidence'] : 'likely' );
			$occ      = max( 1, (int) ( isset( $finding['occurrences'] ) ? $finding['occurrences'] : 1 ) );
			$has_occ  = ! empty( $finding['first_seen'] ) || ! empty( $finding['last_seen'] ) || $occ > 1;
			$existing = IssueRepository::get_by_fingerprint( $fp );

			$common = array(
				'category'         => $category,
				'pillar'           => isset( $finding['pillar'] ) && \Helix\Diagnostics\Pillars::is_valid( $finding['pillar'] ) ? $finding['pillar'] : \Helix\Diagnostics\Pillars::for_check( $category, isset( $finding['check'] ) ? (string) $finding['check'] : '' ),
				'module'           => $module,
				'check_slug'       => substr( sanitize_key( isset( $finding['check'] ) ? $finding['check'] : '' ), 0, 64 ),
				'severity'         => $severity,
				'confidence'       => $conf,
				'title'            => wp_strip_all_tags( (string) $finding['title'] ),
				'description'      => isset( $finding['description'] ) ? (string) $finding['description'] : '',
				'evidence'         => isset( $finding['evidence'] ) && is_array( $finding['evidence'] ) ? $finding['evidence'] : array(),
				'recommendation'   => isset( $finding['recommendation'] ) && is_array( $finding['recommendation'] ) ? $finding['recommendation'] : array(),
				'source'           => isset( $finding['source'] ) && is_array( $finding['source'] ) ? $finding['source'] : array(),
				'last_detected'    => $now,
				'last_snapshot_id' => $snapshot_id,
				'updated_at'       => $now,
			);
			if ( $has_occ && ! empty( $finding['first_seen'] ) ) {
				$common['evidence']['first_seen'] = $finding['first_seen'];
			}
			if ( $has_occ && ! empty( $finding['last_seen'] ) ) {
				$common['evidence']['last_seen'] = $finding['last_seen'];
			}

			if ( ! $existing ) {
				$number = Numbering::next( $type );
				if ( '' === $number ) {
					continue;
				}
				$data = array_merge(
					$common,
					array(
						'number'            => $number,
						'type'              => $type,
						'fingerprint'       => $fp,
						'status'            => 'new',
						'first_detected'    => $now,
						'occurrence_count'  => $occ,
						'detection_count'   => 1,
						'first_snapshot_id' => $snapshot_id,
						'notes'             => '',
						'history'           => array(
							self::history_entry( 'new', __( 'First detected.', 'helix' ), 0, $now ),
						),
					)
				);
				$id   = IssueRepository::insert( $data );
				if ( ! $id ) {
					// Possible race with a concurrent insert of the same fingerprint.
					$existing = IssueRepository::get_by_fingerprint( $fp );
					if ( ! $existing ) {
						continue;
					}
				} else {
					++$stats['new'];
					++$stats['open'];
					$seen_ids[ $id ] = array( $severity, 'new' );
					continue;
				}
			}

			$id      = (int) $existing['id'];
			$status  = (string) $existing['status'];
			$history = is_array( $existing['history'] ) ? $existing['history'] : array();
			$update  = $common;

			if ( (int) $existing['last_snapshot_id'] !== $snapshot_id ) {
				$update['detection_count']  = (int) $existing['detection_count'] + 1;
				$update['occurrence_count'] = $has_occ ? $occ : (int) $existing['occurrence_count'] + 1;
			} else {
				$update['occurrence_count'] = $has_occ ? $occ : (int) $existing['occurrence_count'];
			}

			if ( 'resolved' === $status ) {
				$update['status']      = 'reopened';
				$update['resolved_at'] = null;
				$history[]             = self::history_entry( 'reopened', __( 'Detected again after being resolved.', 'helix' ), 0, $now );
				++$stats['reopened'];
				$status = 'reopened';
			} elseif ( 'new' === $status && (int) $existing['last_snapshot_id'] !== $snapshot_id ) {
				$update['status'] = 'open';
				$history[]        = self::history_entry( 'open', __( 'Detected again.', 'helix' ), 0, $now );
				$status           = 'open';
			}
			if ( (string) $existing['severity'] !== $severity && ! in_array( $status, self::STICKY, true ) ) {
				/* translators: 1: old severity, 2: new severity */
				$history[] = self::history_entry( $status, sprintf( __( 'Severity changed from %1$s to %2$s.', 'helix' ), $existing['severity'], $severity ), 0, $now );
			}
			$update['history'] = array_slice( $history, -self::MAX_HISTORY );

			IssueRepository::update( $id, $update );
			if ( SeverityManager::is_open( $status ) ) {
				++$stats['open'];
			}
			$seen_ids[ $id ] = array( $severity, $status );
		}

		// Resolve open issues of checks that ran successfully but no longer report them.
		$stats['resolved'] = self::resolve_missing( $snapshot_id, $ran_checks, array_keys( $seen_ids ), $now );

		// Snapshot membership.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$si_table} WHERE snapshot_id = %d", $snapshot_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $seen_ids as $issue_id => $info ) {
			$wpdb->replace(
				$si_table,
				array(
					'snapshot_id' => $snapshot_id,
					'issue_id'    => (int) $issue_id,
					'severity'    => $info[0],
					'status'      => $info[1],
				),
				array( '%d', '%d', '%s', '%s' )
			);
		}

		/**
		 * Fires after issues were synchronised for a snapshot.
		 *
		 * @param int   $snapshot_id Snapshot id.
		 * @param array $stats       { new, reopened, resolved, open }.
		 * @param int[] $issue_ids   Detected issue ids.
		 */
		do_action( 'helix_issues_synced', $snapshot_id, $stats, array_keys( $seen_ids ) );

		return $stats;
	}

	/**
	 * Read [ module => [ checks ] ] of non-error checks from a snapshot's results.
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @return array
	 */
	private static function ran_checks_from_snapshot( $snapshot_id ) {
		global $wpdb;
		$table   = Schema::table( 'snapshots' );
		$results = Json::decode_array( $wpdb->get_var( $wpdb->prepare( "SELECT results FROM {$table} WHERE id = %d", (int) $snapshot_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out     = array();
		foreach ( $results as $result ) {
			if ( ! is_array( $result ) || empty( $result['module'] ) || empty( $result['check'] ) ) {
				continue;
			}
			if ( in_array( isset( $result['status'] ) ? $result['status'] : '', array( 'error' ), true ) ) {
				continue;
			}
			$out[ $result['module'] ][] = $result['check'];
		}
		return $out;
	}

	/**
	 * Resolve open issues whose check ran but did not report them.
	 *
	 * @param int    $snapshot_id Snapshot id.
	 * @param array  $ran_checks  [ module => [ check, … ] ].
	 * @param int[]  $seen_ids    Issue ids detected now.
	 * @param string $now         Now (UTC).
	 * @return int Resolved count.
	 */
	private static function resolve_missing( $snapshot_id, array $ran_checks, array $seen_ids, $now ) {
		global $wpdb;
		if ( empty( $ran_checks ) ) {
			return 0;
		}
		$table   = IssueRepository::table();
		$modules = array_map( 'sanitize_key', array_keys( $ran_checks ) );
		$ph      = implode( ', ', array_fill( 0, count( $modules ), '%s' ) );
		$open_ph = implode( ', ', array_fill( 0, count( SeverityManager::OPEN_STATUSES ), '%s' ) );
		$params  = array_merge( $modules, SeverityManager::OPEN_STATUSES );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT id, module, check_slug, status, history FROM {$table} WHERE module IN ({$ph}) AND status IN ({$open_ph})", $params ), ARRAY_A );
		$resolved = 0;
		$seen     = array_flip( array_map( 'intval', $seen_ids ) );

		foreach ( (array) $rows as $row ) {
			$id = (int) $row['id'];
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$checks = isset( $ran_checks[ $row['module'] ] ) ? (array) $ran_checks[ $row['module'] ] : array();
			// Only resolve when the issue's check completed in this scan (unknown check = module-level).
			if ( '' !== (string) $row['check_slug'] && ! in_array( $row['check_slug'], $checks, true ) ) {
				continue;
			}
			$history   = Json::decode_array( $row['history'] );
			$history[] = self::history_entry( 'resolved', __( 'Not detected in the latest scan.', 'helix' ), 0, $now );
			IssueRepository::update(
				$id,
				array(
					'status'      => 'resolved',
					'resolved_at' => $now,
					'updated_at'  => $now,
					'history'     => array_slice( $history, -self::MAX_HISTORY ),
				)
			);
			++$resolved;
		}
		return $resolved;
	}

	/**
	 * History entry.
	 *
	 * @param string $status  Status.
	 * @param string $note    Note.
	 * @param int    $user_id User id (0 = system).
	 * @param string $at      UTC datetime.
	 * @return array
	 */
	private static function history_entry( $status, $note, $user_id, $at ) {
		return array(
			'status'  => (string) $status,
			'at'      => (string) $at,
			'user_id' => (int) $user_id,
			'note'    => (string) $note,
		);
	}

	/**
	 * Change an issue's status (user action).
	 *
	 * @param int    $id     Issue id.
	 * @param string $status New status.
	 * @param string $note   Optional note.
	 * @return array|\WP_Error Issue REST shape.
	 */
	public static function set_status( $id, $status, $note = '' ) {
		$status = sanitize_key( (string) $status );
		if ( ! in_array( $status, SeverityManager::STATUSES, true ) ) {
			return new \WP_Error( 'helix_invalid_status', __( 'Invalid issue status.', 'helix' ), array( 'status' => 400 ) );
		}
		$issue = IssueRepository::get( (int) $id );
		if ( ! $issue ) {
			return new \WP_Error( 'helix_issue_not_found', __( 'Issue not found.', 'helix' ), array( 'status' => 404 ) );
		}
		$now     = gmdate( 'Y-m-d H:i:s' );
		$note    = sanitize_textarea_field( (string) $note );
		$history = is_array( $issue['history'] ) ? $issue['history'] : array();
		if ( $issue['status'] === $status && '' === $note ) {
			return IssueRepository::to_api( $issue );
		}
		$history[] = self::history_entry( $status, $note, get_current_user_id(), $now );
		$data      = array(
			'status'     => $status,
			'updated_at' => $now,
			'history'    => array_slice( $history, -self::MAX_HISTORY ),
		);
		if ( 'resolved' === $status ) {
			$data['resolved_at'] = $now;
		} elseif ( 'resolved' === $issue['status'] ) {
			$data['resolved_at'] = null;
		}
		IssueRepository::update( (int) $id, $data );
		/**
		 * Fires after an issue status was changed by a user.
		 *
		 * @param int    $id     Issue id.
		 * @param string $status New status.
		 * @param string $old    Old status.
		 */
		do_action( 'helix_issue_status_changed', (int) $id, $status, $issue['status'] );
		return IssueRepository::to_api( IssueRepository::get( (int) $id ) );
	}

	/**
	 * Update an issue's notes.
	 *
	 * @param int    $id    Issue id.
	 * @param string $notes Notes.
	 * @return array|\WP_Error Issue REST shape.
	 */
	public static function set_notes( $id, $notes ) {
		$issue = IssueRepository::get( (int) $id );
		if ( ! $issue ) {
			return new \WP_Error( 'helix_issue_not_found', __( 'Issue not found.', 'helix' ), array( 'status' => 404 ) );
		}
		$notes = sanitize_textarea_field( (string) $notes );
		$notes = function_exists( 'mb_substr' ) ? mb_substr( $notes, 0, 5000 ) : substr( $notes, 0, 5000 );
		IssueRepository::update(
			(int) $id,
			array(
				'notes'      => $notes,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return IssueRepository::to_api( IssueRepository::get( (int) $id ) );
	}
}
