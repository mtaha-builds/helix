<?php
/**
 * Routes helix_event to opt-in channels through a throttled, retried queue.
 *
 * @package Helix
 */

namespace Helix\Features\Agency;

use Helix\Core\Events;
use Helix\Core\Notifications;
use Helix\Issues\SeverityManager;

defined( 'ABSPATH' ) || exit;

/**
 * Event → per-channel filter → queued delivery → WP-Cron sender (retry once after 5 minutes).
 */
final class Dispatcher {

	/**
	 * Queue cron hook.
	 */
	const CRON = 'helix_agency_deliver';

	/**
	 * Enabled-channel cache transient.
	 */
	const CACHE = 'helix_agency_channels';

	/**
	 * Queue lock transient.
	 */
	const LOCK = 'helix_agency_deliver_lock';

	/**
	 * Seconds before the single retry.
	 */
	const RETRY_AFTER = 300;

	/**
	 * Hard cap for the hourly limit.
	 */
	const MAX_RATE = 120;

	/**
	 * Event type groups offered in the UI (prefix match; empty selection = all).
	 *
	 * @return array value => label
	 */
	public static function event_groups() {
		return array(
			'scan.'         => __( 'Scans', 'helix' ),
			'issue.'        => __( 'Issues', 'helix' ),
			'uptime.'       => __( 'Uptime', 'helix' ),
			'security.'     => __( 'Security', 'helix' ),
			'audit.'        => __( 'Audit log', 'helix' ),
			'maintenance.'  => __( 'Maintenance', 'helix' ),
			'agency.update' => __( 'Updates', 'helix' ),
			'job.failed'    => __( 'Failed jobs', 'helix' ),
			'settings.'     => __( 'Settings changes', 'helix' ),
		);
	}

	/**
	 * Enabled channels (cached).
	 *
	 * @return array
	 */
	private static function channels() {
		$cached = get_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$rows = Repo::ready() ? Repo::channel_rows( true ) : array();
		set_transient( self::CACHE, $rows, HOUR_IN_SECONDS );
		return $rows;
	}

	/**
	 * Whether a channel wants an event.
	 *
	 * @param array $channel Raw channel.
	 * @param array $event   Event.
	 * @return bool
	 */
	public static function matches( array $channel, array $event ) {
		$min = SeverityManager::normalize_severity( (string) $channel['min_severity'] );
		if ( SeverityManager::rank( $event['severity'] ) > SeverityManager::rank( $min ) ) {
			return false;
		}
		$types = json_decode( (string) $channel['events'], true );
		if ( ! is_array( $types ) || ! $types ) {
			return true;
		}
		foreach ( $types as $prefix ) {
			$prefix = (string) $prefix;
			if ( '' !== $prefix && 0 === strpos( (string) $event['type'], $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Listener for helix_event: cheap when no channel is enabled.
	 *
	 * @param array $event Event.
	 * @return void
	 */
	public static function on_event( $event ) {
		if ( ! is_array( $event ) || empty( $event['type'] ) || 0 === strpos( (string) $event['type'], 'agency.delivery' ) || 0 === strpos( (string) $event['type'], 'agency.test' ) ) {
			return;
		}
		$channels = self::channels();
		if ( ! $channels ) {
			return;
		}
		$queued = false;
		foreach ( $channels as $channel ) {
			if ( ! self::matches( $channel, $event ) ) {
				continue;
			}
			$message = self::message_from_event( $event );
			$limit   = max( 1, min( self::MAX_RATE, (int) $channel['rate_limit'] ) );
			if ( Repo::count_deliveries( (int) $channel['id'], '', HOUR_IN_SECONDS ) >= $limit ) {
				Repo::add_delivery(
					array(
						'channel_id' => (int) $channel['id'],
						'target'     => (string) $channel['type'],
						'event_type' => substr( (string) $event['type'], 0, 60 ),
						'severity'   => (string) $event['severity'],
						'title'      => substr( (string) $event['title'], 0, 255 ),
						'status'     => 'skipped',
						'error'      => 'rate_limited',
					)
				);
				continue;
			}
			Repo::add_delivery(
				array(
					'channel_id' => (int) $channel['id'],
					'target'     => (string) $channel['type'],
					'event_type' => substr( (string) $event['type'], 0, 60 ),
					'severity'   => (string) $event['severity'],
					'title'      => substr( (string) $event['title'], 0, 255 ),
					'status'     => 'queued',
					'payload'    => self::encode_message( $message ),
				)
			);
			$queued = true;
		}
		if ( $queued ) {
			self::schedule( time() );
		}
	}

	/**
	 * Normalised message from an event.
	 *
	 * @param array $event Event.
	 * @return array
	 */
	public static function message_from_event( array $event ) {
		return array(
			'id'         => isset( $event['id'] ) ? (int) $event['id'] : 0,
			'type'       => (string) $event['type'],
			'severity'   => (string) $event['severity'],
			'title'      => (string) $event['title'],
			'text'       => '',
			'link'       => admin_url( 'admin.php?page=helix' ),
			'data'       => isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array(),
			'created_at' => isset( $event['created_at'] ) ? (string) $event['created_at'] : gmdate( 'Y-m-d H:i:s' ),
		);
	}

	/**
	 * JSON for storage (capped at 20 KB; data dropped if larger).
	 *
	 * @param array $message Message.
	 * @return string
	 */
	private static function encode_message( array $message ) {
		$json = (string) wp_json_encode( $message );
		if ( strlen( $json ) > 20480 ) {
			$message['data'] = array( 'truncated' => true );
			$json            = (string) wp_json_encode( $message );
		}
		return $json;
	}

	/**
	 * Schedule the queue runner.
	 *
	 * @param int $at Timestamp.
	 * @return void
	 */
	public static function schedule( $at ) {
		$next = wp_next_scheduled( self::CRON );
		if ( $next && $next <= $at + 30 ) {
			return;
		}
		if ( $next ) {
			wp_clear_scheduled_hook( self::CRON );
		}
		wp_schedule_single_event( max( time(), (int) $at ), self::CRON );
	}

	/**
	 * Cron: send due deliveries (~15 s budget, locked).
	 *
	 * @return int Processed.
	 */
	public static function run_queue() {
		if ( ! Repo::ready() || get_transient( self::LOCK ) ) {
			return 0;
		}
		set_transient( self::LOCK, 1, 60 );
		$deadline = microtime( true ) + 15;
		$n        = 0;
		try {
			foreach ( Repo::due_deliveries( 25 ) as $row ) {
				if ( microtime( true ) >= $deadline ) {
					break;
				}
				self::process( $row );
				++$n;
			}
		} finally {
			delete_transient( self::LOCK );
		}
		$pending = Repo::next_pending();
		if ( $pending ) {
			self::schedule( max( time() + 5, (int) strtotime( $pending . ' UTC' ) ) );
		}
		return $n;
	}

	/**
	 * Send one delivery row.
	 *
	 * @param array $row Delivery row.
	 * @return array Result.
	 */
	public static function process( array $row ) {
		$channel = Repo::channel_row( (int) $row['channel_id'] );
		if ( ! $channel ) {
			Repo::update_delivery(
				(int) $row['id'],
				array(
					'status'  => 'skipped',
					'error'   => 'channel_deleted',
					'payload' => null,
				)
			);
			return array( 'ok' => false );
		}
		if ( ! $channel['enabled'] && 'agency.test' !== $row['event_type'] && ! (int) $row['schedule_id'] ) {
			Repo::update_delivery(
				(int) $row['id'],
				array(
					'status' => 'skipped',
					'error'  => 'channel_disabled',
				)
			);
			return array( 'ok' => false );
		}
		$message  = json_decode( (string) $row['payload'], true );
		$message  = is_array( $message ) ? $message : array(
			'type'       => (string) $row['event_type'],
			'severity'   => (string) $row['severity'],
			'title'      => (string) $row['title'],
			'created_at' => (string) $row['created_at'],
		);
		$message  = array_merge(
			array(
				'id'         => 0,
				'type'       => '',
				'severity'   => 'info',
				'title'      => '',
				'text'       => '',
				'link'       => '',
				'data'       => array(),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			$message
		);
		$result   = Sender::post( $channel, Sender::payload( (string) $channel['type'], $message ), (int) $row['id'] );
		$attempts = (int) $row['attempts'] + 1;
		if ( $result['ok'] ) {
			Repo::update_delivery(
				(int) $row['id'],
				array(
					'status'        => 'sent',
					'attempts'      => $attempts,
					'response_code' => (int) $result['code'],
					'error'         => '',
					'duration_ms'   => (int) $result['ms'],
					'payload'       => null,
				)
			);
			Repo::save_channel(
				(int) $channel['id'],
				array(
					'last_status'  => 'sent',
					'last_sent_at' => Repo::now(),
				)
			);
			return $result;
		}
		$final = $attempts >= 2 || 'agency.test' === $row['event_type'];
		Repo::update_delivery(
			(int) $row['id'],
			array(
				'status'          => $final ? 'failed' : 'retrying',
				'attempts'        => $attempts,
				'response_code'   => (int) $result['code'],
				'error'           => substr( (string) $result['error'], 0, 255 ),
				'duration_ms'     => (int) $result['ms'],
				'next_attempt_at' => $final ? null : gmdate( 'Y-m-d H:i:s', time() + self::RETRY_AFTER ),
			)
		);
		Repo::save_channel( (int) $channel['id'], array( 'last_status' => $final ? 'failed' : 'retrying' ) );
		if ( $final && 'agency.test' !== $row['event_type'] ) {
			/* translators: %s: channel name */
			$title = sprintf( __( 'Channel "%s" failed to deliver a notification', 'helix' ), $channel['name'] );
			Events::emit(
				'agency.delivery_failed',
				'medium',
				$title,
				array(
					'channel_id' => (int) $channel['id'],
					'code'       => (int) $result['code'],
					'kb'         => 'agency.delivery_failed',
				)
			);
			Notifications::add(
				array(
					'type'     => 'agency.delivery_failed',
					'severity' => 'medium',
					'title'    => $title,
					'body'     => (string) $result['error'],
					'link'     => admin_url( 'admin.php?page=helix&p=/integrations' ),
					'dedupe'   => 'agency-channel-failed-' . (int) $channel['id'],
				)
			);
		}
		return $result;
	}

	/**
	 * Send immediately (test button, scheduled digests): logged like any delivery.
	 *
	 * @param array $channel     Raw channel.
	 * @param array $message     Message.
	 * @param int   $schedule_id Schedule id.
	 * @return array ok, code, error, ms, delivery_id.
	 */
	public static function send_now( array $channel, array $message, $schedule_id = 0 ) {
		$message = array_merge(
			array(
				'id'         => 0,
				'type'       => 'agency.test',
				'severity'   => 'info',
				'title'      => '',
				'text'       => '',
				'link'       => '',
				'data'       => array(),
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			$message
		);
		$id      = Repo::add_delivery(
			array(
				'channel_id'  => (int) $channel['id'],
				'schedule_id' => (int) $schedule_id,
				'target'      => (string) $channel['type'],
				'event_type'  => substr( (string) $message['type'], 0, 60 ),
				'severity'    => (string) $message['severity'],
				'title'       => substr( (string) $message['title'], 0, 255 ),
				'status'      => 'queued',
				'payload'     => self::encode_message( $message ),
			)
		);
		$row     = array(
			'id'          => $id,
			'channel_id'  => (int) $channel['id'],
			'schedule_id' => (int) $schedule_id,
			'event_type'  => (string) $message['type'],
			'severity'    => (string) $message['severity'],
			'title'       => (string) $message['title'],
			'attempts'    => 0,
			'payload'     => self::encode_message( $message ),
			'created_at'  => $message['created_at'],
		);
		$result  = self::process( $row );
		if ( ! $result['ok'] && 'agency.test' !== $message['type'] ) {
			self::schedule( time() + self::RETRY_AFTER );
		}
		$result['delivery_id'] = $id;
		return $result;
	}
}
