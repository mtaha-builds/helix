<?php
/**
 * Static HTML page cache in wp-content/cache/helix/.
 *
 * @package Helix
 */

namespace Helix\Features\Speed;

use Helix\Core\Events;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/serve.php';

/**
 * Pages are stored for anonymous GET requests without a query string only. Logged-in users,
 * carts, comment authors, password-protected posts, searches, 404s and anything that sets a
 * cookie are never cached. The cache only runs when the owner switches it on, and never on
 * WordPress.com or a managed host with its own page cache.
 */
final class PageCache {

	/**
	 * Marker written in our drop-in.
	 */
	const DROPIN_MARK = 'Helix page cache drop-in';

	/**
	 * Option with purge / store stats.
	 */
	const STATS_OPTION = 'helix_speed_cache_stats';

	/**
	 * Query args that never change the page (tracking) and are ignored by the cache.
	 */
	const IGNORE_PARAMS = array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'fbclid', 'gclid', 'msclkid', 'dclid', 'mc_cid', 'mc_eid', '_ga', 'ref' );

	/**
	 * Served-or-stored decision for this request.
	 *
	 * @var bool|null
	 */
	private static $store = null;

	/**
	 * Cache root.
	 *
	 * @return string
	 */
	public static function dir() {
		return wp_normalize_path( WP_CONTENT_DIR . '/cache/helix' );
	}

	/**
	 * Whether the page cache should run on this site right now.
	 *
	 * @return bool
	 */
	public static function active() {
		if ( Opt::killed() || ! Opt::get( 'enabled' ) || ! Opt::get( 'cache_enabled' ) ) {
			return false;
		}
		$blocked = Opt::blocked();
		return ! isset( $blocked['cache_enabled'] );
	}

	/**
	 * Config shared with serve.php.
	 *
	 * @return array
	 */
	public static function config() {
		return array(
			'enabled'         => self::active(),
			'dir'             => self::dir(),
			'lifetime'        => max( 1, min( 168, (int) Opt::get( 'cache_lifetime' ) ) ) * HOUR_IN_SECONDS,
			'exclude_urls'    => Opt::lines( Opt::get( 'exclude_urls' ) ),
			'exclude_cookies' => Opt::lines( Opt::get( 'cache_exclude_cookies' ) ),
			'mobile'          => (bool) Opt::get( 'cache_mobile_separate' ),
			'ignore_params'   => self::IGNORE_PARAMS,
			'charset'         => get_option( 'blog_charset', 'UTF-8' ),
		);
	}

	/**
	 * Boot (inside plugins_loaded): serve a cached copy as early as the plugin can.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( ! self::active() || is_admin() ) {
			return;
		}
		helix_speed_serve( self::config() );
	}

	/**
	 * Whether this response should be stored (checked when the buffer starts and when it ends).
	 *
	 * @return bool
	 */
	public static function should_store() {
		if ( false === self::$store ) {
			return false;
		}
		if ( null === self::$store ) {
			// Never store the admin preview or Helix's own before/after measurements.
			self::$store = self::active()
				&& in_array( Opt::mode(), array( 'off', 'live' ), true )
				&& '' !== helix_speed_cache_file( self::config() );
			if ( self::$store && ( is_user_logged_in() || is_404() || is_search() || is_preview() || is_feed() || is_trackback() || ( is_singular() && post_password_required() ) ) ) {
				self::$store = false;
			}
			if ( self::$store && ( ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_checkout' ) && is_checkout() ) || ( function_exists( 'is_account_page' ) && is_account_page() ) ) ) {
				self::$store = false;
			}
		}
		if ( ! self::$store ) {
			return false;
		}
		// Late checks: status, cookies and no-cache headers set while rendering.
		if ( ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || ( function_exists( 'http_response_code' ) && 200 !== (int) http_response_code() && false !== http_response_code() ) ) {
			return false;
		}
		foreach ( headers_list() as $h ) {
			$l = strtolower( $h );
			if ( 0 === strpos( $l, 'set-cookie:' ) || ( 0 === strpos( $l, 'cache-control:' ) && preg_match( '/no-store|private|no-cache/', $l ) ) || ( 0 === strpos( $l, 'content-type:' ) && false === strpos( $l, 'text/html' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Store the page.
	 *
	 * @param string $html HTML.
	 * @return void
	 */
	public static function store( $html ) {
		$file = helix_speed_cache_file( self::config() );
		if ( '' === $file || false === stripos( $html, '</html>' ) ) {
			return;
		}
		$dir = dirname( $file );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return;
		}
		$tmp = $file . '.' . wp_generate_password( 6, false ) . '.tmp';
		$out = $html . "\n<!-- " . sprintf( 'Cached by Helix %s', gmdate( 'Y-m-d H:i:s' ) ) . ' UTC -->';
		if ( false !== @file_put_contents( $tmp, $out ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( ! @rename( $tmp, $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		if ( ! headers_sent() ) {
			header( 'X-Helix-Cache: MISS' );
		}
	}

	/**
	 * Delete every cached page (and minified copies when $assets).
	 *
	 * @param bool $preload Start a preload afterwards when that option is on.
	 * @return int Files removed.
	 */
	public static function purge_all( $preload = true ) {
		$n = self::rmtree( self::dir(), true );
		self::bump_stats( 'last_purge_all' );
		if ( $preload ) {
			self::maybe_preload();
		}
		return $n;
	}

	/**
	 * Delete the cached copies of one URL.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	public static function purge_url( $url ) {
		$p    = wp_parse_url( (string) $url );
		$host = isset( $p['host'] ) ? strtolower( $p['host'] ) . ( isset( $p['port'] ) ? '_' . (int) $p['port'] : '' ) : '';
		if ( '' === $host ) {
			return 0;
		}
		$path = isset( $p['path'] ) ? rawurldecode( $p['path'] ) : '/';
		if ( strlen( $path ) > 200 || ! preg_match( '#^[A-Za-z0-9/_\-.~%]*$#', $path ) || false !== strpos( $path, '..' ) ) {
			$path = '/_h/' . md5( $path );
		}
		$dir = self::dir() . '/' . $host . ( '' !== trim( $path, '/' ) ? '/' . trim( $path, '/' ) : '' );
		$n   = 0;
		foreach ( (array) glob( $dir . '/index-*.html' ) as $f ) {
			if ( is_string( $f ) && @unlink( $f ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Remove cached files under $dir (only files Helix writes: *.html, *.tmp, folders).
	 *
	 * @param string $dir      Dir.
	 * @param bool   $keep_root Keep the root folder and its config.
	 * @return int
	 */
	private static function rmtree( $dir, $keep_root = false ) {
		$root = self::dir();
		if ( ! is_dir( $dir ) || 0 !== strpos( wp_normalize_path( $dir ), $root ) ) {
			return 0;
		}
		$n = 0;
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' === $item || '..' === $item || ! is_string( $item ) ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				$n += self::rmtree( $path, false );
			} elseif ( preg_match( '/\.(html|tmp)$/', $item ) && ! ( 'index.html' === $item && $dir === $root ) ) {
				if ( @unlink( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
					++$n;
				}
			}
		}
		if ( ! $keep_root ) {
			@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		return $n;
	}

	/**
	 * Files and bytes in the cache (walk capped at 20 000 files).
	 *
	 * @return array
	 */
	public static function stats() {
		$files = 0;
		$bytes = 0;
		$dir   = self::dir();
		if ( is_dir( $dir ) ) {
			try {
				$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
				foreach ( $it as $f ) {
					if ( $f->isFile() && preg_match( '/^index-.*\.html$/', $f->getFilename() ) ) {
						++$files;
						$bytes += (int) $f->getSize();
						if ( $files >= 20000 ) {
							break;
						}
					}
				}
			} catch ( \Exception $e ) {
				unset( $e );
			}
		}
		$stats = get_option( self::STATS_OPTION, array() );
		return array_merge(
			is_array( $stats ) ? $stats : array(),
			array(
				'files' => $files,
				'bytes' => $bytes,
			)
		);
	}

	/**
	 * Record a timestamp in the stats option.
	 *
	 * @param string $key Key.
	 * @return void
	 */
	private static function bump_stats( $key ) {
		$stats         = get_option( self::STATS_OPTION, array() );
		$stats         = is_array( $stats ) ? $stats : array();
		$stats[ $key ] = gmdate( 'Y-m-d H:i:s' );
		update_option( self::STATS_OPTION, $stats, false );
	}

	/**
	 * Start a preload soon after a purge (debounced to once a minute).
	 *
	 * @return void
	 */
	private static function maybe_preload() {
		if ( ! self::active() || ! Opt::get( 'cache_preload' ) || get_transient( 'helix_speed_preload_debounce' ) ) {
			return;
		}
		set_transient( 'helix_speed_preload_debounce', 1, MINUTE_IN_SECONDS );
		Preloader::start( 'purge' );
	}

	/**
	 * Purge triggers (only hooked when the cache is on).
	 *
	 * @return void
	 */
	public static function purge_hooks() {
		if ( ! self::active() ) {
			return;
		}
		add_action( 'transition_post_status', array( __CLASS__, 'on_post_status' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'on_post' ) );
		add_action( 'comment_post', array( __CLASS__, 'on_comment' ) );
		add_action( 'edit_comment', array( __CLASS__, 'on_comment' ) );
		add_action( 'wp_set_comment_status', array( __CLASS__, 'on_comment' ) );
		foreach ( array( 'switch_theme', 'customize_save_after', 'wp_update_nav_menu', 'update_option_sidebars_widgets', 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'update_option_permalink_structure', 'update_option_blogname', 'update_option_blogdescription' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_global_change' ) );
		}
	}

	/**
	 * Post published / unpublished / updated.
	 *
	 * @param string   $new  New status.
	 * @param string   $old  Old status.
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	public static function on_post_status( $new, $old, $post ) {
		if ( 'publish' !== $new && 'publish' !== $old ) {
			return;
		}
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post ) || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		self::purge_for_post( $post );
	}

	/**
	 * Deleted post.
	 *
	 * @param int $post_id Id.
	 * @return void
	 */
	public static function on_post( $post_id ) {
		$post = get_post( $post_id );
		if ( $post ) {
			self::purge_for_post( $post );
		}
	}

	/**
	 * Comment changed.
	 *
	 * @param int $comment_id Id.
	 * @return void
	 */
	public static function on_comment( $comment_id ) {
		$c = get_comment( $comment_id );
		if ( $c && $c->comment_post_ID ) {
			self::on_post( (int) $c->comment_post_ID );
		}
	}

	/**
	 * Theme, menu, widget or plugin change: everything may look different.
	 *
	 * @return void
	 */
	public static function on_global_change() {
		self::purge_all();
	}

	/**
	 * Purge a post, the front page, the posts page, its archives and its terms.
	 *
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	private static function purge_for_post( $post ) {
		$urls = array( get_permalink( $post ), home_url( '/' ) );
		if ( get_option( 'page_for_posts' ) ) {
			$urls[] = get_permalink( (int) get_option( 'page_for_posts' ) );
		}
		$archive = get_post_type_archive_link( $post->post_type );
		if ( $archive ) {
			$urls[] = $archive;
		}
		$urls[] = get_author_posts_url( (int) $post->post_author );
		foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
			$terms = get_the_terms( $post, $tax );
			if ( is_array( $terms ) ) {
				foreach ( array_slice( $terms, 0, 20 ) as $t ) {
					$link = get_term_link( $t );
					if ( is_string( $link ) ) {
						$urls[] = $link;
					}
				}
			}
		}
		foreach ( array_unique( array_filter( $urls ) ) as $u ) {
			self::purge_url( $u );
		}
		self::bump_stats( 'last_purge' );
		self::maybe_preload();
	}

	/**
	 * Admin bar "Purge cache" item for managers (only while the cache is on).
	 *
	 * @param \WP_Admin_Bar $bar Bar.
	 * @return void
	 */
	public static function admin_bar( $bar ) {
		if ( ! self::active() || ! current_user_can( 'helix_manage' ) || ! is_admin_bar_showing() ) {
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'helix-speed-purge',
				'title' => esc_html__( 'Purge page cache', 'helix' ),
				'href'  => wp_nonce_url( admin_url( 'admin-post.php?action=helix_speed_purge' ), 'helix_speed_purge' ),
				'meta'  => array( 'title' => esc_attr__( 'Delete every page Helix has cached. Pages are cached again on their next visit.', 'helix' ) ),
			)
		);
	}

	/**
	 * admin-post handler for the admin bar link.
	 *
	 * @return void
	 */
	public static function admin_post_purge() {
		if ( ! current_user_can( 'helix_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to purge the cache.', 'helix' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'helix_speed_purge' );
		$n = self::purge_all();
		Events::emit( 'speed.purge', 'info', __( 'Page cache purged from the admin bar', 'helix' ), array( 'files' => $n ) );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=helix&p=/speed' ) );
		exit;
	}

	/**
	 * Config file read by the drop-in (JSON behind an exit line, so it is never executable data).
	 *
	 * @return string
	 */
	public static function config_file() {
		return self::dir() . '/config.php';
	}

	/**
	 * Write (or delete) the drop-in config to match the settings.
	 *
	 * @return void
	 */
	public static function write_config() {
		Opt::flush();
		if ( ! self::active() ) {
			self::delete_config();
			return;
		}
		if ( ! is_dir( self::dir() ) && ! wp_mkdir_p( self::dir() ) ) {
			return;
		}
		if ( ! file_exists( self::dir() . '/index.html' ) ) {
			@file_put_contents( self::dir() . '/index.html', '' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		@file_put_contents( self::config_file(), "<?php exit; ?>\n" . wp_json_encode( self::config() ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	}

	/**
	 * Delete the drop-in config (the drop-in then serves nothing).
	 *
	 * @return void
	 */
	public static function delete_config() {
		if ( file_exists( self::config_file() ) ) {
			@unlink( self::config_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	/**
	 * Drop-in path.
	 *
	 * @return string
	 */
	public static function dropin_file() {
		return WP_CONTENT_DIR . '/advanced-cache.php';
	}

	/**
	 * Whether wp-content/advanced-cache.php is ours.
	 *
	 * @return bool
	 */
	public static function dropin_is_ours() {
		$f = self::dropin_file();
		if ( ! is_readable( $f ) ) {
			return false;
		}
		$head = (string) file_get_contents( $f, false, null, 0, 400 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return false !== strpos( $head, self::DROPIN_MARK );
	}

	/**
	 * Drop-in state for the UI.
	 *
	 * @return array { state: none|ours|other, wp_cache, can_install, reason }
	 */
	public static function dropin_state() {
		$exists = file_exists( self::dropin_file() );
		$ours   = $exists && self::dropin_is_ours();
		$reason = '';
		if ( Http::is_wpcom() ) {
			$reason = __( 'WordPress.com does not allow page-cache drop-ins; its edge cache already serves pages.', 'helix' );
		} elseif ( $exists && ! $ours ) {
			$reason = __( 'Another plugin already installed wp-content/advanced-cache.php. Helix will not replace it.', 'helix' );
		} elseif ( ! wp_is_writable( WP_CONTENT_DIR ) ) {
			$reason = __( 'The wp-content folder is not writable by WordPress, so the drop-in cannot be installed here.', 'helix' );
		} elseif ( ! self::active() ) {
			$reason = __( 'Switch the page cache on first.', 'helix' );
		}
		return array(
			'state'       => $ours ? 'ours' : ( $exists ? 'other' : 'none' ),
			'wp_cache'    => defined( 'WP_CACHE' ) && WP_CACHE,
			'can_install' => '' === $reason && ! $ours,
			'reason'      => $reason,
			'snippet'     => "define( 'WP_CACHE', true );",
		);
	}

	/**
	 * Install the drop-in (explicit admin click only).
	 *
	 * @return true|\WP_Error
	 */
	public static function install_dropin() {
		$state = self::dropin_state();
		if ( 'ours' === $state['state'] ) {
			return true;
		}
		if ( ! $state['can_install'] ) {
			return new \WP_Error( 'helix_speed_dropin', $state['reason'], array( 'status' => 409 ) );
		}
		$serve = wp_normalize_path( __DIR__ . '/serve.php' );
		$code  = "<?php\n/**\n * " . self::DROPIN_MARK . ".\n * Installed by the Helix plugin. Switch the page cache off in Helix, or delete this file, to remove it.\n */\n"
			. "defined( 'ABSPATH' ) || exit;\n"
			. "if ( defined( 'HELIX_DISABLE_SPEED' ) && HELIX_DISABLE_SPEED ) {\n\treturn;\n}\n"
			. '$helix_speed_serve = ' . var_export( $serve, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			. "if ( is_readable( \$helix_speed_serve ) ) {\n\tinclude_once \$helix_speed_serve;\n\tif ( function_exists( 'helix_speed_serve_from_config' ) ) {\n\t\thelix_speed_serve_from_config( WP_CONTENT_DIR . '/cache/helix/config.php' );\n\t}\n}\n"
			. "unset( \$helix_speed_serve );\n";
		self::write_config();
		if ( false === @file_put_contents( self::dropin_file(), $code ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			return new \WP_Error( 'helix_speed_dropin', __( 'Could not write wp-content/advanced-cache.php.', 'helix' ), array( 'status' => 500 ) );
		}
		Events::emit( 'speed.dropin', 'info', __( 'Page cache drop-in installed', 'helix' ), array() );
		return true;
	}

	/**
	 * Remove the drop-in if it is ours.
	 *
	 * @return bool
	 */
	public static function remove_dropin() {
		if ( ! self::dropin_is_ours() ) {
			return false;
		}
		$ok = @unlink( self::dropin_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink
		if ( $ok ) {
			Events::emit( 'speed.dropin', 'info', __( 'Page cache drop-in removed', 'helix' ), array() );
		}
		return $ok;
	}
}
