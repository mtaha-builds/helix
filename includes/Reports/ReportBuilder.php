<?php
/**
 * Assembles the structured report of a snapshot (sections A–F).
 *
 * @package Helix
 */

namespace Helix\Reports;

use Helix\Core\Settings;
use Helix\Diagnostics\ModuleRegistry;
use Helix\Diagnostics\SnapshotData;
use Helix\Issues\SeverityManager;
use Helix\Security\Redactor;
use Helix\Snapshots\SnapshotComparison;
use Helix\Snapshots\SnapshotRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Builds a redacted, export-ready report array.
 *
 * A website information · B health summary · C technical environment · D findings
 * (grouped by severity, then category) · E recommendations · F scan limitations.
 */
final class ReportBuilder {

	/**
	 * Report format version.
	 */
	const VERSION = '2.0';

	/**
	 * Statuses excluded from the findings section (still listed separately).
	 *
	 * @var string[]
	 */
	const EXCLUDED_STATUSES = array( 'ignored', 'false_positive', 'accepted_risk', 'resolved' );

	/**
	 * Build the report.
	 *
	 * @param int   $snapshot_id Snapshot id.
	 * @param array $opts        { include_results: bool (default true) }.
	 * @return array|\WP_Error
	 */
	public static function build( $snapshot_id, array $opts = array() ) {
		$opts = array_merge( array( 'include_results' => true ), $opts );
		$row  = SnapshotRepository::get( (int) $snapshot_id, true );
		if ( ! $row ) {
			return new \WP_Error( 'helix_snapshot_not_found', __( 'Snapshot not found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( 'complete' !== $row['status'] ) {
			return new \WP_Error( 'helix_snapshot_incomplete', __( 'Reports are available for completed snapshots only.', 'helix' ), array( 'status' => 409 ) );
		}

		$summary     = SnapshotData::summary( $row );
		$extra       = is_array( $row['summary'] ) ? $row['summary'] : array();
		$environment = is_array( $row['environment'] ) ? $row['environment'] : array();
		$results     = is_array( $row['results'] ) ? array_values( $row['results'] ) : array();
		$issues      = array();
		$excluded    = array();

		foreach ( SnapshotRepository::issues( (int) $row['id'] ) as $issue ) {
			$item = self::issue( $issue );
			if ( in_array( $item['status'], self::EXCLUDED_STATUSES, true ) ) {
				$excluded[] = $item;
			} else {
				$issues[] = $item;
			}
		}
		usort( $issues, array( __CLASS__, 'sort_issues' ) );
		usort( $excluded, array( __CLASS__, 'sort_issues' ) );

		$report = array(
			'report_version'  => self::VERSION,
			'generator'       => array(
				'name'    => 'Helix',
				'version' => defined( 'HELIX_VERSION' ) ? HELIX_VERSION : '',
			),
			'generated_at'    => gmdate( 'c' ),
			'snapshot'        => $summary,
			'site'            => self::site( $environment, $summary ),
			'health'          => self::health( $summary, $extra, $issues, $results ),
			'environment'     => self::environment( $environment ),
			'findings'        => self::group( $issues ),
			'issues'          => $issues,
			'excluded'        => $excluded,
			'recommendations' => self::recommendations( $issues ),
			'limitations'     => SnapshotData::limitations( $results ),
			'checks'          => self::checks( $results ),
			'notes'           => self::notes(),
		);
		if ( $opts['include_results'] ) {
			$report['results'] = $results;
		}

		/**
		 * Filters the report before redaction and export.
		 *
		 * @param array $report      Report.
		 * @param int   $snapshot_id Snapshot id.
		 */
		$report = apply_filters( 'helix_report_data', $report, (int) $row['id'] );

		return Redactor::redact(
			$report,
			array(
				'emails' => (bool) Settings::get( 'redact_emails' ),
				'paths'  => true,
			)
		);
	}

	/**
	 * Issue shape used in reports.
	 *
	 * @param array $issue Issue (SnapshotRepository::issue_for_snapshot shape).
	 * @return array
	 */
	public static function issue( array $issue ) {
		$source = is_array( $issue['source'] ) ? $issue['source'] : array();
		$rec    = is_array( $issue['recommendation'] ) ? $issue['recommendation'] : array();
		return array(
			'id'               => (int) $issue['id'],
			'number'           => (string) $issue['number'],
			'type'             => (string) $issue['type'],
			'category'         => (string) $issue['category'],
			'category_label'   => (string) $issue['category_label'],
			'module'           => (string) $issue['module'],
			'check'            => (string) $issue['check'],
			'severity'         => (string) $issue['severity'],
			'severity_label'   => self::severity_label( $issue['severity'] ),
			'confidence'       => (string) $issue['confidence'],
			'confidence_label' => self::confidence_label( $issue['confidence'] ),
			'title'            => (string) $issue['title'],
			'description'      => (string) $issue['description'],
			'status'           => (string) $issue['status'],
			'status_label'     => self::status_label( $issue['status'] ),
			'current_status'   => isset( $issue['current_status'] ) ? (string) $issue['current_status'] : (string) $issue['status'],
			'first_detected'   => $issue['first_detected'],
			'last_detected'    => $issue['last_detected'],
			'occurrence_count' => (int) $issue['occurrence_count'],
			'detection_count'  => (int) $issue['detection_count'],
			'file'             => isset( $source['file'] ) ? (string) $source['file'] : '',
			'line'             => isset( $source['line'] ) ? (int) $source['line'] : 0,
			'source'           => $source,
			'evidence'         => is_array( $issue['evidence'] ) ? $issue['evidence'] : array(),
			'recommendation'   => $rec,
			'notes'            => isset( $issue['notes'] ) ? (string) $issue['notes'] : '',
		);
	}

	/**
	 * Sort by severity, then category order, then number.
	 *
	 * @param array $a Issue A.
	 * @param array $b Issue B.
	 * @return int
	 */
	public static function sort_issues( $a, $b ) {
		$sa = SeverityManager::rank( $a['severity'] );
		$sb = SeverityManager::rank( $b['severity'] );
		if ( $sa !== $sb ) {
			return $sa < $sb ? -1 : 1;
		}
		$order = ModuleRegistry::category_slugs();
		$ca    = array_search( $a['category'], $order, true );
		$cb    = array_search( $b['category'], $order, true );
		$ca    = false === $ca ? 99 : $ca;
		$cb    = false === $cb ? 99 : $cb;
		if ( $ca !== $cb ) {
			return $ca < $cb ? -1 : 1;
		}
		return strcmp( $a['number'], $b['number'] );
	}

	/**
	 * Section A: website information.
	 *
	 * @param array $env     Environment.
	 * @param array $summary SnapshotSummary.
	 * @return array
	 */
	private static function site( array $env, array $summary ) {
		$get = static function ( $key ) use ( $env ) {
			return isset( $env[ $key ] ) && is_scalar( $env[ $key ] ) ? $env[ $key ] : '';
		};
		return array(
			'name'           => (string) $get( 'name' ),
			'url'            => (string) $get( 'url' ),
			'wp'             => '' !== (string) $get( 'wp' ) ? (string) $get( 'wp' ) : $summary['wp_version'],
			'php'            => '' !== (string) $get( 'php' ) ? (string) $get( 'php' ) : $summary['php_version'],
			'theme'          => (string) $get( 'theme' ),
			'theme_version'  => (string) $get( 'theme_version' ),
			'active_plugins' => (int) $get( 'active_plugins' ),
			'server'         => (string) $get( 'server' ),
			'multisite'      => (bool) $get( 'multisite' ),
			'environment'    => (string) $get( 'environment' ),
			'timezone'       => (string) $get( 'timezone' ),
			'locale'         => (string) $get( 'locale' ),
		);
	}

	/**
	 * Section B: health summary.
	 *
	 * @param array $summary SnapshotSummary.
	 * @param array $extra   Stored summary JSON.
	 * @param array $issues  Report issues (open).
	 * @param array $results Check results.
	 * @return array
	 */
	private static function health( array $summary, array $extra, array $issues, array $results ) {
		$checks = $summary['checks'];
		$passed = (int) $checks['pass'];
		$failed = (int) $checks['fail'] + (int) $checks['error'];
		return array(
			'score'        => $summary['score'],
			'status'       => (string) $summary['overall_status'],
			'status_label' => SeverityManager::label( (string) $summary['overall_status'] ),
			'counts'       => $summary['counts'],
			'open_issues'  => count( $issues ),
			'checks'       => $checks,
			'total_checks' => (int) $checks['total'],
			'passed'       => $passed,
			'failed'       => $failed,
			'warnings'     => (int) $checks['warn'],
			'skipped'      => (int) $checks['skip'] + (int) $checks['na'],
			'sync'         => isset( $extra['sync'] ) && is_array( $extra['sync'] ) ? $extra['sync'] : null,
			'modules'      => array_map( array( ModuleRegistry::class, 'label' ), $summary['modules'] ),
			'duration_ms'  => (int) $summary['duration_ms'],
			'limitations'  => count( SnapshotData::limitations( $results ) ),
		);
	}

	/**
	 * Section C: technical environment.
	 *
	 * @param array $env Environment.
	 * @return array { values, groups: [ {title, rows:[[label,value]]} ], plugins, themes }
	 */
	private static function environment( array $env ) {
		$display = static function ( $value ) {
			if ( is_bool( $value ) ) {
				return $value ? __( 'Yes', 'helix' ) : __( 'No', 'helix' );
			}
			if ( null === $value || '' === $value ) {
				return __( 'Not available', 'helix' );
			}
			return is_scalar( $value ) ? (string) $value : '';
		};
		$groups  = array(
			__( 'WordPress', 'helix' )    => array( 'wp', 'url', 'multisite', 'environment', 'locale', 'timezone', 'permalink_structure', 'https', 'wp_memory_limit', 'wp_debug', 'object_cache', 'theme', 'theme_version', 'active_plugins' ),
			__( 'Server & PHP', 'helix' ) => array( 'php', 'php_sapi', 'server', 'memory_limit', 'max_execution_time', 'upload_max_filesize', 'post_max_size' ),
			__( 'Database', 'helix' )     => array( 'db_server', 'db_charset' ),
		);
		$used    = array( 'name', 'plugins', 'themes' );
		$out     = array();
		foreach ( $groups as $title => $keys ) {
			$rows = array();
			foreach ( $keys as $key ) {
				$used[] = $key;
				if ( array_key_exists( $key, $env ) && is_scalar( $env[ $key ] ) ) {
					$rows[] = array( SnapshotComparison::env_label( $key ), $display( $env[ $key ] ) );
				}
			}
			if ( $rows ) {
				$out[] = array(
					'title' => $title,
					'rows'  => $rows,
				);
			}
		}
		$other = array();
		foreach ( $env as $key => $value ) {
			if ( ! in_array( $key, $used, true ) && is_scalar( $value ) ) {
				$other[] = array( SnapshotComparison::env_label( $key ), $display( $value ) );
			}
		}
		if ( $other ) {
			$out[] = array(
				'title' => __( 'Other', 'helix' ),
				'rows'  => $other,
			);
		}

		$list = static function ( $items ) {
			$res = array();
			foreach ( (array) $items as $item ) {
				if ( is_array( $item ) && ! empty( $item['slug'] ) ) {
					$res[] = array(
						'slug'    => (string) $item['slug'],
						'name'    => isset( $item['name'] ) ? (string) $item['name'] : (string) $item['slug'],
						'version' => isset( $item['version'] ) ? (string) $item['version'] : '',
						'active'  => ! empty( $item['active'] ),
					);
				}
			}
			usort(
				$res,
				static function ( $a, $b ) {
					if ( $a['active'] !== $b['active'] ) {
						return $a['active'] ? -1 : 1;
					}
					return strcasecmp( $a['name'], $b['name'] );
				}
			);
			return $res;
		};

		return array(
			'values'  => $env,
			'groups'  => $out,
			'plugins' => $list( isset( $env['plugins'] ) ? $env['plugins'] : array() ),
			'themes'  => $list( isset( $env['themes'] ) ? $env['themes'] : array() ),
		);
	}

	/**
	 * Section D: findings grouped by severity, then category.
	 *
	 * @param array $issues Sorted issues.
	 * @return array { total, groups: [ {severity,label,count,categories:[{category,label,count,issues}]} ] }
	 */
	private static function group( array $issues ) {
		$groups = array();
		foreach ( SeverityManager::SEVERITIES as $sev ) {
			$cats = array();
			foreach ( $issues as $issue ) {
				if ( $issue['severity'] !== $sev ) {
					continue;
				}
				$cat = $issue['category'];
				if ( ! isset( $cats[ $cat ] ) ) {
					$cats[ $cat ] = array(
						'category' => $cat,
						'label'    => $issue['category_label'],
						'count'    => 0,
						'issues'   => array(),
					);
				}
				++$cats[ $cat ]['count'];
				$cats[ $cat ]['issues'][] = $issue;
			}
			if ( $cats ) {
				$count = 0;
				foreach ( $cats as $c ) {
					$count += $c['count'];
				}
				$groups[] = array(
					'severity'   => $sev,
					'label'      => self::severity_label( $sev ),
					'count'      => $count,
					'categories' => array_values( $cats ),
				);
			}
		}
		return array(
			'total'  => count( $issues ),
			'groups' => $groups,
		);
	}

	/**
	 * Section E: recommendations ordered by priority.
	 *
	 * @param array $issues Sorted issues.
	 * @return array
	 */
	private static function recommendations( array $issues ) {
		$out = array();
		foreach ( $issues as $issue ) {
			$rec = $issue['recommendation'];
			if ( empty( $rec ) || ( empty( $rec['how'] ) && empty( $rec['what'] ) ) ) {
				continue;
			}
			$priority = isset( $rec['priority'] ) ? SeverityManager::normalize_severity( $rec['priority'] ) : $issue['severity'];
			$out[]    = array(
				'issue'              => $issue['number'],
				'title'              => $issue['title'],
				'category_label'     => $issue['category_label'],
				'severity'           => $issue['severity'],
				'priority'           => $priority,
				'priority_label'     => self::severity_label( $priority ),
				'what'               => isset( $rec['what'] ) && is_scalar( $rec['what'] ) ? (string) $rec['what'] : '',
				'why'                => isset( $rec['why'] ) && is_scalar( $rec['why'] ) ? (string) $rec['why'] : '',
				'impact'             => isset( $rec['impact'] ) && is_scalar( $rec['impact'] ) ? (string) $rec['impact'] : '',
				'how'                => isset( $rec['how'] ) && is_scalar( $rec['how'] ) ? (string) $rec['how'] : '',
				'current'            => isset( $rec['current'] ) && is_scalar( $rec['current'] ) ? (string) $rec['current'] : '',
				'suggested'          => isset( $rec['suggested'] ) && is_scalar( $rec['suggested'] ) ? (string) $rec['suggested'] : '',
				'where'              => isset( $rec['where'] ) && is_scalar( $rec['where'] ) ? (string) $rec['where'] : '',
				'developer_required' => ! empty( $rec['developer_required'] ),
				'hosting_access'     => ! empty( $rec['hosting_access'] ),
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				$pa = SeverityManager::rank( $a['priority'] );
				$pb = SeverityManager::rank( $b['priority'] );
				if ( $pa !== $pb ) {
					return $pa < $pb ? -1 : 1;
				}
				return strcmp( $a['issue'], $b['issue'] );
			}
		);
		return $out;
	}

	/**
	 * Per-module check counters.
	 *
	 * @param array $results Results.
	 * @return array [ {module,label,total,pass,warn,fail,info,skip,na,error} ]
	 */
	private static function checks( array $results ) {
		$out = array();
		foreach ( $results as $r ) {
			if ( ! is_array( $r ) || empty( $r['module'] ) ) {
				continue;
			}
			$m = (string) $r['module'];
			if ( ! isset( $out[ $m ] ) ) {
				$out[ $m ] = array_merge(
					array(
						'module' => $m,
						'label'  => ModuleRegistry::label( $m ),
					),
					SnapshotData::empty_checks()
				);
			}
			++$out[ $m ]['total'];
			$status = isset( $r['status'] ) ? (string) $r['status'] : 'info';
			if ( isset( $out[ $m ][ $status ] ) && 'total' !== $status ) {
				++$out[ $m ][ $status ];
			}
		}
		return array_values( $out );
	}

	/**
	 * Standing notes printed with every report.
	 *
	 * @return string[]
	 */
	public static function notes() {
		return array(
			__( 'This report lists what Helix could observe at the time of the scan. An empty section is not proof that the site has no problems: some errors are never written to a log, and some checks could not run (see Scan limitations).', 'helix' ),
			__( 'Security findings are indicators and configuration observations, not confirmed vulnerabilities unless marked "Confirmed". Helix does not provide complete malware protection.', 'helix' ),
			__( 'Performance values are server-side measurements taken by the site itself. They are not a Lighthouse or Core Web Vitals score.', 'helix' ),
			__( 'Sensitive values (passwords, keys, tokens, cookies) and absolute server paths are redacted from this report.', 'helix' ),
		);
	}

	/**
	 * Severity label.
	 *
	 * @param string $severity Severity.
	 * @return string
	 */
	public static function severity_label( $severity ) {
		$labels = array(
			'critical' => __( 'Critical', 'helix' ),
			'high'     => __( 'High', 'helix' ),
			'medium'   => __( 'Medium', 'helix' ),
			'low'      => __( 'Low', 'helix' ),
			'info'     => __( 'Info', 'helix' ),
		);
		return isset( $labels[ $severity ] ) ? $labels[ $severity ] : ucfirst( (string) $severity );
	}

	/**
	 * Confidence label.
	 *
	 * @param string $confidence Confidence.
	 * @return string
	 */
	public static function confidence_label( $confidence ) {
		$labels = array(
			'confirmed'     => __( 'Confirmed', 'helix' ),
			'likely'        => __( 'Likely', 'helix' ),
			'possible'      => __( 'Possible', 'helix' ),
			'informational' => __( 'Informational', 'helix' ),
		);
		return isset( $labels[ $confidence ] ) ? $labels[ $confidence ] : ucfirst( (string) $confidence );
	}

	/**
	 * Issue status label.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'new'            => __( 'New', 'helix' ),
			'open'           => __( 'Open', 'helix' ),
			'investigating'  => __( 'Investigating', 'helix' ),
			'resolved'       => __( 'Resolved', 'helix' ),
			'reopened'       => __( 'Reopened', 'helix' ),
			'ignored'        => __( 'Ignored', 'helix' ),
			'false_positive' => __( 'False positive', 'helix' ),
			'accepted_risk'  => __( 'Accepted risk', 'helix' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : ucfirst( str_replace( '_', ' ', (string) $status ) );
	}

	/**
	 * Check status label.
	 *
	 * @param string $status Check status.
	 * @return string
	 */
	public static function check_status_label( $status ) {
		$labels = array(
			'pass'  => __( 'Passed', 'helix' ),
			'warn'  => __( 'Warning', 'helix' ),
			'fail'  => __( 'Failed', 'helix' ),
			'info'  => __( 'Info', 'helix' ),
			'skip'  => __( 'Skipped', 'helix' ),
			'na'    => __( 'Not applicable', 'helix' ),
			'error' => __( 'Error', 'helix' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : (string) $status;
	}

	/**
	 * Evidence flattened to "key: value" strings (for text-based exports).
	 *
	 * @param array  $evidence Evidence.
	 * @param string $prefix   Key prefix.
	 * @param int    $limit    Max entries.
	 * @return string[]
	 */
	public static function flatten_evidence( array $evidence, $prefix = '', $limit = 12 ) {
		$out = array();
		foreach ( $evidence as $key => $value ) {
			if ( count( $out ) >= $limit ) {
				$out[] = '…';
				break;
			}
			$label = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( is_array( $value ) ) {
				$is_list = array_keys( $value ) === range( 0, count( $value ) - 1 );
				$scalars = $is_list && count( array_filter( $value, 'is_scalar' ) ) === count( $value );
				if ( $scalars ) {
					$shown = array_slice( $value, 0, 8 );
					$text  = implode( ', ', array_map( array( __CLASS__, 'scalar_text' ), $shown ) );
					if ( count( $value ) > 8 ) {
						/* translators: %d: number of further items */
						$text .= ' ' . sprintf( __( '(+%d more)', 'helix' ), count( $value ) - 8 );
					}
					$out[] = $label . ': ' . $text;
				} else {
					$out = array_merge( $out, self::flatten_evidence( $value, $label, $limit - count( $out ) ) );
				}
				continue;
			}
			$out[] = $label . ': ' . self::scalar_text( $value );
		}
		return array_slice( $out, 0, $limit + 1 );
	}

	/**
	 * Scalar as display text.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function scalar_text( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		if ( null === $value ) {
			return 'null';
		}
		$text = is_scalar( $value ) ? (string) $value : '';
		if ( strlen( $text ) > 300 ) {
			$text = ( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 300 ) : substr( $text, 0, 300 ) ) . '…';
		}
		return $text;
	}
}
