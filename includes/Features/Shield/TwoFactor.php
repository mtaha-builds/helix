<?php
/**
 * Two-factor sign-in (TOTP + one-time backup codes), set up from the user's own profile.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

use Helix\Core\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Flow: password accepted → wp_login → Helix removes the fresh session and sends the browser to
 * wp-login.php?action=helix_2fa with a short-lived single-use token → code checked → signed in.
 * Users in a required role who have not set it up are sent to action=helix_2fa_setup instead.
 * Application passwords keep working (they are separate, revocable credentials); password logins
 * over XML-RPC are refused for users with two-factor.
 */
final class TwoFactor {

	const META         = '_helix_shield_2fa';
	const META_PENDING = '_helix_shield_2fa_pending';
	const TTL          = 600;
	const MAX_TRIES    = 5;

	/**
	 * Settings.
	 *
	 * @var array
	 */
	private static $cfg = array();

	/**
	 * Session token of the cookie set during this request (to destroy it on interception).
	 *
	 * @var string
	 */
	private static $session_token = '';

	/**
	 * True while redirecting to the second step.
	 *
	 * @var bool
	 */
	private static $intercepting = false;

	/**
	 * Method used to pass the second step this request (totp|backup|setup).
	 *
	 * @var string
	 */
	private static $passed = '';

	/**
	 * Profile errors to report.
	 *
	 * @var string[]
	 */
	private static $profile_errors = array();

	/**
	 * Boot.
	 *
	 * @param array $cfg Settings.
	 * @return void
	 */
	public static function boot( array $cfg ) {
		self::$cfg = $cfg;
		add_action( 'set_logged_in_cookie', array( __CLASS__, 'capture_token' ), 10, 6 );
		add_action( 'wp_login', array( __CLASS__, 'intercept' ), 5, 2 );
		add_action( 'login_form_helix_2fa', array( __CLASS__, 'screen_verify' ) );
		add_action( 'login_form_helix_2fa_setup', array( __CLASS__, 'screen_setup' ) );
		// wp_authenticate_user runs only inside the username/email + password check, so Jetpack's
		// signed XML-RPC requests and application passwords are never refused by this guard.
		add_filter( 'wp_authenticate_user', array( __CLASS__, 'xmlrpc_guard' ), 100, 1 );

		add_action( 'show_user_profile', array( __CLASS__, 'profile_own' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'profile_other' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_own' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_other' ) );
		add_action( 'user_profile_update_errors', array( __CLASS__, 'profile_errors' ), 10, 1 );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
	}

	/**
	 * Interception in progress (Login::succeeded skips its log entry).
	 *
	 * @return bool
	 */
	public static function is_pending_interception() {
		return self::$intercepting;
	}

	/**
	 * How the second step was passed in this request ('' = no second step).
	 *
	 * @return string
	 */
	public static function passed_method() {
		return self::$passed;
	}

	/* ---------------------------------------------------------------- state */

	/**
	 * Stored data of a user.
	 *
	 * @param int $uid User id.
	 * @return array
	 */
	public static function data( $uid ) {
		$d = get_user_meta( (int) $uid, self::META, true );
		return is_array( $d ) ? $d : array();
	}

	/**
	 * Two-factor is on for a user.
	 *
	 * @param int $uid User id.
	 * @return bool
	 */
	public static function is_enabled( $uid ) {
		$d = self::data( $uid );
		return ! empty( $d['secret'] );
	}

	/**
	 * Required for a user by role.
	 *
	 * @param \WP_User $user User.
	 * @param array    $cfg  Settings (default: current).
	 * @return bool
	 */
	public static function required( $user, $cfg = null ) {
		$cfg   = null === $cfg ? ( self::$cfg ? self::$cfg : Feature::config() ) : $cfg;
		$roles = isset( $cfg['twofa_roles'] ) && is_array( $cfg['twofa_roles'] ) ? $cfg['twofa_roles'] : array();
		return $user instanceof \WP_User && ! empty( $cfg['twofa'] ) && (bool) array_intersect( (array) $user->roles, $roles );
	}

	/**
	 * Backup code pepper.
	 *
	 * @return string
	 */
	private static function pepper() {
		return wp_salt( 'auth' );
	}

	/**
	 * Turn on for a user with a confirmed secret; returns the plain backup codes (shown once).
	 *
	 * @param int    $uid    User id.
	 * @param string $secret Base32 secret.
	 * @param int    $step   Step that was confirmed.
	 * @return string[]
	 */
	public static function enable( $uid, $secret, $step ) {
		$codes = Totp::backup_codes( 10 );
		$enc   = Totp::encrypt( $secret );
		update_user_meta(
			(int) $uid,
			self::META,
			array(
				'secret'     => $enc,
				'enabled_at' => time(),
				'last_step'  => (int) $step,
				'backup'     => array_map(
					function ( $c ) {
						return Totp::hash_backup( $c, self::pepper() );
					},
					$codes
				),
			)
		);
		delete_user_meta( (int) $uid, self::META_PENDING );
		self::event( $uid, 'success', 'enabled', __( 'Two-factor turned on', 'helix' ) );
		return $codes;
	}

	/**
	 * New backup codes (old ones stop working).
	 *
	 * @param int $uid User id.
	 * @return string[]
	 */
	public static function regenerate_codes( $uid ) {
		$d = self::data( $uid );
		if ( empty( $d['secret'] ) ) {
			return array();
		}
		$codes       = Totp::backup_codes( 10 );
		$d['backup'] = array_map(
			function ( $c ) {
				return Totp::hash_backup( $c, self::pepper() );
			},
			$codes
		);
		update_user_meta( (int) $uid, self::META, $d );
		self::event( $uid, 'changed', 'backup_codes', __( 'New backup codes created', 'helix' ) );
		return $codes;
	}

	/**
	 * Turn off for a user.
	 *
	 * @param int    $uid    User id.
	 * @param string $reason self|admin.
	 * @return void
	 */
	public static function disable( $uid, $reason = 'self' ) {
		delete_user_meta( (int) $uid, self::META );
		delete_user_meta( (int) $uid, self::META_PENDING );
		self::event( $uid, 'changed', 'admin' === $reason ? 'reset' : 'disabled', 'admin' === $reason ? __( 'Two-factor reset by an administrator', 'helix' ) : __( 'Two-factor turned off', 'helix' ) );
		if ( class_exists( Events::class ) ) {
			$u = get_userdata( (int) $uid );
			Events::emit(
				'shield.2fa_' . ( 'admin' === $reason ? 'reset' : 'disabled' ),
				'medium',
				/* translators: %s: user login */
				sprintf( __( 'Two-factor turned off for %s', 'helix' ), $u ? $u->user_login : '#' . (int) $uid ),
				array( 'user_id' => (int) $uid )
			);
		}
	}

	/**
	 * Check a code (TOTP or backup). Returns 'totp', 'backup' or ''.
	 *
	 * @param int    $uid  User id.
	 * @param string $code Code.
	 * @return string
	 */
	public static function check_code( $uid, $code ) {
		$d = self::data( $uid );
		if ( empty( $d['secret'] ) ) {
			return '';
		}
		$secret = Totp::decrypt( $d['secret'] );
		$digits = preg_replace( '/\D+/', '', (string) $code );
		if ( '' !== $secret && 6 === strlen( $digits ) && strlen( trim( (string) $code ) ) <= 8 ) {
			$step = Totp::verify( $secret, $digits, isset( $d['last_step'] ) ? (int) $d['last_step'] : 0 );
			if ( false !== $step ) {
				$d['last_step'] = $step;
				update_user_meta( (int) $uid, self::META, $d );
				return 'totp';
			}
			return '';
		}
		$hash = Totp::hash_backup( $code, self::pepper() );
		$list = isset( $d['backup'] ) && is_array( $d['backup'] ) ? $d['backup'] : array();
		foreach ( $list as $i => $h ) {
			if ( hash_equals( (string) $h, $hash ) ) {
				unset( $list[ $i ] );
				$d['backup'] = array_values( $list );
				update_user_meta( (int) $uid, self::META, $d );
				return 'backup';
			}
		}
		return '';
	}

	/**
	 * Remaining backup codes.
	 *
	 * @param int $uid User id.
	 * @return int
	 */
	public static function backup_left( $uid ) {
		$d = self::data( $uid );
		return isset( $d['backup'] ) && is_array( $d['backup'] ) ? count( $d['backup'] ) : 0;
	}

	/**
	 * Pending (not yet confirmed) secret of a user, created when missing or older than a day.
	 *
	 * @param int $uid User id.
	 * @return string
	 */
	public static function pending_secret( $uid ) {
		$p = get_user_meta( (int) $uid, self::META_PENDING, true );
		if ( is_array( $p ) && ! empty( $p['secret'] ) && ! empty( $p['at'] ) && time() - (int) $p['at'] < DAY_IN_SECONDS ) {
			$s = Totp::decrypt( $p['secret'] );
			if ( '' !== $s ) {
				return $s;
			}
		}
		$s = Totp::new_secret();
		update_user_meta(
			(int) $uid,
			self::META_PENDING,
			array(
				'secret' => Totp::encrypt( $s ),
				'at'     => time(),
			)
		);
		return $s;
	}

	/**
	 * Security log entry.
	 *
	 * @param int    $uid    User id.
	 * @param string $action Action.
	 * @param string $rule   Rule.
	 * @param string $detail Detail.
	 * @return void
	 */
	private static function event( $uid, $action, $rule, $detail ) {
		$u = get_userdata( (int) $uid );
		Store::log(
			array(
				'kind'       => 'twofa',
				'rule'       => $rule,
				'action'     => $action,
				'ip'         => Ip::client( self::$cfg ? self::$cfg : Feature::config() ),
				'user_id'    => (int) $uid,
				'user_login' => $u ? $u->user_login : '',
				'detail'     => $detail,
			)
		);
	}

	/* ---------------------------------------------------------------- sign-in */

	/**
	 * Remember the session token of the cookie WordPress just set.
	 *
	 * @param string $cookie     Cookie.
	 * @param int    $expire     Expire.
	 * @param int    $expiration Expiration.
	 * @param int    $user_id    User id.
	 * @param string $scheme     Scheme.
	 * @param string $token      Session token.
	 * @return void
	 */
	public static function capture_token( $cookie, $expire, $expiration, $user_id, $scheme, $token ) {
		self::$session_token = (string) $token;
	}

	/**
	 * After the password step: send users with (or required to have) two-factor to the second step.
	 *
	 * @param string   $login Login.
	 * @param \WP_User $user  User.
	 * @return void
	 */
	public static function intercept( $login, $user ) {
		if ( '' !== self::$passed || ! $user instanceof \WP_User || Feature::disabled_by_constant() ) {
			return;
		}
		if ( ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$enabled = self::is_enabled( $user->ID );
		if ( ! $enabled && ! self::required( $user ) ) {
			return;
		}
		self::$intercepting = true;
		if ( '' !== self::$session_token && class_exists( '\WP_Session_Tokens' ) ) {
			\WP_Session_Tokens::get_instance( $user->ID )->destroy( self::$session_token );
		}
		wp_clear_auth_cookie();
		// phpcs:disable WordPress.Security.NonceVerification
		$redirect = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		$remember = ! empty( $_POST['rememberme'] );
		// phpcs:enable
		$token = self::create_pending( $user->ID, $remember, $redirect, $enabled ? 'verify' : 'setup' );
		wp_safe_redirect(
			add_query_arg(
				array(
					'action' => $enabled ? 'helix_2fa' : 'helix_2fa_setup',
					'hlx_t'  => $token,
				),
				wp_login_url()
			)
		);
		exit;
	}

	/**
	 * Create a pending second-step token.
	 *
	 * @param int    $uid      User id.
	 * @param bool   $remember Remember me.
	 * @param string $redirect Redirect.
	 * @param string $mode     verify|setup.
	 * @return string
	 */
	private static function create_pending( $uid, $remember, $redirect, $mode ) {
		$token = bin2hex( random_bytes( 24 ) );
		set_transient(
			'helix_shield_2fa_' . hash( 'sha256', $token ),
			array(
				'uid'      => (int) $uid,
				'remember' => (bool) $remember,
				'redirect' => (string) $redirect,
				'mode'     => $mode,
				'tries'    => 0,
				'secret'   => 'setup' === $mode ? Totp::encrypt( Totp::new_secret() ) : '',
			),
			self::TTL
		);
		return $token;
	}

	/**
	 * Load a pending token from the request.
	 *
	 * @return array [ token, data|null ]
	 */
	private static function load_pending() {
		// phpcs:ignore WordPress.Security.NonceVerification
		$token = isset( $_REQUEST['hlx_t'] ) ? preg_replace( '/[^a-f0-9]/', '', (string) wp_unslash( $_REQUEST['hlx_t'] ) ) : '';
		if ( 48 !== strlen( $token ) ) {
			return array( '', null );
		}
		$data = get_transient( 'helix_shield_2fa_' . hash( 'sha256', $token ) );
		return array( $token, is_array( $data ) ? $data : null );
	}

	/**
	 * Save / drop a pending token.
	 *
	 * @param string     $token Token.
	 * @param array|null $data  Data (null = delete).
	 * @return void
	 */
	private static function save_pending( $token, $data ) {
		$key = 'helix_shield_2fa_' . hash( 'sha256', $token );
		if ( null === $data ) {
			delete_transient( $key );
			return;
		}
		set_transient( $key, $data, self::TTL );
	}

	/**
	 * Expired or unknown step.
	 *
	 * @return void
	 */
	private static function expired_screen() {
		$errors = new \WP_Error( 'helix_2fa_expired', __( 'This sign-in step expired or was already used. Please sign in again.', 'helix' ) );
		login_header( __( 'Two-factor sign-in', 'helix' ), '', $errors );
		echo '<p id="nav"><a href="' . esc_url( wp_login_url() ) . '">' . esc_html__( 'Back to sign in', 'helix' ) . '</a></p>';
		login_footer();
		exit;
	}

	/**
	 * Complete the sign-in and redirect.
	 *
	 * @param array  $p      Pending data.
	 * @param string $method totp|backup|setup.
	 * @param bool   $redirect Redirect now (false when a page is still shown).
	 * @return string Redirect URL.
	 */
	private static function finish( array $p, $method, $redirect = true ) {
		$user = get_userdata( (int) $p['uid'] );
		if ( ! $user ) {
			self::expired_screen();
		}
		self::$passed = $method;
		wp_set_auth_cookie( $user->ID, ! empty( $p['remember'] ) );
		/** This action is documented in wp-includes/user.php */
		do_action( 'wp_login', $user->user_login, $user );
		Login::after_full_login( $user, $method );
		$to = '' !== $p['redirect'] ? $p['redirect'] : admin_url();
		$to = apply_filters( 'login_redirect', $to, $p['redirect'], $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		if ( $redirect ) {
			wp_safe_redirect( $to );
			exit;
		}
		return $to;
	}

	/**
	 * wp-login.php?action=helix_2fa.
	 *
	 * @return void
	 */
	public static function screen_verify() {
		list( $token, $p ) = self::load_pending();
		if ( ! $p || 'verify' !== $p['mode'] ) {
			self::expired_screen();
		}
		$errors = new \WP_Error();
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( 'POST' === $method ) {
			$code = isset( $_POST['helix_code'] ) ? sanitize_text_field( wp_unslash( $_POST['helix_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$how  = self::check_code( (int) $p['uid'], $code );
			if ( '' !== $how ) {
				self::save_pending( $token, null );
				self::finish( $p, $how );
			}
			++$p['tries'];
			$u = get_userdata( (int) $p['uid'] );
			self::event( (int) $p['uid'], 'failed', 'code', __( 'Wrong two-factor code', 'helix' ) );
			if ( $p['tries'] >= self::MAX_TRIES ) {
				self::save_pending( $token, null );
				do_action( 'wp_login_failed', $u ? $u->user_login : '', new \WP_Error( 'helix_2fa', '' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				self::expired_screen();
			}
			self::save_pending( $token, $p );
			$errors->add( 'helix_2fa', __( 'That code did not work. Check the time on your phone and try the newest code.', 'helix' ) );
		}
		login_header( __( 'Two-factor sign-in', 'helix' ), '<p class="message">' . esc_html__( 'Enter the 6-digit code from your authenticator app, or one of your backup codes.', 'helix' ) . '</p>', $errors );
		echo '<form name="helix2fa" id="loginform" action="' . esc_url( add_query_arg( 'action', 'helix_2fa', wp_login_url() ) ) . '" method="post" autocomplete="off">';
		echo '<input type="hidden" name="hlx_t" value="' . esc_attr( $token ) . '">';
		echo '<p><label for="helix_code">' . esc_html__( 'Authentication code', 'helix' ) . '</label>';
		echo '<input type="text" name="helix_code" id="helix_code" class="input" inputmode="numeric" autocomplete="one-time-code" spellcheck="false" maxlength="12" required autofocus></p>';
		echo '<p class="submit"><input type="submit" class="button button-primary button-large" value="' . esc_attr__( 'Verify and sign in', 'helix' ) . '"></p>';
		echo '</form>';
		echo '<p id="nav">' . esc_html__( 'Lost your phone? Use a backup code. No backup codes? Ask another administrator to reset two-factor for your account.', 'helix' ) . '</p>';
		login_footer( 'helix_code' );
		exit;
	}

	/**
	 * wp-login.php?action=helix_2fa_setup (role requires two-factor, user has not set it up).
	 *
	 * @return void
	 */
	public static function screen_setup() {
		list( $token, $p ) = self::load_pending();
		if ( ! $p || 'setup' !== $p['mode'] ) {
			self::expired_screen();
		}
		$user = get_userdata( (int) $p['uid'] );
		if ( ! $user ) {
			self::expired_screen();
		}
		$secret = Totp::decrypt( $p['secret'] );
		$errors = new \WP_Error();
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( 'POST' === $method && '' !== $secret ) {
			$code = isset( $_POST['helix_code'] ) ? sanitize_text_field( wp_unslash( $_POST['helix_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$step = Totp::verify( $secret, $code );
			if ( false !== $step ) {
				self::save_pending( $token, null );
				$codes = self::enable( $user->ID, $secret, $step );
				$to    = self::finish( $p, 'setup', false );
				login_header( __( 'Save your backup codes', 'helix' ), '<p class="message">' . esc_html__( 'Two-factor is on. Each backup code works once if you lose your phone. They are shown only now.', 'helix' ) . '</p>' );
				self::codes_html( $codes );
				echo '<p class="submit"><a class="button button-primary button-large" href="' . esc_url( $to ) . '">' . esc_html__( 'I saved them, continue', 'helix' ) . '</a></p>';
				login_footer();
				exit;
			}
			++$p['tries'];
			if ( $p['tries'] >= self::MAX_TRIES ) {
				self::save_pending( $token, null );
				self::expired_screen();
			}
			self::save_pending( $token, $p );
			$errors->add( 'helix_2fa', __( 'That code did not work. Scan the code again and enter the newest 6 digits.', 'helix' ) );
		}
		$uri = Totp::uri( $secret, $user->user_login, get_bloginfo( 'name' ) );
		login_header( __( 'Set up two-factor sign-in', 'helix' ), '<p class="message">' . esc_html__( 'Your role needs two-factor sign-in. Scan this code with an authenticator app (for example Google Authenticator, Microsoft Authenticator, 1Password or Aegis), then enter the 6-digit code.', 'helix' ) . '</p>', $errors );
		echo '<form name="helix2fasetup" id="loginform" action="' . esc_url( add_query_arg( 'action', 'helix_2fa_setup', wp_login_url() ) ) . '" method="post" autocomplete="off">';
		echo '<input type="hidden" name="hlx_t" value="' . esc_attr( $token ) . '">';
		echo '<div style="display:flex;justify-content:center;margin:0 0 12px">' . self::qr_html( $uri ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG built from our own path data.
		echo '<p style="font-size:12px;word-break:break-all">' . esc_html__( 'Can’t scan? Enter this key:', 'helix' ) . ' <code>' . esc_html( trim( chunk_split( $secret, 4, ' ' ) ) ) . '</code></p>';
		echo '<p><label for="helix_code">' . esc_html__( 'Code from the app', 'helix' ) . '</label>';
		echo '<input type="text" name="helix_code" id="helix_code" class="input" inputmode="numeric" autocomplete="one-time-code" maxlength="8" required></p>';
		echo '<p class="submit"><input type="submit" class="button button-primary button-large" value="' . esc_attr__( 'Turn on and sign in', 'helix' ) . '"></p>';
		echo '</form>';
		login_footer( 'helix_code' );
		exit;
	}

	/**
	 * QR SVG markup.
	 *
	 * @param string $uri URI.
	 * @return string
	 */
	public static function qr_html( $uri ) {
		return Qr::svg( $uri, 192, __( 'QR code for your authenticator app', 'helix' ) );
	}

	/**
	 * Backup codes list.
	 *
	 * @param string[] $codes Codes.
	 * @return void
	 */
	private static function codes_html( array $codes ) {
		echo '<ol style="font-family:Consolas,Monaco,monospace;font-size:15px;columns:2;margin:0 0 16px 1.5em">';
		foreach ( $codes as $c ) {
			echo '<li>' . esc_html( $c ) . '</li>';
		}
		echo '</ol>';
	}

	/**
	 * Refuse password logins over XML-RPC for users with two-factor (hooked on wp_authenticate_user,
	 * which only the password check applies; Jetpack tokens and application passwords pass).
	 *
	 * @param \WP_User|\WP_Error|null $user User.
	 * @return \WP_User|\WP_Error|null
	 */
	public static function xmlrpc_guard( $user ) {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST && $user instanceof \WP_User && ! Feature::disabled_by_constant() && ( self::is_enabled( $user->ID ) || self::required( $user ) ) ) {
			return new \WP_Error( 'helix_2fa_xmlrpc', __( 'This account uses two-factor sign-in. Use an application password for XML-RPC.', 'helix' ) );
		}
		return $user;
	}

	/* ---------------------------------------------------------------- profile */

	/**
	 * Own profile section.
	 *
	 * @param \WP_User $user User.
	 * @return void
	 */
	public static function profile_own( $user ) {
		echo '<h2 id="helix-2fa">' . esc_html__( 'Two-factor sign-in', 'helix' ) . '</h2><table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Status', 'helix' ) . '</th><td>';
		if ( self::is_enabled( $user->ID ) ) {
			$d = self::data( $user->ID );
			/* translators: 1: date, 2: number of codes */
			echo '<p><strong>' . esc_html__( 'On', 'helix' ) . '</strong> — ' . esc_html( sprintf( __( 'since %1$s. %2$d backup codes left.', 'helix' ), wp_date( get_option( 'date_format' ), (int) $d['enabled_at'] ), self::backup_left( $user->ID ) ) ) . '</p>';
			echo '<p><label><input type="checkbox" name="helix_2fa_regen" value="1"> ' . esc_html__( 'Create new backup codes (the old ones stop working)', 'helix' ) . '</label></p>';
			echo '<p><label><input type="checkbox" name="helix_2fa_disable" value="1"> ' . esc_html__( 'Turn off two-factor sign-in', 'helix' ) . '</label></p>';
			echo '<p><label for="helix_2fa_confirm">' . esc_html__( 'Current code (needed for either change)', 'helix' ) . '</label><br><input type="text" class="regular-text" style="max-width:10em" id="helix_2fa_confirm" name="helix_2fa_confirm" inputmode="numeric" autocomplete="one-time-code"></p>';
			if ( self::required( $user ) ) {
				echo '<p class="description">' . esc_html__( 'Your role requires two-factor. If you turn it off you will be asked to set it up again at your next sign-in.', 'helix' ) . '</p>';
			}
		} else {
			$secret = self::pending_secret( $user->ID );
			$uri    = Totp::uri( $secret, $user->user_login, get_bloginfo( 'name' ) );
			echo '<p>' . esc_html__( 'Off. Add a second step to your sign-in: scan this code with an authenticator app, then enter the 6-digit code it shows and save your profile.', 'helix' ) . '</p>';
			echo '<div style="margin:12px 0">' . self::qr_html( $uri ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG built from our own path data.
			echo '<p>' . esc_html__( 'Can’t scan? Enter this key:', 'helix' ) . ' <code>' . esc_html( trim( chunk_split( $secret, 4, ' ' ) ) ) . '</code></p>';
			echo '<p><label for="helix_2fa_enable_code">' . esc_html__( 'Code from the app', 'helix' ) . '</label><br><input type="text" class="regular-text" style="max-width:10em" id="helix_2fa_enable_code" name="helix_2fa_enable_code" inputmode="numeric" autocomplete="one-time-code"></p>';
		}
		echo '</td></tr></table>';
	}

	/**
	 * Another user's profile (admins): status and reset.
	 *
	 * @param \WP_User $user User.
	 * @return void
	 */
	public static function profile_other( $user ) {
		if ( ! current_user_can( 'edit_user', $user->ID ) ) {
			return;
		}
		echo '<h2 id="helix-2fa">' . esc_html__( 'Two-factor sign-in', 'helix' ) . '</h2><table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'Status', 'helix' ) . '</th><td>';
		if ( self::is_enabled( $user->ID ) ) {
			echo '<p><strong>' . esc_html__( 'On', 'helix' ) . '</strong></p>';
			echo '<p><label><input type="checkbox" name="helix_2fa_reset" value="1"> ' . esc_html__( 'Reset two-factor for this user (use when they lost their phone and backup codes)', 'helix' ) . '</label></p>';
		} else {
			echo '<p>' . esc_html__( 'Off. Only the user can set it up, from their own profile.', 'helix' ) . ( self::required( $user ) ? ' ' . esc_html__( 'Their role requires it, so they will be asked at their next sign-in.', 'helix' ) : '' ) . '</p>';
		}
		echo '</td></tr></table>';
	}

	/**
	 * Save own profile (core already checked the update-user nonce).
	 *
	 * @param int $uid User id.
	 * @return void
	 */
	public static function save_own( $uid ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( get_current_user_id() !== (int) $uid ) {
			return;
		}
		$enable_code = isset( $_POST['helix_2fa_enable_code'] ) ? sanitize_text_field( wp_unslash( $_POST['helix_2fa_enable_code'] ) ) : '';
		$confirm     = isset( $_POST['helix_2fa_confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['helix_2fa_confirm'] ) ) : '';
		$regen       = ! empty( $_POST['helix_2fa_regen'] );
		$off         = ! empty( $_POST['helix_2fa_disable'] );
		// phpcs:enable
		if ( ! self::is_enabled( $uid ) ) {
			if ( '' === $enable_code ) {
				return;
			}
			$secret = self::pending_secret( $uid );
			$step   = Totp::verify( $secret, $enable_code );
			if ( false === $step ) {
				self::$profile_errors[] = __( 'Two-factor was not turned on: the code did not match. Enter the newest code from the app.', 'helix' );
				return;
			}
			set_transient( 'helix_shield_2fa_codes_' . (int) $uid, self::enable( $uid, $secret, $step ), 600 );
			return;
		}
		if ( ! $regen && ! $off ) {
			return;
		}
		if ( '' === self::check_code( $uid, $confirm ) ) {
			self::$profile_errors[] = __( 'Two-factor was not changed: enter a current code from your app (or a backup code).', 'helix' );
			return;
		}
		if ( $off ) {
			self::disable( $uid, 'self' );
			return;
		}
		set_transient( 'helix_shield_2fa_codes_' . (int) $uid, self::regenerate_codes( $uid ), 600 );
	}

	/**
	 * Save another user's profile (admin reset). Core checked edit_user and the nonce.
	 *
	 * @param int $uid User id.
	 * @return void
	 */
	public static function save_other( $uid ) {
		if ( ! empty( $_POST['helix_2fa_reset'] ) && current_user_can( 'edit_user', $uid ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			self::disable( $uid, 'admin' );
		}
	}

	/**
	 * Report profile errors.
	 *
	 * @param \WP_Error $errors Errors.
	 * @return void
	 */
	public static function profile_errors( $errors ) {
		foreach ( self::$profile_errors as $i => $msg ) {
			$errors->add( 'helix_2fa_' . $i, $msg );
		}
	}

	/**
	 * Admin notices: backup codes shown once; reminder for required roles.
	 *
	 * @return void
	 */
	public static function notices() {
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return;
		}
		$codes = get_transient( 'helix_shield_2fa_codes_' . $uid );
		if ( is_array( $codes ) && $codes ) {
			delete_transient( 'helix_shield_2fa_codes_' . $uid );
			echo '<div class="notice notice-success"><p><strong>' . esc_html__( 'Two-factor: save your backup codes now', 'helix' ) . '</strong> ' . esc_html__( 'Each one works once if you lose your phone. They will not be shown again.', 'helix' ) . '</p>';
			self::codes_html( $codes );
			echo '</div>';
			return;
		}
		$user = wp_get_current_user();
		if ( self::required( $user ) && ! self::is_enabled( $uid ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Your role requires two-factor sign-in. Set it up on your profile now; otherwise you will be asked at your next sign-in.', 'helix' ) . ' <a href="' . esc_url( admin_url( 'profile.php#helix-2fa' ) ) . '">' . esc_html__( 'Set up two-factor', 'helix' ) . '</a></p></div>';
		}
	}

	/* ---------------------------------------------------------------- reporting */

	/**
	 * Administrators without two-factor.
	 *
	 * @param int $limit Max returned.
	 * @return array { total, without, users: [ {id, login} ] }
	 */
	public static function admin_coverage( $limit = 20 ) {
		$admins  = get_users(
			array(
				'role'   => 'administrator',
				'fields' => array( 'ID', 'user_login' ),
				'number' => 500,
			)
		);
		$without = array();
		foreach ( $admins as $a ) {
			if ( ! self::is_enabled( (int) $a->ID ) ) {
				$without[] = array(
					'id'    => (int) $a->ID,
					'login' => (string) $a->user_login,
				);
			}
		}
		return array(
			'total'   => count( $admins ),
			'without' => count( $without ),
			'users'   => array_slice( $without, 0, $limit ),
		);
	}

	/**
	 * Users list for the UI (paged).
	 *
	 * @param array $args role, status (on|off|''), page, per_page, q.
	 * @return array [ items, total ]
	 */
	public static function users( array $args ) {
		$q = array(
			'number'      => max( 1, min( 100, (int) $args['per_page'] ) ),
			'paged'       => max( 1, (int) $args['page'] ),
			'orderby'     => 'login',
			'count_total' => true,
			'fields'      => 'all',
		);
		if ( ! empty( $args['role'] ) ) {
			$q['role'] = $args['role'];
		} else {
			$q['capability__in'] = array( 'edit_posts' );
		}
		if ( 'on' === $args['status'] ) {
			$q['meta_query'] = array(
				array(
					'key' => self::META,
					'compare' => 'EXISTS',
				),
			); // phpcs:ignore WordPress.DB.SlowDBQuery
		} elseif ( 'off' === $args['status'] ) {
			$q['meta_query'] = array(
				array(
					'key' => self::META,
					'compare' => 'NOT EXISTS',
				),
			); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		if ( ! empty( $args['q'] ) ) {
			$q['search']         = '*' . $args['q'] . '*';
			$q['search_columns'] = array( 'user_login', 'user_email', 'display_name' );
		}
		$uq    = new \WP_User_Query( $q );
		$cfg   = self::$cfg ? self::$cfg : Feature::config();
		$items = array();
		foreach ( (array) $uq->get_results() as $u ) {
			$d       = self::data( $u->ID );
			$items[] = array(
				'id'          => (int) $u->ID,
				'login'       => $u->user_login,
				'name'        => $u->display_name,
				'roles'       => array_values( (array) $u->roles ),
				'enabled'     => ! empty( $d['secret'] ),
				'enabled_at'  => ! empty( $d['enabled_at'] ) ? gmdate( 'c', (int) $d['enabled_at'] ) : null,
				'backup_left' => isset( $d['backup'] ) ? count( (array) $d['backup'] ) : 0,
				'required'    => self::required( $u, $cfg ),
				'edit_url'    => get_edit_user_link( $u->ID ) . '#helix-2fa',
			);
		}
		return array( $items, (int) $uq->get_total() );
	}
}
