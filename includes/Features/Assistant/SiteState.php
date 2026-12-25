<?php
/**
 * Read-only view of the site's Helix data used to ground answers.
 *
 * @package Helix
 */

namespace Helix\Features\Assistant;

use Helix\Core\Events;
use Helix\Core\Schema;
use Helix\Diagnostics\Pillars;
use Helix\Features\FeatureRegistry;
use Helix\Helpers\Http;
use Helix\Issues\IssueRepository;
use Helix\Issues\SeverityManager;
use Helix\Knowledge\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Snapshots, rating, issues, environment and recent changes.
 */
final class SiteState {

	const SEV_ORDER = array( 'critical', 'high', 'medium', 'low', 'info' );

	/**
	 * Table name helper.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	private static function t( $name ) {
		global $wpdb;
		return class_exists( Schema::class ) && method_exists( Schema::class, 'table' ) ? Schema::table( $name ) : $wpdb->prefix . 'hlx_' . $name;
	}

	/**
	 * Latest complete snapshots (newest first).
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public static function snapshots( $limit = 2 ) {
		global $wpdb;
		$table = self::t( 'snapshots' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, number, type, status, created_at, completed_at, health_score, overall_status, wp_version, php_version FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d", 'complete', (int) $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Rating from the Site rating feature when available, else the latest scan score.
	 *
	 * @return array { score|null, grade|null, pillars[ {id,label,score} ], source }
	 */
	public static function rating() {
		$labels = Pillars::labels();
		if ( class_exists( '\Helix\Features\SiteRating\Rating' ) && FeatureRegistry::is_enabled( 'site-rating' ) ) {
			try {
				$r       = \Helix\Features\SiteRating\Rating::current();
				$pillars = array();
				foreach ( isset( $r['pillars'] ) ? (array) $r['pillars'] : array() as $row ) {
					if ( isset( $row['id'] ) ) {
						$pillars[] = array(
							'id'    => (string) $row['id'],
							'label' => isset( $labels[ $row['id'] ] ) ? $labels[ $row['id'] ] : (string) $row['id'],
							'score' => isset( $row['score'] ) && null !== $row['score'] ? (int) $row['score'] : null,
						);
					}
				}
				if ( isset( $r['score'] ) && null !== $r['score'] ) {
					return array(
						'score'   => (int) $r['score'],
						'grade'   => isset( $r['grade'] ) ? (string) $r['grade'] : null,
						'pillars' => $pillars,
						'source'  => 'rating',
					);
				}
			} catch ( \Throwable $e ) {
				unset( $e ); // Fall back to the scan score.
			}
		}
		$snaps = self::snapshots( 1 );
		return array(
			'score'   => $snaps && null !== $snaps[0]['health_score'] ? (int) $snaps[0]['health_score'] : null,
			'grade'   => null,
			'pillars' => array(),
			'source'  => 'scan',
		);
	}

	/**
	 * Open issues, most severe first.
	 *
	 * @param array $args pillar, limit, since (UTC datetime of first detection).
	 * @return array rows (id, number, title, severity, pillar, code, status, first_detected)
	 */
	public static function open_issues( array $args = array() ) {
		global $wpdb;
		$table  = self::t( 'issues' );
		$open   = SeverityManager::OPEN_STATUSES;
		$where  = 'status IN (' . implode( ',', array_fill( 0, count( $open ), '%s' ) ) . ')';
		$params = $open;
		if ( ! empty( $args['pillar'] ) ) {
			$where   .= ' AND pillar = %s';
			$params[] = (string) $args['pillar'];
		}
		if ( ! empty( $args['since'] ) ) {
			$where   .= ' AND first_detected >= %s';
			$params[] = (string) $args['since'];
		}
		$limit    = isset( $args['limit'] ) ? max( 1, min( 100, (int) $args['limit'] ) ) : 10;
		$params[] = $limit;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, number, title, severity, confidence, pillar, category, module, check_slug, status, first_detected, last_detected FROM {$table} WHERE {$where} ORDER BY FIELD(severity,'critical','high','medium','low','info'), last_detected DESC LIMIT %d", $params ), ARRAY_A );
		return array_map( array( __CLASS__, 'issue_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Issues resolved since a time.
	 *
	 * @param string $since UTC datetime.
	 * @param int    $limit Limit.
	 * @return array
	 */
	public static function resolved_since( $since, $limit = 10 ) {
		global $wpdb;
		$table = self::t( 'issues' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, number, title, severity, confidence, pillar, category, module, check_slug, status, first_detected, last_detected FROM {$table} WHERE status = %s AND resolved_at >= %s ORDER BY resolved_at DESC LIMIT %d", 'resolved', (string) $since, (int) $limit ), ARRAY_A );
		return array_map( array( __CLASS__, 'issue_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Compact issue row for answers.
	 *
	 * @param array $row DB row.
	 * @return array
	 */
	public static function issue_row( array $row ) {
		return array(
			'id'       => (int) $row['id'],
			'number'   => (string) $row['number'],
			'title'    => (string) $row['title'],
			'severity' => (string) $row['severity'],
			'pillar'   => (string) $row['pillar'],
			'status'   => (string) $row['status'],
			'code'     => self::code_for( $row ),
			'first'    => IssueRepository::iso( $row['first_detected'] ),
		);
	}

	/**
	 * Knowledge code of an issue row (category.check, falling back to module.check).
	 *
	 * @param array $row Row with category/module/check_slug (or check).
	 * @return string
	 */
	public static function code_for( array $row ) {
		$check = isset( $row['check_slug'] ) ? (string) $row['check_slug'] : ( isset( $row['check'] ) ? (string) $row['check'] : '' );
		foreach ( array( 'category', 'module' ) as $key ) {
			if ( ! empty( $row[ $key ] ) ) {
				$code = strtolower( $row[ $key ] . '.' . $check );
				if ( null !== Registry::get( $code ) ) {
					return $code;
				}
			}
		}
		return strtolower( ( ! empty( $row['category'] ) ? $row['category'] : '' ) . '.' . $check );
	}

	/**
	 * Open counts by severity and pillar.
	 *
	 * @return array { total, severity{}, pillar{} }
	 */
	public static function counts() {
		global $wpdb;
		$table  = self::t( 'issues' );
		$open   = SeverityManager::OPEN_STATUSES;
		$ph     = implode( ',', array_fill( 0, count( $open ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT severity, pillar, COUNT(*) AS n FROM {$table} WHERE status IN ({$ph}) GROUP BY severity, pillar", $open ), ARRAY_A );
		$out    = array(
			'total'    => 0,
			'severity' => array_fill_keys( self::SEV_ORDER, 0 ),
			'pillar'   => array_fill_keys( Pillars::ALL, 0 ),
		);
		foreach ( (array) $rows as $r ) {
			$n             = (int) $r['n'];
			$out['total'] += $n;
			if ( isset( $out['severity'][ $r['severity'] ] ) ) {
				$out['severity'][ $r['severity'] ] += $n;
			}
			if ( isset( $out['pillar'][ $r['pillar'] ] ) ) {
				$out['pillar'][ $r['pillar'] ] += $n;
			}
		}
		return $out;
	}

	/**
	 * Find an issue by id or HLX number.
	 *
	 * @param int|string $ref Id or number.
	 * @return array|null API-shaped issue plus code.
	 */
	public static function issue( $ref ) {
		$row = null;
		if ( is_numeric( $ref ) ) {
			$row = IssueRepository::get( (int) $ref );
		} elseif ( is_string( $ref ) && '' !== $ref ) {
			$row = IssueRepository::get_by_number( strtoupper( $ref ) );
		}
		if ( ! $row ) {
			return null;
		}
		$api         = IssueRepository::to_api( $row );
		$api['code'] = self::code_for( $row );
		return $api;
	}

	/**
	 * Environment facts (no secrets).
	 *
	 * @return array
	 */
	public static function environment() {
		global $wpdb;
		$theme   = wp_get_theme();
		$plugins = (array) get_option( 'active_plugins', array() );
		return array(
			'wp'       => get_bloginfo( 'version' ),
			'php'      => PHP_VERSION,
			'db'       => method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : (string) $wpdb->db_version(),
			'theme'    => $theme ? $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) : '',
			'plugins'  => count( $plugins ),
			'wpcom'    => Http::is_wpcom(),
			'local'    => Http::is_local(),
			'https'    => is_ssl() || 0 === strpos( (string) get_option( 'home' ), 'https://' ),
			'multisite' => is_multisite(),
			'jetpack'  => defined( 'JETPACK__VERSION' ),
		);
	}

	/**
	 * Recent Helix events (activity log).
	 *
	 * @param string $since UTC datetime.
	 * @param int    $limit Limit.
	 * @return array
	 */
	public static function events( $since, $limit = 8 ) {
		if ( ! class_exists( Events::class ) ) {
			return array();
		}
		$res = Events::query(
			array(
				'since'    => $since,
				'per_page' => $limit,
			)
		);
		return isset( $res['items'] ) ? $res['items'] : array();
	}
}
