<?php
/**
 * Agency kit: white-label, client reports, scheduled reports, notification channels, WP-CLI.
 *
 * @package Helix
 */

namespace Helix\Features\Agency;

use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Agency feature entry point.
 *
 * Report sections contributed by other features use the filter
 * `helix_report_sections( array $sections, array $context )` where $context is
 * { start, end (UTC Y-m-d H:i:s), selected (ids) } and each added section is
 * `id => [ 'title' => string, 'blocks' => [ block, ... ] ]`. Blocks:
 * [ 'type' => 'paragraph', 'text' ] · [ 'type' => 'list', 'items' => string[] ] ·
 * [ 'type' => 'kv', 'pairs' => [ [ label, value ] ] ] ·
 * [ 'type' => 'table', 'columns' => string[], 'rows' => string[][] ] ·
 * [ 'type' => 'stats', 'items' => [ [ label, value, hint? ] ] ].
 */
class Feature extends BaseFeature {

	/**
	 * Instance (set in register()).
	 *
	 * @var Feature|null
	 */
	private static $instance = null;

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'agency';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Agency kit', 'helix' );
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
		return __( 'White-label, client reports, scheduled digests, Slack/Teams/Discord/webhook channels and WP-CLI.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'brand_enabled'         => false,
			'brand_name'            => '',
			'brand_url'             => '',
			'brand_logo_id'         => 0,
			'brand_accent'          => '',
			'hide_branding_reports' => false,
			'hide_branding_ui'      => false,
			'client_mode'           => false,
			'client_roles'          => array( 'editor' ),
			'report_footer'         => '',
			// Opt-in only: no Helix credit appears on reports unless the admin ticks this.
			'show_helix_credit'     => false,
		);
	}

	/**
	 * Tables.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			"CREATE TABLE {prefix}agency_templates (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(120) NOT NULL DEFAULT '',
  config longtext NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY updated_at (updated_at)
) {charset};",
			"CREATE TABLE {prefix}agency_reports (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  template_id bigint(20) unsigned NOT NULL DEFAULT 0,
  schedule_id bigint(20) unsigned NOT NULL DEFAULT 0,
  title varchar(190) NOT NULL DEFAULT '',
  format varchar(10) NOT NULL DEFAULT '',
  period_start datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  period_end datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  summary longtext NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY template_id (template_id),
  KEY created_at (created_at)
) {charset};",
			"CREATE TABLE {prefix}agency_channels (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(120) NOT NULL DEFAULT '',
  type varchar(20) NOT NULL DEFAULT 'webhook',
  url text NULL,
  secret varchar(128) NOT NULL DEFAULT '',
  min_severity varchar(10) NOT NULL DEFAULT 'high',
  events text NULL,
  rate_limit smallint(5) unsigned NOT NULL DEFAULT 20,
  enabled tinyint(1) unsigned NOT NULL DEFAULT 0,
  last_status varchar(20) NOT NULL DEFAULT '',
  last_sent_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY enabled (enabled)
) {charset};",
			"CREATE TABLE {prefix}agency_deliveries (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  channel_id bigint(20) unsigned NOT NULL DEFAULT 0,
  schedule_id bigint(20) unsigned NOT NULL DEFAULT 0,
  target varchar(20) NOT NULL DEFAULT '',
  event_type varchar(60) NOT NULL DEFAULT '',
  severity varchar(10) NOT NULL DEFAULT 'info',
  title varchar(255) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'queued',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  response_code smallint(5) unsigned NOT NULL DEFAULT 0,
  error varchar(255) NOT NULL DEFAULT '',
  duration_ms int(10) unsigned NOT NULL DEFAULT 0,
  payload longtext NULL,
  next_attempt_at datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY channel_created (channel_id,created_at),
  KEY status_next (status,next_attempt_at),
  KEY created_at (created_at)
) {charset};",
			"CREATE TABLE {prefix}agency_schedules (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(120) NOT NULL DEFAULT '',
  template_id bigint(20) unsigned NOT NULL DEFAULT 0,
  frequency varchar(10) NOT NULL DEFAULT 'weekly',
  weekday tinyint(1) unsigned NOT NULL DEFAULT 1,
  monthday tinyint(2) unsigned NOT NULL DEFAULT 1,
  hour tinyint(2) unsigned NOT NULL DEFAULT 8,
  target varchar(10) NOT NULL DEFAULT 'email',
  recipients text NULL,
  channel_id bigint(20) unsigned NOT NULL DEFAULT 0,
  format varchar(10) NOT NULL DEFAULT 'pdf',
  enabled tinyint(1) unsigned NOT NULL DEFAULT 0,
  next_run_at datetime NULL DEFAULT NULL,
  last_run_at datetime NULL DEFAULT NULL,
  last_status varchar(20) NOT NULL DEFAULT '',
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY enabled_next (enabled,next_run_at)
) {charset};",
		);
	}

	/**
	 * Current instance.
	 *
	 * @return Feature
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hooks. Admin / REST / cron only; nothing runs on public page views.
	 *
	 * @return void
	 */
	public function register(): void {
		self::$instance = $this;
		add_action( 'rest_api_init', array( new RestController(), 'register_routes' ) );
		add_filter( 'helix_white_label', array( WhiteLabel::class, 'filter' ), 20 );
		add_action( 'helix_event', array( Dispatcher::class, 'on_event' ), 20 );
		add_action( Dispatcher::CRON, array( Dispatcher::class, 'run_queue' ) );
		add_action( Schedules::CRON, array( Schedules::class, 'run_due' ) );
		add_action( 'upgrader_process_complete', array( UpdateLog::class, 'on_upgrade' ), 20, 2 );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( WhiteLabel::class, 'rename_menu' ), 999 );
			add_action( 'admin_menu', array( ClientMode::class, 'menu' ) );
			add_action( 'admin_enqueue_scripts', array( ClientMode::class, 'enqueue_assets' ) );
			add_action( 'wp_dashboard_setup', array( ClientMode::class, 'dashboard' ) );
		}
		if ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) && class_exists( '\WP_CLI' ) ) {
			Cli::register();
		}
	}

	/**
	 * Knowledge entries for every code this feature emits.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		return array(
			'agency.delivery_failed'  => array(
				'title'   => __( 'A notification channel failed to deliver', 'helix' ),
				'summary' => __( 'Helix tried twice to post to a channel and the receiving service did not accept it.', 'helix' ),
				'why'     => __( 'Alerts that never arrive give a false sense of safety: nobody hears about the next critical issue.', 'helix' ),
				'steps'   => array(
					__( 'Open Agency › Integrations and check the delivery log for the response code.', 'helix' ),
					__( '404 or 410 usually means the webhook was deleted in Slack, Teams or Discord: create a new one and paste the URL.', 'helix' ),
					__( '401 or 403 on a generic webhook means the receiver rejected the signature: compare the shared secret.', 'helix' ),
					__( 'Use "Send test" to confirm the fix.', 'helix' ),
				),
				'docs'    => array(
					array( 'Slack incoming webhooks', 'https://api.slack.com/messaging/webhooks' ),
					array( 'Discord webhooks', 'https://support.discord.com/hc/en-us/articles/228383668' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
			'agency.rate_limited'     => array(
				'title'   => __( 'Channel rate limit reached', 'helix' ),
				'summary' => __( 'More events matched this channel in one hour than its limit allows, so the extra ones were skipped.', 'helix' ),
				'why'     => __( 'A flood of messages hides the important ones and some services block senders that post too often.', 'helix' ),
				'steps'   => array(
					__( 'Raise the minimum severity of the channel, or narrow the event types it listens to.', 'helix' ),
					__( 'If every message matters, raise the hourly limit (maximum 120).', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'reliability',
			),
			'agency.schedule_failed'  => array(
				'title'   => __( 'A scheduled report could not be sent', 'helix' ),
				'summary' => __( 'The report was built but the email or channel delivery failed.', 'helix' ),
				'why'     => __( 'Clients who expect a monthly report notice when it stops arriving.', 'helix' ),
				'steps'   => array(
					__( 'For email, run Tools › Send test email to confirm the site can send mail at all.', 'helix' ),
					__( 'On WordPress.com, mail is sent by the host; check that the recipient did not filter it as spam.', 'helix' ),
					__( 'For channels, read the delivery log on Agency › Integrations.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'maintenance',
			),
			'agency.accent_contrast'  => array(
				'title'   => __( 'Brand colour contrast too low', 'helix' ),
				'summary' => __( 'The chosen accent colour does not reach a 4.5:1 contrast ratio against white.', 'helix' ),
				'why'     => __( 'Buttons and links in the accent colour would be hard to read and fail WCAG 2.2 AA.', 'helix' ),
				'steps'   => array( __( 'Pick a darker shade of the brand colour; Helix shows the ratio as you type.', 'helix' ) ),
				'docs'    => array( array( 'WCAG 2.2 contrast (minimum)', 'https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'accessibility',
			),
			'agency.update_completed' => array(
				'title'   => __( 'Updates recorded for client reports', 'helix' ),
				'summary' => __( 'Helix records plugin, theme and core updates run from this dashboard so reports can list the work done.', 'helix' ),
				'why'     => __( 'Clients value seeing maintenance that happened in the background.', 'helix' ),
				'steps'   => array( __( 'Nothing to do. Updates applied by the host (for example WordPress.com managed updates) may not be recorded.', 'helix' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'maintenance',
			),
			'agency.report_exported'  => array(
				'title'   => __( 'Client report exported', 'helix' ),
				'summary' => __( 'Someone downloaded a client report as PDF, HTML or Markdown.', 'helix' ),
				'why'     => __( 'The export date starts the next "Since the last report" period.', 'helix' ),
				'steps'   => array( __( 'See Agency › Client reports › Report history for every export.', 'helix' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'maintenance',
			),
			'agency.schedule_sent'    => array(
				'title'   => __( 'Scheduled report sent', 'helix' ),
				'summary' => __( 'A scheduled report or digest was delivered.', 'helix' ),
				'why'     => __( 'Confirms that background reporting works without anyone logging in.', 'helix' ),
				'steps'   => array( __( 'Nothing to do. Pause or edit it in Agency › Schedules.', 'helix' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'maintenance',
			),
			'agency.settings'         => array(
				'title'   => __( 'Agency settings changed', 'helix' ),
				'summary' => __( 'White-label or client-mode settings were saved.', 'helix' ),
				'why'     => __( 'Branding and client access affect what clients see.', 'helix' ),
				'steps'   => array( __( 'Review Agency › White-label if the change was unexpected.', 'helix' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'security',
			),
		);
	}
}
