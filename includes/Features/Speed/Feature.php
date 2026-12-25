<?php
/**
 * Speed toolkit feature: page cache, file optimisation, images, CDN and resource hints.
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

use Helix\Core\Events;
use Helix\Core\Jobs;
use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Every option is off by default. Nothing touches public pages until an administrator switches
 * an option on and then either tests it with the preview link or applies it to visitors.
 * Every switch is reversible: turning it off removes the behaviour on the next request.
 */
class Feature extends BaseFeature {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'speed';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Speed toolkit', 'helix' );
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
		return __( 'Page cache, smaller CSS and JavaScript, lazy images, WebP, CDN and resource hints. Everything is off until you test and switch it on.', 'helix' );
	}

	/**
	 * Settings defaults (see Opt::defaults()).
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return Opt::defaults();
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			'CREATE TABLE {prefix}speed_images (
  attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT \'pending\',
  mime varchar(40) NOT NULL DEFAULT \'\',
  files smallint(5) unsigned NOT NULL DEFAULT 0,
  orig_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  opt_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  webp_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  webp_files smallint(5) unsigned NOT NULL DEFAULT 0,
  quality tinyint(3) unsigned NOT NULL DEFAULT 0,
  engine varchar(20) NOT NULL DEFAULT \'\',
  message varchar(255) NOT NULL DEFAULT \'\',
  updated_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (attachment_id),
  KEY status (status)
) {charset};',
			'CREATE TABLE {prefix}speed_results (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  batch char(12) NOT NULL DEFAULT \'\',
  url varchar(255) NOT NULL DEFAULT \'\',
  variant varchar(10) NOT NULL DEFAULT \'before\',
  http_code smallint(5) unsigned NOT NULL DEFAULT 0,
  html_bytes int(10) unsigned NOT NULL DEFAULT 0,
  total_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  requests smallint(5) unsigned NOT NULL DEFAULT 0,
  scripts smallint(5) unsigned NOT NULL DEFAULT 0,
  blocking smallint(5) unsigned NOT NULL DEFAULT 0,
  styles smallint(5) unsigned NOT NULL DEFAULT 0,
  images smallint(5) unsigned NOT NULL DEFAULT 0,
  lazy_images smallint(5) unsigned NOT NULL DEFAULT 0,
  ttfb_ms int(10) unsigned NOT NULL DEFAULT 0,
  time_ms int(10) unsigned NOT NULL DEFAULT 0,
  cache_header varchar(120) NOT NULL DEFAULT \'\',
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id),
  KEY batch (batch),
  KEY url_created (url(190),created_at),
  KEY created_at (created_at)
) {charset};',
		);
	}

	/**
	 * Hooks. Public-page work only happens when an option is on (Opt::frontend_active()).
	 *
	 * @return void
	 */
	public function register(): void {
		Jobs::register( Preloader::JOB, array( Preloader::class, 'handle' ) );
		Jobs::register( Images::JOB, array( Images::class, 'handle' ) );
		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );

		// Page cache: serve as early as possible (we are inside plugins_loaded here).
		PageCache::boot();

		// Front-end optimisation: only hooks when something is switched on (live or preview).
		if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			add_action( 'template_redirect', array( Optimizer::class, 'start' ), -1000 );
			Assets::boot();
			Hints::boot();
		}
		// Heartbeat control applies to wp-admin too, so it is booted separately (off by default).
		Assets::boot_heartbeat();

		add_action( 'admin_bar_menu', array( PageCache::class, 'admin_bar' ), 90 );
		add_action( 'admin_post_helix_speed_purge', array( PageCache::class, 'admin_post_purge' ) );
		add_action( 'delete_attachment', array( Images::class, 'on_delete' ) );
		PageCache::purge_hooks();

		add_action(
			'helix_feature_settings_updated',
			static function ( $id, $settings ) {
				if ( 'speed' !== $id ) {
					return;
				}
				Opt::flush();
				if ( isset( $settings['enabled'] ) && ! $settings['enabled'] ) {
					self::teardown( 'feature_off' );
					return;
				}
				PageCache::write_config();
			},
			10,
			2
		);

		// Remove the drop-in and the cache config when Helix is deactivated (reversible by design).
		if ( defined( 'HELIX_FILE' ) ) {
			register_deactivation_hook( HELIX_FILE, array( __CLASS__, 'on_deactivate' ) );
		}
	}

	/**
	 * Undo everything this feature changes outside its own tables (cache files, drop-in, config).
	 * Image backups are kept so the owner can still restore originals.
	 *
	 * @param string $reason Reason (logged).
	 * @return void
	 */
	public static function teardown( $reason ) {
		PageCache::delete_config();
		PageCache::purge_all( false );
		PageCache::remove_dropin();
		Events::emit( 'speed.teardown', 'info', __( 'Speed toolkit changes were removed from the site', 'helix' ), array( 'reason' => sanitize_key( $reason ) ) );
	}

	/**
	 * Deactivation: remove the drop-in so cached pages stop being served.
	 *
	 * @return void
	 */
	public static function on_deactivate() {
		PageCache::delete_config();
		PageCache::remove_dropin();
		PageCache::purge_all( false );
	}

	/**
	 * Modules.
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new Module() );
	}

	/**
	 * Knowledge.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		return Knowledge::entries();
	}
}
