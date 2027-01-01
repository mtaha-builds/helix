<?php
/**
 * Public consent banner and script blocking. Only loaded when "banner_enabled" is on.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * - Prints Google Consent Mode v2 defaults first in <head> (tiny inline script).
 * - Enqueues banner.js + banner.css (no external requests, under 15 KB together).
 * - When "block_scripts" is on, rewrites known statistics/marketing scripts to
 *   type="text/plain" data-helix-category="..." so they only run after consent.
 *   Enqueued scripts are rewritten through script_loader_tag; hard-coded tags only with the
 *   separate "block_buffer" option (an output buffer), which is never used on WordPress.com.
 * The banner is rendered by JavaScript from a static config, so edge page caches stay valid.
 */
class Banner {

	/**
	 * Feature.
	 *
	 * @var Feature
	 */
	private $feature;

	/**
	 * Constructor.
	 *
	 * @param Feature $feature Feature.
	 */
	public function __construct( $feature ) {
		$this->feature = $feature;
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}
		// consent_defaults() ships a tiny pre-consent shim as a wp_head printed
		// inline script. Priority 1 so it runs before any tag manager snippet
		// that other plugins register. It is printed as a WordPress script tag
		// via wp_print_inline_script_tag() — no raw <script> echo.
		add_action( 'wp_head', array( $this, 'consent_defaults' ), 1 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 5 );
		if ( $this->feature->setting( 'block_scripts', false ) ) {
			add_filter( 'script_loader_tag', array( $this, 'filter_tag' ), 999, 3 );
			if ( $this->feature->setting( 'block_buffer', false ) && ! Http::is_wpcom() ) {
				add_action( 'template_redirect', array( $this, 'start_buffer' ), 0 );
			}
		}
	}

	/**
	 * Whether this request is an editor preview or similar, where nothing is changed.
	 *
	 * @return bool
	 */
	private function skip_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['elementor-preview'] ) || isset( $_GET['customize_changeset_uuid'] ) || is_customize_preview() || is_feed() || is_robots() || is_embed() ) {
			return true;
		}
		// phpcs:enable
		return (bool) apply_filters( 'helix_care_skip_banner', false );
	}

	/**
	 * Public config.
	 *
	 * @return array
	 */
	public function config() {
		$s      = $this->feature->settings();
		$policy = (int) $s['policy_page'] ? (int) $s['policy_page'] : (int) get_option( 'wp_page_for_privacy_policy' );
		$mode   = 'ccpa' === $s['banner_mode'] ? 'ccpa' : 'gdpr';
		return array(
			'mode'        => $mode,
			'version'     => max( 1, (int) $s['banner_version'] ),
			'expiryDays'  => max( 1, min( 395, (int) $s['consent_expiry'] ) ),
			'consentMode' => (bool) $s['consent_mode'],
			'gpc'         => (bool) $s['respect_gpc'],
			'log'         => (bool) $s['log_consent'],
			'endpoint'    => esc_url_raw( rest_url( 'helix/v1/care/consent' ) ),
			'position'    => in_array( $s['banner_position'], array( 'bottom', 'bottom-left', 'bottom-right' ), true ) ? $s['banner_position'] : 'bottom',
			'policyUrl'   => $policy && 'publish' === get_post_status( $policy ) ? get_permalink( $policy ) : '',
			'colors'      => array(
				'bg'     => sanitize_hex_color( $s['color_bg'] ) ? sanitize_hex_color( $s['color_bg'] ) : '#ffffff',
				'text'   => sanitize_hex_color( $s['color_text'] ) ? sanitize_hex_color( $s['color_text'] ) : '#1d2327',
				'accent' => sanitize_hex_color( $s['color_accent'] ) ? sanitize_hex_color( $s['color_accent'] ) : '#2271b1',
			),
			'text'        => array(
				'title'       => '' !== $s['banner_title'] ? $s['banner_title'] : ( 'ccpa' === $mode ? __( 'Your privacy choices', 'helix' ) : __( 'We use cookies', 'helix' ) ),
				'message'     => '' !== $s['banner_message'] ? $s['banner_message'] : ( 'ccpa' === $mode
					? __( 'We use cookies for statistics and advertising. You can opt out of the sale or sharing of your personal information at any time.', 'helix' )
					: __( 'We use necessary cookies to make this site work. With your permission we would also like to use cookies for preferences, statistics and marketing.', 'helix' ) ),
				'accept'      => __( 'Accept all', 'helix' ),
				'reject'      => __( 'Reject all', 'helix' ),
				'customize'   => __( 'Choose cookies', 'helix' ),
				'save'        => __( 'Save choices', 'helix' ),
				'close'       => __( 'Close', 'helix' ),
				'optout'      => __( 'Do not sell or share my personal information', 'helix' ),
				'optoutDone'  => __( 'You have opted out of the sale or sharing of your personal information.', 'helix' ),
				'ok'          => __( 'OK', 'helix' ),
				'policy'      => __( 'Privacy policy', 'helix' ),
				'dialogTitle' => __( 'Cookie settings', 'helix' ),
				'alwaysOn'    => __( 'Always on', 'helix' ),
				'cats'        => array(
					'necessary'   => array( __( 'Necessary', 'helix' ), __( 'Needed for the site to work, such as keeping you signed in or remembering your cart. These cannot be turned off.', 'helix' ) ),
					'preferences' => array( __( 'Preferences', 'helix' ), __( 'Remember choices like language or region, and power chat widgets.', 'helix' ) ),
					'statistics'  => array( __( 'Statistics', 'helix' ), __( 'Help us understand how the site is used, so we can improve it.', 'helix' ) ),
					'marketing'   => array( __( 'Marketing', 'helix' ), __( 'Used by advertising partners and embedded videos to show relevant ads and measure them.', 'helix' ) ),
				),
			),
		);
	}

	/**
	 * Consent Mode v2 defaults, before any Google tag (denied until a choice in GDPR mode).
	 *
	 * @return void
	 */
	public function consent_defaults() {
		if ( $this->skip_request() || ! $this->feature->setting( 'consent_mode', true ) ) {
			return;
		}
		$ccpa    = 'ccpa' === $this->feature->setting( 'banner_mode', 'gdpr' );
		$default = $ccpa ? 'granted' : 'denied';
		$js      = 'window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}'
			. 'gtag("consent","default",{ad_storage:"' . $default . '",ad_user_data:"' . $default . '",ad_personalization:"' . $default . '",analytics_storage:"' . $default . '",functionality_storage:"granted",personalization_storage:"' . $default . '",security_storage:"granted",wait_for_update:500});'
			. 'gtag("set","ads_data_redaction",true);'
			. '(function(){try{var m=document.cookie.match(/(?:^|; )helix_consent=([^;]*)/);if(!m)return;var c=decodeURIComponent(m[1]).split(".")[1]||"";var g=function(k){return c.indexOf(k)>-1?"granted":"denied";};'
			. 'gtag("consent","update",{analytics_storage:g("s"),ad_storage:g("m"),ad_user_data:g("m"),ad_personalization:g("m"),personalization_storage:g("p")});}catch(e){}})();';
		// Must run before other plugins register a tag manager script, which
		// is why we cannot wp_enqueue it as a dependency — tag manager
		// scripts are not always registered with known handles. Use the
		// standardized wp_print_inline_script_tag() helper so output goes
		// through WordPress attribute filters rather than a raw <script> echo.
		if ( function_exists( 'wp_print_inline_script_tag' ) ) {
			wp_print_inline_script_tag( $js, array( 'data-helix-skip' => 'true' ) );
		} else {
			echo '<script data-helix-skip>' . $js . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static string built above; fallback for WP < 5.7.
		}
	}

	/**
	 * Enqueue the banner.
	 *
	 * @return void
	 */
	public function enqueue() {
		if ( $this->skip_request() ) {
			return;
		}
		$base = HELIX_URL . 'assets/care/';
		$dir  = HELIX_DIR . 'assets/care/';
		$ver  = file_exists( $dir . 'banner.js' ) ? (string) filemtime( $dir . 'banner.js' ) : HELIX_VERSION;
		wp_enqueue_style( 'helix-consent', $base . 'banner.css', array(), $ver );
		wp_enqueue_script(
			'helix-consent',
			$base . 'banner.js',
			array(),
			$ver,
			array(
				'strategy' => 'defer',
				'in_footer' => false,
			)
		);
		wp_add_inline_script( 'helix-consent', 'window.helixConsentConfig=' . wp_json_encode( $this->config() ) . ';', 'before' );
	}

	/**
	 * Rewrite a known tracker tag (pure: used by script_loader_tag and the buffer).
	 *
	 * @param string $tag    Tag HTML.
	 * @param string $handle Handle.
	 * @param string $src    Src.
	 * @return string
	 */
	public function filter_tag( $tag, $handle = '', $src = '' ) {
		if ( 'helix-consent' === $handle || false !== strpos( (string) $tag, 'data-helix-skip' ) ) {
			return $tag;
		}
		$hit = $src ? CookieDb::match_script( $src, false ) : null;
		if ( ! $hit || ! in_array( $hit['category'], array( 'preferences', 'statistics', 'marketing' ), true ) ) {
			return $tag;
		}
		return self::rewrite_scripts( (string) $tag, $hit['category'] );
	}

	/**
	 * Turn every <script> in $html into an inert text/plain script of a category (pure).
	 *
	 * @param string $html     HTML containing script tags.
	 * @param string $category Category.
	 * @return string
	 */
	public static function rewrite_scripts( $html, $category ) {
		return (string) preg_replace_callback(
			'#<script\b([^>]*)>#i',
			function ( $m ) use ( $category ) {
				$attrs = $m[1];
				if ( false !== stripos( $attrs, 'data-helix-category' ) || false !== stripos( $attrs, 'data-helix-skip' ) ) {
					return $m[0];
				}
				$orig = '';
				if ( preg_match( '#\stype=(["\'])([^"\']*)\1#i', $attrs, $tm ) ) {
					$orig  = $tm[2];
					$attrs = str_replace( $tm[0], '', $attrs );
					if ( preg_match( '#json|template#i', $orig ) ) {
						return $m[0];
					}
				}
				$keep = '' !== $orig ? ' data-helix-type="' . esc_attr( $orig ) . '"' : '';
				return '<script type="text/plain" data-helix-category="' . esc_attr( $category ) . '"' . $keep . $attrs . '>';
			},
			$html
		);
	}

	/**
	 * Rewrite hard-coded trackers in a full page (pure; output buffer mode).
	 *
	 * @param string $html Page HTML.
	 * @return string
	 */
	public static function rewrite_page( $html ) {
		$html = (string) preg_replace_callback(
			'#<script\b[^>]*>.*?</script>#is',
			function ( $m ) {
				$tag = $m[0];
				if ( false !== stripos( $tag, 'data-helix-' ) || false !== stripos( $tag, 'helixConsentConfig' ) ) {
					return $tag;
				}
				$open = substr( $tag, 0, strpos( $tag, '>' ) + 1 );
				$src  = preg_match( '#\ssrc=["\']([^"\']+)#i', $open, $sm ) ? $sm[1] : '';
				$body = substr( $tag, strlen( $open ) );
				$hit  = $src ? CookieDb::match_script( $src, false ) : CookieDb::match_script( $body, true );
				if ( ! $hit || 'necessary' === $hit['category'] ) {
					return $tag;
				}
				return self::rewrite_scripts( $tag, $hit['category'] );
			},
			$html
		);
		return (string) preg_replace_callback(
			'#<iframe\b([^>]*)\ssrc=(["\'])([^"\']+)\2([^>]*)>#i',
			function ( $m ) {
				$hit = CookieDb::match_script( $m[3], false );
				if ( ! $hit || 'iframe' !== $hit['kind'] || false !== stripos( $m[0], 'data-helix-' ) ) {
					return $m[0];
				}
				return '<iframe' . $m[1] . ' data-helix-src="' . esc_attr( $m[3] ) . '" data-helix-category="' . esc_attr( $hit['category'] ) . '"' . $m[4] . '>';
			},
			$html
		);
	}

	/**
	 * Start the output buffer (front-end HTML pages only).
	 *
	 * @return void
	 */
	public function start_buffer() {
		if ( $this->skip_request() || is_user_logged_in() && current_user_can( 'edit_posts' ) && isset( $_GET['preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		ob_start(
			function ( $html ) {
				if ( ! is_string( $html ) || false === stripos( $html, '<html' ) || strlen( $html ) > 3 * MB_IN_BYTES ) {
					return $html;
				}
				return self::rewrite_page( $html );
			}
		);
		// Guarantee the buffer is closed in the same request, so other components
		// that manipulate the output buffer stack cannot leave it dangling.
		add_action( 'shutdown', array( $this, 'close_buffer' ), PHP_INT_MAX );
	}

	/**
	 * Close the output buffer opened in start_buffer(). Safe to call more than once;
	 * if the buffer has already been flushed by PHP it is a no-op.
	 *
	 * @return void
	 */
	public function close_buffer() {
		// Only touch a buffer with our own callback. Walk the stack from the top.
		while ( ob_get_level() > 0 ) {
			$status = ob_get_status();
			if ( ! is_array( $status ) || empty( $status['name'] ) || 'default output handler' === $status['name'] ) {
				break;
			}
			// Best-effort flush of only our own anonymous callback; leave third-party
			// handlers in place.
			if ( false === strpos( (string) $status['name'], '{closure}' ) && 'Helix\\Features\\Care\\Banner' !== $status['name'] ) {
				break;
			}
			@ob_end_flush(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			break;
		}
	}
}
