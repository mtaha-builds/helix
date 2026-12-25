<?php
/**
 * WordPress-level asset switches: minified copies, query strings, emojis, embeds, dashicons,
 * heartbeat.
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

defined( 'ABSPATH' ) || exit;

/**
 * Minified copies are written to uploads/helix-speed/min/ (never next to theme or plugin files)
 * and are named after the source path, size and modification time, so an update to the
 * original produces a new copy automatically.
 */
final class Assets {

	/**
	 * Largest file we minify (bytes).
	 */
	const MAX_BYTES = 1048576;

	/**
	 * New minified copies written per request (the rest are made on later requests).
	 */
	const MAX_NEW_PER_REQUEST = 8;

	/**
	 * Copies written this request.
	 *
	 * @var int
	 */
	private static $written = 0;

	/**
	 * Hooks (front end, not admin).
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'template_redirect', array( __CLASS__, 'apply' ), 0 );
	}

	/**
	 * Decide per request, once the preview / live mode is known.
	 *
	 * @return void
	 */
	public static function apply() {
		if ( Opt::on( 'disable_emojis' ) ) {
			remove_action( 'wp_head', 'print_emoji_detection_script', 7 );
			remove_action( 'wp_print_styles', 'print_emoji_styles' );
			remove_action( 'wp_enqueue_scripts', 'wp_enqueue_emoji_styles' );
			remove_filter( 'the_content_feed', 'wp_staticize_emoji' );
			remove_filter( 'comment_text_rss', 'wp_staticize_emoji' );
			add_filter( 'emoji_svg_url', '__return_false' );
		}
		if ( Opt::on( 'disable_embeds' ) ) {
			remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
			remove_action( 'wp_head', 'wp_oembed_add_host_js' );
			add_action(
				'wp_enqueue_scripts',
				static function () {
					wp_dequeue_script( 'wp-embed' );
				},
				100
			);
		}
		if ( Opt::on( 'disable_dashicons' ) && ! is_user_logged_in() ) {
			add_action(
				'wp_enqueue_scripts',
				static function () {
					// Only when nothing else on the page depends on dashicons.
					$styles = wp_styles();
					foreach ( $styles->queue as $handle ) {
						if ( 'dashicons' !== $handle && isset( $styles->registered[ $handle ] ) && in_array( 'dashicons', (array) $styles->registered[ $handle ]->deps, true ) ) {
							return;
						}
					}
					wp_dequeue_style( 'dashicons' );
				},
				100
			);
		}
		if ( Opt::on( 'remove_query_strings' ) ) {
			add_filter( 'style_loader_src', array( __CLASS__, 'strip_ver' ), 20 );
			add_filter( 'script_loader_src', array( __CLASS__, 'strip_ver' ), 20 );
		}
		if ( Opt::on( 'minify_css' ) ) {
			add_filter( 'style_loader_src', array( __CLASS__, 'minify_css_src' ), 15, 2 );
		}
		if ( Opt::on( 'minify_js' ) ) {
			add_filter( 'script_loader_src', array( __CLASS__, 'minify_js_src' ), 15, 2 );
		}
	}

	/**
	 * Heartbeat control (front end and admin). 'reduce' sets the interval to 60 s everywhere
	 * (post locks still work, just less often); the disable modes only affect the front end.
	 *
	 * @return void
	 */
	public static function boot_heartbeat() {
		if ( Opt::killed() ) {
			return;
		}
		$mode = (string) Opt::get( 'heartbeat' );
		if ( 'default' === $mode || '' === $mode ) {
			return;
		}
		add_filter(
			'heartbeat_settings',
			static function ( $settings ) use ( $mode ) {
				if ( 'reduce' === $mode ) {
					$settings['interval'] = 60;
				}
				return $settings;
			}
		);
		if ( 'disable_front' === $mode || 'reduce_disable_front' === $mode ) {
			add_action(
				'wp_enqueue_scripts',
				static function () {
					wp_deregister_script( 'heartbeat' );
				},
				100
			);
		}
	}

	/**
	 * Strip ver= from local URLs only (third-party URLs may need their query).
	 *
	 * @param string $src Src.
	 * @return string
	 */
	public static function strip_ver( $src ) {
		if ( ! is_string( $src ) || ! self::is_local( $src ) ) {
			return $src;
		}
		return Html::strip_ver( $src );
	}

	/**
	 * Whether a URL is on this site.
	 *
	 * @param string $src Src.
	 * @return bool
	 */
	private static function is_local( $src ) {
		if ( 0 === strpos( $src, '/' ) && 0 !== strpos( $src, '//' ) ) {
			return true;
		}
		$host = wp_parse_url( $src, PHP_URL_HOST );
		return $host && strtolower( $host ) === strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) );
	}

	/**
	 * Minified CSS copy URL.
	 *
	 * @param string $src    Src.
	 * @param string $handle Handle.
	 * @return string
	 */
	public static function minify_css_src( $src, $handle = '' ) {
		return self::minified( $src, 'css', $handle );
	}

	/**
	 * Minified JS copy URL.
	 *
	 * @param string $src    Src.
	 * @param string $handle Handle.
	 * @return string
	 */
	public static function minify_js_src( $src, $handle = '' ) {
		return self::minified( $src, 'js', $handle );
	}

	/**
	 * Return the URL of a minified copy (creating it if needed), or the original on any doubt.
	 *
	 * @param string $src    Src.
	 * @param string $type   css|js.
	 * @param string $handle Handle.
	 * @return string
	 */
	private static function minified( $src, $type, $handle ) {
		if ( ! is_string( $src ) || '' === $src || ! self::is_local( $src ) ) {
			return $src;
		}
		$path = self::local_path( $src );
		if ( '' === $path || preg_match( '#[.-]min\.(css|js)$#i', $path ) || ! preg_match( '#\.' . $type . '$#i', $path ) ) {
			return $src;
		}
		if ( 'js' === $type && Opt::matches( $path . ' ' . $handle, Opt::lines( Opt::get( 'js_exclude' ) ) ) ) {
			return $src;
		}
		$size = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $size || $size > self::MAX_BYTES ) {
			return $src;
		}
		$dir  = self::dir();
		$name = sanitize_file_name( pathinfo( $path, PATHINFO_FILENAME ) ) . '-' . substr( md5( $path . '|' . $size . '|' . @filemtime( $path ) ), 0, 12 ) . '.min.' . $type; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$file = $dir['path'] . '/' . $name;
		if ( ! file_exists( $file ) ) {
			if ( self::$written >= self::MAX_NEW_PER_REQUEST || ! self::ensure_dir( $dir['path'] ) ) {
				return $src;
			}
			++self::$written;
			$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $raw || '' === trim( $raw ) ) {
				return $src;
			}
			if ( 'css' === $type ) {
				$base = trailingslashit( dirname( preg_replace( '#[?\#].*$#', '', self::absolute( $src ) ) ) );
				$min  = Minifier::css( $raw, $base );
			} else {
				$min = Minifier::js( $raw );
				$min = preg_replace( '#^//[#@]\s*sourceMappingURL=.*$#m', '', $min );
			}
			// Only keep it when it is really smaller and not suspiciously smaller (> 90% cut).
			if ( '' === $min || strlen( $min ) >= strlen( $raw ) || strlen( $min ) < strlen( $raw ) * 0.1 ) {
				file_put_contents( $file, $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			} else {
				file_put_contents( $file, "/* Helix minified copy of " . basename( $path ) . " */\n" . $min ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			}
		}
		$query = (string) wp_parse_url( $src, PHP_URL_QUERY );
		return $dir['url'] . '/' . $name . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * Absolute URL for a root-relative src.
	 *
	 * @param string $src Src.
	 * @return string
	 */
	private static function absolute( $src ) {
		if ( 0 === strpos( $src, '//' ) ) {
			return ( is_ssl() ? 'https:' : 'http:' ) . $src;
		}
		if ( 0 === strpos( $src, '/' ) ) {
			return site_url( $src );
		}
		return $src;
	}

	/**
	 * Local file for a site URL under ABSPATH / WP_CONTENT_DIR, or ''.
	 *
	 * @param string $src Src.
	 * @return string
	 */
	public static function local_path( $src ) {
		$path = (string) wp_parse_url( self::absolute( $src ), PHP_URL_PATH );
		if ( '' === $path || false !== strpos( $path, '..' ) ) {
			return '';
		}
		$content_path = (string) wp_parse_url( content_url(), PHP_URL_PATH );
		$site_path    = (string) wp_parse_url( site_url(), PHP_URL_PATH );
		$path         = rawurldecode( $path );
		if ( '' !== $content_path && 0 === strpos( $path, $content_path . '/' ) ) {
			$file = WP_CONTENT_DIR . substr( $path, strlen( $content_path ) );
		} else {
			$rel  = '' !== $site_path && 0 === strpos( $path, $site_path ) ? substr( $path, strlen( $site_path ) ) : $path;
			$file = ABSPATH . ltrim( $rel, '/' );
		}
		$file = wp_normalize_path( $file );
		return is_file( $file ) ? $file : '';
	}

	/**
	 * Minified copies folder.
	 *
	 * @return array { path, url }
	 */
	public static function dir() {
		$u = wp_get_upload_dir();
		return array(
			'path' => wp_normalize_path( $u['basedir'] . '/helix-speed/min' ),
			'url'  => set_url_scheme( $u['baseurl'] . '/helix-speed/min' ),
		);
	}

	/**
	 * Create a folder with an index.html (no listing).
	 *
	 * @param string $dir Dir.
	 * @return bool
	 */
	public static function ensure_dir( $dir ) {
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! file_exists( $dir . '/index.html' ) ) {
			@file_put_contents( $dir . '/index.html', '' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return is_writable( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
	}

	/**
	 * Delete all minified copies (settings change / purge).
	 *
	 * @return int Files removed.
	 */
	public static function clear() {
		$dir = self::dir();
		$n   = 0;
		foreach ( self::files( $dir['path'] ) as $f ) {
			if ( is_string( $f ) && @unlink( $f ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Minified files in a folder (no GLOB_BRACE: not available on every libc).
	 *
	 * @param string $dir Dir.
	 * @return array
	 */
	private static function files( $dir ) {
		return array_merge( (array) glob( $dir . '/*.min.css' ), (array) glob( $dir . '/*.min.js' ) );
	}

	/**
	 * Stats for the UI.
	 *
	 * @return array
	 */
	public static function stats() {
		$dir   = self::dir();
		$files = 0;
		$bytes = 0;
		foreach ( self::files( $dir['path'] ) as $f ) {
			if ( is_string( $f ) ) {
				++$files;
				$bytes += (int) @filesize( $f ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
		return array(
			'files' => $files,
			'bytes' => $bytes,
		);
	}
}
