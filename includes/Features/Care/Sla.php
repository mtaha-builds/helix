<?php
/**
 * SLA policy, business-hours calendar and timers.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

use Helix\Core\Events;
use Helix\Core\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Policy is stored in option helix_care_sla:
 * {
 *   timezone: 'Europe/London' | '' (site time zone),
 *   days: [1..7] (ISO, 1 = Monday), start: '09:00', end: '17:00',
 *   holidays: ['2026-12-25', ...],
 *   targets: { urgent: { response: 60, resolution: 1440, calendar: '24x7' }, ... }  (minutes)
 * }
 */
class Sla {

	const OPTION = 'helix_care_sla';

	// Flag bits on care_tickets.sla_flags.
	const RESPONSE_WARNED   = 1;
	const RESPONSE_BREACHED = 2;
	const RESOLVE_WARNED    = 4;
	const RESOLVE_BREACHED  = 8;

	/**
	 * Priorities in order.
	 *
	 * @return string[]
	 */
	public static function priorities() {
		return array( 'urgent', 'high', 'normal', 'low' );
	}

	/**
	 * Default policy.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'timezone' => '',
			'days'     => array( 1, 2, 3, 4, 5 ),
			'start'    => '09:00',
			'end'      => '17:00',
			'holidays' => array(),
			'warn_at'  => 80,
			'targets'  => array(
				'urgent' => array(
					'response'   => 60,
					'resolution' => 1440,
					'calendar'   => '24x7',
				),
				'high'   => array(
					'response'   => 240,
					'resolution' => 960,
					'calendar'   => 'business',
				),
				'normal' => array(
					'response'   => 480,
					'resolution' => 2400,
					'calendar'   => 'business',
				),
				'low'    => array(
					'response'   => 960,
					'resolution' => 4800,
					'calendar'   => 'business',
				),
			),
		);
	}

	/**
	 * Stored policy merged with defaults.
	 *
	 * @return array
	 */
	public static function policy() {
		$stored = get_option( self::OPTION, array() );
		return self::sanitize( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Save a policy.
	 *
	 * @param array $input Input.
	 * @return array
	 */
	public static function save( array $input ) {
		$clean = self::sanitize( $input );
		update_option( self::OPTION, $clean, false );
		return $clean;
	}

	/**
	 * Sanitize a policy (pure apart from timezone_identifiers_list()).
	 *
	 * @param array $in Input.
	 * @return array
	 */
	public static function sanitize( array $in ) {
		$d   = self::defaults();
		$out = $d;
		if ( isset( $in['timezone'] ) ) {
			$tz              = (string) $in['timezone'];
			$out['timezone'] = ( '' === $tz || in_array( $tz, timezone_identifiers_list(), true ) ) ? $tz : '';
		}
		if ( isset( $in['days'] ) && is_array( $in['days'] ) ) {
			$days = array();
			foreach ( $in['days'] as $day ) {
				$day = (int) $day;
				if ( $day >= 1 && $day <= 7 ) {
					$days[] = $day;
				}
			}
			$days        = array_values( array_unique( $days ) );
			sort( $days );
			$out['days'] = $days ? $days : $d['days'];
		}
		foreach ( array( 'start', 'end' ) as $key ) {
			if ( isset( $in[ $key ] ) && preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', (string) $in[ $key ] ) ) {
				$out[ $key ] = (string) $in[ $key ];
			}
		}
		if ( self::minutes_of( $out['end'] ) <= self::minutes_of( $out['start'] ) ) {
			$out['start'] = $d['start'];
			$out['end']   = $d['end'];
		}
		if ( isset( $in['holidays'] ) && is_array( $in['holidays'] ) ) {
			$hol = array();
			foreach ( $in['holidays'] as $h ) {
				if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $h ) ) {
					$hol[] = (string) $h;
				}
			}
			$out['holidays'] = array_slice( array_values( array_unique( $hol ) ), 0, 60 );
		}
		if ( isset( $in['warn_at'] ) ) {
			$out['warn_at'] = max( 50, min( 95, (int) $in['warn_at'] ) );
		}
		if ( isset( $in['targets'] ) && is_array( $in['targets'] ) ) {
			foreach ( self::priorities() as $p ) {
				if ( empty( $in['targets'][ $p ] ) || ! is_array( $in['targets'][ $p ] ) ) {
					continue;
				}
				$t = $in['targets'][ $p ];
				if ( isset( $t['response'] ) ) {
					$out['targets'][ $p ]['response'] = max( 5, min( 60 * 24 * 30, (int) $t['response'] ) );
				}
				if ( isset( $t['resolution'] ) ) {
					$out['targets'][ $p ]['resolution'] = max( 15, min( 60 * 24 * 90, (int) $t['resolution'] ) );
				}
				if ( isset( $t['calendar'] ) ) {
					$out['targets'][ $p ]['calendar'] = '24x7' === $t['calendar'] ? '24x7' : 'business';
				}
			}
		}
		return $out;
	}

	/**
	 * "HH:MM" to minutes after midnight.
	 *
	 * @param string $hm Time.
	 * @return int
	 */
	public static function minutes_of( $hm ) {
		$parts = explode( ':', (string) $hm );
		return ( (int) $parts[0] ) * 60 + ( isset( $parts[1] ) ? (int) $parts[1] : 0 );
	}

	/**
	 * Time zone of the policy.
	 *
	 * @param array $policy Policy.
	 * @return \DateTimeZone
	 */
	public static function tz( array $policy ) {
		if ( ! empty( $policy['timezone'] ) ) {
			try {
				return new \DateTimeZone( $policy['timezone'] );
			} catch ( \Exception $e ) {
				unset( $e );
			}
		}
		return function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
	}

	/**
	 * Add working minutes to a timestamp.
	 *
	 * @param int    $start    Unix time.
	 * @param int    $minutes  Minutes to add.
	 * @param array  $policy   Policy.
	 * @param string $calendar '24x7' | 'business'.
	 * @return int Unix time.
	 */
	public static function add_minutes( $start, $minutes, array $policy, $calendar ) {
		$minutes = max( 0, (int) $minutes );
		if ( '24x7' === $calendar ) {
			return (int) $start + $minutes * 60;
		}
		$tz    = self::tz( $policy );
		$open  = self::minutes_of( $policy['start'] );
		$close = self::minutes_of( $policy['end'] );
		$cur   = ( new \DateTimeImmutable( '@' . (int) $start ) )->setTimezone( $tz );
		$left  = $minutes * 60;
		for ( $guard = 0; $guard < 800; $guard++ ) {
			$day_start = $cur->setTime( 0, 0, 0 );
			if ( self::is_working_day( $cur, $policy ) ) {
				$o = $day_start->getTimestamp() + $open * 60;
				$c = $day_start->getTimestamp() + $close * 60;
				$t = max( $cur->getTimestamp(), $o );
				if ( $t < $c ) {
					$avail = $c - $t;
					if ( $left <= $avail ) {
						return $t + $left;
					}
					$left -= $avail;
				}
			}
			$cur = $day_start->modify( '+1 day' );
		}
		return (int) $start + $minutes * 60;
	}

	/**
	 * Working seconds between two timestamps.
	 *
	 * @param int    $from     Unix time.
	 * @param int    $to       Unix time.
	 * @param array  $policy   Policy.
	 * @param string $calendar Calendar.
	 * @return int
	 */
	public static function elapsed( $from, $to, array $policy, $calendar ) {
		$from = (int) $from;
		$to   = (int) $to;
		if ( $to <= $from ) {
			return 0;
		}
		if ( '24x7' === $calendar ) {
			return $to - $from;
		}
		$tz    = self::tz( $policy );
		$open  = self::minutes_of( $policy['start'] );
		$close = self::minutes_of( $policy['end'] );
		$cur   = ( new \DateTimeImmutable( '@' . $from ) )->setTimezone( $tz );
		$sum   = 0;
		for ( $guard = 0; $guard < 800 && $cur->getTimestamp() < $to; $guard++ ) {
			$day_start = $cur->setTime( 0, 0, 0 );
			if ( self::is_working_day( $cur, $policy ) ) {
				$o = max( $cur->getTimestamp(), $day_start->getTimestamp() + $open * 60 );
				$c = min( $to, $day_start->getTimestamp() + $close * 60 );
				if ( $c > $o ) {
					$sum += $c - $o;
				}
			}
			$cur = $day_start->modify( '+1 day' );
		}
		return $sum;
	}

	/**
	 * Whether a local date is a working day.
	 *
	 * @param \DateTimeImmutable $date   Local date.
	 * @param array              $policy Policy.
	 * @return bool
	 */
	public static function is_working_day( \DateTimeImmutable $date, array $policy ) {
		if ( ! in_array( (int) $date->format( 'N' ), array_map( 'intval', $policy['days'] ), true ) ) {
			return false;
		}
		return ! in_array( $date->format( 'Y-m-d' ), (array) $policy['holidays'], true );
	}

	/**
	 * Due dates for a new ticket.
	 *
	 * @param string $priority Priority.
	 * @param int    $created  Unix time.
	 * @return array [ response_due, resolution_due ] as GMT 'Y-m-d H:i:s'.
	 */
	public static function due_dates( $priority, $created ) {
		$policy = self::policy();
		$t      = isset( $policy['targets'][ $priority ] ) ? $policy['targets'][ $priority ] : $policy['targets']['normal'];
		return array(
			gmdate( 'Y-m-d H:i:s', self::add_minutes( $created, $t['response'], $policy, $t['calendar'] ) ),
			gmdate( 'Y-m-d H:i:s', self::add_minutes( $created, $t['resolution'], $policy, $t['calendar'] ) ),
		);
	}

	/**
	 * Timer state of a ticket row for the UI.
	 *
	 * @param array    $row Ticket row.
	 * @param int|null $now Unix time.
	 * @return array
	 */
	public static function timers( array $row, $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$policy = self::policy();
		$p      = isset( $policy['targets'][ $row['priority'] ] ) ? $row['priority'] : 'normal';
		$t      = $policy['targets'][ $p ];
		$closed = in_array( $row['status'], array( 'resolved', 'closed' ), true );
		$out    = array();
		foreach ( array(
			'response'   => array( 'response_due', 'first_response_at', $t['response'] ),
			'resolution' => array( 'resolution_due', 'resolved_at', $t['resolution'] ),
		) as $key => $def ) {
			$due  = empty( $row[ $def[0] ] ) ? 0 : strtotime( $row[ $def[0] ] . ' UTC' );
			$done = empty( $row[ $def[1] ] ) ? 0 : strtotime( $row[ $def[1] ] . ' UTC' );
			if ( ! $due ) {
				$out[ $key ] = array( 'state' => 'none' );
				continue;
			}
			$created = strtotime( $row['created_at'] . ' UTC' );
			$end     = $done ? $done : ( ( 'response' === $key || ! $closed ) ? $now : $now );
			$used    = self::elapsed( $created, $end, $policy, $t['calendar'] );
			$total   = max( 60, $def[2] * 60 );
			$percent = (int) min( 999, round( $used / $total * 100 ) );
			if ( $done ) {
				$state = $done <= $due ? 'met' : 'missed';
			} elseif ( 'resolution' === $key && $closed ) {
				$state = 'met';
			} elseif ( $now > $due ) {
				$state = 'breached';
			} elseif ( $percent >= (int) $policy['warn_at'] ) {
				$state = 'warning';
			} else {
				$state = 'running';
			}
			$out[ $key ] = array(
				'state'    => $state,
				'due'      => gmdate( 'c', $due ),
				'done'     => $done ? gmdate( 'c', $done ) : null,
				'percent'  => $percent,
				'calendar' => $t['calendar'],
				'target'   => (int) $def[2],
			);
		}
		return $out;
	}

	/**
	 * Hourly cron: warn and flag breaches once per ticket and timer.
	 *
	 * @return void
	 */
	public static function cron() {
		$f = Feature::instance();
		if ( ! $f || ! $f->setting( 'sla_enabled', true ) || ! Tickets::ready() ) {
			return;
		}
		foreach ( Tickets::open_rows( 300 ) as $row ) {
			$timers = self::timers( $row );
			$flags  = (int) $row['sla_flags'];
			$new    = $flags;
			$map    = array(
				'response'   => array( self::RESPONSE_WARNED, self::RESPONSE_BREACHED, __( 'first response', 'helix' ) ),
				'resolution' => array( self::RESOLVE_WARNED, self::RESOLVE_BREACHED, __( 'resolution', 'helix' ) ),
			);
			foreach ( $map as $key => $bits ) {
				$state = isset( $timers[ $key ]['state'] ) ? $timers[ $key ]['state'] : 'none';
				$num   = Tickets::number( (int) $row['id'] );
				if ( 'breached' === $state && ! ( $flags & $bits[1] ) ) {
					$new  |= $bits[1] | $bits[0];
					/* translators: 1: ticket number, 2: "first response" or "resolution" */
					$title = sprintf( __( '%1$s missed its %2$s target', 'helix' ), $num, $bits[2] );
					Notifications::add(
						array(
							'type'     => 'care.sla',
							'severity' => 'high',
							'title'    => $title,
							'body'     => (string) $row['subject'],
							'link'     => Tickets::admin_link( (int) $row['id'] ),
							'dedupe'   => 'care-sla-b-' . $key . '-' . $row['id'],
						)
					);
					Delivery::event( 'care.sla.breached', 'high', $title, $row );
				} elseif ( 'warning' === $state && ! ( $flags & $bits[0] ) ) {
					$new  |= $bits[0];
					/* translators: 1: ticket number, 2: "first response" or "resolution" */
					$title = sprintf( __( '%1$s is close to its %2$s target', 'helix' ), $num, $bits[2] );
					Notifications::add(
						array(
							'type'     => 'care.sla',
							'severity' => 'medium',
							'title'    => $title,
							'body'     => (string) $row['subject'],
							'link'     => Tickets::admin_link( (int) $row['id'] ),
							'dedupe'   => 'care-sla-w-' . $key . '-' . $row['id'],
						)
					);
					Delivery::event( 'care.sla.warning', 'medium', $title, $row );
				}
			}
			if ( $new !== $flags ) {
				Tickets::set_flags( (int) $row['id'], $new );
			}
		}
	}
}
