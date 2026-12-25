<?php
/**
 * Uptime alerts: in-app bell, Helix events (routed to Agency channels), email and SMS.
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

use Helix\Core\Events;
use Helix\Core\Notifications;
use Helix\Monitoring\NotificationManager;

defined( 'ABSPATH' ) || exit;

/**
 * Channels:
 * - Bell (Notifications::add): always, never muted, never leaves the site.
 * - Events uptime.down / uptime.up / uptime.ssl_expiring: picked up by Agency channels the owner
 *   configured (Slack, Teams, Discord, webhook). Only emitted when "alert_channels" is on.
 * - Email (wp_mail): off by default.
 * - SMS (Twilio, owner's own account): off by default, capped at SMS_PER_HOUR.
 * Quiet hours hold events, email and SMS; they go out when quiet hours end.
 */
final class Alerts {

	/**
	 * SMS cap per rolling hour.
	 */
	const SMS_PER_HOUR = 10;

	/**
	 * SMS counter transient.
	 */
	const SMS_COUNTER = 'helix_uptime_sms_count';

	/**
	 * Whether quiet hours are active now.
	 *
	 * @param array $s Settings.
	 * @return bool
	 */
	public static function quiet_now( array $s ) {
		if ( empty( $s['quiet_enabled'] ) ) {
			return false;
		}
		$local = time() + (int) round( (float) get_option( 'gmt_offset', 0 ) * HOUR_IN_SECONDS );
		if ( function_exists( 'wp_timezone' ) ) {
			$dt    = new \DateTime( 'now', wp_timezone() );
			$local = (int) $dt->format( 'H' ) * 3600 + (int) $dt->format( 'i' ) * 60;
		}
		return Logic::in_quiet( $local, (string) $s['quiet_start'], (string) $s['quiet_end'] );
	}

	/**
	 * Monitor display name.
	 *
	 * @param array $m Monitor.
	 * @return string
	 */
	private static function label( array $m ) {
		return '' !== (string) $m['name'] ? (string) $m['name'] : (string) wp_parse_url( (string) $m['url'], PHP_URL_HOST );
	}

	/**
	 * Cause in words.
	 *
	 * @param string $cause Cause.
	 * @return string
	 */
	public static function cause_label( $cause ) {
		$map = array(
			'dns'             => __( 'Domain does not resolve', 'helix' ),
			'connect'         => __( 'Connection refused', 'helix' ),
			'timeout'         => __( 'No answer in time', 'helix' ),
			'ssl'             => __( 'SSL certificate problem', 'helix' ),
			'http_5xx'        => __( 'Server error', 'helix' ),
			'http_4xx'        => __( 'Page not found or refused', 'helix' ),
			'keyword_missing' => __( 'Expected text missing', 'helix' ),
			'keyword_found'   => __( 'Unwanted text on the page', 'helix' ),
			'unsafe'          => __( 'Address not allowed', 'helix' ),
			'blocked'         => __( 'Answered, but blocked the check', 'helix' ),
			'error'           => __( 'Request failed', 'helix' ),
		);
		return isset( $map[ $cause ] ) ? $map[ $cause ] : $map['error'];
	}

	/**
	 * Site is down (incident confirmed).
	 *
	 * @param array $m        Monitor row.
	 * @param array $incident Incident row.
	 * @param array $s        Settings.
	 * @return string alert_state: sent|muted|none
	 */
	public static function down( array $m, array $incident, array $s ) {
		$name = self::label( $m );
		/* translators: %s: site name */
		$title = sprintf( __( '%s is down', 'helix' ), $name );
		$body  = self::cause_label( (string) $incident['cause'] ) . ( '' !== (string) $incident['detail'] ? ' (' . $incident['detail'] . ')' : '' );
		Notifications::add(
			array(
				'type'     => 'uptime.down',
				'severity' => 'critical',
				'title'    => $title,
				'body'     => $body,
				'link'     => admin_url( 'admin.php?page=helix&p=/uptime&monitor=' . (int) $m['id'] ),
				'dedupe'   => 'uptime-down-' . (int) $incident['id'],
			)
		);
		if ( self::quiet_now( $s ) ) {
			return 'muted';
		}
		self::send( 'uptime.down', 'critical', $title, $body, $m, $incident, $s );
		return 'sent';
	}

	/**
	 * Site is back up.
	 *
	 * @param array $m        Monitor.
	 * @param array $incident Closed incident.
	 * @param array $s        Settings.
	 * @return string recovery_state: sent|muted|none
	 */
	public static function up( array $m, array $incident, array $s ) {
		$name = self::label( $m );
		/* translators: 1: site name, 2: duration */
		$title = sprintf( __( '%1$s is back up after %2$s', 'helix' ), $name, Logic::human_duration( (int) $incident['duration_s'] ) );
		Notifications::add(
			array(
				'type'     => 'uptime.up',
				'severity' => 'info',
				'title'    => $title,
				'body'     => self::cause_label( (string) $incident['cause'] ),
				'link'     => admin_url( 'admin.php?page=helix&p=/uptime&monitor=' . (int) $m['id'] ),
				'dedupe'   => 'uptime-up-' . (int) $incident['id'],
			)
		);
		if ( empty( $s['alert_recovery'] ) ) {
			return 'none';
		}
		if ( 'sent' !== (string) $incident['alert_state'] ) {
			// The down alert never went out (quiet hours): a single summary is sent later.
			return 'muted';
		}
		if ( self::quiet_now( $s ) ) {
			return 'muted';
		}
		self::send( 'uptime.up', 'high', $title, self::cause_label( (string) $incident['cause'] ), $m, $incident, $s );
		return 'sent';
	}

	/**
	 * Certificate expiring soon.
	 *
	 * @param array $m    Monitor.
	 * @param int   $days Days left.
	 * @param array $s    Settings.
	 * @return bool Sent (false = try again later).
	 */
	public static function ssl( array $m, $days, array $s ) {
		$name = self::label( $m );
		$title = $days < 0
			/* translators: %s: site name */
			? sprintf( __( 'The SSL certificate of %s has expired', 'helix' ), $name )
			/* translators: 1: site name, 2: days */
			: sprintf( _n( 'The SSL certificate of %1$s expires in %2$d day', 'The SSL certificate of %1$s expires in %2$d days', max( 0, (int) $days ), 'helix' ), $name, max( 0, (int) $days ) );
		Notifications::add(
			array(
				'type'     => 'uptime.ssl_expiring',
				'severity' => $days <= 3 ? 'high' : 'medium',
				'title'    => $title,
				'body'     => (string) $m['ssl_issuer'],
				'link'     => admin_url( 'admin.php?page=helix&p=/uptime&monitor=' . (int) $m['id'] ),
				'dedupe'   => 'uptime-ssl-' . (int) $m['id'] . '-' . (int) $days,
			)
		);
		if ( empty( $s['alert_ssl'] ) ) {
			return true;
		}
		if ( self::quiet_now( $s ) ) {
			return false;
		}
		self::send( 'uptime.ssl_expiring', $days <= 3 ? 'high' : 'medium', $title, (string) $m['ssl_issuer'], $m, array(), $s );
		return true;
	}

	/**
	 * Flush alerts held back by quiet hours.
	 *
	 * @param array $s Settings.
	 * @return int Sent.
	 */
	public static function flush_muted( array $s ) {
		if ( self::quiet_now( $s ) ) {
			return 0;
		}
		$n = 0;
		foreach ( Repo::pending_alerts() as $inc ) {
			$m = Repo::monitor( (int) $inc['monitor_id'] );
			if ( ! $m ) {
				Repo::update_incident(
					(int) $inc['id'],
					array(
						'alert_state'    => 'none',
						'recovery_state' => 'none',
					)
				);
				continue;
			}
			$name = self::label( $m );
			$open = empty( $inc['ended_at'] );
			if ( 'muted' === $inc['alert_state'] ) {
				if ( $open ) {
					/* translators: 1: site name, 2: duration */
					$title = sprintf( __( '%1$s has been down for %2$s', 'helix' ), $name, Logic::human_duration( time() - Repo::ts( $inc['started_at'] ) ) );
					self::send( 'uptime.down', 'critical', $title, self::cause_label( (string) $inc['cause'] ), $m, $inc, $s );
					Repo::update_incident( (int) $inc['id'], array( 'alert_state' => 'sent' ) );
				} else {
					if ( ! empty( $s['alert_recovery'] ) ) {
						/* translators: 1: site name, 2: duration */
						$title = sprintf( __( '%1$s was down for %2$s during quiet hours and is back up', 'helix' ), $name, Logic::human_duration( (int) $inc['duration_s'] ) );
						self::send( 'uptime.up', 'high', $title, self::cause_label( (string) $inc['cause'] ), $m, $inc, $s );
					}
					Repo::update_incident(
						(int) $inc['id'],
						array(
							'alert_state'    => 'sent',
							'recovery_state' => 'sent',
						)
					);
				}
				++$n;
				continue;
			}
			if ( 'muted' === $inc['recovery_state'] ) {
				/* translators: 1: site name, 2: duration */
				$title = sprintf( __( '%1$s is back up after %2$s', 'helix' ), $name, Logic::human_duration( (int) $inc['duration_s'] ) );
				self::send( 'uptime.up', 'high', $title, self::cause_label( (string) $inc['cause'] ), $m, $inc, $s );
				Repo::update_incident( (int) $inc['id'], array( 'recovery_state' => 'sent' ) );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Send through every opted-in channel.
	 *
	 * @param string $type     Event type.
	 * @param string $severity Severity.
	 * @param string $title    Title.
	 * @param string $body     Body.
	 * @param array  $m        Monitor.
	 * @param array  $incident Incident (may be empty).
	 * @param array  $s        Settings.
	 * @return array channel => ok
	 */
	public static function send( $type, $severity, $title, $body, array $m, array $incident, array $s ) {
		$out  = array();
		$link = admin_url( 'admin.php?page=helix&p=/uptime&monitor=' . (int) $m['id'] );
		if ( ! empty( $s['alert_channels'] ) ) {
			Events::emit(
				$type,
				$severity,
				$title,
				array(
					'monitor_id'  => (int) $m['id'],
					'site'        => (string) $m['name'],
					'url'         => (string) $m['url'],
					'cause'       => isset( $incident['cause'] ) ? (string) $incident['cause'] : '',
					'started_at'  => isset( $incident['started_at'] ) ? (string) $incident['started_at'] : '',
					'duration_s'  => isset( $incident['duration_s'] ) ? (int) $incident['duration_s'] : 0,
					'kb'          => 'uptime.ssl_expiring' === $type ? 'uptime.ssl' : 'uptime.down',
				)
			);
			$out['channels'] = true;
		}
		if ( ! empty( $s['alert_email'] ) ) {
			$out['email'] = self::email( $title, $body, (string) $m['url'], $link, $s );
		}
		if ( ! empty( $s['alert_sms'] ) && ( 'uptime.down' === $type || 'uptime.up' === $type || ! empty( $s['sms_ssl'] ) ) ) {
			$out['sms'] = self::sms( $title, $s );
		}
		return $out;
	}

	/**
	 * Recipients.
	 *
	 * @param array $s Settings.
	 * @return string[]
	 */
	public static function recipients( array $s ) {
		$list = array_filter( array_map( 'trim', explode( ',', (string) $s['alert_emails'] ) ), 'is_email' );
		if ( ! $list && class_exists( NotificationManager::class ) ) {
			$list = NotificationManager::recipients();
		}
		if ( ! $list ) {
			$admin = (string) get_option( 'admin_email' );
			$list  = is_email( $admin ) ? array( $admin ) : array();
		}
		return array_values( array_unique( $list ) );
	}

	/**
	 * Email.
	 *
	 * @param string $title Title.
	 * @param string $body  Body.
	 * @param string $url   Monitored URL.
	 * @param string $link  Helix link.
	 * @param array  $s     Settings.
	 * @return bool
	 */
	public static function email( $title, $body, $url, $link, array $s ) {
		$to = self::recipients( $s );
		if ( ! $to ) {
			return false;
		}
		$lines = array(
			$title,
			'',
			$body,
			/* translators: %s: URL */
			sprintf( __( 'Address: %s', 'helix' ), $url ),
			/* translators: %s: time */
			sprintf( __( 'Time: %s', 'helix' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ),
			'',
			/* translators: %s: link */
			sprintf( __( 'Details: %s', 'helix' ), $link ),
			'',
			__( 'Sent by Helix uptime monitoring. Change alerts in Helix > Uptime > Alerts.', 'helix' ),
		);
		return (bool) wp_mail( $to, '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . $title, implode( "\n", $lines ) );
	}

	/**
	 * SMS through the owner's Twilio account.
	 *
	 * @param string $text Text.
	 * @param array  $s    Settings.
	 * @return bool|string true or error code.
	 */
	public static function sms( $text, array $s ) {
		$sid   = Vault::get( 'twilio_sid' );
		$token = Vault::get( 'twilio_token' );
		$from  = Vault::get( 'twilio_from' );
		$to    = Logic::phones( (string) $s['sms_to'] );
		if ( '' === $sid || '' === $token || '' === $from || ! $to ) {
			return 'not_configured';
		}
		if ( ! preg_match( '/^AC[a-f0-9]{32}$/i', $sid ) ) {
			return 'bad_sid';
		}
		$count = (int) get_transient( self::SMS_COUNTER );
		if ( $count >= self::SMS_PER_HOUR ) {
			return 'rate_limited';
		}
		$ok     = true;
		$sender = preg_match( '/^MG[a-f0-9]{32}$/i', $from ) ? array( 'MessagingServiceSid' => $from ) : array( 'From' => $from );
		foreach ( $to as $number ) {
			if ( $count >= self::SMS_PER_HOUR ) {
				// The cap counts messages, not alerts: stop once it is reached.
				break;
			}
			$res = wp_remote_post(
				'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode( $sid ) . '/Messages.json',
				array(
					'timeout' => 10,
					'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $sid . ':' . $token ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'body'    => array_merge(
						$sender,
						array(
							'To'   => $number,
							'Body' => Logic::clip( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . ': ' . $text, 300 ),
						)
					),
				)
			);
			++$count;
			$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
			if ( $code < 200 || $code >= 300 ) {
				$ok = false;
			}
		}
		set_transient( self::SMS_COUNTER, $count, HOUR_IN_SECONDS );
		if ( ! $ok ) {
			Notifications::add(
				array(
					'type'     => 'uptime.sms_failed',
					'severity' => 'medium',
					'title'    => __( 'An uptime SMS could not be sent', 'helix' ),
					'body'     => __( 'Twilio refused the message. Check the account SID, token, sender number and balance in Uptime > Alerts.', 'helix' ),
					'link'     => admin_url( 'admin.php?page=helix&p=/uptime&tab=alerts' ),
					'dedupe'   => 'uptime-sms-failed',
				)
			);
			return 'twilio_error';
		}
		return true;
	}
}
