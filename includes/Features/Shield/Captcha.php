<?php
/**
 * Built-in CAPTCHA: browser proof-of-work with a math question fallback. No external service.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

defined( 'ABSPATH' ) || exit;

/**
 * Challenge token: "<salt>.<ts>.<bits>.<answer-mac>.<sig>" signed with HMAC-SHA256; the math answer
 * itself is never in the token.
 * The browser finds a nonce so that sha256( token + ':' + nonce ) starts with <bits> zero bits.
 * Without JavaScript the visitor answers "a + b". Each token is accepted once (replay guard).
 */
final class Captcha {

	/**
	 * Token lifetime (seconds).
	 */
	const TTL = 1200;

	/**
	 * Settings.
	 *
	 * @var array
	 */
	private static $cfg = array();

	/**
	 * Boot (only when at least one form is protected).
	 *
	 * @param array $cfg Settings.
	 * @return void
	 */
	public static function boot( array $cfg ) {
		self::$cfg = $cfg;
		add_action( 'login_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		if ( ! empty( $cfg['captcha_login'] ) ) {
			add_action( 'login_form', array( __CLASS__, 'field' ) );
		}
		if ( ! empty( $cfg['captcha_register'] ) ) {
			add_action( 'register_form', array( __CLASS__, 'field' ) );
			add_filter( 'registration_errors', array( __CLASS__, 'check_register' ), 10, 1 );
		}
		if ( ! empty( $cfg['captcha_lostpw'] ) ) {
			add_action( 'lostpassword_form', array( __CLASS__, 'field' ) );
			add_action( 'lostpassword_post', array( __CLASS__, 'check_lostpassword' ), 10, 1 );
		}
	}

	/**
	 * Difficulty in leading zero bits (12-22).
	 *
	 * @return int
	 */
	private static function bits() {
		$b = isset( self::$cfg['captcha_bits'] ) ? (int) self::$cfg['captcha_bits'] : 16;
		return max( 12, min( 22, $b ) );
	}

	/**
	 * Signing key.
	 *
	 * @return string
	 */
	private static function key() {
		return hash_hmac( 'sha256', 'helix-shield-captcha-v1', wp_salt( 'nonce' ) );
	}

	/**
	 * New challenge.
	 *
	 * @param int $bits Bits.
	 * @param int $now  Time (tests).
	 * @return array token, a, b
	 */
	public static function challenge( $bits = null, $now = null ) {
		$bits = null === $bits ? self::bits() : (int) $bits;
		$now  = null === $now ? time() : (int) $now;
		$salt = bin2hex( random_bytes( 8 ) );
		$a    = random_int( 2, 9 );
		$b    = random_int( 1, 9 );
		$body = $salt . '.' . $now . '.' . $bits . '.' . self::answer_mac( $salt, $a + $b );
		return array(
			'token' => $body . '.' . substr( hash_hmac( 'sha256', $body, self::key() ), 0, 32 ),
			'a'     => $a,
			'b'     => $b,
		);
	}

	/**
	 * Leading zero bits of a hex digest.
	 *
	 * @param string $hex Hex.
	 * @return int
	 */
	public static function zero_bits( $hex ) {
		$n   = 0;
		$len = strlen( $hex );
		for ( $i = 0; $i < $len; $i++ ) {
			$v = hexdec( $hex[ $i ] );
			if ( 0 === $v ) {
				$n += 4;
				continue;
			}
			if ( $v < 2 ) {
				$n += 3;
			} elseif ( $v < 4 ) {
				$n += 2;
			} elseif ( $v < 8 ) {
				$n += 1;
			}
			break;
		}
		return $n;
	}

	/**
	 * Verify a solution (pure; replay guard is separate).
	 *
	 * @param string $token  Token.
	 * @param string $nonce  PoW nonce ('' = none).
	 * @param string $answer Math answer ('' = none).
	 * @param int    $now    Time (tests).
	 * @return true|string True or an error code (bad_token|expired|unsolved|wrong_answer).
	 */
	public static function check( $token, $nonce, $answer, $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$parts = explode( '.', (string) $token );
		if ( 5 !== count( $parts ) ) {
			return 'bad_token';
		}
		list( $salt, $ts, $bits, $mac, $sig ) = $parts;
		$body                                = $salt . '.' . $ts . '.' . $bits . '.' . $mac;
		if ( ! hash_equals( substr( hash_hmac( 'sha256', $body, self::key() ), 0, 32 ), (string) $sig ) ) {
			return 'bad_token';
		}
		if ( (int) $ts > $now + 60 || $now - (int) $ts > self::TTL ) {
			return 'expired';
		}
		$nonce = preg_replace( '/[^0-9]/', '', (string) $nonce );
		if ( '' !== $nonce && strlen( $nonce ) <= 12 ) {
			if ( self::zero_bits( hash( 'sha256', $token . ':' . $nonce ) ) >= (int) $bits ) {
				return true;
			}
			return 'unsolved';
		}
		$answer = trim( (string) $answer );
		if ( '' === $answer ) {
			return 'unsolved';
		}
		return ctype_digit( $answer ) && strlen( $answer ) <= 3 && hash_equals( (string) $mac, self::answer_mac( $salt, (int) $answer ) ) ? true : 'wrong_answer';
	}

	/**
	 * MAC of the math answer (the answer itself never appears in the token).
	 *
	 * @param string $salt   Salt.
	 * @param int    $answer Answer.
	 * @return string
	 */
	private static function answer_mac( $salt, $answer ) {
		return substr( hash_hmac( 'sha256', 'ans|' . $salt . '|' . (int) $answer, self::key() ), 0, 16 );
	}

	/**
	 * Verify the posted fields, with a one-time-use guard.
	 *
	 * @return true|\WP_Error
	 */
	public static function verify_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the token is the CSRF-free challenge.
		$token  = isset( $_POST['helix_cap_token'] ) ? sanitize_text_field( wp_unslash( $_POST['helix_cap_token'] ) ) : '';
		$nonce  = isset( $_POST['helix_cap_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['helix_cap_nonce'] ) ) : '';
		$answer = isset( $_POST['helix_cap_answer'] ) ? sanitize_text_field( wp_unslash( $_POST['helix_cap_answer'] ) ) : '';
		// phpcs:enable
		$res = self::check( $token, $nonce, $answer );
		$key = 'helix_shield_cap_' . md5( $token );
		if ( 'bad_token' !== $res && 'expired' !== $res ) {
			// A genuine token is good for one attempt only, right or wrong, so the sum fallback
			// cannot be brute-forced by resubmitting the same token with every possible answer.
			if ( get_transient( $key ) ) {
				return new \WP_Error( 'helix_captcha', '<strong>' . esc_html__( 'Error:', 'helix' ) . '</strong> ' . esc_html__( 'The security check was already used. Please try again.', 'helix' ) );
			}
			set_transient( $key, 1, self::TTL + 60 );
		}
		if ( true !== $res ) {
			$msg = 'wrong_answer' === $res
				? __( 'The answer to the security question is not right. Please try again.', 'helix' )
				: ( 'expired' === $res ? __( 'The security check expired. Please try again.', 'helix' ) : __( 'Please complete the security check and try again.', 'helix' ) );
			return new \WP_Error( 'helix_captcha', '<strong>' . esc_html__( 'Error:', 'helix' ) . '</strong> ' . esc_html( $msg ) );
		}
		return true;
	}

	/**
	 * A POST of the wp-login.php sign-in form (not XML-RPC, REST or application passwords).
	 *
	 * @return bool
	 */
	public static function is_login_form_post() {
		if ( ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return 'POST' === $method && isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] && isset( $_POST['log'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Login screen script (tiny, no dependencies).
	 *
	 * @return void
	 */
	public static function enqueue() {
		$file = __DIR__ . '/assets/pow.js';
		$ver  = file_exists( $file ) ? (string) filemtime( $file ) : '1';
		wp_enqueue_script( 'helix-shield-pow', plugins_url( 'assets/pow.js', __FILE__ ), array(), $ver, true );
		wp_add_inline_style( 'login', '.hlx-shield-cap{margin:0 0 16px}.hlx-shield-cap__status{font-size:13px;color:#50575e;margin:0}.hlx-shield-cap__math label{display:block;margin-bottom:4px}.hlx-shield-cap.is-solved .hlx-shield-cap__math{display:none}.hlx-shield-cap:not(.is-js) .hlx-shield-cap__status{display:none}' );
	}

	/**
	 * Form field.
	 *
	 * @return void
	 */
	public static function field() {
		$c  = self::challenge();
		$id = 'helix-cap-' . substr( md5( $c['token'] ), 0, 6 );
		echo '<div class="hlx-shield-cap" data-helix-pow data-bits="' . esc_attr( (string) self::bits() ) . '">';
		echo '<input type="hidden" name="helix_cap_token" value="' . esc_attr( $c['token'] ) . '">';
		echo '<input type="hidden" name="helix_cap_nonce" value="">';
		echo '<p class="hlx-shield-cap__status" role="status" aria-live="polite" data-wait="' . esc_attr__( 'Finishing the security check…', 'helix' ) . '" data-done="' . esc_attr__( 'Security check passed.', 'helix' ) . '">' . esc_html__( 'Running a quick security check in your browser…', 'helix' ) . '</p>';
		echo '<p class="hlx-shield-cap__math"><label for="' . esc_attr( $id ) . '">';
		/* translators: 1: number, 2: number */
		echo esc_html( sprintf( __( 'Security question: what is %1$d + %2$d?', 'helix' ), $c['a'], $c['b'] ) );
		echo '</label><input type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" class="input" id="' . esc_attr( $id ) . '" name="helix_cap_answer" size="4"></p>';
		echo '</div>';
	}

	/**
	 * Registration form check.
	 *
	 * @param \WP_Error $errors Errors.
	 * @return \WP_Error
	 */
	public static function check_register( $errors ) {
		$res = self::verify_request();
		if ( is_wp_error( $res ) ) {
			$errors->add( 'helix_captcha', $res->get_error_message() );
			self::log_fail( 'register' );
		}
		return $errors;
	}

	/**
	 * Lost password form check.
	 *
	 * @param \WP_Error $errors Errors.
	 * @return void
	 */
	public static function check_lostpassword( $errors ) {
		if ( ! is_wp_error( $errors ) || ! isset( $GLOBALS['pagenow'] ) || 'wp-login.php' !== $GLOBALS['pagenow'] ) {
			return;
		}
		$res = self::verify_request();
		if ( is_wp_error( $res ) ) {
			$errors->add( 'helix_captcha', $res->get_error_message() );
			self::log_fail( 'lostpassword' );
		}
	}

	/**
	 * Log a failed CAPTCHA.
	 *
	 * @param string $form Form.
	 * @return void
	 */
	private static function log_fail( $form ) {
		Store::log(
			array(
				'kind'   => 'captcha',
				'rule'   => $form,
				'action' => 'failed',
				'ip'     => Ip::client( self::$cfg ),
			)
		);
	}
}
