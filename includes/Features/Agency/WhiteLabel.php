<?php
/**
 * White-label: brand name, logo, accent colour (contrast-checked), branding visibility.
 *
 * @package Helix
 */

namespace Helix\Features\Agency;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the agency settings and feeds helixData.whiteLabel and report branding.
 */
final class WhiteLabel {

	/**
	 * Minimum contrast of the accent against white (WCAG AA, normal text).
	 */
	const MIN_CONTRAST = 4.5;

	/**
	 * Dark surface used to estimate dark-mode contrast.
	 */
	const DARK_SURFACE = '#141518';

	/**
	 * Settings of the feature.
	 *
	 * @return array
	 */
	public static function settings() {
		return Feature::instance()->settings();
	}

	/**
	 * Normalised brand data.
	 *
	 * @return array enabled, name, url, logo_id, logo, accent, hide_reports, hide_ui.
	 */
	public static function brand() {
		$s       = self::settings();
		$enabled = ! empty( $s['brand_enabled'] );
		$accent  = sanitize_hex_color( (string) $s['brand_accent'] );
		if ( $accent && self::contrast( $accent, '#ffffff' ) < self::MIN_CONTRAST ) {
			$accent = '';
		}
		$logo_id = absint( $s['brand_logo_id'] );
		$logo    = '';
		if ( $logo_id && wp_attachment_is_image( $logo_id ) ) {
			$logo = (string) wp_get_attachment_image_url( $logo_id, 'medium' );
		}
		$name = trim( (string) $s['brand_name'] );
		return array(
			'enabled'      => $enabled,
			'name'         => $enabled && '' !== $name ? $name : 'Helix',
			'url'          => $enabled ? esc_url_raw( (string) $s['brand_url'] ) : '',
			'logo_id'      => $enabled ? $logo_id : 0,
			'logo'         => $enabled ? $logo : '',
			'accent'       => $enabled && $accent ? $accent : '',
			'hide_reports' => $enabled && ! empty( $s['hide_branding_reports'] ),
			'hide_ui'      => $enabled && ! empty( $s['hide_branding_ui'] ),
			'footer'       => $enabled ? (string) $s['report_footer'] : '',
			// Explicit opt-in to display a "Generated with Helix" credit on client
			// reports. Defaults to false; the admin must tick a box in settings to
			// show it. WordPress.org guideline 10 prohibits attribution on
			// user-facing output without this intentional consent.
			'show_credit'  => ! empty( $s['show_helix_credit'] ),
		);
	}

	/**
	 * Filter for helixData.whiteLabel.
	 *
	 * @param array $data Incoming.
	 * @return array
	 */
	public static function filter( $data ) {
		$data  = is_array( $data ) ? $data : array();
		$brand = self::brand();
		if ( ! $brand['enabled'] ) {
			return $data;
		}
		$data['enabled'] = true;
		if ( $brand['hide_ui'] && 'Helix' !== $brand['name'] ) {
			$data['name'] = $brand['name'];
		}
		if ( $brand['logo'] ) {
			$data['logo'] = $brand['logo'];
		}
		if ( $brand['accent'] ) {
			$data['accent'] = $brand['accent'];
		}
		$data['hideBranding'] = $brand['hide_ui'];
		return $data;
	}

	/**
	 * Rename the Helix admin menu when branding is hidden in the UI.
	 *
	 * @return void
	 */
	public static function rename_menu() {
		global $menu;
		$brand = self::brand();
		if ( ! $brand['hide_ui'] || 'Helix' === $brand['name'] || ! is_array( $menu ) ) {
			return;
		}
		foreach ( $menu as $i => $item ) {
			if ( isset( $item[2] ) && 'helix' === $item[2] ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- renaming our own menu entry.
				$menu[ $i ][0] = esc_html( $brand['name'] );
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$menu[ $i ][3] = esc_attr( $brand['name'] );
			}
		}
	}

	/**
	 * Validate settings coming from the UI.
	 *
	 * @param array $in Raw values.
	 * @return array|\WP_Error Clean values.
	 */
	public static function validate( array $in ) {
		$out = array();
		foreach ( array( 'brand_enabled', 'hide_branding_reports', 'hide_branding_ui', 'client_mode', 'show_helix_credit' ) as $k ) {
			if ( array_key_exists( $k, $in ) ) {
				$out[ $k ] = rest_sanitize_boolean( $in[ $k ] );
			}
		}
		if ( array_key_exists( 'brand_name', $in ) ) {
			$out['brand_name'] = substr( sanitize_text_field( (string) $in['brand_name'] ), 0, 60 );
		}
		if ( array_key_exists( 'report_footer', $in ) ) {
			$out['report_footer'] = substr( sanitize_text_field( (string) $in['report_footer'] ), 0, 200 );
		}
		if ( array_key_exists( 'brand_url', $in ) ) {
			$url = trim( (string) $in['brand_url'] );
			if ( '' !== $url && ! preg_match( '#^https?://#i', $url ) ) {
				return new \WP_Error( 'helix_agency_url', __( 'The brand link must start with http:// or https://.', 'helix' ), array( 'status' => 400 ) );
			}
			$out['brand_url'] = esc_url_raw( $url );
		}
		if ( array_key_exists( 'brand_logo_id', $in ) ) {
			$id = absint( $in['brand_logo_id'] );
			if ( $id && ! wp_attachment_is_image( $id ) ) {
				return new \WP_Error( 'helix_agency_logo', __( 'The logo must be an image from the media library.', 'helix' ), array( 'status' => 400 ) );
			}
			$out['brand_logo_id'] = $id;
		}
		if ( array_key_exists( 'brand_accent', $in ) ) {
			$raw = trim( (string) $in['brand_accent'] );
			if ( '' === $raw ) {
				$out['brand_accent'] = '';
			} else {
				$hex = sanitize_hex_color( $raw );
				if ( ! $hex ) {
					return new \WP_Error( 'helix_agency_accent', __( 'Use a hex colour such as #0F5E5A.', 'helix' ), array( 'status' => 400 ) );
				}
				$ratio = self::contrast( $hex, '#ffffff' );
				if ( $ratio < self::MIN_CONTRAST ) {
					return new \WP_Error(
						'helix_agency_accent_contrast',
						/* translators: %s: contrast ratio */
						sprintf( __( 'This colour has a %s:1 contrast ratio against white. Choose a darker shade (4.5:1 or more).', 'helix' ), number_format_i18n( $ratio, 2 ) ),
						array(
							'status' => 400,
							'code'   => 'agency.accent_contrast',
						)
					);
				}
				$out['brand_accent'] = strtolower( $hex );
			}
		}
		if ( array_key_exists( 'client_roles', $in ) ) {
			$roles = array();
			$known = wp_roles()->get_names();
			foreach ( (array) $in['client_roles'] as $role ) {
				$role = sanitize_key( (string) $role );
				if ( 'administrator' !== $role && isset( $known[ $role ] ) ) {
					$roles[] = $role;
				}
			}
			$out['client_roles'] = array_values( array_unique( $roles ) );
		}
		return $out;
	}

	/**
	 * Settings for the REST API (with derived values).
	 *
	 * @return array
	 */
	public static function to_api() {
		$s      = self::settings();
		$accent = sanitize_hex_color( (string) $s['brand_accent'] );
		$roles  = array();
		foreach ( wp_roles()->get_names() as $slug => $label ) {
			if ( 'administrator' === $slug ) {
				continue;
			}
			$roles[] = array(
				'value' => $slug,
				'label' => translate_user_role( $label ),
			);
		}
		$logo = '';
		if ( ! empty( $s['brand_logo_id'] ) && wp_attachment_is_image( (int) $s['brand_logo_id'] ) ) {
			$logo = (string) wp_get_attachment_image_url( (int) $s['brand_logo_id'], 'medium' );
		}
		return array(
			'settings' => array(
				'brand_enabled'         => (bool) $s['brand_enabled'],
				'brand_name'            => (string) $s['brand_name'],
				'brand_url'             => (string) $s['brand_url'],
				'brand_logo_id'         => (int) $s['brand_logo_id'],
				'brand_accent'          => (string) $s['brand_accent'],
				'hide_branding_reports' => (bool) $s['hide_branding_reports'],
				'hide_branding_ui'      => (bool) $s['hide_branding_ui'],
				'client_mode'           => (bool) $s['client_mode'],
				'client_roles'          => array_values( (array) $s['client_roles'] ),
				'report_footer'         => (string) $s['report_footer'],
				'show_helix_credit'     => ! empty( $s['show_helix_credit'] ),
			),
			'derived'  => array(
				'logo_url'        => $logo,
				'contrast_light'  => $accent ? round( self::contrast( $accent, '#ffffff' ), 2 ) : null,
				'contrast_dark'   => $accent ? round( self::contrast( $accent, self::DARK_SURFACE ), 2 ) : null,
				'min_contrast'    => self::MIN_CONTRAST,
				'roles'           => $roles,
				'client_page_url' => admin_url( 'admin.php?page=' . ClientMode::SLUG ),
				'wpcom'           => \Helix\Helpers\Http::is_wpcom(),
			),
		);
	}

	/**
	 * WCAG relative luminance contrast ratio.
	 *
	 * @param string $a Hex.
	 * @param string $b Hex.
	 * @return float
	 */
	public static function contrast( $a, $b ) {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		$hi = max( $la, $lb );
		$lo = min( $la, $lb );
		return ( $hi + 0.05 ) / ( $lo + 0.05 );
	}

	/**
	 * Relative luminance.
	 *
	 * @param string $hex Hex.
	 * @return float
	 */
	private static function luminance( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return 0.0;
		}
		$out = array();
		foreach ( array( 0, 2, 4 ) as $i ) {
			$c     = hexdec( substr( $hex, $i, 2 ) ) / 255;
			$out[] = $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		}
		return 0.2126 * $out[0] + 0.7152 * $out[1] + 0.0722 * $out[2];
	}
}
