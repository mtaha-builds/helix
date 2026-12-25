<?php
/**
 * Alt text suggestions from the image's own context: file name, caption, title, nearby heading.
 * Suggestions are starting points for a person to review. Helix never saves one by itself.
 *
 * @package Helix
 */

namespace Helix\Features\A11yFixes;

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers (no WordPress calls) so they can be unit-tested.
 */
final class AltSuggest {

	/**
	 * Max suggested alt length (screen readers read long alt text in one breath).
	 */
	const MAX = 125;

	/**
	 * Camera / generator names that carry no meaning.
	 */
	const MEANINGLESS = '/^(img|image|dsc|dscn|dscf|pxl|photo|pic|picture|screenshot|screen shot|capture|untitled|file|scan|mvimg|whatsapp image|unnamed|placeholder|default|banner|bg|background|hero|thumb|thumbnail|copy|final|new|edited|export|download)?[\s_-]*\d*$/i';

	/**
	 * Turn a file name into readable words, or '' when it carries no meaning.
	 *
	 * @param string $file File name or URL.
	 * @return string
	 */
	public static function from_filename( $file ) {
		$base = (string) $file;
		$q    = strpos( $base, '?' );
		if ( false !== $q ) {
			$base = substr( $base, 0, $q );
		}
		$base = rawurldecode( basename( str_replace( '\\', '/', $base ) ) );
		$base = preg_replace( '/\.(jpe?g|png|gif|webp|avif|svg|bmp|tiff?|heic)$/i', '', $base );
		$base = preg_replace( '/-(\d{2,5})x(\d{2,5})$/', '', $base ); // Thumbnails.
		$base = preg_replace( '/-(scaled|rotated|e\d{10,})$/i', '', $base );
		$base = preg_replace( '/(@[23]x|-\d{1,2})$/', '', $base ); // Retina / duplicate suffix.
		$base = preg_replace( '/[_\-.+]+/', ' ', $base );
		$base = preg_replace( '/([a-z])([A-Z])/', '$1 $2', $base ); // camelCase.
		$base = preg_replace( '/\b\d{6,}\b|\b\d{4}[ ]?\d{2}[ ]?\d{2}\b|\b[0-9a-f]{12,}\b/i', ' ', $base ); // Dates, hashes, ids.
		$base = trim( preg_replace( '/\s+/', ' ', $base ) );
		if ( '' === $base || preg_match( self::MEANINGLESS, $base ) || ! preg_match( '/\p{L}{3,}/u', $base ) ) {
			return '';
		}
		$words = explode( ' ', strtolower( $base ) );
		if ( count( $words ) === 1 && strlen( $words[0] ) < 4 ) {
			return '';
		}
		return self::sentence_case( implode( ' ', $words ) );
	}

	/**
	 * Sentence case.
	 *
	 * @param string $s String.
	 * @return string
	 */
	public static function sentence_case( $s ) {
		$s = trim( (string) $s );
		if ( '' === $s ) {
			return '';
		}
		if ( function_exists( 'mb_strtoupper' ) ) {
			return mb_strtoupper( mb_substr( $s, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $s, 1, null, 'UTF-8' );
		}
		return ucfirst( $s );
	}

	/**
	 * Clean a context string (caption, heading) to alt-sized text.
	 *
	 * @param string $s String.
	 * @return string
	 */
	public static function clean( $s ) {
		$s = html_entity_decode( strip_tags( (string) $s ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$s = trim( preg_replace( '/\s+/u', ' ', $s ) );
		$s = preg_replace( '/^(image|photo|picture|figure)\s*(of|:)\s*/i', '', $s ); // Screen readers already say "image".
		$s = rtrim( $s, ' .' );
		return '' === $s ? '' : Writer::clip( self::sentence_case( $s ), self::MAX );
	}

	/**
	 * Ranked candidates. Each: [ text, source, note ].
	 *
	 * @param array $ctx file, caption, title, figcaption, heading, post_title, description.
	 * @return array[]
	 */
	public static function candidates( array $ctx ) {
		$c   = array();
		$add = static function ( $text, $source ) use ( &$c ) {
			$text = AltSuggest::clean( $text );
			if ( '' === $text || Writer::len( $text ) < 4 ) {
				return;
			}
			foreach ( $c as $row ) {
				if ( 0 === strcasecmp( $row['text'], $text ) ) {
					return;
				}
			}
			$c[] = array(
				'text'   => $text,
				'source' => $source,
			);
		};
		if ( ! empty( $ctx['figcaption'] ) ) {
			$add( $ctx['figcaption'], 'figcaption' );
		}
		if ( ! empty( $ctx['caption'] ) ) {
			$add( $ctx['caption'], 'caption' );
		}
		if ( ! empty( $ctx['description'] ) && Writer::len( $ctx['description'] ) <= 200 ) {
			$add( $ctx['description'], 'description' );
		}
		$from_file = self::from_filename( isset( $ctx['file'] ) ? $ctx['file'] : '' );
		if ( ! empty( $ctx['title'] ) ) {
			$title = self::from_filename( $ctx['title'] ) ? $ctx['title'] : '';
			// WordPress copies the file name into the title on upload; only use it if a person changed it.
			if ( '' !== $title && 0 !== strcasecmp( self::from_filename( $title ), $from_file ) ) {
				$add( $title, 'title' );
			}
		}
		if ( '' !== $from_file ) {
			$add( $from_file, 'filename' );
		}
		if ( ! empty( $ctx['heading'] ) ) {
			$add( $ctx['heading'], 'heading' );
		}
		return array_slice( $c, 0, 4 );
	}

	/**
	 * Figure out nearby context for the Nth <img> in some HTML: its figcaption and the closest
	 * heading above it.
	 *
	 * @param string $html   HTML.
	 * @param int    $offset Byte offset of the <img> tag.
	 * @return array [ figcaption, heading ]
	 */
	public static function context_in_html( $html, $offset ) {
		$html  = (string) $html;
		$after = substr( $html, $offset, 1500 );
		$fig   = '';
		if ( preg_match( '#^.*?</figure>#is', $after, $m ) && preg_match( '#<figcaption[^>]*>(.*?)</figcaption>#is', $m[0], $f ) ) {
			$fig = $f[1];
		}
		$before  = substr( $html, max( 0, $offset - 6000 ), min( $offset, 6000 ) );
		$heading = '';
		if ( preg_match_all( '#<h[1-6][^>]*>(.*?)</h[1-6]>#is', $before, $hm ) && ! empty( $hm[1] ) ) {
			$heading = end( $hm[1] );
		}
		return array(
			'figcaption' => trim( strip_tags( (string) $fig ) ),
			'heading'    => trim( strip_tags( (string) $heading ) ),
		);
	}

	/**
	 * Every <img> in HTML with its offset and alt state.
	 *
	 * @param string $html HTML.
	 * @return array[] [ offset, tag, src, alt (null = attribute missing), attachment_id, decorative ]
	 */
	public static function images_in_html( $html ) {
		$out = array();
		if ( ! preg_match_all( '#<img\b[^>]*>#i', (string) $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return $out;
		}
		foreach ( $m[0] as $hit ) {
			$tag = $hit[0];
			$src = '';
			if ( preg_match( '#\ssrc\s*=\s*(["\'])(.*?)\1#is', $tag, $s ) ) {
				$src = html_entity_decode( $s[2], ENT_QUOTES, 'UTF-8' );
			}
			$alt = null;
			if ( preg_match( '#\salt\s*=\s*(["\'])(.*?)\1#is', $tag, $a ) ) {
				$alt = html_entity_decode( $a[2], ENT_QUOTES, 'UTF-8' );
			} elseif ( preg_match( '#\salt(?=[\s/>])#i', $tag ) ) {
				$alt = '';
			}
			$att = 0;
			if ( preg_match( '#wp-image-(\d+)#', $tag, $w ) ) {
				$att = (int) $w[1];
			}
			$decorative = (bool) preg_match( '#\s(role\s*=\s*["\'](presentation|none)["\']|aria-hidden\s*=\s*["\']true["\'])#i', $tag );
			$out[]      = array(
				'offset'        => (int) $hit[1],
				'tag'           => $tag,
				'src'           => $src,
				'alt'           => $alt,
				'attachment_id' => $att,
				'decorative'    => $decorative,
			);
		}
		return $out;
	}

	/**
	 * Return $tag with its alt attribute set to $alt (added if missing, replaced if present).
	 *
	 * @param string $tag <img ...> tag.
	 * @param string $alt Alt text (already plain text).
	 * @return string
	 */
	public static function set_alt( $tag, $alt ) {
		$value = htmlspecialchars( (string) $alt, ENT_QUOTES, 'UTF-8' );
		if ( preg_match( '#\salt\s*=\s*(["\']).*?\1#is', $tag ) ) {
			return preg_replace( '#\salt\s*=\s*(["\']).*?\1#is', ' alt="' . $value . '"', $tag, 1 );
		}
		if ( preg_match( '#\salt(?=[\s/>])#i', $tag ) ) {
			return preg_replace( '#\salt(?=[\s/>])#i', ' alt="' . $value . '"', $tag, 1 );
		}
		return preg_replace( '#^<img\b#i', '<img alt="' . $value . '"', $tag, 1 );
	}

	/**
	 * Duplicate ids and empty headings in one piece of HTML.
	 *
	 * @param string $html HTML.
	 * @return array [ duplicate_ids => [ id => count ], empty_headings => [ tag ] ]
	 */
	public static function markup_problems( $html ) {
		$html = preg_replace( '#<!--.*?-->#s', '', (string) $html );
		$ids  = array();
		if ( preg_match_all( '#\sid\s*=\s*(["\'])([^"\']+)\1#i', $html, $m ) ) {
			foreach ( $m[2] as $id ) {
				$id         = trim( $id );
				$ids[ $id ] = isset( $ids[ $id ] ) ? $ids[ $id ] + 1 : 1;
			}
		}
		$dupes = array_filter(
			$ids,
			static function ( $n ) {
				return $n > 1;
			}
		);
		$empty = array();
		if ( preg_match_all( '#<(h[1-6])\b[^>]*>(.*?)</\1>#is', $html, $hm, PREG_SET_ORDER ) ) {
			foreach ( $hm as $h ) {
				$inner = $h[2];
				$text  = trim( str_replace( "\xC2\xA0", ' ', html_entity_decode( strip_tags( $inner ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
				$has_alt = preg_match( '#<img\b[^>]*\salt\s*=\s*(["\'])\s*[^"\'\s][^"\']*\1#i', $inner );
				if ( '' === $text && ! $has_alt && false === stripos( $inner, 'aria-label' ) ) {
					$empty[] = strtolower( $h[1] );
				}
			}
		}
		return array(
			'duplicate_ids'  => $dupes,
			'empty_headings' => $empty,
		);
	}
}
