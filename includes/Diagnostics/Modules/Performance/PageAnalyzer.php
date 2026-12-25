<?php
/**
 * Front-end HTML analysis for the Performance module.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Performance;

defined( 'ABSPATH' ) || exit;

/**
 * Parses one HTML document into a compact, JSON-serialisable summary of the resources it
 * loads: scripts, stylesheets, images, iframes, fonts and the domains they come from.
 *
 * Regex based on purpose (no DOM extension required). Inline script bodies, comments,
 * <noscript> and <template> blocks are blanked out first (offsets preserved) so markup
 * inside them is not counted.
 */
final class PageAnalyzer {

	/**
	 * Maximum entries kept per list.
	 */
	const MAX_ITEMS = 150;

	/**
	 * Raster image extensions.
	 *
	 * @var string[]
	 */
	const RASTER = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'tif', 'tiff', 'jxl' );

	/**
	 * Modern image formats.
	 *
	 * @var string[]
	 */
	const MODERN = array( 'webp', 'avif', 'jxl' );

	/**
	 * Static file extensions local_file() may resolve (never PHP or configuration files).
	 *
	 * @var string[]
	 */
	const STATIC_EXT = array( 'css', 'js', 'mjs', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'jxl', 'svg', 'ico', 'bmp', 'tif', 'tiff', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'mp4', 'webm', 'ogg', 'ogv', 'mp3', 'wav', 'm4a', 'json', 'map' );

	/**
	 * Third-party host suffixes by purpose.
	 *
	 * @return array purpose => host suffixes.
	 */
	public static function purposes() {
		return array(
			'fonts'     => array( 'fonts.googleapis.com', 'fonts.gstatic.com', 'use.typekit.net', 'p.typekit.net', 'fonts.bunny.net', 'use.fontawesome.com', 'kit.fontawesome.com', 'ka-f.fontawesome.com', 'fast.fonts.net', 'cloud.typography.com', 'fonts.cdnfonts.com' ),
			'analytics' => array( 'google-analytics.com', 'googletagmanager.com', 'stats.wp.com', 'pixel.wp.com', 'hotjar.com', 'hotjar.io', 'plausible.io', 'segment.com', 'segment.io', 'clarity.ms', 'mxpnl.com', 'mixpanel.com', 'hs-analytics.net', 'hs-scripts.com', 'heapanalytics.com', 'cloudflareinsights.com', 'mc.yandex.ru', 'matomo.cloud', 'fullstory.com', 'newrelic.com', 'nr-data.net', 'quantserve.com', 'chartbeat.com', 'usefathom.com', 'simpleanalyticscdn.com', 'cdn.usefathom.com' ),
			'ads'       => array( 'googlesyndication.com', 'doubleclick.net', 'googleadservices.com', 'adservice.google.com', 'amazon-adsystem.com', 'connect.facebook.net', 'facebook.com/tr', 'snap.licdn.com', 'ads-twitter.com', 'analytics.tiktok.com', 'taboola.com', 'outbrain.com', 'criteo.com', 'criteo.net', 'adnxs.com', 'bing.com/bat', 'bat.bing.com', 'pinimg.com', 'adroll.com' ),
			'maps'      => array( 'maps.googleapis.com', 'maps.gstatic.com', 'maps.google.com', 'google.com/maps', 'api.mapbox.com', 'tile.openstreetmap.org', 'openstreetmap.org', 'api.tiles.mapbox.com', 'here.com', 'bing.com/maps' ),
			'video'     => array( 'youtube.com', 'youtube-nocookie.com', 'ytimg.com', 'youtu.be', 'vimeo.com', 'vimeocdn.com', 'wistia.com', 'wistia.net', 'videopress.com', 'video.wordpress.com', 'dailymotion.com', 'dmcdn.net', 'jwplayer.com', 'jwpcdn.com', 'brightcove.net', 'vidyard.com', 'loom.com' ),
			'apis'      => array( 'google.com/recaptcha', 'gstatic.com/recaptcha', 'recaptcha.net', 'hcaptcha.com', 'challenges.cloudflare.com', 'js.stripe.com', 'paypal.com', 'paypalobjects.com', 'apis.google.com', 'accounts.google.com', 'platform.twitter.com', 'platform.linkedin.com', 'widget.trustpilot.com', 'js.hsforms.net', 'calendly.com', 'intercom.io', 'intercomcdn.com', 'tawk.to', 'zdassets.com', 'crisp.chat', 'livechatinc.com', 's.w.org', 'cookiebot.com', 'cookielaw.org', 'onetrust.com', 'usercentrics.eu' ),
			'cdn'       => array( 'ajax.googleapis.com', 'cdnjs.cloudflare.com', 'cdn.jsdelivr.net', 'unpkg.com', 'code.jquery.com', 'stackpath.bootstrapcdn.com', 'maxcdn.bootstrapcdn.com', 'cdn.datatables.net', 'i0.wp.com', 'i1.wp.com', 'i2.wp.com', 'c0.wp.com', 'cloudfront.net', 'akamaihd.net', 'fastly.net', 'b-cdn.net', 'azureedge.net' ),
		);
	}

	/**
	 * Human labels of the purposes.
	 *
	 * @return array
	 */
	public static function purpose_labels() {
		return array(
			'fonts'     => __( 'Fonts', 'helix' ),
			'analytics' => __( 'Analytics', 'helix' ),
			'ads'       => __( 'Advertising & tracking', 'helix' ),
			'maps'      => __( 'Maps', 'helix' ),
			'video'     => __( 'Video', 'helix' ),
			'apis'      => __( 'APIs & widgets', 'helix' ),
			'cdn'       => __( 'Public CDNs', 'helix' ),
			'other'     => __( 'Other', 'helix' ),
		);
	}

	/**
	 * Classify a third-party host (and path) by purpose.
	 *
	 * @param string $host Host.
	 * @param string $path Path.
	 * @return string
	 */
	public static function purpose( $host, $path = '' ) {
		$host = strtolower( (string) $host );
		$full = $host . (string) $path;
		foreach ( self::purposes() as $purpose => $suffixes ) {
			foreach ( $suffixes as $suffix ) {
				if ( false !== strpos( $suffix, '/' ) ) {
					// Host + path prefix (e.g. google.com/maps).
					$parts = explode( '/', $suffix, 2 );
					if ( self::host_matches( $host, $parts[0] ) && 0 === strpos( strtolower( (string) $path ), '/' . $parts[1] ) ) {
						return $purpose;
					}
					if ( 0 === strpos( $full, $suffix ) ) {
						return $purpose;
					}
					continue;
				}
				if ( self::host_matches( $host, $suffix ) ) {
					return $purpose;
				}
			}
		}
		return 'other';
	}

	/**
	 * Whether a host equals a suffix or is a subdomain of it.
	 *
	 * @param string $host   Host.
	 * @param string $suffix Suffix.
	 * @return bool
	 */
	public static function host_matches( $host, $suffix ) {
		$host   = strtolower( rtrim( (string) $host, '.' ) );
		$suffix = strtolower( (string) $suffix );
		if ( $host === $suffix ) {
			return true;
		}
		$len = strlen( $suffix ) + 1;
		return strlen( $host ) > $len && substr( $host, -$len ) === '.' . $suffix;
	}

	/**
	 * Hosts considered first-party (this site).
	 *
	 * @return string[]
	 */
	public static function own_hosts() {
		$hosts = array();
		foreach ( array( home_url( '/' ), site_url( '/' ), content_url( '/' ) ) as $url ) {
			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( '' !== $host ) {
				$hosts[] = $host;
				$hosts[] = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host;
			}
		}
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['baseurl'] ) ) {
			$host = strtolower( (string) wp_parse_url( $uploads['baseurl'], PHP_URL_HOST ) );
			if ( '' !== $host ) {
				$hosts[] = $host;
			}
		}
		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Whether a host belongs to this site (same host or a subdomain of it, e.g. a CDN subdomain).
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	public static function is_own_host( $host ) {
		$host = strtolower( (string) $host );
		if ( '' === $host ) {
			return true;
		}
		foreach ( self::own_hosts() as $own ) {
			$base = 0 === strpos( $own, 'www.' ) ? substr( $own, 4 ) : $own;
			if ( $host === $own || self::host_matches( $host, $base ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Analyse an HTML document.
	 *
	 * @param string $html     HTML.
	 * @param string $base_url URL the HTML was fetched from.
	 * @return array
	 */
	public static function analyze( $html, $base_url ) {
		$html  = (string) $html;
		$clean = $html;
		$out   = array(
			'html_bytes'          => strlen( $html ),
			'head_found'          => false,
			'scripts'             => array(),
			'inline_scripts'      => 0,
			'inline_scripts_head' => 0,
			'inline_script_bytes' => 0,
			'styles'              => array(),
			'inline_styles'       => 0,
			'inline_style_bytes'  => 0,
			'images'              => array(),
			'image_formats'       => array(),
			'iframes'             => array(),
			'media'               => 0,
			'google_fonts'        => array(),
			'font_faces'          => array(
				'total'           => 0,
				'without_display' => 0,
			),
			'font_preloads'       => array(),
			'hints'               => array(),
			'resources'           => array(),
			'truncated'           => false,
		);

		$inline_styles = array();

		// Inline script bodies: count, then blank them (offsets preserved).
		$tmp = preg_replace_callback(
			'#(<script\b[^>]*>)(.*?)(</script\s*>)#is',
			static function ( $m ) use ( &$out ) {
				if ( ! preg_match( '/\ssrc\s*=/i', $m[1] ) && '' !== trim( $m[2] ) ) {
					++$out['inline_scripts'];
					$out['inline_script_bytes'] += strlen( $m[2] );
				}
				return $m[1] . str_repeat( ' ', strlen( $m[2] ) ) . $m[3];
			},
			$clean
		);
		if ( is_string( $tmp ) ) {
			$clean = $tmp;
		}
		// Inline <style> blocks: keep their CSS for font checks, then blank them.
		$tmp = preg_replace_callback(
			'#(<style\b[^>]*>)(.*?)(</style\s*>)#is',
			static function ( $m ) use ( &$out, &$inline_styles ) {
				if ( '' !== trim( $m[2] ) ) {
					++$out['inline_styles'];
					$out['inline_style_bytes'] += strlen( $m[2] );
					$inline_styles[]            = $m[2];
				}
				return $m[1] . str_repeat( ' ', strlen( $m[2] ) ) . $m[3];
			},
			$clean
		);
		if ( is_string( $tmp ) ) {
			$clean = $tmp;
		}
		foreach ( array( '#<!--.*?-->#s', '#<noscript\b.*?</noscript\s*>#is', '#<template\b.*?</template\s*>#is' ) as $regex ) {
			$tmp = preg_replace_callback(
				$regex,
				static function ( $m ) {
					return str_repeat( ' ', strlen( $m[0] ) );
				},
				$clean
			);
			if ( is_string( $tmp ) ) {
				$clean = $tmp;
			}
		}

		$head_end = stripos( $clean, '</head>' );
		if ( false === $head_end ) {
			$head_end = stripos( $clean, '<body' );
		}
		$out['head_found'] = false !== $head_end;
		$head_end          = false === $head_end ? 0 : (int) $head_end;

		// Inline scripts in <head>.
		if ( $head_end > 0 && preg_match_all( '#<script\b([^>]*)>#i', substr( $clean, 0, $head_end ), $m ) ) {
			foreach ( $m[1] as $attrs ) {
				if ( ! preg_match( '/\ssrc\s*=/i', ' ' . $attrs ) ) {
					++$out['inline_scripts_head'];
				}
			}
		}

		// Picture sources (format of the best candidate per <picture>).
		$picture_ranges = array();
		if ( preg_match_all( '#<picture\b.*?</picture\s*>#is', $clean, $pm, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $pm[0] as $match ) {
				$types = array();
				if ( preg_match_all( '#<source\b([^>]*)>#i', $match[0], $sm ) ) {
					foreach ( $sm[1] as $attrs ) {
						$a = self::attributes( $attrs );
						if ( ! empty( $a['type'] ) ) {
							$types[] = strtolower( str_replace( 'image/', '', $a['type'] ) );
						} elseif ( ! empty( $a['srcset'] ) ) {
							$first   = preg_split( '/\s+/', trim( (string) strtok( $a['srcset'], ',' ) ) );
							$types[] = self::extension( self::absolute( $first[0], $base_url ) );
						}
					}
				}
				$picture_ranges[] = array( $match[1], $match[1] + strlen( $match[0] ), array_values( array_unique( $types ) ) );
			}
		}

		if ( preg_match_all( '#<(script|link|img|iframe|video|audio|source|embed)\b([^>]*)>#i', $clean, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $tags as $tag ) {
				$name    = strtolower( $tag[1][0] );
				$offset  = (int) $tag[0][1];
				$in_head = $offset < $head_end;
				$a       = self::attributes( $tag[2][0] );

				switch ( $name ) {
					case 'script':
						if ( empty( $a['src'] ) ) {
							break;
						}
						$url  = self::absolute( $a['src'], $base_url );
						$type = isset( $a['type'] ) ? strtolower( trim( $a['type'] ) ) : '';
						if ( '' === $url || ! self::is_js_type( $type ) ) {
							break;
						}
						$module   = 'module' === $type;
						$async    = array_key_exists( 'async', $a );
						$defer    = array_key_exists( 'defer', $a );
						$nomodule = array_key_exists( 'nomodule', $a );
						self::push(
							$out,
							'scripts',
							array(
								'url'      => $url,
								'host'     => self::host( $url ),
								'id'       => isset( $a['id'] ) ? (string) $a['id'] : '',
								'in_head'  => $in_head,
								'async'    => $async,
								'defer'    => $defer,
								'module'   => $module,
								'blocking' => $in_head && ! $async && ! $defer && ! $module && ! $nomodule,
							)
						);
						self::resource( $out, $url, 'script' );
						break;

					case 'link':
						$rel  = isset( $a['rel'] ) ? strtolower( $a['rel'] ) : '';
						$href = isset( $a['href'] ) ? self::absolute( $a['href'], $base_url ) : '';
						if ( '' === $href ) {
							break;
						}
						if ( preg_match( '/(?:^|\s)stylesheet(?:\s|$)/', $rel ) ) {
							self::push(
								$out,
								'styles',
								array(
									'url'     => $href,
									'host'    => self::host( $href ),
									'id'      => isset( $a['id'] ) ? (string) $a['id'] : '',
									'media'   => isset( $a['media'] ) ? (string) $a['media'] : 'all',
									'in_head' => $in_head,
								)
							);
							self::resource( $out, $href, 'style' );
							if ( 'fonts.googleapis.com' === self::host( $href ) ) {
								$out['google_fonts'][] = array(
									'url'     => $href,
									'display' => self::query_arg( $href, 'display' ),
								);
							}
						} elseif ( preg_match( '/(?:^|\s)preload(?:\s|$)/', $rel ) ) {
							$as = isset( $a['as'] ) ? strtolower( $a['as'] ) : '';
							if ( 'font' === $as ) {
								$out['font_preloads'][] = $href;
							}
							if ( 'style' === $as && 'fonts.googleapis.com' === self::host( $href ) ) {
								$out['google_fonts'][] = array(
									'url'     => $href,
									'display' => self::query_arg( $href, 'display' ),
								);
							}
							self::resource( $out, $href, '' !== $as ? $as : 'preload' );
						} elseif ( preg_match( '/(?:^|\s)(preconnect|dns-prefetch)(?:\s|$)/', $rel, $hm ) ) {
							$out['hints'][] = array(
								'rel'  => $hm[1],
								'host' => self::host( $href ),
							);
						}
						break;

					case 'img':
						$src = '';
						foreach ( array( 'src', 'data-src', 'data-lazy-src', 'data-original' ) as $attr ) {
							if ( ! empty( $a[ $attr ] ) && 0 !== stripos( trim( $a[ $attr ] ), 'data:' ) ) {
								$src = self::absolute( $a[ $attr ], $base_url );
								if ( '' !== $src ) {
									break;
								}
							}
						}
						if ( '' === $src ) {
							break;
						}
						$ext    = self::extension( $src );
						$format = $ext;
						foreach ( $picture_ranges as $range ) {
							if ( $offset > $range[0] && $offset < $range[1] ) {
								foreach ( array( 'avif', 'jxl', 'webp' ) as $modern ) {
									if ( in_array( $modern, $range[2], true ) ) {
										$format = $modern;
										break 2;
									}
								}
							}
						}
						$width  = isset( $a['width'] ) ? trim( (string) $a['width'] ) : '';
						$height = isset( $a['height'] ) ? trim( (string) $a['height'] ) : '';
						self::push(
							$out,
							'images',
							array(
								'url'      => $src,
								'host'     => self::host( $src ),
								'ext'      => $ext,
								'format'   => $format,
								'has_dims' => '' !== $width && '' !== $height,
								'lazy'     => isset( $a['loading'] ) && 'lazy' === strtolower( $a['loading'] ),
								'srcset'   => ! empty( $a['srcset'] ) || ! empty( $a['data-srcset'] ),
							)
						);
						$key = '' !== $format ? $format : 'unknown';
						if ( ! isset( $out['image_formats'][ $key ] ) ) {
							$out['image_formats'][ $key ] = 0;
						}
						++$out['image_formats'][ $key ];
						self::resource( $out, $src, 'image' );
						break;

					case 'iframe':
						$src = '';
						foreach ( array( 'src', 'data-src', 'data-lazy-src' ) as $attr ) {
							if ( ! empty( $a[ $attr ] ) ) {
								$src = self::absolute( $a[ $attr ], $base_url );
								if ( '' !== $src ) {
									break;
								}
							}
						}
						if ( '' === $src ) {
							break;
						}
						$host = self::host( $src );
						self::push(
							$out,
							'iframes',
							array(
								'url'     => $src,
								'host'    => $host,
								'lazy'    => ( isset( $a['loading'] ) && 'lazy' === strtolower( $a['loading'] ) ) || empty( $a['src'] ),
								'purpose' => self::is_own_host( $host ) ? 'self' : self::purpose( $host, (string) wp_parse_url( $src, PHP_URL_PATH ) ),
							)
						);
						self::resource( $out, $src, 'iframe' );
						break;

					case 'video':
					case 'audio':
					case 'embed':
						++$out['media'];
						if ( ! empty( $a['src'] ) ) {
							$src = self::absolute( $a['src'], $base_url );
							if ( '' !== $src ) {
								self::resource( $out, $src, 'media' );
							}
						}
						if ( 'video' === $name && ! empty( $a['poster'] ) ) {
							$poster = self::absolute( $a['poster'], $base_url );
							if ( '' !== $poster ) {
								self::resource( $out, $poster, 'image' );
							}
						}
						break;

					case 'source':
						$src = ! empty( $a['src'] ) ? $a['src'] : '';
						if ( '' === $src && ! empty( $a['srcset'] ) ) {
							$first = preg_split( '/\s+/', trim( (string) strtok( $a['srcset'], ',' ) ) );
							$src   = $first[0];
						}
						$src = '' !== $src ? self::absolute( $src, $base_url ) : '';
						if ( '' !== $src ) {
							self::resource( $out, $src, ! empty( $a['srcset'] ) ? 'image' : 'media' );
						}
						break;
				}
			}
		}

		// Font loading inside inline <style> blocks.
		foreach ( $inline_styles as $css ) {
			$fonts                                 = self::font_faces( $css );
			$out['font_faces']['total']           += $fonts['total'];
			$out['font_faces']['without_display'] += $fonts['without_display'];
			foreach ( self::css_imports( $css, $base_url ) as $import ) {
				if ( 'fonts.googleapis.com' === self::host( $import ) ) {
					$out['google_fonts'][] = array(
						'url'     => $import,
						'display' => self::query_arg( $import, 'display' ),
					);
				}
				self::resource( $out, $import, 'style' );
			}
		}

		$out['resources'] = array_slice( $out['resources'], 0, 400 );
		return $out;
	}

	/**
	 * Count @font-face rules and those without font-display.
	 *
	 * @param string $css CSS.
	 * @return array total, without_display, families.
	 */
	public static function font_faces( $css ) {
		$out = array(
			'total'           => 0,
			'without_display' => 0,
			'families'        => array(),
		);
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', (string) $css );
		if ( preg_match_all( '#@font-face\s*\{([^}]*)\}#i', $css, $m ) ) {
			foreach ( $m[1] as $body ) {
				++$out['total'];
				if ( ! preg_match( '/font-display\s*:/i', $body ) ) {
					++$out['without_display'];
					if ( preg_match( '/font-family\s*:\s*([^;]+)/i', $body, $fm ) ) {
						$family = trim( $fm[1], " \t\n\r\"'" );
						if ( '' !== $family && count( $out['families'] ) < 10 && ! in_array( $family, $out['families'], true ) ) {
							$out['families'][] = $family;
						}
					}
				}
			}
		}
		return $out;
	}

	/**
	 * URLs imported with @import in CSS.
	 *
	 * @param string $css      CSS.
	 * @param string $base_url Base URL.
	 * @return string[]
	 */
	public static function css_imports( $css, $base_url ) {
		$out = array();
		if ( preg_match_all( '#@import\s+(?:url\(\s*)?[\'"]?([^\'")\s;]+)#i', (string) $css, $m ) ) {
			foreach ( $m[1] as $url ) {
				$abs = self::absolute( $url, $base_url );
				if ( '' !== $abs ) {
					$out[] = $abs;
				}
			}
		}
		return $out;
	}

	/**
	 * Parse tag attributes.
	 *
	 * @param string $attrs Attribute string.
	 * @return array Lowercase name => decoded value ('' for boolean attributes).
	 */
	public static function attributes( $attrs ) {
		$out = array();
		if ( preg_match_all( '/([a-zA-Z_:@][-a-zA-Z0-9_:.@]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/', (string) $attrs, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $match ) {
				$name = strtolower( $match[1] );
				if ( isset( $out[ $name ] ) ) {
					continue;
				}
				$value = '';
				if ( isset( $match[2] ) && '' !== $match[2] ) {
					$value = $match[2];
				} elseif ( isset( $match[3] ) && '' !== $match[3] ) {
					$value = $match[3];
				} elseif ( isset( $match[4] ) ) {
					$value = $match[4];
				}
				$out[ $name ] = html_entity_decode( $value, ENT_QUOTES, 'UTF-8' );
			}
		}
		return $out;
	}

	/**
	 * Make a URL absolute (http/https only; '' for data:, javascript:, blob: …).
	 *
	 * @param string $url  URL.
	 * @param string $base Base URL.
	 * @return string
	 */
	public static function absolute( $url, $base ) {
		$url = trim( html_entity_decode( (string) $url, ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $url || '#' === $url[0] || false !== strpos( $url, '{{' ) ) {
			return '';
		}
		if ( preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $url, $m ) ) {
			return in_array( strtolower( $m[1] ), array( 'http', 'https' ), true ) ? $url : '';
		}
		$b      = wp_parse_url( (string) $base );
		$scheme = isset( $b['scheme'] ) ? $b['scheme'] : 'http';
		if ( 0 === strpos( $url, '//' ) ) {
			return $scheme . ':' . $url;
		}
		if ( empty( $b['host'] ) ) {
			return '';
		}
		$origin = $scheme . '://' . $b['host'] . ( isset( $b['port'] ) ? ':' . $b['port'] : '' );
		if ( '/' === $url[0] ) {
			return $origin . $url;
		}
		$path = isset( $b['path'] ) ? $b['path'] : '/';
		$dir  = substr( $path, 0, (int) strrpos( $path, '/' ) + 1 );
		return $origin . ( '' === $dir ? '/' : $dir ) . $url;
	}

	/**
	 * Lowercase host of a URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function host( $url ) {
		return strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
	}

	/**
	 * Lowercase file extension of a URL path.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function extension( $url ) {
		$path = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		$ext  = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		return preg_match( '/^[a-z0-9]{1,5}$/', $ext ) ? $ext : '';
	}

	/**
	 * A query argument of a URL ('' when absent).
	 *
	 * @param string $url URL.
	 * @param string $arg Argument.
	 * @return string
	 */
	public static function query_arg( $url, $arg ) {
		$query = (string) wp_parse_url( (string) $url, PHP_URL_QUERY );
		if ( '' === $query ) {
			return '';
		}
		$vars = array();
		wp_parse_str( $query, $vars );
		return isset( $vars[ $arg ] ) && is_string( $vars[ $arg ] ) ? $vars[ $arg ] : '';
	}

	/**
	 * Resolve a URL of this site to a static file (CSS, JS, image, font, media) on disk
	 * inside the WordPress installation.
	 *
	 * @param string $url URL.
	 * @return string Absolute real path or '' when not a local file.
	 */
	public static function local_file( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( empty( $parts['host'] ) || empty( $parts['path'] ) || ! self::is_own_host( $parts['host'] ) ) {
			return '';
		}
		$path = rawurldecode( (string) $parts['path'] );
		if ( ! in_array( strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) ), self::STATIC_EXT, true ) ) {
			return '';
		}
		if ( false !== strpos( $path, "\0" ) || preg_match( '#(^|/)\.\.(/|$)#', str_replace( '\\', '/', $path ) ) ) {
			return '';
		}
		$map     = array();
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['baseurl'] ) && ! empty( $uploads['basedir'] ) ) {
			$map[] = array( $uploads['baseurl'], $uploads['basedir'] );
		}
		$map[] = array( plugins_url(), WP_PLUGIN_DIR );
		$map[] = array( content_url(), WP_CONTENT_DIR );
		$map[] = array( includes_url(), ABSPATH . WPINC );
		$map[] = array( site_url( '/' ), ABSPATH );

		foreach ( $map as $pair ) {
			$prefix = rtrim( (string) wp_parse_url( $pair[0], PHP_URL_PATH ), '/' ) . '/';
			if ( 0 !== strpos( $path, $prefix ) ) {
				continue;
			}
			$file = rtrim( str_replace( '\\', '/', (string) $pair[1] ), '/' ) . '/' . substr( $path, strlen( $prefix ) );
			$real = realpath( $file );
			if ( false === $real || ! is_file( $real ) ) {
				return '';
			}
			$real_n = str_replace( '\\', '/', $real );
			foreach ( array( ABSPATH, WP_CONTENT_DIR ) as $root ) {
				$root_real = realpath( $root );
				if ( false !== $root_real && 0 === stripos( $real_n, rtrim( str_replace( '\\', '/', $root_real ), '/' ) . '/' ) ) {
					return $real;
				}
			}
			return '';
		}
		return '';
	}

	/**
	 * Whether a script type attribute denotes executable JavaScript.
	 *
	 * @param string $type Type attribute (lowercase).
	 * @return bool
	 */
	private static function is_js_type( $type ) {
		if ( '' === $type || 'module' === $type ) {
			return true;
		}
		return in_array( $type, array( 'text/javascript', 'application/javascript', 'application/x-javascript', 'text/ecmascript', 'application/ecmascript', 'text/jscript' ), true );
	}

	/**
	 * Append an item to a capped list.
	 *
	 * @param array  $out  Output (by reference).
	 * @param string $list List key.
	 * @param array  $item Item.
	 * @return void
	 */
	private static function push( array &$out, $list, array $item ) {
		if ( count( $out[ $list ] ) >= self::MAX_ITEMS ) {
			$out['truncated'] = true;
			return;
		}
		$out[ $list ][] = $item;
	}

	/**
	 * Record a requested resource (for domain statistics).
	 *
	 * @param array  $out  Output (by reference).
	 * @param string $url  URL.
	 * @param string $kind Kind.
	 * @return void
	 */
	private static function resource( array &$out, $url, $kind ) {
		$out['resources'][] = array(
			'host' => self::host( $url ),
			'path' => substr( (string) wp_parse_url( $url, PHP_URL_PATH ), 0, 120 ),
			'kind' => $kind,
		);
	}
}
