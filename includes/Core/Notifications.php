<?php
/**
 * In-app notifications (the bell). Stored in hlx_inbox. Never sends email.
 *
 * @package Helix
 */

namespace Helix\Core;

defined( 'ABSPATH' ) || exit;

/**
 * user_id 0 = every Helix manager. Read state is per user (read_by JSON list of user ids).
 */
final class Notifications {

	/**
	 * Max stored rows.
	 */
	const MAX_ROWS = 500;

	/**
	 * Table.
	 *
	 * @return string
	 */
	public static function table() {
		return Schema::table( 'inbox' );
	}

	/**
	 * Add a notification. Same dedupe key within 24 hours is ignored.
	 *
	 * @param array $n type, severity, title, body, link (admin-relative path or URL), user_id, dedupe.
	 * @return int Id (0 when skipped).
	 */
	public static function add( array $n ) {
		global $wpdb;
		$title = isset( $n['title'] ) ? wp_strip_all_tags( (string) $n['title'] ) : '';
		if ( '' === $title ) {
			return 0;
		}
		$type     = isset( $n['type'] ) ? substr( preg_replace( '/[^a-z0-9_.\-]/', '', strtolower( (string) $n['type'] ) ), 0, 60 ) : 'general';
		$severity = isset( $n['severity'] ) && in_array( $n['severity'], Events::SEVERITIES, true ) ? $n['severity'] : 'info';
		$dedupe   = md5( isset( $n['dedupe'] ) ? (string) $n['dedupe'] : $type . '|' . $title );
		$table    = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$dupe = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE dedupe = %s AND created_at >= %s LIMIT 1", $dedupe, gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		if ( $dupe ) {
			return 0;
		}
		$ok = $wpdb->insert(
			$table,
			array(
				'user_id'    => isset( $n['user_id'] ) ? absint( $n['user_id'] ) : 0,
				'type'       => $type,
				'severity'   => $severity,
				'title'      => substr( $title, 0, 255 ),
				'body'       => isset( $n['body'] ) ? wp_kses_post( (string) $n['body'] ) : '',
				'link'       => isset( $n['link'] ) ? substr( esc_url_raw( (string) $n['link'] ), 0, 255 ) : '',
				'dedupe'     => $dedupe,
				'read_by'    => '[]',
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		if ( ! $ok ) {
			return 0;
		}
		$id  = (int) $wpdb->insert_id;
		$cut = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", self::MAX_ROWS ) );
		if ( $cut > 0 ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $cut ) );
		}
		// phpcs:enable
		/**
		 * Fires after a notification was added.
		 *
		 * @param int   $id Id.
		 * @param array $n  Input.
		 */
		do_action( 'helix_notification_added', $id, $n );
		return $id;
	}

	/**
	 * Notifications for a user (newest first).
	 *
	 * @param int $user_id User.
	 * @param int $limit   Limit.
	 * @return array items, unread.
	 */
	public static function for_user( $user_id, $limit = 30 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id IN (0, %d) ORDER BY id DESC LIMIT %d", (int) $user_id, max( 1, min( 100, (int) $limit ) ) ), ARRAY_A );
		$items  = array();
		$unread = 0;
		foreach ( (array) $rows as $row ) {
			$read_by = json_decode( (string) $row['read_by'], true );
			$read    = is_array( $read_by ) && in_array( (int) $user_id, array_map( 'intval', $read_by ), true );
			if ( ! $read ) {
				++$unread;
			}
			$items[] = array(
				'id'         => (int) $row['id'],
				'type'       => (string) $row['type'],
				'severity'   => (string) $row['severity'],
				'title'      => (string) $row['title'],
				'body'       => (string) $row['body'],
				'link'       => (string) $row['link'],
				'read'       => $read,
				'created_at' => mysql2date( 'c', $row['created_at'] . '+00:00', false ),
			);
		}
		return array(
			'items'  => $items,
			'unread' => $unread,
		);
	}

	/**
	 * Mark notifications read for a user.
	 *
	 * @param int        $user_id User.
	 * @param int[]|null $ids     Ids, or null for all.
	 * @return int Marked count.
	 */
	public static function mark_read( $user_id, $ids = null ) {
		global $wpdb;
		$table   = self::table();
		$user_id = (int) $user_id;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, read_by FROM {$table} WHERE user_id IN (0, %d) ORDER BY id DESC LIMIT %d", $user_id, self::MAX_ROWS ), ARRAY_A );
		$ids  = null === $ids ? null : array_map( 'intval', (array) $ids );
		$n    = 0;
		foreach ( (array) $rows as $row ) {
			if ( null !== $ids && ! in_array( (int) $row['id'], $ids, true ) ) {
				continue;
			}
			$read_by = json_decode( (string) $row['read_by'], true );
			$read_by = is_array( $read_by ) ? array_map( 'intval', $read_by ) : array();
			if ( in_array( $user_id, $read_by, true ) ) {
				continue;
			}
			$read_by[] = $user_id;
			$wpdb->update( $table, array( 'read_by' => wp_json_encode( array_values( array_unique( $read_by ) ) ) ), array( 'id' => (int) $row['id'] ) );
			++$n;
		}
		// phpcs:enable
		return $n;
	}
}
