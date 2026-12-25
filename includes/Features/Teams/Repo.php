<?php
/**
 * Shared storage helpers for the Teams feature.
 *
 * @package Helix
 */

namespace Helix\Features\Teams;

use Helix\Core\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Table names, time helpers, settings access and the permission audit trail.
 */
final class Repo {

	/**
	 * Feature instance (set in Feature::register()).
	 *
	 * @var Feature|null
	 */
	public static $feature = null;

	/**
	 * Audit rows kept.
	 */
	const MAX_AUDIT = 2000;

	/**
	 * Table name.
	 *
	 * @param string $name Short name (members, audit, clients, plans, invoices, invoice_items, payments, portal).
	 * @return string
	 */
	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'hlx_teams_' . $name;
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
			$t     = self::t( 'invoices' );
			$ready = $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) );
		}
		return $ready;
	}

	/**
	 * Feature settings.
	 *
	 * @return array
	 */
	public static function settings() {
		if ( self::$feature ) {
			return self::$feature->settings();
		}
		$f = new Feature();
		return $f->settings();
	}

	/**
	 * One setting.
	 *
	 * @param string $key      Key.
	 * @param mixed  $fallback Fallback.
	 * @return mixed
	 */
	public static function setting( $key, $fallback = null ) {
		$s = self::settings();
		return array_key_exists( $key, $s ) ? $s[ $key ] : $fallback;
	}

	/**
	 * UTC now (MySQL).
	 *
	 * @return string
	 */
	public static function now() {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Today in the site timezone (Y-m-d).
	 *
	 * @return string
	 */
	public static function today() {
		return wp_date( 'Y-m-d' );
	}

	/**
	 * UTC MySQL datetime to ISO 8601 (null for empty).
	 *
	 * @param string|null $dt Datetime.
	 * @return string|null
	 */
	public static function iso( $dt ) {
		if ( empty( $dt ) || 0 === strpos( (string) $dt, '0000' ) ) {
			return null;
		}
		$ts = strtotime( $dt . ' UTC' );
		return $ts ? gmdate( 'c', $ts ) : null;
	}

	/**
	 * Display name of a user ('' when gone).
	 *
	 * @param int $user_id User.
	 * @return string
	 */
	public static function user_name( $user_id ) {
		$u = $user_id ? get_userdata( (int) $user_id ) : null;
		return $u ? (string) $u->display_name : '';
	}

	/**
	 * Record a permission / access change in the audit trail (and the activity log).
	 *
	 * @param string $action  Action key, e.g. role.assigned.
	 * @param int    $target  Target user (0 = none).
	 * @param string $summary Plain-English line.
	 * @param mixed  $before  Before value.
	 * @param mixed  $after   After value.
	 * @return void
	 */
	public static function audit( $action, $target, $summary, $before = null, $after = null ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return;
		}
		$table = self::t( 'audit' );
		$wpdb->insert(
			$table,
			array(
				'actor_id'     => get_current_user_id(),
				'action'       => substr( sanitize_key( str_replace( '.', '_', (string) $action ) ), 0, 40 ),
				'target_user'  => (int) $target,
				'summary'      => substr( wp_strip_all_tags( (string) $summary ), 0, 255 ),
				'before_value' => null === $before ? null : wp_json_encode( $before ),
				'after_value'  => null === $after ? null : wp_json_encode( $after ),
				'created_at'   => self::now(),
			),
			array( '%d', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$cut = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", self::MAX_AUDIT ) );
		if ( $cut > 0 ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id <= %d", $cut ) );
		}
		// phpcs:enable
		if ( class_exists( Events::class ) ) {
			Events::emit( 'teams.' . (string) $action, 'info', (string) $summary, array( 'target_user' => (int) $target ) );
		}
	}

	/**
	 * Paged audit trail.
	 *
	 * @param int $page Page.
	 * @param int $per  Per page.
	 * @return array { items, total, page, per_page, pages }
	 */
	public static function audit_page( $page, $per ) {
		global $wpdb;
		$table = self::t( 'audit' );
		$page  = max( 1, (int) $page );
		$per   = max( 1, min( 100, (int) $per ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $per, ( $page - 1 ) * $per ), ARRAY_A );
		// phpcs:enable
		$items = array();
		foreach ( (array) $rows as $r ) {
			$items[] = array(
				'id'          => (int) $r['id'],
				'action'      => (string) $r['action'],
				'actor_id'    => (int) $r['actor_id'],
				'actor_name'  => self::user_name( $r['actor_id'] ),
				'target_user' => (int) $r['target_user'],
				'target_name' => self::user_name( $r['target_user'] ),
				'summary'     => (string) $r['summary'],
				'before'      => null === $r['before_value'] ? null : json_decode( (string) $r['before_value'], true ),
				'after'       => null === $r['after_value'] ? null : json_decode( (string) $r['after_value'], true ),
				'created_at'  => self::iso( $r['created_at'] ),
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
}
