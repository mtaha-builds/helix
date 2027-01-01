<?php
/**
 * Activity log: who changed what, stored in {prefix}hlx_su_activity.
 *
 * Privacy: user id + role only, a salted 12-character IP hash (never the raw IP or user agent),
 * failed logins aggregated per hashed source and hour, option values redacted.
 *
 * @package Helix
 */

namespace Helix\Features\SafeUpdates;

use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Hook listeners + queries.
 */
final class ActivityLog {

	/**
	 * Categories.
	 *
	 * @var string[]
	 */
	const CATEGORIES = array( 'auth', 'plugin', 'theme', 'core', 'user', 'option', 'content', 'helix' );

	/**
	 * Options whose changes are recorded.
	 *
	 * @var string[]
	 */
	const OPTIONS = array( 'siteurl', 'home', 'admin_email', 'users_can_register', 'default_role', 'permalink_structure', 'blogname', 'blog_public', 'WPLANG' );

	/**
	 * Post types never recorded.
	 *
	 * @var string[]
	 */
	const SKIP_TYPES = array( 'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_global_styles', 'custom_css', 'auto-draft' );

	/**
	 * Request-level dedupe.
	 *
	 * @var array
	 */
	private static $seen = array();

	/**
	 * Register listeners.
	 *
	 * @param array $settings Feature settings.
	 * @return void
	 */
	public static function boot( array $settings ) {
		if ( ! empty( $settings['log_logins'] ) ) {
			add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
			add_action( 'wp_login_failed', array( __CLASS__, 'on_login_failed' ), 10, 1 );
		}
		add_action( 'activated_plugin', array( __CLASS__, 'on_activated_plugin' ), 10, 2 );
		add_action( 'deactivated_plugin', array( __CLASS__, 'on_deactivated_plugin' ), 10, 2 );
		add_action( 'deleted_plugin', array( __CLASS__, 'on_deleted_plugin' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'on_upgrade' ), 30, 2 );
		add_action( 'switch_theme', array( __CLASS__, 'on_switch_theme' ), 10, 3 );
		add_action( 'deleted_theme', array( __CLASS__, 'on_deleted_theme' ), 10, 2 );
		add_action( '_core_updated_successfully', array( __CLASS__, 'on_core_updated' ), 10, 1 );
		add_action( 'user_register', array( __CLASS__, 'on_user_register' ), 10, 1 );
		add_action( 'delete_user', array( __CLASS__, 'on_delete_user' ), 10, 1 );
		add_action( 'set_user_role', array( __CLASS__, 'on_set_user_role' ), 10, 3 );
		foreach ( self::OPTIONS as $option ) {
			add_action( 'update_option_' . $option, array( __CLASS__, 'on_option' ), 10, 3 );
		}
		if ( ! empty( $settings['log_content'] ) ) {
			add_action( 'transition_post_status', array( __CLASS__, 'on_post_status' ), 10, 3 );
			add_action( 'before_delete_post', array( __CLASS__, 'on_delete_post' ), 10, 1 );
		}
		add_action( 'helix_event', array( __CLASS__, 'on_helix_event' ), 10, 1 );
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_su_activity';
	}

	/**
	 * Salted short hash of the request IP (never stored raw).
	 *
	 * @return string
	 */
	public static function ip_hash() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( '' === $ip ) {
			return '';
		}
		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) . 'helix-activity' ), 0, 12 );
	}

	/**
	 * Record one entry.
	 *
	 * @param string $category Category.
	 * @param string $action   Action (dotted).
	 * @param array  $args     severity, object_type, object_id, object_name, details, user_id.
	 * @return int Row id.
	 */
	public static function log( $category, $action, array $args = array() ) {
		global $wpdb;
		$category = in_array( $category, self::CATEGORIES, true ) ? $category : 'helix';
		$action   = substr( preg_replace( '/[^a-z0-9_.\-]/', '', strtolower( (string) $action ) ), 0, 60 );
		$key      = $action . '|' . ( isset( $args['object_id'] ) ? (string) $args['object_id'] : '' );
		if ( '' === $action || isset( self::$seen[ $key ] ) ) {
			return 0;
		}
		self::$seen[ $key ] = true;
		$user_id            = isset( $args['user_id'] ) ? (int) $args['user_id'] : get_current_user_id();
		$details            = isset( $args['details'] ) && is_array( $args['details'] ) ? $args['details'] : array();
		if ( class_exists( Redactor::class ) ) {
			$details = Redactor::redact( $details );
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ok = $wpdb->insert(
			self::table(),
			array(
				'created_at'  => $now,
				'updated_at'  => $now,
				'category'    => $category,
				'action'      => $action,
				'severity'    => isset( $args['severity'] ) ? (string) $args['severity'] : 'info',
				'user_id'     => $user_id,
				'user_role'   => self::role_of( $user_id ),
				'object_type' => substr( isset( $args['object_type'] ) ? (string) $args['object_type'] : $category, 0, 30 ),
				'object_id'   => substr( isset( $args['object_id'] ) ? (string) $args['object_id'] : '', 0, 190 ),
				'object_name' => substr( wp_strip_all_tags( isset( $args['object_name'] ) ? (string) $args['object_name'] : '' ), 0, 255 ),
				'details'     => wp_json_encode( $details ),
				'ip_hash'     => self::ip_hash(),
				'count'       => 1,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * First role of a user.
	 *
	 * @param int $user_id User id.
	 * @return string
	 */
	private static function role_of( $user_id ) {
		if ( $user_id <= 0 ) {
			return '';
		}
		$user = get_userdata( $user_id );
		return ( $user && ! empty( $user->roles ) ) ? (string) reset( $user->roles ) : '';
	}

	/* ---------------------------------------------------------------- listeners */

	/**
	 * Login.
	 *
	 * @param string   $login Login.
	 * @param \WP_User $user  User.
	 * @return void
	 */
	public static function on_login( $login, $user = null ) {
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		self::log(
			'auth',
			'auth.login',
			array(
				'user_id'     => (int) $user->ID,
				'object_type' => 'user',
				'object_id'   => (string) $user->ID,
				'object_name' => $user->display_name,
			)
		);
	}

	/**
	 * Failed login: one row per hashed source per hour, count incremented.
	 *
	 * @param string $username Username tried (never stored; only whether it matches a real account).
	 * @return void
	 */
	public static function on_login_failed( $username ) {
		global $wpdb;
		$table   = self::table();
		$hash    = self::ip_hash();
		$since   = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		$known   = ( '' !== (string) $username ) && ( username_exists( $username ) || email_exists( $username ) );
		$account = $known ? 'existing' : 'unknown';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE action = 'auth.failed' AND ip_hash = %s AND updated_at >= %s ORDER BY id DESC LIMIT 1", $hash, $since ) );
		if ( $id ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET count = count + 1, updated_at = %s, severity = IF(count >= 20, 'high', IF(count >= 5, 'medium', 'low')) WHERE id = %d", gmdate( 'Y-m-d H:i:s' ), $id ) );
			return;
		}
		// phpcs:enable
		self::log(
			'auth',
			'auth.failed',
			array(
				'severity'    => 'low',
				'user_id'     => 0,
				'object_type' => 'login',
				'object_id'   => $hash . '-' . time(),
				'object_name' => $known ? __( 'Failed login for an existing account', 'helix' ) : __( 'Failed login for an unknown username', 'helix' ),
				'details'     => array( 'account' => $account ),
			)
		);
	}

	/**
	 * Plugin name from file.
	 *
	 * @param string $file Plugin file.
	 * @return string
	 */
	private static function plugin_name( $file ) {
		$path = WP_PLUGIN_DIR . '/' . $file;
		if ( is_readable( $path ) && function_exists( 'get_plugin_data' ) ) {
			$data = get_plugin_data( $path, false, false );
			if ( ! empty( $data['Name'] ) ) {
				return (string) $data['Name'];
			}
		}
		return (string) $file;
	}

	/**
	 * Plugin version from file.
	 *
	 * @param string $file Plugin file.
	 * @return string
	 */
	private static function plugin_version( $file ) {
		$path = WP_PLUGIN_DIR . '/' . $file;
		if ( is_readable( $path ) && function_exists( 'get_plugin_data' ) ) {
			$data = get_plugin_data( $path, false, false );
			return isset( $data['Version'] ) ? (string) $data['Version'] : '';
		}
		return '';
	}

	/**
	 * Activated.
	 *
	 * @param string $file    Plugin.
	 * @param bool   $network Network wide.
	 * @return void
	 */
	public static function on_activated_plugin( $file, $network = false ) {
		self::log(
			'plugin',
			'plugin.activated',
			array(
				'severity' => 'low',
				'object_type' => 'plugin',
				'object_id' => $file,
				'object_name' => self::plugin_name( $file ),
				'details' => array(
					'version' => self::plugin_version( $file ),
					'network' => (bool) $network,
				),
			)
		);
	}

	/**
	 * Deactivated.
	 *
	 * @param string $file    Plugin.
	 * @param bool   $network Network wide.
	 * @return void
	 */
	public static function on_deactivated_plugin( $file, $network = false ) {
		self::log(
			'plugin',
			'plugin.deactivated',
			array(
				'severity' => 'low',
				'object_type' => 'plugin',
				'object_id' => $file,
				'object_name' => self::plugin_name( $file ),
				'details' => array(
					'version' => self::plugin_version( $file ),
					'network' => (bool) $network,
				),
			)
		);
	}

	/**
	 * Deleted.
	 *
	 * @param string $file    Plugin.
	 * @param bool   $deleted Success.
	 * @return void
	 */
	public static function on_deleted_plugin( $file, $deleted = true ) {
		if ( $deleted ) {
			self::log(
				'plugin',
				'plugin.deleted',
				array(
					'severity' => 'medium',
					'object_type' => 'plugin',
					'object_id' => $file,
					'object_name' => $file,
				)
			);
		}
	}

	/**
	 * Install / update of plugins, themes, core, translations.
	 *
	 * @param mixed $upgrader Upgrader.
	 * @param array $options  type, action, plugins|themes.
	 * @return void
	 */
	public static function on_upgrade( $upgrader, $options ) {
		$options = is_array( $options ) ? $options : array();
		$type    = isset( $options['type'] ) ? (string) $options['type'] : '';
		$action  = isset( $options['action'] ) ? (string) $options['action'] : '';
		if ( ! in_array( $type, array( 'plugin', 'theme', 'core' ), true ) || ! in_array( $action, array( 'install', 'update' ), true ) ) {
			return;
		}
		$verb = 'install' === $action ? 'installed' : 'updated';
		if ( 'core' === $type ) {
			return; // Logged by _core_updated_successfully with the version.
		}
		$items = array();
		if ( 'plugin' === $type ) {
			if ( ! empty( $options['plugins'] ) ) {
				$items = (array) $options['plugins'];
			} elseif ( ! empty( $options['plugin'] ) ) {
				$items = array( $options['plugin'] );
			} elseif ( 'install' === $action && is_object( $upgrader ) && method_exists( $upgrader, 'plugin_info' ) ) {
				$items = array_filter( array( $upgrader->plugin_info() ) );
			}
			foreach ( $items as $file ) {
				self::log(
					'plugin',
					'plugin.' . $verb,
					array(
						'severity' => 'low',
						'object_type' => 'plugin',
						'object_id' => (string) $file,
						'object_name' => self::plugin_name( (string) $file ),
						'details' => array( 'version' => self::plugin_version( (string) $file ) ),
					)
				);
			}
			return;
		}
		if ( ! empty( $options['themes'] ) ) {
			$items = (array) $options['themes'];
		} elseif ( ! empty( $options['theme'] ) ) {
			$items = array( $options['theme'] );
		} elseif ( 'install' === $action && is_object( $upgrader ) && method_exists( $upgrader, 'theme_info' ) ) {
			$theme = $upgrader->theme_info();
			$items = $theme ? array( $theme->get_stylesheet() ) : array();
		}
		foreach ( $items as $slug ) {
			$theme = wp_get_theme( (string) $slug );
			self::log(
				'theme',
				'theme.' . $verb,
				array(
					'severity' => 'low',
					'object_type' => 'theme',
					'object_id' => (string) $slug,
					'object_name' => $theme->exists() ? $theme->get( 'Name' ) : (string) $slug,
					'details' => array( 'version' => $theme->exists() ? (string) $theme->get( 'Version' ) : '' ),
				)
			);
		}
	}

	/**
	 * Theme switched.
	 *
	 * @param string    $name      New theme name.
	 * @param \WP_Theme $new_theme New theme.
	 * @param \WP_Theme $old_theme Old theme.
	 * @return void
	 */
	public static function on_switch_theme( $name, $new_theme = null, $old_theme = null ) {
		$old = $old_theme instanceof \WP_Theme ? $old_theme->get( 'Name' ) : '';
		self::log(
			'theme',
			'theme.switched',
			array(
				'severity' => 'medium',
				'object_type' => 'theme',
				'object_id' => $new_theme instanceof \WP_Theme ? $new_theme->get_stylesheet() : (string) $name,
				'object_name' => (string) $name,
				'details' => array( 'from' => (string) $old ),
			)
		);
	}

	/**
	 * Theme deleted.
	 *
	 * @param string $stylesheet Stylesheet.
	 * @param bool   $deleted    Success.
	 * @return void
	 */
	public static function on_deleted_theme( $stylesheet, $deleted = true ) {
		if ( $deleted ) {
			self::log(
				'theme',
				'theme.deleted',
				array(
					'severity' => 'medium',
					'object_type' => 'theme',
					'object_id' => (string) $stylesheet,
					'object_name' => (string) $stylesheet,
				)
			);
		}
	}

	/**
	 * Core updated.
	 *
	 * @param string $version New version.
	 * @return void
	 */
	public static function on_core_updated( $version ) {
		self::log(
			'core',
			'core.updated',
			array(
				'severity' => 'medium',
				'object_type' => 'core',
				'object_id' => 'wordpress',
				'object_name' => 'WordPress ' . $version,
				'details' => array( 'version' => (string) $version ),
			)
		);
	}

	/**
	 * User created.
	 *
	 * @param int $user_id User.
	 * @return void
	 */
	public static function on_user_register( $user_id ) {
		$user = get_userdata( $user_id );
		self::log(
			'user',
			'user.created',
			array(
				'severity' => 'low',
				'object_type' => 'user',
				'object_id' => (string) $user_id,
				'object_name' => $user ? $user->display_name : '',
				'details' => array( 'role' => $user && $user->roles ? (string) reset( $user->roles ) : '' ),
			)
		);
	}

	/**
	 * User deleted.
	 *
	 * @param int $user_id User.
	 * @return void
	 */
	public static function on_delete_user( $user_id ) {
		$user = get_userdata( $user_id );
		self::log(
			'user',
			'user.deleted',
			array(
				'severity' => 'medium',
				'object_type' => 'user',
				'object_id' => (string) $user_id,
				'object_name' => $user ? $user->display_name : '',
				'details' => array( 'role' => $user && $user->roles ? (string) reset( $user->roles ) : '' ),
			)
		);
	}

	/**
	 * Role changed.
	 *
	 * @param int    $user_id   User.
	 * @param string $role      New role.
	 * @param array  $old_roles Old roles.
	 * @return void
	 */
	public static function on_set_user_role( $user_id, $role, $old_roles = array() ) {
		$old_roles = (array) $old_roles;
		if ( ! $old_roles || in_array( $role, $old_roles, true ) ) {
			return; // New user (logged by user.created) or no change.
		}
		$user     = get_userdata( $user_id );
		$severity = 'administrator' === $role ? 'high' : 'medium';
		self::log(
			'user',
			'user.role_changed',
			array(
				'severity' => $severity,
				'object_type' => 'user',
				'object_id' => (string) $user_id,
				'object_name' => $user ? $user->display_name : '',
				'details' => array(
					'from' => implode( ', ', $old_roles ),
					'to' => (string) $role,
				),
			)
		);
	}

	/**
	 * Option changed.
	 *
	 * @param mixed  $old    Old value.
	 * @param mixed  $value  New value.
	 * @param string $option Option.
	 * @return void
	 */
	public static function on_option( $old, $value, $option = '' ) {
		if ( $old === $value ) {
			return;
		}
		$severity = in_array( $option, array( 'siteurl', 'home', 'users_can_register', 'default_role' ), true ) ? 'high' : 'medium';
		if ( 'default_role' === $option && 'subscriber' === $value ) {
			$severity = 'low';
		}
		$fmt = static function ( $v ) use ( $option ) {
			$v = is_scalar( $v ) ? (string) $v : wp_json_encode( $v );
			if ( 'admin_email' === $option && class_exists( Redactor::class ) ) {
				$v = Redactor::mask_email( $v );
			}
			return substr( $v, 0, 200 );
		};
		self::log(
			'option',
			'option.changed',
			array(
				'severity' => $severity,
				'object_type' => 'option',
				'object_id' => $option . '-' . microtime( true ),
				'object_name' => (string) $option,
				'details' => array(
					'option' => (string) $option,
					'from' => $fmt( $old ),
					'to' => $fmt( $value ),
				),
			)
		);
	}

	/**
	 * Post published / trashed.
	 *
	 * @param string   $new  New status.
	 * @param string   $old  Old status.
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	public static function on_post_status( $new, $old, $post ) {
		if ( ! $post instanceof \WP_Post || $new === $old || in_array( $post->post_type, self::SKIP_TYPES, true ) || wp_is_post_revision( $post ) ) {
			return;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ( ! $type->public && ! $type->show_ui ) ) {
			return;
		}
		$action = '';
		if ( 'publish' === $new ) {
			$action = 'content.published';
		} elseif ( 'trash' === $new ) {
			$action = 'content.trashed';
		} elseif ( 'publish' === $old ) {
			$action = 'content.unpublished';
		}
		if ( '' === $action ) {
			return;
		}
		self::log(
			'content',
			$action,
			array(
				'object_type' => $post->post_type,
				'object_id' => (string) $post->ID,
				'object_name' => '' !== $post->post_title ? $post->post_title : __( '(no title)', 'helix' ),
				'details' => array(
					'from' => (string) $old,
					'to' => (string) $new,
					'post_type' => $post->post_type,
				),
			)
		);
	}

	/**
	 * Post deleted permanently.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function on_delete_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || in_array( $post->post_type, self::SKIP_TYPES, true ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ( ! $type->public && ! $type->show_ui ) ) {
			return;
		}
		self::log(
			'content',
			'content.deleted',
			array(
				'severity' => 'low',
				'object_type' => $post->post_type,
				'object_id' => (string) $post->ID,
				'object_name' => '' !== $post->post_title ? $post->post_title : __( '(no title)', 'helix' ),
				'details' => array( 'post_type' => $post->post_type ),
			)
		);
	}

	/**
	 * Helix's own changes (settings, features, maintenance, updates) appear in the log too.
	 *
	 * @param array $event Event.
	 * @return void
	 */
	public static function on_helix_event( $event ) {
		if ( ! is_array( $event ) || empty( $event['type'] ) ) {
			return;
		}
		$type = (string) $event['type'];
		if ( ! preg_match( '/^(settings\.updated|feature\.toggled|maintenance\.|cleanup\.|hardening\.)/', $type ) ) {
			return;
		}
		self::log(
			'helix',
			'helix.' . $type,
			array(
				'severity' => isset( $event['severity'] ) ? (string) $event['severity'] : 'info',
				'object_type' => 'helix',
				'object_id' => $type . '-' . ( isset( $event['id'] ) ? (int) $event['id'] : 0 ),
				'object_name' => isset( $event['title'] ) ? (string) $event['title'] : $type,
			)
		);
	}

	/* ---------------------------------------------------------------- queries */

	/**
	 * Build WHERE from filters.
	 *
	 * @param array $args category (csv), severity (csv), user, q, since, until.
	 * @return array [ sql, params ]
	 */
	private static function where( array $args ) {
		global $wpdb;
		$where  = array( '1=1' );
		$params = array();
		foreach ( array( 'category', 'severity' ) as $key ) {
			if ( empty( $args[ $key ] ) ) {
				continue;
			}
			$vals = array_values( array_filter( array_map( 'sanitize_key', explode( ',', (string) $args[ $key ] ) ) ) );
			if ( $vals ) {
				$where[] = $key . ' IN (' . implode( ',', array_fill( 0, count( $vals ), '%s' ) ) . ')';
				$params  = array_merge( $params, $vals );
			}
		}
		if ( ! empty( $args['user'] ) ) {
			$where[]  = 'user_id = %d';
			$params[] = (int) $args['user'];
		}
		if ( ! empty( $args['q'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['q'] ) . '%';
			$where[]  = '(object_name LIKE %s OR action LIKE %s OR object_id LIKE %s OR details LIKE %s)';
			$params   = array_merge( $params, array( $like, $like, $like, $like ) );
		}
		if ( ! empty( $args['since'] ) ) {
			$where[]  = 'created_at >= %s';
			$params[] = gmdate( 'Y-m-d H:i:s', strtotime( (string) $args['since'] ) );
		}
		if ( ! empty( $args['until'] ) ) {
			$where[]  = 'created_at <= %s';
			$params[] = gmdate( 'Y-m-d H:i:s', strtotime( (string) $args['until'] ) );
		}
		return array( implode( ' AND ', $where ), $params );
	}

	/**
	 * List entries (newest first).
	 *
	 * @param array $args Filters + page, per_page, order.
	 * @return array items, total.
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$table           = self::table();
		$per_page        = isset( $args['per_page'] ) ? max( 1, min( 200, (int) $args['per_page'] ) ) : 50;
		$page            = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$order           = ( isset( $args['order'] ) && 'asc' === strtolower( (string) $args['order'] ) ) ? 'ASC' : 'DESC';
		list( $w, $p )   = self::where( $args );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$w}";
		$total     = (int) ( $p ? $wpdb->get_var( $wpdb->prepare( $count_sql, $p ) ) : $wpdb->get_var( $count_sql ) );
		$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$w} ORDER BY created_at {$order}, id {$order} LIMIT %d OFFSET %d", array_merge( $p, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A );
		// phpcs:enable
		return array(
			'items' => array_map( array( __CLASS__, 'shape' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Entries in a time window (for the timeline / "what changed before").
	 *
	 * @param string $since Y-m-d H:i:s UTC.
	 * @param string $until Y-m-d H:i:s UTC.
	 * @param int    $limit Limit.
	 * @return array
	 */
	public static function between( $since, $until, $limit = 200 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE created_at >= %s AND created_at <= %s ORDER BY created_at DESC, id DESC LIMIT %d", $since, $until, (int) $limit ), ARRAY_A );
		return array_map( array( __CLASS__, 'shape' ), (array) $rows );
	}

	/**
	 * One row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ), ARRAY_A );
		return $row ? self::shape( $row ) : null;
	}

	/**
	 * Facet counts (category, users) for filters, over the retention window.
	 *
	 * @return array
	 */
	public static function facets() {
		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$cats  = $wpdb->get_results( "SELECT category, COUNT(*) AS n FROM {$table} GROUP BY category", ARRAY_A );
		$users = $wpdb->get_results( "SELECT user_id, COUNT(*) AS n FROM {$table} WHERE user_id > 0 GROUP BY user_id ORDER BY n DESC LIMIT 50", ARRAY_A );
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		// phpcs:enable
		$out = array(
			'categories' => array(),
			'users'      => array(),
			'total'      => $total,
		);
		foreach ( (array) $cats as $c ) {
			$out['categories'][ $c['category'] ] = (int) $c['n'];
		}
		foreach ( (array) $users as $u ) {
			$user           = get_userdata( (int) $u['user_id'] );
			$out['users'][] = array(
				'id'    => (int) $u['user_id'],
				'name'  => $user ? $user->display_name : sprintf( /* translators: %d user id */ __( 'Deleted user #%d', 'helix' ), (int) $u['user_id'] ),
				'count' => (int) $u['n'],
			);
		}
		return $out;
	}

	/**
	 * API shape.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function shape( $row ) {
		static $names = array();
		$uid = (int) $row['user_id'];
		if ( $uid && ! isset( $names[ $uid ] ) ) {
			$user          = get_userdata( $uid );
			$names[ $uid ] = $user ? $user->display_name : sprintf( /* translators: %d user id */ __( 'Deleted user #%d', 'helix' ), $uid );
		}
		$details = json_decode( (string) $row['details'], true );
		return array(
			'id'          => (int) $row['id'],
			'created_at'  => mysql2date( 'c', $row['created_at'] . '+00:00', false ),
			'updated_at'  => mysql2date( 'c', $row['updated_at'] . '+00:00', false ),
			'category'    => (string) $row['category'],
			'action'      => (string) $row['action'],
			'severity'    => (string) $row['severity'],
			'user_id'     => $uid,
			'user_name'   => $uid ? $names[ $uid ] : '',
			'user_role'   => (string) $row['user_role'],
			'object_type' => (string) $row['object_type'],
			'object_id'   => (string) $row['object_id'],
			'object_name' => (string) $row['object_name'],
			'details'     => is_array( $details ) ? $details : array(),
			'source'      => (string) $row['ip_hash'],
			'count'       => (int) $row['count'],
		);
	}

	/**
	 * CSV of the filtered log (max 10,000 rows).
	 *
	 * @param array $args Filters.
	 * @return string
	 */
	public static function csv( array $args ) {
		$out  = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$cols = array( 'id', 'time_utc', 'category', 'action', 'severity', 'user_id', 'user', 'role', 'object_type', 'object_id', 'object', 'count', 'source_hash', 'details' );
		fputcsv( $out, $cols );
		$page = 1;
		$done = 0;
		do {
			$res = self::query(
				array_merge(
					$args,
					array(
						'page' => $page,
						'per_page' => 200,
					)
				)
			);
			foreach ( $res['items'] as $r ) {
				$line = array( $r['id'], gmdate( 'Y-m-d H:i:s', strtotime( $r['created_at'] ) ), $r['category'], $r['action'], $r['severity'], $r['user_id'], $r['user_name'], $r['user_role'], $r['object_type'], $r['object_id'], $r['object_name'], $r['count'], $r['source'], wp_json_encode( $r['details'] ) );
				// Neutralise spreadsheet formulas.
				foreach ( $line as $i => $v ) {
					$v = (string) $v;
					if ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@' ), true ) && ! is_numeric( $v ) ) {
						$line[ $i ] = "'" . $v;
					}
				}
				fputcsv( $out, $line );
				++$done;
			}
			++$page;
		} while ( count( $res['items'] ) === 200 && $done < 10000 );
		rewind( $out );
		$csv = stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return (string) $csv;
	}

	/**
	 * Delete entries older than N days.
	 *
	 * @param int $days Days.
	 * @return int Rows deleted.
	 */
	public static function purge( $days ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT 5000", gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS ) ) );
	}
}
