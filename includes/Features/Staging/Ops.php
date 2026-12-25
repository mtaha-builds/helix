<?php
/**
 * Shared helpers for the staging jobs: settings, the one-operation-at-a-time lock, addresses
 * and the URL replacers in both directions.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

use Helix\Core\Jobs;
use Helix\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Helpers.
 */
final class Ops {

	/**
	 * Option with the running operation { job, kind, site, push }.
	 */
	const ACTIVE = 'helix_staging_active';

	/**
	 * Job types.
	 */
	const JOB_BUILD  = 'staging_build';
	const JOB_PLAN   = 'staging_plan';
	const JOB_PUSH   = 'staging_push';
	const JOB_UNDO   = 'staging_undo';
	const JOB_REMOVE = 'staging_remove';

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'opt_in'          => false,
			'include_uploads' => true,
			'keep_backups'    => 2,
			'max_file_mb'     => 256,
			'stale_days'      => 30,
		);
	}

	/**
	 * Settings.
	 *
	 * @return array
	 */
	public static function settings() {
		return Settings::feature( 'staging', array_merge( array( 'enabled' => true ), self::defaults() ) );
	}

	/**
	 * The running operation (cleared when its job has ended).
	 *
	 * @return array|null { job, kind, site, push, status }
	 */
	public static function active() {
		$a = get_option( self::ACTIVE, null );
		if ( ! is_array( $a ) || empty( $a['job'] ) ) {
			return null;
		}
		$status = Jobs::status( $a['job'] );
		if ( ! $status || ! in_array( $status['status'], array( 'queued', 'running' ), true ) ) {
			self::finish_failed( $a, $status );
			delete_option( self::ACTIVE );
			return null;
		}
		$a['status'] = $status;
		return $a;
	}

	/**
	 * When a job ended without its handler finishing (cancelled, failed), mark the record.
	 *
	 * @param array      $a      Active record.
	 * @param array|null $status Job status.
	 * @return void
	 */
	private static function finish_failed( array $a, $status ) {
		$state = $status ? $status['status'] : 'failed';
		if ( 'done' === $state ) {
			return;
		}
		$msg = $status && $status['message'] ? $status['message'] : __( 'The background job stopped.', 'helix' );
		if ( self::JOB_BUILD === $a['kind'] && ! empty( $a['site'] ) && Registry::site( $a['site'] ) ) {
			Registry::put_site(
				$a['site'],
				array(
					'status' => 'failed',
					'error'  => 'cancelled' === $state ? __( 'The build was stopped before it finished.', 'helix' ) : $msg,
				)
			);
		}
		if ( self::JOB_REMOVE === $a['kind'] && ! empty( $a['site'] ) ) {
			$site = Registry::site( $a['site'] );
			if ( $site && 'deleting' === $site['status'] ) {
				Registry::put_site(
					$a['site'],
					array(
						'status' => 'failed',
						'error'  => __( 'Deleting stopped before it finished. Choose Delete again to continue.', 'helix' ),
					)
				);
			}
		}
		if ( self::JOB_PUSH === $a['kind'] && ! empty( $a['push'] ) ) {
			// Nothing was swapped yet if the job died before the end: drop the half-built temp tables.
			$p = Registry::push( $a['push'] );
			if ( $p && 'running' === $p['status'] ) {
				Database::drop_prefix( 'hlxtmp' . (int) $a['push'] . '_' );
				Registry::put_push(
					$a['push'],
					array(
						'status' => 'failed',
						'error'  => 'cancelled' === $state ? __( 'The push was stopped. Tables were not swapped; any files already copied are listed in the backup.', 'helix' ) : $msg,
					)
				);
			}
		}
	}

	/**
	 * Start a job as the single running operation.
	 *
	 * @param string $type Job type.
	 * @param array  $args Args.
	 * @param array  $meta { kind, site, push }.
	 * @return string|\WP_Error Job id.
	 */
	public static function start( $type, array $args, array $meta ) {
		$active = self::active();
		if ( $active ) {
			return new \WP_Error( 'helix_staging_busy', __( 'Another staging task is still running. Wait for it to finish or stop it first.', 'helix' ), array( 'status' => 409 ) );
		}
		$id = Jobs::start( $type, $args, true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_option(
			self::ACTIVE,
			array(
				'job'  => $id,
				'kind' => $type,
				'site' => isset( $meta['site'] ) ? (string) $meta['site'] : '',
				'push' => isset( $meta['push'] ) ? (int) $meta['push'] : 0,
			),
			false
		);
		return $id;
	}

	/**
	 * Live address without a trailing slash.
	 *
	 * @return string
	 */
	public static function live_url() {
		return untrailingslashit( (string) get_option( 'home' ) );
	}

	/**
	 * Staging address for a name.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function staging_url( $name ) {
		return self::live_url() . '/' . Preflight::ROOT_DIR . '/' . $name;
	}

	/**
	 * Staging folder for a name.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function site_dir( $name ) {
		return Preflight::root() . '/' . Registry::clean_name( $name );
	}

	/**
	 * Live root without a trailing slash.
	 *
	 * @return string
	 */
	public static function live_root() {
		return wp_normalize_path( untrailingslashit( ABSPATH ) );
	}

	/**
	 * Path pairs from => to (normalised and raw forms, trailing slash kept).
	 *
	 * @param string $from From root (no trailing slash).
	 * @param string $to   To root.
	 * @return array
	 */
	private static function path_pairs( $from, $to ) {
		$pairs = array( trailingslashit( $from ) => trailingslashit( $to ) );
		$raw   = trailingslashit( str_replace( '/', DIRECTORY_SEPARATOR, $from ) );
		if ( ! isset( $pairs[ $raw ] ) ) {
			$pairs[ $raw ] = trailingslashit( str_replace( '/', DIRECTORY_SEPARATOR, $to ) );
		}
		return $pairs;
	}

	/**
	 * Live → staging replacer.
	 *
	 * @param array $site Site record.
	 * @return Replacer
	 */
	public static function forward( array $site ) {
		$protect = array();
		if ( empty( $site['include_uploads'] ) ) {
			$up = wp_upload_dir( null, false );
			if ( ! empty( $up['baseurl'] ) ) {
				// Media stays on the live site: staging pages load images from the live uploads.
				$protect[] = $up['baseurl'];
				$protect[] = set_url_scheme( $up['baseurl'], 'http' );
				$protect[] = set_url_scheme( $up['baseurl'], 'https' );
			}
		}
		return new Replacer( self::live_url(), $site['url'], self::path_pairs( self::live_root(), $site['dir'] ), $protect );
	}

	/**
	 * Staging → live replacer (used when pushing).
	 *
	 * @param array $site Site record.
	 * @return Replacer
	 */
	public static function reverse( array $site ) {
		return new Replacer( $site['url'], self::live_url(), self::path_pairs( $site['dir'], self::live_root() ) );
	}

	/**
	 * Remove a stored record of options that only make sense on the live site.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	public static function live_only_option( $name ) {
		$name = (string) $name;
		return 0 === strpos( $name, 'helix_' ) || in_array( $name, array( 'blog_public', 'cron' ), true )
			|| 0 === strpos( $name, '_transient_' ) || 0 === strpos( $name, '_site_transient_' );
	}

	/**
	 * Human size.
	 *
	 * @param int $bytes Bytes.
	 * @return string
	 */
	public static function size( $bytes ) {
		$s = size_format( (int) $bytes, 1 );
		return $s ? $s : '0 B';
	}
}
