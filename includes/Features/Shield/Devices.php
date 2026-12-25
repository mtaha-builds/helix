<?php
/**
 * New-device notice for administrator sign-ins.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

defined( 'ABSPATH' ) || exit;

/**
 * A random device cookie (HttpOnly) is remembered per admin (hashed, last 10 devices).
 * A sign-in without a known cookie is logged; the email is sent only when the owner opted in.
 */
final class Devices {

	const META   = '_helix_shield_devices';
	const COOKIE = 'helix_shield_dev';

	/**
	 * Check a sign-in.
	 *
	 * @param \WP_User $user  User.
	 * @param string   $ip    IP.
	 * @param bool     $email Send the email notice.
	 * @return bool True when the device was new.
	 */
	public static function check( $user, $ip, $email ) {
		$name   = self::COOKIE . '_' . ( defined( 'COOKIEHASH' ) ? COOKIEHASH : md5( home_url() ) );
		$cookie = isset( $_COOKIE[ $name ] ) ? preg_replace( '/[^a-f0-9]/', '', (string) wp_unslash( $_COOKIE[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$known  = get_user_meta( $user->ID, self::META, true );
		$known  = is_array( $known ) ? $known : array();
		$hash   = '' !== $cookie ? hash_hmac( 'sha256', $cookie, wp_salt( 'auth' ) ) : '';
		if ( '' !== $hash && isset( $known[ $hash ] ) ) {
			$known[ $hash ] = time();
			update_user_meta( $user->ID, self::META, $known );
			return false;
		}
		$token          = bin2hex( random_bytes( 16 ) );
		$known[ hash_hmac( 'sha256', $token, wp_salt( 'auth' ) ) ] = time();
		arsort( $known );
		update_user_meta( $user->ID, self::META, array_slice( $known, 0, 10, true ) );
		if ( ! headers_sent() ) {
			setcookie( $name, $token, time() + YEAR_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
		}
		$first = 1 === count( $known );
		Store::log(
			array(
				'kind'       => 'login',
				'rule'       => 'new_device',
				'action'     => 'logged',
				'ip'         => $ip,
				'user_id'    => $user->ID,
				'user_login' => $user->user_login,
				'detail'     => $first ? __( 'First device remembered for this administrator', 'helix' ) : __( 'Administrator signed in from a new device or browser', 'helix' ),
			)
		);
		if ( $email && ! $first && is_email( $user->user_email ) ) {
			$ua   = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
			/* translators: %s: site name */
			$subject = sprintf( __( '[%s] New sign-in to your administrator account', 'helix' ), $site );
			$body    = sprintf(
				/* translators: 1: user, 2: site URL, 3: time, 4: IP, 5: browser */
				__( "Hi %1\$s,\n\nYour administrator account on %2\$s was just used to sign in from a device or browser we have not seen before.\n\nTime: %3\$s\nIP address: %4\$s\nBrowser: %5\$s\n\nIf this was you, there is nothing to do.\nIf it was not you, change your password now and turn on two-factor sign-in from your profile.\n\nThis notice was sent by Helix because the site owner turned on new-device alerts.", 'helix' ),
				$user->display_name,
				home_url(),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
				$ip,
				$ua
			);
			wp_mail( $user->user_email, $subject, $body );
		}
		return ! $first;
	}
}
