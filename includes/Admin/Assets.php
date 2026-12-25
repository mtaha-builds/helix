<?php
/**
 * Admin assets.
 *
 * @package Helix
 */

namespace Helix\Admin;

use Helix\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues build/index.js + CSS on Helix screens only.
 */
class Assets {

	/**
	 * Script/style handle.
	 */
	const HANDLE = 'helix-app';

	/**
	 * Whether the compiled bundle exists.
	 *
	 * @return bool
	 */
	public static function build_exists() {
		return is_readable( HELIX_DIR . 'build/index.js' );
	}

	/**
	 * Enqueue on our screens.
	 *
	 * @param string $hook_suffix Hook suffix.
	 * @return void
	 */
	public function enqueue( $hook_suffix ) {
		$page = Admin::page_for_hook( (string) $hook_suffix );
		if ( '' === $page ) {
			$page = Admin::current_page();
		}
		if ( '' === $page ) {
			return;
		}

		if ( ! self::build_exists() ) {
			return;
		}

		$asset_file = HELIX_DIR . 'build/index.asset.php';
		$asset      = is_readable( $asset_file ) ? include $asset_file : array();
		$deps       = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array( 'wp-element', 'wp-api-fetch', 'wp-i18n', 'wp-url' );
		$version    = isset( $asset['version'] ) ? (string) $asset['version'] : (string) filemtime( HELIX_DIR . 'build/index.js' );

		wp_register_script( self::HANDLE, HELIX_URL . 'build/index.js', $deps, $version, true );

		$style_deps = array();
		foreach ( array( 'index.css', 'style-index.css' ) as $css ) {
			if ( is_readable( HELIX_DIR . 'build/' . $css ) ) {
				$handle = 'index.css' === $css ? self::HANDLE : self::HANDLE . '-style';
				wp_enqueue_style( $handle, HELIX_URL . 'build/' . $css, $style_deps, $version );
				if ( is_readable( HELIX_DIR . 'build/' . str_replace( '.css', '-rtl.css', $css ) ) ) {
					wp_style_add_data( $handle, 'rtl', 'replace' );
				}
				$style_deps = array( $handle );
			}
		}

		wp_add_inline_script( self::HANDLE, 'window.helixData = ' . wp_json_encode( self::data( $page ) ) . ';', 'before' );
		wp_set_script_translations( self::HANDLE, 'helix', HELIX_DIR . 'languages' );
		wp_enqueue_script( self::HANDLE );
	}

	/**
	 * Inline boot data.
	 *
	 * @param string $page Page key.
	 * @return array
	 */
	public static function data( $page ) {
		$user     = wp_get_current_user();
		$features = array();
		foreach ( \Helix\Features\FeatureRegistry::describe() as $f ) {
			$features[] = array(
				'id'      => $f['id'],
				'title'   => $f['title'],
				'tier'    => $f['tier'],
				'enabled' => $f['enabled'],
			);
		}
		/**
		 * Filters white-label data passed to the app ({ enabled, name, logo, accent }).
		 *
		 * @param array $white_label White label.
		 */
		$white_label = (array) apply_filters(
			'helix_white_label',
			array(
				'enabled' => false,
				'name'    => 'Helix',
				'logo'    => '',
				'accent'  => '',
			)
		);
		return array(
			'buildUrl'      => HELIX_URL . 'build/',
			'siteName'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'siteUrl'       => home_url( '/' ),
			'user'          => array(
				'id'     => (int) $user->ID,
				'name'   => (string) $user->display_name,
				'avatar' => (string) get_avatar_url( $user->ID, array( 'size' => 64 ) ),
			),
			'appearance'    => (string) Settings::get( 'appearance' ),
			'features'      => $features,
			'whiteLabel'    => $white_label,
			'host'          => array(
				'wpcom' => \Helix\Helpers\Http::is_wpcom(),
				'local' => \Helix\Helpers\Http::is_local(),
			),
			'pillars'       => \Helix\Diagnostics\Pillars::labels(),
			'restNamespace' => 'helix/v1',
			'restUrl'       => esc_url_raw( rest_url() ),
			'nonce'         => wp_create_nonce( 'wp_rest' ),
			'page'          => $page,
			'adminUrl'      => admin_url(),
			'pages'         => Admin::page_urls(),
			'version'       => HELIX_VERSION,
			'site'          => array(
				'name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'url'  => home_url( '/' ),
			),
			'settings'      => array(
				'capture_js_errors' => (bool) Settings::get( 'capture_js_errors' ),
			),
			'locale'        => str_replace( '_', '-', determine_locale() ),
			'userId'        => get_current_user_id(),
		);
	}
}
