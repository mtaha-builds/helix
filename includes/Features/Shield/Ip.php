<?php
/**
 * Client IP detection and CIDR matching for Shield.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

defined( 'ABSPATH' ) || exit;

/**
 * Safe client IP: REMOTE_ADDR unless the admin chose a proxy header AND the request really
 * came through a trusted proxy. Pure functions; no WordPress state besides the passed config.
 */
final class Ip {

	/**
	 * Proxy header choices (setting value => $_SERVER key).
	 */
	const SOURCES = array(
		'remote_addr'      => 'REMOTE_ADDR',
		'x_forwarded_for'  => 'HTTP_X_FORWARDED_FOR',
		'x_real_ip'        => 'HTTP_X_REAL_IP',
		'cf_connecting_ip' => 'HTTP_CF_CONNECTING_IP',
		'true_client_ip'   => 'HTTP_TRUE_CLIENT_IP',
	);

	/**
	 * Cached client IP for this request.
	 *
	 * @var string|null
	 */
	private static $cached = null;

	/**
	 * Client IP for the current request.
	 *
	 * @param array $cfg Shield settings (ip_source, trusted_proxies).
	 * @param array $server $_SERVER (injectable for tests).
	 * @return string Valid IP or '' when unknown.
	 */
	public static function client( array $cfg, $server = null ) {
		if ( null === $server ) {
			if ( null !== self::$cached ) {
				return self::$cached;
			}
			$ip           = self::detect( $cfg, $_SERVER, Feature::is_wpcom_host() );
			self::$cached = $ip;
			return $ip;
		}
		return self::detect( $cfg, $server, false );
	}

	/**
	 * Reset the per-request cache (tests, settings change).
	 *
	 * @return void
	 */
	public static function flush() {
		self::$cached = null;
	}

	/**
	 * Detect.
	 *
	 * @param array $cfg    Settings.
	 * @param array $server Server vars.
	 * @param bool  $wpcom  WordPress.com host.
	 * @return string
	 */
	public static function detect( array $cfg, array $server, $wpcom ) {
		$remote = isset( $server['REMOTE_ADDR'] ) ? self::normalize( (string) $server['REMOTE_ADDR'] ) : '';
		$source = isset( $cfg['ip_source'] ) ? (string) $cfg['ip_source'] : 'auto';

		if ( 'auto' === $source ) {
			// WordPress.com (Atomic) puts the visitor address in REMOTE_ADDR at its proxy layer.
			// Only when REMOTE_ADDR is a private address (an internal hop) do we fall back to the
			// first public X-Forwarded-For entry. Elsewhere 'auto' means REMOTE_ADDR only.
			if ( $wpcom && '' !== $remote && ! self::is_public( $remote ) && ! empty( $server['HTTP_X_FORWARDED_FOR'] ) ) {
				$first = self::first_public( (string) $server['HTTP_X_FORWARDED_FOR'] );
				if ( '' !== $first ) {
					return $first;
				}
			}
			return $remote;
		}
		if ( 'remote_addr' === $source || ! isset( self::SOURCES[ $source ] ) ) {
			return $remote;
		}
		// A proxy header is trusted only when the direct peer is a configured trusted proxy.
		$trusted = self::parse_list( isset( $cfg['trusted_proxies'] ) ? $cfg['trusted_proxies'] : '' );
		if ( '' === $remote || ! $trusted || ! self::in_list( $remote, $trusted ) ) {
			return $remote;
		}
		$key = self::SOURCES[ $source ];
		if ( empty( $server[ $key ] ) ) {
			return $remote;
		}
		if ( 'HTTP_X_FORWARDED_FOR' === $key ) {
			// Walk from the right, skipping our own trusted proxies: the first untrusted hop is the client.
			$parts = array_reverse( array_map( 'trim', explode( ',', (string) $server[ $key ] ) ) );
			foreach ( $parts as $p ) {
				$p = self::normalize( $p );
				if ( '' === $p ) {
					continue;
				}
				if ( ! self::in_list( $p, $trusted ) ) {
					return $p;
				}
			}
			return $remote;
		}
		$ip = self::normalize( (string) $server[ $key ] );
		return '' !== $ip ? $ip : $remote;
	}

	/**
	 * First public IP in an XFF list (left to right).
	 *
	 * @param string $xff Header.
	 * @return string
	 */
	private static function first_public( $xff ) {
		foreach ( explode( ',', $xff ) as $p ) {
			$p = self::normalize( trim( $p ) );
			if ( '' !== $p && self::is_public( $p ) ) {
				return $p;
			}
		}
		return '';
	}

	/**
	 * Validate and normalise an IP ('' when invalid). Strips ports and IPv6 brackets.
	 *
	 * @param string $ip IP.
	 * @return string
	 */
	public static function normalize( $ip ) {
		$ip = trim( (string) $ip );
		if ( '' === $ip ) {
			return '';
		}
		if ( preg_match( '/^\[([0-9a-fA-F:.]+)\](?::\d+)?$/', $ip, $m ) ) {
			$ip = $m[1];
		} elseif ( preg_match( '/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $ip, $m ) ) {
			$ip = $m[1];
		}
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $bin ) {
			return '';
		}
		// IPv4-mapped IPv6 (::ffff:1.2.3.4) is treated as IPv4.
		if ( 16 === strlen( $bin ) && 0 === strncmp( $bin, str_repeat( "\0", 10 ) . "\xff\xff", 12 ) ) {
			return inet_ntop( substr( $bin, 12 ) );
		}
		return inet_ntop( $bin );
	}

	/**
	 * Public (not private / reserved) address.
	 *
	 * @param string $ip IP.
	 * @return bool
	 */
	public static function is_public( $ip ) {
		return (bool) filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * Validate one list entry: IP or CIDR. Returns the normalised entry or ''.
	 *
	 * @param string $entry Entry.
	 * @return string
	 */
	public static function normalize_entry( $entry ) {
		$entry = trim( preg_replace( '/\s*#.*$/', '', (string) $entry ) );
		if ( '' === $entry ) {
			return '';
		}
		if ( false === strpos( $entry, '/' ) ) {
			return self::normalize( $entry );
		}
		list( $net, $bits ) = explode( '/', $entry, 2 );
		$net = self::normalize( $net );
		if ( '' === $net || ! ctype_digit( (string) $bits ) ) {
			return '';
		}
		$max  = false === strpos( $net, ':' ) ? 32 : 128;
		$bits = (int) $bits;
		if ( $bits < 0 || $bits > $max ) {
			return '';
		}
		return $net . '/' . $bits;
	}

	/**
	 * Parse a newline / comma separated list into valid entries (deduplicated, max 2000).
	 *
	 * @param string|array $text Text or array.
	 * @return string[]
	 */
	public static function parse_list( $text ) {
		$items = is_array( $text ) ? $text : preg_split( '/[\r\n,]+/', (string) $text );
		$out   = array();
		foreach ( (array) $items as $line ) {
			$e = self::normalize_entry( is_array( $line ) && isset( $line['ip'] ) ? $line['ip'] : (string) $line );
			if ( '' !== $e ) {
				$out[ $e ] = true;
			}
			if ( count( $out ) >= 2000 ) {
				break;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Lines that are not valid entries (for form errors).
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function invalid_lines( $text ) {
		$bad = array();
		foreach ( preg_split( '/[\r\n,]+/', (string) $text ) as $line ) {
			$clean = trim( preg_replace( '/\s*#.*$/', '', $line ) );
			if ( '' !== $clean && '' === self::normalize_entry( $clean ) ) {
				$bad[] = substr( $clean, 0, 60 );
			}
		}
		return array_slice( $bad, 0, 20 );
	}

	/**
	 * Whether an IP matches an entry (IP or CIDR).
	 *
	 * @param string $ip    IP.
	 * @param string $entry Entry.
	 * @return bool
	 */
	public static function matches( $ip, $entry ) {
		$ip_bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $ip_bin ) {
			return false;
		}
		if ( false === strpos( $entry, '/' ) ) {
			$e = @inet_pton( $entry ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false !== $e && $e === $ip_bin;
		}
		list( $net, $bits ) = explode( '/', $entry, 2 );
		$net_bin            = @inet_pton( $net ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $net_bin || strlen( $net_bin ) !== strlen( $ip_bin ) ) {
			return false;
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( $bytes && 0 !== strncmp( $ip_bin, $net_bin, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( ! $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
		return ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $net_bin[ $bytes ] ) & $mask );
	}

	/**
	 * Whether an IP is in any entry of a list.
	 *
	 * @param string   $ip   IP.
	 * @param string[] $list Entries.
	 * @return bool
	 */
	public static function in_list( $ip, array $list ) {
		if ( '' === $ip ) {
			return false;
		}
		foreach ( $list as $entry ) {
			if ( self::matches( $ip, $entry ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Privacy-friendly display: keep the full IP (admins need it to unblock) but offer a masked form.
	 *
	 * @param string $ip IP.
	 * @return string
	 */
	public static function mask( $ip ) {
		if ( false !== strpos( $ip, ':' ) ) {
			$parts = explode( ':', $ip );
			return implode( ':', array_slice( $parts, 0, 3 ) ) . '::';
		}
		$parts = explode( '.', $ip );
		if ( 4 !== count( $parts ) ) {
			return $ip;
		}
		$parts[3] = '0';
		return implode( '.', $parts );
	}
}
