<?php
/**
 * Admin menu and pages.
 *
 * @package Helix
 */

namespace Helix\Admin;

use Helix\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Helix menu, renders the React root and cleans our screens.
 */
class Admin {

	/**
	 * Top-level menu slug.
	 */
	const MENU_SLUG = 'helix';

	/**
	 * Hook suffixes of our pages => page key.
	 *
	 * @var array
	 */
	private static $hooks = array();

	/**
	 * Assets handler.
	 *
	 * @var Assets
	 */
	private $assets;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->assets = new Assets();
	}

	/**
	 * Pages: key => [ menu slug, translated menu title ].
	 *
	 * @return array
	 */
	public static function pages() {
		return array(
			'dashboard'   => array( 'helix', __( 'Overview', 'helix' ) ),
			'scan'        => array( 'helix-scan', __( 'Run diagnostics', 'helix' ) ),
			'issues'      => array( 'helix-issues', __( 'Issues', 'helix' ) ),
			'security'    => array( 'helix-security', __( 'Security', 'helix' ) ),
			'performance' => array( 'helix-performance', __( 'Performance', 'helix' ) ),
			'database'    => array( 'helix-database', __( 'Database', 'helix' ) ),
			'snapshots'   => array( 'helix-snapshots', __( 'Snapshots', 'helix' ) ),
			'reports'     => array( 'helix-reports', __( 'Reports', 'helix' ) ),
			'monitoring'  => array( 'helix-monitoring', __( 'Monitoring', 'helix' ) ),
			'settings'    => array( 'helix-settings', __( 'Settings', 'helix' ) ),
		);
	}

	/**
	 * Page URLs keyed by menu slug.
	 *
	 * @return array
	 */
	public static function page_urls() {
		$out = array();
		foreach ( self::pages() as $page ) {
			$out[ $page[0] ] = admin_url( 'admin.php?page=' . $page[0] );
		}
		return $out;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this->assets, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		add_action( 'in_admin_header', array( $this, 'suppress_foreign_notices' ), 1000 );
		add_filter( 'plugin_action_links_' . plugin_basename( HELIX_FILE ), array( $this, 'action_links' ) );
		add_filter( 'admin_footer_text', array( $this, 'footer_text' ), 100 );
	}

	/**
	 * Register the menu and submenus.
	 *
	 * @return void
	 */
	public function menu() {
		$render = array( $this, 'render' );
		$hook   = add_menu_page(
			__( 'Helix', 'helix' ),
			__( 'Helix', 'helix' ),
			Capabilities::CAP,
			self::MENU_SLUG,
			$render,
			'dashicons-heart',
			// Placed just below Tools and just above Settings so the plugin
			// integrates into the existing WordPress admin hierarchy instead of
			// competing with Posts / Media / Pages.
			76.1
		);
		if ( $hook ) {
			self::$hooks[ $hook ] = 'dashboard';
		}
		foreach ( self::pages() as $key => $page ) {
			$sub = add_submenu_page(
				self::MENU_SLUG,
				/* translators: %s: page title */
				sprintf( __( '%s ‹ Helix', 'helix' ), $page[1] ),
				$page[1],
				Capabilities::CAP,
				$page[0],
				$render
			);
			if ( $sub ) {
				self::$hooks[ $sub ] = $key;
			}
		}
	}

	/**
	 * Current page key from the request, or '' when not ours.
	 *
	 * @return string
	 */
	public static function current_page() {
		if ( function_exists( 'get_current_screen' ) ) {
			$screen = get_current_screen();
			if ( $screen && isset( self::$hooks[ $screen->id ] ) ) {
				return self::$hooks[ $screen->id ];
			}
			if ( $screen && isset( self::$hooks[ $screen->base ] ) ) {
				return self::$hooks[ $screen->base ];
			}
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		foreach ( self::pages() as $key => $def ) {
			if ( $def[0] === $page ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * Hook suffix => page key.
	 *
	 * @return array
	 */
	public static function hooks() {
		return self::$hooks;
	}

	/**
	 * Whether a hook suffix is one of ours.
	 *
	 * @param string $hook_suffix Hook suffix.
	 * @return string Page key or ''.
	 */
	public static function page_for_hook( $hook_suffix ) {
		return isset( self::$hooks[ $hook_suffix ] ) ? self::$hooks[ $hook_suffix ] : '';
	}

	/**
	 * Render a page.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! Capabilities::can() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'helix' ), 403 );
		}
		$page = self::current_page();
		$page = '' === $page ? 'dashboard' : $page;
		echo '<div class="wrap hlx-wrap">';
		// The page heading lives in the app; keep a screen-reader heading for the admin notices anchor.
		echo '<h1 class="screen-reader-text">' . esc_html( $this->page_title( $page ) ) . '</h1>';
		if ( ! Assets::build_exists() ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Helix interface not built.', 'helix' ) . '</strong> ';
			echo esc_html__( 'The compiled files in build/ are missing. Run "npm install" and "npm run build" in the plugin folder, then reload this page.', 'helix' );
			echo '</p></div>';
		}
		printf(
			'<div id="helix-root" class="hlx-root" data-page="%s"><noscript><p>%s</p></noscript></div>',
			esc_attr( $page ),
			esc_html__( 'Helix needs JavaScript enabled in your browser.', 'helix' )
		);
		echo '</div>';
	}

	/**
	 * Translated title of a page key.
	 *
	 * @param string $page Page key.
	 * @return string
	 */
	private function page_title( $page ) {
		$pages = self::pages();
		return isset( $pages[ $page ] ) ? $pages[ $page ][1] : __( 'Helix', 'helix' );
	}

	/**
	 * Body classes on our screens.
	 *
	 * @param string $classes Classes.
	 * @return string
	 */
	public function body_class( $classes ) {
		$page = self::current_page();
		if ( '' !== $page ) {
			$classes .= ' helix-admin hlx-page-' . sanitize_html_class( $page );
		}
		return $classes;
	}

	/**
	 * Remove other plugins' admin notices on our screens only.
	 *
	 * Runs late on in_admin_header, right before admin notices are printed.
	 *
	 * @return void
	 */
	public function suppress_foreign_notices() {
		if ( '' === self::current_page() ) {
			return;
		}
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );
		remove_all_actions( 'network_admin_notices' );
		remove_all_actions( 'user_admin_notices' );
	}

	/**
	 * "Settings" link on the plugins screen.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		if ( ! current_user_can( Capabilities::CAP ) ) {
			return $links;
		}
		$settings  = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=helix-settings' ) ),
			esc_html__( 'Settings', 'helix' )
		);
		$dashboard = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=helix' ) ),
			esc_html__( 'Overview', 'helix' )
		);
		array_unshift( $links, $settings, $dashboard );
		return $links;
	}

	/**
	 * Footer text on our screens.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public function footer_text( $text ) {
		if ( '' === self::current_page() ) {
			return $text;
		}
		/* translators: %s: version */
		return esc_html( sprintf( __( 'Helix %s — read-only diagnostics. Findings are indicators to review, not guarantees.', 'helix' ), HELIX_VERSION ) );
	}
}
