<?php
/**
 * Invoices, line items and manually recorded payments.
 *
 * @package Helix
 */

namespace Helix\Features\Teams;

use Helix\Core\Events;
use Helix\Core\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Helix never takes money: payments are recorded by hand and the optional "Pay now" link is a
 * payment page the owner made in their own Stripe / PayPal account.
 */
final class Invoices {

	/**
	 * Payment methods.
	 */
	const METHODS = array( 'bank', 'card', 'cash', 'cheque', 'paypal', 'stripe', 'other' );

	/**
	 * Sort columns.
	 */
	const SORTS = array(
		'number'     => 'i.seq',
		'issue_date' => 'i.issue_date',
		'due_date'   => 'i.due_date',
		'total'      => 'i.total',
		'client'     => 'c.name',
		'status'     => 'i.status',
	);

	/**
	 * One invoice row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function row( $id ) {
		global $wpdb;
		$t = Repo::t( 'invoices' );
		$c = Repo::t( 'clients' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT i.*, c.name AS client_name, c.company AS client_company, c.email AS client_email FROM {$t} i LEFT JOIN {$c} c ON c.id = i.client_id WHERE i.id = %d", (int) $id ), ARRAY_A );
		return is_array( $r ) ? $r : null;
	}

	/**
	 * Items of an invoice.
	 *
	 * @param int $id Invoice.
	 * @return array
	 */
	public static function items( $id ) {
		global $wpdb;
		$t = Repo::t( 'invoice_items' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE invoice_id = %d ORDER BY position ASC, id ASC", (int) $id ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'id'          => (int) $r['id'],
				'description' => (string) $r['description'],
				'quantity'    => (float) $r['quantity'],
				'unit_amount' => (int) $r['unit_amount'],
				'line_total'  => (int) $r['line_total'],
			);
		}
		return $out;
	}

	/**
	 * Payments of an invoice.
	 *
	 * @param int $id Invoice.
	 * @return array
	 */
	public static function payments( $id ) {
		global $wpdb;
		$t = Repo::t( 'payments' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE invoice_id = %d ORDER BY paid_on ASC, id ASC", (int) $id ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'id'          => (int) $r['id'],
				'amount'      => (int) $r['amount'],
				'method'      => (string) $r['method'],
				'reference'   => (string) $r['reference'],
				'note'        => (string) $r['note'],
				'paid_on'     => (string) $r['paid_on'],
				'recorded_by' => Repo::user_name( $r['recorded_by'] ),
				'created_at'  => Repo::iso( $r['created_at'] ),
			);
		}
		return $out;
	}

	/**
	 * REST shape (list form).
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function to_api( array $r ) {
		$balance = (int) $r['total'] - (int) $r['paid_total'];
		$days    = null;
		if ( 'overdue' === $r['status'] && $r['due_date'] ) {
			$days = max( 1, (int) floor( ( strtotime( Repo::today() . ' UTC' ) - strtotime( $r['due_date'] . ' UTC' ) ) / DAY_IN_SECONDS ) );
		}
		return array(
			'id'             => (int) $r['id'],
			'number'         => (string) $r['number'],
			'client_id'      => (int) $r['client_id'],
			'client_name'    => isset( $r['client_name'] ) ? (string) $r['client_name'] : '',
			'client_company' => isset( $r['client_company'] ) ? (string) $r['client_company'] : '',
			'client_email'   => isset( $r['client_email'] ) ? (string) $r['client_email'] : '',
			'plan_id'        => (int) $r['plan_id'],
			'status'         => (string) $r['status'],
			'currency'       => (string) $r['currency'],
			'issue_date'     => $r['issue_date'] ? (string) $r['issue_date'] : null,
			'due_date'       => $r['due_date'] ? (string) $r['due_date'] : null,
			'days_overdue'   => $days,
			'tax_rate'       => (float) $r['tax_rate'],
			'discount_type'  => (string) $r['discount_type'],
			'discount_value' => (int) $r['discount_value'],
			'subtotal'       => (int) $r['subtotal'],
			'discount_total' => (int) $r['discount_total'],
			'tax_total'      => (int) $r['tax_total'],
			'total'          => (int) $r['total'],
			'paid_total'     => (int) $r['paid_total'],
			'balance'        => $balance,
			'pay_url'        => (string) $r['pay_url'],
			'notes'          => (string) $r['notes'],
			'sent_at'        => Repo::iso( $r['sent_at'] ),
			'paid_at'        => Repo::iso( $r['paid_at'] ),
			'voided_at'      => Repo::iso( $r['voided_at'] ),
			'created_at'     => Repo::iso( $r['created_at'] ),
			'updated_at'     => Repo::iso( $r['updated_at'] ),
		);
	}

	/**
	 * Full invoice: row + items + payments + print URL.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		$r = self::row( $id );
		if ( ! $r ) {
			return null;
		}
		$out              = self::to_api( $r );
		$out['items']     = self::items( $id );
		$out['payments']  = self::payments( $id );
		$out['print_url'] = Printer::admin_url( (int) $id );
		return $out;
	}

	/**
	 * Paged list.
	 *
	 * @param array $args { status, client_id, q, sort, order, page, per_page }.
	 * @return array
	 */
	public static function query( array $args ) {
		global $wpdb;
		$t     = Repo::t( 'invoices' );
		$c     = Repo::t( 'clients' );
		$page  = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
		$per   = max( 1, min( 100, isset( $args['per_page'] ) ? (int) $args['per_page'] : 25 ) );
		$where = '1=1';
		if ( ! empty( $args['status'] ) ) {
			$st = array_values( array_intersect( array_map( 'sanitize_key', explode( ',', (string) $args['status'] ) ), Calc::STATUSES ) );
			if ( $st ) {
				$where .= ' AND i.status IN (' . implode( ',', array_fill( 0, count( $st ), '%s' ) ) . ')';
				$where  = $wpdb->prepare( $where, $st ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			}
		}
		if ( ! empty( $args['client_id'] ) ) {
			$where .= $wpdb->prepare( ' AND i.client_id = %d', (int) $args['client_id'] );
		}
		if ( ! empty( $args['q'] ) ) {
			$like   = '%' . $wpdb->esc_like( (string) $args['q'] ) . '%';
			$where .= $wpdb->prepare( ' AND ( i.number LIKE %s OR c.name LIKE %s OR c.company LIKE %s )', $like, $like, $like );
		}
		$sort  = isset( $args['sort'] ) && isset( self::SORTS[ $args['sort'] ] ) ? self::SORTS[ $args['sort'] ] : 'i.seq';
		$order = isset( $args['order'] ) && 'asc' === $args['order'] ? 'ASC' : 'DESC';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} i LEFT JOIN {$c} c ON c.id = i.client_id WHERE {$where}" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT i.*, c.name AS client_name, c.company AS client_company, c.email AS client_email FROM {$t} i LEFT JOIN {$c} c ON c.id = i.client_id WHERE {$where} ORDER BY {$sort} {$order}, i.id DESC LIMIT %d OFFSET %d", $per, ( $page - 1 ) * $per ),
			ARRAY_A
		);
		$counts = array_fill_keys( Calc::STATUSES, 0 );
		foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$t} GROUP BY status", ARRAY_A ) as $r ) {
			if ( isset( $counts[ $r['status'] ] ) ) {
				$counts[ $r['status'] ] = (int) $r['n'];
			}
		}
		// phpcs:enable
		$items = array();
		foreach ( (array) $rows as $r ) {
			$items[] = self::to_api( $r );
		}
		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per,
			'pages'    => (int) ceil( $total / $per ),
			'counts'   => $counts,
		);
	}

	/**
	 * Clean the pay link: http(s) only.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function clean_pay_url( $url ) {
		$url = esc_url_raw( trim( (string) $url ), array( 'https', 'http' ) );
		return $url ? substr( $url, 0, 2000 ) : '';
	}

	/**
	 * Next sequence number.
	 *
	 * @return int
	 */
	private static function next_seq() {
		global $wpdb;
		$t = Repo::t( 'invoices' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$max   = (int) $wpdb->get_var( "SELECT MAX(seq) FROM {$t}" );
		$start = (int) get_option( 'helix_teams_invoice_start', 1 );
		return max( $max + 1, $start );
	}

	/**
	 * Create or update an invoice.
	 *
	 * @param int   $id Id (0 = new draft).
	 * @param array $in Input. Amounts in major units (unit, discount amount), percent as a number.
	 * @return array|\WP_Error Full invoice.
	 */
	public static function save( $id, array $in ) {
		global $wpdb;
		$s        = Repo::settings();
		$existing = $id ? self::row( $id ) : null;
		if ( $id && ! $existing ) {
			return new \WP_Error( 'helix_invoice_not_found', __( 'Invoice not found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( $existing && 'void' === $existing['status'] ) {
			return new \WP_Error( 'helix_invoice_void', __( 'A void invoice can not be changed. Duplicate it to start a new one.', 'helix' ), array( 'status' => 409 ) );
		}
		$now = Repo::now();

		// Sent / overdue / paid invoices: only due date, pay link and notes may change.
		if ( $existing && 'draft' !== $existing['status'] ) {
			$data = array( 'updated_at' => $now );
			if ( isset( $in['due_date'] ) ) {
				$data['due_date'] = Calc::date( $in['due_date'] ) ? Calc::date( $in['due_date'] ) : $existing['due_date'];
			}
			if ( isset( $in['pay_url'] ) ) {
				$data['pay_url'] = self::clean_pay_url( $in['pay_url'] );
			}
			if ( isset( $in['notes'] ) ) {
				$data['notes'] = sanitize_textarea_field( (string) $in['notes'] );
			}
			$wpdb->update( Repo::t( 'invoices' ), $data, array( 'id' => (int) $id ) );
			self::recalc( $id );
			return self::get( $id );
		}

		$client_id = isset( $in['client_id'] ) ? (int) $in['client_id'] : ( $existing ? (int) $existing['client_id'] : 0 );
		$client    = Clients::row( $client_id );
		if ( ! $client ) {
			return new \WP_Error( 'helix_invoice_client', __( 'Choose who this invoice is for.', 'helix' ), array( 'status' => 400 ) );
		}
		$currency = Calc::currency( isset( $in['currency'] ) ? $in['currency'] : ( $existing ? $existing['currency'] : $client['currency'] ), $client['currency'] );
		$issue    = Calc::date( isset( $in['issue_date'] ) ? $in['issue_date'] : '' );
		$issue    = $issue ? $issue : ( $existing && $existing['issue_date'] ? $existing['issue_date'] : Repo::today() );
		$due      = Calc::date( isset( $in['due_date'] ) ? $in['due_date'] : '' );
		if ( ! $due ) {
			$due = $existing && $existing['due_date'] ? $existing['due_date'] : gmdate( 'Y-m-d', strtotime( $issue . ' UTC' ) + max( 0, (int) $s['default_due_days'] ) * DAY_IN_SECONDS );
		}
		if ( strcmp( $due, $issue ) < 0 ) {
			return new \WP_Error( 'helix_invoice_dates', __( 'The due date can not be before the issue date.', 'helix' ), array( 'status' => 400 ) );
		}
		$dtype = isset( $in['discount_type'] ) && in_array( $in['discount_type'], array( 'none', 'percent', 'amount' ), true ) ? $in['discount_type'] : 'none';
		$dval  = 0;
		if ( 'percent' === $dtype ) {
			$dval = (int) round( max( 0, min( 100, (float) ( isset( $in['discount_value'] ) ? $in['discount_value'] : 0 ) ) ) * 100 );
		} elseif ( 'amount' === $dtype ) {
			$dval = max( 0, Calc::to_minor( isset( $in['discount_value'] ) ? $in['discount_value'] : 0, $currency ) );
		}
		$items = array();
		$raw   = isset( $in['items'] ) && is_array( $in['items'] ) ? array_slice( $in['items'], 0, 100 ) : null;
		if ( null !== $raw ) {
			foreach ( $raw as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$desc = isset( $item['description'] ) ? substr( sanitize_text_field( (string) $item['description'] ), 0, 255 ) : '';
				$qty  = isset( $item['quantity'] ) && is_numeric( $item['quantity'] ) ? round( max( 0, min( 99999999, (float) $item['quantity'] ) ), 2 ) : 1;
				$unit = isset( $item['unit_minor'] ) ? (int) $item['unit_minor'] : Calc::to_minor( isset( $item['unit_amount'] ) ? $item['unit_amount'] : 0, $currency );
				if ( '' === $desc && 0 === $unit ) {
					continue;
				}
				$items[] = array(
					'description' => '' === $desc ? __( 'Item', 'helix' ) : $desc,
					'quantity'    => $qty,
					'unit_amount' => $unit,
				);
			}
		}
		$data = array(
			'client_id'      => (int) $client['id'],
			'plan_id'        => isset( $in['plan_id'] ) ? (int) $in['plan_id'] : ( $existing ? (int) $existing['plan_id'] : 0 ),
			'currency'       => $currency,
			'issue_date'     => $issue,
			'due_date'       => $due,
			'tax_rate'       => max( 0, min( 100, isset( $in['tax_rate'] ) ? (float) $in['tax_rate'] : ( $existing ? (float) $existing['tax_rate'] : (float) $s['default_tax_rate'] ) ) ),
			'discount_type'  => $dtype,
			'discount_value' => $dval,
			'pay_url'        => isset( $in['pay_url'] ) ? self::clean_pay_url( $in['pay_url'] ) : ( $existing ? (string) $existing['pay_url'] : '' ),
			'notes'          => isset( $in['notes'] ) ? sanitize_textarea_field( (string) $in['notes'] ) : ( $existing ? (string) $existing['notes'] : (string) $s['invoice_notes'] ),
			'updated_at'     => $now,
		);

		if ( $existing ) {
			$wpdb->update( Repo::t( 'invoices' ), $data, array( 'id' => (int) $id ) );
		} else {
			$data['status']     = 'draft';
			$data['created_by'] = get_current_user_id();
			$data['created_at'] = $now;
			$id                 = 0;
			for ( $try = 0; $try < 5 && ! $id; $try++ ) {
				$seq            = self::next_seq() + $try;
				$data['seq']    = $seq;
				$data['number'] = substr( Calc::number( (string) $s['invoice_prefix'], $seq, (int) $s['number_padding'], strtotime( $issue . ' UTC' ) ), 0, 40 );
				$wpdb->suppress_errors( true );
				$ok = $wpdb->insert( Repo::t( 'invoices' ), $data );
				$wpdb->suppress_errors( false );
				$id = $ok ? (int) $wpdb->insert_id : 0;
			}
			if ( ! $id ) {
				return new \WP_Error( 'helix_db_error', __( 'The invoice could not be saved. Check that the invoice prefix does not clash with existing numbers.', 'helix' ), array( 'status' => 500 ) );
			}
		}

		if ( null !== $raw ) {
			$wpdb->delete( Repo::t( 'invoice_items' ), array( 'invoice_id' => (int) $id ), array( '%d' ) );
			foreach ( $items as $pos => $item ) {
				$wpdb->insert(
					Repo::t( 'invoice_items' ),
					array(
						'invoice_id'  => (int) $id,
						'position'    => (int) $pos,
						'description' => $item['description'],
						'quantity'    => $item['quantity'],
						'unit_amount' => $item['unit_amount'],
						'line_total'  => Calc::line_total( $item['quantity'], $item['unit_amount'] ),
					),
					array( '%d', '%d', '%s', '%f', '%d', '%d' )
				);
			}
		}
		self::recalc( $id );
		return self::get( $id );
	}

	/**
	 * Recompute totals and the effective status from items and payments.
	 *
	 * @param int $id Id.
	 * @return array|null Row after.
	 */
	public static function recalc( $id ) {
		global $wpdb;
		$r = self::row( $id );
		if ( ! $r ) {
			return null;
		}
		$items = self::items( $id );
		$p     = Repo::t( 'payments' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$paid   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM {$p} WHERE invoice_id = %d", (int) $id ) );
		$tot    = Calc::totals( $items, (float) $r['tax_rate'], (string) $r['discount_type'], (int) $r['discount_value'], $paid );
		$status = Calc::status( (string) $r['status'], $tot['total'], $paid, (string) $r['due_date'], Repo::today() );
		$data   = array(
			'subtotal'       => $tot['subtotal'],
			'discount_total' => $tot['discount_total'],
			'tax_total'      => $tot['tax_total'],
			'total'          => $tot['total'],
			'paid_total'     => $paid,
			'status'         => $status,
		);
		if ( 'paid' === $status && 'paid' !== $r['status'] ) {
			$data['paid_at'] = Repo::now();
		} elseif ( 'paid' !== $status ) {
			$data['paid_at'] = null;
		}
		$wpdb->update( Repo::t( 'invoices' ), $data, array( 'id' => (int) $id ) );
		if ( 'paid' === $status && 'paid' !== $r['status'] ) {
			Events::emit( 'teams.invoice_paid', 'info', sprintf( /* translators: %s: invoice number */ __( 'Invoice %s paid', 'helix' ), $r['number'] ), array( 'invoice_id' => (int) $id ) );
		}
		return self::row( $id );
	}

	/**
	 * Change status by hand: sent (mark as sent without email), void, draft (back from sent with no
	 * payments) or paid (records a payment for the balance).
	 *
	 * @param int    $id Id.
	 * @param string $to Target.
	 * @return array|\WP_Error
	 */
	public static function set_status( $id, $to ) {
		global $wpdb;
		$r = self::row( $id );
		if ( ! $r ) {
			return new \WP_Error( 'helix_invoice_not_found', __( 'Invoice not found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( ! Calc::can_transition( (string) $r['status'], (string) $to ) ) {
			return new \WP_Error( 'helix_invoice_transition', __( 'That status change is not possible for this invoice.', 'helix' ), array( 'status' => 409 ) );
		}
		if ( 'sent' === $to && 'draft' === $r['status'] && ! self::items( $id ) ) {
			return new \WP_Error( 'helix_invoice_empty', __( 'Add at least one line item first.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( 'draft' === $to && (int) $r['paid_total'] > 0 ) {
			return new \WP_Error( 'helix_invoice_has_payments', __( 'This invoice has payments recorded, so it can not go back to draft.', 'helix' ), array( 'status' => 409 ) );
		}
		$data = array(
			'status'     => $to,
			'updated_at' => Repo::now(),
		);
		if ( 'sent' === $to && ! $r['sent_at'] ) {
			$data['sent_at'] = Repo::now();
		}
		if ( 'void' === $to ) {
			$data['voided_at'] = Repo::now();
		}
		if ( 'draft' === $to ) {
			$data['sent_at'] = null;
		}
		if ( 'paid' === $to ) {
			$balance = (int) $r['total'] - (int) $r['paid_total'];
			if ( $balance > 0 ) {
				self::insert_payment( $id, $balance, 'other', '', __( 'Marked as paid', 'helix' ), Repo::today() );
			}
			$data['status'] = 'sent';
		}
		if ( 'sent' === $to && 'paid' === $r['status'] ) {
			// Re-open a paid invoice: only allowed when payments no longer cover it (recalc decides).
			$data['status'] = 'sent';
		}
		$wpdb->update( Repo::t( 'invoices' ), $data, array( 'id' => (int) $id ) );
		self::recalc( $id );
		if ( 'void' === $to ) {
			Events::emit( 'teams.invoice_void', 'info', sprintf( /* translators: %s: invoice number */ __( 'Invoice %s voided', 'helix' ), $r['number'] ), array( 'invoice_id' => (int) $id ) );
		}
		return self::get( $id );
	}

	/**
	 * Insert a payment row.
	 *
	 * @param int    $id        Invoice.
	 * @param int    $amount    Minor.
	 * @param string $method    Method.
	 * @param string $reference Reference.
	 * @param string $note      Note.
	 * @param string $paid_on   Y-m-d.
	 * @return int
	 */
	private static function insert_payment( $id, $amount, $method, $reference, $note, $paid_on ) {
		global $wpdb;
		$wpdb->insert(
			Repo::t( 'payments' ),
			array(
				'invoice_id'  => (int) $id,
				'amount'      => (int) $amount,
				'method'      => in_array( $method, self::METHODS, true ) ? $method : 'other',
				'reference'   => substr( sanitize_text_field( (string) $reference ), 0, 120 ),
				'note'        => substr( sanitize_text_field( (string) $note ), 0, 255 ),
				'paid_on'     => Calc::date( $paid_on ) ? Calc::date( $paid_on ) : Repo::today(),
				'recorded_by' => get_current_user_id(),
				'created_at'  => Repo::now(),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Record a payment received outside Helix.
	 *
	 * @param int   $id Invoice.
	 * @param array $in { amount (major), method, reference, note, paid_on }.
	 * @return array|\WP_Error
	 */
	public static function add_payment( $id, array $in ) {
		$r = self::row( $id );
		if ( ! $r ) {
			return new \WP_Error( 'helix_invoice_not_found', __( 'Invoice not found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( in_array( $r['status'], array( 'draft', 'void' ), true ) ) {
			return new \WP_Error( 'helix_invoice_not_open', __( 'Payments can only be recorded on sent invoices. Mark it as sent first.', 'helix' ), array( 'status' => 409 ) );
		}
		$amount = Calc::to_minor( isset( $in['amount'] ) ? $in['amount'] : 0, $r['currency'] );
		if ( $amount <= 0 ) {
			return new \WP_Error( 'helix_payment_amount', __( 'Enter the amount you received.', 'helix' ), array( 'status' => 400 ) );
		}
		self::insert_payment(
			$id,
			$amount,
			isset( $in['method'] ) ? sanitize_key( (string) $in['method'] ) : 'other',
			isset( $in['reference'] ) ? $in['reference'] : '',
			isset( $in['note'] ) ? $in['note'] : '',
			isset( $in['paid_on'] ) ? $in['paid_on'] : ''
		);
		self::recalc( $id );
		return self::get( $id );
	}

	/**
	 * Delete a recorded payment.
	 *
	 * @param int $payment_id Payment.
	 * @return array|\WP_Error Invoice.
	 */
	public static function delete_payment( $payment_id ) {
		global $wpdb;
		$p = Repo::t( 'payments' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$inv = (int) $wpdb->get_var( $wpdb->prepare( "SELECT invoice_id FROM {$p} WHERE id = %d", (int) $payment_id ) );
		if ( ! $inv ) {
			return new \WP_Error( 'helix_payment_not_found', __( 'Payment not found.', 'helix' ), array( 'status' => 404 ) );
		}
		$wpdb->delete( $p, array( 'id' => (int) $payment_id ), array( '%d' ) );
		$r = self::row( $inv );
		if ( $r && 'paid' === $r['status'] ) {
			$wpdb->update( Repo::t( 'invoices' ), array( 'status' => 'sent' ), array( 'id' => $inv ) );
		}
		self::recalc( $inv );
		return self::get( $inv );
	}

	/**
	 * Delete a draft (other invoices are voided, never deleted, to keep numbering honest).
	 *
	 * @param int $id Id.
	 * @return true|\WP_Error
	 */
	public static function delete( $id ) {
		global $wpdb;
		$r = self::row( $id );
		if ( ! $r ) {
			return new \WP_Error( 'helix_invoice_not_found', __( 'Invoice not found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( 'draft' !== $r['status'] ) {
			return new \WP_Error( 'helix_invoice_keep', __( 'Only drafts can be deleted. Void a sent invoice instead, so your numbering stays complete.', 'helix' ), array( 'status' => 409 ) );
		}
		$wpdb->delete( Repo::t( 'invoice_items' ), array( 'invoice_id' => (int) $id ), array( '%d' ) );
		$wpdb->delete( Repo::t( 'invoices' ), array( 'id' => (int) $id ), array( '%d' ) );
		return true;
	}

	/**
	 * Duplicate as a new draft dated today.
	 *
	 * @param int $id Id.
	 * @return array|\WP_Error
	 */
	public static function duplicate( $id ) {
		$r = self::row( $id );
		if ( ! $r ) {
			return new \WP_Error( 'helix_invoice_not_found', __( 'Invoice not found.', 'helix' ), array( 'status' => 404 ) );
		}
		$items = array();
		foreach ( self::items( $id ) as $i ) {
			$items[] = array(
				'description' => $i['description'],
				'quantity'    => $i['quantity'],
				'unit_minor'  => $i['unit_amount'],
			);
		}
		$dval = (int) $r['discount_value'];
		return self::save(
			0,
			array(
				'client_id'      => (int) $r['client_id'],
				'currency'       => $r['currency'],
				'tax_rate'       => (float) $r['tax_rate'],
				'discount_type'  => $r['discount_type'],
				'discount_value' => 'percent' === $r['discount_type'] ? $dval / 100 : Calc::to_major( $dval, $r['currency'] ),
				'pay_url'        => (string) $r['pay_url'],
				'notes'          => (string) $r['notes'],
				'items'          => $items,
			)
		);
	}

	/**
	 * Email the invoice to the client (only on an explicit click). Marks it as sent on success.
	 *
	 * @param int    $id      Id.
	 * @param string $to      Override recipient ('' = client email).
	 * @param string $message Personal message.
	 * @return array|\WP_Error
	 */
	public static function send( $id, $to = '', $message = '' ) {
		$r = self::row( $id );
		if ( ! $r ) {
			return new \WP_Error( 'helix_invoice_not_found', __( 'Invoice not found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( 'void' === $r['status'] ) {
			return new \WP_Error( 'helix_invoice_void', __( 'A void invoice can not be sent.', 'helix' ), array( 'status' => 409 ) );
		}
		if ( ! self::items( $id ) ) {
			return new \WP_Error( 'helix_invoice_empty', __( 'Add at least one line item first.', 'helix' ), array( 'status' => 400 ) );
		}
		$to = '' !== $to ? sanitize_email( $to ) : (string) $r['client_email'];
		if ( ! is_email( $to ) ) {
			return new \WP_Error( 'helix_invoice_no_email', __( 'This client has no valid email address. Add one to the client first.', 'helix' ), array( 'status' => 400 ) );
		}
		$full    = self::get( $id );
		$brand   = Printer::business();
		$subject = sprintf( /* translators: 1: invoice number, 2: business name */ __( 'Invoice %1$s from %2$s', 'helix' ), $r['number'], $brand['name'] );
		$body    = Printer::email_html( $full, sanitize_textarea_field( (string) $message ) );
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( is_email( $brand['email'] ) ) {
			$headers[] = 'Reply-To: ' . $brand['email'];
		}
		$sent = wp_mail( $to, $subject, $body, $headers );
		if ( ! $sent ) {
			return new \WP_Error( 'helix_mail_failed', __( 'WordPress could not send the email. Check your site\'s email setup, or mark the invoice as sent and share the printed copy yourself.', 'helix' ), array( 'status' => 502 ) );
		}
		if ( 'draft' === $r['status'] ) {
			self::set_status( $id, 'sent' );
		} else {
			global $wpdb;
			$wpdb->update( Repo::t( 'invoices' ), array( 'sent_at' => Repo::now() ), array( 'id' => (int) $id ) );
		}
		Events::emit( 'teams.invoice_sent', 'info', sprintf( /* translators: %s: invoice number */ __( 'Invoice %s emailed to the client', 'helix' ), $r['number'] ), array( 'invoice_id' => (int) $id ) );
		return self::get( $id );
	}

	/**
	 * Cron: recompute sent/overdue invoices and add a bell notice for newly overdue ones.
	 *
	 * @param bool $notify Add notifications.
	 * @return int Newly overdue.
	 */
	public static function refresh_overdue( $notify ) {
		global $wpdb;
		$t   = Repo::t( 'invoices' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( "SELECT id FROM {$t} WHERE status IN ('sent','overdue') ORDER BY id ASC LIMIT 2000" );
		$new = 0;
		foreach ( (array) $ids as $id ) {
			$before = self::row( (int) $id );
			$after  = self::recalc( (int) $id );
			if ( $before && $after && 'overdue' === $after['status'] && 'overdue' !== $before['status'] ) {
				++$new;
				Events::emit( 'teams.invoice_overdue', 'medium', sprintf( /* translators: %s: invoice number */ __( 'Invoice %s is overdue', 'helix' ), $after['number'] ), array( 'invoice_id' => (int) $id ) );
				if ( $notify ) {
					Notifications::add(
						array(
							'type'     => 'teams.invoice_overdue',
							'severity' => 'medium',
							/* translators: 1: invoice number, 2: client name */
							'title'    => sprintf( __( 'Invoice %1$s for %2$s is overdue', 'helix' ), $after['number'], $after['client_name'] ),
							/* translators: 1: amount, 2: due date */
							'body'     => sprintf( __( '%1$s was due on %2$s. Send a friendly reminder, or record the payment if it already arrived.', 'helix' ), Calc::format( (int) $after['total'] - (int) $after['paid_total'], $after['currency'] ), $after['due_date'] ),
							'link'     => admin_url( 'admin.php?page=helix&p=/billing&invoice=' . (int) $id ),
							'dedupe'   => 'teams.overdue.' . (int) $id,
						)
					);
				}
			}
		}
		return $new;
	}

	/**
	 * Summary for the billing page and dashboard card (one currency).
	 *
	 * @param string $currency Currency.
	 * @return array
	 */
	public static function summary( $currency ) {
		global $wpdb;
		$t   = Repo::t( 'invoices' );
		$p   = Repo::t( 'payments' );
		$pl  = Repo::t( 'plans' );
		$cur = Calc::currency( $currency );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out   = $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE(SUM(total - paid_total),0) AS amount, COUNT(*) AS n FROM {$t} WHERE currency = %s AND status IN ('sent','overdue')", $cur ), ARRAY_A );
		$over  = $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE(SUM(total - paid_total),0) AS amount, COUNT(*) AS n FROM {$t} WHERE currency = %s AND status = 'overdue'", $cur ), ARRAY_A );
		$month = wp_date( 'Y-m-01' );
		$paid  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(p.amount),0) FROM {$p} p INNER JOIN {$t} i ON i.id = p.invoice_id WHERE i.currency = %s AND i.status <> 'void' AND p.paid_on >= %s", $cur, $month ) );
		$drafts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status = 'draft'" );
		$mrr   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(CASE WHEN billing_interval = 'year' THEN ROUND(amount / 12) ELSE amount END),0) FROM {$pl} WHERE active = 1 AND currency = %s", $cur ) );
		$plans = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$pl} WHERE active = 1" );
		$currs = $wpdb->get_col( "SELECT DISTINCT currency FROM {$t} UNION SELECT DISTINCT currency FROM {$pl}" );
		// phpcs:enable
		return array(
			'currency'           => $cur,
			'currencies'         => array_values( array_unique( array_merge( array( $cur ), array_map( 'strval', (array) $currs ) ) ) ),
			'outstanding'        => (int) $out['amount'],
			'outstanding_count'  => (int) $out['n'],
			'overdue'            => (int) $over['amount'],
			'overdue_count'      => (int) $over['n'],
			'paid_this_month'    => $paid,
			'drafts'             => $drafts,
			'monthly_recurring'  => $mrr,
			'active_plans'       => $plans,
		);
	}

	/**
	 * Revenue by month: invoiced (by issue date, not void, not draft) and collected (by payment date).
	 *
	 * @param string $currency Currency.
	 * @param int    $months   Months back (incl. this one).
	 * @return array [ { month: 'Y-m', invoiced, collected } ]
	 */
	public static function revenue( $currency, $months = 12 ) {
		global $wpdb;
		$t      = Repo::t( 'invoices' );
		$p      = Repo::t( 'payments' );
		$cur    = Calc::currency( $currency );
		$months = max( 1, min( 36, (int) $months ) );
		$start  = wp_date( 'Y-m-01', strtotime( '-' . ( $months - 1 ) . ' months', strtotime( wp_date( 'Y-m-01' ) . ' 12:00:00' ) ) );
		$rows   = array();
		$ts     = strtotime( $start . ' 12:00:00' );
		for ( $i = 0; $i < $months; $i++ ) {
			$key          = gmdate( 'Y-m', strtotime( '+' . $i . ' months', $ts ) );
			$rows[ $key ] = array(
				'month'     => $key,
				'invoiced'  => 0,
				'collected' => 0,
			);
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$inv = $wpdb->get_results( $wpdb->prepare( "SELECT DATE_FORMAT(issue_date, '%%Y-%%m') AS m, SUM(total) AS v FROM {$t} WHERE currency = %s AND status NOT IN ('void','draft') AND issue_date >= %s GROUP BY m", $cur, $start ), ARRAY_A );
		$col = $wpdb->get_results( $wpdb->prepare( "SELECT DATE_FORMAT(p.paid_on, '%%Y-%%m') AS m, SUM(p.amount) AS v FROM {$p} p INNER JOIN {$t} i ON i.id = p.invoice_id WHERE i.currency = %s AND i.status <> 'void' AND p.paid_on >= %s GROUP BY m", $cur, $start ), ARRAY_A );
		// phpcs:enable
		foreach ( (array) $inv as $r ) {
			if ( isset( $rows[ $r['m'] ] ) ) {
				$rows[ $r['m'] ]['invoiced'] = (int) $r['v'];
			}
		}
		foreach ( (array) $col as $r ) {
			if ( isset( $rows[ $r['m'] ] ) ) {
				$rows[ $r['m'] ]['collected'] = (int) $r['v'];
			}
		}
		return array_values( $rows );
	}

	/**
	 * Invoices of one client for the portal (no drafts).
	 *
	 * @param int $client_id Client.
	 * @return array
	 */
	public static function for_client( $client_id ) {
		global $wpdb;
		$t = Repo::t( 'invoices' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE client_id = %d AND status <> 'draft' ORDER BY issue_date DESC, id DESC LIMIT 50", (int) $client_id ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[] = self::to_api( $r );
		}
		return $out;
	}
}
