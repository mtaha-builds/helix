<?php
/**
 * Team roles and the permission matrix.
 *
 * @package Helix
 */

namespace Helix\Features\Teams;

defined( 'ABSPATH' ) || exit;

/**
 * Central access helper:
 *
 *     Access::can( 'links', 'run' );                 // current user
 *     Access::can( 'billing', 'billing', $user_id );
 *     apply_filters( 'helix_can', null, $area, $action, $user_id ); // for code that must not depend on Teams
 *
 * When team roles are off (the default), when HELIX_DISABLE_TEAMS is true, or when the feature
 * is disabled, everything falls back to the helix_manage capability, so nothing changes.
 * The Owner always has every permission and cannot be demoted or removed, so the site owner can
 * never lock themselves out.
 */
final class Access {

	/**
	 * Option holding the matrix.
	 */
	const OPTION_MATRIX = 'helix_teams_matrix';

	/**
	 * Option holding the owner user id.
	 */
	const OPTION_OWNER = 'helix_teams_owner';

	/**
	 * Roles in order of power.
	 */
	const ROLES = array( 'owner', 'administrator', 'developer', 'analyst', 'client' );

	/**
	 * Actions.
	 */
	const ACTIONS = array( 'view', 'run', 'configure', 'fix', 'billing' );

	/**
	 * Special areas owned by this feature.
	 */
	const OWN_AREAS = array( 'billing', 'portal', 'team' );

	/**
	 * Core areas (first REST path segment => area).
	 */
	const CORE_AREAS = array( 'overview', 'issues', 'scans', 'monitoring', 'errors', 'reports', 'snapshots', 'tools', 'settings' );

	/**
	 * Route segments that belong to every signed-in Helix user (their own data).
	 */
	const PERSONAL = array( 'me', 'notifications', 'knowledge' );

	/**
	 * Feature instance.
	 *
	 * @var Feature|null
	 */
	private static $feature = null;

	/**
	 * Hooks (called from Feature::register()).
	 *
	 * @param Feature $feature Feature.
	 * @return void
	 */
	public static function boot( $feature ) {
		self::$feature = $feature;
		add_filter( 'helix_can', array( __CLASS__, 'filter_can' ), 10, 4 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'guard' ), 10, 3 );
		add_filter( 'map_meta_cap', array( __CLASS__, 'map_meta_cap' ), 20, 4 );
	}

	/**
	 * Whether role enforcement is active.
	 *
	 * @return bool
	 */
	public static function active() {
		if ( defined( 'HELIX_DISABLE_TEAMS' ) && HELIX_DISABLE_TEAMS ) {
			return false;
		}
		return (bool) Repo::setting( 'roles_enabled', false ) && Repo::ready();
	}

	/**
	 * Labels.
	 *
	 * @return array
	 */
	public static function role_labels() {
		return array(
			'owner'         => __( 'Owner', 'helix' ),
			'administrator' => __( 'Administrator', 'helix' ),
			'developer'     => __( 'Developer', 'helix' ),
			'analyst'       => __( 'Analyst (read-only)', 'helix' ),
			'client'        => __( 'Client', 'helix' ),
		);
	}

	/**
	 * Role descriptions.
	 *
	 * @return array
	 */
	public static function role_descriptions() {
		return array(
			'owner'         => __( 'Everything, always. Only one person can be the Owner; this role can not be restricted.', 'helix' ),
			'administrator' => __( 'Everything by default, including team and billing. Can not change the Owner.', 'helix' ),
			'developer'     => __( 'Runs scans, changes settings and applies fixes. No billing.', 'helix' ),
			'analyst'       => __( 'Reads every report and finding. Can not change anything.', 'helix' ),
			'client'        => __( 'Sees the overview and client reports only.', 'helix' ),
		);
	}

	/**
	 * Action labels.
	 *
	 * @return array
	 */
	public static function action_labels() {
		return array(
			'view'      => __( 'View', 'helix' ),
			'run'       => __( 'Run scans', 'helix' ),
			'configure' => __( 'Change settings', 'helix' ),
			'fix'       => __( 'Apply fixes', 'helix' ),
			'billing'   => __( 'Manage billing', 'helix' ),
		);
	}

	/**
	 * Areas with labels: core areas, every installed feature and this feature's own areas.
	 *
	 * @return array area => label
	 */
	public static function areas() {
		$areas = array(
			'overview'   => __( 'Overview and score', 'helix' ),
			'issues'     => __( 'Issues', 'helix' ),
			'scans'      => __( 'Scans and jobs', 'helix' ),
			'monitoring' => __( 'Monitoring', 'helix' ),
			'errors'     => __( 'Error log', 'helix' ),
			'reports'    => __( 'Reports', 'helix' ),
			'snapshots'  => __( 'Snapshots', 'helix' ),
			'tools'      => __( 'Tools', 'helix' ),
			'settings'   => __( 'Helix settings and features', 'helix' ),
		);
		if ( class_exists( '\Helix\Features\FeatureRegistry' ) ) {
			foreach ( \Helix\Features\FeatureRegistry::all() as $f ) {
				$id = sanitize_key( $f->id() );
				if ( 'teams' !== $id && ! isset( $areas[ $id ] ) ) {
					$areas[ $id ] = wp_strip_all_tags( (string) $f->title() );
				}
			}
		}
		$areas['billing'] = __( 'Client billing', 'helix' );
		$areas['portal']  = __( 'Client portal', 'helix' );
		$areas['team']    = __( 'Team and permissions', 'helix' );
		/**
		 * Filters the permission areas shown in the matrix.
		 *
		 * @param array $areas area => label.
		 */
		return (array) apply_filters( 'helix_teams_areas', $areas );
	}

	/**
	 * Default matrix. '*' is the row used for any area without its own row.
	 *
	 * @return array role => area => action => bool
	 */
	public static function default_matrix() {
		$all  = array_fill_keys( self::ACTIONS, true );
		$none = array_fill_keys( self::ACTIONS, false );
		$view = array_merge( $none, array( 'view' => true ) );
		$dev  = array_merge( $all, array( 'billing' => false ) );
		return array(
			'administrator' => array( '*' => $all ),
			'developer'     => array(
				'*'       => $dev,
				'billing' => $none,
				'portal'  => $view,
				'team'    => $view,
			),
			'analyst'       => array(
				'*'       => $view,
				'billing' => $none,
				'portal'  => $none,
				'team'    => $none,
			),
			'client'        => array(
				'*'           => $none,
				'overview'    => $view,
				'reports'     => $view,
				'site-rating' => $view,
				'agency'      => $view,
			),
		);
	}

	/**
	 * Clean an incoming matrix: known roles (never owner), safe area keys, known actions, bools.
	 *
	 * @param mixed $in Input.
	 * @return array
	 */
	public static function normalize( $in ) {
		$out  = array();
		$base = self::default_matrix();
		$in   = is_array( $in ) ? $in : array();
		foreach ( self::ROLES as $role ) {
			if ( 'owner' === $role ) {
				continue;
			}
			$rows = isset( $in[ $role ] ) && is_array( $in[ $role ] ) ? $in[ $role ] : $base[ $role ];
			if ( ! isset( $rows['*'] ) ) {
				$rows['*'] = $base[ $role ]['*'];
			}
			foreach ( $rows as $area => $acts ) {
				$area = '*' === $area ? '*' : substr( preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $area ) ), 0, 40 );
				if ( '' === $area || ! is_array( $acts ) ) {
					continue;
				}
				foreach ( self::ACTIONS as $a ) {
					$out[ $role ][ $area ][ $a ] = ! empty( $acts[ $a ] );
				}
			}
		}
		return $out;
	}

	/**
	 * Pure lookup in a matrix.
	 *
	 * @param array  $matrix Matrix.
	 * @param string $role   Role.
	 * @param string $area   Area.
	 * @param string $action Action.
	 * @return bool
	 */
	public static function resolve( array $matrix, $role, $area, $action ) {
		if ( 'owner' === $role ) {
			return true;
		}
		if ( ! in_array( $action, self::ACTIONS, true ) || ! isset( $matrix[ $role ] ) ) {
			return false;
		}
		$rows = $matrix[ $role ];
		$row  = isset( $rows[ $area ] ) ? $rows[ $area ] : ( isset( $rows['*'] ) ? $rows['*'] : array() );
		if ( 'view' !== $action && empty( $row['view'] ) ) {
			return false; // No action without seeing the area.
		}
		return ! empty( $row[ $action ] );
	}

	/**
	 * Map a REST route + method to [ area, action ] (pure; null = not guarded).
	 *
	 * @param string $route  Route like /helix/v1/links/scan.
	 * @param string $method HTTP method.
	 * @return array|null
	 */
	public static function route_rule( $route, $method ) {
		$route = (string) $route;
		if ( 0 !== strpos( $route, '/helix/v1/' ) ) {
			return null;
		}
		$path  = trim( substr( $route, strlen( '/helix/v1/' ) ), '/' );
		$parts = explode( '/', $path );
		$first = strtolower( $parts[0] );
		if ( '' === $first || 'teams' === $first || in_array( $first, self::PERSONAL, true ) ) {
			return null;
		}
		$aliases = array(
			'scan'     => 'scans',
			'jobs'     => 'scans',
			'modules'  => 'scans',
			'features' => 'settings',
			'events'   => 'overview',
			'rating'   => 'site-rating',
		);
		$area   = isset( $aliases[ $first ] ) ? $aliases[ $first ] : $first;
		$method = strtoupper( (string) $method );
		if ( in_array( $method, array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			return array( $area, 'view' );
		}
		$rest = strtolower( $path );
		if ( 'settings' === $area || preg_match( '#(^|/)(settings|config|preferences|schedules?|channels?|templates?|white-?label|keys?)(/|$)#', $rest ) ) {
			return array( $area, 'configure' );
		}
		if ( 'DELETE' === $method || preg_match( '#(fix|apply|cleanup|clean|harden|restore|rollback|repair|optimi[sz]e|update|delete|purge|revert|quarantine|install)#', $rest ) ) {
			return array( $area, 'fix' );
		}
		return array( $area, 'run' );
	}

	/**
	 * Stored matrix (normalized, defaults filled).
	 *
	 * @return array
	 */
	public static function matrix() {
		$stored = get_option( self::OPTION_MATRIX, null );
		return self::normalize( is_array( $stored ) ? $stored : self::default_matrix() );
	}

	/**
	 * Owner user id (0 = not set yet).
	 *
	 * @return int
	 */
	public static function owner_id() {
		$id = (int) get_option( self::OPTION_OWNER, 0 );
		if ( $id && ! get_userdata( $id ) ) {
			return 0;
		}
		return $id;
	}

	/**
	 * Members (user_id => role) from the table, cached per request.
	 *
	 * @param bool $fresh Skip cache.
	 * @return array
	 */
	public static function members( $fresh = false ) {
		static $cache = null;
		if ( null !== $cache && ! $fresh ) {
			return $cache;
		}
		global $wpdb;
		$cache = array();
		if ( ! Repo::ready() ) {
			return $cache;
		}
		$table = Repo::t( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $wpdb->get_results( "SELECT user_id, role FROM {$table}", ARRAY_A ) as $r ) {
			$cache[ (int) $r['user_id'] ] = (string) $r['role'];
		}
		return $cache;
	}

	/**
	 * Helix role of a user ('' = no Helix access under team roles).
	 *
	 * @param int $user_id User.
	 * @return string
	 */
	public static function role_of( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! $user_id ) {
			return '';
		}
		if ( self::owner_id() === $user_id ) {
			return 'owner';
		}
		$members = self::members();
		if ( isset( $members[ $user_id ] ) && in_array( $members[ $user_id ], self::ROLES, true ) && 'owner' !== $members[ $user_id ] ) {
			return $members[ $user_id ];
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			if ( ! self::owner_id() ) {
				// No valid Owner (deleted user, cleared option): WordPress administrators keep full
				// access so someone can repair the team without editing wp-config.php (not always
				// possible on managed hosts such as WordPress.com).
				return 'administrator';
			}
			$fallback = (string) Repo::setting( 'unassigned_admin_role', 'administrator' );
			return in_array( $fallback, array( 'administrator', 'developer', 'analyst' ), true ) ? $fallback : 'administrator';
		}
		return '';
	}

	/**
	 * Whether a user may do an action in an area.
	 *
	 * @param string   $area    Area (feature id, core area, billing, portal, team).
	 * @param string   $action  view | run | configure | fix | billing.
	 * @param int|null $user_id User (default current).
	 * @return bool
	 */
	public static function can( $area, $action = 'view', $user_id = null ) {
		$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
		if ( ! $user_id ) {
			return false;
		}
		$area   = sanitize_key( (string) $area );
		$action = sanitize_key( (string) $action );
		if ( ! self::active() ) {
			$allowed = user_can( $user_id, 'helix_manage' );
			$role    = '';
		} else {
			$role    = self::role_of( $user_id );
			$allowed = '' !== $role && self::resolve( self::matrix(), $role, $area, $action );
		}
		/**
		 * Filters a team permission decision.
		 *
		 * @param bool   $allowed Decision.
		 * @param string $area    Area.
		 * @param string $action  Action.
		 * @param int    $user_id User.
		 * @param string $role    Helix role ('' when roles are off or the user has none).
		 */
		return (bool) apply_filters( 'helix_teams_can', $allowed, $area, $action, $user_id, $role );
	}

	/**
	 * Filter helix_can: lets core and other features ask without a hard dependency.
	 *
	 * @param bool|null $allowed Incoming (null = undecided).
	 * @param string    $area    Area.
	 * @param string    $action  Action.
	 * @param int|null  $user_id User.
	 * @return bool
	 */
	public static function filter_can( $allowed, $area, $action = 'view', $user_id = null ) {
		return self::can( $area, $action, $user_id );
	}

	/**
	 * REST permission callback factory.
	 *
	 * @param string $area   Area.
	 * @param string $action Action.
	 * @return callable
	 */
	public static function rest( $area, $action ) {
		return function () use ( $area, $action ) {
			if ( ! is_user_logged_in() ) {
				return new \WP_Error( 'rest_forbidden', __( 'You need to sign in to use Helix.', 'helix' ), array( 'status' => 401 ) );
			}
			if ( ! self::active() && ! current_user_can( 'helix_manage' ) ) {
				return new \WP_Error( 'rest_forbidden', __( 'You are not allowed to use Helix.', 'helix' ), array( 'status' => 403 ) );
			}
			if ( self::can( $area, $action ) ) {
				return true;
			}
			return new \WP_Error( 'helix_team_forbidden', __( 'Your Helix role does not allow this. Ask the site Owner to change your permissions.', 'helix' ), array( 'status' => 403 ) );
		};
	}

	/**
	 * Enforce the matrix on every other helix/v1 route (only when roles are on).
	 * It only returns an error or passes the request on (the route's permission callback still runs
	 * afterwards), so it can narrow access, never widen it.
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function guard( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! self::active() || ! is_user_logged_in() ) {
			return $response;
		}
		if ( ! current_user_can( 'helix_manage' ) && '' === self::role_of( get_current_user_id() ) ) {
			return $response; // Not a Helix user: the route's own permission callback decides.
		}
		$rule = self::route_rule( $request->get_route(), $request->get_method() );
		/**
		 * Filters the [ area, action ] the team guard uses for a Helix REST route (null = skip).
		 *
		 * @param array|null       $rule    Rule.
		 * @param \WP_REST_Request $request Request.
		 */
		$rule = apply_filters( 'helix_teams_route_rule', $rule, $request );
		if ( ! is_array( $rule ) || 2 !== count( $rule ) ) {
			return $response;
		}
		if ( self::can( $rule[0], $rule[1] ) ) {
			return $response;
		}
		return new \WP_Error(
			'helix_team_forbidden',
			__( 'Your Helix role does not allow this. Ask the site Owner to change your permissions.', 'helix' ),
			array(
				'status' => 403,
				'area'   => $rule[0],
				'action' => $rule[1],
			)
		);
	}

	/**
	 * Give team members without manage_options access to the Helix app, only when core has adopted
	 * Access::can() for its own routes (filter helix_core_uses_team_access, see CORE_CHANGES.md).
	 *
	 * @param string[] $caps    Primitive caps.
	 * @param string   $cap     Requested cap.
	 * @param int      $user_id User.
	 * @param array    $args    Args.
	 * @return string[]
	 */
	public static function map_meta_cap( $caps, $cap, $user_id, $args ) {
		unset( $args );
		if ( 'helix_manage' !== $cap || ! self::active() || ! apply_filters( 'helix_core_uses_team_access', false ) ) {
			return $caps;
		}
		$role = self::role_of( $user_id );
		if ( '' !== $role && in_array( $role, array( 'developer', 'analyst', 'client' ), true ) && ! user_can( $user_id, 'manage_options' ) ) {
			return array( 'read' );
		}
		return $caps;
	}

	/**
	 * Permissions of a user, for the UI: area => [ action => bool ].
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public static function grants( $user_id ) {
		$out = array();
		foreach ( array_keys( self::areas() ) as $area ) {
			foreach ( self::ACTIONS as $a ) {
				$out[ $area ][ $a ] = self::can( $area, $a, $user_id );
			}
		}
		return $out;
	}

	/**
	 * Assign a role to a user.
	 *
	 * @param int    $user_id User.
	 * @param string $role    Role (not owner).
	 * @return true|\WP_Error
	 */
	public static function assign( $user_id, $role ) {
		global $wpdb;
		$user_id = (int) $user_id;
		$user    = get_userdata( $user_id );
		if ( ! $user ) {
			return new \WP_Error( 'helix_user_not_found', __( 'That user does not exist.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( ! in_array( $role, self::ROLES, true ) || 'owner' === $role ) {
			return new \WP_Error( 'helix_bad_role', __( 'Choose Administrator, Developer, Analyst or Client. Use "Transfer ownership" for the Owner.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( self::owner_id() === $user_id ) {
			return new \WP_Error( 'helix_owner_locked', __( 'The Owner always has every permission. Transfer ownership first.', 'helix' ), array( 'status' => 409 ) );
		}
		if ( get_current_user_id() === $user_id ) {
			return new \WP_Error( 'helix_self_change', __( 'You can not change your own role, so you can never lock yourself out.', 'helix' ), array( 'status' => 409 ) );
		}
		$before = self::role_of( $user_id );
		$now    = Repo::now();
		$table  = Repo::t( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (user_id, role, added_by, created_at, updated_at) VALUES (%d, %s, %d, %s, %s) ON DUPLICATE KEY UPDATE role = VALUES(role), updated_at = VALUES(updated_at)", $user_id, $role, get_current_user_id(), $now, $now ) );
		self::members( true );
		$labels = self::role_labels();
		Repo::audit(
			'role.assigned',
			$user_id,
			/* translators: 1: user name, 2: role */
			sprintf( __( '%1$s is now %2$s', 'helix' ), $user->display_name, $labels[ $role ] ),
			$before,
			$role
		);
		return true;
	}

	/**
	 * Remove a user's Helix role.
	 *
	 * @param int $user_id User.
	 * @return true|\WP_Error
	 */
	public static function remove( $user_id ) {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( self::owner_id() === $user_id ) {
			return new \WP_Error( 'helix_owner_locked', __( 'The Owner can not be removed. Transfer ownership first.', 'helix' ), array( 'status' => 409 ) );
		}
		if ( get_current_user_id() === $user_id ) {
			return new \WP_Error( 'helix_self_change', __( 'You can not remove yourself from the team.', 'helix' ), array( 'status' => 409 ) );
		}
		$before = self::role_of( $user_id );
		$wpdb->delete( Repo::t( 'members' ), array( 'user_id' => $user_id ), array( '%d' ) );
		self::members( true );
		$user = get_userdata( $user_id );
		Repo::audit(
			'role.removed',
			$user_id,
			/* translators: %s: user name */
			sprintf( __( '%s was removed from the team', 'helix' ), $user ? $user->display_name : '#' . $user_id ),
			$before,
			self::role_of( $user_id )
		);
		return true;
	}

	/**
	 * Transfer ownership (only the Owner, or anyone with manage_options while no Owner is set).
	 *
	 * @param int $user_id New owner (must have manage_options).
	 * @return true|\WP_Error
	 */
	public static function transfer( $user_id ) {
		$user_id = (int) $user_id;
		$current = self::owner_id();
		if ( $current && get_current_user_id() !== $current ) {
			return new \WP_Error( 'helix_not_owner', __( 'Only the current Owner can transfer ownership.', 'helix' ), array( 'status' => 403 ) );
		}
		if ( ! $user_id || ! user_can( $user_id, 'manage_options' ) ) {
			return new \WP_Error( 'helix_owner_admin', __( 'The Owner must be a WordPress administrator of this site.', 'helix' ), array( 'status' => 400 ) );
		}
		update_option( self::OPTION_OWNER, $user_id, false );
		if ( $current && $current !== $user_id && Repo::ready() ) {
			global $wpdb;
			$now   = Repo::now();
			$table = Repo::t( 'members' );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (user_id, role, added_by, created_at, updated_at) VALUES (%d, 'administrator', %d, %s, %s) ON DUPLICATE KEY UPDATE role = 'administrator', updated_at = VALUES(updated_at)", $current, get_current_user_id(), $now, $now ) );
		}
		$wpdb_members = Repo::ready() ? Repo::t( 'members' ) : '';
		if ( $wpdb_members ) {
			global $wpdb;
			$wpdb->delete( $wpdb_members, array( 'user_id' => $user_id ), array( '%d' ) );
		}
		self::members( true );
		Repo::audit(
			'owner.transferred',
			$user_id,
			/* translators: %s: user name */
			sprintf( __( 'Ownership moved to %s', 'helix' ), Repo::user_name( $user_id ) ),
			$current,
			$user_id
		);
		return true;
	}

	/**
	 * Save the matrix (audited).
	 *
	 * @param array $matrix Matrix.
	 * @return array Saved matrix.
	 */
	public static function save_matrix( array $matrix ) {
		$before = self::matrix();
		$after  = self::normalize( $matrix );
		update_option( self::OPTION_MATRIX, $after, false );
		$changes = self::diff( $before, $after );
		if ( $changes ) {
			Repo::audit(
				'matrix.updated',
				0,
				/* translators: %d: number of permission changes */
				sprintf( _n( '%d permission changed', '%d permissions changed', count( $changes ), 'helix' ), count( $changes ) ),
				null,
				$changes
			);
		}
		return $after;
	}

	/**
	 * Reset the matrix to the defaults (audited).
	 *
	 * @return array
	 */
	public static function reset_matrix() {
		delete_option( self::OPTION_MATRIX );
		Repo::audit( 'matrix.reset', 0, __( 'Permissions reset to the defaults', 'helix' ) );
		return self::matrix();
	}

	/**
	 * Changed cells between two matrices (pure).
	 *
	 * @param array $a Before.
	 * @param array $b After.
	 * @return array [ [ role, area, action, from, to ] ]
	 */
	public static function diff( array $a, array $b ) {
		$out = array();
		foreach ( $b as $role => $rows ) {
			$areas = array_unique( array_merge( array_keys( $rows ), isset( $a[ $role ] ) ? array_keys( $a[ $role ] ) : array() ) );
			foreach ( $areas as $area ) {
				foreach ( self::ACTIONS as $act ) {
					$from = self::resolve( $a, $role, $area, $act );
					$to   = self::resolve( $b, $role, $area, $act );
					if ( $from !== $to ) {
						$out[] = array( $role, $area, $act, $from, $to );
					}
				}
			}
		}
		return $out;
	}
}
