<?php
/**
 * Helix Hub: look after several sites from one dashboard.
 *
 * @package Helix
 */

namespace Helix\Features\Hub;

use Helix\Core\Jobs;
use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Hub + child roles in one feature. A site becomes a child only after an administrator
 * generates a pairing code; it becomes a hub as soon as one site is added.
 */
class Feature extends BaseFeature {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'hub';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Hub', 'helix' );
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
		return __( 'Connect several WordPress sites running Helix and see their scores, issues and updates in one table.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'auto_refresh' => false,
		);
	}

	/**
	 * Tables.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			"CREATE TABLE {prefix}hub_sites (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url varchar(255) NOT NULL DEFAULT '',
  url_hash char(64) NOT NULL DEFAULT '',
  rest_url varchar(255) NOT NULL DEFAULT '',
  admin_url varchar(255) NOT NULL DEFAULT '',
  name varchar(190) NOT NULL DEFAULT '',
  key_id varchar(64) NOT NULL DEFAULT '',
  secret_enc text NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  last_error varchar(255) NOT NULL DEFAULT '',
  error_code varchar(40) NOT NULL DEFAULT '',
  score smallint(5) DEFAULT NULL,
  grade varchar(2) NOT NULL DEFAULT '',
  issues_critical int(10) unsigned NOT NULL DEFAULT 0,
  issues_high int(10) unsigned NOT NULL DEFAULT 0,
  issues_total int(10) unsigned NOT NULL DEFAULT 0,
  updates_total int(10) unsigned NOT NULL DEFAULT 0,
  vulns_total int(10) unsigned NOT NULL DEFAULT 0,
  wp_version varchar(20) NOT NULL DEFAULT '',
  php_version varchar(20) NOT NULL DEFAULT '',
  summary longtext NULL,
  last_scan datetime DEFAULT NULL,
  last_checked datetime DEFAULT NULL,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash (url_hash),
  KEY status (status),
  KEY score (score),
  KEY grade (grade),
  KEY name (name),
  KEY last_checked (last_checked)
) {charset};",
			'CREATE TABLE {prefix}hub_nonces (
  nonce_hash char(64) NOT NULL,
  expires_at int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (nonce_hash),
  KEY expires_at (expires_at)
) {charset};',
		);
	}

	/**
	 * Hooks: REST + cron only. Nothing runs on public pages.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );
		Cron::boot( (bool) $this->setting( 'auto_refresh', false ) );
		if ( class_exists( Jobs::class ) ) {
			Jobs::register( Service::JOB, array( Service::class, 'refresh_job' ) );
		}
		add_action( 'helix_feature_settings_updated', array( $this, 'on_settings_updated' ), 10, 2 );
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'helix hub', Cli::class );
		}
	}

	/**
	 * Keep cron in sync when the setting changes from any screen.
	 *
	 * @param string $id       Feature id.
	 * @param array  $settings Settings.
	 * @return void
	 */
	public function on_settings_updated( $id, $settings ) {
		if ( 'hub' !== $id ) {
			return;
		}
		$enabled = is_array( $settings ) && ! empty( $settings['auto_refresh'] ) && ( ! isset( $settings['enabled'] ) || $settings['enabled'] );
		Cron::sync( $enabled );
	}

	/**
	 * Knowledge for every status/error code the Hub shows.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		$docs = array( array( __( 'REST API handbook: authentication', 'helix' ), 'https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/' ) );
		return array(
			'hub.unreachable'       => array(
				'title'   => __( 'Child site could not be reached', 'helix' ),
				'summary' => __( 'The hub sent a signed request but got no HTTP answer (DNS, timeout, TLS or a firewall).', 'helix' ),
				'why'     => __( 'Until the hub can reach the site, its score, issues and updates in the hub are out of date.', 'helix' ),
				'steps'   => array(
					__( 'Open the child site in a browser to confirm it is online.', 'helix' ),
					__( 'Check that its SSL certificate is valid; the hub verifies certificates.', 'helix' ),
					__( 'Ask the host whether outgoing requests from the hub server are allowed.', 'helix' ),
					__( 'Use Refresh in the hub to try again.', 'helix' ),
				),
				'docs'    => $docs,
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
			'hub.blocked'           => array(
				'title'   => __( 'Host or firewall blocked the hub', 'helix' ),
				'summary' => __( 'The child answered HTTP 401 or 403 before Helix could check the signature.', 'helix' ),
				'why'     => __( 'Security plugins and managed hosts sometimes block REST requests from other servers.', 'helix' ),
				'steps'   => array(
					__( 'Allow requests to /wp-json/helix/v1/hub/child/ in the security plugin or web application firewall.', 'helix' ),
					__( 'If the REST API is restricted to logged-in users, add an exception for the helix/v1/hub/child routes. They only answer correctly signed requests.', 'helix' ),
					__( 'On WordPress.com, keep Jetpack connected and contact support if requests are still refused.', 'helix' ),
				),
				'docs'    => $docs,
				'effort'  => 'hour',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
			'hub.unknown_key'       => array(
				'title'   => __( 'Child site no longer recognises this hub', 'helix' ),
				'summary' => __( 'The key the hub uses was revoked on the child, never activated, or the pairing code expired.', 'helix' ),
				'why'     => __( 'Child administrators can revoke a hub at any time; after that the hub cannot read anything.', 'helix' ),
				'steps'   => array(
					__( 'On the child: Helix > Hub > This site, generate a new pairing code.', 'helix' ),
					__( 'On the hub: remove the site, then add it again with the new code.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'maintenance',
			),
			'hub.secret_unreadable' => array(
				'title'   => __( 'Stored secret cannot be decrypted', 'helix' ),
				'summary' => __( 'Secrets are encrypted with a key derived from the AUTH_SALT security key. That key changed, so the stored secret no longer decrypts.', 'helix' ),
				'why'     => __( 'Rotating security salts (for example after a security incident) invalidates hub connections on purpose.', 'helix' ),
				'steps'   => array(
					__( 'Remove the affected site from the hub.', 'helix' ),
					__( 'Generate a new pairing code on the child and add it again.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'maintenance',
			),
			'hub.stale'             => array(
				'title'   => __( 'Server clocks differ by more than 5 minutes', 'helix' ),
				'summary' => __( 'Signed requests carry a timestamp and are rejected when the hub and child clocks are more than 5 minutes apart.', 'helix' ),
				'why'     => __( 'The time window prevents captured requests from being replayed later.', 'helix' ),
				'steps'   => array(
					__( 'Ask the host of the server with the wrong time to enable NTP time sync.', 'helix' ),
					__( 'Compare Tools > Site Health > Info > Server on both sites.', 'helix' ),
				),
				'effort'  => 'hour',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
			'hub.not_found'         => array(
				'title'   => __( 'Helix Hub is not available on the child', 'helix' ),
				'summary' => __( 'The child returned 404 for the hub routes.', 'helix' ),
				'why'     => __( 'Helix may be deactivated or outdated there, the Hub feature may be off, or the REST API may be disabled.', 'helix' ),
				'steps'   => array(
					__( 'Check that Helix 2.0 or newer is active on the child.', 'helix' ),
					__( 'In Helix > Settings > Features on the child, make sure Hub is on.', 'helix' ),
					__( 'Visit /wp-json/ on the child; it should return JSON.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
			'hub.redirect'          => array(
				'title'   => __( 'Child site redirected the hub', 'helix' ),
				'summary' => __( 'The hub does not follow redirects for signed requests.', 'helix' ),
				'why'     => __( 'Following redirects could send a signed request to a different server.', 'helix' ),
				'steps'   => array(
					__( 'Check the child\'s WordPress Address and Site Address (Settings > General).', 'helix' ),
					__( 'Generate a new pairing code on the child after fixing its address, then add it again.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'reliability',
			),
			'hub.private_ip'        => array(
				'title'   => __( 'Child address is on a private network', 'helix' ),
				'summary' => __( 'The address in the pairing code resolves to a private, loopback or reserved IP.', 'helix' ),
				'why'     => __( 'To prevent server-side request forgery, the hub only contacts public addresses (and its own host).', 'helix' ),
				'steps'   => array(
					__( 'Pair sites through their public address.', 'helix' ),
					__( 'For staging sites on a private network, run the hub on the same network host.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'security',
			),
			'hub.pairing'           => array(
				'title'   => __( 'How pairing works', 'helix' ),
				'summary' => __( 'A pairing code holds the site address, a key id and a 32-byte secret. It works once, within 30 minutes.', 'helix' ),
				'why'     => __( 'Every hub request is signed with HMAC-SHA256 and checked for time, replay and key. The hub can only read the summary and start a scan; it cannot change settings, content or users.', 'helix' ),
				'steps'   => array(
					__( 'On the site to monitor: Hub > This site > Generate pairing code.', 'helix' ),
					__( 'On the hub: Hub > Add site, paste the code.', 'helix' ),
					__( 'To disconnect, revoke the hub on the child or remove the site on the hub.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'maintenance',
			),
		);
	}
}
