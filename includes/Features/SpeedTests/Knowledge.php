<?php
/**
 * Knowledge entries for labs findings.
 *
 * @package Helix
 */

namespace Helix\Features\SpeedTests;

defined( 'ABSPATH' ) || exit;

/**
 * Fix guides keyed labs.<check>.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		return array(
			'labs.psi_mobile'     => array(
				'title'        => __( 'Improve a low mobile speed score', 'helix' ),
				'summary'      => __( 'Google Lighthouse scored this page under 50 on a simulated mid-range phone.', 'helix' ),
				'why'          => __( 'Most visitors arrive on phones. Slow pages lose visitors before they see anything, and Google uses real-visitor speed (Core Web Vitals) as a ranking signal.', 'helix' ),
				'steps'        => array(
					__( 'Open Speed tests and select the page. Start with the first item under "What to fix first": it has the biggest estimated saving.', 'helix' ),
					__( 'Largest Contentful Paint (LCP) over 2.5 s: make the hero image smaller (WebP, the right size), do not lazy-load it, and give it fetchpriority="high".', 'helix' ),
					__( 'Total Blocking Time (TBT) over 200 ms: remove or delay heavy scripts (sliders, chat, tag managers) and defer the rest.', 'helix' ),
					__( 'Cumulative Layout Shift (CLS) over 0.1: give images and embeds width and height, and reserve space for banners.', 'helix' ),
					__( 'Check Helix Profiler for slow plugins if the server response time is high.', 'helix' ),
					__( 'Run the test again. Scores move a few points between runs, so compare two or three runs before and after.', 'helix' ),
				),
				'docs'         => array(
					array( __( 'web.dev: Core Web Vitals', 'helix' ), 'https://web.dev/articles/vitals' ),
					array( __( 'Lighthouse performance scoring', 'helix' ), 'https://developer.chrome.com/docs/lighthouse/performance/performance-scoring' ),
				),
				'effort'       => 'hour',
				'impact'       => 'high',
				'pillar'       => 'performance',
			),
			'labs.visual_changed' => array(
				'title'   => __( 'Check a page that looks different after an update', 'helix' ),
				'summary' => __( 'A screenshot taken after an update does not match the one taken before it.', 'helix' ),
				'why'     => __( 'Updates sometimes change styles or break a layout without causing any error. Catching it early avoids visitors finding it first.', 'helix' ),
				'steps'   => array(
					__( 'Open Visual check and open the comparison for the page.', 'helix' ),
					__( 'Use the slider or side-by-side view. Red areas in the difference view are the parts that changed.', 'helix' ),
					__( 'If the change is expected (new content, a rotating banner, a date), you can ignore the issue.', 'helix' ),
					__( 'If the layout is broken, roll the update back from Safe Updates, then report it to the plugin or theme author.', 'helix' ),
					__( 'Raise the alert percentage in Visual check settings if small changes such as carousels keep showing up.', 'helix' ),
				),
				'docs'    => array(),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'reliability',
			),
		);
	}
}
