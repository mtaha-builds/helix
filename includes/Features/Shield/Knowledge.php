<?php
/**
 * Knowledge entries for Shield findings.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

defined( 'ABSPATH' ) || exit;

/**
 * Fix guides keyed shield.<check>.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		return array(
			'shield.admins_2fa'    => array(
				'title'   => __( 'Turn on two-factor sign-in for administrators', 'helix' ),
				'summary' => __( 'Administrator accounts that only need a password to sign in.', 'helix' ),
				'why'     => __( 'Passwords leak, get reused and get guessed. With two-factor, a stolen password alone cannot open the account, because the sign-in also needs a code from the owner’s phone.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix › Shield › Login protection and switch on "Two-factor sign-in". Nobody is affected yet.', 'helix' ),
					__( 'Each administrator opens Users › Profile, scans the QR code with an authenticator app (Google Authenticator, Microsoft Authenticator, 1Password, Aegis…), enters the code and saves.', 'helix' ),
					__( 'They store the 10 backup codes somewhere safe (a password manager). Each works once if the phone is lost.', 'helix' ),
					__( 'When everyone is set up, tick "Administrator" under "Require for these roles". Anyone not set up is asked to do it at their next sign-in.', 'helix' ),
					__( 'If someone loses their phone and codes, another administrator can reset two-factor on that user’s profile.', 'helix' ),
				),
				'docs'    => array( array( __( 'WordPress: Two-step authentication', 'helix' ), 'https://wordpress.org/documentation/article/two-step-authentication/' ) ),
				'effort'  => 'minutes',
				'impact'  => 'high',
				'pillar'  => 'security',
			),
			'shield.failed_logins' => array(
				'title'   => __( 'Slow down password guessing', 'helix' ),
				'summary' => __( 'Many failed sign-ins in a day, usually automated password guessing.', 'helix' ),
				'why'     => __( 'Bots try common passwords against wp-login.php and XML-RPC all day. Without limits they can try thousands; a weak or reused password will eventually fall.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix › Shield › Login protection and switch on "Limit sign-in attempts". Five tries in 15 minutes, then a lockout that doubles each time, is a good start.', 'helix' ),
					__( 'Your own address is allow-listed automatically when you switch it on, and the recovery link shown once undoes everything if you ever lock yourself out.', 'helix' ),
					__( 'Optionally switch on the built-in CAPTCHA for the sign-in form. It runs a short check in the browser; visitors without JavaScript answer a simple sum.', 'helix' ),
					__( 'Check the Security log for the usernames being tried. If "admin" or your real username appears, make sure that account has a long unique password and two-factor.', 'helix' ),
					__( 'On WordPress.com, brute-force protection already runs at the edge; Helix limits add a second layer for what gets through.', 'helix' ),
				),
				'docs'    => array( array( __( 'WordPress: Brute force attacks', 'helix' ), 'https://developer.wordpress.org/advanced-administration/security/brute-force/' ) ),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'security',
			),
			'shield.log_only'      => array(
				'title'   => __( 'Move firewall rules from log-only to block', 'helix' ),
				'summary' => __( 'Firewall rules have only been logging for more than a week.', 'helix' ),
				'why'     => __( 'Log-only mode shows what a rule would catch without risking real visitors. It is a trial; a rule that only logs does not stop any attack.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix › Shield › Security log and filter by action "Logged".', 'helix' ),
					__( 'For each rule, check the matches. Attack traffic looks like SQL, script tags or ../ paths in the address; real visitors look like normal pages and searches.', 'helix' ),
					__( 'If a real visitor or a plugin was caught, allow-list that address (or leave that one rule in log-only) and note it.', 'helix' ),
					__( 'Set the clean rules to "Block" in Helix › Shield › Firewall. Logged-in editors are never blocked by the content rules.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'security',
			),
		);
	}
}
