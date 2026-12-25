<?php
/**
 * Front-end HTML asset parsing and library identification.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Plugins;

use Helix\Helpers\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Parses <script src> and <link rel=stylesheet> tags of a page and identifies
 * well-known front-end libraries by file name.
 */
final class AssetScanner {

	/**
	 * Known libraries: key => [ label, basename regex, singleton ].
	 *
	 * "Singleton" libraries break or misbehave when loaded twice (global state).
	 *
	 * @return array
	 */
	public static function libraries() {
		$v = '(?:[.\-@]?v?\d+(?:\.\d+)*)?';
		return array(
			'jquery'          => array( 'jQuery', '/^jquery' . $v . '(?:\.slim)?(?:\.min)?\.js$/', true ),
			'jquery-migrate'  => array( 'jQuery Migrate', '/^jquery-migrate' . $v . '(?:\.min)?\.js$/', true ),
			'jquery-ui'       => array( 'jQuery UI', '/^jquery-ui' . $v . '(?:\.custom)?(?:\.min)?\.(?:js|css)$/', true ),
			'swiper'          => array( 'Swiper', '/^swiper(?:-bundle)?' . $v . '(?:\.min)?\.(?:js|css)$/', false ),
			'slick'           => array( 'Slick carousel', '/^slick' . $v . '(?:\.min)?\.(?:js|css)$/', false ),
			'owl-carousel'    => array( 'Owl Carousel', '/^owl\.carousel' . $v . '(?:\.min)?\.(?:js|css)$/', false ),
			'select2'         => array( 'Select2', '/^select2(?:\.full)?' . $v . '(?:\.min)?\.(?:js|css)$/', false ),
			'selectwoo'       => array( 'SelectWoo', '/^selectwoo(?:\.full)?' . $v . '(?:\.min)?\.(?:js|css)$/', false ),
			'fontawesome'     => array( 'Font Awesome', '/^(?:font-?awesome|fontawesome-all)' . $v . '(?:\.min)?\.css$/', false ),
			'bootstrap'       => array( 'Bootstrap', '/^bootstrap(?:\.bundle)?' . $v . '(?:\.min)?\.(?:js|css)$/', false ),
			'gsap'            => array( 'GSAP', '/^(?:gsap|tweenmax|tweenlite)' . $v . '(?:\.min)?\.js$/', true ),
			'scrolltrigger'   => array( 'GSAP ScrollTrigger', '/^scrolltrigger' . $v . '(?:\.min)?\.js$/', true ),
			'lodash'          => array( 'Lodash', '/^lodash(?:\.core)?' . $v . '(?:\.min)?\.js$/', true ),
			'underscore'      => array( 'Underscore', '/^underscore' . $v . '(?:\.min)?\.js$/', true ),
			'moment'          => array( 'Moment.js', '/^moment(?:-with-locales)?' . $v . '(?:\.min)?\.js$/', true ),
			'chartjs'         => array( 'Chart.js', '/^chart(?:\.umd|\.bundle)?' . $v . '(?:\.min)?\.js$/', false ),
			'isotope'         => array( 'Isotope', '/^isotope(?:\.pkgd)?' . $v . '(?:\.min)?\.js$/', false ),
			'magnific-popup'  => array( 'Magnific Popup', '/^(?:jquery\.)?magnific-popup' . $v . '(?:\.min)?\.(?:js|css)$/', false ),
			'fancybox'        => array( 'Fancybox', '/^(?:jquery\.)?fancybox(?:\.umd)?' . $v . '(?:\.min)?\.(?:js|css)$/', false ),
			'aos'             => array( 'AOS (Animate On Scroll)', '/^aos' . $v . '(?:\.min)?\.(?:js|css)$/', false ),
			'animate-css'     => array( 'Animate.css', '/^animate' . $v . '(?:\.min)?\.css$/', false ),
			'lenis'           => array( 'Lenis', '/^lenis' . $v . '(?:\.min)?\.js$/', true ),
			'waypoints'       => array( 'Waypoints', '/^(?:jquery\.)?waypoints' . $v . '(?:\.min)?\.js$/', false ),
			'vue'             => array( 'Vue', '/^vue(?:\.global|\.runtime)?(?:\.prod)?' . $v . '(?:\.min)?\.js$/', true ),
			'react'           => array( 'React', '/^react(?:\.production)?' . $v . '(?:\.min)?\.js$/', true ),
			'react-dom'       => array( 'ReactDOM', '/^react-dom(?:\.production)?' . $v . '(?:\.min)?\.js$/', true ),
			'alpine'          => array( 'Alpine.js', '/^alpine(?:js)?' . $v . '(?:\.min)?\.js$/', true ),
			'google-maps'     => array( 'Google Maps JavaScript API', '', true ),
			'recaptcha'       => array( 'Google reCAPTCHA', '', true ),
			'fontawesome-kit' => array( 'Font Awesome kit', '', false ),
		);
	}

	/**
	 * Parse scripts and stylesheets of an HTML document.
	 *
	 * @param string $html HTML.
	 * @return array List of [ kind script|style, url (absolute), raw, id ].
	 */
	public static function parse( $html ) {
		$html = self::strip_inert( (string) $html );
		$out  = array();
		if ( preg_match_all( '#<script\b([^>]*)>#i', $html, $m ) ) {
			foreach ( $m[1] as $attrs ) {
				$a = self::attributes( $attrs );
				if ( empty( $a['src'] ) ) {
					continue;
				}
				$out[] = array(
					'kind' => 'script',
					'url'  => self::absolute( $a['src'] ),
					'raw'  => $a['src'],
					'id'   => isset( $a['id'] ) ? $a['id'] : '',
				);
			}
		}
		if ( preg_match_all( '#<link\b([^>]*)>#i', $html, $m ) ) {
			foreach ( $m[1] as $attrs ) {
				$a   = self::attributes( $attrs );
				$rel = isset( $a['rel'] ) ? strtolower( $a['rel'] ) : '';
				if ( empty( $a['href'] ) ) {
					continue;
				}
				$is_style = false !== strpos( $rel, 'stylesheet' )
					|| ( false !== strpos( $rel, 'preload' ) && isset( $a['as'] ) && 'style' === strtolower( $a['as'] ) && isset( $a['onload'] ) );
				if ( ! $is_style ) {
					continue;
				}
				$out[] = array(
					'kind' => 'style',
					'url'  => self::absolute( $a['href'] ),
					'raw'  => $a['href'],
					'id'   => isset( $a['id'] ) ? $a['id'] : '',
				);
			}
		}
		return $out;
	}

	/**
	 * All asset URLs referenced by src/href/srcset of common asset tags.
	 *
	 * @param string $html HTML.
	 * @return array List of [ tag, url ].
	 */
	public static function referenced_urls( $html ) {
		$html = self::strip_inert( (string) $html, false );
		$out  = array();
		if ( preg_match_all( '#<(script|link|img|source|video|audio|iframe)\b([^>]*)>#i', $html, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $match ) {
				$tag = strtolower( $match[1] );
				$a   = self::attributes( $match[2] );
				if ( 'link' === $tag ) {
					$rel = isset( $a['rel'] ) ? strtolower( $a['rel'] ) : '';
					if ( ! preg_match( '/stylesheet|preload|icon|apple-touch-icon|manifest/', $rel ) ) {
						continue;
					}
				}
				foreach ( array( 'src', 'href', 'data-src', 'poster' ) as $attr ) {
					if ( ! empty( $a[ $attr ] ) && 0 !== strpos( $a[ $attr ], 'data:' ) ) {
						$out[] = array(
							'tag' => $tag,
							'url' => self::absolute( $a[ $attr ] ),
						);
					}
				}
				foreach ( array( 'srcset', 'data-srcset' ) as $attr ) {
					if ( empty( $a[ $attr ] ) ) {
						continue;
					}
					foreach ( explode( ',', $a[ $attr ] ) as $candidate ) {
						$parts = preg_split( '/\s+/', trim( $candidate ) );
						if ( ! empty( $parts[0] ) && 0 !== strpos( $parts[0], 'data:' ) ) {
							$out[] = array(
								'tag' => $tag,
								'url' => self::absolute( $parts[0] ),
							);
						}
					}
				}
			}
		}
		// url(...) inside inline style blocks/attributes.
		if ( preg_match_all( '#url\(\s*[\'"]?([^\'")]+)[\'"]?\s*\)#i', $html, $m ) ) {
			foreach ( $m[1] as $url ) {
				$url = trim( html_entity_decode( $url, ENT_QUOTES, 'UTF-8' ) );
				if ( '' !== $url && 0 !== strpos( $url, 'data:' ) && 0 !== strpos( $url, '#' ) && false === strpos( $url, '{{' ) ) {
					$out[] = array(
						'tag' => 'css',
						'url' => self::absolute( $url ),
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Identify a library from an asset URL.
	 *
	 * @param string $url  Absolute URL.
	 * @param string $kind script|style.
	 * @return array|null [ lib, label, singleton, version ].
	 */
	public static function identify( $url, $kind ) {
		$parts = wp_parse_url( $url );
		$host  = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$path  = isset( $parts['path'] ) ? rawurldecode( $parts['path'] ) : '';
		$query = array();
		if ( ! empty( $parts['query'] ) ) {
			wp_parse_str( $parts['query'], $query );
		}
		$libs = self::libraries();

		if ( 'script' === $kind && 'maps.googleapis.com' === $host && 0 === strpos( $path, '/maps/api/js' ) ) {
			return self::make_lib( 'google-maps', $libs['google-maps'], isset( $query['v'] ) ? (string) $query['v'] : '' );
		}
		if ( 'script' === $kind && in_array( $host, array( 'www.google.com', 'www.recaptcha.net', 'google.com', 'recaptcha.net' ), true ) && preg_match( '#^/recaptcha/(?:api|enterprise)\.js#', $path ) ) {
			$version = isset( $query['render'] ) && 'explicit' !== $query['render'] ? 'v3' : 'v2';
			return self::make_lib( 'recaptcha', $libs['recaptcha'], $version );
		}
		if ( 'script' === $kind && 'kit.fontawesome.com' === $host ) {
			return self::make_lib( 'fontawesome-kit', $libs['fontawesome-kit'], '' );
		}

		$base  = strtolower( basename( $path ) );
		$lpath = strtolower( $path );
		foreach ( $libs as $key => $lib ) {
			if ( '' === $lib[1] ) {
				continue;
			}
			$ext_ok = ( 'script' === $kind && '.js' === substr( $base, -3 ) ) || ( 'style' === $kind && '.css' === substr( $base, -4 ) );
			if ( ! $ext_ok ) {
				continue;
			}
			if ( preg_match( $lib[1], $base ) ) {
				return self::make_lib( $key, $lib, self::version_from( $path, $query, $host ) );
			}
		}
		// Font Awesome "all.min.css" style files live in a font-awesome folder.
		if ( 'style' === $kind && preg_match( '#font-?awesome[^/]*/(?:[^/]+/)*(?:css/)?all(?:\.min)?\.css$#', $lpath ) ) {
			return self::make_lib( 'fontawesome', $libs['fontawesome'], self::version_from( $path, $query, $host ) );
		}
		return null;
	}

	/**
	 * Build the identification array.
	 *
	 * @param string $key     Key.
	 * @param array  $lib     Library row.
	 * @param string $version Version.
	 * @return array
	 */
	private static function make_lib( $key, array $lib, $version ) {
		return array(
			'lib'       => $key,
			'label'     => $lib[0],
			'singleton' => (bool) $lib[2],
			'version'   => (string) $version,
		);
	}

	/**
	 * Explicit library version from the file name, path or (for core files) the ver query.
	 *
	 * @param string $path  URL path.
	 * @param array  $query Query vars.
	 * @param string $host  Host.
	 * @return string
	 */
	public static function version_from( $path, array $query, $host ) {
		$base = basename( $path );
		if ( preg_match( '/[.\-@]v?(\d+\.\d+(?:\.\d+)*)(?:\.slim)?(?:\.min)?\.(?:js|css)$/i', $base, $m ) ) {
			return $m[1];
		}
		$dirs = explode( '/', trim( dirname( $path ), '/' ) );
		foreach ( array_reverse( $dirs ) as $dir ) {
			if ( preg_match( '/^(?:[a-z\-.]+@)?v?(\d+\.\d+(?:\.\d+)*)$/i', $dir, $m ) ) {
				return $m[1];
			}
			if ( preg_match( '/@v?(\d+(?:\.\d+)*)$/', $dir, $m ) ) {
				return $m[1];
			}
		}
		// For files shipped by WordPress core the ver query is the library version.
		$includes = wp_parse_url( includes_url( '/' ), PHP_URL_PATH );
		if ( isset( $query['ver'] ) && $includes && 0 === strpos( $path, (string) $includes ) && self::is_own_host( $host ) ) {
			return (string) $query['ver'];
		}
		return '';
	}

	/**
	 * Who supplies an asset URL.
	 *
	 * @param string $url Absolute URL.
	 * @return array [ type plugin|theme|mu-plugin|core|uploads|external|other, slug, label, local_path (absolute or '') ].
	 */
	public static function source_of( $url ) {
		$parts = wp_parse_url( $url );
		$host  = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		if ( '' !== $host && ! self::is_own_host( $host ) ) {
			return array(
				'type'  => 'external',
				'slug'  => $host,
				'label' => $host,
				'path'  => '',
			);
		}
		$local = self::local_path( $url );
		if ( '' === $local ) {
			return array(
				'type'  => 'other',
				'slug'  => '',
				'label' => isset( $parts['path'] ) ? (string) $parts['path'] : $url,
				'path'  => '',
			);
		}
		$comp = Environment::component_for_path( $local );
		return array(
			'type'  => $comp['type'],
			'slug'  => $comp['slug'],
			'label' => ( 'core' === $comp['type'] ? 'WordPress core' : $comp['type'] . ':' . $comp['slug'] ),
			'path'  => $local,
		);
	}

	/**
	 * Map a same-site URL to an absolute local file path (no existence check).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function local_path( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' === $path ) {
			return '';
		}
		$path  = rawurldecode( $path );
		$roots = array(
			array( (string) wp_parse_url( content_url( '/' ), PHP_URL_PATH ), trailingslashit( WP_CONTENT_DIR ) ),
			array( (string) wp_parse_url( plugins_url( '/' ), PHP_URL_PATH ), trailingslashit( WP_PLUGIN_DIR ) ),
			array( (string) wp_parse_url( includes_url( '/' ), PHP_URL_PATH ), trailingslashit( ABSPATH . WPINC ) ),
			array( (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH ), trailingslashit( ABSPATH ) ),
		);
		if ( function_exists( 'get_theme_root_uri' ) ) {
			array_unshift( $roots, array( (string) wp_parse_url( trailingslashit( get_theme_root_uri() ), PHP_URL_PATH ), trailingslashit( get_theme_root() ) ) );
		}
		foreach ( $roots as $root ) {
			list( $url_prefix, $dir ) = $root;
			$url_prefix               = '/' . ltrim( trailingslashit( $url_prefix ), '/' );
			if ( 0 === strpos( $path, $url_prefix ) ) {
				$rest = substr( $path, strlen( $url_prefix ) );
				if ( false !== strpos( $rest, '..' ) ) {
					return '';
				}
				return $dir . $rest;
			}
		}
		return '';
	}

	/**
	 * Whether a host is this site.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function is_own_host( $host ) {
		$host = strtolower( (string) $host );
		if ( '' === $host ) {
			return true;
		}
		$own = array(
			strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ),
			strtolower( (string) wp_parse_url( content_url(), PHP_URL_HOST ) ),
		);
		return in_array( $host, $own, true );
	}

	/**
	 * URL without query/fragment, scheme-less, for duplicate comparison.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function normalise_url( $url ) {
		$url = (string) preg_replace( '/[?#].*$/', '', (string) $url );
		return strtolower( (string) preg_replace( '#^https?:#i', '', $url ) );
	}

	/**
	 * Turn a src/href into an absolute URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function absolute( $url ) {
		$url = trim( html_entity_decode( (string) $url, ENT_QUOTES, 'UTF-8' ) );
		if ( 0 === strpos( $url, '//' ) ) {
			return ( is_ssl() || 0 === strpos( home_url(), 'https' ) ? 'https:' : 'http:' ) . $url;
		}
		if ( preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $url ) ) {
			return $url;
		}
		$home = wp_parse_url( home_url( '/' ) );
		$base = ( isset( $home['scheme'] ) ? $home['scheme'] : 'http' ) . '://' . ( isset( $home['host'] ) ? $home['host'] : 'localhost' ) . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		if ( 0 === strpos( $url, '/' ) ) {
			return $base . $url;
		}
		return trailingslashit( home_url( '/' ) ) . ltrim( $url, './' );
	}

	/**
	 * Parse tag attributes.
	 *
	 * @param string $attrs Attribute string.
	 * @return array
	 */
	public static function attributes( $attrs ) {
		$out = array();
		if ( preg_match_all( '/([\w:\-]+)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>"\']+))/', (string) $attrs, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $match ) {
				$value = '';
				if ( isset( $match[5] ) && '' !== $match[5] ) {
					$value = $match[5];
				} elseif ( isset( $match[4] ) && '' !== $match[4] ) {
					$value = $match[4];
				} elseif ( isset( $match[3] ) ) {
					$value = $match[3];
				}
				$name = strtolower( $match[1] );
				if ( ! isset( $out[ $name ] ) ) {
					$out[ $name ] = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
				}
			}
		}
		return $out;
	}

	/**
	 * Remove comments, noscript and template blocks (and optionally inline script bodies).
	 *
	 * @param string $html     HTML.
	 * @param bool   $noscript Also strip <noscript> blocks.
	 * @return string
	 */
	private static function strip_inert( $html, $noscript = true ) {
		$html = (string) preg_replace( '/<!--.*?-->/s', '', $html );
		$html = (string) preg_replace( '#<template\b[^>]*>.*?</template>#is', '', $html );
		if ( $noscript ) {
			$html = (string) preg_replace( '#<noscript\b[^>]*>.*?</noscript>#is', '', $html );
		}
		// Inline script bodies can contain markup-like strings; keep only the opening tags.
		$html = (string) preg_replace( '#(<script\b[^>]*>).*?</script>#is', '$1</script>', $html );
		return $html;
	}
}
