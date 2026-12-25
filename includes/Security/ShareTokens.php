<?php
/**
 * Expiring, revocable share links for reports.
 *
 * @package Helix
 */

namespace Helix\Security;

use Helix\Core\Schema;
use Helix\Core\Settings;
use Helix\Diagnostics\SnapshotData;
use Helix\Issues\IssueRepository;
use Helix\Reports\ReportManager;

defined( 'ABSPATH' ) || exit;

/**
 * Share links are off by default (setting share_links_enabled). A link carries a random
 * 32-byte token; only its SHA-256 hash is stored. Links are read-only, expire, can be revoked
 * and are rate limited per client address.
 */
final class ShareTokens {

	/**
	 * Query variable carrying the token.
	 */
	const QUERY_VAR = 'helix_share';

	/**
	 * Requests allowed per client address per window.
	 */
	const RATE_LIMIT = 20;

	/**
	 * Rate limit window (seconds).
	 */
	const RATE_WINDOW = 600;

	/**
	 * Maximum lifetime in hours.
	 */
	const MAX_HOURS = 720;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_serve' ), 0 );
	}

	/**
	 * Whether share links are enabled.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) Settings::get( 'share_links_enabled' );
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		return Schema::table( 'share_tokens' );
	}

	/**
	 * SHA-256 hash of a token.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function hash( $token ) {
		return hash( 'sha256', (string) $token );
	}

	/**
	 * Public URL for a token.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function url( $token ) {
		return add_query_arg( self::QUERY_VAR, rawurlencode( (string) $token ), home_url( '/' ) );
	}

	/**
	 * Create a share link.
	 *
	 * @param int      $snapshot_id Snapshot id.
	 * @param string   $format      Format.
	 * @param int|null $hours       Lifetime (default: setting share_link_hours).
	 * @return array|\WP_Error { id, url, expires_at, format, snapshot_id }
	 */
	public static function create( $snapshot_id, $format, $hours = null ) {
		global $wpdb;
		if ( ! self::enabled() ) {
			return new \WP_Error( 'helix_shares_disabled', __( 'Share links are turned off. Enable them in Settings first.', 'helix' ), array( 'status' => 403 ) );
		}
		$format = sanitize_key( (string) $format );
		if ( ! ReportManager::is_format( $format ) ) {
			return new \WP_Error( 'helix_invalid_format', __( 'Unsupported report format.', 'helix' ), array( 'status' => 400 ) );
		}
		$row = ReportManager::exportable( (int) $snapshot_id );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$hours = null === $hours || (int) $hours <= 0 ? (int) Settings::get( 'share_link_hours' ) : (int) $hours;
		$hours = max( 1, min( self::MAX_HOURS, $hours ) );

		try {
			$token = bin2hex( random_bytes( 32 ) );
		} catch ( \Exception $e ) {
			return new \WP_Error( 'helix_no_random', __( 'A secure random token could not be generated.', 'helix' ), array( 'status' => 500 ) );
		}
		$now     = time();
		$created = $wpdb->insert(
			self::table(),
			array(
				'snapshot_id' => (int) $row['id'],
				'token_hash'  => self::hash( $token ),
				'format'      => $format,
				'created_by'  => get_current_user_id(),
				'created_at'  => gmdate( 'Y-m-d H:i:s', $now ),
				'expires_at'  => gmdate( 'Y-m-d H:i:s', $now + $hours * HOUR_IN_SECONDS ),
				'uses'        => 0,
				'revoked'     => 0,
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%d' )
		);
		if ( ! $created ) {
			return new \WP_Error( 'helix_db_error', __( 'The share link could not be saved.', 'helix' ), array( 'status' => 500 ) );
		}
		$id = (int) $wpdb->insert_id;

		/**
		 * Fires after a share link was created.
		 *
		 * @param int $id          Share id.
		 * @param int $snapshot_id Snapshot id.
		 */
		do_action( 'helix_share_created', $id, (int) $row['id'] );

		return array(
			'id'          => $id,
			'url'         => self::url( $token ),
			'expires_at'  => gmdate( 'c', $now + $hours * HOUR_IN_SECONDS ),
			'format'      => $format,
			'snapshot_id' => (int) $row['id'],
			'number'      => $row['number'],
		);
	}

	/**
	 * One share row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Paginated list (never includes tokens or hashes).
	 *
	 * @param array $args { snapshot, page, per_page }.
	 * @return array { items, total, page, per_page, pages }
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$table    = self::table();
		$snaps    = SnapshotData::table();
		$page     = max( 1, isset( $args['page'] ) ? (int) $args['page'] : 1 );
		$per_page = max( 1, min( 100, isset( $args['per_page'] ) ? (int) $args['per_page'] : 20 ) );
		$where    = '1=1';
		if ( ! empty( $args['snapshot'] ) ) {
			$where = $wpdb->prepare( 't.snapshot_id = %d', (int) $args['snapshot'] );
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} t WHERE {$where}" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT t.*, s.number AS snapshot_number FROM {$table} t LEFT JOIN {$snaps} s ON s.id = t.snapshot_id WHERE {$where} ORDER BY t.id DESC LIMIT %d OFFSET %d", $per_page, ( $page - 1 ) * $per_page ),
			ARRAY_A
		);
		// phpcs:enable
		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = self::to_api( $row );
		}
		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => (int) ceil( $total / $per_page ),
		);
	}

	/**
	 * REST shape.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function to_api( array $row ) {
		$expired = strtotime( $row['expires_at'] . ' UTC' ) <= time();
		$revoked = ! empty( $row['revoked'] );
		$user    = get_userdata( (int) $row['created_by'] );
		return array(
			'id'              => (int) $row['id'],
			'snapshot_id'     => (int) $row['snapshot_id'],
			'snapshot_number' => isset( $row['snapshot_number'] ) ? $row['snapshot_number'] : null,
			'format'          => (string) $row['format'],
			'created_by'      => (int) $row['created_by'],
			'created_by_name' => $user ? $user->display_name : '',
			'created_at'      => IssueRepository::iso( $row['created_at'] ),
			'expires_at'      => IssueRepository::iso( $row['expires_at'] ),
			'last_used_at'    => IssueRepository::iso( $row['last_used_at'] ),
			'uses'            => (int) $row['uses'],
			'revoked'         => $revoked,
			'status'          => $revoked ? 'revoked' : ( $expired ? 'expired' : 'active' ),
		);
	}

	/**
	 * Revoke a share link (the row is kept for the audit trail).
	 *
	 * @param int $id Id.
	 * @return array|\WP_Error Share (REST shape).
	 */
	public static function revoke( $id ) {
		global $wpdb;
		$row = self::get( (int) $id );
		if ( ! $row ) {
			return new \WP_Error( 'helix_share_not_found', __( 'Share link not found.', 'helix' ), array( 'status' => 404 ) );
		}
		$wpdb->update( self::table(), array( 'revoked' => 1 ), array( 'id' => (int) $id ), array( '%d' ), array( '%d' ) );
		/**
		 * Fires after a share link was revoked.
		 *
		 * @param int $id Share id.
		 */
		do_action( 'helix_share_revoked', (int) $id );
		$row = self::get( (int) $id );
		return self::to_api( $row );
	}

	/**
	 * Delete all share links of a snapshot.
	 *
	 * @param int $snapshot_id Snapshot id.
	 * @return int Rows deleted.
	 */
	public static function delete_for_snapshot( $snapshot_id ) {
		global $wpdb;
		return (int) $wpdb->delete( self::table(), array( 'snapshot_id' => (int) $snapshot_id ), array( '%d' ) );
	}

	/**
	 * Validate a token.
	 *
	 * @param string $token Token.
	 * @return array|\WP_Error Row.
	 */
	public static function validate( $token ) {
		global $wpdb;
		$token = (string) $token;
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return new \WP_Error( 'helix_share_invalid', '', array( 'status' => 404 ) );
		}
		$hash  = self::hash( $token );
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token_hash = %s LIMIT 1", $hash ), ARRAY_A );
		if ( ! is_array( $row ) || ! hash_equals( (string) $row['token_hash'], $hash ) ) {
			return new \WP_Error( 'helix_share_invalid', '', array( 'status' => 404 ) );
		}
		if ( ! empty( $row['revoked'] ) ) {
			return new \WP_Error( 'helix_share_revoked', '', array( 'status' => 410 ) );
		}
		if ( strtotime( $row['expires_at'] . ' UTC' ) <= time() ) {
			return new \WP_Error( 'helix_share_expired', '', array( 'status' => 410 ) );
		}
		return $row;
	}

	/**
	 * Client address key for rate limiting (REMOTE_ADDR only; forwarded headers are spoofable).
	 *
	 * @return string
	 */
	private static function client_key() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		return 'hlx_share_rl_' . substr( hash( 'sha256', wp_salt( 'nonce' ) . '|' . $ip ), 0, 32 );
	}

	/**
	 * Count a request; true when the client is over the limit.
	 *
	 * @return bool
	 */
	public static function rate_limited() {
		$key   = self::client_key();
		$state = get_transient( $key );
		$now   = time();
		if ( ! is_array( $state ) || ! isset( $state['start'], $state['n'] ) || $now - (int) $state['start'] >= self::RATE_WINDOW ) {
			$state = array(
				'start' => $now,
				'n'     => 0,
			);
		}
		++$state['n'];
		set_transient( $key, $state, self::RATE_WINDOW );
		/**
		 * Filters the number of share-link requests allowed per client per window.
		 *
		 * @param int $limit Limit.
		 */
		$limit = (int) apply_filters( 'helix_share_rate_limit', self::RATE_LIMIT );
		return $state['n'] > max( 1, $limit );
	}

	/**
	 * On template_redirect: serve a shared report.
	 *
	 * @return void
	 */
	public static function maybe_serve() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token-authenticated public link.
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = strtolower( sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ) );

		if ( ! self::enabled() ) {
			self::fail( 404 );
			return;
		}
		if ( self::rate_limited() ) {
			if ( ! headers_sent() ) {
				header( 'Retry-After: ' . self::RATE_WINDOW );
			}
			self::fail( 429 );
			return;
		}
		$row = self::validate( $token );
		if ( is_wp_error( $row ) ) {
			$data = $row->get_error_data();
			self::fail( is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 404 );
			return;
		}

		$file = ReportManager::render( (int) $row['snapshot_id'], (string) $row['format'] );
		if ( is_wp_error( $file ) ) {
			self::fail( 404 );
			return;
		}

		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET uses = uses + 1, last_used_at = %s WHERE id = %d", gmdate( 'Y-m-d H:i:s' ), (int) $row['id'] ) );

		/**
		 * Fires when a share link is used.
		 *
		 * @param int $share_id    Share id.
		 * @param int $snapshot_id Snapshot id.
		 */
		do_action( 'helix_share_used', (int) $row['id'], (int) $row['snapshot_id'] );

		SecureDownload::send( $file );
	}

	/**
	 * Generic error page (no detail about why a token failed).
	 *
	 * @param int $status HTTP status.
	 * @return void
	 */
	private static function fail( $status ) {
		$message = 429 === $status
			? __( 'Too many requests. Please wait a few minutes and try again.', 'helix' )
			: __( 'This report link is invalid, has expired or was revoked.', 'helix' );
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow' );
			header( 'Referrer-Policy: no-referrer' );
		}
		wp_die(
			esc_html( $message ),
			esc_html__( 'Helix report', 'helix' ),
			array( 'response' => (int) $status )
		);
	}
}
