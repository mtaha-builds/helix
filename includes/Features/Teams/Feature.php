<?php
/**
 * Team roles, client billing and client portal.
 *
 * @package Helix
 */

namespace Helix\Features\Teams;

use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Three agency tools in one feature:
 * - Team roles: Helix roles mapped to WordPress users with a permission matrix (off by default).
 * - Client billing: clients, plans, invoices, manual payments (admin only, own tables).
 * - Client portal: tokenized read-only page per client (off by default, opt-in).
 *
 * Nothing runs on public pages unless the portal is switched on, and then only when the
 * portal query variable is present. Helix never processes payments.
 */
class Feature extends BaseFeature {

	/**
	 * Daily cron hook (overdue invoices + recurring plan drafts).
	 */
	const DAILY_HOOK = 'helix_teams_daily';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'teams';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Team, billing and client portal', 'helix' );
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
		return __( 'Give teammates their own Helix role, bill clients for maintenance, and share a read-only client portal.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			// Team roles.
			'roles_enabled'         => false,
			'unassigned_admin_role' => 'administrator',
			// Billing.
			'business_name'         => '',
			'business_email'        => '',
			'business_address'      => '',
			'business_tax_id'       => '',
			'invoice_prefix'        => 'INV-',
			'number_padding'        => 4,
			'default_currency'      => 'USD',
			'default_tax_rate'      => 0.0,
			'default_due_days'      => 14,
			'invoice_notes'         => '',
			'invoice_footer'        => '',
			'overdue_notices'       => true,
			'plan_drafts'           => true,
			// Portal.
			'portal_enabled'        => false,
			'portal_show_score'     => true,
			'portal_show_report'    => true,
			'portal_show_uptime'    => true,
			'portal_show_invoices'  => true,
			'portal_show_tickets'   => true,
			'portal_rate_limit'     => 30,
		);
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			"CREATE TABLE {prefix}teams_members (
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  role varchar(20) NOT NULL DEFAULT 'analyst',
  added_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (user_id),
  KEY role (role)
) {charset};",
			"CREATE TABLE {prefix}teams_audit (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
  action varchar(40) NOT NULL DEFAULT '',
  target_user bigint(20) unsigned NOT NULL DEFAULT 0,
  summary varchar(255) NOT NULL DEFAULT '',
  before_value longtext NULL,
  after_value longtext NULL,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY action (action),
  KEY created_at (created_at)
) {charset};",
			"CREATE TABLE {prefix}teams_clients (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL DEFAULT '',
  company varchar(190) NOT NULL DEFAULT '',
  email varchar(190) NOT NULL DEFAULT '',
  address text NULL,
  tax_id varchar(60) NOT NULL DEFAULT '',
  currency char(3) NOT NULL DEFAULT 'USD',
  notes text NULL,
  archived tinyint(1) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY archived (archived),
  KEY name (name)
) {charset};",
			"CREATE TABLE {prefix}teams_plans (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_id bigint(20) unsigned NOT NULL DEFAULT 0,
  name varchar(190) NOT NULL DEFAULT '',
  description text NULL,
  amount bigint(20) NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT 'USD',
  billing_interval varchar(10) NOT NULL DEFAULT 'month',
  tax_rate decimal(6,3) NOT NULL DEFAULT 0.000,
  next_invoice_date date NULL DEFAULT NULL,
  active tinyint(1) unsigned NOT NULL DEFAULT 1,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY client_id (client_id),
  KEY active_next (active,next_invoice_date)
) {charset};",
			"CREATE TABLE {prefix}teams_invoices (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  number varchar(40) NOT NULL DEFAULT '',
  seq int(10) unsigned NOT NULL DEFAULT 0,
  client_id bigint(20) unsigned NOT NULL DEFAULT 0,
  plan_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(10) NOT NULL DEFAULT 'draft',
  currency char(3) NOT NULL DEFAULT 'USD',
  issue_date date NULL DEFAULT NULL,
  due_date date NULL DEFAULT NULL,
  tax_rate decimal(6,3) NOT NULL DEFAULT 0.000,
  discount_type varchar(10) NOT NULL DEFAULT 'none',
  discount_value bigint(20) NOT NULL DEFAULT 0,
  subtotal bigint(20) NOT NULL DEFAULT 0,
  discount_total bigint(20) NOT NULL DEFAULT 0,
  tax_total bigint(20) NOT NULL DEFAULT 0,
  total bigint(20) NOT NULL DEFAULT 0,
  paid_total bigint(20) NOT NULL DEFAULT 0,
  pay_url text NULL,
  notes text NULL,
  sent_at datetime NULL DEFAULT NULL,
  paid_at datetime NULL DEFAULT NULL,
  voided_at datetime NULL DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  UNIQUE KEY number (number),
  KEY client_status (client_id,status),
  KEY status_due (status,due_date),
  KEY issue_date (issue_date)
) {charset};",
			"CREATE TABLE {prefix}teams_invoice_items (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  invoice_id bigint(20) unsigned NOT NULL DEFAULT 0,
  position smallint(5) unsigned NOT NULL DEFAULT 0,
  description varchar(255) NOT NULL DEFAULT '',
  quantity decimal(10,2) NOT NULL DEFAULT 1.00,
  unit_amount bigint(20) NOT NULL DEFAULT 0,
  line_total bigint(20) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY invoice_id (invoice_id)
) {charset};",
			"CREATE TABLE {prefix}teams_payments (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  invoice_id bigint(20) unsigned NOT NULL DEFAULT 0,
  amount bigint(20) NOT NULL DEFAULT 0,
  method varchar(20) NOT NULL DEFAULT 'other',
  reference varchar(120) NOT NULL DEFAULT '',
  note varchar(255) NOT NULL DEFAULT '',
  paid_on date NULL DEFAULT NULL,
  recorded_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY invoice_id (invoice_id),
  KEY paid_on (paid_on)
) {charset};",
			"CREATE TABLE {prefix}teams_portal (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_id bigint(20) unsigned NOT NULL DEFAULT 0,
  token_hash char(64) NOT NULL DEFAULT '',
  label varchar(120) NOT NULL DEFAULT '',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  expires_at datetime NULL DEFAULT NULL,
  last_used_at datetime NULL DEFAULT NULL,
  uses int(10) unsigned NOT NULL DEFAULT 0,
  revoked tinyint(1) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY client_id (client_id)
) {charset};",
		);
	}

	/**
	 * Hooks: REST, daily cron, team-access enforcement (only when roles are on) and the
	 * portal endpoint (only when the portal is on).
	 *
	 * @return void
	 */
	public function register(): void {
		Repo::$feature = $this;
		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );
		add_action( self::DAILY_HOOK, array( $this, 'daily' ) );
		add_action( 'admin_init', array( $this, 'sync_schedule' ) );
		add_action( 'admin_post_helix_teams_invoice', array( Printer::class, 'admin_print' ) );

		Access::boot( $this );

		if ( $this->setting( 'portal_enabled', false ) ) {
			add_action( 'template_redirect', array( Portal::class, 'maybe_serve' ), 0 );
		}
	}

	/**
	 * Keep the daily cron in place while the feature is enabled (cheap: one option read).
	 *
	 * @return void
	 */
	public function sync_schedule() {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
	}

	/**
	 * Daily cron: mark overdue invoices (with a bell notice) and draft invoices for plans due.
	 * Never sends email.
	 *
	 * @return void
	 */
	public function daily() {
		if ( ! Repo::ready() ) {
			return;
		}
		$deadline = microtime( true ) + 20;
		Invoices::refresh_overdue( (bool) $this->setting( 'overdue_notices', true ) );
		if ( $this->setting( 'plan_drafts', true ) ) {
			Plans::draft_due( $deadline );
		}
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
