<?php
/**
 * Shortcodes for the privacy policy: cookie table and "cookie settings" link.
 *
 * @package Helix
 */

namespace Helix\Features\Care;

defined( 'ABSPATH' ) || exit;

/**
 * [helix_cookie_table] renders the last scan (necessary first) as an accessible table.
 * [helix_cookie_settings label="Cookie settings"] renders a link that re-opens the banner.
 * Both work inside the core Shortcode block.
 */
class Shortcodes {

	/**
	 * Register.
	 *
	 * @return void
	 */
	public static function register() {
		add_shortcode( 'helix_cookie_table', array( __CLASS__, 'table' ) );
		add_shortcode( 'helix_cookie_settings', array( __CLASS__, 'link' ) );
	}

	/**
	 * Cookie table.
	 *
	 * @param array $atts Attributes: category (optional).
	 * @return string
	 */
	public static function table( $atts ) {
		$atts    = shortcode_atts( array( 'category' => '' ), (array) $atts, 'helix_cookie_table' );
		$cookies = CookieScanner::cookie_list();
		$labels  = CookieDb::categories();
		if ( ! $cookies ) {
			return '<p class="helix-cookie-table__empty">' . esc_html__( 'The cookie list will appear here after the first cookie scan.', 'helix' ) . '</p>';
		}
		$groups = array();
		foreach ( $cookies as $c ) {
			if ( 'unknown' === $c['category'] || ( $atts['category'] && $atts['category'] !== $c['category'] ) ) {
				continue;
			}
			$groups[ $c['category'] ][] = $c;
		}
		$scan = CookieScanner::last();
		$out  = '<div class="helix-cookie-table">';
		foreach ( $groups as $cat => $rows ) {
			$out .= '<table class="helix-cookie-table__table"><caption>' . esc_html( isset( $labels[ $cat ] ) ? $labels[ $cat ] : $cat ) . '</caption>';
			$out .= '<thead><tr><th scope="col">' . esc_html__( 'Cookie', 'helix' ) . '</th><th scope="col">' . esc_html__( 'Provider', 'helix' ) . '</th><th scope="col">' . esc_html__( 'Purpose', 'helix' ) . '</th><th scope="col">' . esc_html__( 'Duration', 'helix' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $c ) {
				$out .= '<tr><td><code>' . esc_html( $c['name'] ) . '</code></td><td>' . esc_html( $c['provider'] ) . '</td><td>' . esc_html( $c['purpose'] ) . '</td><td>' . esc_html( $c['duration'] ) . '</td></tr>';
			}
			$out .= '</tbody></table>';
		}
		if ( $scan && ! empty( $scan['finished_at'] ) ) {
			/* translators: %s: date */
			$out .= '<p class="helix-cookie-table__meta"><small>' . esc_html( sprintf( __( 'Last checked %s.', 'helix' ), date_i18n( get_option( 'date_format' ), strtotime( $scan['finished_at'] ) ) ) ) . '</small></p>';
		}
		return $out . '</div>';
	}

	/**
	 * Re-open link (works when the banner is on; otherwise renders nothing).
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public static function link( $atts ) {
		$atts = shortcode_atts( array( 'label' => __( 'Cookie settings', 'helix' ) ), (array) $atts, 'helix_cookie_settings' );
		$f    = Feature::instance();
		if ( ! $f || ! $f->setting( 'banner_enabled', false ) ) {
			return '';
		}
		return '<a href="#helix-consent" class="helix-consent-open" data-helix-consent-open>' . esc_html( $atts['label'] ) . '</a>';
	}
}
