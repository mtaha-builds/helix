<?php
/**
 * Fix guides for the a11y-fix findings and for each switchable fix.
 *
 * @package Helix
 */

namespace Helix\Features\A11yFixes;

defined( 'ABSPATH' ) || exit;

/**
 * Knowledge entries keyed a11y-fix.<check> and a11y-fix.fix.<id>.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		$wai  = array( __( 'W3C: Web Accessibility Tutorials', 'helix' ), 'https://www.w3.org/WAI/tutorials/' );
		$alt  = array( __( 'W3C: An alt decision tree', 'helix' ), 'https://www.w3.org/WAI/tutorials/images/decision-tree/' );
		$wp   = array( __( 'WordPress: Accessibility handbook', 'helix' ), 'https://make.wordpress.org/accessibility/handbook/' );
		$out  = array(
			'a11y-fix.fixes_available'    => array(
				'title'   => __( 'Accessibility fixes are available but switched off', 'helix' ),
				'summary' => __( 'The last accessibility audit found problems that one of Helix’s small front-end fixes can address while the theme is being fixed properly.', 'helix' ),
				'why'     => __( 'Keyboard and screen reader visitors hit these barriers on every page until something changes. A targeted fix helps now; a change in the theme is the lasting answer.', 'helix' ),
				'steps'   => array(
					__( 'Open Accessibility fixes in Helix.', 'helix' ),
					__( 'Read what each suggested fix changes, then use "Preview" to see it on your site. Only you see the preview.', 'helix' ),
					__( 'Switch on the fixes you are happy with and save. Each one can be switched off again at any time and leaves nothing behind.', 'helix' ),
					__( 'Run the accessibility audit again to confirm the rule no longer fails.', 'helix' ),
					__( 'Ask your developer to make the same change in the theme, then switch the Helix fix off.', 'helix' ),
				),
				'docs'    => array( $wai ),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'accessibility',
			),
			'a11y-fix.images_missing_alt' => array(
				'title'   => __( 'Give images a text alternative', 'helix' ),
				'summary' => __( 'Some images in the media library or in published content have no alt text, or an empty alt that may not be intended.', 'helix' ),
				'why'     => __( 'Screen readers announce an image without alt text as a file name or skip it, so blind visitors miss what it shows. Search engines also use alt text to understand images.', 'helix' ),
				'steps'   => array(
					__( 'Open Accessibility fixes > Alt text.', 'helix' ),
					__( 'For each image, read the suggestions Helix built from the file name, caption and nearby heading. They are only starting points.', 'helix' ),
					__( 'Write what the image shows or does in one short sentence, in the context of the page. Do not start with "Image of".', 'helix' ),
					__( 'If the image is only decoration, choose "Decorative" so screen readers skip it.', 'helix' ),
					__( 'Select "Save" and confirm. Helix saves exactly the text you approved and keeps an undo for each change.', 'helix' ),
					__( 'For pages built with a page builder, set the alt text in the builder or in the media library instead.', 'helix' ),
				),
				'docs'    => array( $alt ),
				'effort'  => 'hour',
				'impact'  => 'high',
				'pillar'  => 'accessibility',
			),
			'a11y-fix.duplicate_ids'      => array(
				'title'   => __( 'Make element ids unique', 'helix' ),
				'summary' => __( 'Some posts use the same id attribute more than once, usually from copied blocks or anchors.', 'helix' ),
				'why'     => __( 'Labels, skip links and ARIA references point at ids. With two elements sharing an id, assistive technology may announce the wrong label or jump to the wrong place.', 'helix' ),
				'steps'   => array(
					__( 'Open Accessibility fixes > Markup report to see each post and the repeated ids.', 'helix' ),
					__( 'Open the post in the editor and select the block that carries the id (Block settings > Advanced > HTML anchor).', 'helix' ),
					__( 'Give each copy its own anchor, or remove anchors you do not link to.', 'helix' ),
					__( 'Update the post and run the check again.', 'helix' ),
				),
				'docs'    => array( $wp ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'accessibility',
			),
			'a11y-fix.empty_headings'     => array(
				'title'   => __( 'Remove or fill empty headings', 'helix' ),
				'summary' => __( 'Some posts contain heading elements with no text, often used as spacers.', 'helix' ),
				'why'     => __( 'Screen reader users jump through a page by its headings. Empty headings are announced as "heading" with nothing after it and break the outline.', 'helix' ),
				'steps'   => array(
					__( 'Open the post listed in the Markup report.', 'helix' ),
					__( 'Find the empty heading block (it looks like blank space) and delete it, or type the heading text it should have.', 'helix' ),
					__( 'Use a Spacer block or block spacing for space instead of an empty heading.', 'helix' ),
					__( 'Until then, the "Hide empty headings from screen readers" fix can hide them.', 'helix' ),
				),
				'docs'    => array( $wai ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'accessibility',
			),
		);

		$code_fixes = array(
			'skip_link'          => array(
				__( 'Add the link as the first element inside <body> in the theme (header.php or the block theme header part).', 'helix' ),
				__( 'Hide it off-screen with CSS and show it on :focus.', 'helix' ),
				__( 'Point it at the id of the <main> element and give <main> tabindex="-1".', 'helix' ),
			),
			'focus_visible'      => array(
				__( 'Search the theme CSS for "outline: none" or "outline: 0".', 'helix' ),
				__( 'Replace those rules with a :focus-visible style that keeps a clear ring, at least 2px with 3:1 contrast.', 'helix' ),
				__( 'Test by pressing Tab through the header, a form and the footer.', 'helix' ),
			),
			'lang_dir'           => array(
				__( 'Open the theme header template.', 'helix' ),
				__( 'Make sure the html tag reads <html <?php language_attributes(); ?>>.', 'helix' ),
				__( 'Check Settings > General > Site Language.', 'helix' ),
			),
			'positive_tabindex'  => array(
				__( 'Search the theme, widgets and forms for tabindex values above 0.', 'helix' ),
				__( 'Change them to 0 (or remove them) and put the elements in the right order in the HTML.', 'helix' ),
			),
			'new_window'         => array(
				__( 'Decide whether the link really needs a new tab; usually it does not.', 'helix' ),
				__( 'If it does, add visible or visually hidden text such as "(opens in a new tab)" in the link.', 'helix' ),
			),
			'icon_names'         => array(
				__( 'Find icon-only links and buttons (social icons, cart, search, menu toggles, slider arrows).', 'helix' ),
				__( 'Add visually hidden text inside each, or an aria-label that says what it does, for example "Open menu".', 'helix' ),
				__( 'Mark the icon itself aria-hidden="true".', 'helix' ),
			),
			'placeholder_labels' => array(
				__( 'Open the form in your form plugin.', 'helix' ),
				__( 'Turn on visible labels for every field; keep the placeholder only as an example.', 'helix' ),
			),
			'reduced_motion'     => array(
				__( 'Wrap theme animations in @media (prefers-reduced-motion: no-preference) so they only run for visitors who did not ask for less motion.', 'helix' ),
				__( 'Give sliders and auto-playing carousels a pause button.', 'helix' ),
			),
			'empty_headings'     => array(
				__( 'Delete empty heading blocks or widgets, or give them text.', 'helix' ),
				__( 'Use spacing settings for space.', 'helix' ),
			),
		);
		foreach ( Fixes::catalogue() as $id => $fix ) {
			$steps = array_merge(
				array( __( 'Lasting fix, in the theme or content:', 'helix' ) ),
				isset( $code_fixes[ $id ] ) ? $code_fixes[ $id ] : array(),
				array( __( 'Then switch the Helix fix off and run the accessibility audit again.', 'helix' ) )
			);
			$out[ 'a11y-fix.fix.' . $id ] = array(
				'title'   => $fix['title'],
				'summary' => $fix['summary'],
				'why'     => $fix['changes'],
				'steps'   => $steps,
				'snippet' => $fix['after'],
				'snippet_lang' => 'html',
				'docs'    => array( $wai ),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'accessibility',
			);
		}
		return $out;
	}
}
