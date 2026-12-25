<?php
/**
 * Safe Updates + Activity log + Timeline.
 *
 * @package Helix
 */

namespace Helix\Features\SafeUpdates;

use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Activity log (own table, 90-day retention), a timeline that merges activity with Helix events,
 * and one-at-a-time updates with a zip backup, health checks before and after, and a rollback.
 */
class Feature extends BaseFeature {

	/**
	 * Daily purge cron hook.
	 */
	const PURGE_HOOK = 'helix_safe_updates_purge';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'safe-updates';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Safe updates & activity', 'helix' );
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
		return __( 'Records who changed what, shows a timeline of changes next to errors and scans, and updates plugins and themes one at a time with a backup, health checks and a rollback.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'retention_days'  => 90,
			'log_logins'      => true,
			'log_content'     => true,
			'keep_backups'    => 5,
		);
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			'CREATE TABLE {prefix}su_activity (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  updated_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  category varchar(20) NOT NULL DEFAULT \'\',
  action varchar(60) NOT NULL DEFAULT \'\',
  severity varchar(10) NOT NULL DEFAULT \'info\',
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_role varchar(60) NOT NULL DEFAULT \'\',
  object_type varchar(30) NOT NULL DEFAULT \'\',
  object_id varchar(190) NOT NULL DEFAULT \'\',
  object_name varchar(255) NOT NULL DEFAULT \'\',
  details longtext NULL,
  ip_hash char(12) NOT NULL DEFAULT \'\',
  count int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY category_created (category,created_at),
  KEY action_ip (action,ip_hash,updated_at),
  KEY user_id (user_id)
) {charset};',
			'CREATE TABLE {prefix}su_runs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(10) NOT NULL DEFAULT \'\',
  target varchar(190) NOT NULL DEFAULT \'\',
  name varchar(255) NOT NULL DEFAULT \'\',
  from_version varchar(40) NOT NULL DEFAULT \'\',
  to_version varchar(40) NOT NULL DEFAULT \'\',
  status varchar(20) NOT NULL DEFAULT \'queued\',
  step varchar(20) NOT NULL DEFAULT \'backup\',
  verdict varchar(20) NOT NULL DEFAULT \'\',
  backup_dir varchar(64) NOT NULL DEFAULT \'\',
  state longtext NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  updated_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  KEY target (target),
  KEY created_at (created_at)
) {charset};',
		);
	}

	/**
	 * Hooks. Activity hooks are action callbacks only (they run when the action fires); nothing is
	 * enqueued on public pages.
	 *
	 * @return void
	 */
	public function register(): void {
		$settings = $this->settings();
		ActivityLog::boot( $settings );
		add_action( 'rest_api_init', array( new Controller( $this ), 'register_routes' ) );
		add_action( self::PURGE_HOOK, array( $this, 'purge' ) );
		add_action( 'admin_init', array( $this, 'schedule' ) );
	}

	/**
	 * Schedule the daily purge (admin requests only).
	 *
	 * @return void
	 */
	public function schedule() {
		if ( ! wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::PURGE_HOOK );
		}
	}

	/**
	 * Daily purge: activity older than the retention window, runs and backups beyond the limit.
	 *
	 * @return void
	 */
	public function purge() {
		$days = max( 7, min( 365, (int) $this->setting( 'retention_days', 90 ) ) );
		ActivityLog::purge( $days );
		Backups::prune( max( 1, (int) $this->setting( 'keep_backups', 5 ) ) );
	}

	/**
	 * Scan modules.
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new UpdatesModule() );
	}

	/**
	 * Knowledge entries for every code this feature emits.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		$docs = array( array( __( 'Updating WordPress plugins and themes', 'helix' ), 'https://wordpress.org/documentation/article/manage-plugins/' ) );
		return array(
			'safe-updates.vulnerable_update' => array(
				'title'        => __( 'An available update fixes a known vulnerability', 'helix' ),
				'summary'      => __( 'A plugin or theme on this site has a newer version and the installed version is listed as vulnerable.', 'helix' ),
				'why'          => __( 'Known vulnerabilities are scanned for automatically by attackers. Updating closes the hole; every day on the old version keeps it open.', 'helix' ),
				'steps'        => array(
					__( 'Open Helix > Updates.', 'helix' ),
					__( 'Read the risk notes for the component (version jump, tested-up-to, PHP requirement).', 'helix' ),
					__( 'Click "Update safely". Helix makes a zip backup, checks the site before and after, and offers a rollback.', 'helix' ),
				),
				'snippet'      => '',
				'snippet_lang' => '',
				'docs'         => $docs,
				'effort'       => 'minutes',
				'impact'       => 'high',
				'pillar'       => 'security',
			),
			'safe-updates.risky_update'      => array(
				'title'        => __( 'Pending update with a higher risk of breaking something', 'helix' ),
				'summary'      => __( 'The update is a major version jump, is not marked as tested with your WordPress version, or needs a newer PHP version.', 'helix' ),
				'why'          => __( 'Major releases change behaviour. Updating without a backup and a quick check afterwards is how sites end up broken on a Friday evening.', 'helix' ),
				'steps'        => array(
					__( 'Read the changelog linked on the Updates page.', 'helix' ),
					__( 'Update when you can watch the site for a few minutes, using "Update safely".', 'helix' ),
					__( 'If the after-update checks find a problem, use "Roll back" from the impact report.', 'helix' ),
				),
				'snippet'      => '',
				'snippet_lang' => '',
				'docs'         => $docs,
				'effort'       => 'minutes',
				'impact'       => 'medium',
				'pillar'       => 'maintenance',
			),
			'safe-updates.pending_updates'   => array(
				'title'        => __( 'Plugin or theme updates are waiting', 'helix' ),
				'summary'      => __( 'One or more installed plugins or themes have a newer version available.', 'helix' ),
				'why'          => __( 'Updates carry security and compatibility fixes. Small, regular updates are easier to check than a large batch months later.', 'helix' ),
				'steps'        => array(
					__( 'Open Helix > Updates and start with the lowest-risk items.', 'helix' ),
					__( 'Update one at a time so a problem can be traced to a single change.', 'helix' ),
				),
				'snippet'      => '',
				'snippet_lang' => '',
				'docs'         => $docs,
				'effort'       => 'minutes',
				'impact'       => 'low',
				'pillar'       => 'maintenance',
			),
			'safe-updates.post_check_failed' => array(
				'title'        => __( 'The site looked worse after an update', 'helix' ),
				'summary'      => __( 'A page that answered before the update returned an error or a "critical error" page afterwards, or new fatal errors were logged.', 'helix' ),
				'why'          => __( 'Visitors may be seeing a broken page right now.', 'helix' ),
				'steps'        => array(
					__( 'Open the impact report on Helix > Updates.', 'helix' ),
					__( 'Click "Roll back" to restore the files from the backup taken before the update.', 'helix' ),
					__( 'Report the problem to the plugin or theme author with the errors shown in the report.', 'helix' ),
				),
				'snippet'      => '',
				'snippet_lang' => '',
				'docs'         => $docs,
				'effort'       => 'minutes',
				'impact'       => 'high',
				'pillar'       => 'reliability',
			),
		);
	}
}
