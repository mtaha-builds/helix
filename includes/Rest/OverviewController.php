<?php
/**
 * GET /overview.
 *
 * @package Helix
 */

namespace Helix\Rest;

use Helix\Diagnostics\ModuleRegistry;
use Helix\Diagnostics\ScanManager;
use Helix\Diagnostics\SnapshotData;
use Helix\Helpers\Environment;
use Helix\Issues\IssueRepository;
use Helix\Issues\SeverityManager;

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard data in one request.
 */
class OverviewController extends RestController {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/overview',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_overview' ),
					'permission_callback' => array( $this, 'permission' ),
				),
			)
		);
	}

	/**
	 * Callback.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_overview() {
		return $this->respond( self::build() );
	}

	/**
	 * Build the overview payload.
	 *
	 * @return array
	 */
	public static function build() {
		$latest_row = SnapshotData::latest_complete();
		$running    = ScanManager::running();
		$recent     = SnapshotData::recent_complete( 50 );

		// Open issues: all open rows are needed for the live score (open issues only, indexed by status).
		$open_rows  = IssueRepository::open_counts_by_category();
		$open_list  = array();
		$counts     = array_fill_keys( SeverityManager::SEVERITIES, 0 );
		$by_cat     = array();
		$open_total = 0;
		foreach ( $open_rows as $row ) {
			$sev                          = SeverityManager::normalize_severity( $row['severity'] );
			$counts[ $sev ]              += $row['n'];
			$open_total                  += $row['n'];
			$by_cat[ $row['category'] ][] = $row;
			for ( $i = 0; $i < $row['n']; $i++ ) {
				$open_list[] = array(
					'severity'   => $sev,
					'confidence' => $row['confidence'],
					'status'     => 'open',
				);
			}
		}
		$status_counts = IssueRepository::status_counts();

		if ( $latest_row ) {
			$score  = SeverityManager::score( $open_list );
			$status = SeverityManager::status( $open_list );
		} else {
			$score  = null;
			$status = 'unknown';
		}

		// Categories.
		$categories = array();
		foreach ( ModuleRegistry::categories() as $slug => $info ) {
			$last = null;
			foreach ( $recent as $snap ) {
				if ( is_array( $snap['modules'] ) && in_array( $slug, $snap['modules'], true ) ) {
					$last = $snap;
					break;
				}
			}
			$cat_list   = array();
			$cat_counts = array_fill_keys( SeverityManager::SEVERITIES, 0 );
			$cat_open   = 0;
			foreach ( isset( $by_cat[ $slug ] ) ? $by_cat[ $slug ] : array() as $row ) {
				$sev                 = SeverityManager::normalize_severity( $row['severity'] );
				$cat_counts[ $sev ] += $row['n'];
				$cat_open           += $row['n'];
				$cat_list[]          = array(
					'severity'   => $sev,
					'confidence' => $row['confidence'],
					'status'     => 'open',
				);
			}
			$module_checks = ( $last && isset( $last['summary']['modules'][ $slug ] ) ) ? $last['summary']['modules'][ $slug ] : null;
			$module        = ModuleRegistry::get( $slug );
			$categories[]  = array(
				'slug'          => $slug,
				'label'         => $module ? ModuleRegistry::label( $slug ) : $info[0],
				'description'   => $info[1],
				'available'     => null !== $module,
				'status'        => $last ? SeverityManager::status( $cat_list ) : 'unknown',
				'open_issues'   => $cat_open,
				'counts'        => $cat_counts,
				'last_scan'     => $last ? IssueRepository::iso( $last['completed_at'] ) : null,
				'checks_total'  => $module_checks ? (int) $module_checks['total'] : 0,
				'checks_passed' => $module_checks ? (int) $module_checks['pass'] : 0,
			);
		}

		// Trend: last 12, oldest first.
		$trend = array();
		foreach ( array_reverse( array_slice( $recent, 0, 12 ) ) as $snap ) {
			$trend[] = array(
				'snapshot_id' => (int) $snap['id'],
				'number'      => $snap['number'],
				'created_at'  => IssueRepository::iso( $snap['created_at'] ),
				'score'       => null === $snap['health_score'] ? null : (int) $snap['health_score'],
				'status'      => $snap['overall_status'],
			);
		}

		// Recent open issues.
		$recent_issues = array();
		$query         = IssueRepository::query(
			array(
				'status'   => 'active',
				'orderby'  => 'first_detected',
				'order'    => 'desc',
				'per_page' => 5,
			)
		);
		foreach ( $query['items'] as $row ) {
			$recent_issues[] = IssueRepository::to_api( $row );
		}

		$latest  = $latest_row ? SnapshotData::summary( $latest_row ) : null;
		$checks  = $latest ? $latest['checks'] : SnapshotData::empty_checks();
		$updates = self::updates();

		$security    = 0;
		$performance = 0;
		$errors      = 0;
		foreach ( $by_cat as $cat => $rows ) {
			$n = 0;
			foreach ( $rows as $row ) {
				$n += $row['n'];
			}
			if ( 'security' === $cat || 'files' === $cat ) {
				$security += $n;
			} elseif ( 'performance' === $cat ) {
				$performance += $n;
			} elseif ( 'errors' === $cat ) {
				$errors += $n;
			}
		}

		return array(
			'site'          => Environment::site_info(),
			'latest'        => $latest,
			'running_scan'  => $running ? ScanManager::progress( $running ) : null,
			'health'        => array(
				'score'  => $score,
				'status' => $status,
				'label'  => SeverityManager::label( $status ),
			),
			'counts'        => array_merge(
				$counts,
				array(
					'open'     => $open_total,
					'resolved' => isset( $status_counts['resolved'] ) ? (int) $status_counts['resolved'] : 0,
				)
			),
			'cards'         => array(
				'errors'        => $errors,
				'warnings'      => (int) $checks['warn'],
				'security'      => $security,
				'performance'   => $performance,
				'updates'       => ( $updates['core']['available'] ? 1 : 0 ) + $updates['plugins'] + $updates['themes'],
				'passed_checks' => (int) $checks['pass'],
				'failed_checks' => (int) $checks['fail'] + (int) $checks['error'],
				'total_checks'  => (int) $checks['total'],
			),
			'categories'    => $categories,
			'trend'         => $trend,
			'recent_issues' => $recent_issues,
			'updates'       => $updates,
		);
	}

	/**
	 * Update counts from the update transients (no remote calls).
	 *
	 * @return array
	 */
	public static function updates() {
		$core_t    = get_site_transient( 'update_core' );
		$plugins_t = get_site_transient( 'update_plugins' );
		$themes_t  = get_site_transient( 'update_themes' );

		$core         = array(
			'available' => false,
			'version'   => null,
		);
		$translations = 0;
		if ( is_object( $core_t ) && ! empty( $core_t->updates ) && is_array( $core_t->updates ) ) {
			foreach ( $core_t->updates as $update ) {
				if ( is_object( $update ) && isset( $update->response ) && 'upgrade' === $update->response ) {
					$core = array(
						'available' => true,
						'version'   => isset( $update->current ) ? (string) $update->current : ( isset( $update->version ) ? (string) $update->version : null ),
					);
					break;
				}
			}
		}
		if ( is_object( $core_t ) && ! empty( $core_t->translations ) ) {
			$translations += count( (array) $core_t->translations );
		}

		$plugins = 0;
		if ( is_object( $plugins_t ) && ! empty( $plugins_t->response ) ) {
			$plugins = count( (array) $plugins_t->response );
		}
		if ( is_object( $plugins_t ) && ! empty( $plugins_t->translations ) ) {
			$translations += count( (array) $plugins_t->translations );
		}
		$themes = 0;
		if ( is_object( $themes_t ) && ! empty( $themes_t->response ) ) {
			$themes = count( (array) $themes_t->response );
		}
		if ( is_object( $themes_t ) && ! empty( $themes_t->translations ) ) {
			$translations += count( (array) $themes_t->translations );
		}

		return array(
			'core'         => $core,
			'plugins'      => $plugins,
			'themes'       => $themes,
			'translations' => $translations,
			'checked_at'   => ( is_object( $plugins_t ) && ! empty( $plugins_t->last_checked ) ) ? gmdate( 'c', (int) $plugins_t->last_checked ) : null,
		);
	}
}
