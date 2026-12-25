<?php
/**
 * Ticket storage and actions.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

defined( 'ABSPATH' ) || exit;

/**
 * Tickets repository (hlx_care_tickets + hlx_care_messages).
 */
class Tickets {

	const STATUSES   = array( 'open', 'pending', 'waiting', 'resolved', 'closed' );
	const CATEGORIES = array( 'question', 'bug', 'outage', 'change', 'content', 'security', 'billing', 'other' );

	/**
	 * Table name.
	 *
	 * @param string $which tickets|messages.
	 * @return string
	 */
	public static function table( $which = 'tickets' ) {
		global $wpdb;
		return $wpdb->prefix . 'hlx_care_' . ( 'messages' === $which ? 'messages' : 'tickets' );
	}

	/**
	 * Whether the tables exist (cached per request).
	 *
	 * @return bool
	 */
	public static function ready() {
		static $ready = null;
		if ( null === $ready ) {
			global $wpdb;
			$t     = self::table();
			$ready = $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) );
		}
		return $ready;
	}

	/**
	 * Ticket number.
	 *
	 * @param int $id Id.
	 * @return string
	 */
	public static function number( $id ) {
		return sprintf( 'HLX-TKT-%06d', (int) $id );
	}

	/**
	 * Parse "HLX-TKT-000012" or "12".
	 *
	 * @param string $number Number.
	 * @return int
	 */
	public static function parse_number( $number ) {
		if ( preg_match( '/(\d{1,9})\s*$/', (string) $number, $m ) ) {
			return (int) $m[1];
		}
		return 0;
	}

	/**
	 * Admin link to a ticket.
	 *
	 * @param int $id Id.
	 * @return string
	 */
	public static function admin_link( $id ) {
		return admin_url( 'admin.php?page=helix&p=' . rawurlencode( '/care' ) . '&ticket=' . (int) $id );
	}

	/**
	 * Create a ticket.
	 *
	 * @param array $in subject, description, priority, category, requester_id, assignee_id, source, snapshot(bool), attachments(array).
	 * @return int|\WP_Error Ticket id.
	 */
	public static function create( array $in ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return new \WP_Error( 'care_not_ready', __( 'The support desk tables are not installed yet.', 'helix' ), array( 'status' => 503 ) );
		}
		$subject = isset( $in['subject'] ) ? trim( sanitize_text_field( (string) $in['subject'] ) ) : '';
		$body    = isset( $in['description'] ) ? self::clean_body( $in['description'] ) : '';
		if ( '' === $subject || strlen( $subject ) > 200 ) {
			return new \WP_Error( 'care_subject', __( 'Give the ticket a subject (up to 200 characters).', 'helix' ), array( 'status' => 400 ) );
		}
		if ( '' === $body ) {
			return new \WP_Error( 'care_body', __( 'Describe the problem so the agency can start on it.', 'helix' ), array( 'status' => 400 ) );
		}
		$priority = isset( $in['priority'] ) && in_array( $in['priority'], Sla::priorities(), true ) ? $in['priority'] : 'normal';
		$category = isset( $in['category'] ) && in_array( $in['category'], self::CATEGORIES, true ) ? $in['category'] : 'question';
		$source   = isset( $in['source'] ) && in_array( $in['source'], array( 'admin', 'portal', 'inbound' ), true ) ? $in['source'] : 'admin';
		$req      = isset( $in['requester_id'] ) ? (int) $in['requester_id'] : get_current_user_id();
		$assignee = isset( $in['assignee_id'] ) ? self::valid_assignee( (int) $in['assignee_id'] ) : 0;
		$now      = time();
		$due      = Sla::due_dates( $priority, $now );
		$snapshot = ! empty( $in['snapshot'] ) ? wp_json_encode( Snapshot::build() ) : null;

		$wpdb->insert(
			self::table(),
			array(
				'subject'        => $subject,
				'status'         => 'open',
				'priority'       => $priority,
				'category'       => $category,
				'source'         => $source,
				'requester_id'   => $req,
				'assignee_id'    => $assignee,
				'snapshot'       => $snapshot,
				'response_due'   => $due[0],
				'resolution_due' => $due[1],
				'created_at'     => gmdate( 'Y-m-d H:i:s', $now ),
				'updated_at'     => gmdate( 'Y-m-d H:i:s', $now ),
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			return new \WP_Error( 'care_insert', __( 'The ticket could not be saved.', 'helix' ), array( 'status' => 500 ) );
		}
		self::add_message(
			$id,
			array(
				'kind'        => 'reply',
				'body'        => $body,
				'author_id'   => $req,
				'side'        => 'client',
				'attachments' => isset( $in['attachments'] ) ? (array) $in['attachments'] : array(),
			),
			false
		);
		$row = self::get( $id );
		Delivery::ticket_created( $row, $body );
		return $id;
	}

	/**
	 * Hook entry for other features (e.g. a client portal):
	 * do_action( 'helix_care_create_ticket', [ 'subject' => ..., 'description' => ..., 'priority' => ..., 'requester_id' => ... ] ).
	 * The created id is passed on with do_action( 'helix_care_ticket_created_from_hook', $id_or_error, $args ).
	 *
	 * @param array $args Args.
	 * @return void
	 */
	public static function create_from_hook( $args ) {
		if ( ! is_array( $args ) ) {
			return;
		}
		$args['source'] = 'portal';
		$id             = self::create( $args );
		do_action( 'helix_care_ticket_created_from_hook', $id, $args );
	}

	/**
	 * Sanitize a message body (plain text with line breaks; links allowed via wp_kses basic).
	 *
	 * @param string $body Body.
	 * @return string
	 */
	public static function clean_body( $body ) {
		$body = wp_kses(
			(string) $body,
			array(
				'a'      => array( 'href' => true ),
				'strong' => array(),
				'em'     => array(),
				'code'   => array(),
			)
		);
		$body = trim( str_replace( "\r\n", "\n", $body ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $body, 0, 20000 ) : substr( $body, 0, 20000 );
	}

	/**
	 * Assignee must have Helix access.
	 *
	 * @param int $uid User id.
	 * @return int
	 */
	public static function valid_assignee( $uid ) {
		if ( $uid <= 0 ) {
			return 0;
		}
		return user_can( $uid, 'helix_manage' ) ? $uid : 0;
	}

	/**
	 * Add a message.
	 *
	 * @param int   $ticket_id Ticket.
	 * @param array $m         kind reply|note|system, body, author_id, author_name, side client|agency, attachments.
	 * @param bool  $deliver   Send to the agency when configured.
	 * @return int|\WP_Error
	 */
	public static function add_message( $ticket_id, array $m, $deliver = true ) {
		global $wpdb;
		$row = self::get( $ticket_id );
		if ( ! $row ) {
			return new \WP_Error( 'care_missing', __( 'That ticket does not exist.', 'helix' ), array( 'status' => 404 ) );
		}
		$kind = isset( $m['kind'] ) && in_array( $m['kind'], array( 'reply', 'note', 'system' ), true ) ? $m['kind'] : 'reply';
		$body = isset( $m['body'] ) ? self::clean_body( $m['body'] ) : '';
		if ( '' === $body && empty( $m['attachments'] ) ) {
			return new \WP_Error( 'care_body', __( 'Write a message first.', 'helix' ), array( 'status' => 400 ) );
		}
		$author = isset( $m['author_id'] ) ? (int) $m['author_id'] : get_current_user_id();
		$name   = isset( $m['author_name'] ) ? sanitize_text_field( (string) $m['author_name'] ) : '';
		if ( '' === $name && $author ) {
			$u    = get_userdata( $author );
			$name = $u ? $u->display_name : '';
		}
		$side  = isset( $m['side'] ) && 'agency' === $m['side'] ? 'agency' : 'client';
		$atts  = self::clean_attachments( isset( $m['attachments'] ) ? (array) $m['attachments'] : array() );
		$now   = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert(
			self::table( 'messages' ),
			array(
				'ticket_id'   => (int) $ticket_id,
				'kind'        => $kind,
				'author_id'   => $author,
				'author_name' => substr( $name, 0, 100 ),
				'side'        => $side,
				'body'        => $body,
				'attachments' => $atts ? wp_json_encode( $atts ) : null,
				'created_at'  => $now,
			)
		);
		$mid    = (int) $wpdb->insert_id;
		$update = array(
			'updated_at'    => $now,
			'message_count' => (int) $row['message_count'] + 1,
		);
		// First response: the first public reply from the agency side, or by anyone other than the requester.
		if ( 'reply' === $kind && empty( $row['first_response_at'] ) && (int) $row['message_count'] > 0 && ( 'agency' === $side || $author !== (int) $row['requester_id'] ) ) {
			$update['first_response_at'] = $now;
		}
		$wpdb->update( self::table(), $update, array( 'id' => (int) $ticket_id ) );
		if ( $deliver && 'reply' === $kind && 'client' === $side ) {
			Delivery::client_replied( self::get( $ticket_id ), $body );
		}
		return $mid;
	}

	/**
	 * Keep only attachment records we created (id, name, size, mime).
	 *
	 * @param array $atts Attachments.
	 * @return array
	 */
	private static function clean_attachments( array $atts ) {
		$out = array();
		foreach ( array_slice( $atts, 0, 10 ) as $a ) {
			if ( is_array( $a ) && ! empty( $a['id'] ) && Attachments::exists( (string) $a['id'] ) ) {
				$meta = Attachments::meta( (string) $a['id'] );
				if ( $meta ) {
					$out[] = $meta;
				}
			}
		}
		return $out;
	}

	/**
	 * Update fields (status, priority, category, assignee).
	 *
	 * @param int   $id Id.
	 * @param array $in Input.
	 * @return array|\WP_Error Updated row.
	 */
	public static function update( $id, array $in ) {
		global $wpdb;
		$row = self::get( $id );
		if ( ! $row ) {
			return new \WP_Error( 'care_missing', __( 'That ticket does not exist.', 'helix' ), array( 'status' => 404 ) );
		}
		$set     = array();
		$changes = array();
		if ( isset( $in['status'] ) && in_array( $in['status'], self::STATUSES, true ) && $in['status'] !== $row['status'] ) {
			$set['status'] = $in['status'];
			if ( in_array( $in['status'], array( 'resolved', 'closed' ), true ) && empty( $row['resolved_at'] ) ) {
				$set['resolved_at'] = gmdate( 'Y-m-d H:i:s' );
			} elseif ( ! in_array( $in['status'], array( 'resolved', 'closed' ), true ) ) {
				$set['resolved_at'] = null;
			}
			/* translators: 1: old status, 2: new status */
			$changes[] = sprintf( __( 'Status changed from %1$s to %2$s.', 'helix' ), self::status_label( $row['status'] ), self::status_label( $in['status'] ) );
		}
		if ( isset( $in['priority'] ) && in_array( $in['priority'], Sla::priorities(), true ) && $in['priority'] !== $row['priority'] ) {
			$set['priority'] = $in['priority'];
			$due             = Sla::due_dates( $in['priority'], strtotime( $row['created_at'] . ' UTC' ) );
			if ( empty( $row['first_response_at'] ) ) {
				$set['response_due'] = $due[0];
			}
			$set['resolution_due'] = $due[1];
			$set['sla_flags']      = 0;
			/* translators: 1: old priority, 2: new priority */
			$changes[] = sprintf( __( 'Priority changed from %1$s to %2$s. Targets were recalculated.', 'helix' ), $row['priority'], $in['priority'] );
		}
		if ( isset( $in['category'] ) && in_array( $in['category'], self::CATEGORIES, true ) ) {
			$set['category'] = $in['category'];
		}
		if ( array_key_exists( 'assignee_id', $in ) ) {
			$a = self::valid_assignee( (int) $in['assignee_id'] );
			if ( $a !== (int) $row['assignee_id'] ) {
				$set['assignee_id'] = $a;
				$u                  = $a ? get_userdata( $a ) : null;
				/* translators: %s: user name */
				$changes[] = $u ? sprintf( __( 'Assigned to %s.', 'helix' ), $u->display_name ) : __( 'Unassigned.', 'helix' );
			}
		}
		if ( ! $set ) {
			return $row;
		}
		$set['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$wpdb->update( self::table(), $set, array( 'id' => (int) $id ) );
		if ( $changes ) {
			self::add_message(
				$id,
				array(
					'kind' => 'system',
					'body' => implode( ' ', $changes ),
				),
				false
			);
		}
		$new = self::get( $id );
		if ( isset( $set['status'] ) ) {
			Delivery::status_changed( $new );
		}
		return $new;
	}

	/**
	 * Status label.
	 *
	 * @param string $s Status.
	 * @return string
	 */
	public static function status_label( $s ) {
		$l = array(
			'open'     => __( 'Open', 'helix' ),
			'pending'  => __( 'With the agency', 'helix' ),
			'waiting'  => __( 'Waiting on you', 'helix' ),
			'resolved' => __( 'Resolved', 'helix' ),
			'closed'   => __( 'Closed', 'helix' ),
		);
		return isset( $l[ $s ] ) ? $l[ $s ] : $s;
	}

	/**
	 * One raw row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? $row : null;
	}

	/**
	 * Set SLA flags.
	 *
	 * @param int $id    Id.
	 * @param int $flags Flags.
	 * @return void
	 */
	public static function set_flags( $id, $flags ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'sla_flags' => (int) $flags ), array( 'id' => (int) $id ) );
	}

	/**
	 * Open rows for the SLA cron.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public static function open_rows( $limit = 300 ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status IN ('open','pending','waiting') ORDER BY id ASC LIMIT %d", (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Paged list.
	 *
	 * @param array $q status, priority, assignee, q, page, per_page, view (active|done|all).
	 * @return array [ rows, total ]
	 */
	public static function query( array $q ) {
		global $wpdb;
		$where = array( '1=1' );
		$args  = array();
		$view  = isset( $q['view'] ) ? $q['view'] : 'active';
		if ( ! empty( $q['status'] ) && in_array( $q['status'], self::STATUSES, true ) ) {
			$where[] = 'status = %s';
			$args[]  = $q['status'];
		} elseif ( 'active' === $view ) {
			$where[] = "status IN ('open','pending','waiting')";
		} elseif ( 'done' === $view ) {
			$where[] = "status IN ('resolved','closed')";
		}
		if ( ! empty( $q['priority'] ) && in_array( $q['priority'], Sla::priorities(), true ) ) {
			$where[] = 'priority = %s';
			$args[]  = $q['priority'];
		}
		if ( isset( $q['assignee'] ) && '' !== $q['assignee'] ) {
			$where[] = 'assignee_id = %d';
			$args[]  = 'me' === $q['assignee'] ? get_current_user_id() : (int) $q['assignee'];
		}
		if ( ! empty( $q['q'] ) ) {
			$term = (string) $q['q'];
			$num  = preg_match( '/^(HLX-TKT-)?0*(\d+)$/i', $term, $m ) ? (int) $m[2] : 0;
			if ( $num ) {
				$where[] = '(id = %d OR subject LIKE %s)';
				$args[]  = $num;
			} else {
				$where[] = 'subject LIKE %s';
			}
			$args[] = '%' . $wpdb->esc_like( $term ) . '%';
		}
		$sql_where = implode( ' AND ', $where );
		$per       = max( 1, min( 100, isset( $q['per_page'] ) ? (int) $q['per_page'] : 25 ) );
		$page      = max( 1, isset( $q['page'] ) ? (int) $q['page'] : 1 );
		$order     = "FIELD(priority,'urgent','high','normal','low'), updated_at DESC";
		if ( isset( $q['sort'] ) && 'updated' === $q['sort'] ) {
			$order = 'updated_at DESC';
		} elseif ( isset( $q['sort'] ) && 'due' === $q['sort'] ) {
			$order = 'resolution_due ASC';
		}
		$count_sql = 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . $sql_where;
		$list_sql  = 'SELECT id, subject, status, priority, category, source, requester_id, assignee_id, response_due, resolution_due, first_response_at, resolved_at, sla_flags, message_count, created_at, updated_at FROM ' . self::table() . ' WHERE ' . $sql_where . ' ORDER BY ' . $order . ' LIMIT %d OFFSET %d';
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $args, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A );
		// phpcs:enable
		return array( $rows, $total );
	}

	/**
	 * Counts for the summary.
	 *
	 * @return array
	 */
	public static function counts() {
		global $wpdb;
		$out = array(
			'open'      => 0,
			'pending'   => 0,
			'waiting'   => 0,
			'resolved'  => 0,
			'closed'    => 0,
			'urgent'    => 0,
			'breached'  => 0,
			'mine'      => 0,
			'unassigned' => 0,
		);
		if ( ! self::ready() ) {
			return $out;
		}
		$t = self::table();
		foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$t} GROUP BY status", ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( isset( $out[ $r['status'] ] ) ) {
				$out[ $r['status'] ] = (int) $r['n'];
			}
		}
		$active            = "status IN ('open','pending','waiting')";
		$out['urgent']     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE {$active} AND priority = 'urgent'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out['unassigned'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE {$active} AND assignee_id = 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out['mine']       = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$active} AND assignee_id = %d", get_current_user_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$now               = gmdate( 'Y-m-d H:i:s' );
		$out['breached']   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$active} AND ( ( first_response_at IS NULL AND response_due < %s ) OR resolution_due < %s )", $now, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $out;
	}

	/**
	 * Response-time stats over the last 30 days (for the report and the rating).
	 *
	 * @return array
	 */
	public static function stats_30d() {
		global $wpdb;
		$t     = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT response_due, first_response_at, resolution_due, resolved_at, status FROM {$t} WHERE created_at >= %s", $since ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n     = count( $rows );
		$met   = 0;
		$resp  = 0;
		foreach ( $rows as $r ) {
			if ( ! empty( $r['first_response_at'] ) ) {
				++$resp;
				if ( $r['first_response_at'] <= $r['response_due'] ) {
					++$met;
				}
			}
		}
		return array(
			'created'      => $n,
			'responded'    => $resp,
			'response_met' => $met,
			'met_percent'  => $resp ? (int) round( $met / $resp * 100 ) : null,
		);
	}

	/**
	 * Messages of a ticket.
	 *
	 * @param int  $id            Ticket.
	 * @param bool $include_notes Include internal notes.
	 * @return array
	 */
	public static function messages( $id, $include_notes = true ) {
		global $wpdb;
		$t   = self::table( 'messages' );
		$sql = $include_notes
			? $wpdb->prepare( "SELECT * FROM {$t} WHERE ticket_id = %d ORDER BY id ASC", (int) $id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: $wpdb->prepare( "SELECT * FROM {$t} WHERE ticket_id = %d AND kind <> 'note' ORDER BY id ASC", (int) $id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out = array();
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $m ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$atts  = $m['attachments'] ? json_decode( $m['attachments'], true ) : array();
			$out[] = array(
				'id'          => (int) $m['id'],
				'kind'        => $m['kind'],
				'side'        => $m['side'],
				'author_id'   => (int) $m['author_id'],
				'author_name' => $m['author_name'],
				'avatar'      => $m['author_id'] ? get_avatar_url( (int) $m['author_id'], array( 'size' => 48 ) ) : '',
				'body'        => $m['body'],
				'attachments' => is_array( $atts ) ? $atts : array(),
				'created_at'  => mysql_to_rfc3339( $m['created_at'] ),
			);
		}
		return $out;
	}

	/**
	 * Row for the API.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function shape( array $row ) {
		$user = function ( $uid ) {
			$u = $uid ? get_userdata( (int) $uid ) : null;
			return $u ? array(
				'id'     => (int) $u->ID,
				'name'   => $u->display_name,
				'avatar' => get_avatar_url( $u->ID, array( 'size' => 48 ) ),
			) : null;
		};
		return array(
			'id'            => (int) $row['id'],
			'number'        => self::number( (int) $row['id'] ),
			'subject'       => $row['subject'],
			'status'        => $row['status'],
			'status_label'  => self::status_label( $row['status'] ),
			'priority'      => $row['priority'],
			'category'      => $row['category'],
			'source'        => $row['source'],
			'requester'     => $user( $row['requester_id'] ),
			'assignee'      => $user( $row['assignee_id'] ),
			'message_count' => (int) $row['message_count'],
			'has_snapshot'  => ! empty( $row['snapshot'] ),
			'timers'        => Sla::timers( $row ),
			'created_at'    => mysql_to_rfc3339( $row['created_at'] ),
			'updated_at'    => mysql_to_rfc3339( $row['updated_at'] ),
		);
	}
}
