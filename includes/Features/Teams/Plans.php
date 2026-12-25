<?php
/**
 * Maintenance plans (recurring prices).
 *
 * @package Helix
 */

namespace Helix\Features\Teams;

use Helix\Core\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * A plan bills a client a fixed amount each month or year. On the plan's next date the daily
 * cron prepares a DRAFT invoice (never sent automatically) and moves the date forward.
 */
final class Plans {

	/**
	 * One row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function row( $id ) {
		global $wpdb;
		$t = Repo::t( 'plans' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A );
		return is_array( $r ) ? $r : null;
	}

	/**
	 * REST shape.
	 *
	 * @param array $r Row (may include client_name).
	 * @return array
	 */
	public static function to_api( array $r ) {
		$monthly = 'year' === $r['billing_interval'] ? (int) round( (int) $r['amount'] / 12 ) : (int) $r['amount'];
		return array(
			'id'                => (int) $r['id'],
			'client_id'         => (int) $r['client_id'],
			'client_name'       => isset( $r['client_name'] ) ? (string) $r['client_name'] : '',
			'name'              => (string) $r['name'],
			'description'       => (string) $r['description'],
			'amount'            => (int) $r['amount'],
			'currency'          => (string) $r['currency'],
			'interval'          => (string) $r['billing_interval'],
			'tax_rate'          => (float) $r['tax_rate'],
			'next_invoice_date' => $r['next_invoice_date'] ? (string) $r['next_invoice_date'] : null,
			'active'            => ! empty( $r['active'] ),
			'monthly_value'     => $monthly,
			'created_at'        => Repo::iso( $r['created_at'] ),
		);
	}

	/**
	 * List.
	 *
	 * @param int $client_id Client filter (0 = all).
	 * @return array
	 */
	public static function query( $client_id = 0 ) {
		global $wpdb;
		$t     = Repo::t( 'plans' );
		$c     = Repo::t( 'clients' );
		$where = $client_id ? $wpdb->prepare( 'p.client_id = %d', (int) $client_id ) : '1=1';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows  = $wpdb->get_results( "SELECT p.*, c.name AS client_name FROM {$t} p LEFT JOIN {$c} c ON c.id = p.client_id WHERE {$where} ORDER BY p.active DESC, c.name ASC, p.name ASC LIMIT 500", ARRAY_A );
		$items = array();
		foreach ( (array) $rows as $r ) {
			$items[] = self::to_api( $r );
		}
		return array(
			'items' => $items,
			'total' => count( $items ),
		);
	}

	/**
	 * Create or update.
	 *
	 * @param int   $id Id (0 = new).
	 * @param array $in Input.
	 * @return array|\WP_Error
	 */
	public static function save( $id, array $in ) {
		global $wpdb;
		$client = Clients::row( isset( $in['client_id'] ) ? (int) $in['client_id'] : 0 );
		if ( ! $client ) {
			return new \WP_Error( 'helix_plan_client', __( 'Choose the client this plan is for.', 'helix' ), array( 'status' => 400 ) );
		}
		$name = isset( $in['name'] ) ? sanitize_text_field( (string) $in['name'] ) : '';
		if ( '' === $name ) {
			return new \WP_Error( 'helix_plan_name', __( 'Give the plan a name, for example "Care plan – monthly".', 'helix' ), array( 'status' => 400 ) );
		}
		$currency = Calc::currency( isset( $in['currency'] ) ? $in['currency'] : $client['currency'], $client['currency'] );
		$amount   = Calc::to_minor( isset( $in['amount'] ) ? $in['amount'] : 0, $currency );
		if ( $amount <= 0 ) {
			return new \WP_Error( 'helix_plan_amount', __( 'Enter a price above zero.', 'helix' ), array( 'status' => 400 ) );
		}
		$next = Calc::date( isset( $in['next_invoice_date'] ) ? $in['next_invoice_date'] : '' );
		$data = array(
			'client_id'         => (int) $client['id'],
			'name'              => substr( $name, 0, 190 ),
			'description'       => isset( $in['description'] ) ? sanitize_textarea_field( (string) $in['description'] ) : '',
			'amount'            => $amount,
			'currency'          => $currency,
			'billing_interval'  => isset( $in['interval'] ) && 'year' === $in['interval'] ? 'year' : 'month',
			'tax_rate'          => max( 0, min( 100, isset( $in['tax_rate'] ) ? (float) $in['tax_rate'] : 0 ) ),
			'next_invoice_date' => '' !== $next ? $next : null,
			'active'            => ! isset( $in['active'] ) || ! empty( $in['active'] ) ? 1 : 0,
			'updated_at'        => Repo::now(),
		);
		if ( $id ) {
			if ( ! self::row( $id ) ) {
				return new \WP_Error( 'helix_plan_not_found', __( 'Plan not found.', 'helix' ), array( 'status' => 404 ) );
			}
			$wpdb->update( Repo::t( 'plans' ), $data, array( 'id' => (int) $id ) );
		} else {
			$data['created_at'] = $data['updated_at'];
			$wpdb->insert( Repo::t( 'plans' ), $data );
			$id = (int) $wpdb->insert_id;
		}
		$row = self::row( $id );
		if ( ! $row ) {
			return new \WP_Error( 'helix_db_error', __( 'The plan could not be saved.', 'helix' ), array( 'status' => 500 ) );
		}
		$row['client_name'] = $client['name'];
		return self::to_api( $row );
	}

	/**
	 * Delete a plan (invoices already made from it stay).
	 *
	 * @param int $id Id.
	 * @return true
	 */
	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( Repo::t( 'plans' ), array( 'id' => (int) $id ), array( '%d' ) );
		return true;
	}

	/**
	 * Draft an invoice for one plan now (also used by the "Draft invoice now" button).
	 *
	 * @param array $plan    Plan row.
	 * @param bool  $advance Move the next date forward.
	 * @return array|\WP_Error Invoice (REST shape).
	 */
	public static function draft_from( array $plan, $advance ) {
		global $wpdb;
		$period = $plan['next_invoice_date'] ? (string) $plan['next_invoice_date'] : Repo::today();
		$next   = Calc::next_date( $period, $plan['billing_interval'] );
		/* translators: 1: plan name, 2: period start, 3: period end */
		$label  = __( '%1$s (%2$s to %3$s)', 'helix' );
		$end    = gmdate( 'Y-m-d', strtotime( $next . ' -1 day' ) );
		$inv    = Invoices::save(
			0,
			array(
				'client_id'     => (int) $plan['client_id'],
				'plan_id'       => (int) $plan['id'],
				'currency'      => $plan['currency'],
				'issue_date'    => $period,
				'tax_rate'      => (float) $plan['tax_rate'],
				'discount_type' => 'none',
				'items'         => array(
					array(
						'description' => sprintf( $label, $plan['name'], $period, $end ),
						'quantity'    => 1,
						'unit_minor'  => (int) $plan['amount'],
					),
				),
			)
		);
		if ( is_wp_error( $inv ) ) {
			return $inv;
		}
		if ( $advance ) {
			$wpdb->update(
				Repo::t( 'plans' ),
				array(
					'next_invoice_date' => $next,
					'updated_at'        => Repo::now(),
				),
				array( 'id' => (int) $plan['id'] )
			);
		}
		return $inv;
	}

	/**
	 * Cron: draft invoices for plans whose date has come (max 50 per run, time-boxed).
	 *
	 * @param float $deadline microtime deadline.
	 * @return int Drafts created.
	 */
	public static function draft_due( $deadline ) {
		global $wpdb;
		$t    = Repo::t( 'plans' );
		$c    = Repo::t( 'clients' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.* FROM {$t} p INNER JOIN {$c} c ON c.id = p.client_id AND c.archived = 0 WHERE p.active = 1 AND p.next_invoice_date IS NOT NULL AND p.next_invoice_date <= %s ORDER BY p.next_invoice_date ASC LIMIT 50", Repo::today() ), ARRAY_A );
		$made = 0;
		foreach ( (array) $rows as $plan ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			$inv = self::draft_from( $plan, true );
			if ( ! is_wp_error( $inv ) ) {
				++$made;
			}
		}
		if ( $made ) {
			Notifications::add(
				array(
					'type'     => 'teams.plan_drafts',
					'severity' => 'info',
					/* translators: %d: number of invoices */
					'title'    => sprintf( _n( '%d plan invoice is ready to review', '%d plan invoices are ready to review', $made, 'helix' ), $made ),
					'body'     => __( 'Helix prepared draft invoices for maintenance plans that are due. Check them and click Send when you are ready. Nothing was sent.', 'helix' ),
					'link'     => admin_url( 'admin.php?page=helix&p=/billing&status=draft' ),
					'dedupe'   => 'teams.plan_drafts.' . Repo::today(),
				)
			);
		}
		return $made;
	}
}
