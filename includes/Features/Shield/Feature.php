<?php
/**
 * Shield: application firewall and login protection.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

use Helix\Features\BaseFeature;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Every protection is OFF by default and each request rule starts in "log only".
 * Escape hatches: the HELIX_DISABLE_SHIELD constant, a one-time recovery URL, and the
 * admin's own IP is always allow-listed when they switch on a blocking rule.
 */
class Feature extends BaseFeature {

	/**
	 * Daily cleanup cron hook.
	 */
	const CLEANUP_HOOK = 'helix_shield_cleanup';

	/**
	 * Request rules (setting key suffix => label is in the UI).
	 */
	const RULES = array( 'sqli', 'xss', 'traversal', 'object', 'uploads', 'bots', 'multicall', 'enum', 'blocklist' );

	/**
	 * Rate limit scopes.
	 */
	const RATES = array( 'xmlrpc', 'rest', '404' );

	/**
	 * Current instance (for static callbacks).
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
		return 'shield';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Firewall and login protection', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'A PHP application firewall, rate limits, login attempt limits, two-factor sign-in and a built-in CAPTCHA. Everything starts switched off.', 'helix' );
	}

	/**
	 * Defaults: nothing that changes behaviour is on.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'firewall'             => false,
			'rule_sqli'            => 'log',
			'rule_xss'             => 'log',
			'rule_traversal'       => 'log',
			'rule_object'          => 'log',
			'rule_uploads'         => 'log',
			'rule_bots'            => 'log',
			'rule_multicall'       => 'log',
			'rule_enum'            => 'log',
			'rule_blocklist'       => 'block',
			'allow_ips'            => '',
			'block_ips'            => '',
			'ip_source'            => 'auto',
			'trusted_proxies'      => '',
			'rate_xmlrpc'          => 'off',
			'rate_xmlrpc_limit'    => 30,
			'rate_rest'            => 'off',
			'rate_rest_limit'      => 180,
			'rate_404'             => 'off',
			'rate_404_limit'       => 40,
			'rate_block_minutes'   => 10,
			'login_limit'          => false,
			'login_max'            => 5,
			'login_window'         => 15,
			'login_lockout'        => 15,
			'login_generic_errors' => false,
			'twofa'                => false,
			'twofa_roles'          => array(),
			'captcha_login'        => false,
			'captcha_register'     => false,
			'captcha_lostpw'       => false,
			'captcha_bits'         => 16,
			'new_device_email'     => false,
			'retention_days'       => 30,
		);
	}

	/**
	 * Tables.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return Store::schema();
	}

	/**
	 * Hooks. The request firewall runs right here (plugins_loaded) unless the early loader already ran it.
	 *
	 * @return void
	 */
	public function register(): void {
		self::$instance = $this;
		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );
		add_action( self::CLEANUP_HOOK, array( Store::class, 'cleanup' ) );
		add_action( 'admin_init', array( $this, 'sync_schedule' ) );
		add_filter( 'helix_pillar_metrics', array( Integrations::class, 'pillar_metrics' ) );
		add_filter( 'helix_report_sections', array( Integrations::class, 'report_sections' ), 10, 2 );

		if ( self::disabled_by_constant() ) {
			return;
		}
		$cfg = $this->settings();

		if ( Recovery::maybe_handle() ) {
			$cfg = $this->settings(); // Recovery just switched protections off.
		}
		Firewall::boot( $cfg );
		Login::boot( $cfg );
		if ( ! empty( $cfg['twofa'] ) ) {
			TwoFactor::boot( $cfg );
		}
	}

	/**
	 * The running instance.
	 *
	 * @return Feature|null
	 */
	public static function instance() {
		return self::$instance;
	}

	/**
	 * Settings without an instance (early loader). Same storage as BaseFeature::settings().
	 *
	 * @return array
	 */
	public static function config() {
		if ( self::$instance ) {
			return self::$instance->settings();
		}
		$f = new self();
		return $f->settings();
	}

	/**
	 * HELIX_DISABLE_SHIELD set in wp-config.php: every protection stops, the admin UI says why.
	 *
	 * @return bool
	 */
	public static function disabled_by_constant() {
		return defined( 'HELIX_DISABLE_SHIELD' ) && HELIX_DISABLE_SHIELD;
	}

	/**
	 * WordPress.com / managed host check that also works before Helix booted.
	 *
	 * @return bool
	 */
	public static function is_wpcom_host() {
		if ( class_exists( Http::class ) ) {
			return Http::is_wpcom();
		}
		return defined( 'IS_ATOMIC' ) || defined( 'WPCOMSH_VERSION' ) || defined( 'ATOMIC_SITE_ID' ) || defined( 'IS_WPCOM' );
	}

	/**
	 * Internal state (not settings): admin IPs, recovery hash, timestamps.
	 *
	 * @return array
	 */
	public static function state() {
		$s = get_option( 'helix_shield_state', array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Update internal state (partial).
	 *
	 * @param array $values Values.
	 * @return array
	 */
	public static function update_state( array $values ) {
		$s = array_merge( self::state(), $values );
		update_option( 'helix_shield_state', $s, false );
		return $s;
	}

	/**
	 * Daily cleanup (always scheduled while the feature is enabled; it only deletes old log rows).
	 *
	 * @return void
	 */
	public function sync_schedule() {
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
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
