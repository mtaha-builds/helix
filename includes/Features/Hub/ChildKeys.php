<?php
/**
 * Child side: pairing keys issued to hubs.
 *
 * @package Helix
 */

namespace Helix\Features\Hub;

defined( 'ABSPATH' ) || exit;

/**
 * Keys live in a non-autoloaded option; secrets are encrypted at rest.
 *
 * A key starts "pending" with a 30 minute window. The hub's first signed call (hello)
 * activates it. Pending keys that are never used expire and are pruned.
 */
final class ChildKeys {

	/**
	 * Option name.
	 */
	const OPTION = 'helix_hub_child_keys';

	/**
	 * Pairing window in seconds.
	 */
	const PAIRING_TTL = 1800;

	/**
	 * Maximum keys kept (active + pending).
	 */
	const MAX_KEYS = 50;

	/**
	 * All key records (pruned of expired pending keys).
	 *
	 * @return array key_id => record
	 */
	public static function all() {
		$keys = get_option( self::OPTION, array() );
		$keys = is_array( $keys ) ? $keys : array();
		$now  = time();
		$keep = array();
		foreach ( $keys as $id => $rec ) {
			if ( ! is_array( $rec ) || empty( $rec['secret'] ) ) {
				continue;
			}
			if ( 'pending' === ( isset( $rec['status'] ) ? $rec['status'] : '' ) && (int) $rec['expires'] < $now ) {
				continue;
			}
			$keep[ (string) $id ] = $rec;
		}
		if ( count( $keep ) !== count( $keys ) ) {
			update_option( self::OPTION, $keep, false );
		}
		return $keep;
	}

	/**
	 * One record.
	 *
	 * @param string $key_id Key id.
	 * @return array|null
	 */
	public static function get( $key_id ) {
		$all    = self::all();
		$key_id = (string) $key_id;
		return isset( $all[ $key_id ] ) ? $all[ $key_id ] : null;
	}

	/**
	 * Save all records.
	 *
	 * @param array $keys Records.
	 * @return void
	 */
	private static function save( array $keys ) {
		update_option( self::OPTION, $keys, false );
	}

	/**
	 * Issue a new pairing code.
	 *
	 * @param string $label Optional label shown in the connected hubs list.
	 * @return array|\WP_Error { code, key_id, expires }
	 */
	public static function issue( $label = '' ) {
		if ( ! Crypto::available() ) {
			return new \WP_Error( 'helix_hub_no_crypto', __( 'This server has neither libsodium nor OpenSSL AES-GCM, so Helix cannot store a pairing secret safely.', 'helix' ), array( 'status' => 500 ) );
		}
		$keys = self::all();
		if ( count( $keys ) >= self::MAX_KEYS ) {
			return new \WP_Error( 'helix_hub_too_many_keys', __( 'This site already has 50 hub connections or pending codes. Revoke one first.', 'helix' ), array( 'status' => 409 ) );
		}
		$key_id  = 'hk_' . strtolower( Crypto::b64url_encode( random_bytes( 9 ) ) );
		$key_id  = preg_replace( '/[^a-z0-9_]/', 'x', $key_id );
		$secret  = random_bytes( 32 );
		$expires = time() + self::PAIRING_TTL;

		$keys[ $key_id ] = array(
			'id'        => $key_id,
			'secret'    => Crypto::encrypt( $secret ),
			'status'    => 'pending',
			'label'     => sanitize_text_field( (string) $label ),
			'created'   => time(),
			'expires'   => $expires,
			'activated' => 0,
			'last_used' => 0,
			'hub_url'   => '',
			'hub_name'  => '',
		);
		self::save( $keys );

		$payload = array(
			'v' => 1,
			'u' => home_url( '/' ),
			'r' => rest_url(),
			'k' => $key_id,
			's' => Crypto::b64url_encode( $secret ),
			'e' => $expires,
		);
		return array(
			'code'    => 'HLX1.' . Crypto::b64url_encode( wp_json_encode( $payload ) ),
			'key_id'  => $key_id,
			'expires' => $expires,
		);
	}

	/**
	 * Decrypted secret for a usable key.
	 *
	 * @param string $key_id Key id.
	 * @return string '' if unknown/unusable.
	 */
	public static function secret( $key_id ) {
		$rec = self::get( $key_id );
		if ( ! $rec ) {
			return '';
		}
		return Crypto::decrypt( $rec['secret'] );
	}

	/**
	 * Record a verified use; activates pending keys.
	 *
	 * @param string $key_id  Key id.
	 * @param array  $hub     Optional hub_url, hub_name (from hello).
	 * @return void
	 */
	public static function touch( $key_id, array $hub = array() ) {
		$keys = self::all();
		if ( ! isset( $keys[ $key_id ] ) ) {
			return;
		}
		$rec = $keys[ $key_id ];
		if ( 'pending' === $rec['status'] ) {
			$rec['status']    = 'active';
			$rec['activated'] = time();
			$rec['expires']   = 0;
		}
		if ( isset( $hub['hub_url'] ) ) {
			$rec['hub_url'] = esc_url_raw( (string) $hub['hub_url'] );
		}
		if ( isset( $hub['hub_name'] ) ) {
			$rec['hub_name'] = sanitize_text_field( (string) $hub['hub_name'] );
		}
		// Write last_used at most once a minute to keep option writes cheap.
		if ( time() - (int) $rec['last_used'] >= 60 || isset( $hub['hub_url'] ) || $rec !== $keys[ $key_id ] ) {
			$rec['last_used'] = time();
			$keys[ $key_id ]  = $rec;
			self::save( $keys );
		}
	}

	/**
	 * Revoke (delete) a key.
	 *
	 * @param string $key_id Key id.
	 * @return bool
	 */
	public static function revoke( $key_id ) {
		$keys = self::all();
		if ( ! isset( $keys[ $key_id ] ) ) {
			return false;
		}
		unset( $keys[ $key_id ] );
		self::save( $keys );
		return true;
	}

	/**
	 * Public view of keys (no secrets).
	 *
	 * @return array
	 */
	public static function public_list() {
		$out = array();
		foreach ( self::all() as $rec ) {
			$out[] = array(
				'id'        => $rec['id'],
				'status'    => $rec['status'],
				'label'     => $rec['label'],
				'created'   => (int) $rec['created'],
				'expires'   => (int) $rec['expires'],
				'activated' => (int) $rec['activated'],
				'last_used' => (int) $rec['last_used'],
				'hub_url'   => $rec['hub_url'],
				'hub_name'  => $rec['hub_name'],
				'readable'  => '' !== Crypto::decrypt( $rec['secret'] ),
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return $b['created'] - $a['created'];
			}
		);
		return $out;
	}

	/**
	 * Decode a pairing code (hub side).
	 *
	 * @param string $code Code.
	 * @return array|\WP_Error { url, rest, key_id, secret, expires }
	 */
	public static function decode( $code ) {
		$code = trim( preg_replace( '/\s+/', '', (string) $code ) );
		if ( 0 !== strpos( $code, 'HLX1.' ) ) {
			return new \WP_Error( 'helix_hub_bad_code', __( 'This is not a Helix pairing code. Codes start with HLX1.', 'helix' ), array( 'status' => 400 ) );
		}
		$json = Crypto::b64url_decode( substr( $code, 5 ) );
		$data = '' === $json ? null : json_decode( $json, true );
		if ( ! is_array( $data ) || empty( $data['u'] ) || empty( $data['r'] ) || empty( $data['k'] ) || empty( $data['s'] ) || empty( $data['e'] ) ) {
			return new \WP_Error( 'helix_hub_bad_code', __( 'The pairing code is incomplete. Copy it again from the child site.', 'helix' ), array( 'status' => 400 ) );
		}
		$secret = Crypto::b64url_decode( (string) $data['s'] );
		if ( 32 !== strlen( $secret ) || ! preg_match( '/^hk_[a-z0-9_]{6,40}$/', (string) $data['k'] ) ) {
			return new \WP_Error( 'helix_hub_bad_code', __( 'The pairing code is damaged. Copy it again from the child site.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( (int) $data['e'] < time() ) {
			return new \WP_Error( 'helix_hub_code_expired', __( 'This pairing code has expired (codes last 30 minutes). Generate a new one on the child site.', 'helix' ), array( 'status' => 400 ) );
		}
		return array(
			'url'     => esc_url_raw( (string) $data['u'] ),
			'rest'    => esc_url_raw( (string) $data['r'] ),
			'key_id'  => (string) $data['k'],
			'secret'  => $secret,
			'expires' => (int) $data['e'],
		);
	}
}
