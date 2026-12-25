<?php
/**
 * Billing clients.
 *
 * @package Helix
 */

namespace Helix\Features\Teams;

defined( 'ABSPATH' ) || exit;

/**
 * CRUD for {prefix}hlx_teams_clients. Clients are archived, never hard-deleted while they have invoices.
 */
final class Clients {

	/**
	 * Clean input.
	 *
	 * @param array $in Input.
	 * @return array|\WP_Error
	 */
	public static function clean( array $in ) {
		$name = isset( $in['name'] ) ? sanitize_text_field( (string) $in['name'] ) : '';
		if ( '' === $name ) {
			return new \WP_Error( 'helix_client_name', __( 'Give the client a name.', 'helix' ), array( 'status' => 400 ) );
		}
		$email = isset( $in['email'] ) ? sanitize_email( (string) $in['email'] ) : '';
		if ( isset( $in['email'] ) && '' !== trim( (string) $in['email'] ) && ! is_email( $email ) ) {
			return new \WP_Error( 'helix_client_email', __( 'That email address does not look right.', 'helix' ), array( 'status' => 400 ) );
		}
		return array(
			'name'     => substr( $name, 0, 190 ),
			'company'  => substr( isset( $in['company'] ) ? sanitize_text_field( (string) $in['company'] ) : '', 0, 190 ),
			'email'    => substr( (string) $email, 0, 190 ),
			'address'  => isset( $in['address'] ) ? sanitize_textarea_field( (string) $in['address'] ) : '',
			'tax_id'   => substr( isset( $in['tax_id'] ) ? sanitize_text_field( (string) $in['tax_id'] ) : '', 0, 60 ),
			'currency' => Calc::currency( isset( $in['currency'] ) ? $in['currency'] : '', Calc::currency( Repo::setting( 'default_currency', 'USD' ) ) ),
			'notes'    => isset( $in['notes'] ) ? sanitize_textarea_field( (string) $in['notes'] ) : '',
		);
	}

	/**
	 * One row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function row( $id ) {
		global $wpdb;
		$t = Repo::t( 'clients' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A );
		return is_array( $r ) ? $r : null;
	}

	/**
	 * REST shape.
	 *
	 * @param array $r     Row.
	 * @param array $stats Optional stats { invoices, outstanding, overdue }.
	 * @return array
	 */
	public static function to_api( array $r, array $stats = array() ) {
		return array(
			'id'          => (int) $r['id'],
			'name'        => (string) $r['name'],
			'company'     => (string) $r['company'],
			'email'       => (string) $r['email'],
			'address'     => (string) $r['address'],
			'tax_id'      => (string) $r['tax_id'],
			'currency'    => (string) $r['currency'],
			'notes'       => (string) $r['notes'],
			'archived'    => ! empty( $r['archived'] ),
			'created_at'  => Repo::iso( $r['created_at'] ),
			'updated_at'  => Repo::iso( $r['updated_at'] ),
			'invoices'    => isset( $stats['invoices'] ) ? (int) $stats['invoices'] : 0,
			'outstanding' => isset( $stats['outstanding'] ) ? (int) $stats['outstanding'] : 0,
			'overdue'     => isset( $stats['overdue'] ) ? (int) $stats['overdue'] : 0,
			'portal'      => isset( $stats['portal'] ) ? (int) $stats['portal'] : 0,
		);
	}

	/**
	 * List with per-client stats.
	 *
	 * @param array $args { q, archived, page, per_page }.
	 * @return array
	 */
	public static function query( array $args ) {
		global $wpdb;
		$t     = Repo::t( 'clients' );
		$inv   = Repo::t( 'invoices' );
		$por   = Repo::t( 'portal' );
		$page  = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
		$per   = max( 1, min( 200, isset( $args['per_page'] ) ? (int) $args['per_page'] : 50 ) );
		$where = $wpdb->prepare( 'c.archived = %d', ! empty( $args['archived'] ) ? 1 : 0 );
		if ( ! empty( $args['q'] ) ) {
			$like   = '%' . $wpdb->esc_like( (string) $args['q'] ) . '%';
			$where .= $wpdb->prepare( ' AND ( c.name LIKE %s OR c.company LIKE %s OR c.email LIKE %s )', $like, $like, $like );
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} c WHERE {$where}" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.*,
				(SELECT COUNT(*) FROM {$inv} i WHERE i.client_id = c.id AND i.status <> 'void') AS n_inv,
				(SELECT COALESCE(SUM(i.total - i.paid_total),0) FROM {$inv} i WHERE i.client_id = c.id AND i.status IN ('sent','overdue')) AS n_out,
				(SELECT COALESCE(SUM(i.total - i.paid_total),0) FROM {$inv} i WHERE i.client_id = c.id AND i.status = 'overdue') AS n_over,
				(SELECT COUNT(*) FROM {$por} p WHERE p.client_id = c.id AND p.revoked = 0 AND (p.expires_at IS NULL OR p.expires_at > %s)) AS n_portal
				FROM {$t} c WHERE {$where} ORDER BY c.name ASC LIMIT %d OFFSET %d",
				Repo::now(),
				$per,
				( $page - 1 ) * $per
			),
			ARRAY_A
		);
		// phpcs:enable
		$items = array();
		foreach ( (array) $rows as $r ) {
			$items[] = self::to_api(
				$r,
				array(
					'invoices'    => $r['n_inv'],
					'outstanding' => $r['n_out'],
					'overdue'     => $r['n_over'],
					'portal'      => $r['n_portal'],
				)
			);
		}
		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per,
			'pages'    => (int) ceil( $total / $per ),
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
		$data = self::clean( $in );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$data['updated_at'] = Repo::now();
		if ( $id ) {
			if ( ! self::row( $id ) ) {
				return new \WP_Error( 'helix_client_not_found', __( 'Client not found.', 'helix' ), array( 'status' => 404 ) );
			}
			$wpdb->update( Repo::t( 'clients' ), $data, array( 'id' => (int) $id ) );
		} else {
			$data['created_by'] = get_current_user_id();
			$data['created_at'] = $data['updated_at'];
			$wpdb->insert( Repo::t( 'clients' ), $data );
			$id = (int) $wpdb->insert_id;
			if ( ! $id ) {
				return new \WP_Error( 'helix_db_error', __( 'The client could not be saved.', 'helix' ), array( 'status' => 500 ) );
			}
		}
		return self::to_api( self::row( $id ) );
	}

	/**
	 * Archive / restore.
	 *
	 * @param int  $id       Id.
	 * @param bool $archived Archived.
	 * @return array|\WP_Error
	 */
	public static function archive( $id, $archived ) {
		global $wpdb;
		if ( ! self::row( $id ) ) {
			return new \WP_Error( 'helix_client_not_found', __( 'Client not found.', 'helix' ), array( 'status' => 404 ) );
		}
		$wpdb->update(
			Repo::t( 'clients' ),
			array(
				'archived'   => $archived ? 1 : 0,
				'updated_at' => Repo::now(),
			),
			array( 'id' => (int) $id )
		);
		if ( $archived ) {
			Portal::revoke_client( (int) $id );
		}
		return self::to_api( self::row( $id ) );
	}

	/**
	 * Delete a client with no invoices (otherwise archive).
	 *
	 * @param int $id Id.
	 * @return true|\WP_Error
	 */
	public static function delete( $id ) {
		global $wpdb;
		$inv = Repo::t( 'invoices' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$inv} WHERE client_id = %d", (int) $id ) );
		if ( $n > 0 ) {
			return new \WP_Error( 'helix_client_has_invoices', __( 'This client has invoices, so it is kept for your records. Archive it instead.', 'helix' ), array( 'status' => 409 ) );
		}
		$wpdb->delete( Repo::t( 'clients' ), array( 'id' => (int) $id ), array( '%d' ) );
		$wpdb->delete( Repo::t( 'plans' ), array( 'client_id' => (int) $id ), array( '%d' ) );
		$wpdb->delete( Repo::t( 'portal' ), array( 'client_id' => (int) $id ), array( '%d' ) );
		return true;
	}
}
