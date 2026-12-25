<?php
/**
 * Database schema.
 *
 * @package Helix
 */

namespace Helix\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the hlx_* tables with dbDelta().
 */
final class Schema {

	/**
	 * Option holding the installed schema version.
	 */
	const VERSION_OPTION = 'helix_db_version';

	/**
	 * Table suffixes (without {$wpdb->prefix}hlx_).
	 *
	 * @var string[]
	 */
	const TABLES = array(
		'snapshots',
		'issues',
		'snapshot_issues',
		'scan_logs',
		'events',
		'notifications',
		'sequences',
		'share_tokens',
		'activity',
		'inbox',
		'jobs',
		'prefs',
	);

	/**
	 * Full table name for the current site.
	 *
	 * @param string $name Short name, e.g. 'issues'.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hlx_' . $name;
	}

	/**
	 * All full table names for the current site.
	 *
	 * @return string[]
	 */
	public static function tables() {
		return array_map( array( __CLASS__, 'table' ), self::TABLES );
	}

	/**
	 * CREATE TABLE statements in dbDelta format.
	 *
	 * @return string[]
	 */
	public static function sql() {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		$p = $wpdb->prefix . 'hlx_';

		return array(
			"CREATE TABLE {$p}snapshots (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  number varchar(20) NULL DEFAULT NULL,
  type varchar(20) NOT NULL DEFAULT 'full',
  status varchar(20) NOT NULL DEFAULT 'running',
  trigger_source varchar(20) NOT NULL DEFAULT 'manual',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  completed_at datetime NULL DEFAULT NULL,
  modules text NULL,
  health_score tinyint(3) unsigned NULL DEFAULT NULL,
  overall_status varchar(20) NULL DEFAULT NULL,
  summary longtext NULL,
  environment longtext NULL,
  results longtext NULL,
  wp_version varchar(20) NOT NULL DEFAULT '',
  php_version varchar(20) NOT NULL DEFAULT '',
  plugin_version varchar(20) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY number (number),
  KEY status (status),
  KEY created_at (created_at)
) $c;",
			"CREATE TABLE {$p}issues (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  number varchar(20) NOT NULL DEFAULT '',
  type varchar(4) NOT NULL DEFAULT 'BUG',
  fingerprint char(40) NOT NULL DEFAULT '',
  category varchar(20) NOT NULL DEFAULT '',
  pillar varchar(20) NOT NULL DEFAULT '',
  module varchar(20) NOT NULL DEFAULT '',
  check_slug varchar(64) NOT NULL DEFAULT '',
  severity varchar(10) NOT NULL DEFAULT 'info',
  confidence varchar(15) NOT NULL DEFAULT 'likely',
  title varchar(255) NOT NULL DEFAULT '',
  description text NULL,
  evidence longtext NULL,
  recommendation longtext NULL,
  source longtext NULL,
  status varchar(20) NOT NULL DEFAULT 'new',
  first_detected datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  last_detected datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  resolved_at datetime NULL DEFAULT NULL,
  occurrence_count bigint(20) unsigned NOT NULL DEFAULT 1,
  detection_count int(11) unsigned NOT NULL DEFAULT 1,
  first_snapshot_id bigint(20) unsigned NOT NULL DEFAULT 0,
  last_snapshot_id bigint(20) unsigned NOT NULL DEFAULT 0,
  notes text NULL,
  history longtext NULL,
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  UNIQUE KEY number (number),
  UNIQUE KEY fingerprint (fingerprint),
  KEY severity (severity),
  KEY status (status),
  KEY category (category),
  KEY last_snapshot_id (last_snapshot_id),
  KEY type (type)
) $c;",
			"CREATE TABLE {$p}snapshot_issues (
  snapshot_id bigint(20) unsigned NOT NULL,
  issue_id bigint(20) unsigned NOT NULL,
  severity varchar(10) NOT NULL DEFAULT 'info',
  status varchar(20) NOT NULL DEFAULT 'new',
  PRIMARY KEY  (snapshot_id,issue_id),
  KEY issue_id (issue_id)
) $c;",
			"CREATE TABLE {$p}scan_logs (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  snapshot_id bigint(20) unsigned NOT NULL DEFAULT 0,
  scan_type varchar(20) NOT NULL DEFAULT 'full',
  trigger_source varchar(20) NOT NULL DEFAULT 'manual',
  started_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  ended_at datetime NULL DEFAULT NULL,
  last_activity datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  status varchar(20) NOT NULL DEFAULT 'running',
  checks_total int(11) unsigned NOT NULL DEFAULT 0,
  checks_done int(11) unsigned NOT NULL DEFAULT 0,
  checks_failed int(11) unsigned NOT NULL DEFAULT 0,
  checks_skipped int(11) unsigned NOT NULL DEFAULT 0,
  errors longtext NULL,
  duration_ms bigint(20) unsigned NOT NULL DEFAULT 0,
  state longtext NULL,
  PRIMARY KEY  (id),
  KEY status (status),
  KEY snapshot_id (snapshot_id)
) $c;",
			"CREATE TABLE {$p}activity (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(60) NOT NULL DEFAULT '',
  severity varchar(10) NOT NULL DEFAULT 'info',
  title varchar(255) NOT NULL DEFAULT '',
  data longtext NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY type (type),
  KEY created_at (created_at)
) $c;",
			"CREATE TABLE {$p}inbox (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  type varchar(60) NOT NULL DEFAULT '',
  severity varchar(10) NOT NULL DEFAULT 'info',
  title varchar(255) NOT NULL DEFAULT '',
  body text NULL,
  link varchar(255) NOT NULL DEFAULT '',
  dedupe char(32) NOT NULL DEFAULT '',
  read_by longtext NULL,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY user_id (user_id),
  KEY dedupe (dedupe),
  KEY created_at (created_at)
) $c;",
			"CREATE TABLE {$p}jobs (
  id varchar(64) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'queued',
  cursor_data longtext NULL,
  progress bigint(20) unsigned NOT NULL DEFAULT 0,
  total bigint(20) unsigned NOT NULL DEFAULT 0,
  message varchar(255) NOT NULL DEFAULT '',
  result longtext NULL,
  started_by bigint(20) unsigned NOT NULL DEFAULT 0,
  started_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  finished_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) $c;",
			"CREATE TABLE {$p}prefs (
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  data longtext NULL,
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (user_id)
) $c;",
			"CREATE TABLE {$p}events (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  type varchar(30) NOT NULL DEFAULT '',
  severity varchar(10) NOT NULL DEFAULT 'info',
  fingerprint char(40) NOT NULL DEFAULT '',
  message text NULL,
  context longtext NULL,
  count bigint(20) unsigned NOT NULL DEFAULT 1,
  first_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  last_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  UNIQUE KEY fingerprint_type (fingerprint,type),
  KEY last_at (last_at)
) $c;",
			"CREATE TABLE {$p}notifications (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  fingerprint char(40) NOT NULL DEFAULT '',
  issue_id bigint(20) unsigned NULL DEFAULT NULL,
  type varchar(30) NOT NULL DEFAULT '',
  channel varchar(20) NOT NULL DEFAULT 'email',
  recipient varchar(190) NOT NULL DEFAULT '',
  subject varchar(255) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT '',
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY fingerprint (fingerprint),
  KEY created_at (created_at)
) $c;",
			"CREATE TABLE {$p}sequences (
  name varchar(10) NOT NULL,
  value bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (name)
) $c;",
			"CREATE TABLE {$p}share_tokens (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  snapshot_id bigint(20) unsigned NOT NULL DEFAULT 0,
  token_hash char(64) NOT NULL DEFAULT '',
  format varchar(10) NOT NULL DEFAULT 'pdf',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  expires_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  last_used_at datetime NULL DEFAULT NULL,
  uses int(11) unsigned NOT NULL DEFAULT 0,
  revoked tinyint(1) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY snapshot_id (snapshot_id)
) $c;",
		);
	}

	/**
	 * Create/upgrade tables for the current site.
	 *
	 * @return void
	 */
	public static function install() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( self::sql() as $statement ) {
			dbDelta( $statement );
		}
		update_option( self::VERSION_OPTION, HELIX_DB_VERSION, false );
		\Helix\Features\FeatureRegistry::maybe_install( true );
	}

	/**
	 * Whether every table exists on the current site.
	 *
	 * @return bool
	 */
	public static function tables_exist() {
		global $wpdb;
		foreach ( self::tables() as $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( $found !== $table ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Upgrade on admin_init when the stored version differs.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( (string) get_option( self::VERSION_OPTION, '' ) !== (string) HELIX_DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Create tables for a newly created site (wp_initialize_site).
	 *
	 * @param \WP_Site $site New site.
	 * @return void
	 */
	public static function on_initialize_site( $site ) {
		if ( ! is_object( $site ) || empty( $site->blog_id ) ) {
			return;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( plugin_basename( HELIX_FILE ) ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		Activator::add_default_options();
		restore_current_blog();
	}

	/**
	 * Add our tables to the list dropped when a site is deleted.
	 *
	 * @param string[] $tables Tables.
	 * @param int      $blog_id Site id.
	 * @return string[]
	 */
	public static function drop_tables_for_site( $tables, $blog_id ) {
		global $wpdb;
		$prefix = $wpdb->get_blog_prefix( (int) $blog_id ) . 'hlx_';
		foreach ( self::TABLES as $name ) {
			$tables[] = $prefix . $name;
		}
		$own = $wpdb->prefix . 'hlx_';
		foreach ( \Helix\Features\FeatureRegistry::tables() as $table ) {
			if ( 0 === strpos( $table, $own ) ) {
				$tables[] = $prefix . substr( $table, strlen( $own ) );
			}
		}
		return array_values( array_unique( $tables ) );
	}
}
