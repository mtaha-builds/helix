<?php
/**
 * Serialization-safe search and replace.
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces text inside plain strings, PHP-serialized data (any depth, nested serialized strings
 * included) and JSON-escaped URLs, fixing every s:N:"..." length on the way.
 *
 * The serialized walker never calls unserialize(), so no object is ever created (no object
 * injection, no __wakeup), and classes that are not loaded are preserved byte for byte.
 */
final class Replacer {

	/**
	 * Build replacement pairs for a URL move (plain + JSON-escaped variants).
	 *
	 * @param string $from Old URL.
	 * @param string $to   New URL.
	 * @return array from => to
	 */
	public static function url_pairs( $from, $to ) {
		$from = untrailingslashit_safe( (string) $from );
		$to   = untrailingslashit_safe( (string) $to );
		if ( '' === $from || $from === $to ) {
			return array();
		}
		$pairs          = array( $from => $to );
		$pairs[ str_replace( '/', '\\/', $from ) ] = str_replace( '/', '\\/', $to );
		// Same host with the other scheme (mixed content left in old posts).
		if ( 0 === strpos( $from, 'https://' ) ) {
			$pairs[ 'http://' . substr( $from, 8 ) ] = $to;
		} elseif ( 0 === strpos( $from, 'http://' ) ) {
			$pairs[ 'https://' . substr( $from, 7 ) ] = $to;
		}
		return $pairs;
	}

	/**
	 * Replace in one database value.
	 *
	 * @param string $value Value.
	 * @param array  $pairs from => to.
	 * @return string
	 */
	public static function replace( $value, array $pairs ) {
		$value = (string) $value;
		if ( '' === $value || empty( $pairs ) || ! self::contains_any( $value, $pairs ) ) {
			return $value;
		}
		if ( self::looks_serialized( $value ) ) {
			$pos = 0;
			$out = self::walk( $value, $pos, $pairs );
			if ( null !== $out && $pos === strlen( $value ) ) {
				return $out;
			}
			// Broken serialized data: leave it untouched rather than corrupt it further.
			return $value;
		}
		return strtr( $value, $pairs );
	}

	/**
	 * Whether any search term occurs.
	 *
	 * @param string $value Value.
	 * @param array  $pairs Pairs.
	 * @return bool
	 */
	private static function contains_any( $value, array $pairs ) {
		foreach ( $pairs as $from => $to ) {
			if ( '' !== (string) $from && false !== strpos( $value, (string) $from ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Cheap serialized check (same rules as is_serialized(), strict).
	 *
	 * @param string $data Data.
	 * @return bool
	 */
	public static function looks_serialized( $data ) {
		$data = trim( $data );
		if ( 'N;' === $data ) {
			return true;
		}
		if ( strlen( $data ) < 4 || ':' !== $data[1] ) {
			return false;
		}
		$last = substr( $data, -1 );
		if ( ';' !== $last && '}' !== $last ) {
			return false;
		}
		return (bool) preg_match( '/^[aOsibdCE]:/', $data );
	}

	/**
	 * Walk one serialized value starting at $pos; returns the rewritten value or null on error.
	 *
	 * @param string $s     Serialized.
	 * @param int    $pos   Position (by reference).
	 * @param array  $pairs Pairs.
	 * @return string|null
	 */
	private static function walk( $s, &$pos, array $pairs ) {
		$len = strlen( $s );
		if ( $pos >= $len ) {
			return null;
		}
		$type = $s[ $pos ];
		if ( 'N' === $type ) {
			if ( ';' !== substr( $s, $pos + 1, 1 ) ) {
				return null;
			}
			$pos += 2;
			return 'N;';
		}
		if ( ':' !== substr( $s, $pos + 1, 1 ) ) {
			return null;
		}
		switch ( $type ) {
			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$end = strpos( $s, ';', $pos );
				if ( false === $end ) {
					return null;
				}
				$out = substr( $s, $pos, $end - $pos + 1 );
				$pos = $end + 1;
				return $out;
			case 's':
			case 'E':
				$colon = strpos( $s, ':', $pos + 2 );
				if ( false === $colon ) {
					return null;
				}
				$n = substr( $s, $pos + 2, $colon - $pos - 2 );
				if ( ! ctype_digit( $n ) ) {
					return null;
				}
				$n     = (int) $n;
				$start = $colon + 2;
				if ( '"' !== substr( $s, $colon + 1, 1 ) || '";' !== substr( $s, $start + $n, 2 ) ) {
					return null;
				}
				$str = substr( $s, $start, $n );
				$pos = $start + $n + 2;
				if ( 'E' === $type ) {
					return 'E:' . $n . ':"' . $str . '";';
				}
				$new = self::replace( $str, $pairs ); // Handles nested serialized strings too.
				return 's:' . strlen( $new ) . ':"' . $new . '";';
			case 'a':
				$colon = strpos( $s, ':', $pos + 2 );
				if ( false === $colon ) {
					return null;
				}
				$count = substr( $s, $pos + 2, $colon - $pos - 2 );
				if ( ! ctype_digit( $count ) || ':{' !== substr( $s, $colon, 2 ) ) {
					return null;
				}
				$pos = $colon + 2;
				$out = 'a:' . $count . ':{';
				for ( $i = 0, $c = 2 * (int) $count; $i < $c; $i++ ) {
					$part = self::walk( $s, $pos, $pairs );
					if ( null === $part ) {
						return null;
					}
					$out .= $part;
				}
				if ( '}' !== substr( $s, $pos, 1 ) ) {
					return null;
				}
				++$pos;
				return $out . '}';
			case 'O':
			case 'C':
				$colon = strpos( $s, ':', $pos + 2 );
				if ( false === $colon ) {
					return null;
				}
				$cn = substr( $s, $pos + 2, $colon - $pos - 2 );
				if ( ! ctype_digit( $cn ) ) {
					return null;
				}
				$cn    = (int) $cn;
				$class = substr( $s, $colon + 2, $cn );
				$after = $colon + 2 + $cn; // Points at '":'.
				if ( '":' !== substr( $s, $after, 2 ) ) {
					return null;
				}
				$colon2 = strpos( $s, ':', $after + 2 );
				if ( false === $colon2 ) {
					return null;
				}
				$count = substr( $s, $after + 2, $colon2 - $after - 2 );
				if ( ! ctype_digit( $count ) || '{' !== substr( $s, $colon2 + 1, 1 ) ) {
					return null;
				}
				$head = $type . ':' . $cn . ':"' . $class . '":' . $count . ':{';
				if ( 'C' === $type ) {
					// Custom serialization: opaque payload of $count bytes, kept as is.
					$body = substr( $s, $colon2 + 2, (int) $count );
					$pos  = $colon2 + 2 + (int) $count;
					if ( '}' !== substr( $s, $pos, 1 ) ) {
						return null;
					}
					++$pos;
					return $head . $body . '}';
				}
				$pos = $colon2 + 2;
				$out = $head;
				for ( $i = 0, $c = 2 * (int) $count; $i < $c; $i++ ) {
					$part = self::walk( $s, $pos, $pairs );
					if ( null === $part ) {
						return null;
					}
					$out .= $part;
				}
				if ( '}' !== substr( $s, $pos, 1 ) ) {
					return null;
				}
				++$pos;
				return $out . '}';
		}
		return null;
	}
}

/**
 * Untrailingslashit that works without WordPress loaded (tests).
 *
 * @param string $s String.
 * @return string
 */
function untrailingslashit_safe( $s ) {
	return rtrim( (string) $s, '/\\' );
}
