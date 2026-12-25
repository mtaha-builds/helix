<?php
/**
 * Plain-language advice for the most common axe-core rules.
 *
 * @package Helix
 */

namespace Helix\Features\Audits;

defined( 'ABSPATH' ) || exit;

/**
 * Static rule catalogue. Rule ids are axe-core rule ids.
 */
final class A11yRules {

	/**
	 * Cached catalogue.
	 *
	 * @var array|null
	 */
	private static $rules = null;

	/**
	 * All rules: id => [ title, advice, who, sc ].
	 *
	 * @return array
	 */
	public static function all() {
		if ( null !== self::$rules ) {
			return self::$rules;
		}
		self::$rules = array(
			'color-contrast'                      => array( __( 'Text does not have enough contrast', 'helix' ), __( 'Some text is too close in colour to its background. Darken the text or lighten the background until the contrast ratio is at least 4.5:1 (3:1 for large text). Check theme colour settings and any text placed over images.', 'helix' ), __( 'People with low vision, colour blindness, or anyone reading in sunlight.', 'helix' ), '1.4.3' ),
			'image-alt'                           => array( __( 'Images have no text alternative', 'helix' ), __( 'Add alt text in the Media Library or the block settings that says what the image shows or does. If the image is purely decorative, leave the alt text empty on purpose (alt="").', 'helix' ), __( 'Screen reader users hear nothing, or a file name.', 'helix' ), '1.1.1' ),
			'link-name'                           => array( __( 'Links have no accessible name', 'helix' ), __( 'A link contains no text a screen reader can announce, often an icon or image link. Add visible text, alt text on the image inside it, or an aria-label that describes the destination.', 'helix' ), __( 'Screen reader and voice control users cannot tell where the link goes.', 'helix' ), '2.4.4' ),
			'button-name'                         => array( __( 'Buttons have no accessible name', 'helix' ), __( 'A button has no text, often an icon-only menu, close or slider button. Add visually hidden text or an aria-label such as "Open menu".', 'helix' ), __( 'Screen reader and voice control users cannot identify the button.', 'helix' ), '4.1.2' ),
			'label'                               => array( __( 'Form fields have no label', 'helix' ), __( 'Give every input a visible <label> connected to it. Placeholder text is not a label because it disappears while typing. Most form plugins have a "show label" option.', 'helix' ), __( 'Screen reader users do not know what to type.', 'helix' ), '1.3.1' ),
			'html-has-lang'                       => array( __( 'Page language is not set', 'helix' ), __( 'The <html> element has no lang attribute. WordPress normally adds it from Settings > General > Site Language; check that the theme header calls language_attributes().', 'helix' ), __( 'Screen readers may read the page with the wrong pronunciation.', 'helix' ), '3.1.1' ),
			'html-lang-valid'                     => array( __( 'Page language code is not valid', 'helix' ), __( 'The lang attribute on <html> is not a valid language code. Use a code like "en" or "fr-CA".', 'helix' ), __( 'Screen readers may read the page with the wrong voice.', 'helix' ), '3.1.1' ),
			'valid-lang'                          => array( __( 'A language code inside the page is not valid', 'helix' ), __( 'An element uses a lang attribute with an invalid code. Correct it to a standard code like "fr" or "es".', 'helix' ), __( 'Screen readers may switch to the wrong voice.', 'helix' ), '3.1.2' ),
			'document-title'                      => array( __( 'Page has no title', 'helix' ), __( 'The page has no <title>. Themes should declare add_theme_support( \'title-tag\' ); SEO plugins also set it.', 'helix' ), __( 'Everyone using tabs or history, and screen reader users first of all.', 'helix' ), '2.4.2' ),
			'heading-order'                       => array( __( 'Heading levels are skipped', 'helix' ), __( 'Headings jump levels, for example from H2 straight to H4. Pick heading levels by structure, not by size; change the look with styles instead.', 'helix' ), __( 'Screen reader users navigating by headings lose the outline.', 'helix' ), '1.3.1' ),
			'empty-heading'                       => array( __( 'Headings are empty', 'helix' ), __( 'A heading element contains no text. Remove the empty heading block or put text in it.', 'helix' ), __( 'Screen reader users hear "heading" with nothing after it.', 'helix' ), '1.3.1' ),
			'page-has-heading-one'                => array( __( 'Page has no main heading', 'helix' ), __( 'There is no H1 on the page. Make the page or post title an H1, once per page.', 'helix' ), __( 'Screen reader users cannot jump to the start of the content.', 'helix' ), '1.3.1' ),
			'landmark-one-main'                   => array( __( 'Page has no main landmark', 'helix' ), __( 'Wrap the main content in a <main> element. Most themes do this in the template; page builders sometimes remove it.', 'helix' ), __( 'Keyboard and screen reader users cannot skip straight to the content.', 'helix' ), '1.3.1' ),
			'region'                              => array( __( 'Content sits outside landmarks', 'helix' ), __( 'Some content is not inside header, nav, main or footer regions. Move it into the right region so it can be found by landmark navigation.', 'helix' ), __( 'Screen reader users navigating by landmarks can miss it.', 'helix' ), '1.3.1' ),
			'bypass'                              => array( __( 'No way to skip repeated content', 'helix' ), __( 'Add a "Skip to content" link as the first focusable element, pointing at the main content.', 'helix' ), __( 'Keyboard users must tab through the whole menu on every page.', 'helix' ), '2.4.1' ),
			'landmark-unique'                     => array( __( 'Landmarks share the same name', 'helix' ), __( 'Two navigation or region landmarks have the same label. Give each a distinct aria-label, for example "Main menu" and "Footer menu".', 'helix' ), __( 'Screen reader users cannot tell the regions apart.', 'helix' ), '1.3.1' ),
			'landmark-no-duplicate-banner'        => array( __( 'More than one page header landmark', 'helix' ), __( 'Only one top-level <header> should act as the banner. Inner headers should sit inside article or section elements.', 'helix' ), __( 'Screen reader users find several "banner" regions.', 'helix' ), '1.3.1' ),
			'landmark-no-duplicate-contentinfo'   => array( __( 'More than one page footer landmark', 'helix' ), __( 'Only one top-level <footer> should act as the site footer.', 'helix' ), __( 'Screen reader users find several "content info" regions.', 'helix' ), '1.3.1' ),
			'landmark-banner-is-top-level'        => array( __( 'Header landmark is nested', 'helix' ), __( 'The site header is inside another landmark. Move it to the top level of the page.', 'helix' ), __( 'Landmark navigation becomes confusing.', 'helix' ), '1.3.1' ),
			'landmark-contentinfo-is-top-level'   => array( __( 'Footer landmark is nested', 'helix' ), __( 'The site footer is inside another landmark. Move it to the top level of the page.', 'helix' ), __( 'Landmark navigation becomes confusing.', 'helix' ), '1.3.1' ),
			'landmark-main-is-top-level'          => array( __( 'Main landmark is nested', 'helix' ), __( 'The <main> element is inside another landmark. Move it to the top level of the page.', 'helix' ), __( 'Landmark navigation becomes confusing.', 'helix' ), '1.3.1' ),
			'landmark-complementary-is-top-level' => array( __( 'Sidebar landmark is nested', 'helix' ), __( 'An <aside> is nested inside another landmark. Move it to the top level, or use a plain <div>.', 'helix' ), __( 'Landmark navigation becomes confusing.', 'helix' ), '1.3.1' ),
			'list'                                => array( __( 'Lists contain invalid children', 'helix' ), __( 'A <ul> or <ol> contains elements other than <li>. Wrap each item in <li>; menu walkers and page builders are common causes.', 'helix' ), __( 'Screen readers miscount the items.', 'helix' ), '1.3.1' ),
			'listitem'                            => array( __( 'List items are outside a list', 'helix' ), __( 'An <li> is not inside a <ul> or <ol>. Wrap the items in a list element.', 'helix' ), __( 'Screen readers do not announce the list.', 'helix' ), '1.3.1' ),
			'definition-list'                     => array( __( 'Definition list is malformed', 'helix' ), __( 'A <dl> contains elements other than <dt>, <dd> or <div> groups.', 'helix' ), __( 'Screen readers misread the term pairs.', 'helix' ), '1.3.1' ),
			'dlitem'                              => array( __( 'Definition item outside a list', 'helix' ), __( 'A <dt> or <dd> is not inside a <dl>.', 'helix' ), __( 'Screen readers misread the term pairs.', 'helix' ), '1.3.1' ),
			'meta-viewport'                       => array( __( 'Zooming is disabled', 'helix' ), __( 'The viewport meta tag blocks pinch zoom (user-scalable=no or maximum-scale below 2). Remove those values from the theme header.', 'helix' ), __( 'People with low vision cannot enlarge the page on phones.', 'helix' ), '1.4.4' ),
			'frame-title'                         => array( __( 'Embedded frames have no title', 'helix' ), __( 'An iframe (maps, videos, forms) has no title attribute. Add a short title such as "Office location map".', 'helix' ), __( 'Screen reader users cannot tell what the frame contains.', 'helix' ), '4.1.2' ),
			'input-image-alt'                     => array( __( 'Image buttons have no text alternative', 'helix' ), __( 'An <input type="image"> has no alt text. Add alt text describing the action, for example "Search".', 'helix' ), __( 'Screen reader users cannot identify the button.', 'helix' ), '1.1.1' ),
			'select-name'                         => array( __( 'Dropdowns have no label', 'helix' ), __( 'A <select> has no label. Add a visible <label> connected with for/id.', 'helix' ), __( 'Screen reader users do not know what to choose.', 'helix' ), '4.1.2' ),
			'autocomplete-valid'                  => array( __( 'Autocomplete value is not valid', 'helix' ), __( 'A field uses an autocomplete value browsers do not recognise. Use standard tokens such as "email", "name" or "tel".', 'helix' ), __( 'People who rely on autofill have to type everything.', 'helix' ), '1.3.5' ),
			'form-field-multiple-labels'          => array( __( 'Form field has several labels', 'helix' ), __( 'One field is connected to more than one label. Keep a single label per field.', 'helix' ), __( 'Screen readers may announce the wrong label.', 'helix' ), '3.3.2' ),
			'link-in-text-block'                  => array( __( 'Links in text rely on colour only', 'helix' ), __( 'Links inside paragraphs are only distinguishable by colour. Underline them, or ensure 3:1 contrast with the surrounding text plus a hover/focus style.', 'helix' ), __( 'People with colour blindness cannot see the links.', 'helix' ), '1.4.1' ),
			'nested-interactive'                  => array( __( 'Controls are nested inside each other', 'helix' ), __( 'A clickable element contains another clickable element, such as a button inside a link. Separate them.', 'helix' ), __( 'Screen readers and keyboards cannot reach the inner control reliably.', 'helix' ), '4.1.2' ),
			'scrollable-region-focusable'         => array( __( 'Scrollable area cannot be reached by keyboard', 'helix' ), __( 'A region scrolls but cannot be focused. Add tabindex="0" and an accessible name, or let the content flow without its own scroll.', 'helix' ), __( 'Keyboard users cannot scroll to the hidden content.', 'helix' ), '2.1.1' ),
			'tabindex'                            => array( __( 'Positive tabindex changes the tab order', 'helix' ), __( 'An element has tabindex greater than 0. Use 0 or -1 and fix the order in the HTML instead.', 'helix' ), __( 'Keyboard users jump around the page unpredictably.', 'helix' ), '2.4.3' ),
			'svg-img-alt'                         => array( __( 'SVG images have no text alternative', 'helix' ), __( 'An SVG with role="img" has no name. Add a <title> inside it or an aria-label, or aria-hidden="true" if it is decorative.', 'helix' ), __( 'Screen reader users hear nothing for the graphic.', 'helix' ), '1.1.1' ),
			'role-img-alt'                        => array( __( 'Elements shown as images have no name', 'helix' ), __( 'An element with role="img" has no accessible name. Add an aria-label.', 'helix' ), __( 'Screen reader users hear nothing for the graphic.', 'helix' ), '1.1.1' ),
			'image-redundant-alt'                 => array( __( 'Image alt text repeats nearby text', 'helix' ), __( 'The alt text duplicates the link or caption text next to it. Make the alt text empty or describe something different.', 'helix' ), __( 'Screen reader users hear the same words twice.', 'helix' ), '1.1.1' ),
			'duplicate-id-aria'                   => array( __( 'Duplicate IDs used by labels', 'helix' ), __( 'Two elements share an id that is referenced by a label or ARIA attribute. Make each id unique; repeated widgets are a common cause.', 'helix' ), __( 'Assistive tech announces the wrong label.', 'helix' ), '4.1.2' ),
			'aria-allowed-attr'                   => array( __( 'ARIA attribute not allowed on this element', 'helix' ), __( 'An element uses an ARIA attribute its role does not support. Remove the attribute or use the right role.', 'helix' ), __( 'Assistive tech may ignore or misreport the element.', 'helix' ), '4.1.2' ),
			'aria-required-attr'                  => array( __( 'Required ARIA attribute is missing', 'helix' ), __( 'An element has an ARIA role but lacks an attribute that role needs, for example aria-checked on role="checkbox".', 'helix' ), __( 'Assistive tech cannot report the state.', 'helix' ), '4.1.2' ),
			'aria-required-children'              => array( __( 'ARIA role is missing required children', 'helix' ), __( 'An element such as role="menu" or role="list" does not contain the required child roles. Fix the markup or remove the role.', 'helix' ), __( 'Assistive tech cannot navigate the widget.', 'helix' ), '1.3.1' ),
			'aria-required-parent'                => array( __( 'ARIA role is missing its parent', 'helix' ), __( 'An element such as role="menuitem" is not inside the required parent role.', 'helix' ), __( 'Assistive tech cannot navigate the widget.', 'helix' ), '1.3.1' ),
			'aria-roles'                          => array( __( 'Invalid ARIA role', 'helix' ), __( 'An element uses a role value that does not exist. Correct the spelling or remove it.', 'helix' ), __( 'Assistive tech ignores the element purpose.', 'helix' ), '4.1.2' ),
			'aria-valid-attr'                     => array( __( 'Invalid ARIA attribute name', 'helix' ), __( 'An aria-* attribute name is misspelled or does not exist.', 'helix' ), __( 'Assistive tech ignores it.', 'helix' ), '4.1.2' ),
			'aria-valid-attr-value'               => array( __( 'Invalid ARIA attribute value', 'helix' ), __( 'An ARIA attribute has a value that is not allowed, often an aria-controls or aria-labelledby that points at a missing id.', 'helix' ), __( 'Assistive tech reports wrong or no information.', 'helix' ), '4.1.2' ),
			'aria-hidden-focus'                   => array( __( 'Hidden content can still receive focus', 'helix' ), __( 'An element marked aria-hidden="true" contains links or buttons that keyboard users can still reach. Add tabindex="-1" or the inert attribute, or stop hiding it.', 'helix' ), __( 'Keyboard and screen reader users land on invisible controls.', 'helix' ), '4.1.2' ),
			'aria-hidden-body'                    => array( __( 'The whole page is hidden from assistive tech', 'helix' ), __( 'The <body> has aria-hidden="true", usually left behind by a popup script. Remove it.', 'helix' ), __( 'Screen reader users get an empty page.', 'helix' ), '4.1.2' ),
			'aria-command-name'                   => array( __( 'ARIA buttons or links have no name', 'helix' ), __( 'An element with role="button", "link" or "menuitem" has no accessible name. Add text or an aria-label.', 'helix' ), __( 'Screen reader users cannot identify the control.', 'helix' ), '4.1.2' ),
			'aria-input-field-name'               => array( __( 'ARIA input fields have no name', 'helix' ), __( 'A custom input (combobox, slider, spinbutton) has no label. Add aria-label or aria-labelledby.', 'helix' ), __( 'Screen reader users do not know what the field is for.', 'helix' ), '4.1.2' ),
			'aria-toggle-field-name'              => array( __( 'ARIA toggles have no name', 'helix' ), __( 'A custom checkbox, switch or radio has no label. Add aria-label or aria-labelledby.', 'helix' ), __( 'Screen reader users do not know what they are switching.', 'helix' ), '4.1.2' ),
			'aria-progressbar-name'               => array( __( 'Progress bars have no name', 'helix' ), __( 'A role="progressbar" element has no label. Add an aria-label.', 'helix' ), __( 'Screen reader users do not know what is progressing.', 'helix' ), '1.1.1' ),
			'aria-tooltip-name'                   => array( __( 'Tooltips have no text', 'helix' ), __( 'A role="tooltip" element has no accessible name.', 'helix' ), __( 'Screen reader users hear an empty tooltip.', 'helix' ), '4.1.2' ),
			'td-headers-attr'                     => array( __( 'Table cells reference missing headers', 'helix' ), __( 'A table cell headers attribute points at ids that are not in the same table.', 'helix' ), __( 'Screen readers read the wrong column header.', 'helix' ), '1.3.1' ),
			'th-has-data-cells'                   => array( __( 'Table headers describe no cells', 'helix' ), __( 'A table header has no data cells under it. Use <th> only for real headers.', 'helix' ), __( 'Screen readers announce meaningless headers.', 'helix' ), '1.3.1' ),
			'empty-table-header'                  => array( __( 'Table headers are empty', 'helix' ), __( 'A <th> has no text. Add header text or use <td> instead.', 'helix' ), __( 'Screen reader users hear an empty header.', 'helix' ), '1.3.1' ),
			'video-caption'                       => array( __( 'Videos have no captions', 'helix' ), __( 'A <video> has no captions track. Upload a caption file (.vtt) to the video block.', 'helix' ), __( 'Deaf and hard-of-hearing visitors miss the audio.', 'helix' ), '1.2.2' ),
			'object-alt'                          => array( __( 'Embedded objects have no text alternative', 'helix' ), __( 'An <object> has no text alternative. Add fallback text inside it or an aria-label.', 'helix' ), __( 'Screen reader users hear nothing.', 'helix' ), '1.1.1' ),
			'target-size'                         => array( __( 'Touch targets are too small', 'helix' ), __( 'A link or button is smaller than 24 by 24 CSS pixels and too close to its neighbours. Add padding or spacing.', 'helix' ), __( 'People with tremors or on small screens tap the wrong thing.', 'helix' ), '2.5.8' ),
			'identical-links-same-purpose'        => array( __( 'Links with the same text go to different places', 'helix' ), __( 'Several links share the same text ("Read more") but different destinations. Make the text specific or add visually hidden context.', 'helix' ), __( 'Screen reader users listing links cannot tell them apart.', 'helix' ), '2.4.9' ),
			'meta-refresh'                        => array( __( 'Page refreshes or redirects on a timer', 'helix' ), __( 'A meta refresh reloads or redirects the page automatically. Use a server redirect instead.', 'helix' ), __( 'Screen reader users lose their place.', 'helix' ), '2.2.1' ),
			'marquee'                             => array( __( 'Scrolling marquee text', 'helix' ), __( 'A <marquee> element moves text automatically. Replace it with static text.', 'helix' ), __( 'People with attention or vision difficulties cannot read it.', 'helix' ), '2.2.2' ),
			'blink'                               => array( __( 'Blinking text', 'helix' ), __( 'A <blink> element flashes text. Remove it.', 'helix' ), __( 'Flashing content can distract or harm.', 'helix' ), '2.2.2' ),
		);
		return self::$rules;
	}

	/**
	 * One rule entry or null.
	 *
	 * @param string $rule Rule id.
	 * @return array|null
	 */
	public static function get( $rule ) {
		$all = self::all();
		if ( ! isset( $all[ $rule ] ) ) {
			return null;
		}
		$r = $all[ $rule ];
		return array(
			'rule'   => $rule,
			'title'  => $r[0],
			'advice' => $r[1],
			'who'    => $r[2],
			'sc'     => $r[3],
		);
	}

	/**
	 * Knowledge code for a rule.
	 *
	 * @param string $rule Rule id.
	 * @return string
	 */
	public static function code( $rule ) {
		return 'audits.a11y.' . $rule;
	}
}
