<?php
/**
 * REST routes: helix/v1/teams/*.
 *
 * @package Helix
 */

namespace Helix\Features\Teams;

use Helix\Helpers\Http;
use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Every route checks Access::rest( area, action ), which falls back to helix_manage when team
 * roles are off. Cookie auth needs the wp_rest nonce (sent by the app as X-WP-Nonce).
 */
class RestController extends Controller {

	/**
	 * Feature.
	 *
	 * @var Feature
	 */
	private $feature;

	/**
	 * Constructor.
	 *
	 * @param Feature $feature Feature.
	 */
	public function __construct( $feature ) {
		parent::__construct();
		$this->feature = $feature;
	}

	/**
	 * Routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$id  = '(?P<id>\d+)';
		$int = array(
			'type'              => 'integer',
			'default'           => 0,
			'sanitize_callback' => 'absint',
		);

		// Overview + settings.
		$this->route( '/teams/me', 'GET', array( $this, 'me' ), array(), array( $this, 'logged_in_helix' ) );
		$this->route( '/teams/settings', 'GET', array( $this, 'get_settings' ), array(), array( $this, 'logged_in_helix' ) );
		$this->route( '/teams/settings', 'POST', array( $this, 'save_settings' ), array(), array( $this, 'can_save_settings' ) );

		// Team.
		$this->route( '/teams/members', 'GET', array( $this, 'members' ), array(), Access::rest( 'team', 'view' ) );
		$this->route(
			'/teams/members',
			'POST',
			array( $this, 'assign' ),
			array(
				'user_id' => array_merge( $int, array( 'required' => true ) ),
				'role'    => array(
					'type'     => 'string',
					'enum'     => array( 'administrator', 'developer', 'analyst', 'client' ),
					'required' => true,
				),
			),
			Access::rest( 'team', 'configure' )
		);
		$this->route( '/teams/members/' . $id, 'DELETE', array( $this, 'unassign' ), array(), Access::rest( 'team', 'configure' ) );
		$this->route( '/teams/owner', 'POST', array( $this, 'transfer' ), array( 'user_id' => array_merge( $int, array( 'required' => true ) ) ), Access::rest( 'team', 'configure' ) );
		$this->route(
			'/teams/users',
			'GET',
			array( $this, 'users' ),
			array(
				'search' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
			Access::rest( 'team', 'configure' )
		);
		$this->route( '/teams/matrix', 'GET', array( $this, 'matrix' ), array(), Access::rest( 'team', 'view' ) );
		$this->route(
			'/teams/matrix',
			'POST',
			array( $this, 'save_matrix' ),
			array(
				'matrix' => array(
					'type' => 'object',
					'required' => true,
				),
			),
			Access::rest( 'team', 'configure' )
		);
		$this->route( '/teams/matrix/reset', 'POST', array( $this, 'reset_matrix' ), array(), Access::rest( 'team', 'configure' ) );
		$this->route( '/teams/audit', 'GET', array( $this, 'audit' ), $this->pagination_args(), Access::rest( 'team', 'view' ) );

		// Billing.
		$this->route(
			'/teams/billing/summary',
			'GET',
			array( $this, 'summary' ),
			array(
				'currency' => array(
					'type' => 'string',
					'default' => '',
				),
			),
			Access::rest( 'billing', 'view' )
		);
		$this->route(
			'/teams/clients',
			'GET',
			array( $this, 'clients' ),
			array_merge(
				$this->pagination_args(),
				array(
					'q'        => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'archived' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				)
			),
			Access::rest( 'billing', 'view' )
		);
		$this->route( '/teams/clients', 'POST', array( $this, 'save_client' ), array(), Access::rest( 'billing', 'billing' ) );
		$this->route( '/teams/clients/' . $id, 'GET', array( $this, 'client' ), array(), Access::rest( 'billing', 'view' ) );
		$this->route( '/teams/clients/' . $id, 'POST', array( $this, 'save_client' ), array(), Access::rest( 'billing', 'billing' ) );
		$this->route( '/teams/clients/' . $id, 'DELETE', array( $this, 'delete_client' ), array(), Access::rest( 'billing', 'billing' ) );
		$this->route(
			'/teams/clients/' . $id . '/archive',
			'POST',
			array( $this, 'archive_client' ),
			array(
				'archived' => array(
					'type' => 'boolean',
					'default' => true,
				),
			),
			Access::rest( 'billing', 'billing' )
		);

		$this->route( '/teams/plans', 'GET', array( $this, 'plans' ), array( 'client_id' => $int ), Access::rest( 'billing', 'view' ) );
		$this->route( '/teams/plans', 'POST', array( $this, 'save_plan' ), array(), Access::rest( 'billing', 'billing' ) );
		$this->route( '/teams/plans/' . $id, 'POST', array( $this, 'save_plan' ), array(), Access::rest( 'billing', 'billing' ) );
		$this->route( '/teams/plans/' . $id, 'DELETE', array( $this, 'delete_plan' ), array(), Access::rest( 'billing', 'billing' ) );
		$this->route( '/teams/plans/' . $id . '/draft', 'POST', array( $this, 'draft_plan' ), array(), Access::rest( 'billing', 'billing' ) );

		$this->route(
			'/teams/invoices',
			'GET',
			array( $this, 'invoices' ),
			array_merge(
				$this->pagination_args(),
				array(
					'status'    => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'client_id' => $int,
					'q'         => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'sort'      => array(
						'type'    => 'string',
						'enum'    => array_merge( array( '' ), array_keys( Invoices::SORTS ) ),
						'default' => '',
					),
					'order'     => array(
						'type'    => 'string',
						'enum'    => array( 'asc', 'desc' ),
						'default' => 'desc',
					),
				)
			),
			Access::rest( 'billing', 'view' )
		);
		$this->route( '/teams/invoices', 'POST', array( $this, 'save_invoice' ), array(), Access::rest( 'billing', 'billing' ) );
		$this->route( '/teams/invoices/' . $id, 'GET', array( $this, 'invoice' ), array(), Access::rest( 'billing', 'view' ) );
		$this->route( '/teams/invoices/' . $id, 'POST', array( $this, 'save_invoice' ), array(), Access::rest( 'billing', 'billing' ) );
		$this->route( '/teams/invoices/' . $id, 'DELETE', array( $this, 'delete_invoice' ), array(), Access::rest( 'billing', 'billing' ) );
		$this->route(
			'/teams/invoices/' . $id . '/status',
			'POST',
			array( $this, 'invoice_status' ),
			array(
				'status' => array(
					'type'     => 'string',
					'enum'     => array( 'sent', 'paid', 'void', 'draft' ),
					'required' => true,
				),
			),
			Access::rest( 'billing', 'billing' )
		);
		$this->route(
			'/teams/invoices/' . $id . '/send',
			'POST',
			array( $this, 'send_invoice' ),
			array(
				'to'      => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_email',
				),
				'message' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_textarea_field',
				),
			),
			Access::rest( 'billing', 'billing' )
		);
		$this->route( '/teams/invoices/' . $id . '/duplicate', 'POST', array( $this, 'duplicate_invoice' ), array(), Access::rest( 'billing', 'billing' ) );
		$this->route( '/teams/invoices/' . $id . '/payments', 'POST', array( $this, 'add_payment' ), array(), Access::rest( 'billing', 'billing' ) );
		$this->route( '/teams/payments/' . $id, 'DELETE', array( $this, 'delete_payment' ), array(), Access::rest( 'billing', 'billing' ) );
		$this->route(
			'/teams/revenue',
			'GET',
			array( $this, 'revenue' ),
			array(
				'currency' => array(
					'type'    => 'string',
					'default' => '',
				),
				'months'   => array(
					'type'    => 'integer',
					'default' => 12,
					'minimum' => 1,
					'maximum' => 36,
				),
			),
			Access::rest( 'billing', 'view' )
		);

		// Portal.
		$this->route( '/teams/portal', 'GET', array( $this, 'portal_links' ), array( 'client_id' => $int ), Access::rest( 'portal', 'view' ) );
		$this->route(
			'/teams/portal',
			'POST',
			array( $this, 'portal_create' ),
			array(
				'client_id' => array_merge( $int, array( 'required' => true ) ),
				'label'     => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'days'      => array(
					'type'    => 'integer',
					'default' => 90,
					'minimum' => 0,
					'maximum' => Portal::MAX_DAYS,
				),
			),
			Access::rest( 'portal', 'configure' )
		);
		$this->route( '/teams/portal/' . $id . '/revoke', 'POST', array( $this, 'portal_revoke' ), array(), Access::rest( 'portal', 'configure' ) );
		$this->route( '/teams/portal/preview/' . $id, 'GET', array( $this, 'portal_preview' ), array(), Access::rest( 'portal', 'view' ) );
	}

	/**
	 * Any signed-in Helix user or team member.
	 *
	 * @return bool|\WP_Error
	 */
	public function logged_in_helix() {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'rest_forbidden', __( 'You need to sign in to use Helix.', 'helix' ), array( 'status' => 401 ) );
		}
		if ( current_user_can( 'helix_manage' ) || ( Access::active() && '' !== Access::role_of( get_current_user_id() ) ) ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', __( 'You are not allowed to use Helix.', 'helix' ), array( 'status' => 403 ) );
	}

	/**
	 * Settings save permission: billing keys need billing, team keys need team.configure, portal keys portal.configure.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function can_save_settings( $request ) {
		$base = $this->logged_in_helix();
		if ( true !== $base ) {
			return $base;
		}
		// Inspect the SAME body the save handler will act on. Previously this only read
		// get_json_params(); a client could then POST form-encoded settings, slipping past
		// every per-key permission check before the save handler (which reads either JSON
		// or form body) applied the values.
		$body = $this->body( $request );
		if ( empty( $body ) ) {
			// Nothing to save - let the save handler return a proper "no settings" error.
			return true;
		}
		foreach ( array_keys( $body ) as $key ) {
			$area = $this->settings_area( $key );
			$act  = 'billing' === $area ? 'billing' : 'configure';
			if ( ! Access::can( $area, $act ) ) {
				return new \WP_Error( 'helix_team_forbidden', __( 'Your Helix role does not allow changing these settings.', 'helix' ), array( 'status' => 403 ) );
			}
		}
		return true;
	}

	/**
	 * Area of a settings key.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private function settings_area( $key ) {
		if ( in_array( $key, array( 'roles_enabled', 'unassigned_admin_role' ), true ) ) {
			return 'team';
		}
		if ( 0 === strpos( (string) $key, 'portal_' ) ) {
			return 'portal';
		}
		return 'billing';
	}

	/**
	 * Unwrap a result.
	 *
	 * @param mixed $r Result.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function out( $r ) {
		return is_wp_error( $r ) ? $r : $this->ok( $r );
	}

	/**
	 * Body params (JSON).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private function body( $request ) {
		$p = $request->get_json_params();
		return is_array( $p ) ? $p : (array) $request->get_body_params();
	}

	/**
	 * Settings view (with host info).
	 *
	 * @return array
	 */
	private function settings_view() {
		$s = $this->feature->settings();
		unset( $s['enabled'] );
		return array(
			'settings'   => $s,
			'host'       => array(
				'wpcom' => Http::is_wpcom(),
				'local' => Http::is_local(),
			),
			'disabled_by_constant' => defined( 'HELIX_DISABLE_TEAMS' ) && HELIX_DISABLE_TEAMS,
			'portal_base'          => home_url( '/' ),
			'mail_note'            => Http::is_wpcom() ? __( 'WordPress.com sends email for you. Invoices go out only when you click Send.', 'helix' ) : __( 'Invoices are sent with your site\'s normal WordPress email, only when you click Send. If your site email is unreliable, use an SMTP plugin.', 'helix' ),
		);
	}

	/**
	 * GET /teams/me.
	 *
	 * @return \WP_REST_Response
	 */
	public function me() {
		$uid = get_current_user_id();
		return $this->ok(
			array(
				'active'  => Access::active(),
				'role'    => Access::active() ? Access::role_of( $uid ) : '',
				'owner'   => Access::owner_id() === $uid,
				'grants'  => Access::grants( $uid ),
				'actions' => Access::action_labels(),
			)
		);
	}

	/**
	 * GET /teams/settings.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_settings() {
		return $this->ok( $this->settings_view() );
	}

	/**
	 * POST /teams/settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_settings( $request ) {
		$in       = $this->body( $request );
		$defaults = $this->feature->settings_defaults();
		$clean    = array();
		foreach ( $in as $key => $value ) {
			if ( ! array_key_exists( $key, $defaults ) ) {
				continue;
			}
			switch ( $key ) {
				case 'business_address':
				case 'invoice_notes':
				case 'invoice_footer':
					$clean[ $key ] = sanitize_textarea_field( (string) $value );
					break;
				case 'business_email':
					$clean[ $key ] = sanitize_email( (string) $value );
					break;
				case 'default_currency':
					$clean[ $key ] = Calc::currency( $value );
					break;
				case 'invoice_prefix':
					$clean[ $key ] = substr( preg_replace( '/[^A-Za-z0-9_\-\/{}.#]/', '', (string) $value ), 0, 20 );
					break;
				case 'number_padding':
					$clean[ $key ] = max( 1, min( 8, (int) $value ) );
					break;
				case 'default_due_days':
					$clean[ $key ] = max( 0, min( 365, (int) $value ) );
					break;
				case 'default_tax_rate':
					$clean[ $key ] = max( 0.0, min( 100.0, (float) $value ) );
					break;
				case 'portal_rate_limit':
					$clean[ $key ] = max( 5, min( 300, (int) $value ) );
					break;
				case 'unassigned_admin_role':
					$clean[ $key ] = in_array( $value, array( 'administrator', 'developer', 'analyst' ), true ) ? $value : 'administrator';
					break;
				default:
					$clean[ $key ] = is_bool( $defaults[ $key ] ) ? (bool) $value : sanitize_text_field( (string) $value );
			}
		}
		$before = $this->feature->settings();
		if ( ! empty( $clean['roles_enabled'] ) && empty( $before['roles_enabled'] ) && ! Access::owner_id() ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				return $this->error( 'helix_owner_admin', __( 'A WordPress administrator must switch team roles on; they become the Owner.', 'helix' ), 403 );
			}
			update_option( Access::OPTION_OWNER, get_current_user_id(), false );
		}
		if ( isset( $clean['next_number'] ) ) {
			unset( $clean['next_number'] );
		}
		$this->feature->update_settings( $clean );
		foreach ( array( 'roles_enabled', 'unassigned_admin_role', 'portal_enabled' ) as $k ) {
			if ( array_key_exists( $k, $clean ) && $before[ $k ] !== $clean[ $k ] ) {
				Repo::audit(
					'setting.' . $k,
					0,
					/* translators: 1: setting key, 2: value */
					sprintf( __( '%1$s set to %2$s', 'helix' ), $k, is_bool( $clean[ $k ] ) ? ( $clean[ $k ] ? 'on' : 'off' ) : (string) $clean[ $k ] ),
					$before[ $k ],
					$clean[ $k ]
				);
			}
		}
		if ( isset( $in['invoice_start'] ) ) {
			update_option( 'helix_teams_invoice_start', max( 1, min( 99999999, (int) $in['invoice_start'] ) ), false );
		}
		return $this->ok( $this->settings_view() );
	}

	/**
	 * GET /teams/members.
	 *
	 * @return \WP_REST_Response
	 */
	public function members() {
		$labels  = Access::role_labels();
		$owner   = Access::owner_id();
		$members = Access::members( true );
		$ids     = array_unique(
			array_merge(
				array_keys( $members ),
				$owner ? array( $owner ) : array(),
				get_users(
					array(
						'role' => 'administrator',
						'fields' => 'ID',
						'number' => 100,
					)
				)
			)
		);
		$items   = array();
		foreach ( $ids as $uid ) {
			$u = get_userdata( (int) $uid );
			if ( ! $u ) {
				continue;
			}
			$role    = Access::active() ? Access::role_of( $u->ID ) : ( $owner === (int) $u->ID ? 'owner' : ( isset( $members[ $u->ID ] ) ? $members[ $u->ID ] : ( user_can( $u, 'manage_options' ) ? 'administrator' : '' ) ) );
			$items[] = array(
				'user_id'    => (int) $u->ID,
				'name'       => (string) $u->display_name,
				'email'      => (string) $u->user_email,
				'avatar'     => get_avatar_url( $u->ID, array( 'size' => 64 ) ),
				'wp_roles'   => array_values( (array) $u->roles ),
				'role'       => $role,
				'role_label' => isset( $labels[ $role ] ) ? $labels[ $role ] : __( 'No access', 'helix' ),
				'assigned'   => isset( $members[ $u->ID ] ) || $owner === (int) $u->ID,
				'is_owner'   => $owner === (int) $u->ID,
				'is_me'      => get_current_user_id() === (int) $u->ID,
				'wp_admin'   => user_can( $u, 'manage_options' ),
			);
		}
		usort(
			$items,
			function ( $a, $b ) {
				$order = array_flip( Access::ROLES );
				$ra    = isset( $order[ $a['role'] ] ) ? $order[ $a['role'] ] : 9;
				$rb    = isset( $order[ $b['role'] ] ) ? $order[ $b['role'] ] : 9;
				return $ra === $rb ? strcasecmp( $a['name'], $b['name'] ) : $ra - $rb;
			}
		);
		return $this->ok(
			array(
				'items'        => $items,
				'owner_id'     => $owner,
				'roles'        => $labels,
				'descriptions' => Access::role_descriptions(),
				'active'       => Access::active(),
				'core_aware'   => (bool) apply_filters( 'helix_core_uses_team_access', false ),
			)
		);
	}

	/**
	 * POST /teams/members.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function assign( $request ) {
		$r = Access::assign( (int) $request['user_id'], (string) $request['role'] );
		return is_wp_error( $r ) ? $r : $this->members();
	}

	/**
	 * DELETE /teams/members/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function unassign( $request ) {
		$r = Access::remove( (int) $request['id'] );
		return is_wp_error( $r ) ? $r : $this->members();
	}

	/**
	 * POST /teams/owner.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function transfer( $request ) {
		$r = Access::transfer( (int) $request['user_id'] );
		return is_wp_error( $r ) ? $r : $this->members();
	}

	/**
	 * GET /teams/users (people who can be added).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function users( $request ) {
		$args = array(
			'number'  => 20,
			'orderby' => 'display_name',
			'fields'  => array( 'ID', 'display_name', 'user_email' ),
		);
		$q    = (string) $request['search'];
		if ( '' !== $q ) {
			$args['search']         = '*' . $q . '*';
			$args['search_columns'] = array( 'user_login', 'user_email', 'display_name' );
		}
		$items = array();
		foreach ( get_users( $args ) as $u ) {
			$items[] = array(
				'user_id' => (int) $u->ID,
				'name'    => (string) $u->display_name,
				'email'   => (string) $u->user_email,
			);
		}
		return $this->ok( array( 'items' => $items ) );
	}

	/**
	 * GET /teams/matrix.
	 *
	 * @return \WP_REST_Response
	 */
	public function matrix() {
		return $this->ok(
			array(
				'matrix'   => Access::matrix(),
				'defaults' => Access::normalize( Access::default_matrix() ),
				'areas'    => Access::areas(),
				'actions'  => Access::action_labels(),
				'roles'    => Access::role_labels(),
			)
		);
	}

	/**
	 * POST /teams/matrix.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function save_matrix( $request ) {
		Access::save_matrix( (array) $request['matrix'] );
		return $this->matrix();
	}

	/**
	 * POST /teams/matrix/reset.
	 *
	 * @return \WP_REST_Response
	 */
	public function reset_matrix() {
		Access::reset_matrix();
		return $this->matrix();
	}

	/**
	 * GET /teams/audit.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function audit( $request ) {
		$res = Repo::audit_page( (int) $request['page'], (int) $request['per_page'] );
		return $this->list_response( $res['items'], $res['total'], $res['page'], $res['per_page'] );
	}

	/**
	 * Currency param or default.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string
	 */
	private function currency( $request ) {
		$c = (string) $request['currency'];
		return '' !== $c ? Calc::currency( $c ) : Calc::currency( $this->feature->setting( 'default_currency', 'USD' ) );
	}

	/**
	 * GET /teams/billing/summary.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function summary( $request ) {
		$sum            = Invoices::summary( $this->currency( $request ) );
		$sum['clients'] = (int) Clients::query( array( 'per_page' => 1 ) )['total'];
		return $this->ok( $sum );
	}

	/**
	 * GET /teams/clients.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function clients( $request ) {
		$r = Clients::query(
			array(
				'q'        => (string) $request['q'],
				'archived' => (bool) $request['archived'],
				'page'     => (int) $request['page'],
				'per_page' => (int) $request['per_page'],
			)
		);
		return $this->list_response( $r['items'], $r['total'], $r['page'], $r['per_page'] );
	}

	/**
	 * GET /teams/clients/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function client( $request ) {
		$row = Clients::row( (int) $request['id'] );
		if ( ! $row ) {
			return $this->error( 'helix_client_not_found', __( 'Client not found.', 'helix' ), 404 );
		}
		return $this->ok( Clients::to_api( $row ) );
	}

	/**
	 * POST /teams/clients[/<id>].
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_client( $request ) {
		return $this->out( Clients::save( (int) $request['id'], $this->body( $request ) ) );
	}

	/**
	 * DELETE /teams/clients/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_client( $request ) {
		$r = Clients::delete( (int) $request['id'] );
		return is_wp_error( $r ) ? $r : $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * POST /teams/clients/<id>/archive.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function archive_client( $request ) {
		return $this->out( Clients::archive( (int) $request['id'], (bool) $request['archived'] ) );
	}

	/**
	 * GET /teams/plans.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function plans( $request ) {
		return $this->ok( Plans::query( (int) $request['client_id'] ) );
	}

	/**
	 * POST /teams/plans[/<id>].
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_plan( $request ) {
		return $this->out( Plans::save( (int) $request['id'], $this->body( $request ) ) );
	}

	/**
	 * DELETE /teams/plans/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function delete_plan( $request ) {
		Plans::delete( (int) $request['id'] );
		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * POST /teams/plans/<id>/draft (draft the next invoice now and move the date forward).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function draft_plan( $request ) {
		$plan = Plans::row( (int) $request['id'] );
		if ( ! $plan ) {
			return $this->error( 'helix_plan_not_found', __( 'Plan not found.', 'helix' ), 404 );
		}
		return $this->out( Plans::draft_from( $plan, true ) );
	}

	/**
	 * GET /teams/invoices.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function invoices( $request ) {
		$r    = Invoices::query( $request->get_params() );
		$resp = $this->list_response( $r['items'], $r['total'], $r['page'], $r['per_page'] );
		if ( $resp instanceof \WP_REST_Response ) {
			$data           = $resp->get_data();
			$data['counts'] = $r['counts'];
			$resp->set_data( $data );
		}
		return $resp;
	}

	/**
	 * GET /teams/invoices/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function invoice( $request ) {
		$inv = Invoices::get( (int) $request['id'] );
		return $inv ? $this->ok( $inv ) : $this->error( 'helix_invoice_not_found', __( 'Invoice not found.', 'helix' ), 404 );
	}

	/**
	 * POST /teams/invoices[/<id>].
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_invoice( $request ) {
		return $this->out( Invoices::save( (int) $request['id'], $this->body( $request ) ) );
	}

	/**
	 * DELETE /teams/invoices/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_invoice( $request ) {
		$r = Invoices::delete( (int) $request['id'] );
		return is_wp_error( $r ) ? $r : $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * POST /teams/invoices/<id>/status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function invoice_status( $request ) {
		return $this->out( Invoices::set_status( (int) $request['id'], (string) $request['status'] ) );
	}

	/**
	 * POST /teams/invoices/<id>/send (explicit click only).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function send_invoice( $request ) {
		return $this->out( Invoices::send( (int) $request['id'], (string) $request['to'], (string) $request['message'] ) );
	}

	/**
	 * POST /teams/invoices/<id>/duplicate.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function duplicate_invoice( $request ) {
		return $this->out( Invoices::duplicate( (int) $request['id'] ) );
	}

	/**
	 * POST /teams/invoices/<id>/payments.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function add_payment( $request ) {
		return $this->out( Invoices::add_payment( (int) $request['id'], $this->body( $request ) ) );
	}

	/**
	 * DELETE /teams/payments/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_payment( $request ) {
		return $this->out( Invoices::delete_payment( (int) $request['id'] ) );
	}

	/**
	 * GET /teams/revenue.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function revenue( $request ) {
		$cur = $this->currency( $request );
		return $this->ok(
			array(
				'currency' => $cur,
				'months'   => Invoices::revenue( $cur, (int) $request['months'] ),
			)
		);
	}

	/**
	 * GET /teams/portal.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function portal_links( $request ) {
		$out            = Portal::query( (int) $request['client_id'] );
		$out['enabled'] = (bool) $this->feature->setting( 'portal_enabled', false );
		return $this->ok( $out );
	}

	/**
	 * POST /teams/portal.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function portal_create( $request ) {
		return $this->out( Portal::create( (int) $request['client_id'], (string) $request['label'], (int) $request['days'] ) );
	}

	/**
	 * POST /teams/portal/<id>/revoke.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function portal_revoke( $request ) {
		$r = Portal::revoke( (int) $request['id'] );
		return is_wp_error( $r ) ? $r : $this->ok( array( 'revoked' => true ) );
	}

	/**
	 * GET /teams/portal/preview/<client id>: the data a client would see (JSON).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function portal_preview( $request ) {
		$client = Clients::row( (int) $request['id'] );
		if ( ! $client ) {
			return $this->error( 'helix_client_not_found', __( 'Client not found.', 'helix' ), 404 );
		}
		return $this->ok( Portal::data( $client ) );
	}
}
