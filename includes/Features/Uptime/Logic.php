<?php
/**
 * Pure uptime logic: classification, state machine, quiet hours, uptime maths.
 * No WordPress calls here so it can be unit-tested on its own.
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless helpers.
 */
final class Logic {

	/**
	 * Causes (stable codes stored in the database and used as Knowledge suffixes).
	 */
	const CAUSES = array( 'ok', 'dns', 'connect', 'timeout', 'ssl', 'http_5xx', 'http_4xx', 'keyword_missing', 'keyword_found', 'blocked', 'unsafe', 'error' );

	/**
	 * SSL alert thresholds in days (largest first). The first one is replaced by the setting.
	 */
	const SSL_STEPS = array( 14, 7, 3, 1 );

	/**
	 * Classify one raw check.
	 *
	 * @param array $raw code (int), error (string, transport error message), body (string|null),
	 *                   keyword (string), keyword_mode none|present|absent.
	 * @return array ok (bool), cause (string), detail (string)
	 */
	public static function classify( array $raw ) {
		$code    = isset( $raw['code'] ) ? (int) $raw['code'] : 0;
		$error   = isset( $raw['error'] ) ? (string) $raw['error'] : '';
		$mode    = isset( $raw['keyword_mode'] ) ? (string) $raw['keyword_mode'] : 'none';
		$keyword = isset( $raw['keyword'] ) ? (string) $raw['keyword'] : '';
		$body    = isset( $raw['body'] ) ? (string) $raw['body'] : '';

		if ( 0 === $code || '' !== $error ) {
			$cause = self::cause_from_error( $error );
			return array(
				'ok'     => false,
				'cause'  => $cause,
				'detail' => self::clip( '' !== $error ? $error : 'No HTTP answer', 190 ),
			);
		}
		if ( $code >= 500 ) {
			return array(
				'ok'     => false,
				'cause'  => 'http_5xx',
				'detail' => 'HTTP ' . $code,
			);
		}
		if ( in_array( $code, array( 401, 403, 429 ), true ) ) {
			// The server answered; a firewall or rate limit refused the automated check.
			return array(
				'ok'     => true,
				'cause'  => 'blocked',
				'detail' => 'HTTP ' . $code,
			);
		}
		if ( $code >= 400 ) {
			return array(
				'ok'     => false,
				'cause'  => 'http_4xx',
				'detail' => 'HTTP ' . $code,
			);
		}
		if ( '' !== $keyword && $code < 300 ) {
			$found = self::contains( $body, $keyword );
			if ( 'present' === $mode && ! $found ) {
				return array(
					'ok'     => false,
					'cause'  => 'keyword_missing',
					'detail' => self::clip( 'Text not found: ' . $keyword, 190 ),
				);
			}
			if ( 'absent' === $mode && $found ) {
				return array(
					'ok'     => false,
					'cause'  => 'keyword_found',
					'detail' => self::clip( 'Unwanted text found: ' . $keyword, 190 ),
				);
			}
		}
		return array(
			'ok'     => true,
			'cause'  => 'ok',
			'detail' => 'HTTP ' . $code,
		);
	}

	/**
	 * Map a transport error message to a cause.
	 *
	 * @param string $error Error.
	 * @return string
	 */
	public static function cause_from_error( $error ) {
		$e = strtolower( (string) $error );
		if ( '' === $e ) {
			return 'error';
		}
		if ( false !== strpos( $e, 'unsafe' ) || false !== strpos( $e, 'private' ) ) {
			return 'unsafe';
		}
		if ( false !== strpos( $e, 'resolve' ) || false !== strpos( $e, 'dns' ) || false !== strpos( $e, 'name or service' ) || false !== strpos( $e, 'getaddrinfo' ) ) {
			return 'dns';
		}
		if ( false !== strpos( $e, 'timed out' ) || false !== strpos( $e, 'timeout' ) || false !== strpos( $e, 'curl error 28' ) ) {
			return 'timeout';
		}
		if ( false !== strpos( $e, 'ssl' ) || false !== strpos( $e, 'certificate' ) || false !== strpos( $e, 'tls' ) || false !== strpos( $e, 'curl error 60' ) || false !== strpos( $e, 'curl error 35' ) ) {
			return 'ssl';
		}
		if ( false !== strpos( $e, 'refused' ) || false !== strpos( $e, 'connect' ) || false !== strpos( $e, 'reset' ) || false !== strpos( $e, 'curl error 7' ) ) {
			return 'connect';
		}
		return 'error';
	}

	/**
	 * Case-insensitive contains (multibyte safe when mbstring exists).
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Needle.
	 * @return bool
	 */
	public static function contains( $haystack, $needle ) {
		if ( '' === (string) $needle ) {
			return false;
		}
		if ( function_exists( 'mb_stripos' ) ) {
			return false !== mb_stripos( (string) $haystack, (string) $needle, 0, 'UTF-8' );
		}
		return false !== stripos( (string) $haystack, (string) $needle );
	}

	/**
	 * State machine for one monitor after one check.
	 *
	 * @param array $monitor   status, fail_streak, fail_started_at (unix|null).
	 * @param bool  $ok        Check passed.
	 * @param int   $at        Check time (unix).
	 * @param int   $threshold Consecutive failures before "down".
	 * @return array status, fail_streak, fail_started_at, open (bool), close (bool), started_at (unix|null)
	 */
	public static function transition( array $monitor, $ok, $at, $threshold ) {
		$threshold = max( 1, min( 10, (int) $threshold ) );
		$status    = isset( $monitor['status'] ) ? (string) $monitor['status'] : 'pending';
		$streak    = isset( $monitor['fail_streak'] ) ? (int) $monitor['fail_streak'] : 0;
		$since     = isset( $monitor['fail_started_at'] ) && $monitor['fail_started_at'] ? (int) $monitor['fail_started_at'] : null;
		$out       = array(
			'status'          => $status,
			'fail_streak'     => $streak,
			'fail_started_at' => $since,
			'open'            => false,
			'close'           => false,
			'started_at'      => null,
		);
		if ( $ok ) {
			$out['close']           = 'down' === $status;
			$out['status']          = 'up';
			$out['fail_streak']     = 0;
			$out['fail_started_at'] = null;
			return $out;
		}
		++$streak;
		if ( 1 === $streak || null === $since ) {
			$since = (int) $at;
		}
		$out['fail_streak']     = $streak;
		$out['fail_started_at'] = $since;
		if ( 'down' !== $status && $streak >= $threshold ) {
			$out['status']     = 'down';
			$out['open']       = true;
			$out['started_at'] = $since;
		} elseif ( 'down' !== $status && 'up' !== $status ) {
			// First checks of a new monitor that fail stay "pending" until confirmed.
			$out['status'] = 'pending';
		}
		return $out;
	}

	/**
	 * Whether a local time falls inside quiet hours (handles windows over midnight).
	 *
	 * @param int    $now_local Seconds since local midnight (0..86399) or a unix time with $offset.
	 * @param string $start     HH:MM.
	 * @param string $end       HH:MM.
	 * @return bool
	 */
	public static function in_quiet( $now_local, $start, $end ) {
		$s = self::minutes( $start );
		$e = self::minutes( $end );
		if ( null === $s || null === $e || $s === $e ) {
			return false;
		}
		$m = (int) floor( ( (int) $now_local % 86400 ) / 60 );
		if ( $s < $e ) {
			return $m >= $s && $m < $e;
		}
		return $m >= $s || $m < $e;
	}

	/**
	 * HH:MM to minutes after midnight.
	 *
	 * @param string $hhmm Time.
	 * @return int|null
	 */
	public static function minutes( $hhmm ) {
		if ( ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', trim( (string) $hhmm ), $m ) ) {
			return null;
		}
		return (int) $m[1] * 60 + (int) $m[2];
	}

	/**
	 * Uptime percentage over a window, from incidents.
	 *
	 * @param array $incidents [ [ start (unix), end (unix|null) ], ... ].
	 * @param int   $window_s  Window length in seconds.
	 * @param int   $now       Now (unix).
	 * @param int   $since     Monitoring started (unix).
	 * @return array pct (float|null), down_s (int), covered_s (int), partial (bool)
	 */
	public static function uptime( array $incidents, $window_s, $now, $since ) {
		$from    = max( (int) $now - (int) $window_s, (int) $since );
		$covered = (int) $now - $from;
		if ( $covered <= 0 ) {
			return array(
				'pct'       => null,
				'down_s'    => 0,
				'covered_s' => 0,
				'partial'   => true,
			);
		}
		$ranges = array();
		foreach ( $incidents as $inc ) {
			$a = max( $from, (int) $inc[0] );
			$b = min( (int) $now, null === $inc[1] ? (int) $now : (int) $inc[1] );
			if ( $b > $a ) {
				$ranges[] = array( $a, $b );
			}
		}
		usort(
			$ranges,
			function ( $x, $y ) {
				return $x[0] - $y[0];
			}
		);
		$down = 0;
		$cur  = null;
		foreach ( $ranges as $r ) {
			if ( null === $cur ) {
				$cur = $r;
				continue;
			}
			if ( $r[0] <= $cur[1] ) {
				$cur[1] = max( $cur[1], $r[1] );
			} else {
				$down += $cur[1] - $cur[0];
				$cur   = $r;
			}
		}
		if ( null !== $cur ) {
			$down += $cur[1] - $cur[0];
		}
		$pct = 100 * ( 1 - $down / $covered );
		return array(
			'pct'       => round( max( 0, min( 100, $pct ) ), 3 ),
			'down_s'    => (int) $down,
			'covered_s' => (int) $covered,
			'partial'   => ( (int) $now - (int) $since ) < (int) $window_s,
		);
	}

	/**
	 * Which SSL alert step is due (0 = none).
	 *
	 * @param int $days_left    Days until expiry.
	 * @param int $last_alerted Smallest step already alerted for this certificate (0 = none).
	 * @param int $first_step   First step (setting, default 14).
	 * @return int Step to alert now, or 0.
	 */
	public static function ssl_step( $days_left, $last_alerted, $first_step = 14 ) {
		$steps    = self::SSL_STEPS;
		$steps[0] = max( 2, min( 60, (int) $first_step ) );
		$due      = 0;
		foreach ( $steps as $step ) {
			if ( (int) $days_left <= $step ) {
				$due = $step;
			}
		}
		if ( 0 === $due ) {
			return 0;
		}
		if ( $last_alerted > 0 && $last_alerted <= $due ) {
			return 0;
		}
		return $due;
	}

	/**
	 * Parse UptimeRobot "custom_uptime_ratio" ("99.9-100-99.98-99.99") for 1-7-30-90 days.
	 *
	 * @param string $ratio Ratio string.
	 * @return array 24h, 7d, 30d, 90d (float|null)
	 */
	public static function robot_ratios( $ratio ) {
		$parts = explode( '-', (string) $ratio );
		$keys  = array( '24h', '7d', '30d', '90d' );
		$out   = array();
		foreach ( $keys as $i => $k ) {
			$out[ $k ] = isset( $parts[ $i ] ) && is_numeric( $parts[ $i ] ) ? round( (float) $parts[ $i ], 3 ) : null;
		}
		return $out;
	}

	/**
	 * UptimeRobot monitor status code to a Helix status.
	 *
	 * @param int $code 0 paused, 1 not checked yet, 2 up, 8 seems down, 9 down.
	 * @return string
	 */
	public static function robot_status( $code ) {
		$map = array(
			0 => 'paused',
			1 => 'pending',
			2 => 'up',
			8 => 'down',
			9 => 'down',
		);
		return isset( $map[ (int) $code ] ) ? $map[ (int) $code ] : 'pending';
	}

	/**
	 * Incidents from UptimeRobot logs (type 1 = down; duration in seconds).
	 *
	 * @param array  $logs   Logs (newest first, as the API returns them).
	 * @param string $status Current Helix status of the monitor.
	 * @param int    $now    Now.
	 * @return array [ [ log_id, start, end|null, detail, code ] ]
	 */
	public static function robot_incidents( array $logs, $status, $now ) {
		$out    = array();
		$newest = true;
		foreach ( $logs as $log ) {
			$type = isset( $log['type'] ) ? (int) $log['type'] : 0;
			if ( 1 !== $type ) {
				if ( in_array( $type, array( 1, 2 ), true ) ) {
					$newest = false;
				}
				continue;
			}
			$start  = isset( $log['datetime'] ) ? (int) $log['datetime'] : 0;
			$dur    = isset( $log['duration'] ) ? (int) $log['duration'] : 0;
			$open   = $newest && 'down' === $status;
			$detail = '';
			$code   = 0;
			if ( isset( $log['reason'] ) && is_array( $log['reason'] ) ) {
				$detail = isset( $log['reason']['detail'] ) ? (string) $log['reason']['detail'] : '';
				$code   = isset( $log['reason']['code'] ) && is_numeric( $log['reason']['code'] ) ? (int) $log['reason']['code'] : 0;
			}
			if ( $start > 0 ) {
				$out[] = array(
					'log_id' => isset( $log['id'] ) ? (string) $log['id'] : (string) $start,
					'start'  => $start,
					'end'    => $open ? null : min( (int) $now, $start + max( 0, $dur ) ),
					'detail' => self::clip( $detail, 190 ),
					'code'   => $code,
				);
			}
			$newest = false;
		}
		return $out;
	}

	/**
	 * Normalise a list of E.164 phone numbers.
	 *
	 * @param string $list Comma/space separated.
	 * @return string[]
	 */
	public static function phones( $list ) {
		$out = array();
		foreach ( preg_split( '/[,;\r\n]+/', (string) $list ) as $p ) {
			$p = preg_replace( '/[^\d+]/', '', (string) $p );
			if ( preg_match( '/^\+[1-9]\d{6,14}$/', $p ) ) {
				$out[] = $p;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Human duration (English fallback used in alerts; the UI formats its own).
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	public static function human_duration( $seconds ) {
		$s = max( 0, (int) $seconds );
		if ( $s < 60 ) {
			return $s . 's';
		}
		$m = (int) floor( $s / 60 );
		if ( $m < 60 ) {
			return $m . 'm';
		}
		$h = (int) floor( $m / 60 );
		if ( $h < 48 ) {
			return $h . 'h ' . ( $m % 60 ) . 'm';
		}
		return (int) floor( $h / 24 ) . 'd ' . ( $h % 24 ) . 'h';
	}

	/**
	 * Clip a string.
	 *
	 * @param string $text Text.
	 * @param int    $max  Max length.
	 * @return string
	 */
	public static function clip( $text, $max ) {
		$text = (string) $text;
		if ( strlen( $text ) <= $max ) {
			return $text;
		}
		return substr( $text, 0, $max - 1 ) . '…';
	}
}
