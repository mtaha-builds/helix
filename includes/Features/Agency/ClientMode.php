<?php
/**
 * Client mode: a simple, read-only health view for chosen non-admin roles.
 *
 * @package Helix
 */

namespace Helix\Features\Agency;

use Helix\Core\Schema;
use Helix\Issues\SeverityManager;
use Helix\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard widget + one admin page. Shows the score and counts only: no issue details,
 * file paths or settings.
 */
final class ClientMode {

	/**
	 * Page slug.
	 */
	const SLUG = 'helix-client';

	/**
	 * Whether the current user sees the client view.
	 *
	 * @return bool
	 */
	public static function applies() {
		$s = WhiteLabel::settings();
		if ( empty( $s['client_mode'] ) || ! is_user_logged_in() ) {
			return false;
		}
		if ( Capabilities::can() ) {
			return false;
		}
		$user  = wp_get_current_user();
		$roles = array_map( 'strval', (array) $s['client_roles'] );
		return (bool) array_intersect( (array) $user->roles, $roles );
	}

	/**
	 * Register the page.
	 *
	 * @return void
	 */
	public static function menu() {
		if ( ! self::applies() ) {
			return;
		}
		$brand = WhiteLabel::brand();
		add_menu_page(
			/* translators: %s: brand name */
			sprintf( __( 'Site health · %s', 'helix' ), $brand['name'] ),
			__( 'Site health', 'helix' ),
			'read',
			self::SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-heart',
			// Below Tools (75) and above Settings (80), so Helix integrates into
			// the existing admin hierarchy instead of jumping above core items.
			76
		);
	}

	/**
	 * Dashboard widget.
	 *
	 * @return void
	 */
	public static function dashboard() {
		if ( ! self::applies() ) {
			return;
		}
		wp_add_dashboard_widget( 'helix_client_health', __( 'Site health', 'helix' ), array( __CLASS__, 'render_widget' ) );
	}

	/**
	 * Data for the view.
	 *
	 * @return array
	 */
	public static function data() {
		global $wpdb;
		$snap_t = Schema::table( 'snapshots' );
		$iss_t  = Schema::table( 'issues' );
		$open   = SeverityManager::OPEN_STATUSES;
		$in     = implode( ',', array_fill( 0, count( $open ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$latest = $wpdb->get_row( "SELECT health_score, overall_status, completed_at FROM {$snap_t} WHERE status = 'complete' ORDER BY completed_at DESC LIMIT 1", ARRAY_A );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT severity, COUNT(*) AS n FROM {$iss_t} WHERE status IN ({$in}) GROUP BY severity", $open ), ARRAY_A );
		$fixed  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$iss_t} WHERE status = 'resolved' AND resolved_at >= %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
		// phpcs:enable
		$counts = array_fill_keys( SeverityManager::SEVERITIES, 0 );
		foreach ( (array) $rows as $r ) {
			if ( isset( $counts[ $r['severity'] ] ) ) {
				$counts[ $r['severity'] ] = (int) $r['n'];
			}
		}
		return array(
			'score'     => $latest && null !== $latest['health_score'] ? (int) $latest['health_score'] : null,
			'status'    => $latest ? SeverityManager::label( (string) $latest['overall_status'] ) : '',
			'checked'   => $latest ? (string) $latest['completed_at'] : '',
			'counts'    => $counts,
			'fixed_30d' => $fixed,
		);
	}

	/**
	 * The scoped stylesheet for the client view. Registered as an anonymous
	 * handle via wp_register_style() + wp_add_inline_style() so WordPress owns
	 * the markup instead of the plugin echoing raw <style> tags.
	 *
	 * @return string
	 */
	private static function css_rules() {
		return '.hlx-client{--a:#0f5e5a;font-variant-numeric:tabular-nums;max-width:760px}'
			. '.hlx-client .hlx-client__score{display:flex;align-items:baseline;gap:8px;margin:4px 0 12px}'
			. '.hlx-client .hlx-client__score b{font-size:32px;line-height:1;font-weight:600}'
			. '.hlx-client .hlx-client__grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(110px,1fr));gap:1px;background:#dcdcde;border:1px solid #dcdcde;border-radius:6px;overflow:hidden;margin:0 0 12px}'
			. '.hlx-client .hlx-client__grid div{background:#fff;padding:10px 12px}'
			. '.hlx-client .hlx-client__grid span{display:block;color:#50575e;font-size:12px}'
			. '.hlx-client .hlx-client__grid strong{font-size:18px;font-weight:600}'
			. '.hlx-client .hlx-client__muted{color:#50575e}';
	}

	/**
	 * Enqueue the client-mode stylesheet on this admin page only.
	 *
	 * @param string $hook Admin page hook.
	 * @return void
	 */
	public static function enqueue_assets( $hook ) {
		// Only load on the client-mode admin page itself.
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_register_style( 'helix-client-mode', false, array(), HELIX_VERSION );
		wp_enqueue_style( 'helix-client-mode' );
		wp_add_inline_style( 'helix-client-mode', self::css_rules() );
	}

	/**
	 * Markup shared by widget and page.
	 *
	 * @return string
	 */
	private static function body() {
		$d     = self::data();
		$brand = WhiteLabel::brand();
		// CSS is enqueued via admin_enqueue_scripts -> enqueue_assets(); no <style> tag here.
		$h     = '<div class="hlx-client"' . ( $brand['accent'] ? ' style="--a:' . esc_attr( $brand['accent'] ) . '"' : '' ) . '>';
		if ( null === $d['score'] ) {
			$h .= '<p>' . esc_html__( 'No health check has been completed yet. Your site manager will run one soon.', 'helix' ) . '</p></div>';
			return $h;
		}
		$h .= '<div class="hlx-client__score"><b>' . esc_html( (string) $d['score'] ) . '</b><span>/ 100 · ' . esc_html( $d['status'] ) . '</span></div>';
		$h .= '<div class="hlx-client__grid">';
		foreach ( array( 'critical', 'high', 'medium', 'low' ) as $sev ) {
			$h .= '<div><span>' . esc_html( ReportData::sev( $sev ) ) . '</span><strong>' . esc_html( (string) $d['counts'][ $sev ] ) . '</strong></div>';
		}
		$h   .= '<div><span>' . esc_html__( 'Fixed in 30 days', 'helix' ) . '</span><strong>' . esc_html( (string) $d['fixed_30d'] ) . '</strong></div>';
		$h   .= '</div>';
		$when = $d['checked'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $d['checked'] . ' UTC' ) ) : '';
		/* translators: %s: date */
		$h .= '<p class="hlx-client__muted">' . esc_html( sprintf( __( 'Last checked %s. Open issues are handled by your site manager.', 'helix' ), $when ) );
		if ( $brand['url'] ) {
			/* translators: %s: brand name */
			$h .= ' <a href="' . esc_url( $brand['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( sprintf( __( 'Contact %s', 'helix' ), $brand['name'] ) ) . '</a>';
		}
		$h .= '</p></div>';
		return $h;
	}

	/**
	 * Widget.
	 *
	 * @return void
	 */
	public static function render_widget() {
		echo self::body(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in body().
	}

	/**
	 * Page.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! self::applies() ) {
			wp_die( esc_html__( 'You do not have access to this page.', 'helix' ), 403 );
		}
		$brand = WhiteLabel::brand();
		echo '<div class="wrap"><h1>' . esc_html__( 'Site health', 'helix' ) . '</h1>';
		if ( $brand['logo'] ) {
			echo '<p><img src="' . esc_url( $brand['logo'] ) . '" alt="' . esc_attr( $brand['name'] ) . '" style="max-height:32px"></p>';
		}
		echo self::body(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in body().
		echo '</div>';
	}
}
