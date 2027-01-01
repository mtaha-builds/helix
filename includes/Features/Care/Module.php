<?php
/**
 * Scan module: privacy and support findings from stored data (no HTTP during the main scan).
 *
 * @package Helix
 */

namespace Helix\Features\Care;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;

defined( 'ABSPATH' ) || exit;

/**
 * "care" category.
 */
class Module extends BaseModule {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'care';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Privacy and support', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Tracking before consent, privacy policy, cookie scan age and support response targets.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'tracking_before_consent' => __( 'Tracking before consent', 'helix' ),
			'no_privacy_policy'       => __( 'Privacy policy page', 'helix' ),
			'cookie_scan_stale'       => __( 'Cookie scan age', 'helix' ),
			'sla_breached'            => __( 'Support response targets', 'helix' ),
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
		$scan   = CookieScanner::last();

		if ( 'no_privacy_policy' === $check ) {
			$id = (int) get_option( 'wp_page_for_privacy_policy' );
			if ( $id && 'publish' === get_post_status( $id ) ) {
				return $result->status( 'pass' )->message( __( 'A published privacy policy page is set.', 'helix' ) );
			}
			$result->status( 'fail' )->message( __( 'No published privacy policy page is set.', 'helix' ) );
			return $result->finding(
				$this->finding( 'no_privacy_policy', 'medium', __( 'The site has no published privacy policy page', 'helix' ) )
					->type( 'REC' )
					->pillar( 'content' )
					->confidence( 'confirmed' )
					->description( __( 'WordPress lets you choose a privacy policy page under Settings > Privacy. None is set, or the chosen page is not published. Most privacy laws require one, and the cookie banner links to it.', 'helix' ) )
					->evidence(
						array(
							'wp_page_for_privacy_policy' => $id,
							'status' => $id ? get_post_status( $id ) : 'none',
						)
					)
					->recommendation(
						array(
							'what'     => __( 'Publish a privacy policy and select it in Settings > Privacy.', 'helix' ),
							'why'      => __( 'Visitors and regulators expect to find how the site uses personal data.', 'helix' ),
							'where'    => admin_url( 'options-privacy.php' ),
							'priority' => 'medium',
						)
					)
			);
		}

		if ( 'sla_breached' === $check ) {
			if ( ! Tickets::ready() ) {
				return $result->status( 'skip' )->message( __( 'The support desk is not installed yet.', 'helix' ) );
			}
			$counts = Tickets::counts();
			if ( ! $counts['breached'] ) {
				return $result->status( 'pass' )->message( __( 'No open ticket is past its response or resolution target.', 'helix' ) );
			}
			$result->status( 'warn' )->message( sprintf( /* translators: %d: count */ _n( '%d open ticket is past its target.', '%d open tickets are past their targets.', $counts['breached'], 'helix' ), $counts['breached'] ) );
			return $result->finding(
				$this->finding( 'sla_breached', $counts['breached'] > 2 ? 'high' : 'medium', sprintf( /* translators: %d: count */ _n( '%d support ticket missed its target', '%d support tickets missed their targets', $counts['breached'], 'helix' ), $counts['breached'] ) )
					->type( 'REC' )
					->pillar( 'reliability' )
					->confidence( 'confirmed' )
					->description( __( 'These tickets are still open and their first response or resolution time has passed the target in the support policy.', 'helix' ) )
					->evidence(
						array(
							'breached' => $counts['breached'],
							'open' => $counts['open'] + $counts['pending'] + $counts['waiting'],
						)
					)
					->recommendation(
						array(
							'what'     => __( 'Reply to or resolve the overdue tickets, or ask the agency for an update.', 'helix' ),
							'where'    => admin_url( 'admin.php?page=helix&p=/care' ),
							'priority' => 'high',
						)
					)
			);
		}

		if ( ! $scan || empty( $scan['finished_at'] ) ) {
			if ( 'cookie_scan_stale' === $check ) {
				$result->status( 'warn' )->message( __( 'The cookies on this site have never been scanned.', 'helix' ) );
				return $result->finding(
					$this->finding( 'cookie_scan_stale', 'low', __( 'The site\'s cookies have never been scanned', 'helix' ) )
						->type( 'REC' )
						->pillar( 'content' )
						->confidence( 'confirmed' )
						->description( __( 'Without a cookie scan, the cookie table on the privacy policy cannot be accurate and tracking before consent cannot be checked.', 'helix' ) )
						->recommendation(
							array(
								'what'     => __( 'Run a cookie scan from Support desk > Privacy.', 'helix' ),
								'where'    => admin_url( 'admin.php?page=helix&p=/care&tab=privacy' ),
								'priority' => 'low',
							)
						)
				);
			}
			return $result->status( 'skip' )->message( __( 'Run a cookie scan first.', 'helix' ) );
		}

		if ( 'cookie_scan_stale' === $check ) {
			$age = (int) floor( ( time() - strtotime( $scan['finished_at'] ) ) / DAY_IN_SECONDS );
			if ( $age <= 90 ) {
				/* translators: %d: days */
				return $result->status( 'pass' )->message( sprintf( _n( 'Cookies were scanned %d day ago.', 'Cookies were scanned %d days ago.', $age, 'helix' ), $age ) );
			}
			/* translators: %d: days */
			$result->status( 'warn' )->message( sprintf( __( 'The last cookie scan is %d days old.', 'helix' ), $age ) );
			return $result->finding(
				/* translators: %d: days */
				$this->finding( 'cookie_scan_stale', 'low', sprintf( __( 'The cookie scan is %d days old', 'helix' ), $age ) )
					->type( 'REC' )
					->pillar( 'content' )
					->confidence( 'confirmed' )
					->description( __( 'Plugins, embeds and tracking tags change over time. A scan older than 90 days may miss new cookies, so the cookie table and banner may be out of date.', 'helix' ) )
					->evidence(
						array(
							'last_scan' => $scan['finished_at'],
							'age_days' => $age,
						)
					)
					->recommendation(
						array(
							'what'     => __( 'Run a new cookie scan and review new cookies before updating the policy.', 'helix' ),
							'where'    => admin_url( 'admin.php?page=helix&p=/care&tab=privacy' ),
							'priority' => 'low',
						)
					)
			);
		}

		// tracking_before_consent.
		$cookies  = CookieScanner::pre_consent_tracking();
		$trackers = CookieScanner::unblocked_trackers();
		if ( ! $cookies && ! $trackers ) {
			return $result->status( 'pass' )->message( __( 'No tracking cookies or unblocked tracker scripts were found for a first-time visitor.', 'helix' ) );
		}
		$banner = (bool) ( Feature::instance() && Feature::instance()->setting( 'banner_enabled', false ) );
		$result->status( 'fail' )->message( __( 'Tracking runs before visitors make a choice.', 'helix' ) );
		$f = $this->finding( 'tracking_before_consent', $cookies ? 'high' : 'medium', $cookies ? __( 'Tracking cookies are set before visitors give consent', 'helix' ) : __( 'Tracking scripts load before visitors give consent', 'helix' ) )
			->type( 'SEC' )
			->pillar( 'security' )
			->confidence( $cookies ? 'confirmed' : 'likely' )
			->description(
				$banner
					? __( 'A first-time visitor (no consent cookie) received statistics or marketing cookies, or tracker scripts ran without being held back. Turn on script blocking, or move these tags behind consent in your tag manager.', 'helix' )
					: __( 'A first-time visitor received statistics or marketing cookies, or tracker scripts ran, with no consent banner. In the EU, UK and similar regions these need opt-in consent first.', 'helix' )
			)
			->evidence(
				array(
					'cookies'  => array_slice( $cookies, 0, 20 ),
					'scripts'  => array_slice( $trackers, 0, 20 ),
					'scanned'  => $scan['finished_at'],
					'banner'   => $banner,
				)
			)
			->recommendation(
				array(
					'what'     => __( 'Turn on the consent banner with script blocking, then scan again.', 'helix' ),
					'why'      => __( 'Setting tracking cookies without consent can breach the GDPR, ePrivacy rules and similar laws.', 'helix' ),
					'where'    => admin_url( 'admin.php?page=helix&p=/care&tab=privacy' ),
					'priority' => 'high',
				)
			);
		return $result->finding( $f );
	}
}
