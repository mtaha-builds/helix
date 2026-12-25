<?php
/**
 * Sending new tickets and replies to the agency: email and Agency channels, both opt-in.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

use Helix\Core\Events;
use Helix\Core\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Nothing leaves the site unless "email_notify" (with an address) or "deliver_channels" is on.
 * Channel delivery reuses the Agency feature: Helix events of type care.* are picked up by the
 * Agency dispatcher for every channel whose event filter includes them.
 */
class Delivery {

	/**
	 * New ticket.
	 *
	 * @param array|null $row  Ticket.
	 * @param string     $body First message.
	 * @return void
	 */
	public static function ticket_created( $row, $body ) {
		if ( ! $row ) {
			return;
		}
		$num = Tickets::number( (int) $row['id'] );
		/* translators: 1: ticket number, 2: subject */
		$title = sprintf( __( 'New ticket %1$s: %2$s', 'helix' ), $num, $row['subject'] );
		Notifications::add(
			array(
				'type'     => 'care.ticket',
				'severity' => 'urgent' === $row['priority'] ? 'high' : 'info',
				'title'    => $title,
				'body'     => wp_trim_words( wp_strip_all_tags( $body ), 30 ),
				'link'     => Tickets::admin_link( (int) $row['id'] ),
				'dedupe'   => 'care-new-' . $row['id'],
			)
		);
		self::event( 'care.ticket.created', 'urgent' === $row['priority'] ? 'high' : 'medium', $title, $row );
		self::mail( $row, $title, $body );
	}

	/**
	 * Client replied.
	 *
	 * @param array|null $row  Ticket.
	 * @param string     $body Reply.
	 * @return void
	 */
	public static function client_replied( $row, $body ) {
		if ( ! $row ) {
			return;
		}
		/* translators: 1: ticket number, 2: subject */
		$title = sprintf( __( 'New reply on %1$s: %2$s', 'helix' ), Tickets::number( (int) $row['id'] ), $row['subject'] );
		self::event( 'care.ticket.reply', 'low', $title, $row );
		self::mail( $row, $title, $body );
	}

	/**
	 * Agency replied (inbound): tell the site's managers in the bell.
	 *
	 * @param array|null $row Ticket.
	 * @return void
	 */
	public static function agency_replied( $row ) {
		if ( ! $row ) {
			return;
		}
		Notifications::add(
			array(
				'type'     => 'care.reply',
				'severity' => 'info',
				/* translators: %s: ticket number */
				'title'    => sprintf( __( 'The agency replied on %s', 'helix' ), Tickets::number( (int) $row['id'] ) ),
				'body'     => (string) $row['subject'],
				'link'     => Tickets::admin_link( (int) $row['id'] ),
			)
		);
	}

	/**
	 * Status change.
	 *
	 * @param array|null $row Ticket.
	 * @return void
	 */
	public static function status_changed( $row ) {
		if ( ! $row ) {
			return;
		}
		/* translators: 1: ticket number, 2: status */
		self::event( 'care.ticket.status', 'info', sprintf( __( '%1$s is now %2$s', 'helix' ), Tickets::number( (int) $row['id'] ), Tickets::status_label( $row['status'] ) ), $row );
	}

	/**
	 * Emit a care.* event for Agency channels, only when channel delivery is on.
	 * Only ticket number, subject, priority, status and a link are included: never the message body,
	 * snapshot or attachments.
	 *
	 * @param string $type     Type.
	 * @param string $severity Severity.
	 * @param string $title    Title.
	 * @param array  $row      Ticket.
	 * @return void
	 */
	public static function event( $type, $severity, $title, array $row ) {
		$f = Feature::instance();
		if ( ! $f || ! $f->setting( 'deliver_channels', false ) ) {
			return;
		}
		Events::emit(
			$type,
			$severity,
			$title,
			array(
				'ticket'   => Tickets::number( (int) $row['id'] ),
				'subject'  => (string) $row['subject'],
				'priority' => (string) $row['priority'],
				'status'   => (string) $row['status'],
				'link'     => Tickets::admin_link( (int) $row['id'] ),
			)
		);
	}

	/**
	 * Email the agency when opted in.
	 *
	 * @param array  $row   Ticket.
	 * @param string $title Subject line.
	 * @param string $body  Body.
	 * @return void
	 */
	private static function mail( array $row, $title, $body ) {
		$f = Feature::instance();
		if ( ! $f || ! $f->setting( 'email_notify', false ) ) {
			return;
		}
		$to = sanitize_email( (string) $f->setting( 'agency_email', '' ) );
		if ( ! is_email( $to ) ) {
			return;
		}
		$t     = Sla::timers( $row );
		$lines = array(
			$title,
			'',
			/* translators: %s: site name */
			sprintf( __( 'Site: %s', 'helix' ), get_bloginfo( 'name' ) . ' (' . home_url( '/' ) . ')' ),
			/* translators: %s: priority */
			sprintf( __( 'Priority: %s', 'helix' ), $row['priority'] ),
		);
		if ( ! empty( $t['response']['due'] ) ) {
			/* translators: %s: date */
			$lines[] = sprintf( __( 'First response due: %s', 'helix' ), get_date_from_gmt( $row['response_due'], 'Y-m-d H:i' ) . ' ' . wp_timezone_string() );
		}
		$lines[] = '';
		$lines[] = wp_strip_all_tags( $body );
		$lines[] = '';
		/* translators: %s: link */
		$lines[] = sprintf( __( 'Open the ticket: %s', 'helix' ), Tickets::admin_link( (int) $row['id'] ) );
		$lines[] = __( 'To reply from your own tools, use the inbound reply webhook shown in Helix > Support desk > Settings.', 'helix' );
		wp_mail( $to, '[' . Tickets::number( (int) $row['id'] ) . '] ' . $row['subject'], implode( "\n", $lines ) );
	}
}
