<?php
/**
 * Knowledge entries for care findings.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

defined( 'ABSPATH' ) || exit;

/**
 * Fix guides keyed care.<check>.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		return array(
			'care.tracking_before_consent' => array(
				'title'   => __( 'Hold back tracking until visitors agree', 'helix' ),
				'summary' => __( 'Statistics or marketing cookies are set, or tracker scripts run, before a visitor has made a choice.', 'helix' ),
				'why'     => __( 'Under the GDPR, the ePrivacy Directive and the UK PECR, non-essential cookies need opt-in consent first. Regulators fine sites for setting them on the first page view.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix > Support desk > Privacy and run a cookie scan to see what is set and by whom.', 'helix' ),
					__( 'Turn on the consent banner (GDPR mode) and "Hold back known trackers until consent".', 'helix' ),
					__( 'If a tracker is pasted into the theme or a header plugin rather than enqueued, either move it into Google Tag Manager with Consent Mode, or (not on WordPress.com) turn on "Also rewrite hard-coded tags".', 'helix' ),
					__( 'Scan again. The finding clears when a first-time visitor receives no statistics or marketing cookies.', 'helix' ),
				),
				'snippet'      => '<script type="text/plain" data-helix-category="statistics" src="https://www.googletagmanager.com/gtag/js?id=G-XXXX"></script>',
				'snippet_lang' => 'html',
				'docs'    => array(
					array( __( 'Google: Consent mode overview', 'helix' ), 'https://developers.google.com/tag-platform/security/concepts/consent-mode' ),
					array( __( 'ICO: Guide to cookies', 'helix' ), 'https://ico.org.uk/for-organisations/direct-marketing-and-privacy-and-electronic-communications/guide-to-pecr/cookies-and-similar-technologies/' ),
				),
				'effort'  => 'hour',
				'impact'  => 'high',
				'pillar'  => 'security',
			),
			'care.no_privacy_policy'       => array(
				'title'   => __( 'Publish a privacy policy page', 'helix' ),
				'summary' => __( 'The site has no published privacy policy page selected in Settings > Privacy.', 'helix' ),
				'why'     => __( 'Most privacy laws require a clear notice of what data is collected and why. The cookie banner and footer link to it, and WordPress shows it on the sign-in and registration screens.', 'helix' ),
				'steps'   => array(
					__( 'Go to Settings > Privacy. Create a page from the WordPress template, or choose an existing page.', 'helix' ),
					__( 'Fill in the sections for your site: contact forms, analytics, embedded media, who you share data with.', 'helix' ),
					__( 'Add the [helix_cookie_table] shortcode where the policy lists cookies, and [helix_cookie_settings] for a "Cookie settings" link.', 'helix' ),
					__( 'Publish the page and link it from the footer.', 'helix' ),
				),
				'snippet'      => "[helix_cookie_table]\n[helix_cookie_settings label=\"Change cookie settings\"]",
				'snippet_lang' => 'text',
				'docs'    => array(
					array( __( 'WordPress: Privacy settings', 'helix' ), 'https://wordpress.org/documentation/article/settings-privacy-screen/' ),
				),
				'effort'  => 'hour',
				'impact'  => 'medium',
				'pillar'  => 'content',
			),
			'care.cookie_scan_stale'       => array(
				'title'   => __( 'Scan the site\'s cookies again', 'helix' ),
				'summary' => __( 'The cookie scan has never run, or is older than 90 days.', 'helix' ),
				'why'     => __( 'New plugins, embeds and tags add cookies. An old scan means the cookie table in the privacy policy and the banner categories may be wrong.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix > Support desk > Privacy and click "Scan cookies". It checks up to 15 pages in the background.', 'helix' ),
					__( 'Also run "Scan in this browser" to catch cookies that JavaScript sets after the page loads.', 'helix' ),
					__( 'Review cookies marked "Not yet classified" and pick a category for each.', 'helix' ),
					__( 'If cookies changed, raise the banner version so visitors are asked again.', 'helix' ),
				),
				'docs'    => array(),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'content',
			),
			'care.sla_breached'            => array(
				'title'   => __( 'Catch up on overdue support tickets', 'helix' ),
				'summary' => __( 'One or more open tickets are past their first-response or resolution target.', 'helix' ),
				'why'     => __( 'Targets are what the site owner and agency agreed. Missed targets usually mean a ticket was not seen, or is waiting on someone without them knowing.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix > Support desk and filter by "Overdue".', 'helix' ),
					__( 'Assign each overdue ticket to someone and reply, even if only to say when it will be fixed.', 'helix' ),
					__( 'If targets are often missed, check that email or channel delivery to the agency is set up, or adjust the business hours in the support policy.', 'helix' ),
				),
				'docs'    => array(),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
		);
	}
}
