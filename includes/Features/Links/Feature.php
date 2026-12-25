<?php
/**
 * Broken link checker feature.
 *
 * @package Helix
 */

namespace Helix\Features\Links;

use Helix\Core\Jobs;
use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Finds links in published content, menus and widgets and checks them in throttled batches.
 * Never edits content: every action links to the place where a person can fix the link.
 */
class Feature extends BaseFeature {

	/**
	 * Weekly cron hook.
	 */
	const WEEKLY_HOOK = 'helix_links_weekly';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'links';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Links', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Finds broken links and redirects in posts, pages, menus and widgets.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'check_external' => true,
			'weekly_recheck' => false,
			'max_per_run'    => 500,
			'timeout'        => 10,
		);
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			'CREATE TABLE {prefix}links_urls (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url_hash char(32) NOT NULL DEFAULT \'\',
  url text NOT NULL,
  host varchar(190) NOT NULL DEFAULT \'\',
  kind varchar(10) NOT NULL DEFAULT \'internal\',
  status varchar(20) NOT NULL DEFAULT \'pending\',
  http_code smallint(5) unsigned NOT NULL DEFAULT 0,
  error_type varchar(20) NOT NULL DEFAULT \'\',
  error_message varchar(255) NOT NULL DEFAULT \'\',
  final_url text NULL,
  redirect_count tinyint(3) unsigned NOT NULL DEFAULT 0,
  response_ms int(10) unsigned NOT NULL DEFAULT 0,
  fail_count smallint(5) unsigned NOT NULL DEFAULT 0,
  source_count int(10) unsigned NOT NULL DEFAULT 0,
  ignored tinyint(1) unsigned NOT NULL DEFAULT 0,
  ignored_by bigint(20) unsigned NOT NULL DEFAULT 0,
  checked_at datetime NULL DEFAULT NULL,
  first_seen datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  last_seen datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash (url_hash),
  KEY status_ignored (status,ignored),
  KEY kind (kind),
  KEY host (host),
  KEY checked_at (checked_at),
  KEY last_seen (last_seen)
) {charset};',
			'CREATE TABLE {prefix}links_sources (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url_id bigint(20) unsigned NOT NULL DEFAULT 0,
  object_type varchar(20) NOT NULL DEFAULT \'post\',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  object_subtype varchar(60) NOT NULL DEFAULT \'\',
  field varchar(40) NOT NULL DEFAULT \'content\',
  anchor varchar(255) NOT NULL DEFAULT \'\',
  seen_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  KEY url_id (url_id),
  KEY object (object_type,object_id),
  KEY seen_at (seen_at)
) {charset};',
		);
	}

	/**
	 * Hooks: REST, jobs and the opt-in weekly cron. Nothing runs on public pages.
	 *
	 * @return void
	 */
	public function register(): void {
		Jobs::register( Scanner::JOB, array( Scanner::class, 'handle' ) );
		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );
		add_action( self::WEEKLY_HOOK, array( $this, 'weekly' ) );
		add_filter( 'helix_pillar_metrics', array( Integrations::class, 'pillar_metrics' ) );
		add_filter( 'helix_report_sections', array( Integrations::class, 'report_sections' ), 10, 2 );
		add_action( 'admin_init', array( $this, 'sync_schedule' ) );
		add_action(
			'helix_feature_settings_updated',
			function ( $id ) {
				if ( 'links' === $id ) {
					$this->sync_schedule();
				}
			}
		);
	}

	/**
	 * Keep the weekly cron event in line with the setting (cheap: one cached option read).
	 *
	 * @return void
	 */
	public function sync_schedule() {
		$want = (bool) $this->setting( 'weekly_recheck', false );
		$next = wp_next_scheduled( self::WEEKLY_HOOK );
		if ( $want && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::WEEKLY_HOOK );
		} elseif ( ! $want && $next ) {
			wp_clear_scheduled_hook( self::WEEKLY_HOOK );
		}
	}

	/**
	 * Weekly cron: start a full run (only when still opted in).
	 *
	 * @return void
	 */
	public function weekly() {
		if ( ! $this->setting( 'weekly_recheck', false ) ) {
			wp_clear_scheduled_hook( self::WEEKLY_HOOK );
			return;
		}
		Scanner::start( 'full', 'schedule' );
	}

	/**
	 * Modules joining the main scan (read stored results only, no HTTP).
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new Module() );
	}

	/**
	 * Knowledge entries.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		return Knowledge::entries();
	}
}
