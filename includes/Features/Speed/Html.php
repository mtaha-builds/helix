<?php
/**
 * Pure HTML rewriting helpers (no WordPress state; unit-tested in isolation).
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

defined( 'ABSPATH' ) || exit;

/**
 * Each method takes HTML and returns HTML. Inputs are the page's own markup; outputs only add
 * or rename attributes, wrap images in <picture>, or swap hostnames, so a mistake can never
 * inject content.
 */
final class Html {

	/**
	 * Script types that are JavaScript (others such as JSON-LD and templates are left alone).
	 */
	const JS_TYPES = array( '', 'text/javascript', 'application/javascript', 'module', 'text/ecmascript', 'application/ecmascript' );

	/**
	 * Read an attribute from a tag.
	 *
	 * @param string $tag  Tag HTML.
	 * @param string $name Attribute.
	 * @return string|null
	 */
	public static function attr( $tag, $name ) {
		if ( preg_match( '#\s' . preg_quote( $name, '#' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', $tag, $m ) ) {
			if ( isset( $m[3] ) && '' !== $m[3] ) {
				return $m[3];
			}
			return isset( $m[2] ) && '' !== $m[2] ? $m[2] : $m[1];
		}
		if ( preg_match( '#\s' . preg_quote( $name, '#' ) . '(?=[\s/>])#i', $tag ) ) {
			return '';
		}
		return null;
	}

	/**
	 * Add attributes right after the tag name.
	 *
	 * @param string $tag   Tag.
	 * @param string $attrs Attribute string (already escaped), e.g. ' defer'.
	 * @return string
	 */
	public static function add_attrs( $tag, $attrs ) {
		return (string) preg_replace( '#^<([a-z0-9]+)#i', '<$1' . $attrs, $tag, 1 );
	}

	/**
	 * Remove one attribute.
	 *
	 * @param string $tag  Tag.
	 * @param string $name Attribute.
	 * @return string
	 */
	public static function remove_attr( $tag, $name ) {
		return (string) preg_replace( '#\s' . preg_quote( $name, '#' ) . '(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?(?=[\s/>])#i', '', $tag );
	}

	/**
	 * Protect regions we must never touch (comments, noscript, textarea, pre, existing picture,
	 * and JSON / template scripts when $scripts is false). Returns [ html, map ].
	 *
	 * @param string $html    HTML.
	 * @param array  $tags    Tags to protect.
	 * @return array
	 */
	public static function protect( $html, array $tags ) {
		static $seq = 0;
		$map = array();
		$re  = '#<!--(?!\s*\[if).*?-->|' . implode(
			'|',
			array_map(
				static function ( $t ) {
					return '<' . $t . '\b[^>]*>.*?</' . $t . '>';
				},
				$tags
			)
		) . '#is';
		$html = (string) preg_replace_callback(
			$re,
			static function ( $m ) use ( &$map, &$seq ) {
				$key         = '<!--hlx-p' . ( $seq++ ) . '-->';
				$map[ $key ] = $m[0];
				return $key;
			},
			$html
		);
		return array( $html, $map );
	}

	/**
	 * Undo protect().
	 *
	 * @param string $html HTML.
	 * @param array  $map  Map.
	 * @return string
	 */
	public static function restore( $html, array $map ) {
		return $map ? strtr( $html, $map ) : $html;
	}

	/**
	 * Whether a script tag is executable JavaScript.
	 *
	 * @param string $open Opening tag.
	 * @return bool
	 */
	public static function is_js( $open ) {
		$type = self::attr( $open, 'type' );
		return in_array( strtolower( trim( (string) $type ) ), self::JS_TYPES, true );
	}

	/**
	 * Add defer to external scripts (not async/defer/module, not excluded).
	 *
	 * @param string   $html          HTML.
	 * @param string[] $exclude       Patterns matched against src and id.
	 * @param bool     $defer_jquery  Also defer jQuery core.
	 * @return string
	 */
	public static function defer( $html, array $exclude, $defer_jquery = false ) {
		return (string) preg_replace_callback(
			'#<script\b[^>]*>#i',
			static function ( $m ) use ( $exclude, $defer_jquery ) {
				$tag = $m[0];
				$src = self::attr( $tag, 'src' );
				if ( null === $src || '' === $src || ! self::is_js( $tag ) ) {
					return $tag;
				}
				if ( null !== self::attr( $tag, 'defer' ) || null !== self::attr( $tag, 'async' ) || 'module' === strtolower( (string) self::attr( $tag, 'type' ) ) || null !== self::attr( $tag, 'data-helix-nodefer' ) || null !== self::attr( $tag, 'data-cfasync' ) ) {
					return $tag;
				}
				if ( ! $defer_jquery && preg_match( '#/jquery(?:-migrate)?(?:\.min)?\.js#i', $src ) ) {
					return $tag;
				}
				if ( Opt::matches( $src . ' ' . (string) self::attr( $tag, 'id' ), $exclude ) ) {
					return $tag;
				}
				return self::add_attrs( $tag, ' defer' );
			},
			$html
		);
	}

	/**
	 * Delay scripts until the first interaction: type is renamed so the browser skips them and
	 * a tiny loader runs them in their original order on the first input (or after a timeout).
	 *
	 * @param string   $html    HTML.
	 * @param string[] $exclude Patterns matched against src, id and inline code.
	 * @param int      $count   Number of delayed scripts (out).
	 * @return string
	 */
	public static function delay( $html, array $exclude, &$count = 0 ) {
		$count = 0;
		$html  = (string) preg_replace_callback(
			'#(<script\b[^>]*>)(.*?)</script>#is',
			static function ( $m ) use ( $exclude, &$count ) {
				$open = $m[1];
				$body = $m[2];
				if ( ! self::is_js( $open ) || null !== self::attr( $open, 'data-helix-nodelay' ) || null !== self::attr( $open, 'nomodule' ) ) {
					return $m[0];
				}
				$src = (string) self::attr( $open, 'src' );
				$id  = (string) self::attr( $open, 'id' );
				if ( 0 === strpos( $id, 'helix-speed-' ) ) {
					return $m[0];
				}
				if ( Opt::matches( $src . ' ' . $id . ' ' . substr( $body, 0, 2000 ), $exclude ) ) {
					return $m[0];
				}
				$type = strtolower( trim( (string) self::attr( $open, 'type' ) ) );
				$new  = self::remove_attr( $open, 'type' );
				$new  = self::add_attrs( $new, ' type="helix/delay"' . ( 'module' === $type ? ' data-helix-type="module"' : '' ) );
				if ( '' !== $src ) {
					$new = self::remove_attr( $new, 'src' );
					$new = self::add_attrs( $new, ' data-helix-src="' . esc_attr( $src ) . '"' );
				}
				++$count;
				return $new . $body . '</script>';
			},
			$html
		);
		return $html;
	}

	/**
	 * Loader for delayed scripts (inline, ~1 KB). Runs delayed scripts in document order, and
	 * replays DOMContentLoaded / load listeners that those scripts register late.
	 *
	 * Technical exception: this runs INSIDE the output-buffer callback after
	 * `wp_head()` / `wp_footer()` have already fired, and is injected
	 * immediately before `</body>`. There is no later enqueue point that can
	 * reach this location, so the <script> is emitted as markup. The content
	 * is a fixed, parameter-bound loader — never user-supplied code.
	 *
	 * @param int $timeout Seconds before running anyway (0 = only on interaction).
	 * @return string
	 */
	public static function delay_loader( $timeout ) {
		$timeout = max( 0, min( 30, (int) $timeout ) );
		$js      = '(function(){var d=document,w=window,done=false,ev=["keydown","mousedown","mousemove","touchstart","scroll","wheel","pointerdown"];'
			. 'function go(){if(done)return;done=true;ev.forEach(function(e){w.removeEventListener(e,go,{passive:true})});'
			. 'var q=[].slice.call(d.querySelectorAll(\'script[type="helix/delay"]\')),late=[],da=d.addEventListener,wa=w.addEventListener;'
			. 'd.addEventListener=function(t,f,o){if(t==="DOMContentLoaded"||t==="readystatechange"){late.push(f);return}return da.call(d,t,f,o)};'
			. 'w.addEventListener=function(t,f,o){if(t==="DOMContentLoaded"||t==="load"){late.push(f);return}return wa.call(w,t,f,o)};'
			. 'function next(){var o=q.shift();if(!o){d.addEventListener=da;w.addEventListener=wa;late.forEach(function(f){try{f.call(d,new Event("DOMContentLoaded"))}catch(e){setTimeout(function(){throw e})}});return}'
			. 'var s=d.createElement("script");[].slice.call(o.attributes).forEach(function(a){if(a.name!=="type"&&a.name!=="data-helix-src"&&a.name!=="data-helix-type")s.setAttribute(a.name,a.value)});'
			. 'if(o.getAttribute("data-helix-type"))s.type="module";var src=o.getAttribute("data-helix-src");'
			. 'if(src){s.async=false;s.onload=s.onerror=next;s.src=src;o.parentNode.replaceChild(s,o)}else{s.text=o.text;o.parentNode.replaceChild(s,o);next()}}next()}'
			. 'ev.forEach(function(e){w.addEventListener(e,go,{passive:true})});'
			. ( $timeout > 0 ? 'setTimeout(go,' . ( $timeout * 1000 ) . ');' : '' )
			. '})();';
		return '<script id="helix-speed-delay">' . $js . '</script>';
	}

	/**
	 * Lazy-load images and iframes. Existing loading attributes are respected; the first $skip
	 * images (likely above the fold) are left eager; fetchpriority="high" and skip-lazy are kept.
	 *
	 * @param string   $html     HTML.
	 * @param bool     $images   Images.
	 * @param bool     $iframes  Iframes.
	 * @param int      $skip     Images to skip.
	 * @param string[] $exclude  Patterns.
	 * @return string
	 */
	public static function lazy( $html, $images, $iframes, $skip, array $exclude ) {
		$seen = 0;
		return (string) preg_replace_callback(
			'#<(img|iframe)\b[^>]*>#i',
			static function ( $m ) use ( $images, $iframes, $skip, $exclude, &$seen ) {
				$tag  = $m[0];
				$name = strtolower( $m[1] );
				if ( 'img' === $name ) {
					++$seen;
					if ( ! $images || $seen <= $skip ) {
						return $tag;
					}
				} elseif ( ! $iframes ) {
					return $tag;
				}
				if ( null !== self::attr( $tag, 'loading' ) || 'high' === strtolower( (string) self::attr( $tag, 'fetchpriority' ) ) || null !== self::attr( $tag, 'data-skip-lazy' ) || preg_match( '#\bskip-lazy\b#', (string) self::attr( $tag, 'class' ) ) ) {
					return $tag;
				}
				if ( Opt::matches( (string) self::attr( $tag, 'src' ) . ' ' . (string) self::attr( $tag, 'class' ), $exclude ) ) {
					return $tag;
				}
				$add = ' loading="lazy"';
				if ( 'img' === $name && null === self::attr( $tag, 'decoding' ) ) {
					$add .= ' decoding="async"';
				}
				return self::add_attrs( $tag, $add );
			},
			$html
		);
	}

	/**
	 * Add missing width/height to images whose size can be read ($resolver returns [w,h] or null).
	 *
	 * @param string   $html     HTML.
	 * @param callable $resolver function( string $src ): ?array.
	 * @return string
	 */
	public static function dimensions( $html, $resolver ) {
		return (string) preg_replace_callback(
			'#<img\b[^>]*>#i',
			static function ( $m ) use ( $resolver ) {
				$tag = $m[0];
				$w   = self::attr( $tag, 'width' );
				$h   = self::attr( $tag, 'height' );
				if ( ( null !== $w && '' !== $w ) && ( null !== $h && '' !== $h ) ) {
					return $tag;
				}
				$src = (string) self::attr( $tag, 'src' );
				if ( '' === $src || 0 === strpos( $src, 'data:' ) ) {
					return $tag;
				}
				$size = call_user_func( $resolver, $src );
				if ( ! is_array( $size ) || empty( $size[0] ) || empty( $size[1] ) ) {
					return $tag;
				}
				if ( null !== $w && '' !== $w && is_numeric( $w ) ) {
					// Width given: derive height keeping the aspect ratio.
					$h2 = (int) round( (int) $w * $size[1] / $size[0] );
					return self::add_attrs( self::remove_attr( $tag, 'height' ), ' height="' . $h2 . '"' );
				}
				if ( null !== $h && '' !== $h && is_numeric( $h ) ) {
					$w2 = (int) round( (int) $h * $size[0] / $size[1] );
					return self::add_attrs( self::remove_attr( $tag, 'width' ), ' width="' . $w2 . '"' );
				}
				return self::add_attrs( self::remove_attr( self::remove_attr( $tag, 'width' ), 'height' ), ' width="' . (int) $size[0] . '" height="' . (int) $size[1] . '"' );
			},
			$html
		);
	}

	/**
	 * Wrap images in <picture> with a WebP source when a WebP copy exists ($mapper returns the
	 * WebP URL for an image URL, or ''). Images already inside <picture> must be protected first.
	 *
	 * @param string   $html   HTML.
	 * @param callable $mapper function( string $url ): string.
	 * @return string
	 */
	public static function picture( $html, $mapper ) {
		return (string) preg_replace_callback(
			'#<img\b[^>]*>#i',
			static function ( $m ) use ( $mapper ) {
				$tag = $m[0];
				$src = html_entity_decode( (string) self::attr( $tag, 'src' ), ENT_QUOTES );
				if ( '' === $src || ! preg_match( '#\.(jpe?g|png)(\?|$)#i', $src ) ) {
					return $tag;
				}
				$srcset = html_entity_decode( (string) self::attr( $tag, 'srcset' ), ENT_QUOTES );
				$cands  = array();
				if ( '' !== $srcset ) {
					foreach ( explode( ',', $srcset ) as $cand ) {
						$cand = trim( $cand );
						if ( '' === $cand ) {
							continue;
						}
						$bits = preg_split( '/\s+/', $cand, 2 );
						$webp = (string) call_user_func( $mapper, $bits[0] );
						if ( '' === $webp ) {
							return $tag; // Mixed sets would make the browser pick a wrong size.
						}
						$cands[] = $webp . ( isset( $bits[1] ) ? ' ' . $bits[1] : '' );
					}
				} else {
					$webp = (string) call_user_func( $mapper, $src );
					if ( '' === $webp ) {
						return $tag;
					}
					$cands[] = $webp;
				}
				$sizes = self::attr( $tag, 'sizes' );
				$out   = '<picture class="helix-speed-picture"><source type="image/webp" srcset="' . esc_attr( implode( ', ', $cands ) ) . '"' . ( null !== $sizes && '' !== $sizes ? ' sizes="' . esc_attr( $sizes ) . '"' : '' ) . '>' . $tag . '</picture>';
				return $out;
			},
			$html
		);
	}

	/**
	 * Rewrite static asset URLs of $site_host to $cdn_host.
	 *
	 * @param string   $html      HTML.
	 * @param string   $site_url  Site URL (scheme + host [+ path]).
	 * @param string   $cdn_host  CDN host (e.g. cdn.example.com).
	 * @param string[] $include   Folder names (wp-content, wp-includes).
	 * @param string[] $exclude   Patterns that keep the original URL.
	 * @return string
	 */
	public static function cdn( $html, $site_url, $cdn_host, array $include, array $exclude ) {
		$parts = wp_parse_url( $site_url );
		if ( empty( $parts['host'] ) || '' === $cdn_host || ! $include ) {
			return $html;
		}
		$host = preg_quote( $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ), '#' );
		$path = isset( $parts['path'] ) ? preg_quote( rtrim( $parts['path'], '/' ), '#' ) : '';
		$dirs = implode(
			'|',
			array_map(
				static function ( $d ) {
					return preg_quote( trim( $d, '/' ), '#' );
				},
				$include
			)
		);
		// The CDN rewriter is deliberately restricted to INERT MEDIA only:
		// bitmap images, fonts, audio/video and PDF. JavaScript, CSS and SVG
		// are all excluded.
		//   - JS/MJS: obviously executable.
		//   - CSS:    can execute in a browser context via url(), @import,
		//             and style-based exfiltration.
		//   - SVG:    can contain <script>, foreignObject and event
		//             handlers that browsers execute when the file is loaded
		//             as a document or via <img>/<object>/<embed>. Routing
		//             SVG origins to an operator-supplied host is an
		//             arbitrary-code vector under the same threat model as
		//             JS. Administrators who need a CSS/JS/SVG CDN must use
		//             a plugin that addresses that specific threat surface.
		$exts = 'png|jpe?g|gif|webp|avif|ico|woff2?|ttf|otf|eot|mp4|webm|mp3|pdf';
		$re   = '#(?:https?:)?(?:\\\\?/){2}' . $host . '(' . $path . '(?:\\\\?/)(?:' . $dirs . ')(?:\\\\?/)[^"\'\s)<>]+?\.(?:' . $exts . '))(?=[?"\'\s)<>,]|\\\\)#i';
		return (string) preg_replace_callback(
			$re,
			static function ( $m ) use ( $cdn_host, $exclude ) {
				if ( Opt::matches( $m[1], $exclude ) ) {
					return $m[0];
				}
				$escaped = false !== strpos( $m[0], '\\/' );
				$scheme  = 0 === strpos( $m[0], 'http:' ) ? 'http:' : ( 0 === strpos( $m[0], 'https:' ) ? 'https:' : '' );
				$slashes = $escaped ? '\\/\\/' : '//';
				return $scheme . $slashes . $cdn_host . $m[1];
			},
			$html
		);
	}

	/**
	 * Strip ?ver= from local static asset URLs inside src/href attributes.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function strip_ver( $url ) {
		if ( false === strpos( $url, 'ver=' ) ) {
			return $url;
		}
		return remove_query_arg( 'ver', $url );
	}

	/**
	 * Count page parts for a weight measurement.
	 *
	 * @param string $html HTML.
	 * @return array { scripts, blocking, styles, images, lazy_images, assets[] (urls) }
	 */
	public static function inventory( $html ) {
		$out  = array(
			'scripts'     => 0,
			'blocking'    => 0,
			'styles'      => 0,
			'images'      => 0,
			'lazy_images' => 0,
			'assets'      => array(),
		);
		$head = $html;
		$pos  = stripos( $html, '</head>' );
		if ( false !== $pos ) {
			$head = substr( $html, 0, $pos );
		}
		if ( preg_match_all( '#<script\b[^>]*>#i', $html, $m ) ) {
			foreach ( $m[0] as $tag ) {
				if ( ! self::is_js( $tag ) && 'helix/delay' !== strtolower( (string) self::attr( $tag, 'type' ) ) ) {
					continue;
				}
				$src     = self::attr( $tag, 'src' );
				$delayed = false;
				if ( null === $src ) {
					$src = self::attr( $tag, 'data-helix-src' );
					if ( null === $src ) {
						continue;
					}
					$delayed = true; // Downloaded only after the first interaction.
				}
				++$out['scripts'];
				$out['assets'][] = array( 'js', $src, $delayed );
			}
		}
		if ( preg_match_all( '#<script\b[^>]*\bsrc\s*=[^>]*>#i', $head, $m ) ) {
			foreach ( $m[0] as $tag ) {
				if ( self::is_js( $tag ) && null === self::attr( $tag, 'defer' ) && null === self::attr( $tag, 'async' ) && 'module' !== strtolower( (string) self::attr( $tag, 'type' ) ) ) {
					++$out['blocking'];
				}
			}
		}
		if ( preg_match_all( '#<link\b[^>]*>#i', $html, $m ) ) {
			foreach ( $m[0] as $tag ) {
				if ( 'stylesheet' === strtolower( (string) self::attr( $tag, 'rel' ) ) && null !== self::attr( $tag, 'href' ) ) {
					++$out['styles'];
					$out['assets'][] = array( 'css', self::attr( $tag, 'href' ), false );
				}
			}
		}
		if ( preg_match_all( '#<img\b[^>]*>#i', $html, $m ) ) {
			foreach ( $m[0] as $tag ) {
				$src = self::attr( $tag, 'src' );
				if ( null === $src || 0 === strpos( $src, 'data:' ) ) {
					continue;
				}
				$lazy = 'lazy' === strtolower( (string) self::attr( $tag, 'loading' ) );
				++$out['images'];
				if ( $lazy ) {
					++$out['lazy_images'];
				}
				$out['assets'][] = array( 'img', $src, $lazy );
			}
		}
		return $out;
	}
}
