<?php
/**
 * Conservative CSS and JavaScript minifier (no eval, no external tools).
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

defined( 'ABSPATH' ) || exit;

/**
 * Safety first: the JS minifier only removes comments and indentation and keeps every line
 * break, so automatic semicolon insertion behaves exactly as before. Strings, template literals
 * and regular expression literals are copied byte for byte. "/*!" licence comments are kept.
 */
final class Minifier {

	/**
	 * Minify CSS.
	 *
	 * @param string $css      CSS.
	 * @param string $base_url URL of the folder the file came from (rewrites relative url()).
	 * @return string
	 */
	public static function css( $css, $base_url = '' ) {
		$css = (string) $css;
		$out = '';
		$len = strlen( $css );
		$i   = 0;
		$ws  = false;
		while ( $i < $len ) {
			$c = $css[ $i ];
			// Comments.
			if ( '/' === $c && $i + 1 < $len && '*' === $css[ $i + 1 ] ) {
				$end = strpos( $css, '*/', $i + 2 );
				$end = false === $end ? $len : $end + 2;
				if ( $i + 2 < $len && '!' === $css[ $i + 2 ] ) {
					$out .= substr( $css, $i, $end - $i ) . "\n";
				}
				$i = $end;
				continue;
			}
			// Strings.
			if ( '"' === $c || "'" === $c ) {
				if ( $ws ) {
					$out = self::css_space( $out );
					$ws  = false;
				}
				$j = $i + 1;
				while ( $j < $len && $css[ $j ] !== $c ) {
					if ( '\\' === $css[ $j ] ) {
						++$j;
					} elseif ( "\n" === $css[ $j ] ) {
						break;
					}
					++$j;
				}
				$out .= substr( $css, $i, min( $len, $j + 1 ) - $i );
				$i    = $j + 1;
				continue;
			}
			// Whitespace.
			if ( ' ' === $c || "\t" === $c || "\n" === $c || "\r" === $c || "\f" === $c ) {
				$ws = true;
				++$i;
				continue;
			}
			if ( $ws ) {
				$prev = '' === $out ? '' : substr( $out, -1 );
				// Spaces next to these punctuators are never significant. "+", "-" and "*" keep
				// their spaces (calc() needs them) and a space before ":" is kept (descendant
				// pseudo-class selectors such as "a :hover").
				if ( '' !== $prev && false === strpos( '{};,>~(:', $prev ) && false === strpos( '{};,>~)', $c ) ) {
					$out .= ' ';
				}
				$ws = false;
			}
			if ( '}' === $c && ';' === substr( $out, -1 ) ) {
				$out = substr( $out, 0, -1 );
			}
			$out .= $c;
			++$i;
		}
		$out = trim( $out );
		if ( '' !== $base_url ) {
			$out = self::rebase_urls( $out, $base_url );
		}
		return $out;
	}

	/**
	 * Pending space before a string token.
	 *
	 * @param string $out Output so far.
	 * @return string
	 */
	private static function css_space( $out ) {
		$prev = '' === $out ? '' : substr( $out, -1 );
		if ( '' !== $prev && false === strpos( '{};,>~(:', $prev ) ) {
			$out .= ' ';
		}
		return $out;
	}

	/**
	 * Make relative url(...) and @import paths absolute (the minified copy lives elsewhere).
	 *
	 * @param string $css      Minified CSS.
	 * @param string $base_url Folder URL with trailing slash.
	 * @return string
	 */
	public static function rebase_urls( $css, $base_url ) {
		$base_url = rtrim( $base_url, '/' ) . '/';
		return (string) preg_replace_callback(
			'#url\(\s*([\'"]?)([^\'")]+)\1\s*\)#i',
			static function ( $m ) use ( $base_url ) {
				$u = trim( $m[2] );
				if ( '' === $u || preg_match( '#^(data:|https?:|//|/|\#|about:|blob:)#i', $u ) ) {
					return $m[0];
				}
				return 'url(' . $m[1] . self::resolve( $base_url, $u ) . $m[1] . ')';
			},
			$css
		);
	}

	/**
	 * Resolve ../ and ./ segments.
	 *
	 * @param string $base Base URL (folder, trailing slash).
	 * @param string $rel  Relative path.
	 * @return string
	 */
	public static function resolve( $base, $rel ) {
		$parts = wp_parse_url( $base );
		if ( empty( $parts['host'] ) ) {
			return $base . $rel;
		}
		$prefix = ( isset( $parts['scheme'] ) ? $parts['scheme'] . ':' : '' ) . '//' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		$suffix = '';
		$cut    = strcspn( $rel, '?#' );
		if ( $cut < strlen( $rel ) ) {
			$suffix = substr( $rel, $cut );
			$rel    = substr( $rel, 0, $cut );
		}
		$segments = explode( '/', trim( isset( $parts['path'] ) ? $parts['path'] : '', '/' ) );
		$segments = array_filter( $segments, 'strlen' );
		foreach ( explode( '/', $rel ) as $seg ) {
			if ( '..' === $seg ) {
				array_pop( $segments );
			} elseif ( '.' !== $seg && '' !== $seg ) {
				$segments[] = $seg;
			}
		}
		return $prefix . '/' . implode( '/', $segments ) . $suffix;
	}

	/**
	 * Minify JavaScript (comments + indentation only; line breaks are kept).
	 *
	 * @param string $js JS.
	 * @return string
	 */
	public static function js( $js ) {
		$js   = str_replace( array( "\r\n", "\r" ), "\n", (string) $js );
		$len  = strlen( $js );
		$out  = '';
		$i    = 0;
		$last = ''; // Last significant (non-space) char emitted.
		$word = ''; // Last identifier/keyword emitted (for regex detection).
		$tpl  = array(); // Template literal brace depth stack.
		while ( $i < $len ) {
			$c = $js[ $i ];
			$n = $i + 1 < $len ? $js[ $i + 1 ] : '';

			// Back inside a template literal after ${ ... }.
			if ( '}' === $c && $tpl && 0 === $tpl[ count( $tpl ) - 1 ] ) {
				array_pop( $tpl );
				$j    = self::scan_template( $js, $i + 1, $len, $tpl );
				$out .= substr( $js, $i, $j - $i );
				$i    = $j;
				$last = '`';
				$word = '';
				continue;
			}
			if ( '{' === $c && $tpl ) {
				++$tpl[ count( $tpl ) - 1 ];
			} elseif ( '}' === $c && $tpl ) {
				--$tpl[ count( $tpl ) - 1 ];
			}

			// Line comment.
			if ( '/' === $c && '/' === $n ) {
				$end = strpos( $js, "\n", $i );
				$i   = false === $end ? $len : $end;
				continue;
			}
			// Block comment.
			if ( '/' === $c && '*' === $n ) {
				$end = strpos( $js, '*/', $i + 2 );
				$end = false === $end ? $len : $end + 2;
				$txt = substr( $js, $i, $end - $i );
				if ( isset( $js[ $i + 2 ] ) && '!' === $js[ $i + 2 ] ) {
					$out .= $txt;
				} elseif ( false !== strpos( $txt, "\n" ) ) {
					$out .= "\n"; // A multi-line comment acts as a line terminator for ASI.
				} else {
					$out .= ' ';
				}
				$i = $end;
				continue;
			}
			// Strings.
			if ( '"' === $c || "'" === $c ) {
				$j = $i + 1;
				while ( $j < $len && $js[ $j ] !== $c && "\n" !== $js[ $j ] ) {
					if ( '\\' === $js[ $j ] ) {
						++$j;
					}
					++$j;
				}
				$out .= substr( $js, $i, min( $len, $j + 1 ) - $i );
				$i    = $j + 1;
				$last = $c;
				$word = '';
				continue;
			}
			// Template literal.
			if ( '`' === $c ) {
				$j    = self::scan_template( $js, $i + 1, $len, $tpl );
				$out .= substr( $js, $i, $j - $i );
				$i    = $j;
				$last = '`';
				$word = '';
				continue;
			}
			// Regular expression literal.
			if ( '/' === $c && self::regex_allowed( $last, $word ) ) {
				$j     = $i + 1;
				$class = false;
				while ( $j < $len && "\n" !== $js[ $j ] ) {
					$d = $js[ $j ];
					if ( '\\' === $d ) {
						$j += 2;
						continue;
					}
					if ( '[' === $d ) {
						$class = true;
					} elseif ( ']' === $d ) {
						$class = false;
					} elseif ( '/' === $d && ! $class ) {
						break;
					}
					++$j;
				}
				++$j;
				while ( $j < $len && ctype_alpha( $js[ $j ] ) ) {
					++$j;
				}
				$out .= substr( $js, $i, $j - $i );
				$i    = $j;
				$last = '/';
				$word = '';
				continue;
			}
			// Whitespace: newlines kept (one), runs of spaces collapsed, indentation removed.
			if ( "\n" === $c ) {
				$out = rtrim( $out, " \t" );
				if ( '' !== $out && "\n" !== substr( $out, -1 ) ) {
					$out .= "\n";
				}
				++$i;
				continue;
			}
			if ( ' ' === $c || "\t" === $c || "\f" === $c || "\v" === $c ) {
				$prev = '' === $out ? "\n" : substr( $out, -1 );
				if ( "\n" !== $prev && ' ' !== $prev ) {
					$out .= ' ';
				}
				++$i;
				continue;
			}
			// Identifier / number run.
			if ( ctype_alnum( $c ) || '_' === $c || '$' === $c || ord( $c ) > 127 ) {
				$j = $i;
				while ( $j < $len && ( ctype_alnum( $js[ $j ] ) || '_' === $js[ $j ] || '$' === $js[ $j ] || ord( $js[ $j ] ) > 127 ) ) {
					++$j;
				}
				$word = substr( $js, $i, $j - $i );
				$out .= $word;
				$last = substr( $word, -1 );
				$i    = $j;
				continue;
			}
			$out .= $c;
			$last = $c;
			$word = '';
			++$i;
		}
		return trim( $out );
	}

	/**
	 * Scan a template literal body from $i to just after the closing backtick, or to just after
	 * "${" (pushing a new brace depth so the expression is minified as code).
	 *
	 * @param string $js  Source.
	 * @param int    $i   Start (after ` or }).
	 * @param int    $len Length.
	 * @param array  $tpl Depth stack (by reference).
	 * @return int
	 */
	private static function scan_template( $js, $i, $len, array &$tpl ) {
		while ( $i < $len ) {
			$d = $js[ $i ];
			if ( '\\' === $d ) {
				$i += 2;
				continue;
			}
			if ( '`' === $d ) {
				return $i + 1;
			}
			if ( '$' === $d && $i + 1 < $len && '{' === $js[ $i + 1 ] ) {
				$tpl[] = 0;
				return $i + 2;
			}
			++$i;
		}
		return $len;
	}

	/**
	 * Whether a "/" starts a regex given the previous significant token.
	 *
	 * @param string $last Last char.
	 * @param string $word Last word.
	 * @return bool
	 */
	private static function regex_allowed( $last, $word ) {
		if ( '' !== $word ) {
			return in_array( $word, array( 'return', 'typeof', 'instanceof', 'in', 'of', 'new', 'delete', 'void', 'throw', 'case', 'do', 'else', 'yield', 'await' ), true );
		}
		if ( '' === $last ) {
			return true;
		}
		return false === strpos( ')]}"\'`', $last ) && ! ctype_alnum( $last ) && '_' !== $last && '$' !== $last;
	}
}
