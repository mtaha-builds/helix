<?php
/**
 * Audits feature: accessibility (axe-core, run in the admin browser) and SEO (loopback crawl).
 *
 * @package Helix
 */

namespace Helix\Features\Audits;

use Helix\Core\Events;
use Helix\Core\Jobs;
use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Feature entry point.
 */
class Feature extends BaseFeature {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'audits';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Accessibility & SEO audits', 'helix' );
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
		return __( 'Checks chosen pages with axe-core from your browser, and crawls up to 200 of your own pages for on-page SEO problems.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'seo_limit'      => SeoCrawler::MAX_URLS,
			'a11y_settle_ms' => 1500,
			'seo_weekly'     => false,
		);
	}

	/**
	 * Tables.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			"CREATE TABLE {prefix}audits_runs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(8) NOT NULL DEFAULT '',
  status varchar(16) NOT NULL DEFAULT 'running',
  started_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  finished_at datetime NULL DEFAULT NULL,
  total int(10) unsigned NOT NULL DEFAULT 0,
  done int(10) unsigned NOT NULL DEFAULT 0,
  queue longtext NULL,
  summary longtext NULL,
  PRIMARY KEY  (id),
  KEY kind_status (kind,status,id)
) {charset};",
			"CREATE TABLE {prefix}audits_a11y (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  url text NOT NULL,
  url_hash char(32) NOT NULL DEFAULT '',
  title varchar(255) NOT NULL DEFAULT '',
  status varchar(16) NOT NULL DEFAULT 'ok',
  error varchar(64) NOT NULL DEFAULT '',
  violations smallint(5) unsigned NOT NULL DEFAULT 0,
  nodes int(10) unsigned NOT NULL DEFAULT 0,
  critical smallint(5) unsigned NOT NULL DEFAULT 0,
  serious smallint(5) unsigned NOT NULL DEFAULT 0,
  moderate smallint(5) unsigned NOT NULL DEFAULT 0,
  minor smallint(5) unsigned NOT NULL DEFAULT 0,
  passes int(10) unsigned NOT NULL DEFAULT 0,
  incomplete int(10) unsigned NOT NULL DEFAULT 0,
  results longtext NULL,
  scanned_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY run_viol (run_id,violations),
  KEY url_hash (url_hash,id)
) {charset};",
			"CREATE TABLE {prefix}audits_seo (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id bigint(20) unsigned NOT NULL DEFAULT 0,
  url text NOT NULL,
  url_hash char(32) NOT NULL DEFAULT '',
  status_code smallint(5) unsigned NOT NULL DEFAULT 0,
  ttfb_ms int(10) unsigned NOT NULL DEFAULT 0,
  title varchar(255) NOT NULL DEFAULT '',
  title_len smallint(5) unsigned NOT NULL DEFAULT 0,
  meta_desc text NULL,
  desc_len smallint(5) unsigned NOT NULL DEFAULT 0,
  h1_count smallint(5) unsigned NOT NULL DEFAULT 0,
  words int(10) unsigned NOT NULL DEFAULT 0,
  canonical text NULL,
  noindex tinyint(1) unsigned NOT NULL DEFAULT 0,
  in_sitemap tinyint(1) unsigned NOT NULL DEFAULT 0,
  img_total int(10) unsigned NOT NULL DEFAULT 0,
  img_no_alt int(10) unsigned NOT NULL DEFAULT 0,
  redirects tinyint(3) unsigned NOT NULL DEFAULT 0,
  issue_count smallint(5) unsigned NOT NULL DEFAULT 0,
  issues text NULL,
  data longtext NULL,
  crawled_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY run_issues (run_id,issue_count),
  KEY url_hash (url_hash,id)
) {charset};",
		);
	}

	/**
	 * Hooks: REST, background job, pillar metrics. Nothing on public pages.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( new RestController(), 'register_routes' ) );

		if ( class_exists( Jobs::class ) ) {
			Jobs::register(
				'audits_seo_crawl',
				static function ( $cursor, array $args, $deadline ) {
					unset( $cursor );
					$run_id = isset( $args['run'] ) ? (int) $args['run'] : 0;
					$budget = max( 2.0, min( 15.0, (float) $deadline - microtime( true ) - 2.0 ) );
					$run    = $run_id ? SeoCrawler::step( $run_id, $budget ) : null;
					$done   = ! $run || ! in_array( $run['status'], array( 'discovering', 'running' ), true );
					return array(
						'cursor'   => $run ? (int) $run['done'] : 0,
						'done'     => $done,
						'progress' => $run ? (int) $run['done'] : 0,
						'total'    => $run ? (int) $run['total'] : 0,
					);
				}
			);
		}

		add_filter( 'helix_pillar_metrics', array( __CLASS__, 'pillar_metrics' ) );
		add_filter( 'helix_report_sections', array( __CLASS__, 'report_sections' ), 10, 2 );
		add_action( self::WEEKLY_HOOK, array( __CLASS__, 'weekly_crawl' ) );
		add_action( 'helix_feature_settings_updated', array( __CLASS__, 'settings_updated' ) );
		add_action( 'admin_init', array( __CLASS__, 'sync_schedule' ) );
	}

	/**
	 * Contribute counts to the seo and accessibility pillars.
	 *
	 * @param mixed $metrics Metrics keyed by pillar.
	 * @return mixed
	 */
	public static function pillar_metrics( $metrics ) {
		if ( ! is_array( $metrics ) || ! Repository::ready() ) {
			return $metrics;
		}
		$a11y = Repository::latest_run( 'a11y', true );
		if ( $a11y && isset( $a11y['summary']['totals'] ) ) {
			$t                          = $a11y['summary']['totals'];
			$metrics['accessibility'][] = array(
				'id'      => 'audits.a11y',
				'label'   => __( 'Accessibility issues (critical + serious)', 'helix' ),
				'value'   => (int) $t['critical'] + (int) $t['serious'],
				'detail'  => sprintf(
					/* translators: 1: pages audited, 2: rules failing */
					__( '%1$d pages audited, %2$d rules failing', 'helix' ),
					(int) $t['pages'],
					(int) $t['rules']
				),
				'checked' => Repository::iso( $a11y['finished_at'] ),
				'route'   => '/accessibility',
			);
		}
		$seo = Repository::latest_run( 'seo', true );
		if ( $seo && isset( $seo['summary']['totals'] ) ) {
			$t                = $seo['summary']['totals'];
			$metrics['seo'][] = array(
				'id'      => 'audits.seo',
				'label'   => __( 'SEO issues', 'helix' ),
				'value'   => (int) $t['issues'],
				'detail'  => sprintf(
					/* translators: 1: pages with issues, 2: pages crawled */
					__( '%1$d of %2$d crawled pages have issues', 'helix' ),
					(int) $t['with_issues'],
					(int) $t['pages']
				),
				'checked' => Repository::iso( $seo['finished_at'] ),
				'route'   => '/seo',
			);
		}
		return $metrics;
	}

	/**
	 * Report section for client reports (helix_report_sections).
	 *
	 * @param mixed $sections Sections.
	 * @param array $context  Context.
	 * @return mixed
	 */
	public static function report_sections( $sections, $context = array() ) {
		unset( $context );
		if ( ! is_array( $sections ) || ! Repository::ready() ) {
			return $sections;
		}
		$a11y   = Repository::latest_run( 'a11y', true );
		$seo    = Repository::latest_run( 'seo', true );
		$blocks = array();
		$stats  = array();
		if ( $a11y && isset( $a11y['summary']['totals'] ) ) {
			$t       = $a11y['summary']['totals'];
			$stats[] = array( __( 'Accessibility: critical + serious', 'helix' ), (string) ( (int) $t['critical'] + (int) $t['serious'] ), sprintf( /* translators: %d: pages */ __( '%d pages audited', 'helix' ), (int) $t['pages'] ) );
		}
		if ( $seo && isset( $seo['summary']['totals'] ) ) {
			$t       = $seo['summary']['totals'];
			$stats[] = array( __( 'SEO issues', 'helix' ), (string) (int) $t['issues'], sprintf( /* translators: %d: pages */ __( '%d pages crawled', 'helix' ), (int) $t['pages'] ) );
			$stats[] = array( __( 'Broken pages', 'helix' ), (string) (int) $t['errors'], __( '4xx, 5xx or no response', 'helix' ) );
		}
		if ( ! $stats ) {
			return $sections;
		}
		$blocks[] = array(
			'type'  => 'stats',
			'items' => $stats,
		);
		if ( $a11y && ! empty( $a11y['summary']['rules'] ) ) {
			$rows = array();
			foreach ( array_slice( (array) $a11y['summary']['rules'], 0, 8 ) as $rule ) {
				$advice = A11yRules::get( $rule['id'] );
				$rows[] = array( $advice ? $advice['title'] : (string) $rule['id'], ucfirst( (string) $rule['impact'] ), (string) (int) $rule['pages'] );
			}
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'Accessibility rule', 'helix' ), __( 'Impact', 'helix' ), __( 'Pages', 'helix' ) ),
				'rows'    => $rows,
			);
		}
		if ( $seo && ! empty( $seo['summary']['counts'] ) ) {
			$rows = array();
			foreach ( array_slice( (array) $seo['summary']['counts'], 0, 8, true ) as $code => $n ) {
				$rule = SeoRules::get( $code );
				if ( $rule ) {
					$rows[] = array( $rule['title'], ucfirst( $rule['severity'] ), (string) (int) $n );
				}
			}
			if ( $rows ) {
				$blocks[] = array(
					'type'    => 'table',
					'columns' => array( __( 'SEO issue', 'helix' ), __( 'Severity', 'helix' ), __( 'Pages', 'helix' ) ),
					'rows'    => $rows,
				);
			}
		}
		$sections['audits'] = array(
			'title'       => __( 'Accessibility & SEO', 'helix' ),
			'description' => __( 'From the latest automated accessibility audit (axe-core) and on-site SEO crawl.', 'helix' ),
			'blocks'      => $blocks,
		);
		return $sections;
	}

	/**
	 * Modules joining the main scan.
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new AuditsModule() );
	}

	/**
	 * Knowledge entries for every code this feature emits.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		$out = array();
		foreach ( array_keys( A11yRules::all() ) as $rule ) {
			$r                               = A11yRules::get( $rule );
			$out[ A11yRules::code( $rule ) ] = array(
				'title'   => $r['title'],
				'summary' => $r['advice'],
				'why'     => $r['who'],
				'steps'   => array(
					__( 'Open the page in Helix > Accessibility and expand the rule to see each affected element and its selector.', 'helix' ),
					$r['advice'],
					__( 'Run the audit again to confirm the fix.', 'helix' ),
				),
				'docs'    => array(
					/* translators: %s: WCAG success criterion number */
					array( sprintf( __( 'WCAG %s', 'helix' ), $r['sc'] ), 'https://www.w3.org/WAI/WCAG22/quickref/' ),
					array( __( 'axe-core rule reference', 'helix' ), 'https://dequeuniversity.com/rules/axe/4.10/' . $rule ),
				),
				'effort'  => 'minutes',
				'impact'  => in_array( $rule, array( 'color-contrast', 'image-alt', 'link-name', 'button-name', 'label', 'aria-hidden-body', 'meta-viewport' ), true ) ? 'high' : 'medium',
				'pillar'  => 'accessibility',
			);
		}
		$out['audits.a11y.other'] = array(
			'title'   => __( 'Other accessibility rule', 'helix' ),
			'summary' => __( 'axe-core reported a rule Helix has no plain-language guide for yet. The rule help text and link explain it.', 'helix' ),
			'why'     => __( 'Automated rules catch roughly a third of accessibility barriers; each one fixed helps real visitors.', 'helix' ),
			'steps'   => array( __( 'Open the rule link in the page detail for the full explanation.', 'helix' ) ),
			'docs'    => array( array( __( 'axe-core rules', 'helix' ), 'https://dequeuniversity.com/rules/axe/' ) ),
			'effort'  => 'minutes',
			'impact'  => 'medium',
			'pillar'  => 'accessibility',
		);
		foreach ( array_keys( SeoRules::all() ) as $code ) {
			$r                            = SeoRules::get( $code );
			$out[ SeoRules::kb( $code ) ] = array(
				'title'   => $r['title'],
				'summary' => $r['summary'],
				'why'     => __( 'Search engines rank what they can crawl, understand and trust. This signal is checked on your own pages as an anonymous visitor would see them.', 'helix' ),
				'steps'   => array_merge( $r['steps'], array( SeoRules::plugin_hint( SeoCrawler::seo_plugin()['slug'] ) ) ),
				'docs'    => array( array( __( 'Google Search Central', 'helix' ), 'https://developers.google.com/search/docs' ) ),
				'effort'  => $r['effort'],
				'impact'  => $r['impact'],
				'pillar'  => 'seo',
			);
		}
		$out['audits.a11y'] = array(
			'title'   => __( 'Accessibility audit', 'helix' ),
			'summary' => __( 'Helix runs axe-core on your own pages in your admin browser tab and groups the results by rule.', 'helix' ),
			'why'     => __( 'Accessibility barriers stop real visitors from reading, navigating and filling in forms, and many regions require WCAG 2.2 AA.', 'helix' ),
			'steps'   => array(
				__( 'Open Helix > Accessibility and start an audit (keep the tab open while it runs).', 'helix' ),
				__( 'Fix the rules with the highest impact first; each rule links to its own guide.', 'helix' ),
				__( 'Run the audit again to confirm the fixes.', 'helix' ),
			),
			'docs'    => array( array( __( 'WCAG 2.2 quick reference', 'helix' ), 'https://www.w3.org/WAI/WCAG22/quickref/' ) ),
			'effort'  => 'hour',
			'impact'  => 'high',
			'pillar'  => 'accessibility',
		);
		$out['audits.seo'] = array(
			'title'   => __( 'On-site SEO audit', 'helix' ),
			'summary' => __( 'Helix crawls your own public pages as an anonymous visitor and checks titles, descriptions, headings, canonicals and indexing signals.', 'helix' ),
			'why'     => __( 'Search engines rank what they can crawl, understand and trust.', 'helix' ),
			'steps'   => array(
				__( 'Open Helix > SEO and start a crawl (it runs in the background in small steps).', 'helix' ),
				__( 'Work through the rules by impact; each rule links to its own guide.', 'helix' ),
			),
			'docs'    => array( array( __( 'Google Search Central', 'helix' ), 'https://developers.google.com/search/docs' ) ),
			'effort'  => 'hour',
			'impact'  => 'medium',
			'pillar'  => 'seo',
		);
		return $out;
	}

	/**
	 * Weekly background crawl hook name.
	 */
	const WEEKLY_HOOK = 'helix_audits_weekly_crawl';

	/**
	 * Keep the weekly cron event in line with the seo_weekly setting (admin only, cheap).
	 *
	 * @return void
	 */
	public static function sync_schedule() {
		$feature = \Helix\Features\FeatureRegistry::get( 'audits' );
		$on      = $feature && method_exists( $feature, 'setting' ) ? (bool) $feature->setting( 'seo_weekly', false ) : false;
		$next    = wp_next_scheduled( self::WEEKLY_HOOK );
		if ( $on && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::WEEKLY_HOOK );
		} elseif ( ! $on && $next ) {
			wp_clear_scheduled_hook( self::WEEKLY_HOOK );
		}
	}

	/**
	 * Settings saved for this feature.
	 *
	 * @param string $id Feature id.
	 * @return void
	 */
	public static function settings_updated( $id ) {
		if ( 'audits' === $id ) {
			self::sync_schedule();
		}
	}

	/**
	 * Weekly crawl (opt-in): starts a throttled background crawl unless one is running.
	 *
	 * @return void
	 */
	public static function weekly_crawl() {
		$feature = \Helix\Features\FeatureRegistry::get( 'audits' );
		if ( ! $feature || ! $feature->setting( 'seo_weekly', false ) || ! Repository::ready() || Repository::active_run( 'seo' ) ) {
			return;
		}
		$run = SeoCrawler::start( (int) $feature->setting( 'seo_limit', SeoCrawler::MAX_URLS ) );
		if ( $run && class_exists( Jobs::class ) ) {
			Jobs::start( 'audits_seo_crawl', array( 'run' => (int) $run['id'] ) );
		}
	}

	/**
	 * Bell notifications for crawl results that need attention soon.
	 *
	 * @param array $site   Site-level summary.
	 * @param array $counts Issue counts by code.
	 * @return void
	 */
	public static function notify( array $site, array $counts ) {
		if ( ! class_exists( '\Helix\Core\Notifications' ) ) {
			return;
		}
		$link   = admin_url( 'admin.php?page=helix&p=' . rawurlencode( '/seo' ) );
		$issues = isset( $site['issues'] ) ? (array) $site['issues'] : array();
		if ( in_array( 'robots_disallow_all', $issues, true ) ) {
			\Helix\Core\Notifications::add(
				array(
					'type'     => 'audits.seo',
					'severity' => 'critical',
					'title'    => __( 'robots.txt blocks search engines from the whole site', 'helix' ),
					'body'     => __( 'Found during the SEO crawl. This is common on staging copies; remove "Disallow: /" on the live site.', 'helix' ),
					'link'     => $link,
					'dedupe'   => 'audits.seo.robots_disallow_all',
				)
			);
		}
		if ( in_array( 'search_discouraged', $issues, true ) && \Helix\Helpers\Environment::is_production() ) {
			\Helix\Core\Notifications::add(
				array(
					'type'     => 'audits.seo',
					'severity' => 'critical',
					'title'    => __( '"Discourage search engines" is on for a live site', 'helix' ),
					'body'     => __( 'Settings > Reading asks search engines not to index this site.', 'helix' ),
					'link'     => $link,
					'dedupe'   => 'audits.seo.search_discouraged',
				)
			);
		}
		$broken = ( isset( $counts['http_5xx'] ) ? (int) $counts['http_5xx'] : 0 ) + ( isset( $counts['http_4xx'] ) ? (int) $counts['http_4xx'] : 0 );
		if ( $broken > 0 ) {
			\Helix\Core\Notifications::add(
				array(
					'type'     => 'audits.seo',
					'severity' => 'high',
					/* translators: %d: pages */
					'title'    => sprintf( _n( 'SEO crawl found %d broken page', 'SEO crawl found %d broken pages', $broken, 'helix' ), $broken ),
					'body'     => __( 'Pages from your sitemap return 4xx or 5xx errors.', 'helix' ),
					'link'     => admin_url( 'admin.php?page=helix&p=' . rawurlencode( '/seo' ) . '&issue=http_4xx' ),
					'dedupe'   => 'audits.seo.broken.' . $broken,
				)
			);
		}
	}

	/**
	 * Emit an event if the core Events class exists.
	 *
	 * @param string $type   Type.
	 * @param array  $totals Totals.
	 * @return void
	 */
	public static function emit( $type, array $totals ) {
		if ( ! class_exists( Events::class ) ) {
			return;
		}
		$title = 'audits.seo.completed' === $type
			/* translators: %d: pages crawled */
			? sprintf( __( 'SEO crawl finished: %d pages', 'helix' ), isset( $totals['pages'] ) ? (int) $totals['pages'] : 0 )
			/* translators: %d: pages audited */
			: sprintf( __( 'Accessibility audit finished: %d pages', 'helix' ), isset( $totals['pages'] ) ? (int) $totals['pages'] : 0 );
		Events::emit( $type, 'info', $title, $totals );
	}
}
