<?php
/**
 * Minimal POT generator for Helix (used when WP-CLI `wp i18n make-pot` is not available).
 *
 * Usage: php bin/make-pot.php [output]   (default languages/helix.pot)
 *
 * Extracts __(), _e(), _x(), _ex(), _n(), _nx(), esc_html__(), esc_html_e(), esc_html_x(),
 * esc_attr__(), esc_attr_e(), esc_attr_x() calls with the 'helix' text domain from PHP
 * (via the tokenizer) and from the React sources in assets/src (regex over the JS source),
 * including "translators:" comments.
 *
 * @package Helix
 */

// phpcs:disable

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$root   = dirname( __DIR__ );
$output = isset( $argv[1] ) ? $argv[1] : $root . '/languages/helix.pot';
$domain = 'helix';

$funcs = array(
	'__'          => array( 'msgid' ),
	'_e'          => array( 'msgid' ),
	'esc_html__'  => array( 'msgid' ),
	'esc_html_e'  => array( 'msgid' ),
	'esc_attr__'  => array( 'msgid' ),
	'esc_attr_e'  => array( 'msgid' ),
	'_x'          => array( 'msgid', 'context' ),
	'_ex'         => array( 'msgid', 'context' ),
	'esc_html_x'  => array( 'msgid', 'context' ),
	'esc_attr_x'  => array( 'msgid', 'context' ),
	'_n'          => array( 'msgid', 'plural', null ),
	'_nx'         => array( 'msgid', 'plural', null, 'context' ),
	'_n_noop'     => array( 'msgid', 'plural' ),
	'_nx_noop'    => array( 'msgid', 'plural', 'context' ),
);

$entries = array();

/**
 * Add an entry.
 */
function hlx_pot_add( array &$entries, array $e, $ref, $comment ) {
	$key = ( isset( $e['context'] ) ? $e['context'] . "\x04" : '' ) . $e['msgid'];
	if ( ! isset( $entries[ $key ] ) ) {
		$entries[ $key ] = $e + array(
			'refs'     => array(),
			'comments' => array(),
		);
	}
	$entries[ $key ]['refs'][] = $ref;
	if ( '' !== $comment && ! in_array( $comment, $entries[ $key ]['comments'], true ) ) {
		$entries[ $key ]['comments'][] = $comment;
	}
}

/**
 * Files below a directory.
 */
function hlx_pot_files( $dir, $ext ) {
	$out = array();
	if ( ! is_dir( $dir ) ) {
		return $out;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) {
		if ( preg_match( '/\.' . $ext . '$/', $f->getFilename() ) ) {
			$out[] = str_replace( '\\', '/', $f->getPathname() );
		}
	}
	sort( $out );
	return $out;
}

// PHP sources.
$php_files = array_merge( array( $root . '/helix.php', $root . '/uninstall.php' ), hlx_pot_files( $root . '/includes', 'php' ) );
foreach ( $php_files as $file ) {
	$tokens  = token_get_all( (string) file_get_contents( $file ) );
	$rel     = ltrim( substr( $file, strlen( str_replace( '\\', '/', $root ) ) ), '/' );
	$comment = '';
	$count   = count( $tokens );
	for ( $i = 0; $i < $count; $i++ ) {
		$t = $tokens[ $i ];
		if ( is_array( $t ) && T_COMMENT === $t[0] && preg_match( '/translators:\s*(.*?)\s*(\*\/)?$/is', $t[1], $cm ) ) {
			$comment = trim( preg_replace( '/\s*\n\s*\*?\s*/', ' ', $cm[1] ) );
			continue;
		}
		if ( ! is_array( $t ) || T_STRING !== $t[0] || ! isset( $funcs[ $t[1] ] ) ) {
			continue;
		}
		// Next non-whitespace must be "(".
		$j = $i + 1;
		while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
			++$j;
		}
		if ( $j >= $count || '(' !== $tokens[ $j ] ) {
			continue;
		}
		// Collect top-level arguments (only literal strings matter).
		$args  = array();
		$cur   = null;
		$depth = 0;
		$lit   = true;
		for ( $k = $j + 1; $k < $count; $k++ ) {
			$tk = $tokens[ $k ];
			if ( '(' === $tk || '[' === $tk || '{' === $tk ) {
				++$depth;
				$lit = false;
				continue;
			}
			if ( ')' === $tk || ']' === $tk || '}' === $tk ) {
				if ( 0 === $depth ) {
					$args[] = $lit ? $cur : null;
					break;
				}
				--$depth;
				continue;
			}
			if ( ',' === $tk && 0 === $depth ) {
				$args[] = $lit ? $cur : null;
				$cur    = null;
				$lit    = true;
				continue;
			}
			if ( is_array( $tk ) ) {
				if ( in_array( $tk[0], array( T_WHITESPACE, T_COMMENT ), true ) ) {
					if ( T_COMMENT === $tk[0] && preg_match( '/translators:\s*(.*?)\s*(\*\/)?$/is', $tk[1], $cm ) ) {
						$comment = trim( preg_replace( '/\s*\n\s*\*?\s*/', ' ', $cm[1] ) );
					}
					continue;
				}
				if ( T_CONSTANT_ENCAPSED_STRING === $tk[0] && null === $cur ) {
					$cur = eval( 'return ' . $tk[1] . ';' );
					continue;
				}
			}
			$lit = false;
		}
		$spec = $funcs[ $t[1] ];
		$dom  = isset( $args[ count( $spec ) ] ) ? $args[ count( $spec ) ] : null;
		if ( $domain !== $dom ) {
			$comment = '';
			continue;
		}
		$e = array();
		foreach ( $spec as $n => $field ) {
			if ( null !== $field ) {
				if ( ! isset( $args[ $n ] ) || ! is_string( $args[ $n ] ) ) {
					continue 2;
				}
				$e[ $field ] = $args[ $n ];
			}
		}
		hlx_pot_add( $entries, $e, $rel . ':' . $t[2], $comment );
		$comment = '';
	}
}

// JS sources: __( 'text', 'helix' ), _x( 'text', 'ctx', 'helix' ), _n( 's', 'p', n, 'helix' ).
$str = '(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")';
foreach ( hlx_pot_files( $root . '/assets/src', 'js' ) as $file ) {
	$src = (string) file_get_contents( $file );
	$rel = ltrim( substr( $file, strlen( str_replace( '\\', '/', $root ) ) ), '/' );
	$re  = '/(?:\/\*\s*translators:\s*((?:(?!\*\/).)*?)\s*\*\/\s*)?\b(__|_x|_n|_nx)\(\s*' . $str . '\s*(?:,\s*' . $str . '\s*)?(?:,\s*([^,()]+(?:\([^()]*\))?)\s*)?(?:,\s*' . $str . '\s*)?,\s*[\'"]' . $domain . '[\'"]\s*\)/s';
	if ( ! preg_match_all( $re, $src, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
		continue;
	}
	foreach ( $mm as $m ) {
		$fn   = $m[2][0];
		$a1   = stripcslashes( substr( $m[3][0], 1, -1 ) );
		$a2   = isset( $m[4] ) && '' !== $m[4][0] ? stripcslashes( substr( $m[4][0], 1, -1 ) ) : null;
		$a4   = isset( $m[6] ) && '' !== $m[6][0] ? stripcslashes( substr( $m[6][0], 1, -1 ) ) : null;
		$line = substr_count( substr( $src, 0, $m[0][1] ), "\n" ) + 1;
		$e    = array( 'msgid' => $a1 );
		if ( '_x' === $fn && null !== $a2 ) {
			$e['context'] = $a2;
		} elseif ( '_n' === $fn && null !== $a2 ) {
			$e['plural'] = $a2;
		} elseif ( '_nx' === $fn && null !== $a2 ) {
			$e['plural'] = $a2;
			if ( null !== $a4 ) {
				$e['context'] = $a4;
			}
		}
		$comment = isset( $m[1] ) && '' !== $m[1][0] ? trim( preg_replace( '/\s+/', ' ', $m[1][0] ) ) : '';
		hlx_pot_add( $entries, $e, $rel . ':' . $line, $comment );
	}
}

/**
 * PO string escaping.
 */
function hlx_pot_q( $s ) {
	$s = addcslashes( $s, "\\\"\t" );
	$s = str_replace( array( "\r\n", "\n" ), '\\n', $s );
	return '"' . $s . '"';
}

$out  = "# Copyright (C) " . gmdate( 'Y' ) . " Muhammad Taha\n";
$out .= "# This file is distributed under the GPL-3.0-or-later.\n";
$out .= "msgid \"\"\nmsgstr \"\"\n";
$out .= "\"Project-Id-Version: Helix 2.0.0\\n\"\n";
$out .= "\"Report-Msgid-Bugs-To: https://github.com/mtaha-builds\\n\"\n";
$out .= "\"POT-Creation-Date: " . gmdate( 'Y-m-d H:i' ) . "+0000\\n\"\n";
$out .= "\"MIME-Version: 1.0\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Content-Transfer-Encoding: 8bit\\n\"\n";
$out .= "\"PO-Revision-Date: YEAR-MO-DA HO:MI+ZONE\\n\"\n\"Last-Translator: FULL NAME <EMAIL@ADDRESS>\\n\"\n\"Language-Team: LANGUAGE <LL@li.org>\\n\"\n";
$out .= "\"X-Domain: helix\\n\"\n\n";

foreach ( $entries as $e ) {
	foreach ( $e['comments'] as $c ) {
		$out .= '#. translators: ' . $c . "\n";
	}
	$out .= '#: ' . implode( ' ', array_slice( array_unique( $e['refs'] ), 0, 12 ) ) . "\n";
	if ( preg_match( '/%(\d+\$)?[sdf]/', $e['msgid'] ) ) {
		$out .= "#, php-format\n";
	}
	if ( isset( $e['context'] ) ) {
		$out .= 'msgctxt ' . hlx_pot_q( $e['context'] ) . "\n";
	}
	$out .= 'msgid ' . hlx_pot_q( $e['msgid'] ) . "\n";
	if ( isset( $e['plural'] ) ) {
		$out .= 'msgid_plural ' . hlx_pot_q( $e['plural'] ) . "\nmsgstr[0] \"\"\nmsgstr[1] \"\"\n\n";
	} else {
		$out .= "msgstr \"\"\n\n";
	}
}

file_put_contents( $output, $out );
fwrite( STDOUT, count( $entries ) . " strings written to {$output}\n" );
