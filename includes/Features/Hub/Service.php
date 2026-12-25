<?php
/**
 * Hub side operations: add, refresh, remove, remote scan.
 *
 * @package Helix
 */

namespace Helix\Features\Hub;

use Helix\Core\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Glue between the REST/CLI layer, the Sites repository and the signed Client.
 */
final class Service {

	/**
	 * Background job type for refreshing every site.
	 */
	const JOB = 'hub_refresh_all';

	/**
	 * Jobs handler: refresh all non-revoked sites in id order, resumable.
	 *
	 * @param mixed $cursor   { last, done, failed } or null.
	 * @param array $args     Args (unused).
	 * @param float $deadline Microtime deadline.
	 * @return array
	 */
	public static function refresh_job( $cursor, array $args, $deadline ) {
		global $wpdb;
		unset( $args );
		$state = is_array( $cursor ) ? $cursor : array(
			'last'   => 0,
			'done'   => 0,
			'failed' => 0,
		);
		$table = Sites::table();
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status <> 'revoked'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status <> 'revoked' AND id > %d ORDER BY id ASC LIMIT 25", (int) $state['last'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $ids as $id ) {
			if ( microtime( true ) >= $deadline - 1 ) {
				break;
			}
			$res           = self::refresh( (int) $id );
			$state['last'] = (int) $id;
			++$state['done'];
			if ( is_wp_error( $res ) ) {
				++$state['failed'];
			}
		}
		$finished = empty( $ids ) || ( count( $ids ) < 25 && (int) end( $ids ) === (int) $state['last'] );
		return array(
			'cursor'   => $state,
			'done'     => $finished,
			'progress' => min( $state['done'], max( $total, $state['done'] ) ),
			'total'    => max( $total, $state['done'] ),
			'message'  => sprintf( /* translators: 1: refreshed, 2: failed */ __( '%1$d refreshed, %2$d failed', 'helix' ), $state['done'] - $state['failed'], $state['failed'] ),
			'result'   => $finished ? $state : null,
		);
	}

	/**
	 * Credentials for a stored site.
	 *
	 * @param array $row Row.
	 * @return array|\WP_Error
	 */
	private static function credentials( array $row ) {
		$secret = Crypto::decrypt( (string) $row['secret_enc'] );
		if ( '' === $secret ) {
			return new \WP_Error( 'helix_hub_secret_unreadable', __( 'The stored secret for this site cannot be decrypted (the hub\'s security salts probably changed). Remove the site and pair it again.', 'helix' ), array( 'status' => 409 ) );
		}
		return array(
			'rest_url' => (string) $row['rest_url'],
			'key_id'   => (string) $row['key_id'],
			'secret'   => $secret,
		);
	}

	/**
	 * Emit an event if the core event log exists.
	 *
	 * @param string $type     Type.
	 * @param string $severity Severity.
	 * @param string $title    Title.
	 * @param array  $data     Data.
	 * @return void
	 */
	private static function event( $type, $severity, $title, array $data = array() ) {
		if ( class_exists( Events::class ) ) {
			Events::emit( $type, $severity, $title, $data );
		}
	}

	/**
	 * Add a site from a pairing code.
	 *
	 * @param string $code  Pairing code.
	 * @param string $label Optional display name override.
	 * @return array|\WP_Error Presented site.
	 */
	public static function add( $code, $label = '' ) {
		$decoded = ChildKeys::decode( $code );
		if ( is_wp_error( $decoded ) ) {
			return $decoded;
		}
		if ( ! Crypto::available() ) {
			return new \WP_Error( 'helix_hub_no_crypto', __( 'This server cannot encrypt secrets (no libsodium or OpenSSL AES-GCM).', 'helix' ), array( 'status' => 500 ) );
		}
		foreach ( array( $decoded['url'], $decoded['rest'] ) as $u ) {
			$valid = Client::validate_url( $u );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
		$existing = Sites::find_by_url( $decoded['url'] );
		if ( $existing && 'revoked' !== $existing['status'] && 'error' !== $existing['status'] ) {
			return new \WP_Error( 'helix_hub_duplicate', __( 'This site is already connected to the hub.', 'helix' ), array( 'status' => 409 ) );
		}

		$creds = array(
			'rest_url' => $decoded['rest'],
			'key_id'   => $decoded['key_id'],
			'secret'   => $decoded['secret'],
		);
		$hello = Client::request(
			$creds,
			'POST',
			'hub/child/hello',
			array(
				'hub_url'  => home_url( '/' ),
				'hub_name' => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			)
		);
		if ( is_wp_error( $hello ) ) {
			return $hello;
		}

		$data = array(
			'url'        => $decoded['url'],
			'rest_url'   => $decoded['rest'],
			'name'       => '' !== trim( (string) $label ) ? sanitize_text_field( $label ) : ( isset( $hello['name'] ) ? sanitize_text_field( (string) $hello['name'] ) : '' ),
			'admin_url'  => isset( $hello['admin_url'] ) ? esc_url_raw( (string) $hello['admin_url'] ) : '',
			'key_id'     => $decoded['key_id'],
			'secret_enc' => Crypto::encrypt( $decoded['secret'] ),
			'status'     => 'pending',
			'last_error' => '',
			'error_code' => '',
		);
		if ( '' === $data['name'] ) {
			$data['name'] = (string) wp_parse_url( $decoded['url'], PHP_URL_HOST );
		}

		if ( $existing ) {
			Sites::update( (int) $existing['id'], $data );
			$id = (int) $existing['id'];
		} else {
			$id = Sites::insert( $data );
		}
		if ( ! $id ) {
			return new \WP_Error( 'helix_hub_db', __( 'Could not save the site. Check that the Helix tables exist (Tools > Repair).', 'helix' ), array( 'status' => 500 ) );
		}
		self::event( 'hub.site_added', 'info', sprintf( /* translators: %s: site name */ __( 'Hub: site connected: %s', 'helix' ), $data['name'] ), array( 'site_id' => $id ) );

		$refreshed = self::refresh( $id );
		$row       = Sites::find( $id );
		$out       = Sites::present( $row, true );
		if ( is_wp_error( $refreshed ) ) {
			$out['warning'] = $refreshed->get_error_message();
		}
		return $out;
	}

	/**
	 * Refresh one site's summary.
	 *
	 * @param int $id Site id.
	 * @return array|\WP_Error Presented site.
	 */
	public static function refresh( $id ) {
		$row = Sites::find( $id );
		if ( ! $row ) {
			return new \WP_Error( 'helix_hub_not_found', __( 'Site not found.', 'helix' ), array( 'status' => 404 ) );
		}
		$creds = self::credentials( $row );
		$now   = current_time( 'mysql', true );
		if ( is_wp_error( $creds ) ) {
			Sites::update(
				$id,
				array(
					'status'       => 'error',
					'last_error'   => substr( $creds->get_error_message(), 0, 250 ),
					'error_code'   => substr( $creds->get_error_code(), 0, 40 ),
					'last_checked' => $now,
				)
			);
			return $creds;
		}
		$res = Client::request( $creds, 'GET', 'hub/child/summary' );
		if ( is_wp_error( $res ) ) {
			$revoked = in_array( $res->get_error_code(), array( 'helix_hub_unknown_key' ), true );
			Sites::update(
				$id,
				array(
					'status'       => $revoked ? 'revoked' : 'error',
					'last_error'   => substr( $res->get_error_message(), 0, 250 ),
					'error_code'   => substr( $res->get_error_code(), 0, 40 ),
					'last_checked' => $now,
				)
			);
			if ( 'error' === $row['status'] || 'revoked' === $row['status'] ) {
				return $res;
			}
			self::event(
				'hub.site_unreachable',
				$revoked ? 'medium' : 'low',
				sprintf( /* translators: %s: site name */ __( 'Hub: could not refresh %s', 'helix' ), $row['name'] ),
				array(
					'site_id' => (int) $id,
					'code'    => $res->get_error_code(),
				)
			);
			return $res;
		}
		Sites::update( $id, self::columns_from_summary( $res, $now ) );
		return Sites::present( Sites::find( $id ), true );
	}

	/**
	 * Map a child summary to indexed columns.
	 *
	 * @param array  $s   Summary.
	 * @param string $now Now (mysql).
	 * @return array
	 */
	public static function columns_from_summary( array $s, $now ) {
		$rating = isset( $s['rating'] ) ? (array) $s['rating'] : array();
		$score  = isset( $rating['score'] ) && is_numeric( $rating['score'] ) ? max( 0, min( 100, (int) $rating['score'] ) ) : null;
		$grade  = ( isset( $rating['grade'] ) && preg_match( '/^([A-F])([+-]?)$/', strtoupper( trim( (string) $rating['grade'] ) ), $gm ) ) ? $gm[1] . $gm[2] : '';
		$issues = isset( $s['issues'] ) ? (array) $s['issues'] : array();
		$site   = isset( $s['site'] ) ? (array) $s['site'] : array();
		$last   = isset( $s['scan']['last'] ) ? strtotime( (string) $s['scan']['last'] ) : false;

		// Keep the stored summary bounded.
		$json = wp_json_encode( $s );
		if ( strlen( (string) $json ) > 200000 ) {
			unset( $s['vulns']['items'], $s['categories'] );
			$json = wp_json_encode( $s );
		}
		$cols = array(
			'status'          => 'ok',
			'last_error'      => '',
			'error_code'      => '',
			'score'           => $score,
			'grade'           => $grade,
			'issues_critical' => (int) ( isset( $issues['critical'] ) ? $issues['critical'] : 0 ),
			'issues_high'     => (int) ( isset( $issues['high'] ) ? $issues['high'] : 0 ),
			'issues_total'    => (int) ( isset( $issues['open'] ) ? $issues['open'] : 0 ),
			'updates_total'   => (int) ( isset( $s['updates']['total'] ) ? $s['updates']['total'] : 0 ),
			'vulns_total'     => (int) ( isset( $s['vulns']['total'] ) ? $s['vulns']['total'] : 0 ),
			'wp_version'      => isset( $site['wp_version'] ) ? substr( sanitize_text_field( (string) $site['wp_version'] ), 0, 20 ) : '',
			'php_version'     => isset( $site['php_version'] ) ? substr( sanitize_text_field( (string) $site['php_version'] ), 0, 20 ) : '',
			'last_scan'       => $last ? gmdate( 'Y-m-d H:i:s', $last ) : null,
			'last_checked'    => $now,
			'summary'         => $json,
		);
		if ( ! empty( $site['admin_url'] ) ) {
			$cols['admin_url'] = esc_url_raw( (string) $site['admin_url'] );
		}
		return $cols;
	}

	/**
	 * Ask a child to start a full scan.
	 *
	 * @param int $id Site id.
	 * @return array|\WP_Error
	 */
	public static function scan( $id ) {
		$row = Sites::find( $id );
		if ( ! $row ) {
			return new \WP_Error( 'helix_hub_not_found', __( 'Site not found.', 'helix' ), array( 'status' => 404 ) );
		}
		$creds = self::credentials( $row );
		if ( is_wp_error( $creds ) ) {
			return $creds;
		}
		$res = Client::request( $creds, 'POST', 'hub/child/scan', array( 'type' => 'full' ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array(
			'started' => ! empty( $res['started'] ),
			'message' => isset( $res['message'] ) ? sanitize_text_field( (string) $res['message'] ) : '',
		);
	}

	/**
	 * Remove a site (tells the child to forget the key, best effort).
	 *
	 * @param int $id Site id.
	 * @return array|\WP_Error
	 */
	public static function remove( $id ) {
		$row = Sites::find( $id );
		if ( ! $row ) {
			return new \WP_Error( 'helix_hub_not_found', __( 'Site not found.', 'helix' ), array( 'status' => 404 ) );
		}
		$notified = false;
		$creds    = self::credentials( $row );
		if ( ! is_wp_error( $creds ) && 'revoked' !== $row['status'] ) {
			$res      = Client::request( $creds, 'POST', 'hub/child/disconnect', array() );
			$notified = ! is_wp_error( $res );
		}
		Sites::delete( $id );
		self::event( 'hub.site_removed', 'info', sprintf( /* translators: %s: site name */ __( 'Hub: site removed: %s', 'helix' ), $row['name'] ), array( 'site_id' => (int) $id ) );
		return array(
			'deleted'        => true,
			'child_notified' => $notified,
		);
	}
}
