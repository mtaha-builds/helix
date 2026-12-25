<?php
/**
 * Site Rating & Helix Score.
 *
 * @package Helix
 */

namespace Helix\Features\SiteRating;

use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Grades for the seven pillars and an overall Helix Score from open issues, with daily history,
 * ranked actions and an optional shareable badge.
 */
class Feature extends BaseFeature {

	/**
	 * Daily cron hook.
	 */
	const CRON = 'helix_rating_daily';

	/**
	 * A history write is queued for shutdown.
	 *
	 * @var bool
	 */
	private static $pending = false;

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'site-rating';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Site rating', 'helix' );
	}

	/**
	 * Tier.
	 *
	 * @return string
	 */
	public function tier() {
		return 'core';
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Grades A+ to F for security, performance, reliability, SEO, accessibility, content and maintenance, plus an overall Helix Score with daily history.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'notify_grade_drop' => true,
		);
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			'CREATE TABLE {prefix}rating_history (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  day date NOT NULL DEFAULT \'1970-01-01\',
  score tinyint(3) unsigned NOT NULL DEFAULT 0,
  grade varchar(3) NOT NULL DEFAULT \'\',
  pillars text NULL,
  open_issues int(11) unsigned NOT NULL DEFAULT 0,
  snapshot_id bigint(20) unsigned NOT NULL DEFAULT 0,
  source varchar(20) NOT NULL DEFAULT \'scan\',
  recorded_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  UNIQUE KEY day (day),
  KEY recorded_at (recorded_at)
) {charset};',
		);
	}

	/**
	 * Hooks: REST, events and a daily cron. Nothing runs on public pages.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( new RestController(), 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( RestController::class, 'serve_svg' ), 10, 3 );
		add_action( 'helix_event', array( __CLASS__, 'on_event' ) );
		add_action( self::CRON, array( History::class, 'daily' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
		add_filter( 'helix_hub_child_rating', array( __CLASS__, 'hub_rating' ), 5 );
	}

	/**
	 * Schedule the daily row (admin only, once).
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	/**
	 * React to scans and issue changes.
	 *
	 * @param array $event Event.
	 * @return void
	 */
	public static function on_event( $event ) {
		$type = is_array( $event ) && isset( $event['type'] ) ? (string) $event['type'] : '';
		if ( 'scan.completed' === $type ) {
			delete_transient( 'helix_rating_badge_svg' );
			$snap = isset( $event['data']['snapshot_id'] ) ? (int) $event['data']['snapshot_id'] : 0;
			History::record( 'scan', $snap );
		} elseif ( 'issue.status' === $type ) {
			Rating::flush();
			Actions::reset();
			delete_transient( 'helix_rating_badge_svg' );
			// Bulk edits fire one event per issue: record once, at the end of the request.
			if ( ! self::$pending ) {
				self::$pending = true;
				add_action(
					'shutdown',
					static function () {
						History::record( 'change' );
					}
				);
			}
		}
	}

	/**
	 * Report the Helix Score to an agency hub.
	 *
	 * @param array $rating Default rating (from the health score).
	 * @return array
	 */
	public static function hub_rating( $rating ) {
		try {
			$c = Rating::current();
		} catch ( \Throwable $e ) {
			return $rating;
		}
		if ( 'ok' !== $c['state'] ) {
			return $rating;
		}
		$pillars = array();
		foreach ( $c['pillars'] as $p ) {
			$pillars[] = array(
				'id'    => $p['id'],
				'label' => $p['label'],
				'score' => $p['score'],
				'grade' => $p['grade'],
			);
		}
		return array(
			'score'   => $c['score'],
			'grade'   => $c['grade'],
			'status'  => isset( $rating['status'] ) ? $rating['status'] : 'unknown',
			'pillars' => $pillars,
			'source'  => 'rating',
		);
	}

	/**
	 * Knowledge entries.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		$docs = array( array( __( 'Helix project page', 'helix' ), 'https://github.com/mtaha-builds/wp-support-snapshot' ) );
		return array(
			'site-rating.score'         => array(
				'title'        => __( 'How the Helix Score is calculated', 'helix' ),
				'summary'      => __( 'Each open issue costs points by severity and confidence; pillars lose a little less for every extra issue; the Helix Score is the weighted average of the pillars.', 'helix' ),
				'why'          => __( 'A single number is easy to track over time, but it is only as good as the scan behind it. The formula is fixed and shown in full on the rating page.', 'helix' ),
				'steps'        => array(
					__( 'Points per issue = severity weight (critical 25, high 12, medium 5, low 1, info 0) × confidence (confirmed 1, likely 0.8, possible 0.5, informational 0).', 'helix' ),
					__( 'Pillar score = 100 × e^(−points ÷ 50), rounded.', 'helix' ),
					__( 'Feature metrics that report a 0–100 score count for 30% of the pillar.', 'helix' ),
					__( 'Helix Score = weighted average of measured pillars (security 1.5, reliability 1.25, performance 1, maintenance 1, SEO 0.75, accessibility 0.75, content 0.5).', 'helix' ),
				),
				'snippet'      => '',
				'snippet_lang' => '',
				'docs'         => $docs,
				'effort'       => 'minutes',
				'impact'       => 'low',
				'pillar'       => 'maintenance',
			),
			'site-rating.grade_dropped' => array(
				'title'        => __( 'Your Helix grade dropped', 'helix' ),
				'summary'      => __( 'New or more severe issues lowered the overall grade since the previous day.', 'helix' ),
				'why'          => __( 'A drop usually means something changed on the site: an update, a new plugin, a configuration change or a newly detected problem.', 'helix' ),
				'steps'        => array(
					__( 'Open Site rating and compare the pillar grades with the previous day in the history table.', 'helix' ),
					__( 'Open the pillar that dropped and fix the issues with the most points first.', 'helix' ),
					__( 'Run a new scan to confirm the fix; the grade updates when the scan completes.', 'helix' ),
				),
				'snippet'      => '',
				'snippet_lang' => '',
				'docs'         => $docs,
				'effort'       => 'hour',
				'impact'       => 'medium',
				'pillar'       => 'maintenance',
			),
			'site-rating.not_measured'  => array(
				'title'        => __( 'A pillar is not measured yet', 'helix' ),
				'summary'      => __( 'No scan check or feature metric covers this pillar, so it is left out of the Helix Score instead of counting as perfect.', 'helix' ),
				'why'          => __( 'Counting an unmeasured area as 100 would make the score look better than the evidence supports.', 'helix' ),
				'steps'        => array(
					__( 'Turn on the feature that audits this area (for example the SEO or accessibility audits) in Settings › Features.', 'helix' ),
					__( 'Run a scan or the audit; the pillar is graded once data exists.', 'helix' ),
				),
				'snippet'      => '',
				'snippet_lang' => '',
				'docs'         => $docs,
				'effort'       => 'minutes',
				'impact'       => 'low',
				'pillar'       => 'maintenance',
			),
		);
	}
}
