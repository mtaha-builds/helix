<?php
/**
 * Malware indicator patterns and the file walker used by the Security module.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Pattern-based indicators only. A match is never proof of an infection: legitimate code can
 * contain the same constructs, and real malware can avoid every pattern.
 */
final class CodeScanner {

	/**
	 * Largest file read, in bytes.
	 */
	const MAX_FILE_BYTES = 1048576;

	/**
	 * PHP-like extensions scanned inside plugins, themes and mu-plugins.
	 *
	 * @var string[]
	 */
	const CODE_EXTENSIONS = array( 'php', 'phtml', 'php5', 'php7', 'inc' );

	/**
	 * Extensions that the web server may execute as PHP (uploads check).
	 *
	 * @var string[]
	 */
	const PHP_EXTENSIONS = array( 'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'phps' );

	/**
	 * Other executable or script types that do not belong in the uploads folder.
	 *
	 * @var string[]
	 */
	const OTHER_EXECUTABLES = array( 'exe', 'sh', 'cgi', 'pl', 'py', 'bat', 'cmd', 'ps1', 'so', 'dll', 'jsp', 'asp', 'aspx' );

	/**
	 * Directory names never descended into.
	 *
	 * @var string[]
	 */
	const SKIP_DIRS = array( 'node_modules', '.git', '.svn', '.hg' );

	/**
	 * Pattern table: name => [ regex, confidence, severity, keyword prefilter ].
	 *
	 * Order matters: strong combinations first. Each pattern is reported at most once per file.
	 *
	 * @return array
	 */
	public static function patterns() {
		$req = '\$_(?:POST|GET|REQUEST|COOKIE|SERVER)\b';
		return array(
			'eval_decoded_request'    => array( '/\beval\s*\(\s*(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|hex2bin|rawurldecode|urldecode)\s*\(\s*(?:stripslashes\s*\(\s*)?' . $req . '/i', 'likely', 'high', 'eval' ),
			'eval_request'            => array( '/\b(?:eval|assert)\s*\(\s*(?:stripslashes\s*\(\s*)?' . $req . '/i', 'likely', 'high', '$_' ),
			'shell_request'           => array( '/\b(?:system|shell_exec|passthru|exec|popen|proc_open|pcntl_exec)\s*\(\s*(?:stripslashes\s*\(\s*)?\$_(?:POST|GET|REQUEST|COOKIE)\b/i', 'likely', 'high', '$_' ),
			'request_function_call'   => array( '/\$_(?:POST|GET|REQUEST|COOKIE)\s*\[\s*[^\]\r\n]{1,40}\]\s*\(/', 'likely', 'high', '$_' ),
			'create_function_request' => array( '/\bcreate_function\s*\([^;]{0,200}\$_(?:POST|GET|REQUEST|COOKIE)\b/i', 'likely', 'high', 'create_function' ),
			'eval_packed_chain'       => array( '/\beval\s*\(\s*(?:gzinflate|gzuncompress|gzdecode|str_rot13|strrev)\s*\(\s*(?:base64_decode|str_rot13|gzinflate|gzuncompress)\s*\(/i', 'likely', 'high', 'eval' ),
			'webshell_marker'         => array( '/\b(?:FilesMan|WSOsetcookie|WSOstripslashes|c99shell|c99_buff_prepare|r57shell|b374k)\b/', 'likely', 'high', '' ),
			'eval_base64'             => array( '/\beval\s*\(\s*base64_decode\s*\(/i', 'possible', 'medium', 'eval' ),
			'eval_decoder'            => array( '/\beval\s*\(\s*(?:gzinflate|gzuncompress|gzdecode|str_rot13|strrev|hex2bin|convert_uudecode)\s*\(/i', 'possible', 'medium', 'eval' ),
			'preg_replace_e'          => array( '/(?i:\bpreg_replace)\s*\(\s*(["\'])([^\w\s\\\\])[^"\'\r\n]{0,300}?\2[imsxuADSUXJ]*e[imsxuADSUXJ]*\1/', 'possible', 'medium', 'preg_replace' ),
			'globals_obfuscation'     => array( '/\$GLOBALS\s*\[\s*[\'"][^\'"\r\n]{1,40}[\'"]\s*\]\s*\[\s*\d+\s*\]\s*\(/', 'possible', 'medium', 'GLOBALS' ),
			'hex_escaped_string'      => array( '/(?:\\\\x[0-9a-fA-F]{2}){40,}/', 'possible', 'low', '\\x' ),
			'long_encoded_blob'       => array( '/["\'][A-Za-z0-9+\/]{3000,}={0,2}["\']/', 'possible', 'medium', '' ),
		);
	}

	/**
	 * Translated, human pattern names.
	 *
	 * @return array
	 */
	public static function labels() {
		return array(
			'eval_decoded_request'    => __( 'eval() of decoded request data', 'helix' ),
			'eval_request'            => __( 'eval()/assert() of request data', 'helix' ),
			'shell_request'           => __( 'Shell command built from request data', 'helix' ),
			'request_function_call'   => __( 'Function name taken from request data', 'helix' ),
			'create_function_request' => __( 'create_function() with request data', 'helix' ),
			'eval_packed_chain'       => __( 'eval() of a compressed and encoded payload', 'helix' ),
			'webshell_marker'         => __( 'Known web shell marker', 'helix' ),
			'eval_base64'             => __( 'eval(base64_decode(...))', 'helix' ),
			'eval_decoder'            => __( 'eval() of decoded data (gzinflate, str_rot13, ...)', 'helix' ),
			'preg_replace_e'          => __( 'preg_replace() with the /e modifier', 'helix' ),
			'globals_obfuscation'     => __( 'Obfuscated $GLOBALS function call', 'helix' ),
			'hex_escaped_string'      => __( 'Long hex-escaped string', 'helix' ),
			'long_encoded_blob'       => __( 'Long encoded blob next to a decode function', 'helix' ),
		);
	}

	/**
	 * Label of one pattern.
	 *
	 * @param string $name Pattern name.
	 * @return string
	 */
	public static function label( $name ) {
		$labels = self::labels();
		return isset( $labels[ $name ] ) ? $labels[ $name ] : (string) $name;
	}

	/**
	 * Scan one file. Returns matches (never the matched code) or an error code.
	 *
	 * @param string $abs Absolute path.
	 * @return array{status:string,matches:array} status: ok|large|unreadable
	 */
	public static function scan_file( $abs ) {
		$size = @filesize( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $size ) {
			return array(
				'status'  => 'unreadable',
				'matches' => array(),
			);
		}
		if ( $size > self::MAX_FILE_BYTES ) {
			return array(
				'status'  => 'large',
				'matches' => array(),
			);
		}
		$content = @file_get_contents( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			return array(
				'status'  => 'unreadable',
				'matches' => array(),
			);
		}
		return array(
			'status'  => 'ok',
			'matches' => self::scan_content( $content ),
		);
	}

	/**
	 * Scan a string of code.
	 *
	 * @param string $content Content.
	 * @return array List of [ pattern, line, count, confidence, severity ].
	 */
	public static function scan_content( $content ) {
		$content = (string) $content;
		$matches = array();
		if ( '' === $content ) {
			return $matches;
		}
		$has_decoder = (bool) preg_match( '/\b(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|eval|assert|create_function)\s*\(/i', $content );
		foreach ( self::patterns() as $name => $def ) {
			list( $regex, $confidence, $severity, $keyword ) = $def;
			if ( '' !== $keyword && false === stripos( $content, $keyword ) ) {
				continue;
			}
			if ( 'long_encoded_blob' === $name && ! $has_decoder ) {
				continue;
			}
			$found = @preg_match_all( $regex, $content, $all, PREG_OFFSET_CAPTURE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $found ) {
				continue;
			}
			$offset    = (int) $all[0][0][1];
			$matches[] = array(
				'pattern'    => $name,
				'line'       => substr_count( substr( $content, 0, $offset ), "\n" ) + 1,
				'count'      => (int) $found,
				'confidence' => $confidence,
				'severity'   => $severity,
			);
		}
		return $matches;
	}

	/**
	 * Whether a small PHP file only contains comments (e.g. "Silence is golden" index files).
	 *
	 * @param string $abs Absolute path.
	 * @return bool
	 */
	public static function is_benign_stub( $abs ) {
		$size = @filesize( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $size || $size > 2048 ) {
			return false;
		}
		$content = @file_get_contents( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $content ) {
			return false;
		}
		if ( function_exists( 'token_get_all' ) ) {
			$tokens = @token_get_all( $content ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			foreach ( $tokens as $token ) {
				if ( is_array( $token ) ) {
					if ( in_array( $token[0], array( T_OPEN_TAG, T_CLOSE_TAG, T_COMMENT, T_DOC_COMMENT, T_WHITESPACE ), true ) ) {
						continue;
					}
					if ( T_INLINE_HTML === $token[0] && '' === trim( $token[1] ) ) {
						continue;
					}
					if ( T_EXIT === $token[0] ) {
						continue;
					}
					return false;
				}
				if ( ';' === $token ) {
					continue;
				}
				return false;
			}
			return true;
		}
		$stripped = preg_replace( '#/\*.*?\*/|//[^\n]*|\#[^\n]*|<\?php|\?>|\b(?:exit|die)\s*;|\s+#s', '', $content );
		return '' === trim( (string) $stripped );
	}

	/**
	 * List files below a directory, sorted, filtered by extension.
	 *
	 * @param string   $dir        Absolute directory.
	 * @param bool     $recursive  Recurse into sub-directories.
	 * @param string[] $extensions Lowercase extensions; empty = all.
	 * @param string[] $skip_paths Normalised absolute paths (lowercase on Windows) to skip.
	 * @param int      $limit      Maximum number of files returned.
	 * @return string[]
	 */
	public static function list_files( $dir, $recursive, array $extensions, array $skip_paths = array(), $limit = 50000 ) {
		$out = array();
		if ( ! is_dir( $dir ) || ! is_readable( $dir ) ) {
			return $out;
		}
		if ( ! $recursive ) {
			$items = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			foreach ( (array) $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = rtrim( str_replace( '\\', '/', $dir ), '/' ) . '/' . $item;
				if ( is_file( $path ) && self::ext_ok( $item, $extensions ) ) {
					$out[] = $path;
				}
			}
			sort( $out, SORT_STRING );
			return $out;
		}
		$skip  = array_flip( $skip_paths );
		$stack = array( rtrim( str_replace( '\\', '/', $dir ), '/' ) );
		while ( $stack ) {
			$current = array_pop( $stack );
			$items   = @scandir( $current ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! is_array( $items ) ) {
				continue;
			}
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$path = $current . '/' . $item;
				if ( self::ext_ok( $item, $extensions ) && is_file( $path ) ) {
					$out[] = $path;
					if ( count( $out ) >= $limit ) {
						break 2;
					}
					continue;
				}
				if ( in_array( $item, self::SKIP_DIRS, true ) || ! is_dir( $path ) || is_link( $path ) ) {
					continue;
				}
				if ( $skip && isset( $skip[ self::cmp_path( $path ) ] ) ) {
					continue;
				}
				$stack[] = $path;
			}
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Path normalised for comparisons.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function cmp_path( $path ) {
		$path = rtrim( str_replace( '\\', '/', (string) $path ), '/' );
		return 'Windows' === PHP_OS_FAMILY ? strtolower( $path ) : $path;
	}

	/**
	 * Extension filter.
	 *
	 * @param string   $name       File name.
	 * @param string[] $extensions Extensions.
	 * @return bool
	 */
	private static function ext_ok( $name, array $extensions ) {
		if ( empty( $extensions ) ) {
			return true;
		}
		$ext = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		return in_array( $ext, $extensions, true );
	}

	/**
	 * Extension of a file name, lowercase.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function ext( $name ) {
		return strtolower( (string) pathinfo( (string) $name, PATHINFO_EXTENSION ) );
	}
}
