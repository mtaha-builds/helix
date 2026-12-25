<?php
/**
 * Front-end accessibility fixes: the catalogue and the tiny runtime that applies them.
 * Every fix is off by default. Nothing is printed on public pages unless at least one fix is on,
 * or an administrator opens a signed preview link.
 *
 * @package Helix
 */

namespace Helix\Features\A11yFixes;

use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Fix catalogue + runtime enqueue.
 */
final class Fixes {

	/**
	 * Preview query arg and nonce action.
	 */
	const PREVIEW_ARG   = 'hlx_a11y_preview';
	const PREVIEW_NONCE = 'helix_a11y_fix_preview';

	/**
	 * Script / style handle.
	 */
	const HANDLE = 'helix-a11y-fixes';

	/**
	 * Fix ids in display order.
	 */
	const IDS = array( 'skip_link', 'focus_visible', 'lang_dir', 'positive_tabindex', 'new_window', 'icon_names', 'placeholder_labels', 'reduced_motion', 'empty_headings' );

	/**
	 * Setting key of a fix.
	 *
	 * @param string $id Fix id.
	 * @return string
	 */
	public static function key( $id ) {
		return 'fix_' . $id;
	}

	/**
	 * Whether the whole runtime is switched off by constant (recovery path).
	 *
	 * @return bool
	 */
	public static function killed() {
		return defined( 'HELIX_DISABLE_A11Y_FIXES' ) && HELIX_DISABLE_A11Y_FIXES;
	}

	/**
	 * The catalogue: what each fix does, what it changes, which axe-core rules it addresses,
	 * and a before/after preview.
	 *
	 * @return array[]
	 */
	public static function catalogue() {
		return array(
			'skip_link'          => array(
				'title'   => __( 'Skip to content link', 'helix' ),
				'summary' => __( 'Adds a "Skip to content" link as the first thing keyboard users reach. It stays hidden until it receives focus.', 'helix' ),
				'changes' => __( 'Inserts one link at the top of each page and makes the main content area focusable. Skipped when the theme already has a skip link.', 'helix' ),
				'rules'   => array( 'bypass' ),
				'before'  => '<body>' . "\n" . '  <header>… 40 menu links …</header>' . "\n" . '  <main id="main">',
				'after'   => '<body>' . "\n" . '  <a class="hlx-a11yf-skip" href="#main">Skip to content</a>' . "\n" . '  <header>… 40 menu links …</header>' . "\n" . '  <main id="main" tabindex="-1">',
				'wcag'    => '2.4.1',
			),
			'focus_visible'      => array(
				'title'   => __( 'Visible keyboard focus', 'helix' ),
				'summary' => __( 'Shows a clear focus ring on links, buttons and fields reached with the keyboard, but only where the theme removed the browser outline and shows nothing else.', 'helix' ),
				'changes' => __( 'Checks each focused element and adds an outline only when it has none. Mouse clicks are not affected.', 'helix' ),
				'rules'   => array(),
				'before'  => 'a:focus { outline: none; }  /* theme */' . "\n" . '→ keyboard users cannot see where they are',
				'after'   => '/* only on keyboard focus, only if nothing is visible */' . "\n" . '.hlx-a11yf-ring { outline: 2px solid; outline-offset: 2px; }',
				'wcag'    => '2.4.7',
			),
			'lang_dir'           => array(
				'title'   => __( 'Page language and direction', 'helix' ),
				'summary' => __( 'Adds lang and dir to the <html> element when the theme leaves them out, using the language from Settings > General.', 'helix' ),
				'changes' => __( 'Sets two attributes on <html> only when they are missing. Never overrides a value the theme or a translation plugin set.', 'helix' ),
				'rules'   => array( 'html-has-lang' ),
				'before'  => '<html>',
				'after'   => '<html lang="' . esc_attr( self::html_lang() ) . '" dir="' . ( is_rtl() ? 'rtl' : 'ltr' ) . '">',
				'wcag'    => '3.1.1',
			),
			'positive_tabindex'  => array(
				'title'   => __( 'Natural tab order', 'helix' ),
				'summary' => __( 'Replaces positive tabindex values (1, 2, 3 …) with 0 so the Tab key follows the order of the page.', 'helix' ),
				'changes' => __( 'Changes tabindex="N" (N > 0) to tabindex="0". Elements stay focusable.', 'helix' ),
				'rules'   => array( 'tabindex' ),
				'before'  => '<input tabindex="3"> <a tabindex="1">',
				'after'   => '<input tabindex="0"> <a tabindex="0">',
				'wcag'    => '2.4.3',
			),
			'new_window'         => array(
				'title'   => __( 'Warn about links that open a new tab', 'helix' ),
				'summary' => __( 'Adds hidden text "(opens in a new tab)" to links with target="_blank", read by screen readers, plus rel="noopener".', 'helix' ),
				'changes' => __( 'Appends a visually hidden span to each such link. Links that already mention a new tab or window are left alone.', 'helix' ),
				'rules'   => array(),
				'before'  => '<a href="…" target="_blank">Brochure</a>',
				'after'   => '<a href="…" target="_blank" rel="noopener">Brochure' . "\n" . '  <span class="hlx-a11yf-sr">(opens in a new tab)</span></a>',
				'wcag'    => '3.2.5',
			),
			'icon_names'         => array(
				'title'   => __( 'Names for icon-only links and buttons', 'helix' ),
				'summary' => __( 'Gives icon-only links and buttons an accessible name, taken from their title attribute, an SVG <title> or an image alt inside them.', 'helix' ),
				'changes' => __( 'Adds aria-label only when the element has no name at all and a real name exists in its markup. It never guesses a name.', 'helix' ),
				'rules'   => array( 'link-name', 'button-name', 'aria-command-name' ),
				'before'  => '<a href="/cart" title="Cart"><svg>…</svg></a>',
				'after'   => '<a href="/cart" title="Cart" aria-label="Cart"><svg>…</svg></a>',
				'wcag'    => '4.1.2',
			),
			'placeholder_labels' => array(
				'title'   => __( 'Labels for fields that only have a placeholder', 'helix' ),
				'summary' => __( 'Form fields with placeholder text but no label get that text as their accessible name.', 'helix' ),
				'changes' => __( 'Adds aria-label from the placeholder when a field has no <label>, aria-label or title. A visible label is still the better fix.', 'helix' ),
				'rules'   => array( 'label', 'select-name' ),
				'before'  => '<input type="email" placeholder="Your email">',
				'after'   => '<input type="email" placeholder="Your email" aria-label="Your email">',
				'wcag'    => '1.3.1',
			),
			'reduced_motion'     => array(
				'title'   => __( 'Respect "reduce motion"', 'helix' ),
				'summary' => __( 'For visitors who ask their device for less motion, CSS animations and transitions stop and smooth scrolling is switched off.', 'helix' ),
				'changes' => __( 'Adds CSS inside @media (prefers-reduced-motion: reduce) only. Nothing changes for other visitors. JavaScript animations are not affected.', 'helix' ),
				'rules'   => array(),
				'before'  => '.hero { animation: float 6s infinite; }',
				'after'   => '@media (prefers-reduced-motion: reduce) {' . "\n" . '  *, *::before, *::after { animation-duration: .01ms !important;' . "\n" . '    animation-iteration-count: 1 !important; transition-duration: .01ms !important; }' . "\n" . '}',
				'wcag'    => '2.3.3',
			),
			'empty_headings'     => array(
				'title'   => __( 'Hide empty headings from screen readers', 'helix' ),
				'summary' => __( 'Headings with no text (often left by page builders for spacing) are hidden from assistive technology so they are not announced as "heading, blank".', 'helix' ),
				'changes' => __( 'Adds aria-hidden="true" to h1-h6 elements that contain no text, image text or controls. Their look does not change.', 'helix' ),
				'rules'   => array( 'empty-heading' ),
				'before'  => '<h2 class="spacer"></h2>',
				'after'   => '<h2 class="spacer" aria-hidden="true"></h2>',
				'wcag'    => '1.3.1',
			),
		);
	}

	/**
	 * Map of axe-core rule => what in Helix addresses it (fix ids and/or tools).
	 *
	 * @return array rule => [ fixes[], tool ]
	 */
	public static function rule_map() {
		$map = array();
		foreach ( self::catalogue() as $id => $fix ) {
			foreach ( $fix['rules'] as $rule ) {
				$map[ $rule ]['fixes'][] = $id;
			}
		}
		foreach ( array( 'image-alt', 'role-img-alt', 'input-image-alt', 'image-redundant-alt' ) as $rule ) {
			$map[ $rule ]['tool'] = 'alt';
		}
		foreach ( array( 'duplicate-id-aria', 'duplicate-id', 'duplicate-id-active', 'empty-heading' ) as $rule ) {
			$map[ $rule ]['tool'] = 'markup';
		}
		foreach ( $map as $rule => $row ) {
			$map[ $rule ] = array(
				'fixes' => isset( $row['fixes'] ) ? $row['fixes'] : array(),
				'tool'  => isset( $row['tool'] ) ? $row['tool'] : '',
			);
		}
		return $map;
	}

	/**
	 * Language tag for <html lang> from the site locale ("en_US" -> "en-US").
	 *
	 * @return string
	 */
	public static function html_lang() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		return str_replace( '_', '-', (string) $locale );
	}

	/**
	 * Enabled fix ids from settings.
	 *
	 * @param array $settings Feature settings.
	 * @return string[]
	 */
	public static function enabled_ids( array $settings ) {
		$out = array();
		foreach ( self::IDS as $id ) {
			if ( ! empty( $settings[ self::key( $id ) ] ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Signed preview URL for the home page (or any same-site URL) with the given fixes applied.
	 *
	 * @param string[] $ids Fix ids.
	 * @param string   $url Page URL (default home).
	 * @return string
	 */
	public static function preview_url( array $ids, $url = '' ) {
		$ids = array_values( array_intersect( self::IDS, $ids ) );
		$url = $url && Http::is_own_host( $url ) ? $url : home_url( '/' );
		return add_query_arg(
			array(
				self::PREVIEW_ARG => implode( ',', $ids ),
				'_hlxnonce'       => wp_create_nonce( self::PREVIEW_NONCE ),
			),
			$url
		);
	}

	/**
	 * Fixes requested by a valid preview link from a Helix manager, or null.
	 *
	 * @return string[]|null
	 */
	public static function preview_request() {
		if ( empty( $_GET[ self::PREVIEW_ARG ] ) || ! is_user_logged_in() || ! current_user_can( 'helix_manage' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return null;
		}
		$nonce = isset( $_GET['_hlxnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_hlxnonce'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! wp_verify_nonce( $nonce, self::PREVIEW_NONCE ) ) {
			return null;
		}
		$raw = sanitize_text_field( wp_unslash( $_GET[ self::PREVIEW_ARG ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return array_values( array_intersect( self::IDS, array_map( 'sanitize_key', explode( ',', $raw ) ) ) );
	}

	/**
	 * Front-end hook (wp_enqueue_scripts). Cheap: one array read when everything is off.
	 *
	 * @param array $settings Feature settings.
	 * @return void
	 */
	public static function enqueue( array $settings ) {
		if ( self::killed() || is_admin() ) {
			return;
		}
		$preview = self::preview_request();
		$ids     = null !== $preview ? $preview : self::enabled_ids( $settings );
		if ( ! $ids ) {
			return;
		}
		if ( null !== $preview && ! headers_sent() ) {
			nocache_headers(); // A preview must never land in a page cache.
		}
		$url = plugins_url( 'assets/a11y-fix/fixes.js', HELIX_FILE );
		$ver = defined( 'HELIX_VERSION' ) ? HELIX_VERSION : '1';
		$css = self::css( $ids, null !== $preview );

		wp_register_style( self::HANDLE, false, array(), $ver );
		wp_enqueue_style( self::HANDLE );
		wp_add_inline_style( self::HANDLE, $css );

		wp_register_script( self::HANDLE, $url, array(), $ver, true );
		wp_add_inline_script(
			self::HANDLE,
			'window.helixA11yFixes=' . wp_json_encode(
				array(
					'fixes'   => $ids,
					'preview' => null !== $preview,
					'lang'    => self::html_lang(),
					'dir'     => is_rtl() ? 'rtl' : 'ltr',
					'i18n'    => array(
						'skip'    => __( 'Skip to content', 'helix' ),
						'newTab'  => __( '(opens in a new tab)', 'helix' ),
						'preview' => /* translators: %d: number of changed elements */ __( 'Helix preview: %d changes. Changed elements have a dashed outline. Only you see this.', 'helix' ),
					),
				)
			) . ';',
			'before'
		);
		wp_enqueue_script( self::HANDLE );
	}

	/**
	 * CSS for the enabled fixes (a few hundred bytes).
	 *
	 * @param string[] $ids     Fix ids.
	 * @param bool     $preview Preview mode.
	 * @return string
	 */
	public static function css( array $ids, $preview = false ) {
		$css = '.hlx-a11yf-sr{position:absolute!important;width:1px!important;height:1px!important;padding:0!important;margin:-1px!important;overflow:hidden!important;clip:rect(0,0,0,0)!important;white-space:nowrap!important;border:0!important}';
		if ( in_array( 'skip_link', $ids, true ) ) {
			$css .= '.hlx-a11yf-skip{position:absolute;left:8px;top:-100px;z-index:100000;padding:12px 16px;background:#fff;color:#111;font:600 16px/1.2 system-ui,sans-serif;text-decoration:underline;border:2px solid #111;border-radius:4px}.hlx-a11yf-skip:focus{top:8px;outline:3px solid #0b57d0;outline-offset:2px}';
		}
		if ( in_array( 'focus_visible', $ids, true ) ) {
			$css .= '.hlx-a11yf-ring{outline:2px solid #0b57d0!important;outline-offset:2px!important;box-shadow:0 0 0 4px #fff!important}';
		}
		if ( in_array( 'reduced_motion', $ids, true ) ) {
			$css .= '@media (prefers-reduced-motion:reduce){*,*::before,*::after{animation-duration:.01ms!important;animation-iteration-count:1!important;animation-delay:0s!important;transition-duration:.01ms!important;transition-delay:0s!important;scroll-behavior:auto!important}html{scroll-behavior:auto!important}}';
		}
		if ( $preview ) {
			$css .= '[data-hlx-a11yf]{outline:2px dashed #b3261e!important;outline-offset:2px!important}.hlx-a11yf-banner{position:fixed;right:16px;bottom:16px;z-index:100001;max-width:340px;padding:12px 14px;background:#111;color:#fff;font:14px/1.4 system-ui,sans-serif;border-radius:8px}';
		}
		return $css;
	}
}
