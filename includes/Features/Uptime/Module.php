<?php
/**
 * Scan module: uptime findings from stored monitoring data (no network calls in the scan).
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * "uptime" category, pillar reliability.
 */
class Module extends BaseModule {

	/**
	 * Feature.
	 *
	 * @var Feature
	 */
	private $feature;

	/**
	 * Constructor.
	 *
	 * @param Feature $feature Feature.
	 */
	public function __construct( $feature ) {
		$this->feature = $feature;
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'uptime';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Uptime', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Sites that are down now, SSL certificates about to expire, slow responses and whether scheduled tasks still run.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'down'      => __( 'Sites down now', 'helix' ),
			'ssl'       => __( 'SSL certificates expiring soon', 'helix' ),
			'slow'      => __( 'Slow responses', 'helix' ),
			'heartbeat' => __( 'Scheduled tasks heartbeat', 'helix' ),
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
		$s      = $this->feature->settings();
		if ( 'heartbeat' === $check ) {
			return $this->heartbeat( $result, $s );
		}
		if ( ! Repo::ready() ) {
			return $result->status( 'skip' )->message( __( 'Uptime tables are not installed yet.', 'helix' ) );
		}
		$monitors = Repo::monitors( array( 'enabled' => true ) );
		if ( 'ssl' === $check ) {
			return $this->ssl( $result, $monitors, $s );
		}
		if ( ! $monitors ) {
			return $result->status( 'skip' )
				->message( __( 'No sites are monitored yet. Turn on Hub monitoring, add an address, or connect UptimeRobot in Uptime.', 'helix' ) )
				->limitation( __( 'A site cannot report its own outage; monitoring runs from a hub or an outside service.', 'helix' ) );
		}
		if ( 'down' === $check ) {
			return $this->down( $result, $monitors );
		}
		return $this->slow( $result, $monitors, $s );
	}

	/**
	 * Name for a monitor.
	 *
	 * @param array $m Monitor.
	 * @return string
	 */
	private function name( array $m ) {
		return '' !== (string) $m['name'] ? (string) $m['name'] : (string) wp_parse_url( (string) $m['url'], PHP_URL_HOST );
	}

	/**
	 * Down now.
	 *
	 * @param CheckResult $result   Result.
	 * @param array       $monitors Monitors.
	 * @return CheckResult
	 */
	private function down( CheckResult $result, array $monitors ) {
		$down = array_filter(
			$monitors,
			function ( $m ) {
				return 'down' === $m['status'];
			}
		);
		if ( ! $down ) {
			/* translators: %d: count */
			return $result->status( 'pass' )->message( sprintf( _n( 'The %d monitored site is up.', 'All %d monitored sites are up.', count( $monitors ), 'helix' ), count( $monitors ) ) );
		}
		$result->status( 'fail' )->message( sprintf( /* translators: %d: count */ _n( '%d site is down.', '%d sites are down.', count( $down ), 'helix' ), count( $down ) ) );
		foreach ( $down as $m ) {
			$inc   = Repo::open_for( (int) $m['id'] );
			$since = $inc ? Repo::ts( $inc['started_at'] ) : Repo::ts( $m['fail_started_at'] );
			$result->finding(
				/* translators: %s: site */
				$this->finding( 'down', 'critical', sprintf( __( '%s is down', 'helix' ), $this->name( $m ) ) )
					->type( 'BUG' )
					->pillar( 'reliability' )
					->confidence( 'confirmed' )
					->description( Alerts::cause_label( (string) $m['last_cause'] ) . ( '' !== (string) $m['last_error'] ? ': ' . $m['last_error'] : '' ) )
					->evidence(
						array(
							'url'         => (string) $m['url'],
							'down_since'  => $since ? gmdate( 'c', $since ) : '',
							'duration'    => $since ? Logic::human_duration( time() - $since ) : '',
							'last_code'   => (int) $m['last_code'],
							'cause'       => (string) $m['last_cause'],
							'source'      => (string) $m['source'],
							'fail_streak' => (int) $m['fail_streak'],
						)
					)
					->recommendation(
						array(
							'what'     => __( 'Bring the site back online', 'helix' ),
							'how'      => __( 'Open the site in a browser, then follow the fix guide for the cause shown (DNS, server error, timeout or certificate).', 'helix' ),
							'priority' => 'critical',
						)
					)
					->fingerprint_parts( array( 'uptime', 'down', (string) $m['id'] ) )
			);
		}
		return $result;
	}

	/**
	 * SSL expiring (monitors + this site's own certificate).
	 *
	 * @param CheckResult $result   Result.
	 * @param array       $monitors Monitors.
	 * @param array       $s        Settings.
	 * @return CheckResult
	 */
	private function ssl( CheckResult $result, array $monitors, array $s ) {
		$limit = max( 2, (int) $s['ssl_warn_days'] );
		$found = 0;
		$known = 0;
		$items = array();
		foreach ( $monitors as $m ) {
			$exp = Repo::ts( $m['ssl_expires_at'] );
			if ( $exp ) {
				$items[] = array( $this->name( $m ), (string) $m['url'], $exp, (string) $m['ssl_issuer'], (string) $m['id'], false );
			}
		}
		$hb = Heartbeat::raw();
		if ( ! empty( $hb['ssl_expires'] ) ) {
			$items[] = array( get_bloginfo( 'name' ), home_url( '/' ), (int) $hb['ssl_expires'], isset( $hb['ssl_issuer'] ) ? (string) $hb['ssl_issuer'] : '', 'self', true );
		}
		foreach ( $items as $it ) {
			++$known;
			list( $name, $url, $exp, $issuer, $key, $own ) = $it;
			$days = (int) floor( ( $exp - time() ) / DAY_IN_SECONDS );
			if ( $days >= $limit ) {
				continue;
			}
			++$found;
			$finding = $this->finding(
				'ssl',
				$days < 0 ? 'critical' : ( $days <= 7 ? 'high' : 'medium' ),
				$days < 0
					/* translators: %s: site */
					? sprintf( __( 'SSL certificate of %s has expired', 'helix' ), $name )
					/* translators: 1: site, 2: days */
					: sprintf( _n( 'SSL certificate of %1$s expires in %2$d day', 'SSL certificate of %1$s expires in %2$d days', max( 0, $days ), 'helix' ), $name, max( 0, $days ) )
			)
				->type( 'BUG' )
				->pillar( 'reliability' )
				->confidence( 'confirmed' )
				->description( __( 'When the certificate expires, browsers show a full-page security warning and most visitors leave.', 'helix' ) )
				->evidence(
					array(
						'url'        => $url,
						'expires_at' => gmdate( 'c', $exp ),
						'days_left'  => $days,
						'issuer'     => $issuer,
					)
				)
				->recommendation(
					array(
						'what'           => __( 'Renew the certificate or fix automatic renewal', 'helix' ),
						'how'            => __( 'Most hosts renew Let\'s Encrypt certificates automatically; if this one is not renewing, ask the host or renew it in the hosting panel.', 'helix' ),
						'hosting_access' => true,
					)
				)
				->fingerprint_parts( array( 'uptime', 'ssl', $key ) );
			if ( $own && Http::is_wpcom() ) {
				$finding->description( __( 'WordPress.com renews this certificate automatically. If it stays this close to expiry for more than a day, contact WordPress.com support.', 'helix' ) );
			}
			$result->finding( $finding );
		}
		if ( ! $known ) {
			return $result->status( 'skip' )->message( __( 'No certificate has been checked yet.', 'helix' ) );
		}
		if ( ! $found ) {
			/* translators: %d: days */
			return $result->status( 'pass' )->message( sprintf( __( 'No certificate expires in the next %d days.', 'helix' ), $limit ) );
		}
		return $result->status( 'fail' )->message( sprintf( /* translators: %d: count */ _n( '%d certificate expires soon.', '%d certificates expire soon.', $found, 'helix' ), $found ) );
	}

	/**
	 * Slow response (24 h average of successful checks).
	 *
	 * @param CheckResult $result   Result.
	 * @param array       $monitors Monitors.
	 * @param array       $s        Settings.
	 * @return CheckResult
	 */
	private function slow( CheckResult $result, array $monitors, array $s ) {
		$limit = max( 500, (int) $s['slow_ms'] );
		$slow  = 0;
		foreach ( $monitors as $m ) {
			if ( 'robot' === $m['source'] ) {
				$avg = array(
					'avg'    => (int) $m['last_ms'] ? (int) $m['last_ms'] : null,
					'checks' => 12,
				);
			} else {
				$avg = Repo::avg_ms( (int) $m['id'], 24 );
			}
			if ( null === $avg['avg'] || $avg['checks'] < 5 || $avg['avg'] < $limit ) {
				continue;
			}
			++$slow;
			$result->finding(
				/* translators: 1: site, 2: milliseconds */
				$this->finding( 'slow', $avg['avg'] >= 2 * $limit ? 'medium' : 'low', sprintf( __( '%1$s answers slowly (%2$s ms on average)', 'helix' ), $this->name( $m ), number_format_i18n( $avg['avg'] ) ) )
					->type( 'PRF' )
					->pillar( 'reliability' )
					->confidence( 'likely' )
					->description( __( 'Measured from the monitoring server over the last 24 hours: time until the full first answer of the home page. Network distance adds to it, so treat it as an estimate.', 'helix' ) )
					->evidence(
						array(
							'url'       => (string) $m['url'],
							'avg_ms'    => (int) $avg['avg'],
							'threshold' => $limit,
							'checks'    => (int) $avg['checks'],
						)
					)
					->recommendation(
						array(
							'what' => __( 'Find what slows the first answer down', 'helix' ),
							'how'  => __( 'Check page caching, slow plugins (Performance lab in Helix on that site) and the hosting plan.', 'helix' ),
						)
					)
					->fingerprint_parts( array( 'uptime', 'slow', (string) $m['id'] ) )
			);
		}
		if ( ! $slow ) {
			/* translators: %s: milliseconds */
			return $result->status( 'pass' )->message( sprintf( __( 'Every monitored site answers in under %s ms on average.', 'helix' ), number_format_i18n( $limit ) ) );
		}
		return $result->status( 'warn' )->message( sprintf( /* translators: %d: count */ _n( '%d site answers slowly.', '%d sites answer slowly.', $slow, 'helix' ), $slow ) );
	}

	/**
	 * Heartbeat.
	 *
	 * @param CheckResult $result Result.
	 * @param array       $s      Settings.
	 * @return CheckResult
	 */
	private function heartbeat( CheckResult $result, array $s ) {
		$h = Heartbeat::state( ! empty( $s['heartbeat'] ) );
		if ( 'off' === $h['state'] ) {
			return $result->status( 'skip' )->message( __( 'The heartbeat is switched off in Uptime settings.', 'helix' ) );
		}
		if ( 'waiting' === $h['state'] ) {
			return $result->status( 'skip' )->message( __( 'Waiting for the first heartbeat (scheduled tasks run every 5 minutes).', 'helix' ) );
		}
		$result->data( $h );
		if ( 'stale' === $h['state'] ) {
			$result->status( 'fail' )->message( __( 'Scheduled tasks have not run recently.', 'helix' ) );
			$result->finding(
				/* translators: %s: duration */
				$this->finding( 'heartbeat', 'medium', sprintf( __( 'Scheduled tasks last ran %s ago', 'helix' ), Logic::human_duration( (int) $h['age_s'] ) ) )
					->type( 'BUG' )
					->pillar( 'reliability' )
					->confidence( 'likely' )
					->description( __( 'WP-Cron runs backups, update checks, scheduled posts and Helix monitoring. When it stops, those stop too.', 'helix' ) )
					->evidence(
						array(
							'last_seen' => $h['last_seen'],
							'real_cron' => $h['real_cron'],
							'gaps_7d'   => $h['gaps_7d'],
						)
					)
					->recommendation(
						array(
							'what' => __( 'Make sure WP-Cron runs', 'helix' ),
							'how'  => __( 'If DISABLE_WP_CRON is set, a server cron job must call wp-cron.php every few minutes.', 'helix' ),
						)
					)
					->fingerprint_parts( array( 'uptime', 'heartbeat' ) )
			);
			return $result;
		}
		if ( $h['gaps_7d'] >= 3 ) {
			$result->status( 'warn' )->message( __( 'Scheduled tasks ran late several times this week.', 'helix' ) );
			$result->finding(
				/* translators: %d: count */
				$this->finding( 'heartbeat', 'low', sprintf( _n( 'Scheduled tasks paused %d time in the last 7 days', 'Scheduled tasks paused %d times in the last 7 days', (int) $h['gaps_7d'], 'helix' ), (int) $h['gaps_7d'] ) )
					->type( 'REC' )
					->pillar( 'reliability' )
					->confidence( 'possible' )
					->description( __( 'Gaps of 15 minutes or more between heartbeats. On low-traffic sites WP-Cron only runs when someone visits, so this can be normal; it can also mean the site was down.', 'helix' ) )
					->evidence( array( 'gaps' => array_slice( $h['gaps'], 0, 5 ) ) )
					->recommendation(
						array(
							'what' => __( 'Use a real server cron for steady scheduled tasks', 'helix' ),
							'how'  => __( 'Ask the host to call wp-cron.php every 5 minutes, then set DISABLE_WP_CRON.', 'helix' ),
						)
					)
					->fingerprint_parts( array( 'uptime', 'heartbeat_gaps' ) )
			);
			return $result;
		}
		return $result->status( 'pass' )->message( __( 'Scheduled tasks run on time.', 'helix' ) );
	}
}
