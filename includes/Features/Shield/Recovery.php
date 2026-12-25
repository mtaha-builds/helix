<?php
/**
 * One-time recovery URL: undoes every blocking setting if the owner is ever locked out.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

use Helix\Core\Events;
use Helix\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The URL is shown once in the app (only its hash is stored). Visiting it: puts the firewall and
 * login limits in a safe state (firewall off, login limit off, CAPTCHA off), releases every
 * lockout for the visitor's IP, allow-lists that IP, and burns the token.
 */
final class Recovery {

	const PARAM = 'helix_shield_recovery';

	/**
	 * Create a new token; returns the URL (shown once).
	 *
	 * @return string
	 */
	public static function create() {
		$token = bin2hex( random_bytes( 24 ) );
		Feature::update_state(
			array(
				'recovery_hash'    => hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ),
				'recovery_created' => time(),
				'recovery_user'    => get_current_user_id(),
			)
		);
		return add_query_arg( self::PARAM, $token, wp_login_url() );
	}

	/**
	 * Whether a token exists.
	 *
	 * @return array|null { created, user }
	 */
	public static function info() {
		$s = Feature::state();
		if ( empty( $s['recovery_hash'] ) ) {
			return null;
		}
		return array(
			'created' => ! empty( $s['recovery_created'] ) ? gmdate( 'c', (int) $s['recovery_created'] ) : null,
			'user'    => isset( $s['recovery_user'] ) ? (int) $s['recovery_user'] : 0,
		);
	}

	/**
	 * Handle a visit with the token (runs on plugins_loaded, before any blocking).
	 *
	 * @return bool True when the recovery ran.
	 */
	public static function maybe_handle() {
		if ( empty( $_GET[ self::PARAM ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return false;
		}
		$token = preg_replace( '/[^a-f0-9]/', '', (string) wp_unslash( $_GET[ self::PARAM ] ) ); // phpcs:ignore WordPress.Security
		$state = Feature::state();
		if ( 48 !== strlen( $token ) || empty( $state['recovery_hash'] ) || ! hash_equals( (string) $state['recovery_hash'], hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ) ) ) {
			return false;
		}
		$cfg = Feature::config();
		$ip  = Ip::client( $cfg );
		self::apply( $ip );
		add_filter(
			'wp_login_errors',
			static function ( $errors ) {
				$errors->add( 'helix_recovered', __( 'Helix recovery used: the firewall, login limits and CAPTCHA are off, lockouts for your address were cleared and your address was allow-listed. Sign in and review the Shield settings. The recovery link no longer works; create a new one in Helix.', 'helix' ), 'message' );
				return $errors;
			}
		);
		return true;
	}

	/**
	 * Apply the safe state.
	 *
	 * @param string $ip Visitor IP.
	 * @return void
	 */
	public static function apply( $ip ) {
		$feature = Feature::instance() ? Feature::instance() : new Feature();
		$cfg     = $feature->settings();
		$allow   = trim( (string) $cfg['allow_ips'] );
		if ( '' !== $ip && ! Ip::in_list( $ip, Ip::parse_list( $allow ) ) ) {
			$allow .= ( '' !== $allow ? "\n" : '' ) . $ip . ' # recovery ' . gmdate( 'Y-m-d' );
		}
		$feature->update_settings(
			array(
				'firewall'         => false,
				'login_limit'      => false,
				'captcha_login'    => false,
				'captcha_register' => false,
				'captcha_lostpw'   => false,
				'allow_ips'        => $allow,
			)
		);
		Store::release( array(), $ip );
		$state = Feature::state();
		unset( $state['recovery_hash'], $state['recovery_created'], $state['recovery_user'] );
		$state['recovered_at'] = time();
		update_option( 'helix_shield_state', $state, false );
		Store::log(
			array(
				'kind'   => 'admin',
				'rule'   => 'recovery',
				'action' => 'changed',
				'ip'     => $ip,
				'detail' => __( 'Recovery link used: protections switched off', 'helix' ),
			)
		);
		if ( class_exists( Events::class ) ) {
			Events::emit( 'shield.recovery', 'high', __( 'Shield recovery link used', 'helix' ), array( 'ip' => $ip ) );
		}
	}
}
