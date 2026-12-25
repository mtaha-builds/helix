<?php
/**
 * Dependency-free PDF 1.4 writer.
 *
 * Uses the standard Type 1 fonts (Helvetica, Helvetica-Bold, Helvetica-Oblique, Courier) with
 * WinAnsiEncoding, so no font files are embedded. Text is measured with the Adobe font
 * metrics below, wrapped, and laid out top-to-bottom with automatic page breaks. Coordinates
 * in the public API are in points from the top-left corner of the page.
 *
 * @package Helix
 */

namespace Helix\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal layout engine + PDF serializer.
 */
final class PdfWriter {

	/**
	 * A4 width in points.
	 */
	const PAGE_W = 595.28;

	/**
	 * A4 height in points.
	 */
	const PAGE_H = 841.89;

	/**
	 * Helvetica widths for WinAnsi codes 32..255 (Adobe AFM).
	 *
	 * @var int[]
	 */
	const HELVETICA = array(
		278,
		278,
		355,
		556,
		556,
		889,
		667,
		191,
		333,
		333,
		389,
		584,
		278,
		333,
		278,
		278, // 32-47
		556,
		556,
		556,
		556,
		556,
		556,
		556,
		556,
		556,
		556,
		278,
		278,
		584,
		584,
		584,
		556, // 48-63
		1015,
		667,
		667,
		722,
		722,
		667,
		611,
		778,
		722,
		278,
		500,
		667,
		556,
		833,
		722,
		778, // 64-79
		667,
		778,
		722,
		667,
		611,
		722,
		667,
		944,
		667,
		667,
		611,
		278,
		278,
		278,
		469,
		556, // 80-95
		333,
		556,
		556,
		500,
		556,
		556,
		278,
		556,
		556,
		222,
		222,
		500,
		222,
		833,
		556,
		556, // 96-111
		556,
		556,
		333,
		500,
		278,
		556,
		500,
		722,
		500,
		500,
		500,
		334,
		260,
		334,
		584,
		350, // 112-127
		556,
		350,
		222,
		556,
		333,
		1000,
		556,
		556,
		333,
		1000,
		667,
		333,
		1000,
		350,
		611,
		350, // 128-143
		350,
		222,
		222,
		333,
		333,
		350,
		556,
		1000,
		333,
		1000,
		500,
		333,
		944,
		350,
		500,
		667, // 144-159
		278,
		333,
		556,
		556,
		556,
		556,
		260,
		556,
		333,
		737,
		370,
		556,
		584,
		333,
		737,
		333, // 160-175
		400,
		584,
		333,
		333,
		333,
		556,
		537,
		278,
		333,
		333,
		365,
		556,
		834,
		834,
		834,
		611, // 176-191
		667,
		667,
		667,
		667,
		667,
		667,
		1000,
		722,
		667,
		667,
		667,
		667,
		278,
		278,
		278,
		278, // 192-207
		722,
		722,
		778,
		778,
		778,
		778,
		778,
		584,
		778,
		722,
		722,
		722,
		722,
		667,
		667,
		611, // 208-223
		556,
		556,
		556,
		556,
		556,
		556,
		889,
		500,
		556,
		556,
		556,
		556,
		278,
		278,
		278,
		278, // 224-239
		556,
		556,
		556,
		556,
		556,
		556,
		556,
		584,
		611,
		556,
		556,
		556,
		556,
		500,
		556,
		500, // 240-255
	);

	/**
	 * Helvetica-Bold widths for WinAnsi codes 32..255 (Adobe AFM).
	 *
	 * @var int[]
	 */
	const HELVETICA_BOLD = array(
		278,
		333,
		474,
		556,
		556,
		889,
		722,
		238,
		333,
		333,
		389,
		584,
		278,
		333,
		278,
		278, // 32-47
		556,
		556,
		556,
		556,
		556,
		556,
		556,
		556,
		556,
		556,
		333,
		333,
		584,
		584,
		584,
		611, // 48-63
		975,
		722,
		722,
		722,
		722,
		667,
		611,
		778,
		722,
		278,
		556,
		722,
		611,
		833,
		722,
		778, // 64-79
		667,
		778,
		722,
		667,
		611,
		722,
		667,
		944,
		667,
		667,
		611,
		333,
		278,
		333,
		584,
		556, // 80-95
		333,
		556,
		611,
		556,
		611,
		556,
		333,
		611,
		611,
		278,
		278,
		556,
		278,
		889,
		611,
		611, // 96-111
		611,
		611,
		389,
		556,
		333,
		611,
		556,
		778,
		556,
		556,
		500,
		389,
		280,
		389,
		584,
		350, // 112-127
		556,
		350,
		278,
		556,
		500,
		1000,
		556,
		556,
		333,
		1000,
		667,
		333,
		1000,
		350,
		611,
		350, // 128-143
		350,
		278,
		278,
		500,
		500,
		350,
		556,
		1000,
		333,
		1000,
		556,
		333,
		944,
		350,
		500,
		667, // 144-159
		278,
		333,
		556,
		556,
		556,
		556,
		280,
		556,
		333,
		737,
		370,
		556,
		584,
		333,
		737,
		333, // 160-175
		400,
		584,
		333,
		333,
		333,
		611,
		556,
		278,
		333,
		333,
		365,
		556,
		834,
		834,
		834,
		611, // 176-191
		722,
		722,
		722,
		722,
		722,
		722,
		1000,
		722,
		667,
		667,
		667,
		667,
		278,
		278,
		278,
		278, // 192-207
		722,
		722,
		778,
		778,
		778,
		778,
		778,
		584,
		778,
		722,
		722,
		722,
		722,
		667,
		667,
		611, // 208-223
		556,
		556,
		556,
		556,
		556,
		556,
		889,
		556,
		556,
		556,
		556,
		556,
		278,
		278,
		278,
		278, // 224-239
		611,
		611,
		611,
		611,
		611,
		611,
		611,
		584,
		611,
		611,
		611,
		611,
		611,
		556,
		611,
		556, // 240-255
	);

	/**
	 * Unicode code points that WinAnsi (cp1252) maps into 0x80..0x9F.
	 *
	 * @var array
	 */
	const CP1252 = array(
		0x20AC => 0x80,
		0x201A => 0x82,
		0x0192 => 0x83,
		0x201E => 0x84,
		0x2026 => 0x85,
		0x2020 => 0x86,
		0x2021 => 0x87,
		0x02C6 => 0x88,
		0x2030 => 0x89,
		0x0160 => 0x8A,
		0x2039 => 0x8B,
		0x0152 => 0x8C,
		0x017D => 0x8E,
		0x2018 => 0x91,
		0x2019 => 0x92,
		0x201C => 0x93,
		0x201D => 0x94,
		0x2022 => 0x95,
		0x2013 => 0x96,
		0x2014 => 0x97,
		0x02DC => 0x98,
		0x2122 => 0x99,
		0x0161 => 0x9A,
		0x203A => 0x9B,
		0x0153 => 0x9C,
		0x017E => 0x9E,
		0x0178 => 0x9F,
	);

	/**
	 * Transliterations for common characters outside WinAnsi.
	 *
	 * @var array
	 */
	const TRANSLIT = array(
		0x2190 => '<-',
		0x2192 => '->',
		0x2194 => '<->',
		0x21D2 => '=>',
		0x2212 => '-',
		0x2010 => '-',
		0x2011 => '-',
		0x2012 => '-',
		0x2015 => '-',
		0x2264 => '<=',
		0x2265 => '>=',
		0x2260 => '!=',
		0x2248 => '~',
		0x221E => 'inf',
		0x2713 => 'v',
		0x2714 => 'v',
		0x2717 => 'x',
		0x2718 => 'x',
		0x2715 => 'x',
		0x00A0 => ' ',
		0x2002 => ' ',
		0x2003 => ' ',
		0x2009 => ' ',
		0x200A => ' ',
		0x202F => ' ',
		0x200B => '',
		0x200C => '',
		0x200D => '',
		0xFEFF => '',
		0x2032 => "'",
		0x2033 => '"',
		0x201B => "'",
		0x201F => '"',
		0x2039 => '<',
		0x25CF => '*',
		0x25A0 => '*',
		0x25C6 => '*',
		0x2B22 => '*',
		0x25B2 => '^',
		0x24D8 => 'i',
		0x2139 => 'i',
		0x0131 => 'i',
		0x0141 => 'L',
		0x0142 => 'l',
		0x0110 => 'D',
		0x0111 => 'd',
	);

	/**
	 * Font resources: style => [ resource name, base font ].
	 *
	 * @var array
	 */
	const FONTS = array(
		'regular' => array( 'F1', 'Helvetica' ),
		'bold'    => array( 'F2', 'Helvetica-Bold' ),
		'italic'  => array( 'F3', 'Helvetica-Oblique' ),
		'mono'    => array( 'F4', 'Courier' ),
	);

	/**
	 * Page content streams.
	 *
	 * @var string[]
	 */
	private $pages = array();

	/**
	 * Current page index.
	 *
	 * @var int
	 */
	private $page = -1;

	/**
	 * Cursor (points from the top).
	 *
	 * @var float
	 */
	private $y = 0.0;

	/**
	 * Margins.
	 *
	 * @var array
	 */
	private $margin = array(
		'left'   => 48.0,
		'right'  => 48.0,
		'top'    => 70.0,
		'bottom' => 64.0,
	);

	/**
	 * Document metadata and running header/footer.
	 *
	 * @var array
	 */
	private $meta = array();

	/**
	 * Callback invoked after an automatic page break (e.g. repeat a table header).
	 *
	 * @var callable|null
	 */
	private $on_break = null;

	/**
	 * Constructor.
	 *
	 * @param array $meta { title, subject, author, keywords, header_left, header_right,
	 *                    footer_left, accent (#hex), skip_header_first (bool) }.
	 */
	public function __construct( array $meta = array() ) {
		$this->meta = array_merge(
			array(
				'title'             => '',
				'subject'           => '',
				'author'            => '',
				'keywords'          => '',
				'creator'           => 'Helix',
				'header_left'       => '',
				'header_right'      => '',
				'footer_left'       => '',
				'accent'            => '#4338CA',
				'skip_header_first' => false,
				/* translators: 1: current page, 2: total pages */
				'page_label'        => 'Page %1$d of %2$d',
			),
			$meta
		);
	}

	// Text encoding and metrics.

	/**
	 * Convert UTF-8 text to WinAnsi (cp1252) bytes, transliterating where needed.
	 *
	 * @param string $text UTF-8 text.
	 * @return string Single-byte string.
	 */
	public static function encode( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return '';
		}
		if ( ! preg_match( '/[^\x20-\x7E]/', $text ) ) {
			return $text;
		}
		// Normalise line breaks and tabs.
		$text = str_replace( array( "\r\n", "\r", "\t" ), array( "\n", "\n", '    ' ), $text );
		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $text, 'UTF-8' ) ) {
			// Not UTF-8: treat as Latin-1 bytes.
			$text = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $text, 'UTF-8', 'ISO-8859-1' ) : preg_replace( '/[^\x20-\x7E\n]/', '?', $text );
		}
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return (string) preg_replace( '/[^\x20-\x7E\n]/', '?', $text );
		}
		$out = '';
		foreach ( $chars as $char ) {
			$cp = self::codepoint( $char );
			if ( 10 === $cp ) {
				$out .= "\n";
			} elseif ( $cp >= 0x20 && $cp <= 0x7E ) {
				$out .= $char;
			} elseif ( $cp >= 0xA0 && $cp <= 0xFF ) {
				$out .= chr( $cp );
			} elseif ( isset( self::CP1252[ $cp ] ) ) {
				$out .= chr( self::CP1252[ $cp ] );
			} elseif ( isset( self::TRANSLIT[ $cp ] ) ) {
				$out .= self::TRANSLIT[ $cp ];
			} elseif ( $cp < 0x20 || ( $cp >= 0x7F && $cp < 0xA0 ) ) {
				continue; // Control characters.
			} else {
				$out .= self::transliterate( $char );
			}
		}
		return $out;
	}

	/**
	 * Unicode code point of one UTF-8 character.
	 *
	 * @param string $char Character.
	 * @return int
	 */
	private static function codepoint( $char ) {
		if ( function_exists( 'mb_ord' ) ) {
			$cp = mb_ord( $char, 'UTF-8' );
			return false === $cp ? 0x3F : (int) $cp;
		}
		$bytes = array_values( unpack( 'C*', $char ) );
		$n     = count( $bytes );
		if ( 1 === $n ) {
			return $bytes[0];
		}
		if ( 2 === $n ) {
			return ( ( $bytes[0] & 0x1F ) << 6 ) | ( $bytes[1] & 0x3F );
		}
		if ( 3 === $n ) {
			return ( ( $bytes[0] & 0x0F ) << 12 ) | ( ( $bytes[1] & 0x3F ) << 6 ) | ( $bytes[2] & 0x3F );
		}
		return ( ( $bytes[0] & 0x07 ) << 18 ) | ( ( $bytes[1] & 0x3F ) << 12 ) | ( ( $bytes[2] & 0x3F ) << 6 ) | ( $bytes[3] & 0x3F );
	}

	/**
	 * Best-effort ASCII fallback for one character outside WinAnsi.
	 *
	 * @param string $char UTF-8 character.
	 * @return string
	 */
	private static function transliterate( $char ) {
		if ( function_exists( 'remove_accents' ) ) {
			$plain = remove_accents( $char );
			if ( $plain !== $char && preg_match( '/^[\x20-\x7E]+$/', $plain ) ) {
				return $plain;
			}
		}
		if ( function_exists( 'iconv' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$ascii = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $char );
			if ( is_string( $ascii ) && '' !== $ascii && preg_match( '/^[\x20-\x7E]+$/', $ascii ) && '?' !== $ascii ) {
				return $ascii;
			}
		}
		return '?';
	}

	/**
	 * Width of encoded text in points.
	 *
	 * @param string $encoded WinAnsi bytes.
	 * @param string $style   regular|bold|italic|mono.
	 * @param float  $size    Font size.
	 * @return float
	 */
	public static function encoded_width( $encoded, $style, $size ) {
		$len = strlen( $encoded );
		if ( 'mono' === $style ) {
			return $len * 600 * $size / 1000;
		}
		$table = 'bold' === $style ? self::HELVETICA_BOLD : self::HELVETICA;
		$w     = 0;
		for ( $i = 0; $i < $len; $i++ ) {
			$code = ord( $encoded[ $i ] );
			$w   += ( $code >= 32 ) ? $table[ $code - 32 ] : 0;
		}
		return $w * $size / 1000;
	}

	/**
	 * Width of UTF-8 text in points.
	 *
	 * @param string $text  Text.
	 * @param string $style Style.
	 * @param float  $size  Size.
	 * @return float
	 */
	public static function width( $text, $style = 'regular', $size = 10.0 ) {
		return self::encoded_width( self::encode( $text ), $style, $size );
	}

	/**
	 * Wrap UTF-8 text into encoded lines that fit a width.
	 *
	 * @param string $text  Text.
	 * @param string $style Style.
	 * @param float  $size  Size.
	 * @param float  $max_w Max width.
	 * @return string[] Encoded lines.
	 */
	public static function wrap( $text, $style, $size, $max_w ) {
		$encoded = self::encode( $text );
		$lines   = array();
		$space   = self::encoded_width( ' ', $style, $size );
		foreach ( explode( "\n", $encoded ) as $para ) {
			$words = explode( ' ', $para );
			$line  = '';
			$lw    = 0.0;
			foreach ( $words as $word ) {
				if ( '' === $word ) {
					// Preserve runs of spaces modestly (indentation in code-like text).
					if ( '' !== $line ) {
						$line .= ' ';
						$lw   += $space;
					}
					continue;
				}
				$ww = self::encoded_width( $word, $style, $size );
				if ( $ww > $max_w ) {
					// Break a long word (URL, path, hash) at character level.
					if ( '' !== $line ) {
						$lines[] = rtrim( $line );
						$line    = '';
						$lw      = 0.0;
					}
					$chunk = '';
					$cw    = 0.0;
					$len   = strlen( $word );
					for ( $i = 0; $i < $len; $i++ ) {
						$c  = $word[ $i ];
						$w1 = self::encoded_width( $c, $style, $size );
						if ( $cw + $w1 > $max_w && '' !== $chunk ) {
							$lines[] = $chunk;
							$chunk   = '';
							$cw      = 0.0;
						}
						$chunk .= $c;
						$cw    += $w1;
					}
					$line = $chunk;
					$lw   = $cw;
					continue;
				}
				if ( '' === $line ) {
					$line = $word;
					$lw   = $ww;
				} elseif ( $lw + $space + $ww <= $max_w ) {
					$line .= ' ' . $word;
					$lw   += $space + $ww;
				} else {
					$lines[] = rtrim( $line );
					$line    = $word;
					$lw      = $ww;
				}
			}
			$lines[] = rtrim( $line );
		}
		return $lines;
	}

	/**
	 * Escape an encoded string for a PDF literal string.
	 *
	 * @param string $encoded Bytes.
	 * @return string
	 */
	public static function escape( $encoded ) {
		return strtr(
			(string) $encoded,
			array(
				'\\' => '\\\\',
				'('  => '\\(',
				')'  => '\\)',
				"\r" => '\\r',
				"\n" => '\\n',
			)
		);
	}

	/**
	 * Format a number for PDF operators.
	 *
	 * @param float $n Number.
	 * @return string
	 */
	private static function n( $n ) {
		$s = sprintf( '%.2F', (float) $n );
		$s = rtrim( rtrim( $s, '0' ), '.' );
		return '' === $s || '-0' === $s ? '0' : $s;
	}

	/**
	 * Colour operator operands from #rrggbb.
	 *
	 * @param string $hex Colour.
	 * @return string "r g b"
	 */
	private static function rgb( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( ! preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			$hex = '000000';
		}
		$r = hexdec( substr( $hex, 0, 2 ) ) / 255;
		$g = hexdec( substr( $hex, 2, 2 ) ) / 255;
		$b = hexdec( substr( $hex, 4, 2 ) ) / 255;
		return sprintf( '%.3F %.3F %.3F', $r, $g, $b );
	}

	// Pages and primitives.

	/**
	 * Start a new page.
	 *
	 * @return void
	 */
	public function add_page() {
		$this->pages[] = '';
		$this->page    = count( $this->pages ) - 1;
		$this->y       = $this->margin['top'];
	}

	/**
	 * Number of pages.
	 *
	 * @return int
	 */
	public function page_count() {
		return count( $this->pages );
	}

	/**
	 * Append raw operators to the current page.
	 *
	 * @param string $ops Operators.
	 * @return void
	 */
	private function out( $ops ) {
		if ( $this->page < 0 ) {
			$this->add_page();
		}
		$this->pages[ $this->page ] .= $ops . "\n";
	}

	/**
	 * Left content edge.
	 *
	 * @return float
	 */
	public function left() {
		return $this->margin['left'];
	}

	/**
	 * Content width.
	 *
	 * @return float
	 */
	public function content_width() {
		return self::PAGE_W - $this->margin['left'] - $this->margin['right'];
	}

	/**
	 * Cursor.
	 *
	 * @return float
	 */
	public function get_y() {
		return $this->y;
	}

	/**
	 * Set cursor.
	 *
	 * @param float $y Y.
	 * @return void
	 */
	public function set_y( $y ) {
		$this->y = (float) $y;
	}

	/**
	 * Bottom limit of the content area.
	 *
	 * @return float
	 */
	public function bottom() {
		return self::PAGE_H - $this->margin['bottom'];
	}

	/**
	 * Break the page when less than $h points remain.
	 *
	 * @param float $h Needed height.
	 * @return bool Whether a page break happened.
	 */
	public function ensure( $h ) {
		if ( $this->page < 0 ) {
			$this->add_page();
		}
		if ( $this->y + $h > $this->bottom() ) {
			$this->add_page();
			if ( is_callable( $this->on_break ) ) {
				call_user_func( $this->on_break, $this );
			}
			return true;
		}
		return false;
	}

	/**
	 * Vertical space.
	 *
	 * @param float $h Points.
	 * @return void
	 */
	public function space( $h ) {
		$this->y += (float) $h;
	}

	/**
	 * Draw encoded text with its baseline at $baseline.
	 *
	 * @param float  $x        X.
	 * @param float  $baseline Baseline (from top).
	 * @param string $encoded  WinAnsi bytes.
	 * @param string $style    Style.
	 * @param float  $size     Size.
	 * @param string $color    Colour.
	 * @return void
	 */
	public function raw_text( $x, $baseline, $encoded, $style = 'regular', $size = 10.0, $color = '#1F2937' ) {
		if ( '' === $encoded ) {
			return;
		}
		$font = isset( self::FONTS[ $style ] ) ? self::FONTS[ $style ][0] : 'F1';
		$this->out(
			sprintf(
				'BT /%s %s Tf %s rg %s %s Td (%s) Tj ET',
				$font,
				self::n( $size ),
				self::rgb( $color ),
				self::n( $x ),
				self::n( self::PAGE_H - $baseline ),
				self::escape( $encoded )
			)
		);
	}

	/**
	 * Draw UTF-8 text (no wrapping) with its top at $y. Returns the drawn width.
	 *
	 * @param float  $x     X.
	 * @param float  $y     Top.
	 * @param string $text  Text.
	 * @param string $style Style.
	 * @param float  $size  Size.
	 * @param string $color Colour.
	 * @param string $align left|right|center (x is the anchor).
	 * @return float
	 */
	public function text( $x, $y, $text, $style = 'regular', $size = 10.0, $color = '#1F2937', $align = 'left' ) {
		$encoded = str_replace( "\n", ' ', self::encode( $text ) );
		$w       = self::encoded_width( $encoded, $style, $size );
		if ( 'right' === $align ) {
			$x -= $w;
		} elseif ( 'center' === $align ) {
			$x -= $w / 2;
		}
		$this->raw_text( $x, $y + $size * 0.8, $encoded, $style, $size, $color );
		return $w;
	}

	/**
	 * Filled and/or stroked rectangle (top-left origin).
	 *
	 * @param float       $x      X.
	 * @param float       $y      Top.
	 * @param float       $w      Width.
	 * @param float       $h      Height.
	 * @param string|null $fill   Fill colour.
	 * @param string|null $stroke Stroke colour.
	 * @param float       $lw     Line width.
	 * @return void
	 */
	public function rect( $x, $y, $w, $h, $fill = null, $stroke = null, $lw = 0.6 ) {
		$path = sprintf( '%s %s %s %s re', self::n( $x ), self::n( self::PAGE_H - $y - $h ), self::n( $w ), self::n( $h ) );
		$this->paint( $path, $fill, $stroke, $lw );
	}

	/**
	 * Rounded rectangle.
	 *
	 * @param float       $x      X.
	 * @param float       $y      Top.
	 * @param float       $w      Width.
	 * @param float       $h      Height.
	 * @param float       $r      Radius.
	 * @param string|null $fill   Fill.
	 * @param string|null $stroke Stroke.
	 * @param float       $lw     Line width.
	 * @return void
	 */
	public function round_rect( $x, $y, $w, $h, $r, $fill = null, $stroke = null, $lw = 0.6 ) {
		$r  = max( 0.0, min( (float) $r, $w / 2, $h / 2 ) );
		$k  = 0.5523 * $r;
		$x0 = $x;
		$x1 = $x + $w;
		$y0 = self::PAGE_H - $y - $h; // Bottom.
		$y1 = self::PAGE_H - $y;      // Top.
		$p  = array(
			sprintf( '%s %s m', self::n( $x0 + $r ), self::n( $y0 ) ),
			sprintf( '%s %s l', self::n( $x1 - $r ), self::n( $y0 ) ),
			sprintf( '%s %s %s %s %s %s c', self::n( $x1 - $r + $k ), self::n( $y0 ), self::n( $x1 ), self::n( $y0 + $r - $k ), self::n( $x1 ), self::n( $y0 + $r ) ),
			sprintf( '%s %s l', self::n( $x1 ), self::n( $y1 - $r ) ),
			sprintf( '%s %s %s %s %s %s c', self::n( $x1 ), self::n( $y1 - $r + $k ), self::n( $x1 - $r + $k ), self::n( $y1 ), self::n( $x1 - $r ), self::n( $y1 ) ),
			sprintf( '%s %s l', self::n( $x0 + $r ), self::n( $y1 ) ),
			sprintf( '%s %s %s %s %s %s c', self::n( $x0 + $r - $k ), self::n( $y1 ), self::n( $x0 ), self::n( $y1 - $r + $k ), self::n( $x0 ), self::n( $y1 - $r ) ),
			sprintf( '%s %s l', self::n( $x0 ), self::n( $y0 + $r ) ),
			sprintf( '%s %s %s %s %s %s c', self::n( $x0 ), self::n( $y0 + $r - $k ), self::n( $x0 + $r - $k ), self::n( $y0 ), self::n( $x0 + $r ), self::n( $y0 ) ),
			'h',
		);
		$this->paint( implode( ' ', $p ), $fill, $stroke, $lw );
	}

	/**
	 * Paint a path.
	 *
	 * @param string      $path   Path operators.
	 * @param string|null $fill   Fill.
	 * @param string|null $stroke Stroke.
	 * @param float       $lw     Line width.
	 * @return void
	 */
	private function paint( $path, $fill, $stroke, $lw ) {
		$ops = 'q ';
		if ( $fill ) {
			$ops .= self::rgb( $fill ) . ' rg ';
		}
		if ( $stroke ) {
			$ops .= self::rgb( $stroke ) . ' RG ' . self::n( $lw ) . ' w ';
		}
		$op   = ( $fill && $stroke ) ? 'B' : ( $fill ? 'f' : 'S' );
		$ops .= $path . ' ' . $op . ' Q';
		$this->out( $ops );
	}

	/**
	 * Straight line.
	 *
	 * @param float  $x1    X1.
	 * @param float  $y1    Y1.
	 * @param float  $x2    X2.
	 * @param float  $y2    Y2.
	 * @param string $color Colour.
	 * @param float  $lw    Width.
	 * @return void
	 */
	public function line( $x1, $y1, $x2, $y2, $color = '#E5E7EB', $lw = 0.6 ) {
		$this->out(
			sprintf(
				'q %s RG %s w %s %s m %s %s l S Q',
				self::rgb( $color ),
				self::n( $lw ),
				self::n( $x1 ),
				self::n( self::PAGE_H - $y1 ),
				self::n( $x2 ),
				self::n( self::PAGE_H - $y2 )
			)
		);
	}

	/**
	 * Open polyline through [ [x, y], … ] (top-left origin).
	 *
	 * @param array  $points Points.
	 * @param string $color  Colour.
	 * @param float  $lw     Line width.
	 * @return void
	 */
	public function polyline( array $points, $color, $lw = 1.0 ) {
		if ( count( $points ) < 2 ) {
			return;
		}
		$ops = array();
		foreach ( array_values( $points ) as $i => $p ) {
			$ops[] = sprintf( '%s %s %s', self::n( $p[0] ), self::n( self::PAGE_H - $p[1] ), 0 === $i ? 'm' : 'l' );
		}
		$this->out( sprintf( 'q %s RG %s w 1 J 1 j %s S Q', self::rgb( $color ), self::n( $lw ), implode( ' ', $ops ) ) );
	}

	/**
	 * Current page index (0-based).
	 *
	 * @return int
	 */
	public function current_page() {
		return $this->page;
	}

	/**
	 * Run drawing calls against another (existing) page, then return to the current one.
	 *
	 * @param int      $index Page index.
	 * @param callable $fn    Receives the writer.
	 * @return void
	 */
	public function with_page( $index, callable $fn ) {
		if ( ! isset( $this->pages[ $index ] ) ) {
			return;
		}
		$saved      = $this->page;
		$this->page = (int) $index;
		call_user_func( $fn, $this );
		$this->page = $saved;
	}

	/**
	 * Top of the content area.
	 *
	 * @return float
	 */
	public function top() {
		return $this->margin['top'];
	}

	/**
	 * Filled circle.
	 *
	 * @param float  $cx   Centre X.
	 * @param float  $cy   Centre Y (from top).
	 * @param float  $r    Radius.
	 * @param string $fill Fill.
	 * @return void
	 */
	public function circle( $cx, $cy, $r, $fill ) {
		$this->round_rect( $cx - $r, $cy - $r, 2 * $r, 2 * $r, $r, $fill );
	}

	// Flow layout.

	/**
	 * Section heading.
	 *
	 * @param string $text  Text.
	 * @param int    $level 1, 2 or 3.
	 * @return void
	 */
	public function heading( $text, $level = 1 ) {
		$x = $this->left();
		if ( 1 === $level ) {
			$this->ensure( 110 );
			$this->space( 6 );
			$this->rect( $x, $this->y + 1, 4, 18, $this->meta['accent'] );
			$this->text( $x + 12, $this->y + 2, $text, 'bold', 15, '#111827' );
			$this->y += 26;
			$this->line( $x, $this->y, $x + $this->content_width(), $this->y, '#E5E7EB', 0.8 );
			$this->y += 10;
		} elseif ( 2 === $level ) {
			$this->ensure( 64 );
			$this->space( 4 );
			$this->text( $x, $this->y, $text, 'bold', 12, '#1F2937' );
			$this->y += 19;
		} else {
			$this->ensure( 34 );
			$this->text( $x, $this->y, $text, 'bold', 10.5, '#374151' );
			$this->y += 16;
		}
	}

	/**
	 * Wrapped paragraph.
	 *
	 * @param string $text Text.
	 * @param array  $o    { size, style, color, indent, width, line_height, after }.
	 * @return void
	 */
	public function paragraph( $text, array $o = array() ) {
		$o     = array_merge(
			array(
				'size'        => 9.5,
				'style'       => 'regular',
				'color'       => '#374151',
				'indent'      => 0.0,
				'width'       => null,
				'line_height' => 1.4,
				'after'       => 6.0,
			),
			$o
		);
		$x     = $this->left() + $o['indent'];
		$width = null === $o['width'] ? $this->content_width() - $o['indent'] : (float) $o['width'];
		$lh    = $o['size'] * $o['line_height'];
		foreach ( self::wrap( $text, $o['style'], $o['size'], $width ) as $line ) {
			$this->ensure( $lh );
			$this->raw_text( $x, $this->y + $o['size'] * 0.95, $line, $o['style'], $o['size'], $o['color'] );
			$this->y += $lh;
		}
		$this->y += $o['after'];
	}

	/**
	 * Labelled paragraph: bold label followed by wrapped text in a hanging indent.
	 *
	 * @param string $label   Label.
	 * @param string $text    Text.
	 * @param float  $indent  Left indent.
	 * @param float  $label_w Label column width.
	 * @param string $style   Style of the value.
	 * @return void
	 */
	public function labelled( $label, $text, $indent = 0.0, $label_w = 92.0, $style = 'regular' ) {
		$size  = 9.0;
		$lh    = $size * 1.4;
		$x     = $this->left() + $indent;
		$width = $this->content_width() - $indent - $label_w;
		$lines = self::wrap( $text, $style, 'mono' === $style ? 8.5 : $size, $width );
		$first = true;
		foreach ( $lines as $line ) {
			$this->ensure( $lh );
			if ( $first ) {
				$this->text( $x, $this->y + 0.5, $label, 'bold', 8.5, '#6B7280' );
				$first = false;
			}
			$this->raw_text( $x + $label_w, $this->y + $size * 0.95, $line, $style, 'mono' === $style ? 8.5 : $size, '#1F2937' );
			$this->y += $lh;
		}
		$this->y += 2;
	}

	/**
	 * Pill (rounded label). Returns its width.
	 *
	 * @param float  $x     X.
	 * @param float  $y     Top.
	 * @param string $text  Text.
	 * @param string $fill  Fill.
	 * @param string $color Text colour.
	 * @param float  $size  Font size.
	 * @return float
	 */
	public function pill( $x, $y, $text, $fill, $color = '#FFFFFF', $size = 7.5 ) {
		$encoded = self::encode( $text );
		$w       = self::encoded_width( $encoded, 'bold', $size ) + 12;
		$h       = $size + 7;
		$this->round_rect( $x, $y, $w, $h, $h / 2, $fill );
		$this->raw_text( $x + 6, $y + $h / 2 + $size * 0.35, $encoded, 'bold', $size, $color );
		return $w;
	}

	/**
	 * Horizontal progress/score bar.
	 *
	 * @param float  $x        X.
	 * @param float  $y        Top.
	 * @param float  $w        Width.
	 * @param float  $h        Height.
	 * @param float  $fraction 0..1.
	 * @param string $fill     Bar colour.
	 * @param string $track    Track colour.
	 * @return void
	 */
	public function bar( $x, $y, $w, $h, $fraction, $fill, $track = '#E5E7EB' ) {
		$fraction = max( 0.0, min( 1.0, (float) $fraction ) );
		$this->round_rect( $x, $y, $w, $h, $h / 2, $track );
		if ( $fraction > 0 ) {
			$this->round_rect( $x, $y, max( $h, $w * $fraction ), $h, $h / 2, $fill );
		}
	}

	/**
	 * Horizontal rule across the content width.
	 *
	 * @param string $color Colour.
	 * @param float  $gap   Space before and after.
	 * @return void
	 */
	public function hr( $color = '#E5E7EB', $gap = 8.0 ) {
		$this->ensure( 2 * $gap + 1 );
		$this->y += $gap;
		$this->line( $this->left(), $this->y, $this->left() + $this->content_width(), $this->y, $color, 0.6 );
		$this->y += $gap;
	}

	/**
	 * Table with wrapped cells, zebra rows and a header repeated after page breaks.
	 *
	 * @param array $columns [ { label, width (fraction of content width), style?, align? } ].
	 * @param array $rows    [ [ cell, cell, … ] ] (cells are strings or
	 *                       [ 'text' => …, 'style' => …, 'color' => …, 'pill' => #hex ]).
	 * @param array $o       { size, header (bool), zebra (bool), caption }.
	 * @return void
	 */
	public function table( array $columns, array $rows, array $o = array() ) {
		$o       = array_merge(
			array(
				'size'   => 8.5,
				'header' => true,
				'zebra'  => true,
			),
			$o
		);
		$size    = (float) $o['size'];
		$lh      = $size * 1.35;
		$pad     = 5.0;
		$total_w = $this->content_width();
		$x0      = $this->left();
		$widths  = array();
		foreach ( $columns as $col ) {
			$widths[] = $total_w * (float) $col['width'];
		}

		$draw_header = function () use ( $columns, $widths, $x0, $total_w, $size, $pad ) {
			$h = $size + 2 * $pad + 1;
			$this->rect( $x0, $this->y, $total_w, $h, '#EEF2FF' );
			$x = $x0;
			foreach ( $columns as $i => $col ) {
				$label = strtoupper( (string) $col['label'] );
				if ( isset( $col['align'] ) && 'right' === $col['align'] ) {
					$this->text( $x + $widths[ $i ] - $pad, $this->y + $pad + 0.5, $label, 'bold', $size - 1, '#3730A3', 'right' );
				} else {
					$this->text( $x + $pad, $this->y + $pad + 0.5, $label, 'bold', $size - 1, '#3730A3' );
				}
				$x += $widths[ $i ];
			}
			$this->y += $h;
		};

		if ( $o['header'] ) {
			$this->ensure( 3 * ( $size + 2 * $pad ) );
			$draw_header();
			$this->on_break = $draw_header;
		}

		foreach ( $rows as $r => $row ) {
			$cells  = array();
			$height = 0.0;
			foreach ( $columns as $i => $col ) {
				$cell  = isset( $row[ $i ] ) ? $row[ $i ] : '';
				$cell  = is_array( $cell ) ? $cell : array( 'text' => (string) $cell );
				$style = isset( $cell['style'] ) ? $cell['style'] : ( isset( $col['style'] ) ? $col['style'] : 'regular' );
				$csize = 'mono' === $style ? $size - 0.5 : $size;
				if ( ! empty( $cell['pill'] ) ) {
					$lines = array( self::encode( (string) $cell['text'] ) );
					$h     = $size + 7;
				} else {
					$lines = self::wrap( (string) $cell['text'], $style, $csize, $widths[ $i ] - 2 * $pad );
					$h     = count( $lines ) * $lh;
				}
				$cells[] = array(
					'lines' => $lines,
					'style' => $style,
					'size'  => $csize,
					'color' => isset( $cell['color'] ) ? $cell['color'] : '#1F2937',
					'pill'  => isset( $cell['pill'] ) ? $cell['pill'] : '',
					'text'  => (string) $cell['text'],
					'align' => isset( $col['align'] ) ? $col['align'] : 'left',
				);
				$height  = max( $height, $h );
			}
			$row_h = $height + 2 * $pad - 2;
			if ( $row_h > $this->bottom() - $this->margin['top'] ) {
				$row_h = $this->bottom() - $this->margin['top'] - 20; // Extremely tall row: clip.
			}
			$this->ensure( $row_h );
			if ( $o['zebra'] && 1 === $r % 2 ) {
				$this->rect( $x0, $this->y, $total_w, $row_h, '#F9FAFB' );
			}
			$x = $x0;
			foreach ( $cells as $i => $cell ) {
				if ( $cell['pill'] ) {
					$this->pill( $x + $pad, $this->y + $pad - 1.5, $cell['text'], $cell['pill'], '#FFFFFF', $size - 1.5 );
				} else {
					$ty = $this->y + $pad - 1;
					foreach ( $cell['lines'] as $line ) {
						if ( $ty + $lh > $this->y + $row_h + 0.1 ) {
							break;
						}
						$lx = $x + $pad;
						if ( 'right' === $cell['align'] ) {
							$lx = $x + $widths[ $i ] - $pad - self::encoded_width( $line, $cell['style'], $cell['size'] );
						}
						$this->raw_text( $lx, $ty + $cell['size'] * 0.95, $line, $cell['style'], $cell['size'], $cell['color'] );
						$ty += $lh;
					}
				}
				$x += $widths[ $i ];
			}
			$this->y += $row_h;
			$this->line( $x0, $this->y, $x0 + $total_w, $this->y, '#EEF0F3', 0.5 );
		}
		$this->on_break = null;
		$this->y       += 8;
	}

	/**
	 * Key/value table (two columns).
	 *
	 * @param array $pairs   [ [ label, value ], … ].
	 * @param float $label_w Fraction of the width for labels.
	 * @return void
	 */
	public function key_values( array $pairs, $label_w = 0.34 ) {
		$rows = array();
		foreach ( $pairs as $pair ) {
			$rows[] = array(
				array(
					'text'  => (string) $pair[0],
					'style' => 'bold',
					'color' => '#4B5563',
				),
				(string) $pair[1],
			);
		}
		$this->table(
			array(
				array(
					'label' => '',
					'width' => $label_w,
				),
				array(
					'label' => '',
					'width' => 1 - $label_w,
				),
			),
			$rows,
			array( 'header' => false )
		);
	}

	// Serialisation.

	/**
	 * Running header and footer for page $i of $n.
	 *
	 * @param int $i Page index (0-based).
	 * @param int $n Total pages.
	 * @return string Operators.
	 */
	private function chrome( $i, $n ) {
		$saved_page        = $this->page;
		$saved_y           = $this->y;
		$saved_body        = $this->pages[ $i ];
		$this->page        = $i;
		$this->pages[ $i ] = '';

		$left  = $this->left();
		$right = $this->left() + $this->content_width();
		if ( ! ( 0 === $i && $this->meta['skip_header_first'] ) ) {
			$this->text( $left, 30, (string) $this->meta['header_left'], 'bold', 8, '#4338CA' );
			if ( '' !== (string) $this->meta['header_right'] ) {
				$this->text( $right, 30, (string) $this->meta['header_right'], 'regular', 8, '#6B7280', 'right' );
			}
			$this->line( $left, 46, $right, 46, '#E5E7EB', 0.6 );
		}
		$fy = self::PAGE_H - 40;
		$this->line( $left, $fy - 8, $right, $fy - 8, '#E5E7EB', 0.6 );
		$this->text( $left, $fy, (string) $this->meta['footer_left'], 'regular', 7.5, '#6B7280' );
		$this->text( $right, $fy, sprintf( (string) $this->meta['page_label'], $i + 1, $n ), 'regular', 7.5, '#6B7280', 'right' );

		$ops               = $this->pages[ $i ];
		$this->pages[ $i ] = $saved_body;
		$this->page        = $saved_page;
		$this->y           = $saved_y;
		return $ops;
	}

	/**
	 * PDF text string for the Info dictionary (UTF-16BE with BOM, hex).
	 *
	 * @param string $text UTF-8 text.
	 * @return string
	 */
	private static function info_string( $text ) {
		$text = (string) $text;
		if ( function_exists( 'mb_convert_encoding' ) ) {
			return '<FEFF' . strtoupper( bin2hex( mb_convert_encoding( $text, 'UTF-16BE', 'UTF-8' ) ) ) . '>';
		}
		return '(' . self::escape( self::encode( $text ) ) . ')';
	}

	/**
	 * Serialise the document.
	 *
	 * @return string PDF bytes.
	 */
	public function output() {
		if ( empty( $this->pages ) ) {
			$this->add_page();
		}
		$n        = count( $this->pages );
		$compress = function_exists( 'gzcompress' );
		$objects  = array();

		// 1 catalog, 2 pages, 3-6 fonts, 7 resources, 8 info, then page + content pairs.
		$font_ids = array();
		$next     = 3;
		foreach ( self::FONTS as $style => $font ) {
			$font_ids[ $font[0] ] = $next;
			$objects[ $next ]     = sprintf( '<< /Type /Font /Subtype /Type1 /BaseFont /%s /Encoding /WinAnsiEncoding >>', $font[1] );
			++$next;
		}
		$res_id    = $next++;
		$info_id   = $next++;
		$font_refs = '';
		foreach ( $font_ids as $name => $id ) {
			$font_refs .= sprintf( '/%s %d 0 R ', $name, $id );
		}
		$objects[ $res_id ] = '<< /ProcSet [/PDF /Text] /Font << ' . $font_refs . '>> >>';

		$kids = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$page_id    = $next++;
			$content_id = $next++;
			$kids[]     = $page_id . ' 0 R';
			$stream     = $this->chrome( $i, $n ) . $this->pages[ $i ];
			if ( $compress ) {
				$stream = gzcompress( $stream, 6 );
				$dict   = sprintf( '<< /Length %d /Filter /FlateDecode >>', strlen( $stream ) );
			} else {
				$dict = sprintf( '<< /Length %d >>', strlen( $stream ) );
			}
			$objects[ $page_id ]    = sprintf( '<< /Type /Page /Parent 2 0 R /Resources %d 0 R /Contents %d 0 R >>', $res_id, $content_id );
			$objects[ $content_id ] = $dict . "\nstream\n" . $stream . "\nendstream";
		}

		$objects[1] = '<< /Type /Catalog /Pages 2 0 R /PageMode /UseNone >>';
		$objects[2] = sprintf( '<< /Type /Pages /Kids [%s] /Count %d /MediaBox [0 0 %s %s] >>', implode( ' ', $kids ), $n, self::n( self::PAGE_W ), self::n( self::PAGE_H ) );

		$date                = 'D:' . gmdate( 'YmdHis' ) . "+00'00'";
		$objects[ $info_id ] = sprintf(
			'<< /Title %s /Subject %s /Author %s /Keywords %s /Creator %s /Producer %s /CreationDate (%s) /ModDate (%s) >>',
			self::info_string( $this->meta['title'] ),
			self::info_string( $this->meta['subject'] ),
			self::info_string( $this->meta['author'] ),
			self::info_string( $this->meta['keywords'] ),
			self::info_string( $this->meta['creator'] ),
			self::info_string( 'Helix PDF writer' ),
			$date,
			$date
		);

		ksort( $objects );
		$pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $objects as $id => $body ) {
			$offsets[ $id ] = strlen( $pdf );
			$pdf           .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}
		$size = max( array_keys( $objects ) ) + 1;
		$xref = strlen( $pdf );
		$pdf .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
		for ( $id = 1; $id < $size; $id++ ) {
			$pdf .= sprintf( "%010d 00000 n \n", isset( $offsets[ $id ] ) ? $offsets[ $id ] : 0 );
		}
		$file_id = md5( $pdf );
		$pdf    .= sprintf( "trailer\n<< /Size %d /Root 1 0 R /Info %d 0 R /ID [<%s> <%s>] >>\nstartxref\n%d\n%%%%EOF\n", $size, $info_id, $file_id, $file_id, $xref );
		return $pdf;
	}
}
