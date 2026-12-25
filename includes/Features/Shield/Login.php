<?php
/**
 * Login protection: attempt limits with progressive lockouts, CAPTCHA hooks, generic errors,
 * new-device notices.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

use Helix\Core\Events;
use Helix\Core\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Lockouts are per IP (never per username, so an attacker cannot lock a real admin out by name),
 * never apply to allow-listed / remembered admin IPs, and are released by the recovery URL.
 */
final class Login {

	/**
	 * Settings.
	 *
	 * @var array
	 */
	private static $cfg = array();

	/**
	 * Max lockout length (minutes) for progressive lockouts.
	 */
	const MAX_LOCK_MINUTES = 1440;

	/**
	 * Boot.
	 *
	 * @param array $cfg Settings.
	 * @return void
	 */
	public static function boot( array $cfg ) {
		self::$cfg = $cfg;
		$limit     = ! empty( $cfg['login_limit'] );
		$captcha   = ! empty( $cfg['captcha_login'] ) || ! empty( $cfg['captcha_register'] ) || ! empty( $cfg['captcha_lostpw'] );

		// Failed / successful logins are always recorded while the feature is enabled (cheap, one insert)
		// so the "many failed logins" finding works before any protection is switched on.
		add_action( 'wp_login_failed', array( __CLASS__, 'failed' ), 10, 2 );
		add_action( 'wp_login', array( __CLASS__, 'succeeded' ), 20, 2 );

		if ( $limit || ! empty( $cfg['captcha_login'] ) ) {
			add_filter( 'authenticate', array( __CLASS__, 'gate' ), 99, 3 );
		}
		if ( ! empty( $cfg['login_generic_errors'] ) ) {
			add_filter( 'login_errors', array( __CLASS__, 'generic_errors' ) );
		}
		if ( $captcha ) {
			Captcha::boot( $cfg );
		}
	}

	/**
	 * Client IP.
	 *
	 * @return string
	 */
	private static function ip() {
		return Ip::client( self::$cfg );
	}

	/**
	 * Allow-listed client.
	 *
	 * @return bool
	 */
	private static function allowed() {
		return Ip::in_list( self::ip(), Firewall::allow_list( self::$cfg ) );
	}

	/**
	 * authenticate (late): refuse while the IP is locked out, and check the CAPTCHA on wp-login.php.
	 *
	 * @param \WP_User|\WP_Error|null $user     Result so far.
	 * @param string                  $username Username.
	 * @param string                  $password Password.
	 * @return \WP_User|\WP_Error|null
	 */
	public static function gate( $user, $username, $password ) {
		if ( '' === (string) $username && '' === (string) $password ) {
			return $user; // Empty form load / cookie re-auth.
		}
		if ( ! empty( self::$cfg['login_limit'] ) && ! self::allowed() ) {
			$lock = Store::active_lockout( self::ip(), 'login' );
			if ( $lock ) {
				$left = max( 1, (int) ceil( ( strtotime( $lock['until_at'] . ' UTC' ) - time() ) / 60 ) );
				/* translators: %d: minutes */
				return new \WP_Error( 'helix_locked', sprintf( _n( 'Too many failed sign-in attempts from your network. Try again in %d minute.', 'Too many failed sign-in attempts from your network. Try again in %d minutes.', $left, 'helix' ), $left ) );
			}
		}
		if ( ! empty( self::$cfg['captcha_login'] ) && Captcha::is_login_form_post() ) {
			$err = Captcha::verify_request();
			if ( is_wp_error( $err ) ) {
				Store::log(
					array(
						'kind'       => 'captcha',
						'rule'       => 'login',
						'action'     => 'failed',
						'ip'         => self::ip(),
						'user_login' => (string) $username,
						'detail'     => $err->get_error_message(),
					)
				);
				return $err;
			}
		}
		return $user;
	}

	/**
	 * Failed login: record, and lock the IP when the limit is reached.
	 *
	 * @param string         $username Username.
	 * @param \WP_Error|null $error    Error.
	 * @return void
	 */
	public static function failed( $username, $error = null ) {
		$ip   = self::ip();
		$code = is_wp_error( $error ) ? $error->get_error_code() : '';
		if ( 'helix_locked' === $code ) {
			return; // Already locked; do not escalate on every refused attempt.
		}
		Store::log(
			array(
				'kind'       => 'login',
				'rule'       => defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ? 'xmlrpc' : 'password',
				'action'     => 'failed',
				'ip'         => $ip,
				'user_login' => (string) $username,
				'detail'     => self::reason( $code ),
			)
		);
		if ( empty( self::$cfg['login_limit'] ) || '' === $ip || self::allowed() ) {
			return;
		}
		$window = max( 1, min( 1440, (int) self::$cfg['login_window'] ) );
		$max    = max( 2, min( 100, (int) self::$cfg['login_max'] ) );
		$fails  = Store::count( 'login', 'failed', $window * 60, $ip );
		if ( $fails < $max || Store::active_lockout( $ip, 'login' ) ) {
			return;
		}
		$strike  = Store::recent_lockouts( $ip, 'login', DAY_IN_SECONDS ) + 1;
		$minutes = self::lock_minutes( (int) self::$cfg['login_lockout'], $strike );
		/* translators: 1: failures, 2: minutes */
		$reason = sprintf( __( '%1$d failed sign-ins; locked for %2$d minutes', 'helix' ), $fails, $minutes );
		Store::lock( $ip, 'login', $minutes, $reason, $strike );
		Store::log(
			array(
				'kind'       => 'lockout',
				'rule'       => 'login',
				'action'     => 'locked',
				'ip'         => $ip,
				'user_login' => (string) $username,
				'detail'     => $reason,
			)
		);
		if ( class_exists( Events::class ) ) {
			Events::emit(
				'shield.lockout',
				$strike > 2 ? 'medium' : 'low',
				/* translators: %s: IP */
				sprintf( __( 'Sign-in lockout for %s', 'helix' ), $ip ),
				array(
					'ip'      => $ip,
					'minutes' => $minutes,
					'strike'  => $strike,
				)
			);
		}
		if ( $strike >= 3 && class_exists( Notifications::class ) ) {
			Notifications::add(
				array(
					'type'     => 'shield.lockout',
					'severity' => 'medium',
					'title'    => __( 'Repeated sign-in attacks', 'helix' ),
					/* translators: 1: IP, 2: strike */
					'body'     => sprintf( __( '%1$s was locked out %2$d times in 24 hours.', 'helix' ), $ip, $strike ),
					'link'     => 'admin.php?page=helix&p=/shield&tab=events',
					'dedupe'   => 'shield-lockout-' . md5( $ip ),
				)
			);
		}
	}

	/**
	 * Progressive lockout length: base, then doubled per strike in 24 h, capped at a day.
	 *
	 * @param int $base   Base minutes.
	 * @param int $strike Strike (1-based).
	 * @return int
	 */
	public static function lock_minutes( $base, $strike ) {
		$base   = max( 1, min( self::MAX_LOCK_MINUTES, (int) $base ) );
		$factor = 2 ** min( 10, max( 0, (int) $strike - 1 ) );
		return (int) min( self::MAX_LOCK_MINUTES, $base * $factor );
	}

	/**
	 * Plain reason for a failed login.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	private static function reason( $code ) {
		$map = array(
			'invalid_username'   => __( 'Unknown username', 'helix' ),
			'invalid_email'      => __( 'Unknown email address', 'helix' ),
			'incorrect_password' => __( 'Wrong password', 'helix' ),
			'helix_captcha'      => __( 'CAPTCHA not solved', 'helix' ),
			'helix_2fa'          => __( 'Wrong two-factor code', 'helix' ),
			'empty_password'     => __( 'Empty password', 'helix' ),
		);
		return isset( $map[ $code ] ) ? $map[ $code ] : (string) $code;
	}

	/**
	 * Successful login (password stage; two-factor is logged separately).
	 *
	 * @param string   $login Login.
	 * @param \WP_User $user  User.
	 * @return void
	 */
	public static function succeeded( $login, $user ) {
		if ( ! $user instanceof \WP_User || TwoFactor::is_pending_interception() || '' !== TwoFactor::passed_method() ) {
			return;
		}
		self::after_full_login( $user, 'password' );
	}

	/**
	 * After the user is fully signed in (password, or password + second factor).
	 *
	 * @param \WP_User $user   User.
	 * @param string   $method password|totp|backup.
	 * @return void
	 */
	public static function after_full_login( $user, $method ) {
		$ip = self::ip();
		Store::log(
			array(
				'kind'       => 'login',
				'rule'       => $method,
				'action'     => 'success',
				'ip'         => $ip,
				'user_login' => $user->user_login,
				'user_id'    => $user->ID,
			)
		);
		// The device cookie and its user meta are only written once the owner has opted in to
		// something in Shield; with everything off, Shield only records sign-ins in its own table.
		if ( user_can( $user, 'manage_options' ) && self::devices_on( self::$cfg ) ) {
			Devices::check( $user, $ip, ! empty( self::$cfg['new_device_email'] ) );
		}
	}

	/**
	 * Replace "unknown user" / "wrong password" messages with one that does not confirm usernames.
	 *
	 * @param string $errors HTML.
	 * @return string
	 */
	/**
	 * New-device tracking runs only after an opt-in: the email alert or any Shield protection.
	 *
	 * @param array $cfg Settings.
	 * @return bool
	 */
	public static function devices_on( array $cfg ) {
		foreach ( array( 'new_device_email', 'firewall', 'login_limit', 'twofa', 'captcha_login', 'captcha_register', 'captcha_lostpw' ) as $key ) {
			if ( ! empty( $cfg[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function generic_errors( $errors ) {
		$codes = array();
		if ( isset( $GLOBALS['errors'] ) && is_wp_error( $GLOBALS['errors'] ) ) {
			$codes = $GLOBALS['errors']->get_error_codes();
		}
		if ( array_intersect( $codes, array( 'invalid_username', 'invalid_email', 'incorrect_password' ) ) ) {
			return '<strong>' . esc_html__( 'Error:', 'helix' ) . '</strong> ' . esc_html__( 'The username, email address or password is not right.', 'helix' );
		}
		return $errors;
	}
}
