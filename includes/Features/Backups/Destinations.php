<?php
/**
 * Off-site destinations: S3-compatible storage and FTP/FTPS.
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Stored in the non-autoloaded option helix_backups_destinations. Secrets (secret key, FTP
 * password) are encrypted with Crypto and never returned by the API, logged or exported.
 */
final class Destinations {

	const OPTION = 'helix_backups_destinations';

	/**
	 * S3 provider presets (endpoint template, path style, region hint).
	 */
	const PRESETS = array(
		'aws'          => array(
			'label' => 'Amazon S3',
			'endpoint' => 's3.{region}.amazonaws.com',
			'path_style' => false,
			'region' => 'us-east-1',
		),
		'b2'           => array(
			'label' => 'Backblaze B2',
			'endpoint' => 's3.{region}.backblazeb2.com',
			'path_style' => false,
			'region' => 'us-west-004',
		),
		'wasabi'       => array(
			'label' => 'Wasabi',
			'endpoint' => 's3.{region}.wasabisys.com',
			'path_style' => false,
			'region' => 'us-east-1',
		),
		'r2'           => array(
			'label' => 'Cloudflare R2',
			'endpoint' => '{account}.r2.cloudflarestorage.com',
			'path_style' => true,
			'region' => 'auto',
		),
		'digitalocean' => array(
			'label' => 'DigitalOcean Spaces',
			'endpoint' => '{region}.digitaloceanspaces.com',
			'path_style' => false,
			'region' => 'nyc3',
		),
		'minio'        => array(
			'label' => 'MinIO',
			'endpoint' => '',
			'path_style' => true,
			'region' => 'us-east-1',
		),
		'other'        => array(
			'label' => 'Other S3-compatible',
			'endpoint' => '',
			'path_style' => true,
			'region' => 'us-east-1',
		),
	);

	/**
	 * All destinations (raw, secrets encrypted).
	 *
	 * @return array id => record
	 */
	public static function all() {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) ? $all : array();
	}

	/**
	 * One destination (raw).
	 *
	 * @param string $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		$all = self::all();
		$id  = sanitize_key( (string) $id );
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Label for a destination id.
	 *
	 * @param string $id Id.
	 * @return string
	 */
	public static function label( $id ) {
		$d = self::get( $id );
		return $d ? (string) $d['label'] : __( 'Removed destination', 'helix' );
	}

	/**
	 * Save all.
	 *
	 * @param array $all All.
	 * @return void
	 */
	private static function save_all( array $all ) {
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Sanitize and save a destination from API input. Empty secret keeps the stored one.
	 *
	 * @param array       $in Input.
	 * @param string|null $id Existing id.
	 * @return array|\WP_Error Public shape.
	 */
	public static function save( array $in, $id = null ) {
		$all      = self::all();
		$existing = null !== $id && isset( $all[ $id ] ) ? $all[ $id ] : null;
		if ( null !== $id && ! $existing ) {
			return new \WP_Error( 'helix_backups_dest_missing', __( 'That destination no longer exists.', 'helix' ), array( 'status' => 404 ) );
		}
		$type = $existing ? $existing['type'] : ( isset( $in['type'] ) ? sanitize_key( $in['type'] ) : '' );
		if ( ! in_array( $type, array( 's3', 'ftp' ), true ) ) {
			return new \WP_Error( 'helix_backups_dest_type', __( 'Choose S3-compatible storage or FTP.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( ! Crypto::available() ) {
			return new \WP_Error( 'helix_backups_no_crypto', __( 'This server has neither libsodium nor OpenSSL, so Helix cannot store credentials safely. Ask your host to enable one of them.', 'helix' ), array( 'status' => 500 ) );
		}
		$config = $existing ? $existing['config'] : array();
		$secret = $existing ? (string) $existing['secret'] : '';
		$c      = isset( $in['config'] ) && is_array( $in['config'] ) ? $in['config'] : array();
		if ( 's3' === $type ) {
			$provider = isset( $c['provider'] ) && isset( self::PRESETS[ $c['provider'] ] ) ? $c['provider'] : ( isset( $config['provider'] ) ? $config['provider'] : 'aws' );
			$config   = array(
				'provider'   => $provider,
				'endpoint'   => self::clean_host( isset( $c['endpoint'] ) ? $c['endpoint'] : ( isset( $config['endpoint'] ) ? $config['endpoint'] : '' ) ),
				'region'     => substr( preg_replace( '/[^a-z0-9\-]/', '', strtolower( (string) ( isset( $c['region'] ) ? $c['region'] : ( isset( $config['region'] ) ? $config['region'] : '' ) ) ) ), 0, 40 ),
				'bucket'     => substr( preg_replace( '/[^a-z0-9.\-_]/', '', strtolower( (string) ( isset( $c['bucket'] ) ? $c['bucket'] : ( isset( $config['bucket'] ) ? $config['bucket'] : '' ) ) ) ), 0, 63 ),
				'access_key' => self::clean_key( isset( $c['access_key'] ) ? $c['access_key'] : '', isset( $config['access_key'] ) ? $config['access_key'] : '' ),
				'path_style' => isset( $c['path_style'] ) ? (bool) $c['path_style'] : ! empty( $config['path_style'] ),
				'prefix'     => self::clean_prefix( isset( $c['prefix'] ) ? $c['prefix'] : ( isset( $config['prefix'] ) ? $config['prefix'] : 'helix-backups' ) ),
			);
			if ( '' === $config['endpoint'] || '' === $config['bucket'] || '' === $config['access_key'] ) {
				return new \WP_Error( 'helix_backups_dest_fields', __( 'Endpoint, bucket and access key are required.', 'helix' ), array( 'status' => 400 ) );
			}
			if ( '' !== (string) ( isset( $c['secret_key'] ) ? $c['secret_key'] : '' ) ) {
				$secret = Crypto::encrypt( trim( (string) $c['secret_key'] ) );
			}
		} else {
			$config = array(
				'host'    => self::clean_host( isset( $c['host'] ) ? $c['host'] : ( isset( $config['host'] ) ? $config['host'] : '' ) ),
				'port'    => max( 1, min( 65535, (int) ( isset( $c['port'] ) ? $c['port'] : ( isset( $config['port'] ) ? $config['port'] : 21 ) ) ) ),
				'user'    => substr( sanitize_text_field( (string) ( isset( $c['user'] ) ? $c['user'] : ( isset( $config['user'] ) ? $config['user'] : '' ) ) ), 0, 120 ),
				'ssl'     => isset( $c['ssl'] ) ? (bool) $c['ssl'] : ( isset( $config['ssl'] ) ? (bool) $config['ssl'] : true ),
				'passive' => isset( $c['passive'] ) ? (bool) $c['passive'] : ( isset( $config['passive'] ) ? (bool) $config['passive'] : true ),
				'path'    => '/' . self::clean_prefix( isset( $c['path'] ) ? $c['path'] : ( isset( $config['path'] ) ? $config['path'] : 'helix-backups' ) ),
			);
			if ( '' === $config['host'] || '' === $config['user'] ) {
				return new \WP_Error( 'helix_backups_dest_fields', __( 'Host and user name are required.', 'helix' ), array( 'status' => 400 ) );
			}
			if ( '' !== (string) ( isset( $c['password'] ) ? $c['password'] : '' ) ) {
				$secret = Crypto::encrypt( (string) $c['password'] );
			}
		}
		// A saved secret is never sent to a different server: changing the endpoint or host needs the key again.
		$new_secret = 's3' === $type ? ( isset( $c['secret_key'] ) ? (string) $c['secret_key'] : '' ) : ( isset( $c['password'] ) ? (string) $c['password'] : '' );
		if ( $existing && '' === $new_secret ) {
			$host_key = 's3' === $type ? 'endpoint' : 'host';
			$old_host = isset( $existing['config'][ $host_key ] ) ? (string) $existing['config'][ $host_key ] : '';
			if ( $old_host !== (string) $config[ $host_key ] ) {
				return new \WP_Error( 'helix_backups_dest_secret_again', 's3' === $type ? __( 'You changed the endpoint, so enter the secret key again. Helix never sends a saved key to a different server.', 'helix' ) : __( 'You changed the host, so enter the password again. Helix never sends a saved password to a different server.', 'helix' ), array( 'status' => 400 ) );
			}
		}
		if ( '' === $secret ) {
			return new \WP_Error( 'helix_backups_dest_secret', 's3' === $type ? __( 'The secret key is required.', 'helix' ) : __( 'The password is required.', 'helix' ), array( 'status' => 400 ) );
		}
		$label = isset( $in['label'] ) ? substr( sanitize_text_field( (string) $in['label'] ), 0, 80 ) : ( $existing ? $existing['label'] : '' );
		if ( '' === $label ) {
			$label = 's3' === $type ? self::PRESETS[ $config['provider'] ]['label'] . ' · ' . $config['bucket'] : 'FTP · ' . $config['host'];
		}
		$id         = $existing ? $id : 'd' . strtolower( wp_generate_password( 8, false, false ) );
		$all[ $id ] = array(
			'id'        => $id,
			'type'      => $type,
			'label'     => $label,
			'config'    => $config,
			'secret'    => $secret,
			'last_test' => $existing && isset( $existing['last_test'] ) && $existing['config'] === $config ? $existing['last_test'] : array(),
			'created'   => $existing ? (int) $existing['created'] : time(),
		);
		self::save_all( $all );
		return self::to_api( $all[ $id ] );
	}

	/**
	 * Remove a destination (backups already uploaded stay where they are).
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public static function remove( $id ) {
		$all = self::all();
		if ( ! isset( $all[ $id ] ) ) {
			return false;
		}
		unset( $all[ $id ] );
		self::save_all( $all );
		return true;
	}

	/**
	 * Record a connection result.
	 *
	 * @param string $id      Id.
	 * @param bool   $ok      Ok.
	 * @param string $message Message.
	 * @return void
	 */
	public static function record( $id, $ok, $message = '' ) {
		$all = self::all();
		if ( ! isset( $all[ $id ] ) ) {
			return;
		}
		$all[ $id ]['last_test'] = array(
			'ok'      => (bool) $ok,
			'at'      => time(),
			'message' => substr( wp_strip_all_tags( (string) $message ), 0, 250 ),
		);
		self::save_all( $all );
	}

	/**
	 * Public shape (no secrets).
	 *
	 * @param array $d Record.
	 * @return array
	 */
	public static function to_api( array $d ) {
		$config = $d['config'];
		if ( isset( $config['access_key'] ) ) {
			$config['access_key'] = self::mask( $config['access_key'] );
		}
		$t = isset( $d['last_test'] ) && is_array( $d['last_test'] ) ? $d['last_test'] : array();
		return array(
			'id'         => (string) $d['id'],
			'type'       => (string) $d['type'],
			'label'      => (string) $d['label'],
			'config'     => $config,
			'has_secret' => '' !== (string) $d['secret'],
			'readable'   => '' !== Crypto::decrypt( (string) $d['secret'] ),
			'last_test'  => empty( $t ) ? null : array(
				'ok'      => ! empty( $t['ok'] ),
				'at'      => gmdate( 'c', (int) $t['at'] ),
				'message' => (string) $t['message'],
			),
		);
	}

	/**
	 * Public list.
	 *
	 * @return array
	 */
	public static function public_list() {
		return array_values( array_map( array( __CLASS__, 'to_api' ), self::all() ) );
	}

	/**
	 * Mask a key: first 4 + last 4.
	 *
	 * @param string $s String.
	 * @return string
	 */
	public static function mask( $s ) {
		$s = (string) $s;
		return strlen( $s ) <= 8 ? str_repeat( '•', strlen( $s ) ) : substr( $s, 0, 4 ) . '…' . substr( $s, -4 );
	}

	/**
	 * Access key: a masked value sent back by the form keeps the stored key.
	 *
	 * @param string $in      Input.
	 * @param string $current Stored.
	 * @return string
	 */
	private static function clean_key( $in, $current ) {
		$in = trim( (string) $in );
		if ( '' === $in || false !== strpos( $in, '…' ) || false !== strpos( $in, '•' ) ) {
			return (string) $current;
		}
		return substr( preg_replace( '/[^A-Za-z0-9\/+=_\-]/', '', $in ), 0, 128 );
	}

	/**
	 * Host / endpoint cleanup (keeps scheme and port).
	 *
	 * @param string $h Host.
	 * @return string
	 */
	private static function clean_host( $h ) {
		$h = trim( (string) $h );
		$h = preg_replace( '#[^A-Za-z0-9.:/\-_\[\]]#', '', $h );
		return substr( rtrim( (string) $h, '/' ), 0, 200 );
	}

	/**
	 * Folder prefix cleanup: a/b/c, no dots-only segments.
	 *
	 * @param string $p Prefix.
	 * @return string
	 */
	public static function clean_prefix( $p ) {
		$segments = array();
		foreach ( explode( '/', str_replace( '\\', '/', (string) $p ) ) as $seg ) {
			$seg = preg_replace( '/[^A-Za-z0-9._\-]/', '', $seg );
			if ( '' !== $seg && '.' !== $seg && '..' !== $seg ) {
				$segments[] = $seg;
			}
		}
		return substr( implode( '/', $segments ), 0, 200 );
	}

	/**
	 * Driver for a destination.
	 *
	 * @param string $id Id.
	 * @return Driver|\WP_Error
	 */
	public static function driver( $id ) {
		$d = self::get( $id );
		if ( ! $d ) {
			return new \WP_Error( 'helix_backups_dest_missing', __( 'That destination no longer exists.', 'helix' ), array( 'status' => 404 ) );
		}
		$secret = Crypto::decrypt( (string) $d['secret'] );
		if ( '' === $secret ) {
			return new \WP_Error( 'helix_backups_dest_secret', __( 'The stored credentials can no longer be read (the site keys may have changed). Edit the destination and enter them again.', 'helix' ), array( 'status' => 400 ) );
		}
		return new Driver( $d, $secret );
	}

	/**
	 * Expand an S3 endpoint template.
	 *
	 * @param string $provider Provider.
	 * @param string $region   Region.
	 * @return string
	 */
	public static function preset_endpoint( $provider, $region ) {
		if ( ! isset( self::PRESETS[ $provider ] ) ) {
			return '';
		}
		return str_replace( '{region}', $region, self::PRESETS[ $provider ]['endpoint'] );
	}
}
