<?php
/**
 * Rating metrics and client report section for Shield.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

defined( 'ABSPATH' ) || exit;

/**
 * Hooked to helix_pillar_metrics and helix_report_sections. Read-only, a few indexed counts.
 */
final class Integrations {

	/**
	 * Security pillar metrics.
	 *
	 * @param array $metrics Metrics by pillar.
	 * @return array
	 */
	public static function pillar_metrics( $metrics ) {
		if ( ! is_array( $metrics ) || ! Store::ready() ) {
			return $metrics;
		}
		$cov                   = TwoFactor::admin_coverage( 0 );
		$now                   = gmdate( 'c' );
		$metrics['security'][] = array(
			'id'      => 'shield.admins_without_2fa',
			'label'   => __( 'Administrators without two-factor', 'helix' ),
			'value'   => (int) $cov['without'],
			/* translators: %d: administrators */
			'detail'  => sprintf( _n( 'of %d administrator', 'of %d administrators', (int) $cov['total'], 'helix' ), (int) $cov['total'] ),
			'checked' => $now,
			'route'   => '/shield',
		);
		$metrics['security'][] = array(
			'id'      => 'shield.blocked_7d',
			'label'   => __( 'Requests blocked in 7 days', 'helix' ),
			'value'   => Store::count( 'firewall', 'blocked', 7 * DAY_IN_SECONDS ) + Store::count( 'rate', 'blocked', 7 * DAY_IN_SECONDS ),
			'detail'  => '',
			'checked' => $now,
			'route'   => '/shield',
		);
		return $metrics;
	}

	/**
	 * Client report section.
	 *
	 * @param array $sections Sections.
	 * @param array $context  Context.
	 * @return array
	 */
	public static function report_sections( $sections, $context = array() ) {
		unset( $context );
		if ( ! is_array( $sections ) || ! Store::ready() ) {
			return $sections;
		}
		$cfg  = Feature::config();
		$cov  = TwoFactor::admin_coverage( 0 );
		$days = 30;
		$on   = static function ( $v ) {
			return $v ? __( 'On', 'helix' ) : __( 'Off', 'helix' );
		};
		$blocks = array(
			array(
				'type'  => 'stats',
				'items' => array(
					array( __( 'Requests blocked (30 days)', 'helix' ), (string) ( Store::count( 'firewall', 'blocked', $days * DAY_IN_SECONDS ) + Store::count( 'rate', 'blocked', $days * DAY_IN_SECONDS ) ) ),
					array( __( 'Failed sign-ins (30 days)', 'helix' ), (string) Store::count( 'login', 'failed', $days * DAY_IN_SECONDS ) ),
					array( __( 'Lockouts (30 days)', 'helix' ), (string) Store::count( 'lockout', 'locked', $days * DAY_IN_SECONDS ) ),
					/* translators: 1: with 2FA, 2: total */
					array( __( 'Admins with two-factor', 'helix' ), sprintf( __( '%1$d of %2$d', 'helix' ), $cov['total'] - $cov['without'], $cov['total'] ) ),
				),
			),
			array(
				'type'    => 'table',
				'columns' => array( __( 'Protection', 'helix' ), __( 'Status', 'helix' ) ),
				'rows'    => array(
					array( __( 'Application firewall', 'helix' ), $on( ! empty( $cfg['firewall'] ) ) ),
					array( __( 'Sign-in attempt limits', 'helix' ), $on( ! empty( $cfg['login_limit'] ) ) ),
					array( __( 'Two-factor sign-in offered', 'helix' ), $on( ! empty( $cfg['twofa'] ) ) ),
					array( __( 'CAPTCHA on sign-in', 'helix' ), $on( ! empty( $cfg['captcha_login'] ) ) ),
				),
			),
		);
		$sections['shield'] = array(
			'title'       => __( 'Firewall and login protection', 'helix' ),
			'description' => __( 'Attacks stopped by the site firewall and the state of sign-in protection.', 'helix' ),
			'blocks'      => $blocks,
		);
		return $sections;
	}
}
