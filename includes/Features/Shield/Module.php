<?php
/**
 * Scan module: Shield findings from stored state (no HTTP).
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;

defined( 'ABSPATH' ) || exit;

/**
 * "shield" category, pillar security.
 */
class Module extends BaseModule {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'shield';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Firewall and login protection', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Two-factor coverage for administrators, failed sign-ins and firewall rules left in log-only mode.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'admins_2fa'    => __( 'Administrators use two-factor sign-in', 'helix' ),
			'failed_logins' => __( 'Failed sign-ins', 'helix' ),
			'log_only'      => __( 'Firewall rules still in log-only mode', 'helix' ),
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
		$cfg    = Feature::config();
		if ( Feature::disabled_by_constant() ) {
			return $result->status( 'skip' )->message( __( 'Shield is switched off with the HELIX_DISABLE_SHIELD constant in wp-config.php.', 'helix' ) );
		}
		if ( 'admins_2fa' === $check ) {
			return $this->admins_2fa( $result, $cfg );
		}
		if ( 'failed_logins' === $check ) {
			return $this->failed_logins( $result, $cfg );
		}
		return $this->log_only( $result, $cfg );
	}

	/**
	 * Admins without two-factor.
	 *
	 * @param CheckResult $result Result.
	 * @param array       $cfg    Settings.
	 * @return CheckResult
	 */
	private function admins_2fa( CheckResult $result, array $cfg ) {
		$cov = TwoFactor::admin_coverage( 20 );
		$result->data( $cov );
		if ( ! $cov['total'] ) {
			return $result->status( 'skip' )->message( __( 'No administrator accounts found.', 'helix' ) );
		}
		if ( ! $cov['without'] && ! empty( $cfg['twofa'] ) ) {
			return $result->status( 'pass' )->message( __( 'Every administrator signs in with two-factor.', 'helix' ) );
		}
		$without = empty( $cfg['twofa'] ) ? $cov['total'] : $cov['without'];
		$wpcom   = Feature::is_wpcom_host(); // WordPress.com account sign-in has its own two-step, which Helix cannot see.
		$result->status( 'warn' )->message(
			/* translators: 1: without, 2: total */
			sprintf( __( '%1$d of %2$d administrators sign in with a password only.', 'helix' ), $without, $cov['total'] )
		);
		$result->finding(
			$this->finding( 'admins_2fa', $wpcom ? 'low' : ( $without >= 2 ? 'high' : 'medium' ), sprintf( /* translators: %d: count */ _n( '%d administrator has no two-factor sign-in', '%d administrators have no two-factor sign-in', $without, 'helix' ), $without ) )
				->type( 'SEC' )
				->pillar( 'security' )
				->confidence( $wpcom ? 'possible' : 'confirmed' )
				->description(
					$wpcom
						? __( 'Helix two-factor is not set up for these accounts. On WordPress.com, administrators who sign in with their WordPress.com account may already use that account\'s two-step authentication, which Helix cannot see. Check each account; if they also use the wp-login.php password form, a second step from a phone app protects it.', 'helix' )
						: __( 'A stolen or guessed password is enough to take over these accounts. A second step from a phone app stops that.', 'helix' )
				)
				->evidence(
					array(
						'administrators'   => $cov['total'],
						'without_2fa'      => $without,
						'accounts'         => wp_list_pluck( $cov['users'], 'login' ),
						'two_factor_offer' => ! empty( $cfg['twofa'] ) ? 'on' : 'off',
					)
				)
				->recommendation(
					array(
						'what'     => __( 'Turn on two-factor sign-in and require it for administrators', 'helix' ),
						'how'      => __( 'Helix › Shield › Login protection: switch on two-factor, then each administrator sets it up on their profile. Tick "Administrator" under required roles once everyone has.', 'helix' ),
						'priority' => 'high',
					)
				)
				->fingerprint_parts( array( 'shield', 'admins_2fa' ) )
		);
		return $result;
	}

	/**
	 * Failed sign-ins in the last 24 hours.
	 *
	 * @param CheckResult $result Result.
	 * @param array       $cfg    Settings.
	 * @return CheckResult
	 */
	private function failed_logins( CheckResult $result, array $cfg ) {
		if ( ! Store::ready() ) {
			return $result->status( 'skip' )->message( __( 'The security log is not ready yet.', 'helix' ) );
		}
		$fails = Store::count( 'login', 'failed', DAY_IN_SECONDS );
		$ips   = Store::failed_login_ips( DAY_IN_SECONDS );
		$week  = Store::count( 'login', 'failed', 7 * DAY_IN_SECONDS );
		$result->data(
			array(
				'failed_24h' => $fails,
				'ips_24h'    => $ips,
				'failed_7d'  => $week,
			)
		);
		if ( $fails < 20 ) {
			/* translators: %d: count */
			return $result->status( 'pass' )->message( sprintf( _n( '%d failed sign-in in the last 24 hours.', '%d failed sign-ins in the last 24 hours.', $fails, 'helix' ), $fails ) );
		}
		$protected = ! empty( $cfg['login_limit'] );
		$severity  = $fails >= 200 && ! $protected ? 'high' : ( $protected ? 'low' : 'medium' );
		$result->status( 'warn' )->message( sprintf( /* translators: 1: count, 2: IPs */ __( '%1$d failed sign-ins from %2$d addresses in the last 24 hours.', 'helix' ), $fails, $ips ) );
		$result->finding(
			$this->finding( 'failed_logins', $severity, sprintf( /* translators: %d: count */ __( '%d failed sign-ins in the last 24 hours', 'helix' ), $fails ) )
				->type( 'SEC' )
				->pillar( 'security' )
				->confidence( $ips >= 3 ? 'likely' : 'possible' )
				->description( $protected ? __( 'Someone is guessing passwords. Login limits are on, so each address is locked out after a few tries.', 'helix' ) : __( 'Someone is probably guessing passwords, and nothing limits how many tries they get.', 'helix' ) )
				->evidence(
					array(
						'failed_24h'   => $fails,
						'addresses'    => $ips,
						'failed_7d'    => $week,
						'login_limits' => $protected ? 'on' : 'off',
						'host'         => Feature::is_wpcom_host() ? 'WordPress.com (edge brute-force protection)' : '',
					)
				)
				->recommendation(
					array(
						'what' => $protected ? __( 'Keep login limits on and add two-factor for administrators', 'helix' ) : __( 'Turn on login attempt limits', 'helix' ),
						'how'  => __( 'Helix › Shield › Login protection. Look at the Security log to see which usernames are being tried.', 'helix' ),
					)
				)
				->fingerprint_parts( array( 'shield', 'failed_logins' ) )
		);
		return $result;
	}

	/**
	 * Rules left in log-only for more than 7 days.
	 *
	 * @param CheckResult $result Result.
	 * @param array       $cfg    Settings.
	 * @return CheckResult
	 */
	private function log_only( CheckResult $result, array $cfg ) {
		if ( empty( $cfg['firewall'] ) ) {
			return $result->status( 'info' )->message( __( 'The firewall is off. That is the default; turn it on in log-only mode first.', 'helix' ) );
		}
		$logging = array();
		foreach ( Feature::RULES as $rule ) {
			if ( 'log' === ( isset( $cfg[ 'rule_' . $rule ] ) ? $cfg[ 'rule_' . $rule ] : 'off' ) ) {
				$logging[] = $rule;
			}
		}
		$state = Feature::state();
		$since = ! empty( $state['log_only_since'] ) ? (int) $state['log_only_since'] : 0;
		if ( ! $logging || ! $since || time() - $since < 7 * DAY_IN_SECONDS ) {
			return $result->status( 'pass' )->message( $logging ? __( 'Some rules are in log-only mode (less than a week).', 'helix' ) : __( 'Every active rule blocks.', 'helix' ) );
		}
		$days = (int) floor( ( time() - $since ) / DAY_IN_SECONDS );
		$hits = Store::count( 'firewall', 'logged', 7 * DAY_IN_SECONDS );
		$result->status( 'warn' )->message( sprintf( /* translators: 1: rules, 2: days */ __( '%1$d rules have only logged for %2$d days.', 'helix' ), count( $logging ), $days ) );
		$result->finding(
			$this->finding( 'log_only', 'low', sprintf( /* translators: %d: days */ __( 'Firewall rules only logging for %d days', 'helix' ), $days ) )
				->type( 'REC' )
				->pillar( 'security' )
				->confidence( 'confirmed' )
				->description( __( 'Log-only mode is for checking that a rule does not catch real visitors. After a week of clean logs the rule should block, otherwise it protects nothing.', 'helix' ) )
				->evidence(
					array(
						'rules'           => $logging,
						'days'            => $days,
						'matches_last_7d' => $hits,
					)
				)
				->recommendation(
					array(
						'what' => __( 'Review the log, then switch the rules to Block', 'helix' ),
						'how'  => __( 'Helix › Shield › Firewall: open the Security log filtered to "Logged", check that the matches are attacks, then set each rule to Block.', 'helix' ),
					)
				)
				->fingerprint_parts( array( 'shield', 'log_only' ) )
		);
		return $result;
	}
}
