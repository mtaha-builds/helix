<?php
/**
 * Scan module: backup freshness, failures and destination health (stored state only).
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * "backups" category, reliability pillar. No network calls during the main scan.
 */
class Module extends BaseModule {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'backups';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Backups', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Whether a recent backup exists, whether the last one worked and whether off-site destinations answer.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'no_recent'   => __( 'Recent backup', 'helix' ),
			'last_failed' => __( 'Last backup result', 'helix' ),
			'destination' => __( 'Backup destinations', 'helix' ),
		);
	}

	/**
	 * Run.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		if ( ! array_key_exists( $check, $this->checks() ) ) {
			return $this->unknown_check( $check );
		}
		$result = $this->result( $check );
		if ( ! Archives::ready() ) {
			return $result->status( 'skip' )->message( __( 'Backups are not set up yet.', 'helix' ) );
		}
		$wpcom = Http::is_wpcom();
		$days  = max( 1, (int) Feature::instance()->setting( 'stale_days', 7 ) );

		if ( 'no_recent' === $check ) {
			$last = Archives::latest( array( 'complete', 'remote' ) );
			$age  = $last ? ( time() - strtotime( $last['created_at'] . ' UTC' ) ) : null;
			if ( $last && $age <= $days * DAY_IN_SECONDS ) {
				return $result->status( 'pass' )->message( sprintf( /* translators: %s: time ago */ __( 'Last backup %s ago.', 'helix' ), human_time_diff( time() - $age ) ) );
			}
			if ( $wpcom ) {
				return $result->status( 'info' )->message( __( 'WordPress.com backs up this site every day (Jetpack VaultPress Backup). Helix backups are optional extra copies.', 'helix' ) );
			}
			$title = $last
				? sprintf( /* translators: %d: days */ __( 'No backup in the last %d days', 'helix' ), $days )
				: __( 'This site has no backup made by Helix', 'helix' );
			$result->status( 'warn' )->message( $title );
			$result->finding(
				$this->finding( 'no_recent', $last ? 'medium' : 'high', $title )
					->type( 'REC' )
					->pillar( 'reliability' )
					->confidence( 'likely' )
					->description( __( 'Helix found no recent backup that it made. Your host or another plugin may still back up the site; check that before relying on it.', 'helix' ) )
					->evidence(
						array(
							'last_backup' => $last ? $last['created_at'] . ' UTC' : null,
							'threshold'   => $days . ' days',
						)
					)
					->recommendation(
						array(
							'what' => __( 'Make a backup and turn on a schedule', 'helix' ),
							'how'  => __( 'Open Backups, choose "Back up now", then set a daily or weekly schedule with an off-site destination.', 'helix' ),
						)
					)
					->fingerprint_parts( array( 'backups', 'no_recent' ) )
			);
			return $result;
		}

		if ( 'last_failed' === $check ) {
			$last = Archives::latest( array( 'complete', 'failed', 'remote' ) );
			if ( ! $last || 'failed' !== $last['status'] ) {
				return $result->status( 'pass' )->message( $last ? __( 'The last backup finished.', 'helix' ) : __( 'No backup has run yet.', 'helix' ) );
			}
			$title = __( 'The last backup failed', 'helix' );
			$result->status( 'fail' )->message( $title );
			$result->finding(
				$this->finding( 'last_failed', 'high', $title )
					->type( 'BUG' )
					->pillar( 'reliability' )
					->confidence( 'confirmed' )
					->description( '' !== (string) $last['error'] ? (string) $last['error'] : __( 'The backup stopped before it was complete.', 'helix' ) )
					->evidence(
						array(
							'backup'  => Archives::number( $last['id'] ),
							'kind'    => $last['kind'],
							'trigger' => $last['trigger_type'],
							'when'    => $last['created_at'] . ' UTC',
						)
					)
					->recommendation(
						array(
							'what' => __( 'Fix the cause and run the backup again', 'helix' ),
							'how'  => __( 'Open Backups, read the error on the failed backup, fix it (disk space, destination keys, permissions) and choose "Back up now".', 'helix' ),
						)
					)
					->fingerprint_parts( array( 'backups', 'last_failed' ) )
			);
			return $result;
		}

		// Destinations.
		$bad = array();
		foreach ( Destinations::all() as $d ) {
			if ( ! empty( $d['last_test'] ) && empty( $d['last_test']['ok'] ) ) {
				$bad[] = $d['label'] . ': ' . $d['last_test']['message'];
			} elseif ( '' === Crypto::decrypt( (string) $d['secret'] ) ) {
				$bad[] = $d['label'] . ': ' . __( 'stored credentials can no longer be read', 'helix' );
			}
		}
		if ( empty( Destinations::all() ) ) {
			return $result->status( 'info' )->message( __( 'No off-site destination is set up. Backups stay on this server only.', 'helix' ) );
		}
		if ( empty( $bad ) ) {
			return $result->status( 'pass' )->message( __( 'Every destination answered the last time it was used.', 'helix' ) );
		}
		$title = _n( 'A backup destination is unreachable', 'Backup destinations are unreachable', count( $bad ), 'helix' );
		$result->status( 'fail' )->message( $title );
		$result->finding(
			$this->finding( 'destination', 'medium', $title )
				->type( 'BUG' )
				->pillar( 'reliability' )
				->confidence( 'likely' )
				->description( __( 'Helix could not write to an off-site destination the last time it tried, so new backups may only exist on this server.', 'helix' ) )
				->evidence( array( 'destinations' => $bad ) )
				->recommendation(
					array(
						'what' => __( 'Check the destination settings and test the connection', 'helix' ),
						'how'  => __( 'Open Backups › Destinations, edit the destination, check the keys, bucket and endpoint, and choose "Test connection".', 'helix' ),
					)
				)
				->fingerprint_parts( array( 'backups', 'destination' ) )
		);
		return $result;
	}
}
