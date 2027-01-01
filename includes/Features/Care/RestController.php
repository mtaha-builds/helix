<?php
/**
 * REST routes under helix/v1/care. Everything needs helix_manage except two public ingest
 * routes: consent records (rate-limited, validated, only while the banner is on) and the
 * inbound reply webhook (secret token, only while enabled).
 *
 * @package Helix
 */

namespace Helix\Features\Care;

use Helix\Core\Jobs;
use Helix\Helpers\Http;
use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Controller.
 */
class RestController extends Controller {

	const SECRET_OPTION = 'helix_care_inbound_hash';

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
		$this->route( '/care/summary', 'GET', array( $this, 'summary' ) );
		$this->route( '/care/tickets', 'GET', array( $this, 'tickets' ) );
		$this->route( '/care/tickets', 'POST', array( $this, 'create' ) );
		$this->route( '/care/tickets/(?P<id>\d+)', 'GET', array( $this, 'ticket' ) );
		$this->route( '/care/tickets/(?P<id>\d+)', 'POST', array( $this, 'update' ) );
		$this->route( '/care/tickets/(?P<id>\d+)/messages', 'POST', array( $this, 'message' ) );
		$this->route( '/care/uploads', 'POST', array( $this, 'upload' ) );
		$this->route( '/care/files/(?P<file>[a-f0-9]{32})', 'GET', array( $this, 'download' ) );
		$this->route( '/care/settings', 'POST', array( $this, 'save_settings' ) );
		$this->route( '/care/sla', 'POST', array( $this, 'save_sla' ) );
		$this->route( '/care/inbound/secret', 'POST', array( $this, 'rotate_secret' ) );
		$this->route( '/care/privacy', 'GET', array( $this, 'privacy' ) );
		$this->route( '/care/cookies/scan', 'POST', array( $this, 'scan' ) );
		$this->route( '/care/cookies/browser', 'POST', array( $this, 'browser_scan' ) );
		$this->route( '/care/cookies/override', 'POST', array( $this, 'override' ) );
		$this->route( '/care/consents', 'GET', array( $this, 'consents' ) );
		$this->route( '/care/consents/export', 'GET', array( $this, 'export' ) );
		// Public, validated, rate-limited ingest routes.
		$this->route( '/care/consent', 'POST', array( $this, 'record_consent' ), array(), '__return_true' );
		$this->route( '/care/inbound', 'POST', array( $this, 'inbound' ), array(), array( $this, 'inbound_permission' ) );
	}

	/**
	 * Users with Helix access (for assignees).
	 *
	 * @return array
	 */
	private function team() {
		$out = array();
		foreach ( get_users(
			array(
				'number' => 200,
				'fields' => array( 'ID', 'display_name' ),
			)
		) as $u ) {
			if ( user_can( (int) $u->ID, 'helix_manage' ) ) {
				$out[] = array(
					'id'     => (int) $u->ID,
					'name'   => $u->display_name,
					'avatar' => get_avatar_url( (int) $u->ID, array( 'size' => 48 ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Settings payload (secrets never included).
	 *
	 * @return array
	 */
	private function settings_payload() {
		$s = $this->feature->settings();
		return array(
			'settings' => $s,
			'sla'      => Sla::policy(),
			'inbound'  => array(
				'url'        => rest_url( 'helix/v1/care/inbound' ),
				'has_secret' => '' !== (string) get_option( self::SECRET_OPTION, '' ),
			),
			'timezone' => wp_timezone_string(),
		);
	}

	/**
	 * Summary.
	 *
	 * @return \WP_REST_Response
	 */
	public function summary() {
		return $this->ok(
			array_merge(
				$this->settings_payload(),
				array(
					'ready'      => Tickets::ready(),
					'counts'     => Tickets::counts(),
					'stats'      => Tickets::ready() ? Tickets::stats_30d() : null,
					'team'       => $this->team(),
					'me'         => get_current_user_id(),
					'categories' => Tickets::CATEGORIES,
					'priorities' => Sla::priorities(),
					'statuses'   => Tickets::STATUSES,
					'host'       => array(
						'wpcom' => Http::is_wpcom(),
						'local' => Http::is_local(),
					),
				)
			)
		);
	}

	/**
	 * List.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response
	 */
	public function tickets( $r ) {
		if ( ! Tickets::ready() ) {
			return $this->ok(
				array(
					'items' => array(),
					'total' => 0,
					'page' => 1,
					'per_page' => 25,
					'pages' => 0,
				)
			);
		}
		$q = array(
			'view'     => sanitize_key( (string) $r->get_param( 'view' ) ),
			'status'   => sanitize_key( (string) $r->get_param( 'status' ) ),
			'priority' => sanitize_key( (string) $r->get_param( 'priority' ) ),
			'assignee' => 'me' === $r->get_param( 'assignee' ) ? 'me' : ( '' === (string) $r->get_param( 'assignee' ) ? '' : (string) absint( $r->get_param( 'assignee' ) ) ),
			'q'        => sanitize_text_field( (string) $r->get_param( 'q' ) ),
			'sort'     => sanitize_key( (string) $r->get_param( 'sort' ) ),
			'page'     => max( 1, absint( $r->get_param( 'page' ) ) ),
			'per_page' => max( 1, min( 100, absint( $r->get_param( 'per_page' ) ? $r->get_param( 'per_page' ) : 25 ) ) ),
		);
		if ( '' === $q['view'] ) {
			$q['view'] = 'active';
		}
		list( $rows, $total ) = Tickets::query( $q );
		$items                = array();
		foreach ( $rows as $row ) {
			$items[] = Tickets::shape( $row );
		}
		if ( 'overdue' === $r->get_param( 'only' ) ) {
			$items = array_values(
				array_filter(
					$items,
					function ( $t ) {
						return in_array( 'breached', array( $t['timers']['response']['state'], $t['timers']['resolution']['state'] ), true );
					}
				)
			);
		}
		$res = $this->ok(
			array(
				'items'    => $items,
				'total'    => $total,
				'page'     => $q['page'],
				'per_page' => $q['per_page'],
				'pages'    => (int) ceil( $total / $q['per_page'] ),
			)
		);
		$res->header( 'X-WP-Total', (string) $total );
		return $res;
	}

	/**
	 * Create.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( $r ) {
		$id = Tickets::create(
			array(
				'subject'     => (string) $r->get_param( 'subject' ),
				'description' => (string) $r->get_param( 'description' ),
				'priority'    => sanitize_key( (string) $r->get_param( 'priority' ) ),
				'category'    => sanitize_key( (string) $r->get_param( 'category' ) ),
				'assignee_id' => absint( $r->get_param( 'assignee_id' ) ),
				'snapshot'    => (bool) $r->get_param( 'snapshot' ),
				'attachments' => is_array( $r->get_param( 'attachments' ) ) ? $r->get_param( 'attachments' ) : array(),
				'source'      => 'admin',
			)
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return $this->ticket_payload( $id );
	}

	/**
	 * One ticket with messages.
	 *
	 * @param int $id Id.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function ticket_payload( $id ) {
		$row = Tickets::get( $id );
		if ( ! $row ) {
			return $this->error( 'care_missing', __( 'That ticket does not exist.', 'helix' ), 404 );
		}
		$data             = Tickets::shape( $row );
		$data['messages'] = Tickets::messages( $id, true );
		$data['snapshot'] = $row['snapshot'] ? json_decode( $row['snapshot'], true ) : null;
		return $this->ok( $data );
	}

	/**
	 * Get.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function ticket( $r ) {
		return $this->ticket_payload( (int) $r['id'] );
	}

	/**
	 * Update fields.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( $r ) {
		$in = array();
		foreach ( array( 'status', 'priority', 'category' ) as $k ) {
			if ( null !== $r->get_param( $k ) ) {
				$in[ $k ] = sanitize_key( (string) $r->get_param( $k ) );
			}
		}
		if ( null !== $r->get_param( 'assignee_id' ) ) {
			$in['assignee_id'] = absint( $r->get_param( 'assignee_id' ) );
		}
		$res = Tickets::update( (int) $r['id'], $in );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return $this->ticket_payload( (int) $r['id'] );
	}

	/**
	 * Add a reply or internal note.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function message( $r ) {
		$kind = 'note' === $r->get_param( 'kind' ) ? 'note' : 'reply';
		$side = 'agency' === $r->get_param( 'side' ) ? 'agency' : 'client';
		$res  = Tickets::add_message(
			(int) $r['id'],
			array(
				'kind'        => $kind,
				'side'        => $side,
				'body'        => (string) $r->get_param( 'body' ),
				'attachments' => is_array( $r->get_param( 'attachments' ) ) ? $r->get_param( 'attachments' ) : array(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$status = sanitize_key( (string) $r->get_param( 'status' ) );
		if ( $status ) {
			Tickets::update( (int) $r['id'], array( 'status' => $status ) );
		}
		return $this->ticket_payload( (int) $r['id'] );
	}

	/**
	 * Upload one attachment (multipart field "file").
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function upload( $r ) {
		$files = $r->get_file_params();
		if ( empty( $files['file'] ) || ! is_array( $files['file'] ) ) {
			return $this->error( 'care_upload', __( 'Choose a file to attach.', 'helix' ), 400 );
		}
		$meta = Attachments::store( $files['file'], (int) $this->feature->setting( 'max_upload_mb', 5 ) );
		return is_wp_error( $meta ) ? $meta : $this->ok( $meta );
	}

	/**
	 * Download an attachment (streams and exits).
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_Error|void
	 */
	public function download( $r ) {
		return Attachments::stream( (string) $r['file'] );
	}

	/**
	 * Save feature settings.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response
	 */
	public function save_settings( $r ) {
		$in       = (array) $r->get_json_params();
		$defaults = $this->feature->settings_defaults();
		$clean    = array();
		foreach ( $in as $k => $v ) {
			if ( ! array_key_exists( $k, $defaults ) ) {
				continue;
			}
			switch ( $k ) {
				case 'agency_email':
					$clean[ $k ] = sanitize_email( (string) $v );
					break;
				case 'banner_mode':
					$clean[ $k ] = 'ccpa' === $v ? 'ccpa' : 'gdpr';
					break;
				case 'banner_position':
					$clean[ $k ] = in_array( $v, array( 'bottom', 'bottom-left', 'bottom-right' ), true ) ? $v : 'bottom';
					break;
				case 'color_bg':
				case 'color_text':
				case 'color_accent':
					$hex         = sanitize_hex_color( (string) $v );
					$clean[ $k ] = $hex ? $hex : $defaults[ $k ];
					break;
				case 'banner_title':
				case 'agency_name':
					$clean[ $k ] = substr( sanitize_text_field( (string) $v ), 0, 120 );
					break;
				case 'banner_message':
					$clean[ $k ] = substr( sanitize_textarea_field( (string) $v ), 0, 600 );
					break;
				case 'max_upload_mb':
					$clean[ $k ] = max( 1, min( 20, (int) $v ) );
					break;
				case 'consent_retention':
					$clean[ $k ] = max( 30, min( 3650, (int) $v ) );
					break;
				case 'consent_expiry':
					$clean[ $k ] = max( 1, min( 395, (int) $v ) );
					break;
				case 'banner_version':
				case 'policy_page':
					$clean[ $k ] = max( 0, (int) $v );
					break;
				default:
					$clean[ $k ] = is_bool( $defaults[ $k ] ) ? (bool) $v : $v;
			}
		}
		// Output-buffer rewriting is never enabled on WordPress.com.
		if ( Http::is_wpcom() ) {
			$clean['block_buffer'] = false;
		}
		$this->feature->update_settings( array_merge( $this->feature->settings(), $clean ) );
		return $this->summary();
	}

	/**
	 * Save SLA policy.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response
	 */
	public function save_sla( $r ) {
		Sla::save( (array) $r->get_json_params() );
		return $this->summary();
	}

	/**
	 * Create a new inbound secret; returned once, only its hash is stored.
	 *
	 * @return \WP_REST_Response
	 */
	public function rotate_secret() {
		$secret = 'hlxc_' . bin2hex( random_bytes( 24 ) );
		update_option( self::SECRET_OPTION, hash( 'sha256', $secret ), false );
		return $this->ok(
			array(
				'secret' => $secret,
				'url'    => rest_url( 'helix/v1/care/inbound' ),
			)
		);
	}

	/**
	 * Inbound permission: enabled + valid token header (X-Helix-Care-Token) + rate limit.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return bool|\WP_Error
	 */
	public function inbound_permission( $r ) {
		if ( ! $this->feature->setting( 'inbound_enabled', false ) ) {
			return new \WP_Error( 'care_inbound_off', 'Inbound replies are turned off.', array( 'status' => 404 ) );
		}
		$stored = (string) get_option( self::SECRET_OPTION, '' );
		$given  = (string) $r->get_header( 'x_helix_care_token' );
		$key    = 'helix_care_inbound_rl';
		$n      = (int) get_transient( $key );
		if ( $n >= 120 ) {
			return new \WP_Error( 'care_rate', 'Too many requests.', array( 'status' => 429 ) );
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		if ( '' === $stored || '' === $given || ! hash_equals( $stored, hash( 'sha256', $given ) ) ) {
			return new \WP_Error( 'care_inbound_auth', 'Invalid token.', array( 'status' => 401 ) );
		}
		return true;
	}

	/**
	 * Inbound reply: { ticket: "HLX-TKT-000012", body, author, status?, note? }.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function inbound( $r ) {
		$id  = Tickets::parse_number( (string) $r->get_param( 'ticket' ) );
		$row = $id ? Tickets::get( $id ) : null;
		if ( ! $row ) {
			return $this->error( 'care_missing', 'Unknown ticket.', 404 );
		}
		$agency = (string) $this->feature->setting( 'agency_name', '' );
		$author = sanitize_text_field( (string) $r->get_param( 'author' ) );
		$res    = Tickets::add_message(
			$id,
			array(
				'kind'        => $r->get_param( 'note' ) ? 'note' : 'reply',
				'side'        => 'agency',
				'author_id'   => 0,
				'author_name' => '' !== $author ? $author : ( '' !== $agency ? $agency : __( 'Agency', 'helix' ) ),
				'body'        => (string) $r->get_param( 'body' ),
			),
			false
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$status = sanitize_key( (string) $r->get_param( 'status' ) );
		if ( in_array( $status, Tickets::STATUSES, true ) ) {
			Tickets::update( $id, array( 'status' => $status ) );
		} elseif ( 'open' === $row['status'] ) {
			Tickets::update( $id, array( 'status' => 'pending' ) );
		}
		Delivery::agency_replied( Tickets::get( $id ) );
		return $this->ok(
			array(
				'ok'         => true,
				'message_id' => (int) $res,
				'ticket'     => Tickets::number( $id ),
			)
		);
	}

	/**
	 * Privacy overview: scan, job, consent summary, policy page.
	 *
	 * @return \WP_REST_Response
	 */
	public function privacy() {
		global $wpdb;
		$scan   = CookieScanner::last();
		$job_id = (int) get_option( 'helix_care_scan_job', 0 );
		$job    = $job_id ? Jobs::status( $job_id ) : null;
		$policy = (int) get_option( 'wp_page_for_privacy_policy' );
		$t      = Consent::table();
		$ready  = $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) );
		$pages  = array();
		foreach ( get_pages(
			array(
				'number' => 200,
				'sort_column' => 'post_title',
			)
		) as $p ) {
			$pages[] = array(
				'value' => (int) $p->ID,
				'label' => $p->post_title ? $p->post_title : __( '(no title)', 'helix' ),
			);
		}
		return $this->ok(
			array_merge(
				$this->settings_payload(),
				array(
					'scan'          => $scan,
					'cookies'       => CookieScanner::cookie_list(),
					'pre_consent'   => CookieScanner::pre_consent_tracking(),
					'unblocked'     => CookieScanner::unblocked_trackers(),
					'job'           => $job && in_array( $job['status'], array( 'queued', 'running' ), true ) ? $job : null,
					'scan_urls'     => CookieScanner::urls(),
					'consent'       => $ready ? Consent::summary() : null,
					'policy'        => array(
						'id'        => $policy,
						'published' => $policy && 'publish' === get_post_status( $policy ),
						'title'     => $policy ? get_the_title( $policy ) : '',
						'edit'      => $policy ? get_edit_post_link( $policy, 'raw' ) : admin_url( 'options-privacy.php' ),
						'url'       => $policy ? get_permalink( $policy ) : '',
					),
					'pages'         => $pages,
					'categories'    => CookieDb::categories(),
					'db_size'       => count( CookieDb::cookies() ) + count( CookieDb::scripts() ),
					'jetpack_block' => class_exists( 'Jetpack' ),
					'host'          => array(
						'wpcom' => Http::is_wpcom(),
						'local' => Http::is_local(),
					),
				)
			)
		);
	}

	/**
	 * Start a server-side scan.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function scan() {
		$id = CookieScanner::start();
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_option( 'helix_care_scan_job', (int) $id, false );
		return $this->ok( array( 'job' => Jobs::status( (int) $id ) ) );
	}

	/**
	 * Save a browser-side scan.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response
	 */
	public function browser_scan( $r ) {
		$cookies = is_array( $r->get_param( 'cookies' ) ) ? $r->get_param( 'cookies' ) : array();
		$scripts = is_array( $r->get_param( 'scripts' ) ) ? $r->get_param( 'scripts' ) : array();
		$pages   = is_array( $r->get_param( 'pages' ) ) ? $r->get_param( 'pages' ) : array();
		CookieScanner::save_browser( array_map( 'strval', $cookies ), array_map( 'strval', $scripts ), array_map( 'strval', $pages ) );
		return $this->privacy();
	}

	/**
	 * Override a cookie's category/purpose (or clear the override).
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function override( $r ) {
		$name = preg_replace( '/[^A-Za-z0-9!#$%&\'*+\-.^_`|~:]/', '', (string) $r->get_param( 'name' ) );
		if ( '' === $name ) {
			return $this->error( 'care_cookie', __( 'Cookie name missing.', 'helix' ), 400 );
		}
		$all = get_option( 'helix_care_cookie_overrides', array() );
		$all = is_array( $all ) ? $all : array();
		if ( $r->get_param( 'reset' ) ) {
			unset( $all[ $name ] );
		} else {
			$cat = sanitize_key( (string) $r->get_param( 'category' ) );
			if ( ! in_array( $cat, array( 'necessary', 'preferences', 'statistics', 'marketing' ), true ) ) {
				return $this->error( 'care_cookie_cat', __( 'Choose a category.', 'helix' ), 400 );
			}
			$all[ $name ] = array(
				'category' => $cat,
				'provider' => substr( sanitize_text_field( (string) $r->get_param( 'provider' ) ), 0, 80 ),
				'purpose'  => substr( sanitize_text_field( (string) $r->get_param( 'purpose' ) ), 0, 240 ),
				'duration' => substr( sanitize_text_field( (string) $r->get_param( 'duration' ) ), 0, 40 ),
			);
		}
		update_option( 'helix_care_cookie_overrides', array_slice( $all, 0, 500, true ), false );
		return $this->privacy();
	}

	/**
	 * Consent records.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response
	 */
	public function consents( $r ) {
		$per                  = max( 1, min( 100, absint( $r->get_param( 'per_page' ) ? $r->get_param( 'per_page' ) : 25 ) ) );
		$page                 = max( 1, absint( $r->get_param( 'page' ) ) );
		list( $rows, $total ) = Consent::query(
			array(
				'page'     => $page,
				'per_page' => $per,
				'choice'   => sanitize_key( (string) $r->get_param( 'choice' ) ),
				'q'        => preg_replace( '/[^a-f0-9]/', '', strtolower( (string) $r->get_param( 'q' ) ) ),
			)
		);
		$res = $this->ok(
			array(
				'items'    => $rows,
				'total'    => $total,
				'page'     => $page,
				'per_page' => $per,
				'pages'    => (int) ceil( $total / $per ),
			)
		);
		$res->header( 'X-WP-Total', (string) $total );
		return $res;
	}

	/**
	 * CSV export (returned as JSON { filename, csv } so the app can download it with the nonce).
	 *
	 * @return \WP_REST_Response
	 */
	public function export() {
		return $this->ok(
			array(
				'filename' => 'consent-records-' . gmdate( 'Y-m-d' ) . '.csv',
				'csv'      => Consent::csv(),
			)
		);
	}

	/**
	 * Public consent record.
	 *
	 * @param \WP_REST_Request $r Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function record_consent( $r ) {
		$res = Consent::record( (array) $r->get_json_params() );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return $this->ok( array( 'ok' => true ) );
	}
}
