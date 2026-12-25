<?php
/**
 * Minimal QR code encoder (byte mode, error correction level M, versions 1-20) rendering SVG.
 * Written for Helix from the ISO/IEC 18004 algorithm; no external service is contacted.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

defined( 'ABSPATH' ) || exit;

/**
 * Usage: Qr::svg( 'otpauth://...' ) returns an <svg> string (or '' if the text is too long).
 */
final class Qr {

	/**
	 * Error correction codewords per block, level M, index = version.
	 */
	const ECC_PER_BLOCK = array( -1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26 );

	/**
	 * Number of error correction blocks, level M, index = version.
	 */
	const NUM_BLOCKS = array( -1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16 );

	/**
	 * Format bits for level M.
	 */
	const ECL_BITS = 0;

	/**
	 * Size.
	 *
	 * @var int
	 */
	private $size = 0;

	/**
	 * Version.
	 *
	 * @var int
	 */
	private $version = 1;

	/**
	 * Modules [y][x] bool.
	 *
	 * @var array
	 */
	private $modules = array();

	/**
	 * Function module flags [y][x].
	 *
	 * @var array
	 */
	private $is_function = array();

	/**
	 * Encode text into a module matrix. Returns null when too long.
	 *
	 * @param string $text Text (bytes).
	 * @return array|null [ [bool...], ... ]
	 */
	public static function matrix( $text ) {
		$data = array_values( unpack( 'C*', (string) $text ) ?: array() ); // phpcs:ignore Universal.Operators.DisallowShortTernary
		for ( $ver = 1; $ver <= 20; $ver++ ) {
			$cap_bits = self::data_codewords( $ver ) * 8;
			$cc_bits  = $ver < 10 ? 8 : 16;
			$need     = 4 + $cc_bits + count( $data ) * 8;
			if ( $need <= $cap_bits ) {
				$qr = new self();
				$qr->build( $ver, $data );
				return $qr->modules;
			}
		}
		return null;
	}

	/**
	 * SVG markup (crisp edges, 4-module quiet zone, currentColor on a white plate for scanners).
	 *
	 * @param string $text  Text.
	 * @param int    $px    Rendered size in CSS px.
	 * @param string $title Accessible title.
	 * @return string
	 */
	public static function svg( $text, $px = 200, $title = '' ) {
		$m = self::matrix( $text );
		if ( null === $m ) {
			return '';
		}
		$n    = count( $m );
		$full = $n + 8;
		$path = '';
		for ( $y = 0; $y < $n; $y++ ) {
			$x = 0;
			while ( $x < $n ) {
				if ( ! $m[ $y ][ $x ] ) {
					++$x;
					continue;
				}
				$start = $x;
				while ( $x < $n && $m[ $y ][ $x ] ) {
					++$x;
				}
				$path .= 'M' . ( $start + 4 ) . ' ' . ( $y + 4 ) . 'h' . ( $x - $start ) . 'v1h-' . ( $x - $start ) . 'z';
			}
		}
		$t = '' !== $title ? '<title>' . htmlspecialchars( $title, ENT_QUOTES, 'UTF-8' ) . '</title>' : '';
		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $full . ' ' . $full . '" width="' . (int) $px . '" height="' . (int) $px . '" role="img" shape-rendering="crispEdges"' . ( '' !== $title ? ' aria-label="' . htmlspecialchars( $title, ENT_QUOTES, 'UTF-8' ) . '"' : '' ) . '>' . $t . '<rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';
	}

	/**
	 * Raw data modules for a version.
	 *
	 * @param int $ver Version.
	 * @return int
	 */
	private static function raw_modules( $ver ) {
		$result = ( 16 * $ver + 128 ) * $ver + 64;
		if ( $ver >= 2 ) {
			$num_align = intdiv( $ver, 7 ) + 2;
			$result   -= ( 25 * $num_align - 10 ) * $num_align - 55;
			if ( $ver >= 7 ) {
				$result -= 36;
			}
		}
		return $result;
	}

	/**
	 * Data codewords at level M.
	 *
	 * @param int $ver Version.
	 * @return int
	 */
	public static function data_codewords( $ver ) {
		return intdiv( self::raw_modules( $ver ), 8 ) - self::ECC_PER_BLOCK[ $ver ] * self::NUM_BLOCKS[ $ver ];
	}

	/**
	 * Build the symbol.
	 *
	 * @param int   $ver  Version.
	 * @param int[] $data Bytes.
	 * @return void
	 */
	private function build( $ver, array $data ) {
		$this->version     = $ver;
		$this->size        = $ver * 4 + 17;
		$row               = array_fill( 0, $this->size, false );
		$this->modules     = array_fill( 0, $this->size, $row );
		$this->is_function = array_fill( 0, $this->size, $row );

		// Bit stream.
		$bits = array();
		$push = static function ( $val, $len ) use ( &$bits ) {
			for ( $i = $len - 1; $i >= 0; $i-- ) {
				$bits[] = ( $val >> $i ) & 1;
			}
		};
		$push( 4, 4 );
		$push( count( $data ), $ver < 10 ? 8 : 16 );
		foreach ( $data as $b ) {
			$push( $b, 8 );
		}
		$cap = self::data_codewords( $ver ) * 8;
		$push( 0, min( 4, $cap - count( $bits ) ) );
		$push( 0, ( 8 - count( $bits ) % 8 ) % 8 );
		for ( $pad = 0xEC; count( $bits ) < $cap; $pad ^= 0xEC ^ 0x11 ) {
			$push( $pad, 8 );
		}
		$codewords = array();
		for ( $i = 0, $n = count( $bits ); $i < $n; $i += 8 ) {
			$v = 0;
			for ( $j = 0; $j < 8; $j++ ) {
				$v = ( $v << 1 ) | $bits[ $i + $j ];
			}
			$codewords[] = $v;
		}

		$this->draw_function_patterns();
		$all = $this->add_ecc_and_interleave( $codewords );
		$this->draw_codewords( $all );

		// Choose the mask with the lowest penalty.
		$best      = 0;
		$min_score = PHP_INT_MAX;
		for ( $mask = 0; $mask < 8; $mask++ ) {
			$this->apply_mask( $mask );
			$this->draw_format_bits( $mask );
			$score = $this->penalty();
			if ( $score < $min_score ) {
				$best      = $mask;
				$min_score = $score;
			}
			$this->apply_mask( $mask ); // XOR again to undo.
		}
		$this->apply_mask( $best );
		$this->draw_format_bits( $best );
	}

	/**
	 * Set a function module.
	 *
	 * @param int  $x    Column.
	 * @param int  $y    Row.
	 * @param bool $dark Dark.
	 * @return void
	 */
	private function set_fn( $x, $y, $dark ) {
		$this->modules[ $y ][ $x ]     = (bool) $dark;
		$this->is_function[ $y ][ $x ] = true;
	}

	/**
	 * Timing, finder, alignment, format placeholder and version patterns.
	 *
	 * @return void
	 */
	private function draw_function_patterns() {
		$s = $this->size;
		for ( $i = 0; $i < $s; $i++ ) {
			$this->set_fn( 6, $i, 0 === $i % 2 );
			$this->set_fn( $i, 6, 0 === $i % 2 );
		}
		foreach ( array( array( 3, 3 ), array( $s - 4, 3 ), array( 3, $s - 4 ) ) as $c ) {
			for ( $dy = -4; $dy <= 4; $dy++ ) {
				for ( $dx = -4; $dx <= 4; $dx++ ) {
					$x = $c[0] + $dx;
					$y = $c[1] + $dy;
					if ( $x >= 0 && $x < $s && $y >= 0 && $y < $s ) {
						$d = max( abs( $dx ), abs( $dy ) );
						$this->set_fn( $x, $y, 2 !== $d && 4 !== $d );
					}
				}
			}
		}
		$pos = $this->alignment_positions();
		$num = count( $pos );
		for ( $i = 0; $i < $num; $i++ ) {
			for ( $j = 0; $j < $num; $j++ ) {
				if ( ( 0 === $i && 0 === $j ) || ( 0 === $i && $num - 1 === $j ) || ( $num - 1 === $i && 0 === $j ) ) {
					continue;
				}
				for ( $dy = -2; $dy <= 2; $dy++ ) {
					for ( $dx = -2; $dx <= 2; $dx++ ) {
						$this->set_fn( $pos[ $i ] + $dx, $pos[ $j ] + $dy, 1 !== max( abs( $dx ), abs( $dy ) ) );
					}
				}
			}
		}
		$this->draw_format_bits( 0 );
		if ( $this->version >= 7 ) {
			$rem = $this->version;
			for ( $i = 0; $i < 12; $i++ ) {
				$rem = ( $rem << 1 ) ^ ( ( $rem >> 11 ) * 0x1F25 );
			}
			$bits = ( $this->version << 12 ) | $rem;
			for ( $i = 0; $i < 18; $i++ ) {
				$bit = ( ( $bits >> $i ) & 1 ) === 1;
				$a   = $s - 11 + $i % 3;
				$b   = intdiv( $i, 3 );
				$this->set_fn( $a, $b, $bit );
				$this->set_fn( $b, $a, $bit );
			}
		}
	}

	/**
	 * Alignment pattern centre positions.
	 *
	 * @return int[]
	 */
	private function alignment_positions() {
		if ( 1 === $this->version ) {
			return array();
		}
		$num  = intdiv( $this->version, 7 ) + 2;
		$step = (int) ( ceil( ( $this->size - 13 ) / ( $num * 2 - 2 ) ) * 2 );
		$out  = array();
		for ( $i = 0, $pos = $this->size - 7; $i < $num - 1; $i++, $pos -= $step ) {
			array_unshift( $out, $pos );
		}
		array_unshift( $out, 6 );
		return $out;
	}

	/**
	 * Format bits (both copies) plus the dark module.
	 *
	 * @param int $mask Mask.
	 * @return void
	 */
	private function draw_format_bits( $mask ) {
		$data = ( self::ECL_BITS << 3 ) | $mask;
		$rem  = $data;
		for ( $i = 0; $i < 10; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( $rem >> 9 ) * 0x537 );
		}
		$bits = ( ( $data << 10 ) | $rem ) ^ 0x5412;
		$bit  = static function ( $i ) use ( $bits ) {
			return ( ( $bits >> $i ) & 1 ) === 1;
		};
		$s = $this->size;
		for ( $i = 0; $i <= 5; $i++ ) {
			$this->set_fn( 8, $i, $bit( $i ) );
		}
		$this->set_fn( 8, 7, $bit( 6 ) );
		$this->set_fn( 8, 8, $bit( 7 ) );
		$this->set_fn( 7, 8, $bit( 8 ) );
		for ( $i = 9; $i < 15; $i++ ) {
			$this->set_fn( 14 - $i, 8, $bit( $i ) );
		}
		for ( $i = 0; $i < 8; $i++ ) {
			$this->set_fn( $s - 1 - $i, 8, $bit( $i ) );
		}
		for ( $i = 8; $i < 15; $i++ ) {
			$this->set_fn( 8, $s - 15 + $i, $bit( $i ) );
		}
		$this->set_fn( 8, $s - 8, true );
	}

	/**
	 * GF(256) multiply, polynomial 0x11D.
	 *
	 * @param int $x X.
	 * @param int $y Y.
	 * @return int
	 */
	public static function gf_mul( $x, $y ) {
		$z = 0;
		for ( $i = 7; $i >= 0; $i-- ) {
			$z  = ( $z << 1 ) ^ ( ( $z >> 7 ) * 0x11D );
			$z ^= ( ( $y >> $i ) & 1 ) * $x;
		}
		return $z;
	}

	/**
	 * Reed-Solomon generator polynomial (without the leading 1).
	 *
	 * @param int $degree Degree.
	 * @return int[]
	 */
	public static function rs_divisor( $degree ) {
		$result                = array_fill( 0, $degree, 0 );
		$result[ $degree - 1 ] = 1;
		$root                  = 1;
		for ( $i = 0; $i < $degree; $i++ ) {
			for ( $j = 0; $j < $degree; $j++ ) {
				$result[ $j ] = self::gf_mul( $result[ $j ], $root );
				if ( $j + 1 < $degree ) {
					$result[ $j ] ^= $result[ $j + 1 ];
				}
			}
			$root = self::gf_mul( $root, 0x02 );
		}
		return $result;
	}

	/**
	 * Reed-Solomon remainder.
	 *
	 * @param int[] $data    Data.
	 * @param int[] $divisor Divisor.
	 * @return int[]
	 */
	public static function rs_remainder( array $data, array $divisor ) {
		$result = array_fill( 0, count( $divisor ), 0 );
		foreach ( $data as $b ) {
			$factor = $b ^ array_shift( $result );
			$result[] = 0;
			foreach ( $divisor as $i => $coef ) {
				$result[ $i ] ^= self::gf_mul( $coef, $factor );
			}
		}
		return $result;
	}

	/**
	 * Split into blocks, add ECC, interleave.
	 *
	 * @param int[] $data Data codewords.
	 * @return int[]
	 */
	private function add_ecc_and_interleave( array $data ) {
		$num_blocks  = self::NUM_BLOCKS[ $this->version ];
		$ecc_len     = self::ECC_PER_BLOCK[ $this->version ];
		$raw         = intdiv( self::raw_modules( $this->version ), 8 );
		$num_short   = $num_blocks - $raw % $num_blocks;
		$short_len   = intdiv( $raw, $num_blocks );
		$divisor     = self::rs_divisor( $ecc_len );
		$blocks      = array();
		$k           = 0;
		for ( $i = 0; $i < $num_blocks; $i++ ) {
			$len = $short_len - $ecc_len + ( $i < $num_short ? 0 : 1 );
			$dat = array_slice( $data, $k, $len );
			$k  += $len;
			$ecc = self::rs_remainder( $dat, $divisor );
			if ( $i < $num_short ) {
				$dat[] = 0;
			}
			$blocks[] = array_merge( $dat, $ecc );
		}
		$out = array();
		$len = count( $blocks[0] );
		for ( $i = 0; $i < $len; $i++ ) {
			foreach ( $blocks as $j => $block ) {
				if ( $i !== $short_len - $ecc_len || $j >= $num_short ) {
					$out[] = $block[ $i ];
				}
			}
		}
		return $out;
	}

	/**
	 * Zigzag placement.
	 *
	 * @param int[] $data Codewords.
	 * @return void
	 */
	private function draw_codewords( array $data ) {
		$s     = $this->size;
		$i     = 0;
		$total = count( $data ) * 8;
		for ( $right = $s - 1; $right >= 1; $right -= 2 ) {
			if ( 6 === $right ) {
				$right = 5;
			}
			for ( $vert = 0; $vert < $s; $vert++ ) {
				for ( $j = 0; $j < 2; $j++ ) {
					$x      = $right - $j;
					$upward = 0 === ( ( $right + 1 ) & 2 );
					$y      = $upward ? $s - 1 - $vert : $vert;
					if ( ! $this->is_function[ $y ][ $x ] && $i < $total ) {
						$this->modules[ $y ][ $x ] = ( ( $data[ $i >> 3 ] >> ( 7 - ( $i & 7 ) ) ) & 1 ) === 1;
						++$i;
					}
				}
			}
		}
	}

	/**
	 * XOR a mask over non-function modules.
	 *
	 * @param int $mask Mask 0-7.
	 * @return void
	 */
	private function apply_mask( $mask ) {
		$s = $this->size;
		for ( $y = 0; $y < $s; $y++ ) {
			for ( $x = 0; $x < $s; $x++ ) {
				if ( $this->is_function[ $y ][ $x ] ) {
					continue;
				}
				switch ( $mask ) {
					case 0:
						$inv = 0 === ( $x + $y ) % 2;
						break;
					case 1:
						$inv = 0 === $y % 2;
						break;
					case 2:
						$inv = 0 === $x % 3;
						break;
					case 3:
						$inv = 0 === ( $x + $y ) % 3;
						break;
					case 4:
						$inv = 0 === ( intdiv( $x, 3 ) + intdiv( $y, 2 ) ) % 2;
						break;
					case 5:
						$inv = 0 === ( $x * $y % 2 + $x * $y % 3 );
						break;
					case 6:
						$inv = 0 === ( $x * $y % 2 + $x * $y % 3 ) % 2;
						break;
					default:
						$inv = 0 === ( ( $x + $y ) % 2 + $x * $y % 3 ) % 2;
				}
				if ( $inv ) {
					$this->modules[ $y ][ $x ] = ! $this->modules[ $y ][ $x ];
				}
			}
		}
	}

	/**
	 * Penalty score (ISO rules 1-4).
	 *
	 * @return int
	 */
	private function penalty() {
		$s     = $this->size;
		$score = 0;
		$dark  = 0;
		$lines = array();
		for ( $y = 0; $y < $s; $y++ ) {
			$row = '';
			$col = '';
			for ( $x = 0; $x < $s; $x++ ) {
				$row .= $this->modules[ $y ][ $x ] ? '1' : '0';
				$col .= $this->modules[ $x ][ $y ] ? '1' : '0';
				if ( $this->modules[ $y ][ $x ] ) {
					++$dark;
				}
				if ( $x < $s - 1 && $y < $s - 1 ) {
					$c = $this->modules[ $y ][ $x ];
					if ( $c === $this->modules[ $y ][ $x + 1 ] && $c === $this->modules[ $y + 1 ][ $x ] && $c === $this->modules[ $y + 1 ][ $x + 1 ] ) {
						$score += 3;
					}
				}
			}
			$lines[] = $row;
			$lines[] = $col;
		}
		foreach ( $lines as $line ) {
			if ( preg_match_all( '/0{5,}|1{5,}/', $line, $m ) ) {
				foreach ( $m[0] as $run ) {
					$score += 3 + strlen( $run ) - 5;
				}
			}
			$score += 40 * ( substr_count( $line, '10111010000' ) + substr_count( $line, '00001011101' ) );
		}
		$total  = $s * $s;
		$k      = (int) ceil( abs( $dark * 20 - $total * 10 ) / $total ) - 1;
		$score += max( 0, $k ) * 10;
		return $score;
	}
}
