<?php
/**
 * Serialization-safe search and replace for site URLs and paths.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites one site address (and its file path) to another inside database values.
 *
 * Serialized PHP values are never unserialized: the serialized text is walked token by token,
 * strings are rewritten and their byte lengths recalculated. Objects therefore keep their class
 * and no code can be triggered by the data. A value that looks serialized but does not parse is
 * left exactly as it was (and counted), so a damaged value is never made worse.
 *
 * URL matching respects boundaries: "https://example.com" does not match inside
 * "https://example.com.au" or "https://example.community", and a site in a sub-folder
 * ("http://host/blog") does not match "http://host/blog2". Plain, JSON-escaped (https:\/\/) and
 * URL-encoded (https%3A%2F%2F) forms are handled.
 */
final class Replacer {

	/**
	 * Maximum nesting depth for serialized values.
	 */
	const MAX_DEPTH = 64;

	/**
	 * Regex => replacement.
	 *
	 * @var array
	 */
	private $regex = array();

	/**
	 * Literal from => to.
	 *
	 * @var array
	 */
	private $literal = array();

	/**
	 * Lower-case needles: a value without any of them is returned untouched (fast path).
	 *
	 * @var string[]
	 */
	private $needles = array();

	/**
	 * Literal strings protected from the URL rewrite (e.g. the live uploads URL).
	 *
	 * @var string[]
	 */
	private $protect = array();

	/**
	 * Values that looked serialized but could not be parsed.
	 *
	 * @var int
	 */
	public $skipped = 0;

	/**
	 * Values changed.
	 *
	 * @var int
	 */
	public $changed = 0;

	/**
	 * Build a replacer.
	 *
	 * @param string $from_url  Address to find, e.g. https://example.com or http://host/blog.
	 * @param string $to_url    Replacement address.
	 * @param array  $paths     Literal path pairs from => to (absolute file paths).
	 * @param array  $protect   Literal URL prefixes that must keep pointing at the original
	 *                          (checked before the URL rewrite).
	 */
	public function __construct( $from_url, $to_url, array $paths = array(), array $protect = array() ) {
		$from_url = rtrim( (string) $from_url, '/' );
		$to_url   = rtrim( (string) $to_url, '/' );
		if ( '' !== $from_url && $from_url !== $to_url ) {
			$this->add_url( $from_url, $to_url );
		}
		foreach ( $paths as $from => $to ) {
			$from = (string) $from;
			$to   = (string) $to;
			if ( '' === $from || $from === $to ) {
				continue;
			}
			$this->literal[ $from ] = $to;
			$this->needles[]        = strtolower( $from );
			$json                   = str_replace( '/', '\\/', $from );
			if ( $json !== $from ) {
				$this->literal[ $json ] = str_replace( '/', '\\/', $to );
				$this->needles[]        = strtolower( $json );
			}
		}
		foreach ( $protect as $p ) {
			$p = rtrim( (string) $p, '/' );
			if ( '' !== $p ) {
				$this->protect[] = $p;
				$this->protect[] = str_replace( '/', '\\/', $p );
			}
		}
		$this->needles = array_values( array_unique( array_filter( $this->needles ) ) );
	}

	/**
	 * Add the regexes for one URL pair.
	 *
	 * @param string $from From URL.
	 * @param string $to   To URL.
	 * @return void
	 */
	private function add_url( $from, $to ) {
		$host = preg_replace( '#^[a-z][a-z0-9+.\-]*://#i', '', $from );
		$to_h = preg_replace( '#^[a-z][a-z0-9+.\-]*://#i', '', $to );
		if ( '' === $host ) {
			return;
		}
		// Not followed by more host or path-segment characters ("." only counts when a label follows).
		$tail = '(?![A-Za-z0-9_\-]|\.[A-Za-z0-9]|:\d)';

		// 1. Plain: http(s)://host/path.
		$this->regex[ '#https?://' . preg_quote( $host, '#' ) . $tail . '#i' ] = self::repl( $to );
		// 2. JSON-escaped: http(s):\/\/host\/path.
		$jhost = str_replace( '/', '\\/', $host );
		$this->regex[ '#https?:\\\\/\\\\/' . preg_quote( $jhost, '#' ) . $tail . '#i' ] = self::repl( str_replace( '/', '\\/', $to ) );
		// 3. URL-encoded: http(s)%3A%2F%2Fhost%2Fpath.
		$ehost = str_replace( '/', '%2F', $host );
		$this->regex[ '#https?%3A%2F%2F' . preg_quote( $ehost, '#' ) . $tail . '#i' ] = self::repl( str_replace( array( ':', '/' ), array( '%3A', '%2F' ), $to ) );
		// 4. Protocol-relative: //host/path (not preceded by ":" or a word character).
		$this->regex[ '#(?<![A-Za-z0-9:\\\\/])//' . preg_quote( $host, '#' ) . $tail . '#i' ] = self::repl( '//' . $to_h );

		$this->needles[] = strtolower( $host );
		$this->needles[] = strtolower( $jhost );
		$this->needles[] = strtolower( $ehost );
	}

	/**
	 * Escape a preg replacement.
	 *
	 * @param string $s Replacement.
	 * @return string
	 */
	private static function repl( $s ) {
		return addcslashes( (string) $s, '\\$' );
	}

	/**
	 * Whether this replacer does anything.
	 *
	 * @return bool
	 */
	public function active() {
		return ! empty( $this->regex ) || ! empty( $this->literal );
	}

	/**
	 * Rewrite one database value (serialized or not). Non-strings pass through.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	public function value( $value ) {
		if ( ! is_string( $value ) || '' === $value || ! $this->active() || ! $this->has_needle( $value ) ) {
			return $value;
		}
		$out = $this->rewrite( $value, 0 );
		if ( $out !== $value ) {
			++$this->changed;
		}
		return $out;
	}

	/**
	 * Fast path: any needle present (case-insensitive)?
	 *
	 * @param string $s String.
	 * @return bool
	 */
	private function has_needle( $s ) {
		foreach ( $this->needles as $n ) {
			if ( false !== stripos( $s, $n ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Rewrite a string that may be serialized.
	 *
	 * @param string $s     String.
	 * @param int    $depth Depth.
	 * @return string
	 */
	private function rewrite( $s, $depth ) {
		if ( $depth < self::MAX_DEPTH && self::looks_serialized( $s ) ) {
			$pos = 0;
			try {
				$out = $this->walk( $s, $pos, $depth + 1 );
				if ( strlen( $s ) === $pos ) {
					return $out;
				}
			} catch ( \UnexpectedValueException $e ) {
				unset( $e );
			}
			++$this->skipped;
			return $s;
		}
		return $this->plain( $s );
	}

	/**
	 * Plain-text rewrite.
	 *
	 * @param string $s String.
	 * @return string
	 */
	public function plain( $s ) {
		if ( ! $this->has_needle( $s ) ) {
			return $s;
		}
		$tokens = array();
		foreach ( $this->protect as $i => $p ) {
			if ( false !== stripos( $s, $p ) ) {
				$token            = "\x01HLXP" . $i . "\x01";
				$tokens[ $token ] = $p;
				$s                = str_ireplace( $p, $token, $s );
			}
		}
		if ( $this->regex ) {
			$r = preg_replace( array_keys( $this->regex ), array_values( $this->regex ), $s );
			if ( is_string( $r ) ) {
				$s = $r;
			}
		}
		if ( $this->literal ) {
			$s = strtr( $s, $this->literal );
		}
		if ( $tokens ) {
			$s = strtr( $s, $tokens );
		}
		return $s;
	}

	/**
	 * Cheap check that a string is a complete serialized value.
	 *
	 * @param string $s String.
	 * @return bool
	 */
	public static function looks_serialized( $s ) {
		$s = (string) $s;
		if ( strlen( $s ) < 4 ) {
			return 'N;' === $s;
		}
		if ( ':' !== $s[1] && 'N;' !== $s ) {
			return false;
		}
		$last = substr( $s, -1 );
		if ( ';' !== $last && '}' !== $last ) {
			return false;
		}
		return (bool) preg_match( '/^(?:[aOCs]:\d+:|[bid]:[0-9.E+\-]+;|N;|E:\d+:)/', $s );
	}

	/**
	 * Read digits up to a delimiter.
	 *
	 * @param string $s     Source.
	 * @param int    $pos   Position (moved past the delimiter).
	 * @param string $delim Delimiter.
	 * @return int
	 * @throws \UnexpectedValueException On malformed input.
	 */
	private static function read_int( $s, &$pos, $delim ) {
		$end = strpos( $s, $delim, $pos );
		if ( false === $end ) {
			throw new \UnexpectedValueException( 'int' );
		}
		$num = substr( $s, $pos, $end - $pos );
		if ( ! preg_match( '/^-?\d+$/', $num ) ) {
			throw new \UnexpectedValueException( 'int' );
		}
		$pos = $end + strlen( $delim );
		return (int) $num;
	}

	/**
	 * Expect a literal at the position.
	 *
	 * @param string $s   Source.
	 * @param int    $pos Position.
	 * @param string $lit Literal.
	 * @return void
	 * @throws \UnexpectedValueException On mismatch.
	 */
	private static function expect( $s, &$pos, $lit ) {
		if ( substr( $s, $pos, strlen( $lit ) ) !== $lit ) {
			throw new \UnexpectedValueException( 'expect' );
		}
		$pos += strlen( $lit );
	}

	/**
	 * Walk one serialized value starting at $pos and return its rewritten form.
	 *
	 * @param string $s     Source.
	 * @param int    $pos   Position (advanced).
	 * @param int    $depth Depth.
	 * @return string
	 * @throws \UnexpectedValueException On malformed input.
	 */
	private function walk( $s, &$pos, $depth ) {
		if ( $depth > self::MAX_DEPTH || ! isset( $s[ $pos ] ) ) {
			throw new \UnexpectedValueException( 'depth' );
		}
		$type = $s[ $pos ];
		switch ( $type ) {
			case 'N':
				self::expect( $s, $pos, 'N;' );
				return 'N;';
			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$end = strpos( $s, ';', $pos );
				if ( false === $end || ':' !== $s[ $pos + 1 ] ) {
					throw new \UnexpectedValueException( 'scalar' );
				}
				$tok = substr( $s, $pos, $end - $pos + 1 );
				$pos = $end + 1;
				return $tok;
			case 's':
				$pos += 2;
				$len  = self::read_int( $s, $pos, ':"' );
				if ( $len < 0 || $pos + $len + 2 > strlen( $s ) ) {
					throw new \UnexpectedValueException( 'strlen' );
				}
				$inner = substr( $s, $pos, $len );
				$pos  += $len;
				self::expect( $s, $pos, '";' );
				$new = $this->has_needle( $inner ) ? $this->rewrite( $inner, $depth ) : $inner;
				return 's:' . strlen( $new ) . ':"' . $new . '";';
			case 'E':
				$start = $pos;
				$pos  += 2;
				$len   = self::read_int( $s, $pos, ':"' );
				$pos  += $len;
				self::expect( $s, $pos, '";' );
				return substr( $s, $start, $pos - $start );
			case 'a':
				$pos += 2;
				$n    = self::read_int( $s, $pos, ':{' );
				$out  = 'a:' . $n . ':{';
				for ( $k = 0; $k < $n * 2; $k++ ) {
					// Keys are copied as they are (rewriting a key could collide).
					$out .= 0 === $k % 2 ? $this->copy_key( $s, $pos ) : $this->walk( $s, $pos, $depth + 1 );
				}
				self::expect( $s, $pos, '}' );
				return $out . '}';
			case 'O':
				$start = $pos;
				$pos  += 2;
				$clen  = self::read_int( $s, $pos, ':"' );
				$pos  += $clen;
				self::expect( $s, $pos, '":' );
				$head = substr( $s, $start, $pos - $start );
				$n    = self::read_int( $s, $pos, ':{' );
				$out  = $head . $n . ':{';
				for ( $k = 0; $k < $n * 2; $k++ ) {
					$out .= 0 === $k % 2 ? $this->copy_key( $s, $pos ) : $this->walk( $s, $pos, $depth + 1 );
				}
				self::expect( $s, $pos, '}' );
				return $out . '}';
			case 'C':
				$start = $pos;
				$pos  += 2;
				$clen  = self::read_int( $s, $pos, ':"' );
				$pos  += $clen;
				self::expect( $s, $pos, '":' );
				$head = substr( $s, $start, $pos - $start );
				$dlen = self::read_int( $s, $pos, ':{' );
				if ( $dlen < 0 || $pos + $dlen + 1 > strlen( $s ) ) {
					throw new \UnexpectedValueException( 'clen' );
				}
				$data = substr( $s, $pos, $dlen );
				$pos += $dlen;
				self::expect( $s, $pos, '}' );
				$new = $this->has_needle( $data ) ? $this->rewrite( $data, $depth ) : $data;
				return $head . strlen( $new ) . ':{' . $new . '}';
		}
		throw new \UnexpectedValueException( 'type' );
	}

	/**
	 * Copy an array/object key verbatim.
	 *
	 * @param string $s   Source.
	 * @param int    $pos Position.
	 * @return string
	 * @throws \UnexpectedValueException On malformed input.
	 */
	private function copy_key( $s, &$pos ) {
		if ( ! isset( $s[ $pos ] ) ) {
			throw new \UnexpectedValueException( 'key' );
		}
		if ( 'i' === $s[ $pos ] ) {
			$end = strpos( $s, ';', $pos );
			if ( false === $end ) {
				throw new \UnexpectedValueException( 'key' );
			}
			$tok = substr( $s, $pos, $end - $pos + 1 );
			$pos = $end + 1;
			return $tok;
		}
		if ( 's' === $s[ $pos ] ) {
			$start = $pos;
			$pos  += 2;
			$len   = self::read_int( $s, $pos, ':"' );
			$pos  += $len;
			self::expect( $s, $pos, '";' );
			return substr( $s, $start, $pos - $start );
		}
		throw new \UnexpectedValueException( 'key' );
	}
}
