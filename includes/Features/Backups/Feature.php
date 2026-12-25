<?php
/**
 * Backups and restore feature.
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

use Helix\Core\Jobs;
use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Database + file backups to a protected uploads folder, optional off-site copies (S3-compatible
 * or FTP/FTPS with the owner's own credentials), schedules, retention and a one-click restore.
 * Nothing runs on public pages. Nothing is scheduled or sent off-site until the owner opts in.
 */
class Feature extends BaseFeature {

	const SCHEDULE_HOOK = 'helix_backups_scheduled';

	/**
	 * Instance (for static helpers).
	 *
	 * @var Feature|null
	 */
	private static $instance = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		self::$instance = $this;
	}

	/**
	 * Instance.
	 *
	 * @return Feature
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'backups';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Backups and restore', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Database and file backups with off-site copies, schedules and one-click restore.', 'helix' );
	}

	/**
	 * Settings defaults. Schedule and failure emails are off until the owner turns them on.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array(
			'schedule'           => 'off',
			'schedule_time'      => '03:00',
			'schedule_weekday'   => 1,
			'schedule_monthday'  => 1,
			'schedule_kind'      => 'full',
			'schedule_dest'      => '',
			'keep_local'         => 3,
			'keep_remote'        => 10,
			'keep_local_copy'    => true,
			'include_uploads'    => true,
			'include_themes'     => true,
			'include_plugins'    => true,
			'include_mu_plugins' => true,
			'exclude'            => FileZip::default_excludes(),
			'part_size_mb'       => 50,
			'email_on_failure'   => false,
			'stale_days'         => 7,
		);
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			'CREATE TABLE {prefix}backups_archives (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  uid char(16) NOT NULL DEFAULT \'\',
  kind varchar(12) NOT NULL DEFAULT \'full\',
  trigger_type varchar(12) NOT NULL DEFAULT \'manual\',
  status varchar(12) NOT NULL DEFAULT \'running\',
  destination varchar(40) NOT NULL DEFAULT \'\',
  site_url varchar(255) NOT NULL DEFAULT \'\',
  note varchar(190) NOT NULL DEFAULT \'\',
  size bigint(20) unsigned NOT NULL DEFAULT 0,
  error text NULL,
  job_id varchar(64) NOT NULL DEFAULT \'\',
  remote longtext NULL,
  manifest longtext NULL,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  finished_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uid (uid),
  KEY status_created (status,created_at),
  KEY kind (kind)
) {charset};',
		);
	}

	/**
	 * Hooks: jobs, REST, download handler, opt-in schedule. Nothing on public pages.
	 *
	 * @return void
	 */
	public function register(): void {
		Jobs::register( Runner::JOB, array( Runner::class, 'handle' ) );
		Jobs::register( Restorer::JOB, array( Restorer::class, 'handle' ) );
		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );
		Download::boot();
		add_action( self::SCHEDULE_HOOK, array( $this, 'scheduled' ) );
		add_action( 'admin_init', array( $this, 'sync_schedule' ) );
		add_action(
			'helix_feature_settings_updated',
			function ( $id ) {
				if ( 'backups' === $id ) {
					$this->sync_schedule( true );
				}
			}
		);
		add_filter( 'helix_pillar_metrics', array( $this, 'pillar_metrics' ) );
	}

	/**
	 * Next run (unix time) for the current schedule, in the site's time zone; 0 when off.
	 *
	 * @param int|null $from Reference time.
	 * @return int
	 */
	public function next_run( $from = null ) {
		$s    = $this->settings();
		$mode = (string) $s['schedule'];
		if ( ! in_array( $mode, array( 'daily', 'weekly', 'monthly' ), true ) ) {
			return 0;
		}
		$from = null === $from ? time() : (int) $from;
		$tz   = wp_timezone();
		list( $h, $m ) = array_map( 'intval', array_pad( explode( ':', (string) $s['schedule_time'] ), 2, 0 ) );
		$h    = max( 0, min( 23, $h ) );
		$m    = max( 0, min( 59, $m ) );
		$now  = ( new \DateTimeImmutable( '@' . $from ) )->setTimezone( $tz );
		$cand = $now->setTime( $h, $m, 0 );
		for ( $i = 0; $i < 40; $i++ ) {
			$ok = $cand->getTimestamp() > $from;
			if ( $ok && 'weekly' === $mode ) {
				$ok = (int) $cand->format( 'w' ) === (int) $s['schedule_weekday'];
			}
			if ( $ok && 'monthly' === $mode ) {
				$day = min( (int) $s['schedule_monthday'], (int) $cand->format( 't' ) );
				$ok  = (int) $cand->format( 'j' ) === max( 1, $day );
			}
			if ( $ok ) {
				return $cand->getTimestamp();
			}
			$cand = $cand->modify( '+1 day' )->setTime( $h, $m, 0 );
		}
		return 0;
	}

	/**
	 * Keep the single cron event in line with the settings.
	 *
	 * @param bool $force Reschedule even when an event exists.
	 * @return void
	 */
	public function sync_schedule( $force = false ) {
		$next    = wp_next_scheduled( self::SCHEDULE_HOOK );
		$want_at = $this->next_run();
		if ( ! $want_at ) {
			if ( $next ) {
				wp_clear_scheduled_hook( self::SCHEDULE_HOOK );
			}
			return;
		}
		if ( $next && ! $force ) {
			return;
		}
		wp_clear_scheduled_hook( self::SCHEDULE_HOOK );
		wp_schedule_single_event( $want_at, self::SCHEDULE_HOOK );
	}

	/**
	 * Cron: run the scheduled backup, then schedule the next one.
	 *
	 * @return void
	 */
	public function scheduled() {
		$s = $this->settings();
		if ( 'off' === $s['schedule'] ) {
			return;
		}
		$kind = in_array( $s['schedule_kind'], Runner::allowed_kinds(), true ) ? $s['schedule_kind'] : 'db';
		$dest = '' !== $s['schedule_dest'] && Destinations::get( $s['schedule_dest'] ) ? $s['schedule_dest'] : '';
		$r    = Runner::start( $kind, $dest, 'schedule' );
		if ( is_wp_error( $r ) && 'helix_backups_busy' !== $r->get_error_code() ) {
			\Helix\Core\Notifications::add(
				array(
					'type'     => 'backups.failed',
					'severity' => 'high',
					'title'    => __( 'The scheduled backup could not start', 'helix' ),
					'body'     => esc_html( $r->get_error_message() ),
					'link'     => 'admin.php?page=helix&p=/backups',
				)
			);
			Runner::maybe_email( __( 'The scheduled backup could not start', 'helix' ), $r->get_error_message() );
		}
		wp_clear_scheduled_hook( self::SCHEDULE_HOOK );
		$next = $this->next_run( time() + 60 );
		if ( $next ) {
			wp_schedule_single_event( $next, self::SCHEDULE_HOOK );
		}
	}

	/**
	 * Reliability metric for the rating.
	 *
	 * @param array $metrics Metrics.
	 * @return array
	 */
	public function pillar_metrics( $metrics ) {
		if ( ! is_array( $metrics ) || ! Archives::ready() ) {
			return $metrics;
		}
		$last = Archives::latest( array( 'complete', 'remote' ) );
		if ( ! $last ) {
			return $metrics;
		}
		$at                       = strtotime( $last['created_at'] . ' UTC' );
		$metrics['reliability'][] = array(
			'id'      => 'backups.age_days',
			'label'   => __( 'Days since the last backup', 'helix' ),
			'value'   => (int) floor( ( time() - $at ) / DAY_IN_SECONDS ),
			'detail'  => sprintf( /* translators: %s: backup number */ __( 'Last complete backup: %s', 'helix' ), Archives::number( $last['id'] ) ),
			'checked' => gmdate( 'c', $at ),
			'route'   => '/backups',
		);
		return $metrics;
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
