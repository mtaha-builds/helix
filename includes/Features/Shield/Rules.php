<?php
/**
 * Firewall request rules (pure functions, unit-tested).
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

defined( 'ABSPATH' ) || exit;

/**
 * Conservative signatures for common attacks. They aim at clear attack payloads, not at every
 * possible variant, to keep false positives low; each rule can run in "log only" first.
 */
final class Rules {

	/**
	 * Max values inspected per request and max bytes per value.
	 */
	const MAX_VALUES = 300;
	const MAX_LEN    = 8192;

	/**
	 * SQL injection signatures.
	 */
	const SQLI = array(
		'/\bunion\b(?:\s|\/\*.*?\*\/|\+|%20)+(?:all(?:\s|\/\*.*?\*\/|\+)+)?select\b/is',
		'/\bselect\b[\s\S]{1,200}?\bfrom\b[\s\S]{0,60}?\b(?:information_schema|mysql\.user|pg_catalog|sqlite_master)\b/i',
		'/\b(?:sleep|benchmark|pg_sleep)\s*\(\s*\d+(?:\s*,[^)]{0,80})?\)/i',
		'/\bwaitfor\s+delay\s+\'/i',
		'/[\'"`)]\s*(?:or|and|\|\||&&)\s*[\'"(]?\s*\d+\s*[\'"]?\s*(?:=|<|>|like)\s*[\'"(]?\s*\d+/i',
		'/[\'"`]\s*(?:or|and)\s+[\'"]?[a-z0-9_]+[\'"]?\s*=\s*[\'"]?[a-z0-9_]+[\'"]?\s*(?:--|#|\/\*)/i',
		'/;\s*(?:drop|truncate|alter)\s+(?:table|database)\b/i',
		'/\b(?:load_file|extractvalue|updatexml)\s*\(/i',
		'/\binto\s+(?:out|dump)file\b/i',
		'/\bconcat(?:_ws)?\s*\([^)]{0,200}(?:0x[0-9a-f]{2,}|char\s*\()/i',
	);

	/**
	 * XSS signatures.
	 */
	const XSS = array(
		'/<\s*script\b[^>]*>/i',
		'/<\s*\/\s*script\s*>/i',
		'/\bjavascript\s*:\s*[a-z_$][\w$]*\s*\(/i',
		'/<[^>]{0,200}\bon(?:error|load|mouseover|focus|click|animationstart|toggle|pointerenter|begin)\s*=/i',
		'/<\s*(?:iframe|object|embed|svg|math|base)\b[^>]*>/i',
		'/\bdocument\s*\.\s*(?:cookie|domain|write)\b/i',
		'/\b(?:alert|prompt|confirm)\s*\(\s*(?:document|window|\d|[\'"`])/i',
	);

	/**
	 * Path traversal / local file inclusion.
	 */
	const TRAVERSAL = array(
		'#(?:\.\.[/\\\\]){2,}#',
		'#(?:%2e%2e|\.%2e|%2e\.)(?:%2f|%5c|/|\\\\)#i',
		'#(?:^|[/\\\\=])(?:etc/(?:passwd|shadow|hosts)|proc/self/environ|windows/win\.ini)\b#i',
		'#\b(?:php|phar|zip|data|expect|glob|file)://#i',
		'#(?:^|[/\\\\])wp-config\.php#i',
		'#%00|\x00#',
	);

	/**
	 * PHP object injection (serialized object or custom-serialized class).
	 */
	const OBJECT = '/(?:^|[;{"\s])[OC]:\+?\d+:"[A-Za-z_\\\\][A-Za-z0-9_\\\\]*":\d+:\{/';

	/**
	 * Dangerous upload names.
	 */
	const UPLOAD_NAME = '/\.(?:php\d?|phtml|phar|pht|phps|shtml|cgi|pl|asp|aspx|jsp)(?:\.|$)|^\.ht/i';

	/**
	 * Known attack tools and abusive crawlers (user agent).
	 */
	const BOTS = '/\b(?:sqlmap|nikto|wpscan|masscan|nmap\b|zgrab|acunetix|nessus|openvas|w3af|havij|dirbuster|gobuster|feroxbuster|nuclei|fimap|jorgee|morfeus|zmeu|netsparker|appscan|arachni|skipfish|wfuzz|ffuf|commix|hydra|medusa|xsstrike|brutus|libwww-perl|python-httpx\/0|go-http-client\/1\.1\s*$)/i';

	/**
	 * Flatten request values (keys and values), bounded.
	 *
	 * @param array $data Data.
	 * @param int   $depth Depth.
	 * @param array $out  Accumulator.
	 * @return string[]
	 */
	public static function flatten( $data, $depth = 0, array &$out = array() ) {
		if ( $depth > 6 || count( $out ) >= self::MAX_VALUES ) {
			return $out;
		}
		foreach ( (array) $data as $k => $v ) {
			if ( count( $out ) >= self::MAX_VALUES ) {
				break;
			}
			if ( is_string( $k ) && strlen( $k ) > 2 ) {
				$out[] = substr( $k, 0, 512 );
			}
			if ( is_array( $v ) ) {
				self::flatten( $v, $depth + 1, $out );
			} elseif ( is_scalar( $v ) ) {
				$s = (string) $v;
				if ( strlen( $s ) > 2 ) {
					$out[] = substr( $s, 0, self::MAX_LEN );
				}
			}
		}
		return $out;
	}

	/**
	 * Decode a value the way attackers encode it (URL, HTML entities, SQL comments squeezed).
	 *
	 * @param string $v Value.
	 * @return string
	 */
	public static function decode( $v ) {
		$v = (string) $v;
		for ( $i = 0; $i < 2 && false !== strpos( $v, '%' ); $i++ ) {
			$v = rawurldecode( $v );
		}
		if ( false !== strpos( $v, '&' ) ) {
			$v = html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return $v;
	}

	/**
	 * First matching pattern in a list, or ''.
	 *
	 * @param string   $value    Value.
	 * @param string[] $patterns Patterns.
	 * @return string Short match sample.
	 */
	public static function match_any( $value, array $patterns ) {
		foreach ( $patterns as $p ) {
			if ( preg_match( $p, $value, $m ) ) {
				return substr( $m[0], 0, 80 );
			}
		}
		return '';
	}

	/**
	 * Check values against a rule. Returns the sample that matched or ''.
	 *
	 * @param string   $rule   sqli|xss|traversal|object.
	 * @param string[] $values Values.
	 * @return string
	 */
	public static function check( $rule, array $values ) {
		foreach ( $values as $raw ) {
			$v = self::decode( $raw );
			switch ( $rule ) {
				case 'sqli':
					$hit = self::match_any( $v, self::SQLI );
					break;
				case 'xss':
					$hit = self::match_any( $v, self::XSS );
					break;
				case 'traversal':
					$hit = self::match_any( $v, self::TRAVERSAL );
					break;
				case 'object':
					$hit = preg_match( self::OBJECT, $raw, $m ) || preg_match( self::OBJECT, $v, $m ) ? substr( $m[0], 0, 80 ) : '';
					break;
				default:
					$hit = '';
			}
			if ( '' !== $hit ) {
				return $hit;
			}
		}
		return '';
	}

	/**
	 * Path part of a request URI checked for traversal.
	 *
	 * @param string $uri URI.
	 * @return string
	 */
	public static function check_path( $uri ) {
		$path = (string) wp_parse_url( 'http://x' . ( '/' === substr( (string) $uri, 0, 1 ) ? '' : '/' ) . $uri, PHP_URL_PATH );
		return self::match_any( self::decode( $path ), self::TRAVERSAL );
	}

	/**
	 * Uploaded file names that could run as code.
	 *
	 * @param array $files $_FILES.
	 * @return string The bad name or ''.
	 */
	public static function check_uploads( array $files ) {
		$names = array();
		foreach ( $files as $f ) {
			if ( isset( $f['name'] ) ) {
				foreach ( (array) $f['name'] as $n ) {
					if ( is_string( $n ) ) {
						$names[] = $n;
					}
				}
			}
			if ( isset( $f['tmp_name'] ) && is_string( $f['tmp_name'] ) && '' !== $f['tmp_name'] && is_readable( $f['tmp_name'] ) ) {
				$head = (string) file_get_contents( $f['tmp_name'], false, null, 0, 512 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( preg_match( '/<\?php|<\?=/i', $head ) && isset( $f['name'] ) && is_string( $f['name'] ) && ! preg_match( '/\.(?:txt|md|csv|json|xml|zip)$/i', $f['name'] ) ) {
					return $f['name'] . ' (PHP code inside)';
				}
			}
		}
		foreach ( $names as $n ) {
			if ( preg_match( self::UPLOAD_NAME, $n ) ) {
				return $n;
			}
		}
		return '';
	}

	/**
	 * User agent of a known attack tool.
	 *
	 * @param string $ua UA.
	 * @return string
	 */
	public static function check_bot( $ua ) {
		return preg_match( self::BOTS, (string) $ua, $m ) ? $m[0] : '';
	}

	/**
	 * XML-RPC system.multicall abuse: many calls in one request, or repeated login-probing methods.
	 *
	 * @param string $body Raw XML body.
	 * @return string
	 */
	public static function check_multicall( $body ) {
		$body = (string) $body;
		if ( false === stripos( $body, 'system.multicall' ) ) {
			return '';
		}
		$calls = preg_match_all( '#<name>\s*methodName\s*</name>#i', $body );
		$auth  = preg_match_all( '#<string>\s*(?:wp\.getUsersBlogs|wp\.getProfile|wp\.getUsers|wp\.getOptions|wp\.getCategories|metaWeblog\.getUsersBlogs|blogger\.getUsersBlogs)\s*</string>#i', $body );
		if ( $auth > 1 ) {
			/* translators: %d: count */
			return sprintf( 'system.multicall with %d login-probing calls', $auth );
		}
		if ( $calls > 20 ) {
			return sprintf( 'system.multicall with %d calls', $calls );
		}
		return '';
	}

	/**
	 * ?author=N user enumeration (front end, logged out).
	 *
	 * @param array $get $_GET.
	 * @return string
	 */
	public static function check_author_enum( array $get ) {
		if ( isset( $get['author'] ) && is_scalar( $get['author'] ) && preg_match( '/^\s*\d+/', (string) $get['author'] ) ) {
			return 'author=' . substr( (string) $get['author'], 0, 10 );
		}
		return '';
	}
}
