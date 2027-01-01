<?php
/**
 * REST routes helix/v1/uptime/*, all behind helix_manage (cookie auth + wp_rest nonce).
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

use Helix\Core\Events;
use Helix\Helpers\Http;
use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Controller.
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
		$id_arg = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);
		$this->route( '/uptime/summary', 'GET', array( $this, 'summary' ) );
		$this->route(
			'/uptime/monitors/(?P<id>\d+)',
			'GET',
			array( $this, 'monitor' ),
			array_merge(
				$id_arg,
				array(
					'range' => array(
						'type'    => 'string',
						'enum'    => array( '24h', '7d', '30d', '90d' ),
						'default' => '24h',
					),
				)
			)
		);
		$this->route( '/uptime/monitors', 'POST', array( $this, 'create' ), $this->monitor_args( true ) );
		$this->route( '/uptime/monitors/(?P<id>\d+)', 'POST', array( $this, 'update' ), array_merge( $id_arg, $this->monitor_args( false ) ) );
		$this->route( '/uptime/monitors/(?P<id>\d+)', 'DELETE', array( $this, 'delete' ), $id_arg );
		$this->route( '/uptime/monitors/(?P<id>\d+)/check', 'POST', array( $this, 'check' ), $id_arg );
		$this->route( '/uptime/sync', 'POST', array( $this, 'sync' ) );
		$this->route(
			'/uptime/incidents',
			'GET',
			array( $this, 'incidents' ),
			array_merge(
				$this->pagination_args(),
				array(
					'monitor' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'state'   => array(
						'type'    => 'string',
						'enum'    => array( '', 'open', 'closed' ),
						'default' => '',
					),
					'cause'   => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_key',
					),
				)
			)
		);
		$this->route( '/uptime/settings', 'POST', array( $this, 'save_settings' ), $this->settings_args() );
		$this->route(
			'/uptime/secrets',
			'POST',
			array( $this, 'save_secrets' ),
			array(
				'robot_key'    => array(
					'type'              => 'string',
					'sanitize_callback' => array( $this, 'clean_secret' ),
				),
				'twilio_sid'   => array(
					'type'              => 'string',
					'sanitize_callback' => array( $this, 'clean_secret' ),
				),
				'twilio_token' => array(
					'type'              => 'string',
					'sanitize_callback' => array( $this, 'clean_secret' ),
				),
				'twilio_from'  => array(
					'type'              => 'string',
					'sanitize_callback' => array( $this, 'clean_secret' ),
				),
				'clear'        => array(
					'type'    => 'string',
					'enum'    => array( '', 'robot', 'twilio' ),
					'default' => '',
				),
			)
		);
		$this->route(
			'/uptime/robot/monitors',
			'POST',
			array( $this, 'robot_create' ),
			array(
				'url'  => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'esc_url_raw',
				),
				'name' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);
		$this->route(
			'/uptime/test',
			'POST',
			array( $this, 'test' ),
			array(
				'channel' => array(
					'type'     => 'string',
					'enum'     => array( 'email', 'sms', 'channels' ),
					'required' => true,
				),
			)
		);
	}

	/**
	 * Trim a pasted secret (no other changes: secrets may contain any printable character).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public function clean_secret( $value ) {
		return substr( trim( preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $value ) ), 0, 200 );
	}

	/**
	 * Monitor args.
	 *
	 * @param bool $create Creating.
	 * @return array
	 */
	private function monitor_args( $create ) {
		$args = array(
			'name'         => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'interval'     => array(
				'type' => 'integer',
				'enum' => array( 1, 5, 15 ),
			),
			'keyword'      => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'keyword_mode' => array(
				'type' => 'string',
				'enum' => array( 'none', 'present', 'absent' ),
			),
			'enabled'      => array( 'type' => 'boolean' ),
			'is_public'    => array( 'type' => 'boolean' ),
			'public_label' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
		if ( $create ) {
			$args['url'] = array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'esc_url_raw',
			);
		}
		return $args;
	}

	/**
	 * Settings args.
	 *
	 * @return array
	 */
	private function settings_args() {
		$bool = array( 'type' => 'boolean' );
		return array(
			'hub_monitoring'   => $bool,
			'default_interval' => array(
				'type' => 'integer',
				'enum' => array( 1, 5, 15 ),
			),
			'timeout'          => array(
				'type'    => 'integer',
				'minimum' => 3,
				'maximum' => 30,
			),
			'fail_threshold'   => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 5,
			),
			'slow_ms'          => array(
				'type'    => 'integer',
				'minimum' => 500,
				'maximum' => 20000,
			),
			'ssl_warn_days'    => array(
				'type'    => 'integer',
				'minimum' => 2,
				'maximum' => 60,
			),
			'heartbeat'        => $bool,
			'robot_enabled'    => $bool,
			'alert_channels'   => $bool,
			'alert_email'      => $bool,
			'alert_emails'     => array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'clean_emails' ),
			),
			'alert_sms'        => $bool,
			'sms_to'           => array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'clean_phones' ),
			),
			'sms_ssl'          => $bool,
			'alert_recovery'   => $bool,
			'alert_ssl'        => $bool,
			'quiet_enabled'    => $bool,
			'quiet_start'      => array(
				'type'    => 'string',
				'pattern' => '^([01]?\d|2[0-3]):[0-5]\d$',
			),
			'quiet_end'        => array(
				'type'    => 'string',
				'pattern' => '^([01]?\d|2[0-3]):[0-5]\d$',
			),
			'status_block'     => $bool,
		);
	}

	/**
	 * Clean an email list.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public function clean_emails( $value ) {
		$out = array();
		foreach ( preg_split( '/[\s,;]+/', (string) $value ) as $e ) {
			$e = sanitize_email( $e );
			if ( is_email( $e ) ) {
				$out[] = $e;
			}
		}
		return implode( ', ', array_slice( array_unique( $out ), 0, 10 ) );
	}

	/**
	 * Clean a phone list.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public function clean_phones( $value ) {
		return implode( ', ', array_slice( Logic::phones( (string) $value ), 0, 5 ) );
	}

	/**
	 * Hub feature on and this site acting as a hub?
	 *
	 * @return array available, sites
	 */
	private function hub_info() {
		$sites = Engine::hub_sites();
		return array(
			'available' => null !== $sites,
			'sites'     => is_array( $sites ) ? count( $sites ) : 0,
		);
	}

	/**
	 * Settings for the UI (no secrets).
	 *
	 * @return array
	 */
	private function settings_out() {
		$s = $this->feature->settings();
		unset( $s['enabled'] );
		return $s;
	}

	/**
	 * GET summary.
	 *
	 * @return \WP_REST_Response
	 */
	public function summary() {
		$s        = $this->feature->settings();
		$monitors = Repo::ready() ? Repo::monitors() : array();
		$ids      = array();
		foreach ( $monitors as $m ) {
			if ( 'robot' !== $m['source'] ) {
				$ids[] = (int) $m['id'];
			}
		}
		$sparks = Repo::ready() ? Repo::sparklines( $ids ) : array();
		$items  = array();
		$counts = array(
			'up'      => 0,
			'down'    => 0,
			'pending' => 0,
			'paused'  => 0,
		);
		$sum    = 0.0;
		$n      = 0;
		foreach ( $monitors as $m ) {
			$p = Repo::present( $m, 'robot' === $m['source'] ? null : ( isset( $sparks[ (int) $m['id'] ] ) ? $sparks[ (int) $m['id'] ] : array() ) );
			if ( 'hub' === $m['source'] && empty( $s['hub_monitoring'] ) ) {
				$p['status']        = 'paused';
				$p['paused_reason'] = 'hub_off';
			}
			$k = isset( $counts[ $p['status'] ] ) ? $p['status'] : 'pending';
			++$counts[ $k ];
			if ( null !== $p['uptime']['30d']['pct'] ) {
				$sum += (float) $p['uptime']['30d']['pct'];
				++$n;
			}
			$items[] = $p;
		}
		$state  = Engine::state();
		$vault  = Vault::describe();
		$secret = array(
			'robot'  => $vault['robot_key'],
			'twilio' => array(
				'sid'   => $vault['twilio_sid'],
				'token' => $vault['twilio_token'],
				'from'  => $vault['twilio_from'],
			),
		);
		return $this->ok(
			array(
				'monitors'   => $items,
				'counts'     => $counts,
				'avg_30d'    => $n ? round( $sum / $n, 3 ) : null,
				'open'       => Repo::ready() ? Repo::open_count() : 0,
				'heartbeat'  => Heartbeat::state( ! empty( $s['heartbeat'] ) ),
				'hub'        => $this->hub_info(),
				'robot'      => Robot::state(),
				'secrets'    => $secret,
				'encryption' => Vault::available(),
				'settings'   => $this->settings_out(),
				'quiet_now'  => Alerts::quiet_now( $s ),
				'last_tick'  => ! empty( $state['tick'] ) ? gmdate( 'c', (int) $state['tick'] ) : null,
				'next_tick'  => wp_next_scheduled( Feature::TICK_HOOK ) ? gmdate( 'c', (int) wp_next_scheduled( Feature::TICK_HOOK ) ) : null,
				'recipients' => Alerts::recipients( $s ),
				'user_agent' => Checker::user_agent(),
				'agency'     => class_exists( '\Helix\Features\Agency\Dispatcher' ),
				'host'       => array(
					'wpcom' => Http::is_wpcom(),
					'local' => Http::is_local(),
				),
				'status'     => StatusBlock::data(),
			)
		);
	}

	/**
	 * Load a monitor or 404.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return array|\WP_Error
	 */
	private function load( $req ) {
		$m = Repo::ready() ? Repo::monitor( (int) $req['id'] ) : null;
		return $m ? $m : $this->error( 'helix_uptime_not_found', __( 'Monitor not found.', 'helix' ), 404 );
	}

	/**
	 * GET one monitor with chart data.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function monitor( $req ) {
		$m = $this->load( $req );
		if ( is_wp_error( $m ) ) {
			return $m;
		}
		$range = (string) $req['range'];
		$out   = Repo::present( $m );
		if ( 'hub' === $m['source'] && ! $this->feature->setting( 'hub_monitoring', false ) ) {
			$out['status']        = 'paused';
			$out['paused_reason'] = 'hub_off';
		}
		$meta  = Repo::meta( $m );
		if ( 'robot' === $m['source'] ) {
			$out['series']      = array();
			$out['robot_spark'] = isset( $meta['spark'] ) ? array_map( 'intval', (array) $meta['spark'] ) : array();
		} else {
			$out['series'] = Repo::series( (int) $m['id'], $range );
		}
		$out['range']     = $range;
		$out['checks']    = Repo::recent_checks( (int) $m['id'], 20 );
		$out['incidents'] = Repo::incidents(
			array(
				'monitor'  => (int) $m['id'],
				'page'     => 1,
				'per_page' => 10,
			)
		)['items'];
		$out['child_heartbeat'] = 'hub' === $m['source'] ? $this->child_heartbeat( (int) $m['hub_site_id'] ) : null;
		$avg              = Repo::avg_ms( (int) $m['id'], 24 );
		$out['avg_24h']   = $avg['avg'];
		return $this->ok( $out );
	}

	/**
	 * Child's own heartbeat as last reported to the Hub (needs the helix_hub_child_summary filter
	 * on the child, see CORE_CHANGES.md; null when the child does not report it).
	 *
	 * @param int $site_id Hub site id.
	 * @return string|null ISO time.
	 */
	private function child_heartbeat( $site_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'hlx_hub_sites';
		$wpdb->suppress_errors( true );
		$json = $wpdb->get_var( $wpdb->prepare( "SELECT summary FROM {$table} WHERE id = %d", (int) $site_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( false );
		$data = $json ? json_decode( (string) $json, true ) : null;
		if ( ! is_array( $data ) || empty( $data['uptime']['heartbeat_last'] ) ) {
			return null;
		}
		$ts = strtotime( (string) $data['uptime']['heartbeat_last'] );
		return $ts ? gmdate( 'c', $ts ) : null;
	}

	/**
	 * Apply allowed monitor fields from the request.
	 *
	 * @param \WP_REST_Request $req    Request.
	 * @param array            $m      Current row (empty on create).
	 * @return array
	 */
	private function fields( $req, array $m ) {
		$data   = array();
		$params = $req->get_params();
		if ( isset( $params['name'] ) ) {
			$data['name'] = Logic::clip( (string) $req['name'], 190 );
		}
		if ( isset( $params['interval'] ) ) {
			$data['interval_min'] = (int) $req['interval'];
		}
		if ( isset( $params['keyword'] ) ) {
			$data['keyword'] = Logic::clip( (string) $req['keyword'], 190 );
		}
		if ( isset( $params['keyword_mode'] ) ) {
			$data['keyword_mode'] = (string) $req['keyword_mode'];
		}
		if ( isset( $params['enabled'] ) ) {
			$data['enabled'] = $req['enabled'] ? 1 : 0;
			if ( $data['enabled'] && empty( $m['enabled'] ) ) {
				$data['next_check_at'] = Repo::now();
			}
		}
		if ( isset( $params['is_public'] ) ) {
			$data['is_public'] = $req['is_public'] ? 1 : 0;
		}
		if ( isset( $params['public_label'] ) ) {
			$data['public_label'] = Logic::clip( (string) $req['public_label'], 100 );
		}
		if ( isset( $data['keyword_mode'] ) && 'none' !== $data['keyword_mode'] && '' === ( isset( $data['keyword'] ) ? $data['keyword'] : (string) ( isset( $m['keyword'] ) ? $m['keyword'] : '' ) ) ) {
			$data['keyword_mode'] = 'none';
		}
		return $data;
	}

	/**
	 * POST create a URL monitor.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( $req ) {
		if ( ! Repo::ready() ) {
			return $this->error( 'helix_uptime_not_ready', __( 'Uptime tables are not installed yet. Reload the page.', 'helix' ), 503 );
		}
		$url = trim( (string) $req['url'] );
		$dns = Checker::resolve( $url );
		if ( '' === $url || ! $dns['ok'] ) {
			return $this->error( 'helix_uptime_bad_url', '' !== $url ? $dns['error'] : __( 'Enter a public http or https address.', 'helix' ), 400 );
		}
		if ( Repo::find_url( 'url', $url ) ) {
			return $this->error( 'helix_uptime_exists', __( 'This address is already monitored.', 'helix' ), 409 );
		}
		$data = array_merge(
			array(
				'source'       => 'url',
				'url'          => $url,
				'name'         => (string) wp_parse_url( $url, PHP_URL_HOST ),
				'interval_min' => (int) $this->feature->setting( 'default_interval', 5 ),
			),
			$this->fields( $req, array() )
		);
		$id   = Repo::insert_monitor( $data );
		if ( ! $id ) {
			return $this->error( 'helix_uptime_limit', __( 'The monitor could not be saved (limit reached or database error).', 'helix' ), 500 );
		}
		$this->feature->sync_schedule();
		Events::emit( 'settings.uptime_monitor_added', 'info', __( 'Uptime monitor added', 'helix' ), array( 'url' => $url ) );
		$m = Engine::check_now( Repo::monitor( $id ), $this->feature->settings() );
		StatusBlock::flush();
		return $this->ok( Repo::present( $m ) );
	}

	/**
	 * POST update.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( $req ) {
		$m = $this->load( $req );
		if ( is_wp_error( $m ) ) {
			return $m;
		}
		$data = $this->fields( $req, $m );
		if ( 'robot' === $m['source'] ) {
			// Robot monitors are configured in UptimeRobot; only the public summary fields apply here.
			$data = array_intersect_key( $data, array_flip( array( 'is_public', 'public_label', 'enabled' ) ) );
		}
		if ( $data ) {
			Repo::update_monitor( (int) $m['id'], $data );
		}
		$this->feature->sync_schedule();
		StatusBlock::flush();
		return $this->ok( Repo::present( Repo::monitor( (int) $m['id'] ) ) );
	}

	/**
	 * DELETE (address monitors; hub monitors follow the Hub list, robot monitors UptimeRobot).
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( $req ) {
		$m = $this->load( $req );
		if ( is_wp_error( $m ) ) {
			return $m;
		}
		if ( 'url' !== $m['source'] ) {
			return $this->error( 'helix_uptime_managed', 'hub' === $m['source'] ? __( 'Hub sites are monitored while they are connected. Pause the monitor, or remove the site from Hub.', 'helix' ) : __( 'Remove this monitor in UptimeRobot; Helix follows your UptimeRobot account.', 'helix' ), 400 );
		}
		Repo::delete_monitor( (int) $m['id'] );
		$this->feature->sync_schedule();
		StatusBlock::flush();
		Events::emit( 'settings.uptime_monitor_removed', 'info', __( 'Uptime monitor removed', 'helix' ), array( 'url' => (string) $m['url'] ) );
		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * POST check now.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function check( $req ) {
		$m = $this->load( $req );
		if ( is_wp_error( $m ) ) {
			return $m;
		}
		if ( 'robot' === $m['source'] ) {
			$res = Engine::sync_robot( $this->feature->settings() );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$m = Repo::monitor( (int) $m['id'] );
			return $this->ok( $m ? Repo::present( $m ) : array( 'deleted' => true ) );
		}
		$key = 'helix_uptime_check_' . (int) $m['id'];
		if ( get_transient( $key ) ) {
			return $this->error( 'helix_uptime_rate', __( 'This monitor was checked a few seconds ago. Try again in a moment.', 'helix' ), 429 );
		}
		set_transient( $key, 1, 10 );
		$m = Engine::check_now( $m, $this->feature->settings() );
		return $this->ok( Repo::present( $m ) );
	}

	/**
	 * POST sync (hub list + UptimeRobot).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function sync() {
		if ( ! Repo::ready() ) {
			return $this->error( 'helix_uptime_not_ready', __( 'Uptime tables are not installed yet. Reload the page.', 'helix' ), 503 );
		}
		$s   = $this->feature->settings();
		$out = array(
			'hub'   => null,
			'robot' => null,
		);
		if ( ! empty( $s['hub_monitoring'] ) ) {
			$out['hub'] = Engine::sync_hub( $s );
		}
		if ( ! empty( $s['robot_enabled'] ) ) {
			$res          = Engine::sync_robot( $s );
			$out['robot'] = is_wp_error( $res ) ? array( 'error' => $res->get_error_message() ) : array(
				'monitors'  => $res['monitors'],
				'incidents' => $res['incidents'],
			);
		}
		$this->feature->sync_schedule();
		StatusBlock::flush();
		return $this->ok( $out );
	}

	/**
	 * GET incidents.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function incidents( $req ) {
		if ( ! Repo::ready() ) {
			return $this->ok(
				array(
					'items'    => array(),
					'total'    => 0,
					'page'     => 1,
					'per_page' => 25,
					'pages'    => 0,
				)
			);
		}
		$res  = Repo::incidents(
			array(
				'page'     => (int) $req['page'],
				'per_page' => (int) $req['per_page'],
				'monitor'  => (int) $req['monitor'],
				'state'    => (string) $req['state'],
				'cause'    => (string) $req['cause'],
			)
		);
		$resp = $this->ok( $res );
		if ( $resp instanceof \WP_REST_Response ) {
			$resp->header( 'X-WP-Total', (string) $res['total'] );
		}
		return $resp;
	}

	/**
	 * POST settings.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function save_settings( $req ) {
		$values = array();
		foreach ( array_keys( $this->feature->settings_defaults() ) as $k ) {
			if ( null !== $req->get_param( $k ) ) {
				$values[ $k ] = $req->get_param( $k );
			}
		}
		$before = $this->feature->settings();
		$this->feature->update_settings( $values );
		$after = $this->feature->settings();
		$changed = array();
		foreach ( $after as $k => $v ) {
			if ( ! isset( $before[ $k ] ) || $before[ $k ] !== $v ) {
				$changed[] = $k;
			}
		}
		if ( $changed ) {
			Events::emit(
				'settings.updated',
				'info',
				__( 'Uptime settings changed', 'helix' ),
				array(
					'feature' => 'uptime',
					'keys' => $changed,
				)
			);
		}
		if ( ! empty( $after['hub_monitoring'] ) && empty( $before['hub_monitoring'] ) && Repo::ready() ) {
			Engine::sync_hub( $after );
		}
		return $this->summary();
	}

	/**
	 * POST secrets (verify the UptimeRobot key before storing it).
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_secrets( $req ) {
		if ( ! Vault::available() ) {
			return $this->error( 'helix_uptime_no_crypto', __( 'This server has neither libsodium nor OpenSSL, so Helix cannot store keys safely.', 'helix' ), 500 );
		}
		$clear = (string) $req['clear'];
		if ( 'robot' === $clear ) {
			Vault::set( 'robot_key', '' );
			$this->feature->update_settings( array( 'robot_enabled' => false ) );
			foreach ( Repo::ready() ? Repo::monitors( array( 'source' => 'robot' ) ) : array() as $m ) {
				Repo::delete_monitor( (int) $m['id'] );
			}
			delete_option( Robot::STATE );
			$this->feature->sync_schedule();
			return $this->summary();
		}
		if ( 'twilio' === $clear ) {
			foreach ( array( 'twilio_sid', 'twilio_token', 'twilio_from' ) as $k ) {
				Vault::set( $k, '' );
			}
			$this->feature->update_settings( array( 'alert_sms' => false ) );
			return $this->summary();
		}
		$robot = (string) $req['robot_key'];
		if ( '' !== $robot ) {
			if ( ! preg_match( '/^[A-Za-z0-9_-]{10,100}$/', $robot ) ) {
				return $this->error( 'helix_uptime_robot_key', __( 'That does not look like an UptimeRobot API key.', 'helix' ), 400 );
			}
			$check = Robot::verify( $robot );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			Vault::set( 'robot_key', $robot );
			$this->feature->update_settings( array( 'robot_enabled' => true ) );
			$this->feature->sync_schedule();
		}
		$sid = (string) $req['twilio_sid'];
		if ( '' !== $sid ) {
			if ( ! preg_match( '/^AC[a-f0-9]{32}$/i', $sid ) ) {
				return $this->error( 'helix_uptime_twilio_sid', __( 'A Twilio Account SID starts with AC followed by 32 letters and digits.', 'helix' ), 400 );
			}
			Vault::set( 'twilio_sid', $sid );
		}
		$token = (string) $req['twilio_token'];
		if ( '' !== $token ) {
			if ( ! preg_match( '/^[A-Za-z0-9]{16,64}$/', $token ) ) {
				return $this->error( 'helix_uptime_twilio_token', __( 'That does not look like a Twilio Auth Token.', 'helix' ), 400 );
			}
			Vault::set( 'twilio_token', $token );
		}
		$from = (string) $req['twilio_from'];
		if ( '' !== $from ) {
			$phones = Logic::phones( $from );
			$is_msg = (bool) preg_match( '/^MG[a-f0-9]{32}$/i', $from );
			if ( ! $phones && ! $is_msg ) {
				return $this->error( 'helix_uptime_twilio_from', __( 'Enter the sender as an international number (+15551234567) or a Messaging Service SID (MG…).', 'helix' ), 400 );
			}
			Vault::set( 'twilio_from', $is_msg ? $from : $phones[0] );
		}
		Events::emit( 'settings.updated', 'info', __( 'Uptime integration keys changed', 'helix' ), array( 'feature' => 'uptime' ) );
		return $this->summary();
	}

	/**
	 * POST create a monitor in UptimeRobot, then sync.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function robot_create( $req ) {
		$url = (string) $req['url'];
		$dns = Checker::resolve( $url );
		if ( ! $dns['ok'] ) {
			return $this->error( 'helix_uptime_bad_url', $dns['error'], 400 );
		}
		$id = Robot::create( $url, (string) $req['name'], 300 );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		Engine::sync_robot( $this->feature->settings() );
		return $this->summary();
	}

	/**
	 * POST send a test alert through one channel.
	 *
	 * @param \WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function test( $req ) {
		$key = 'helix_uptime_test_' . get_current_user_id();
		if ( get_transient( $key ) ) {
			return $this->error( 'helix_uptime_rate', __( 'Wait a minute before sending another test.', 'helix' ), 429 );
		}
		set_transient( $key, 1, MINUTE_IN_SECONDS );
		$s     = $this->feature->settings();
		$title = __( 'Test alert from Helix uptime monitoring', 'helix' );
		$ch    = (string) $req['channel'];
		if ( 'email' === $ch ) {
			$ok = Alerts::email( $title, __( 'If you can read this, uptime email alerts reach you.', 'helix' ), home_url( '/' ), admin_url( 'admin.php?page=helix&p=/uptime' ), $s );
			return $ok ? $this->ok( array( 'sent' => true ) ) : $this->error( 'helix_uptime_mail', __( 'WordPress could not send the email. Check the site\'s mail setup.', 'helix' ), 500 );
		}
		if ( 'sms' === $ch ) {
			$ok = Alerts::sms( $title, $s );
			if ( true === $ok ) {
				return $this->ok( array( 'sent' => true ) );
			}
			$messages = array(
				'not_configured' => __( 'Add the Twilio Account SID, Auth Token, sender and at least one number to text first.', 'helix' ),
				'bad_sid'        => __( 'The stored Twilio Account SID is not valid.', 'helix' ),
				'rate_limited'   => __( 'The SMS limit of 10 per hour was reached.', 'helix' ),
				'twilio_error'   => __( 'Twilio refused the message. Check the credentials, sender number and balance.', 'helix' ),
			);
			return $this->error( 'helix_uptime_sms', isset( $messages[ $ok ] ) ? $messages[ $ok ] : $messages['twilio_error'], 400 );
		}
		Events::emit( 'uptime.test', 'critical', $title, array( 'kb' => 'uptime.down' ) );
		return $this->ok(
			array(
				'sent' => true,
				'note' => __( 'A test event was sent to every Integrations channel that listens for uptime events.', 'helix' ),
			)
		);
	}
}
