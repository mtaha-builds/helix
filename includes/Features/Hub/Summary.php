<?php
/**
 * Child side: the read-only summary a paired hub can fetch.
 *
 * @package Helix
 */

namespace Helix\Features\Hub;

use Helix\Diagnostics\ScanManager;
use Helix\Helpers\Http;
use Helix\Rest\OverviewController;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the summary from data Helix already has. No scans or remote calls are started here.
 */
final class Summary {

	/**
	 * Summary format version.
	 */
	const VERSION = 1;

	/**
	 * Grade for a 0-100 score.
	 *
	 * @param int|null $score Score.
	 * @return string '' when unknown.
	 */
	public static function grade( $score ) {
		if ( null === $score ) {
			return '';
		}
		$score = (int) $score;
		if ( $score >= 90 ) {
			return 'A';
		}
		if ( $score >= 80 ) {
			return 'B';
		}
		if ( $score >= 70 ) {
			return 'C';
		}
		if ( $score >= 60 ) {
			return 'D';
		}
		return 'F';
	}

	/**
	 * Build the summary.
	 *
	 * @return array
	 */
	public static function build() {
		global $wp_version;

		$overview = array();
		if ( class_exists( OverviewController::class ) ) {
			try {
				$overview = OverviewController::build();
			} catch ( \Throwable $e ) {
				$overview = array();
			}
		}

		$score  = isset( $overview['health']['score'] ) ? $overview['health']['score'] : null;
		$rating = array(
			'score'   => null === $score ? null : (int) $score,
			'grade'   => self::grade( $score ),
			'status'  => isset( $overview['health']['status'] ) ? (string) $overview['health']['status'] : 'unknown',
			'pillars' => array(),
			'source'  => 'health',
		);
		/**
		 * Filters the Helix Score data reported to a hub.
		 *
		 * Expected shape: score (0-100|null), grade (A-F|''), status, pillars (list of
		 * { id, label, score|null, grade }), source.
		 *
		 * @param array $rating Rating.
		 */
		$rating = (array) apply_filters( 'helix_hub_child_rating', $rating );

		$counts = isset( $overview['counts'] ) ? (array) $overview['counts'] : array();
		$issues = array(
			'critical' => (int) ( isset( $counts['critical'] ) ? $counts['critical'] : 0 ),
			'high'     => (int) ( isset( $counts['high'] ) ? $counts['high'] : 0 ),
			'medium'   => (int) ( isset( $counts['medium'] ) ? $counts['medium'] : 0 ),
			'low'      => (int) ( isset( $counts['low'] ) ? $counts['low'] : 0 ),
			'info'     => (int) ( isset( $counts['info'] ) ? $counts['info'] : 0 ),
			'open'     => (int) ( isset( $counts['open'] ) ? $counts['open'] : 0 ),
		);

		$updates = isset( $overview['updates'] ) ? (array) $overview['updates'] : ( class_exists( OverviewController::class ) ? OverviewController::updates() : array() );
		$core    = isset( $updates['core'] ) ? (array) $updates['core'] : array(
			'available' => false,
			'version'   => null,
		);
		$plugins = (int) ( isset( $updates['plugins'] ) ? $updates['plugins'] : 0 );
		$themes  = (int) ( isset( $updates['themes'] ) ? $updates['themes'] : 0 );

		/**
		 * Known vulnerabilities in installed components (filled by features that track them).
		 *
		 * @param array $vulns List of { component, slug, version, title, severity }.
		 */
		$vulns     = apply_filters( 'helix_component_vulnerabilities', array() );
		$vulns     = is_array( $vulns ) ? array_values( $vulns ) : array();
		$vuln_list = array();
		foreach ( array_slice( $vulns, 0, 50 ) as $v ) {
			if ( ! is_array( $v ) ) {
				continue;
			}
			$vuln_list[] = array(
				'component' => isset( $v['component'] ) ? sanitize_text_field( (string) $v['component'] ) : ( isset( $v['slug'] ) ? sanitize_text_field( (string) $v['slug'] ) : '' ),
				'title'     => isset( $v['title'] ) ? sanitize_text_field( (string) $v['title'] ) : '',
				'severity'  => isset( $v['severity'] ) ? sanitize_key( (string) $v['severity'] ) : '',
			);
		}

		$latest    = isset( $overview['latest'] ) && is_array( $overview['latest'] ) ? $overview['latest'] : null;
		$last_scan = null;
		if ( $latest ) {
			foreach ( array( 'completed_at', 'created_at' ) as $k ) {
				if ( ! empty( $latest[ $k ] ) ) {
					$last_scan = (string) $latest[ $k ];
					break;
				}
			}
		}
		$running = isset( $overview['running_scan'] ) && is_array( $overview['running_scan'] ) ? $overview['running_scan'] : null;

		$settings = class_exists( '\Helix\Core\Settings' ) ? \Helix\Core\Settings::all() : array();

		return array(
			'version'    => self::VERSION,
			'generated'  => gmdate( 'c' ),
			'site'       => array(
				'name'        => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
				'url'         => home_url( '/' ),
				'admin_url'   => admin_url( 'admin.php?page=helix' ),
				'wp_version'  => (string) $wp_version,
				'php_version' => PHP_VERSION,
				'helix'       => defined( 'HELIX_VERSION' ) ? HELIX_VERSION : '',
				'wpcom'       => class_exists( Http::class ) && method_exists( Http::class, 'is_wpcom' ) ? Http::is_wpcom() : false,
				'environment' => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production',
				'multisite'   => is_multisite(),
			),
			'rating'     => $rating,
			'issues'     => $issues,
			'updates'    => array(
				'core'       => ! empty( $core['available'] ),
				'core_to'    => isset( $core['version'] ) ? $core['version'] : null,
				'plugins'    => $plugins,
				'themes'     => $themes,
				'total'      => ( ! empty( $core['available'] ) ? 1 : 0 ) + $plugins + $themes,
				'checked_at' => isset( $updates['checked_at'] ) ? $updates['checked_at'] : null,
			),
			'vulns'      => array(
				'total' => count( $vulns ),
				'items' => $vuln_list,
			),
			'scan'       => array(
				'last'    => $last_scan,
				'running' => null !== $running,
				'percent' => $running && isset( $running['percent'] ) ? (int) $running['percent'] : null,
			),
			'monitoring' => array(
				'enabled' => ! empty( $settings['monitoring_enabled'] ),
				'daily'   => ! empty( $settings['monitoring_enabled'] ) && ! empty( $settings['schedule_daily'] ),
				'weekly'  => ! empty( $settings['monitoring_enabled'] ) && ! empty( $settings['schedule_weekly'] ),
			),
			'categories' => self::categories( $overview ),
		);
	}

	/**
	 * Compact category list (label, status, open issues).
	 *
	 * @param array $overview Overview.
	 * @return array
	 */
	private static function categories( array $overview ) {
		$out = array();
		foreach ( isset( $overview['categories'] ) ? (array) $overview['categories'] : array() as $cat ) {
			if ( empty( $cat['available'] ) ) {
				continue;
			}
			$out[] = array(
				'slug'   => (string) $cat['slug'],
				'label'  => (string) $cat['label'],
				'status' => (string) $cat['status'],
				'open'   => (int) $cat['open_issues'],
			);
		}
		return $out;
	}

	/**
	 * Start a full scan in the background.
	 *
	 * @return array { started, scan_id, message }
	 */
	public static function start_scan() {
		if ( ! class_exists( ScanManager::class ) ) {
			return array(
				'started' => false,
				'scan_id' => 0,
				'message' => __( 'Scanning is not available on this site.', 'helix' ),
			);
		}
		$running = ScanManager::running();
		if ( $running ) {
			return array(
				'started' => false,
				'scan_id' => (int) $running['id'],
				'message' => __( 'A scan is already running on this site.', 'helix' ),
			);
		}
		$started = ScanManager::start( array( 'all' ), 'full', 'hub' );
		if ( is_wp_error( $started ) ) {
			return array(
				'started' => false,
				'scan_id' => 0,
				'message' => $started->get_error_message(),
			);
		}
		$scan_id = (int) $started['scan_id'];
		if ( ! wp_next_scheduled( ScanManager::CRON_HOOK, array( $scan_id ) ) ) {
			wp_schedule_single_event( time() + 5, ScanManager::CRON_HOOK, array( $scan_id ) );
		}
		return array(
			'started' => true,
			'scan_id' => $scan_id,
			'message' => __( 'Full scan started in the background. Refresh in a few minutes to see the result.', 'helix' ),
		);
	}
}
