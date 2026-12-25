<?php
/**
 * Knowledge-base entries for every content code.
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

defined( 'ABSPATH' ) || exit;

/**
 * Fix guides. Codes are "content.<check>" and match the module checks and list flags.
 */
final class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		$p = 'content';
		return array(
			'content.defaults'       => array(
				'title'   => __( 'Remove WordPress default content', 'helix' ),
				'summary' => __( 'The default tagline, "Hello world!" post, "Sample Page" or sample comment from installation is still public.', 'helix' ),
				'why'     => __( 'Default content tells visitors and search engines the site is unfinished and can show up in search results and feeds.', 'helix' ),
				'steps'   => array(
					__( 'Settings > General: replace the tagline or leave it empty.', 'helix' ),
					__( 'Posts and Pages: move "Hello world!" and "Sample Page" to the Trash, or rewrite them.', 'helix' ),
					__( 'Comments: trash the comment by "A WordPress Commenter".', 'helix' ),
				),
				'docs'    => array( array( __( 'General settings', 'helix' ), 'https://wordpress.org/documentation/article/settings-general-screen/' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => $p,
			),
			'content.placeholder'    => array(
				'title'   => __( 'Replace placeholder text', 'helix' ),
				'summary' => __( 'Published content contains filler such as lorem ipsum, builder placeholder text, example.com addresses, 555 phone numbers or editing markers like TODO.', 'helix' ),
				'why'     => __( 'Visitors see an unfinished site, and fictional contact details can send customers nowhere.', 'helix' ),
				'steps'   => array(
					__( 'Open the post from the Content page; matches are highlighted in the detail view.', 'helix' ),
					__( 'Replace the filler with real copy, or unpublish the page until it is ready.', 'helix' ),
					__( 'Re-analyse the post to confirm.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'high',
				'pillar'  => $p,
			),
			'content.empty'          => array(
				'title'   => __( 'Fill or unpublish empty pages', 'helix' ),
				'summary' => __( 'A published post or page has no text and no images in its content or page-builder data.', 'helix' ),
				'why'     => __( 'Empty pages look broken and waste crawl budget. Some pages are filled by a theme template, in which case this is expected.', 'helix' ),
				'steps'   => array(
					__( 'Open the page and check how it renders.', 'helix' ),
					__( 'If a theme template fills it, ignore this result for that page.', 'helix' ),
					__( 'Otherwise add content or set it to Draft.', 'helix' ),
				),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => $p,
			),
			'content.duplicate'      => array(
				'title'   => __( 'Merge or differentiate near-duplicate posts', 'helix' ),
				'summary' => __( 'Two posts in the same language share at least 80% of their five-word phrases (estimated with MinHash). Translations into another language are not counted.', 'helix' ),
				'why'     => __( 'Search engines pick one version and may ignore the other; readers find the same text twice.', 'helix' ),
				'steps'   => array(
					__( 'Compare both posts from the detail view.', 'helix' ),
					__( 'Merge them and redirect the old URL, or rewrite one so each has a distinct purpose.', 'helix' ),
					__( 'If both must exist, set a canonical URL with your SEO plugin.', 'helix' ),
				),
				'docs'    => array( array( __( 'Google: consolidate duplicate URLs', 'helix' ), 'https://developers.google.com/search/docs/crawling-indexing/consolidate-duplicate-urls' ) ),
				'effort'  => 'hour',
				'impact'  => 'medium',
				'pillar'  => $p,
			),
			'content.dup_title'      => array(
				'title'   => __( 'Give each post a unique title', 'helix' ),
				'summary' => __( 'Several posts of the same type and language have the same title.', 'helix' ),
				'why'     => __( 'Identical titles make search results and site navigation ambiguous.', 'helix' ),
				'steps'   => array( __( 'Rename the posts so each title describes what is different about it.', 'helix' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => $p,
			),
			'content.thin'           => array(
				'title'   => __( 'Expand thin content', 'helix' ),
				'summary' => __( 'The post has fewer words than the threshold in Content settings (300 for posts and 100 for pages by default).', 'helix' ),
				'why'     => __( 'Very short pages rarely answer a visitor’s question and tend to rank poorly. Short pages that are short on purpose (contact, gallery) are fine.', 'helix' ),
				'steps'   => array(
					__( 'Add the information a visitor needs on this page, or merge it into a related page.', 'helix' ),
					__( 'Adjust the thresholds in settings if your site’s pages are short by design.', 'helix' ),
				),
				'effort'  => 'hour',
				'impact'  => 'low',
				'pillar'  => $p,
			),
			'content.stale'          => array(
				'title'   => __( 'Review content that may be out of date', 'helix' ),
				'summary' => __( 'The post has not been updated within the freshness window (18 months by default), or mentions a year in a "current" context (title, "as of", "updated", "guide") that is two or more years old.', 'helix' ),
				'why'     => __( 'Outdated prices, specifications and dates erode trust. Evergreen content can stay as it is; this is a prompt to review, not a defect.', 'helix' ),
				'steps'   => array(
					__( 'Check facts, prices, links and screenshots.', 'helix' ),
					__( 'Update the text and the year references, then save to refresh the modified date.', 'helix' ),
				),
				'effort'  => 'hour',
				'impact'  => 'low',
				'pillar'  => $p,
			),
			'content.readability'    => array(
				'title'   => __( 'Make hard-to-read text easier', 'helix' ),
				'summary' => __( 'The estimated reading-ease score is below the threshold (Flesch for English, Kandel–Moles for French; 0–100, higher is easier). Syllables are counted heuristically, so treat the number as approximate.', 'helix' ),
				'why'     => __( 'Long sentences and long words slow readers down, especially on phones. Technical audiences tolerate lower scores.', 'helix' ),
				'steps'   => array(
					__( 'Split sentences over 25 words (30 in French).', 'helix' ),
					__( 'Prefer common words over long ones where meaning is the same.', 'helix' ),
					__( 'Use subheadings and lists to break up long paragraphs.', 'helix' ),
				),
				'effort'  => 'hour',
				'impact'  => 'low',
				'pillar'  => $p,
			),
			'content.long_sentences' => array(
				'title'   => __( 'Shorten long sentences', 'helix' ),
				'summary' => __( 'More than a quarter of the sentences exceed 25 words (30 in French). They are underlined in the detail view.', 'helix' ),
				'why'     => __( 'Long sentences are harder to follow and to translate.', 'helix' ),
				'steps'   => array( __( 'Split each underlined sentence at its main conjunction or semicolon.', 'helix' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => $p,
			),
			'content.passive'        => array(
				'title'   => __( 'Use the active voice more often', 'helix' ),
				'summary' => __( 'More than a quarter of the English sentences look passive ("is designed by", "was built"). Detected with a pattern, so some matches are adjectives.', 'helix' ),
				'why'     => __( 'Active sentences are shorter and say who does what.', 'helix' ),
				'steps'   => array( __( 'Rewrite with the actor first: "Our team designs" instead of "is designed by our team".', 'helix' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => $p,
			),
			'content.headings'       => array(
				'title'   => __( 'Fix the heading structure', 'helix' ),
				'summary' => __( 'The content has more than one H1, skips a level (for example H2 to H4), or has 600+ words without any subheading.', 'helix' ),
				'why'     => __( 'Screen-reader users navigate by headings, and search engines use them to understand the page.', 'helix' ),
				'steps'   => array(
					__( 'Keep one H1 (usually the page title).', 'helix' ),
					__( 'Use H2 for sections and H3 for sub-sections without skipping levels.', 'helix' ),
					__( 'In Elementor, change the heading widget’s HTML tag rather than its size.', 'helix' ),
				),
				'docs'    => array( array( __( 'W3C: headings tutorial', 'helix' ), 'https://www.w3.org/WAI/tutorials/page-structure/headings/' ) ),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => $p,
			),
			'content.img_alt'        => array(
				'title'   => __( 'Add alt text to images', 'helix' ),
				'summary' => __( 'Images in the content have no alt attribute and no alt text in the Media Library. An empty alt (alt="") is treated as intentionally decorative and is not reported.', 'helix' ),
				'why'     => __( 'Screen readers announce the file name instead of the image’s meaning, and search engines lose context.', 'helix' ),
				'steps'   => array(
					__( 'Media Library: open each listed image and fill in "Alternative text".', 'helix' ),
					__( 'For purely decorative images, set an empty alt in the block or widget instead.', 'helix' ),
				),
				'docs'    => array( array( __( 'W3C: alt decision tree', 'helix' ), 'https://www.w3.org/WAI/tutorials/images/decision-tree/' ) ),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => $p,
			),
			'content.no_featured'    => array(
				'title'   => __( 'Set a featured image', 'helix' ),
				'summary' => __( 'A post type that shows featured images in lists and social previews has posts without one.', 'helix' ),
				'why'     => __( 'Archive grids show a gap and social shares fall back to a generic image.', 'helix' ),
				'steps'   => array( __( 'Edit the post and choose an image under "Featured image".', 'helix' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => $p,
			),
			'content.ai_style'       => array(
				'title'   => __( 'Review text that may be machine-written', 'helix' ),
				'summary' => __( 'An on-site estimate (0–100) from seven writing-style signals: stock phrases, even sentence lengths, sentence-opening transitions, uniform paragraphs, lists of three, dash and colon density, and low word variety. Posts under 150 words are not estimated.', 'helix' ),
				'why'     => __( 'Generic, formulaic copy reads as low effort to visitors. This is not proof of who wrote a text: careful human writers trigger some signals and edited machine text may trigger none. No text leaves your site.', 'helix' ),
				'steps'   => array(
					__( 'Open the post and look at the highlighted phrases and signals.', 'helix' ),
					__( 'Rewrite stock phrases with specific facts, examples and your own voice.', 'helix' ),
					__( 'Vary sentence length and drop filler transitions.', 'helix' ),
				),
				'effort'  => 'hour',
				'impact'  => 'low',
				'pillar'  => $p,
			),
		);
	}
}
