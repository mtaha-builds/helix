<?php
/**
 * Support desk and privacy compliance feature.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

use Helix\Core\Jobs;
use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Two parts that share one screen:
 * - Support desk: tickets with SLA timers, internal notes, attachments and an optional
 *   redacted diagnostic snapshot; delivered to the agency only when configured.
 * - Privacy: cookie scanner, consent banner with script blocking (off by default),
 *   consent records and a cookie table shortcode for the privacy policy.
 */
class Feature extends BaseFeature {

	/**
	 * Hourly SLA check.
	 */
	const SLA_HOOK = 'helix_care_sla_check';

	/**
	 * Daily housekeeping (consent retention).
	 */
	const DAILY_HOOK = 'helix_care_daily';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'care';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Support desk and privacy', 'helix' );
	}

	/**
	 * Tier.
	 *
	 * @return string
	 */
	public function tier() {
		return 'early-access';
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Support tickets with response targets, plus a cookie scanner, consent banner and consent records.', 'helix' );
	}

	/**
	 * Settings defaults. Everything that touches the public site or sends data away is off.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			// Desk.
			'agency_name'        => '',
			'agency_email'       => '',
			'email_notify'       => false,
			'deliver_channels'   => false,
			'inbound_enabled'    => false,
			'attach_snapshot'    => true,
			'max_upload_mb'      => 5,
			'sla_enabled'        => true,
			// Privacy.
			'banner_enabled'     => false,
			'banner_mode'        => 'gdpr',
			'block_scripts'      => false,
			'block_buffer'       => false,
			'consent_mode'       => true,
			'respect_gpc'        => true,
			'banner_version'     => 1,
			'banner_position'    => 'bottom',
			'banner_title'       => '',
			'banner_message'     => '',
			'color_bg'           => '#ffffff',
			'color_text'         => '#1d2327',
			'color_accent'       => '#2271b1',
			'policy_page'        => 0,
			'log_consent'        => true,
			'consent_retention'  => 365,
			'consent_expiry'     => 180,
		);
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			'CREATE TABLE {prefix}care_tickets (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  subject varchar(200) NOT NULL DEFAULT \'\',
  status varchar(20) NOT NULL DEFAULT \'open\',
  priority varchar(10) NOT NULL DEFAULT \'normal\',
  category varchar(30) NOT NULL DEFAULT \'question\',
  source varchar(20) NOT NULL DEFAULT \'admin\',
  requester_id bigint(20) unsigned NOT NULL DEFAULT 0,
  assignee_id bigint(20) unsigned NOT NULL DEFAULT 0,
  snapshot longtext NULL,
  response_due datetime NULL DEFAULT NULL,
  resolution_due datetime NULL DEFAULT NULL,
  first_response_at datetime NULL DEFAULT NULL,
  resolved_at datetime NULL DEFAULT NULL,
  sla_flags tinyint(3) unsigned NOT NULL DEFAULT 0,
  message_count int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  updated_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  KEY status (status),
  KEY priority (priority),
  KEY assignee_id (assignee_id),
  KEY updated_at (updated_at)
) {charset};',
			'CREATE TABLE {prefix}care_messages (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  ticket_id bigint(20) unsigned NOT NULL DEFAULT 0,
  kind varchar(10) NOT NULL DEFAULT \'reply\',
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  author_name varchar(100) NOT NULL DEFAULT \'\',
  side varchar(10) NOT NULL DEFAULT \'client\',
  body longtext NULL,
  attachments text NULL,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  KEY ticket_id (ticket_id)
) {charset};',
			'CREATE TABLE {prefix}care_consent (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  consent_id char(32) NOT NULL DEFAULT \'\',
  choice varchar(20) NOT NULL DEFAULT \'\',
  categories varchar(60) NOT NULL DEFAULT \'\',
  mode varchar(10) NOT NULL DEFAULT \'gdpr\',
  banner_version smallint(5) unsigned NOT NULL DEFAULT 1,
  ip_hash char(64) NOT NULL DEFAULT \'\',
  ua_family varchar(40) NOT NULL DEFAULT \'\',
  gpc tinyint(1) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  KEY consent_id (consent_id),
  KEY created_at (created_at)
) {charset};',
		);
	}

	/**
	 * Hooks. Admin, REST and cron only, plus the public banner when (and only when) opted in.
	 *
	 * @return void
	 */
	public function register(): void {
		Jobs::register( CookieScanner::JOB, array( CookieScanner::class, 'handle' ) );
		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );
		add_action( self::SLA_HOOK, array( Sla::class, 'cron' ) );
		add_action( self::DAILY_HOOK, array( Consent::class, 'prune_cron' ) );
		add_action( 'admin_init', array( $this, 'sync_schedule' ) );
		add_action( 'init', array( Shortcodes::class, 'register' ) );
		add_action( 'helix_care_create_ticket', array( Tickets::class, 'create_from_hook' ), 10, 1 );
		add_filter( 'helix_pillar_metrics', array( Integrations::class, 'pillar_metrics' ) );
		add_filter( 'helix_report_sections', array( Integrations::class, 'report_sections' ), 10, 2 );

		if ( $this->setting( 'banner_enabled', false ) && ! defined( 'HELIX_DISABLE_CONSENT' ) ) {
			( new Banner( $this ) )->register();
		}
	}

	/**
	 * Keep cron events in line with settings.
	 *
	 * @return void
	 */
	public function sync_schedule() {
		$sla = (bool) $this->setting( 'sla_enabled', true );
		$has = wp_next_scheduled( self::SLA_HOOK );
		if ( $sla && ! $has ) {
			wp_schedule_event( time() + 600, 'hourly', self::SLA_HOOK );
		} elseif ( ! $sla && $has ) {
			wp_clear_scheduled_hook( self::SLA_HOOK );
		}
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Scan module.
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

	/**
	 * The running instance (for static helpers).
	 *
	 * @return Feature|null
	 */
	public static function instance() {
		if ( class_exists( '\Helix\Features\FeatureRegistry' ) && method_exists( '\Helix\Features\FeatureRegistry', 'get' ) ) {
			$f = \Helix\Features\FeatureRegistry::get( 'care' );
			return $f instanceof self ? $f : null;
		}
		return null;
	}
}
