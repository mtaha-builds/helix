<?php
/**
 * Compare two snapshots.
 *
 * @package Helix
 */

namespace Helix\Snapshots;

use Helix\Diagnostics\SnapshotData;

defined( 'ABSPATH' ) || exit;

/**
 * Computes issue, software and environment differences between two snapshots.
 *
 * The older snapshot is always "a" (baseline) and the newer one "b"; when the caller passes
 * them the other way round they are swapped and `swapped` is true.
 */
final class SnapshotComparison {

	/**
	 * Environment keys compared as software (not listed in environment_changes).
	 *
	 * @var string[]
	 */
	const SOFTWARE_KEYS = array( 'wp', 'php', 'plugins', 'themes', 'db_server', 'server', 'theme', 'theme_version' );

	/**
	 * Environment keys that are not meaningful to compare.
	 *
	 * @var string[]
	 */
	const IGNORED_KEYS = array( 'php_sapi' );

	/**
	 * Compare two snapshots.
	 *
	 * @param int $a_id Snapshot id A.
	 * @param int $b_id Snapshot id B.
	 * @return array|\WP_Error
	 */
	public static function compare( $a_id, $b_id ) {
		$a_id = (int) $a_id;
		$b_id = (int) $b_id;
		if ( $a_id <= 0 || $b_id <= 0 ) {
			return new \WP_Error( 'helix_compare_invalid', __( 'Choose two snapshots to compare.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( $a_id === $b_id ) {
			return new \WP_Error( 'helix_compare_same', __( 'Choose two different snapshots to compare.', 'helix' ), array( 'status' => 400 ) );
		}

		$a = SnapshotRepository::get( $a_id, true );
		$b = SnapshotRepository::get( $b_id, true );
		if ( ! $a || ! $b ) {
			return new \WP_Error( 'helix_snapshot_not_found', __( 'Snapshot not found.', 'helix' ), array( 'status' => 404 ) );
		}
		foreach ( array( $a, $b ) as $row ) {
			if ( 'complete' !== $row['status'] ) {
				return new \WP_Error( 'helix_snapshot_incomplete', __( 'Only completed snapshots can be compared.', 'helix' ), array( 'status' => 409 ) );
			}
		}

		$swapped = false;
		if ( $a['id'] > $b['id'] ) {
			$tmp     = $a;
			$a       = $b;
			$b       = $tmp;
			$swapped = true;
		}

		$issues = self::issues( $a, $b );
		$a_sum  = SnapshotData::summary( $a );
		$b_sum  = SnapshotData::summary( $b );
		$a_env  = is_array( $a['environment'] ) ? $a['environment'] : array();
		$b_env  = is_array( $b['environment'] ) ? $b['environment'] : array();

		return array(
			'a'                   => $a_sum,
			'b'                   => $b_sum,
			'swapped'             => $swapped,
			'score_change'        => ( null === $a_sum['score'] || null === $b_sum['score'] ) ? null : $b_sum['score'] - $a_sum['score'],
			'status_change'       => array(
				'from' => $a_sum['overall_status'],
				'to'   => $b_sum['overall_status'],
			),
			'counts_change'       => self::counts_change( $a_sum['counts'], $b_sum['counts'] ),
			'new'                 => $issues['new'],
			'resolved'            => $issues['resolved'],
			'reopened'            => $issues['reopened'],
			'persisting'          => $issues['persisting'],
			'not_compared'        => $issues['not_compared'],
			'severity_changes'    => $issues['severity_changes'],
			'software'            => self::software( $a_env, $b_env ),
			'environment_changes' => self::environment_changes( $a_env, $b_env ),
			'modules'             => array(
				'a'      => $a_sum['modules'],
				'b'      => $b_sum['modules'],
				'common' => array_values( array_intersect( $a_sum['modules'], $b_sum['modules'] ) ),
			),
		);
	}

	/**
	 * Severity count deltas (b − a).
	 *
	 * @param array $a Counts A.
	 * @param array $b Counts B.
	 * @return array
	 */
	private static function counts_change( array $a, array $b ) {
		$out = array();
		foreach ( array( 'critical', 'high', 'medium', 'low', 'info' ) as $sev ) {
			$out[ $sev ] = ( isset( $b[ $sev ] ) ? (int) $b[ $sev ] : 0 ) - ( isset( $a[ $sev ] ) ? (int) $a[ $sev ] : 0 );
		}
		return $out;
	}

	/**
	 * Issue differences.
	 *
	 * - new: in B, not in A, and not a reopened issue.
	 * - reopened: in B, not in A, recorded as reopened in B (or first seen before A).
	 * - resolved: in A, not in B, and B scanned the issue's module.
	 * - not_compared: in A, not in B, but B did not scan the issue's module.
	 *
	 * @param array $a Row A.
	 * @param array $b Row B.
	 * @return array
	 */
	private static function issues( array $a, array $b ) {
		$a_issues  = self::index( SnapshotRepository::issues( (int) $a['id'] ) );
		$b_issues  = self::index( SnapshotRepository::issues( (int) $b['id'] ) );
		$b_modules = is_array( $b['modules'] ) ? $b['modules'] : array();

		$out = array(
			'new'              => array(),
			'reopened'         => array(),
			'resolved'         => array(),
			'persisting'       => 0,
			'not_compared'     => 0,
			'severity_changes' => array(),
		);

		foreach ( $b_issues as $id => $issue ) {
			if ( isset( $a_issues[ $id ] ) ) {
				++$out['persisting'];
				$from = (string) $a_issues[ $id ]['severity'];
				$to   = (string) $issue['severity'];
				if ( $from !== $to ) {
					$out['severity_changes'][] = array(
						'issue'     => $issue,
						'from'      => $from,
						'to'        => $to,
						'direction' => self::rank( $to ) < self::rank( $from ) ? 'worse' : 'better',
					);
				}
				continue;
			}
			$seen_before = ! empty( $issue['first_snapshot_id'] ) && (int) $issue['first_snapshot_id'] < (int) $a['id'];
			if ( 'reopened' === $issue['status'] || $seen_before ) {
				$out['reopened'][] = $issue;
			} else {
				$out['new'][] = $issue;
			}
		}

		foreach ( $a_issues as $id => $issue ) {
			if ( isset( $b_issues[ $id ] ) ) {
				continue;
			}
			$module = '' !== (string) $issue['module'] ? (string) $issue['module'] : (string) $issue['category'];
			if ( in_array( $module, $b_modules, true ) ) {
				$out['resolved'][] = $issue;
			} else {
				++$out['not_compared'];
			}
		}
		return $out;
	}

	/**
	 * Index issues by id.
	 *
	 * @param array $issues Issues.
	 * @return array
	 */
	private static function index( array $issues ) {
		$out = array();
		foreach ( $issues as $issue ) {
			$out[ (int) $issue['id'] ] = $issue;
		}
		return $out;
	}

	/**
	 * Severity rank (0 = critical).
	 *
	 * @param string $severity Severity.
	 * @return int
	 */
	private static function rank( $severity ) {
		$pos = array_search( $severity, array( 'critical', 'high', 'medium', 'low', 'info' ), true );
		return false === $pos ? 5 : (int) $pos;
	}

	/**
	 * Software changes.
	 *
	 * @param array $a Environment A.
	 * @param array $b Environment B.
	 * @return array
	 */
	public static function software( array $a, array $b ) {
		return array(
			'core'    => self::from_to( $a, $b, 'wp' ),
			'php'     => self::from_to( $a, $b, 'php' ),
			'db'      => self::from_to( $a, $b, 'db_server' ),
			'server'  => self::from_to( $a, $b, 'server' ),
			'theme'   => array(
				'from'    => self::scalar( $a, 'theme' ) . ( '' !== self::scalar( $a, 'theme_version' ) ? ' ' . self::scalar( $a, 'theme_version' ) : '' ),
				'to'      => self::scalar( $b, 'theme' ) . ( '' !== self::scalar( $b, 'theme_version' ) ? ' ' . self::scalar( $b, 'theme_version' ) : '' ),
				'changed' => self::scalar( $a, 'theme' ) !== self::scalar( $b, 'theme' ) || self::scalar( $a, 'theme_version' ) !== self::scalar( $b, 'theme_version' ),
			),
			'plugins' => self::components(
				isset( $a['plugins'] ) && is_array( $a['plugins'] ) ? $a['plugins'] : array(),
				isset( $b['plugins'] ) && is_array( $b['plugins'] ) ? $b['plugins'] : array()
			),
			'themes'  => self::components(
				isset( $a['themes'] ) && is_array( $a['themes'] ) ? $a['themes'] : array(),
				isset( $b['themes'] ) && is_array( $b['themes'] ) ? $b['themes'] : array()
			),
		);
	}

	/**
	 * Scalar value as string.
	 *
	 * @param array  $env Environment.
	 * @param string $key Key.
	 * @return string
	 */
	private static function scalar( array $env, $key ) {
		if ( ! isset( $env[ $key ] ) || ! is_scalar( $env[ $key ] ) ) {
			return '';
		}
		if ( is_bool( $env[ $key ] ) ) {
			return $env[ $key ] ? 'yes' : 'no';
		}
		return (string) $env[ $key ];
	}

	/**
	 * { from, to, changed } for one key.
	 *
	 * @param array  $a   Environment A.
	 * @param array  $b   Environment B.
	 * @param string $key Key.
	 * @return array
	 */
	private static function from_to( array $a, array $b, $key ) {
		$from = self::scalar( $a, $key );
		$to   = self::scalar( $b, $key );
		return array(
			'from'    => $from,
			'to'      => $to,
			'changed' => $from !== $to,
		);
	}

	/**
	 * Plugin / theme inventory changes.
	 *
	 * Each item: { slug, name, from, to, change: added|removed|updated, active_from, active_to }.
	 * Activation-only changes are reported in environment_changes.
	 *
	 * @param array $a Inventory A ([ {slug,name,version,active} ]).
	 * @param array $b Inventory B.
	 * @return array
	 */
	public static function components( array $a, array $b ) {
		$a_map = self::component_map( $a );
		$b_map = self::component_map( $b );
		$out   = array();

		foreach ( $b_map as $slug => $item ) {
			if ( ! isset( $a_map[ $slug ] ) ) {
				$out[] = array(
					'slug'        => $slug,
					'name'        => $item['name'],
					'from'        => null,
					'to'          => $item['version'],
					'change'      => 'added',
					'active_from' => null,
					'active_to'   => $item['active'],
				);
				continue;
			}
			if ( $a_map[ $slug ]['version'] !== $item['version'] ) {
				$out[] = array(
					'slug'        => $slug,
					'name'        => $item['name'],
					'from'        => $a_map[ $slug ]['version'],
					'to'          => $item['version'],
					'change'      => 'updated',
					'direction'   => version_compare( $item['version'], $a_map[ $slug ]['version'], '>' ) ? 'up' : 'down',
					'active_from' => $a_map[ $slug ]['active'],
					'active_to'   => $item['active'],
				);
			}
		}
		foreach ( $a_map as $slug => $item ) {
			if ( ! isset( $b_map[ $slug ] ) ) {
				$out[] = array(
					'slug'        => $slug,
					'name'        => $item['name'],
					'from'        => $item['version'],
					'to'          => null,
					'change'      => 'removed',
					'active_from' => $item['active'],
					'active_to'   => null,
				);
			}
		}
		return $out;
	}

	/**
	 * Inventory keyed by slug.
	 *
	 * @param array $list Inventory.
	 * @return array
	 */
	private static function component_map( array $list ) {
		$out = array();
		foreach ( $list as $item ) {
			if ( ! is_array( $item ) || empty( $item['slug'] ) ) {
				continue;
			}
			$slug         = (string) $item['slug'];
			$out[ $slug ] = array(
				'name'    => isset( $item['name'] ) && '' !== (string) $item['name'] ? (string) $item['name'] : $slug,
				'version' => isset( $item['version'] ) ? (string) $item['version'] : '',
				'active'  => ! empty( $item['active'] ),
			);
		}
		return $out;
	}

	/**
	 * Scalar environment changes plus plugin/theme activation changes.
	 *
	 * @param array $a Environment A.
	 * @param array $b Environment B.
	 * @return array [ { key, label, from, to } ]
	 */
	public static function environment_changes( array $a, array $b ) {
		$out  = array();
		$keys = array_unique( array_merge( array_keys( $a ), array_keys( $b ) ) );
		foreach ( $keys as $key ) {
			if ( in_array( $key, self::SOFTWARE_KEYS, true ) || in_array( $key, self::IGNORED_KEYS, true ) ) {
				continue;
			}
			$from = array_key_exists( $key, $a ) ? $a[ $key ] : null;
			$to   = array_key_exists( $key, $b ) ? $b[ $key ] : null;
			if ( ( null !== $from && ! is_scalar( $from ) ) || ( null !== $to && ! is_scalar( $to ) ) ) {
				continue;
			}
			if ( $from === $to ) {
				continue;
			}
			$out[] = array(
				'key'   => (string) $key,
				'label' => self::env_label( $key ),
				'from'  => $from,
				'to'    => $to,
			);
		}

		foreach ( array( 'plugins', 'themes' ) as $list ) {
			$a_map = self::component_map( isset( $a[ $list ] ) && is_array( $a[ $list ] ) ? $a[ $list ] : array() );
			$b_map = self::component_map( isset( $b[ $list ] ) && is_array( $b[ $list ] ) ? $b[ $list ] : array() );
			foreach ( $b_map as $slug => $item ) {
				if ( isset( $a_map[ $slug ] ) && $a_map[ $slug ]['active'] !== $item['active'] ) {
					$out[] = array(
						'key'   => ( 'plugins' === $list ? 'plugin_active:' : 'theme_active:' ) . $slug,
						/* translators: %s: plugin or theme name */
						'label' => sprintf( 'plugins' === $list ? __( 'Plugin active: %s', 'helix' ) : __( 'Theme active: %s', 'helix' ), $item['name'] ),
						'from'  => $a_map[ $slug ]['active'],
						'to'    => $item['active'],
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Translated label of an environment key.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function env_label( $key ) {
		$labels = array(
			'name'                => __( 'Site name', 'helix' ),
			'url'                 => __( 'Site URL', 'helix' ),
			'wp'                  => __( 'WordPress version', 'helix' ),
			'php'                 => __( 'PHP version', 'helix' ),
			'theme'               => __( 'Active theme', 'helix' ),
			'theme_version'       => __( 'Theme version', 'helix' ),
			'active_plugins'      => __( 'Active plugins', 'helix' ),
			'server'              => __( 'Web server', 'helix' ),
			'multisite'           => __( 'Multisite', 'helix' ),
			'environment'         => __( 'Environment type', 'helix' ),
			'timezone'            => __( 'Timezone', 'helix' ),
			'php_sapi'            => __( 'PHP SAPI', 'helix' ),
			'memory_limit'        => __( 'PHP memory limit', 'helix' ),
			'max_execution_time'  => __( 'Max execution time', 'helix' ),
			'upload_max_filesize' => __( 'Upload max file size', 'helix' ),
			'post_max_size'       => __( 'Post max size', 'helix' ),
			'wp_memory_limit'     => __( 'WP memory limit', 'helix' ),
			'db_server'           => __( 'Database server', 'helix' ),
			'db_charset'          => __( 'Database charset', 'helix' ),
			'locale'              => __( 'Site language', 'helix' ),
			'https'               => __( 'HTTPS', 'helix' ),
			'permalink_structure' => __( 'Permalink structure', 'helix' ),
			'object_cache'        => __( 'Persistent object cache', 'helix' ),
			'wp_debug'            => __( 'WP_DEBUG', 'helix' ),
		);
		return isset( $labels[ $key ] ) ? $labels[ $key ] : ucwords( str_replace( '_', ' ', (string) $key ) );
	}
}
