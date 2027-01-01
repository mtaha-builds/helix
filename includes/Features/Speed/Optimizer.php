<?php
/**
 * Front-end output buffer: applies the switched-on HTML optimisations, then hands the page to
 * the page cache.
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

defined( 'ABSPATH' ) || exit;

/**
 * One buffer per request, started on template_redirect, only when something is switched on.
 */
final class Optimizer {

	/**
	 * Uncached image-size lookups allowed per page (keeps the first visit cheap).
	 */
	const MAX_SIZE_LOOKUPS = 40;

	/**
	 * Lookups done in this request.
	 *
	 * @var int
	 */
	private static $lookups = 0;

	/**
	 * Start the buffer when the request is a normal HTML page and something applies.
	 *
	 * @return void
	 */
	public static function start() {
		if ( Opt::killed() || is_feed() || is_robots() || is_trackback() || is_embed() || ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) ) {
			return;
		}
		$req_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( '' !== $req_method && 'GET' !== $req_method && 'HEAD' !== $req_method ) {
			return;
		}
		$mode  = Opt::mode();
		$store = PageCache::should_store();
		if ( 'live' !== $mode && 'preview' !== $mode && ! $store ) {
			return;
		}
		ob_start( array( __CLASS__, 'finish' ) ); // No chunk size: the whole page arrives at once.
		// Guarantee the buffer is closed in the same request, even if other
		// components manipulate the output buffer stack. finish() is still the
		// canonical close: this shutdown hook only catches buffers that have
		// not yet been flushed by PHP by the end of the request.
		add_action( 'shutdown', array( __CLASS__, 'close_buffer' ), PHP_INT_MAX );
	}

	/**
	 * Close the output buffer opened in start(), if it has not already been
	 * flushed by PHP during normal shutdown. Idempotent and only touches our
	 * own buffer entry.
	 *
	 * @return void
	 */
	public static function close_buffer() {
		while ( ob_get_level() > 0 ) {
			$status = ob_get_status();
			if ( ! is_array( $status ) || empty( $status['name'] ) ) {
				break;
			}
			$name = (string) $status['name'];
			if ( 'Helix\\Features\\Speed\\Optimizer::finish' !== $name && false === strpos( $name, 'Optimizer::finish' ) ) {
				break;
			}
			@ob_end_flush(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			break;
		}
	}

	/**
	 * Buffer callback.
	 *
	 * @param string $html  Output.
	 * @param int    $phase Phase flags.
	 * @return string
	 */
	public static function finish( $html, $phase = 0 ) {
		static $partial = false;
		// If the theme or a plugin flushed early, the buffer arrives in pieces: leave every piece
		// untouched and do not cache, rather than optimise or store half a page.
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
			$partial = true;
			return $html;
		}
		if ( $partial ) {
			return $html;
		}
		if ( ! is_string( $html ) || strlen( $html ) < 255 || false === stripos( $html, '<html' ) ) {
			return $html;
		}
		try {
			$mode = Opt::mode();
			if ( 'live' === $mode || 'preview' === $mode ) {
				$html = self::process( $html );
				if ( 'preview' === $mode ) {
					$html = self::preview_banner( $html );
				}
			}
			if ( PageCache::should_store() ) {
				PageCache::store( $html );
			}
		} catch ( \Throwable $e ) {
			// Never break a page because of an optimisation: fall back to the original output.
			return $html;
		}
		return $html;
	}

	/**
	 * Apply HTML-level optimisations.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function process( $html ) {
		list( $html, $protected ) = Html::protect( $html, array( 'noscript', 'textarea', 'pre', 'picture', 'template', 'xmp' ) );
		$js_exclude = Opt::lines( Opt::get( 'js_exclude' ) );
		$img_ex     = Opt::lines( Opt::get( 'image_exclude' ) );

		if ( Opt::on( 'delay_js' ) ) {
			$count = 0;
			$html  = Html::delay( $html, $js_exclude, $count );
			if ( $count > 0 ) {
				$html = self::inject_before( $html, '</body>', Html::delay_loader( (int) Opt::get( 'delay_timeout' ) ) );
			}
		}
		if ( Opt::on( 'defer_js' ) ) {
			$html = Html::defer( $html, $js_exclude, (bool) Opt::get( 'defer_jquery' ) );
		}
		// Image passes never look inside scripts or styles (markup in JS strings stays intact).
		list( $html, $code ) = Html::protect( $html, array( 'script', 'style' ) );
		if ( Opt::on( 'add_dimensions' ) ) {
			$html = Html::dimensions( $html, array( __CLASS__, 'image_size' ) );
		}
		if ( Opt::on( 'lazy_images' ) || Opt::on( 'lazy_iframes' ) ) {
			$html = Html::lazy( $html, Opt::on( 'lazy_images' ), Opt::on( 'lazy_iframes' ), max( 0, (int) Opt::get( 'lazy_skip' ) ), $img_ex );
		}
		if ( Opt::on( 'webp_serve' ) ) {
			$html = Html::picture( $html, array( __CLASS__, 'webp_url' ) );
		}
		$html = Html::restore( Html::restore( $html, $code ), $protected );
		if ( Opt::on( 'cdn_enabled' ) ) {
			$host = Cdn::host();
			if ( '' !== $host ) {
				$html = Html::cdn( $html, site_url( '/' ), $host, Opt::lines( Opt::get( 'cdn_include' ) ), Opt::lines( Opt::get( 'cdn_exclude' ) ) );
			}
		}
		return $html;
	}

	/**
	 * Insert a fragment before a closing tag (or append).
	 *
	 * @param string $html     HTML.
	 * @param string $needle   Closing tag.
	 * @param string $fragment Fragment.
	 * @return string
	 */
	private static function inject_before( $html, $needle, $fragment ) {
		$pos = strripos( $html, $needle );
		if ( false === $pos ) {
			return $html . $fragment;
		}
		return substr( $html, 0, $pos ) . $fragment . substr( $html, $pos );
	}

	/**
	 * Small fixed banner for the admin preview, so nobody mistakes it for the live page.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function preview_banner( $html ) {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'helix_manage' ) ) {
			return $html; // Helix's own measurement request: no banner.
		}
		$off    = esc_url( add_query_arg( Opt::PREVIEW_ARG, '0' ) );
		$banner = '<div id="helix-speed-preview" role="status" style="position:fixed;z-index:2147483647;left:12px;bottom:12px;max-width:calc(100% - 24px);background:#111;color:#fff;font:13px/1.4 -apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;padding:8px 12px;border-radius:8px;">'
			. esc_html__( 'Helix speed preview: only you see these optimisations.', 'helix' )
			. ' <a href="' . $off . '" style="color:#9cf;text-decoration:underline">' . esc_html__( 'Compare without', 'helix' ) . '</a></div>';
		return self::inject_before( $html, '</body>', $banner );
	}

	/**
	 * Map an image URL to a local uploads file path, or ''.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function local_upload_path( $url ) {
		$uploads = wp_get_upload_dir();
		$url     = html_entity_decode( (string) $url, ENT_QUOTES );
		$url     = preg_replace( '#[?\#].*$#', '', $url );
		$base    = preg_replace( '#^https?:#i', '', (string) $uploads['baseurl'] );
		$plain   = preg_replace( '#^https?:#i', '', $url );
		if ( 0 === strpos( $plain, '/' ) && 0 !== strpos( $plain, '//' ) ) {
			$plain = preg_replace( '#^https?:#i', '', home_url() ) . $plain;
		}
		if ( 0 !== strpos( $plain, $base . '/' ) ) {
			return '';
		}
		$rel = rawurldecode( substr( $plain, strlen( $base ) + 1 ) );
		if ( false !== strpos( $rel, '..' ) ) {
			return '';
		}
		return wp_normalize_path( $uploads['basedir'] . '/' . $rel );
	}

	/**
	 * Image size resolver for add_dimensions (local uploads only, cached for a week).
	 *
	 * @param string $src Src.
	 * @return array|null [ w, h ]
	 */
	public static function image_size( $src ) {
		$path = self::local_upload_path( $src );
		if ( '' === $path || preg_match( '#\.svg$#i', $path ) ) {
			return null;
		}
		$key  = 'helix_speed_dim_' . md5( $path );
		$hit  = get_transient( $key );
		if ( is_array( $hit ) ) {
			return $hit[0] ? $hit : null;
		}
		if ( self::$lookups >= self::MAX_SIZE_LOOKUPS ) {
			return null;
		}
		++self::$lookups;
		$size = is_readable( $path ) ? wp_getimagesize( $path ) : false;
		$val  = $size ? array( (int) $size[0], (int) $size[1] ) : array( 0, 0 );
		set_transient( $key, $val, WEEK_IN_SECONDS );
		return $val[0] ? $val : null;
	}

	/**
	 * WebP URL for an image URL when Helix generated one, else ''.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function webp_url( $url ) {
		$path = self::local_upload_path( $url );
		if ( '' === $path ) {
			return '';
		}
		$webp = Images::webp_path( $path );
		if ( '' === $webp || ! file_exists( $webp ) ) {
			return '';
		}
		return Images::webp_url( $webp );
	}
}
