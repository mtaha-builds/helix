<?php
/**
 * REST routes for Shield (helix/v1/shield/*), all behind helix_manage.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

use Helix\Core\Events;
use Helix\Helpers\Http;
use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Controller.
 */
class RestController extends Controller {

	const MODES = array( 'off', 'log', 'block' );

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
		$this->route( '/shield/summary', 'GET', array( $this, 'summary' ) );
		$this->route( '/shield/settings', 'POST', array( $this, 'save_settings' ) );
		$this->route( '/shield/events', 'GET', array( $this, 'events' ), array_merge( $this->pagination_args(), $this->event_args() ) );
		$this->route( '/shield/events/export', 'GET', array( $this, 'export' ), $this->event_args() );
		$this->route( '/shield/lockouts', 'GET', array( $this, 'lockouts' ) );
		$this->route(
			'/shield/lockouts/release',
			'POST',
			array( $this, 'release' ),
			array(
				'ids' => array(
					'type'    => 'array',
					'items'   => array( 'type' => 'integer' ),
					'default' => array(),
				),
				'ip'  => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'all' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		$this->route( '/shield/recovery', 'POST', array( $this, 'recovery' ) );
		$this->route(
			'/shield/loader',
			'POST',
			array( $this, 'loader' ),
			array(
				'action' => array(
					'type'     => 'string',
					'enum'     => array( 'install', 'remove' ),
					'required' => true,
				),
			)
		);
		$this->route(
			'/shield/users',
			'GET',
			array( $this, 'users' ),
			array_merge(
				$this->pagination_args(),
				array(
					'status' => array(
						'type'    => 'string',
						'enum'    => array( '', 'on', 'off' ),
						'default' => '',
					),
					'role'   => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_key',
					),
					'q'      => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				)
			)
		);
		$this->route( '/shield/users/(?P<id>\d+)/reset', 'POST', array( $this, 'reset_user' ) );
		$this->route(
			'/shield/test',
			'POST',
			array( $this, 'test' ),
			array(
				'value' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => array( $this, 'raw_text' ),
				),
				'ip'    => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'ua'    => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);
	}

	/**
	 * Keep a test value as typed (it is only matched, never stored or echoed as HTML).
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	public function raw_text( $v ) {
		return substr( wp_check_invalid_utf8( (string) $v ), 0, 4000 );
	}

	/**
	 * Event filters.
	 *
	 * @return array
	 */
	private function event_args() {
		$csv = array(
			'type'              => 'string',
			'default'           => '',
			'sanitize_callback' => 'sanitize_text_field',
		);
		return array(
			'kind'   => $csv,
			'action' => $csv,
			'rule'   => $csv,
			'ip'     => $csv,
			'q'      => $csv,
			'since'  => array(
				'type'    => 'integer',
				'default' => 0,
				'minimum' => 0,
				'maximum' => 365,
			),
		);
	}

	/**
	 * Query args.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private function query_args( $request ) {
		$list = static function ( $v, $allowed = null ) {
			$items = array_filter( array_map( 'sanitize_key', explode( ',', (string) $v ) ) );
			return $allowed ? array_values( array_intersect( $items, $allowed ) ) : array_values( $items );
		};
		$ips = array_values( array_filter( array_map( array( Ip::class, 'normalize' ), explode( ',', (string) $request['ip'] ) ) ) );
		return array(
			'kind'     => $list( $request['kind'], Store::KINDS ),
			'action'   => $list( $request['action'], Store::ACTIONS ),
			'rule'     => $list( $request['rule'] ),
			'ip'       => $ips,
			'q'        => (string) $request['q'],
			'since'    => (int) $request['since'],
			'page'     => max( 1, (int) $request['page'] ),
			'per_page' => $request['per_page'] ? (int) $request['per_page'] : 25,
		);
	}

	/**
	 * Current admin's IP.
	 *
	 * @return string
	 */
	private function my_ip() {
		return Ip::client( $this->feature->settings() );
	}

	/**
	 * GET /shield/summary.
	 *
	 * @return \WP_REST_Response
	 */
	public function summary() {
		return $this->ok( $this->summary_data() );
	}

	/**
	 * Summary payload.
	 *
	 * @return array
	 */
	private function summary_data() {
		$cfg   = $this->feature->settings();
		$state = Feature::state();
		$roles = array();
		foreach ( wp_roles()->roles as $key => $r ) {
			$roles[] = array(
				'value' => $key,
				'label' => translate_user_role( $r['name'] ),
			);
		}
		$headers = array();
		foreach ( Ip::SOURCES as $key => $server_key ) {
			if ( 'remote_addr' !== $key && ! empty( $_SERVER[ $server_key ] ) ) {
				$headers[ $key ] = Store::clip( sanitize_text_field( wp_unslash( $_SERVER[ $server_key ] ) ), 120 ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
		}
		$uid      = get_current_user_id();
		$me       = wp_get_current_user();
		$loader   = MuLoader::status();
		$wpcom    = Http::is_wpcom();
		$ip       = $this->my_ip();
		$cov      = TwoFactor::admin_coverage( 5 );
		return array(
			'settings'  => $cfg,
			'disabled'  => Feature::disabled_by_constant(),
			'ready'     => Store::ready(),
			'host'      => array(
				'wpcom' => $wpcom,
				'local' => Http::is_local(),
			),
			'ip'        => array(
				'detected'    => $ip,
				'remote_addr' => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				'headers'     => $headers,
				'allowed'     => Ip::in_list( $ip, Firewall::allow_list( $cfg ) ),
			),
			'admin_ips' => isset( $state['admin_ips'] ) && is_array( $state['admin_ips'] ) ? array_values( $state['admin_ips'] ) : array(),
			'recovery'  => Recovery::info(),
			'recovered_at' => ! empty( $state['recovered_at'] ) ? gmdate( 'c', (int) $state['recovered_at'] ) : null,
			'loader'    => array_merge( $loader, array( 'source' => $loader['can_install'] || 'not_writable' === $loader['reason'] ? MuLoader::source() : '' ) ),
			'stats'     => array(
				'blocked_24h'     => Store::count( 'firewall', 'blocked', DAY_IN_SECONDS ) + Store::count( 'rate', 'blocked', DAY_IN_SECONDS ),
				'logged_24h'      => Store::count( 'firewall', 'logged', DAY_IN_SECONDS ) + Store::count( 'rate', 'logged', DAY_IN_SECONDS ),
				'failed_24h'      => Store::count( 'login', 'failed', DAY_IN_SECONDS ),
				'lockouts_active' => count( Store::lockouts() ),
				'blocked_7d'      => Store::count( 'firewall', 'blocked', 7 * DAY_IN_SECONDS ) + Store::count( 'rate', 'blocked', 7 * DAY_IN_SECONDS ),
			),
			'daily'     => Store::daily( 14 ),
			'top'       => Store::top( 7 ),
			'twofa'     => array(
				'admins_total'   => $cov['total'],
				'admins_without' => $cov['without'],
				'admins_sample'  => $cov['users'],
				'me'             => array(
					'enabled'     => TwoFactor::is_enabled( $uid ),
					'required'    => TwoFactor::required( $me, $cfg ),
					'backup_left' => TwoFactor::backup_left( $uid ),
					'profile_url' => admin_url( 'profile.php#helix-2fa' ),
				),
			),
			'roles'     => $roles,
			'since'     => array(
				'firewall_on' => ! empty( $state['firewall_on_since'] ) ? gmdate( 'c', (int) $state['firewall_on_since'] ) : null,
				'log_only'    => ! empty( $state['log_only_since'] ) ? gmdate( 'c', (int) $state['log_only_since'] ) : null,
			),
			'snippets'  => array(
				'constant'        => "define( 'HELIX_DISABLE_SHIELD', true );",
				'uploads_apache'  => "# wp-content/uploads/.htaccess — stop PHP files from running in uploads\n<FilesMatch \"\\.(?i:php\\d?|phtml|phar|pht)$\">\n  Require all denied\n</FilesMatch>",
				'uploads_nginx'   => "# inside the server { } block\nlocation ~* ^/wp-content/uploads/.*\\.(?:php\\d?|phtml|phar|pht)$ {\n  deny all;\n}",
				'trusted_example' => "# One per line. Cloudflare publishes its ranges at cloudflare.com/ips\n173.245.48.0/20\n2400:cb00::/32",
			),
		);
	}

	/**
	 * POST /shield/settings (partial).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_settings( $request ) {
		$in       = (array) $request->get_json_params();
		$defaults = $this->feature->settings_defaults();
		$current  = $this->feature->settings();
		$values   = array();
		foreach ( $in as $key => $value ) {
			if ( ! array_key_exists( $key, $defaults ) ) {
				continue;
			}
			if ( 0 === strpos( $key, 'rule_' ) || in_array( $key, array( 'rate_xmlrpc', 'rate_rest', 'rate_404' ), true ) ) {
				if ( ! in_array( $value, self::MODES, true ) ) {
					/* translators: %s: setting */
					return $this->error( 'helix_invalid', sprintf( __( 'Invalid mode for %s.', 'helix' ), $key ), 400 );
				}
				$values[ $key ] = $value;
			} elseif ( 'ip_source' === $key ) {
				if ( 'auto' !== $value && ! isset( Ip::SOURCES[ $value ] ) ) {
					return $this->error( 'helix_invalid', __( 'Invalid IP source.', 'helix' ), 400 );
				}
				$values[ $key ] = $value;
			} elseif ( in_array( $key, array( 'allow_ips', 'block_ips', 'trusted_proxies' ), true ) ) {
				$text = substr( sanitize_textarea_field( (string) $value ), 0, 60000 );
				$bad  = Ip::invalid_lines( $text );
				if ( $bad ) {
					return new \WP_Error(
						'helix_invalid_ips',
						/* translators: %s: bad entries */
						sprintf( __( 'These lines are not valid IP addresses or ranges: %s', 'helix' ), implode( ', ', $bad ) ),
						array(
							'status' => 400,
							'field'  => $key,
							'lines'  => $bad,
						)
					);
				}
				$values[ $key ] = $text;
			} elseif ( 'twofa_roles' === $key ) {
				$known          = array_keys( wp_roles()->roles );
				$values[ $key ] = array_values( array_intersect( array_map( 'sanitize_key', (array) $value ), $known ) );
			} elseif ( is_bool( $defaults[ $key ] ) ) {
				$values[ $key ] = (bool) rest_sanitize_boolean( $value );
			} elseif ( is_int( $defaults[ $key ] ) ) {
				$values[ $key ] = $this->clamp( $key, (int) $value );
			}
		}
		$next = array_merge( $current, $values );
		$ip   = $this->my_ip();

		// Never let the admin block their own address.
		if ( '' !== $ip && Ip::in_list( $ip, Ip::parse_list( $next['block_ips'] ) ) ) {
			return $this->error( 'helix_self_block', __( 'Your own IP address is in the block list. Remove it first; Helix will not lock you out.', 'helix' ), 400 );
		}

		$blocking = $this->blocking( $next );
		$state    = Feature::state();
		$payload  = array();
		if ( $blocking && '' !== $ip ) {
			$admin_ips = isset( $state['admin_ips'] ) && is_array( $state['admin_ips'] ) ? $state['admin_ips'] : array();
			$known     = wp_list_pluck( $admin_ips, 'ip' );
			if ( ! in_array( $ip, $known, true ) ) {
				$admin_ips[] = array(
					'ip'   => $ip,
					'user' => wp_get_current_user()->user_login,
					'at'   => gmdate( 'c' ),
				);
				$state['admin_ips'] = array_slice( $admin_ips, -10 );
			}
		}
		// Log-only clock for the finding.
		$logging = false;
		foreach ( Feature::RULES as $r ) {
			if ( 'log' === $next[ 'rule_' . $r ] ) {
				$logging = true;
			}
		}
		if ( ! empty( $next['firewall'] ) ) {
			if ( empty( $state['firewall_on_since'] ) ) {
				$state['firewall_on_since'] = time();
			}
			if ( $logging && empty( $state['log_only_since'] ) ) {
				$state['log_only_since'] = time();
			} elseif ( ! $logging ) {
				unset( $state['log_only_since'] );
			}
		} else {
			unset( $state['firewall_on_since'], $state['log_only_since'] );
		}
		update_option( 'helix_shield_state', $state, false );

		$this->feature->update_settings( $values );
		Ip::flush();
		if ( $blocking && ! Recovery::info() ) {
			$payload['recovery_url'] = Recovery::create();
		}
		$changed = array_keys(
			array_filter(
				$values,
				static function ( $v, $k ) use ( $current ) {
					return $current[ $k ] !== $v;
				},
				ARRAY_FILTER_USE_BOTH
			)
		);
		if ( $changed ) {
			Store::log(
				array(
					'kind'       => 'admin',
					'rule'       => 'settings',
					'action'     => 'changed',
					'ip'         => $ip,
					'user_id'    => get_current_user_id(),
					'user_login' => wp_get_current_user()->user_login,
					'detail'     => Store::clip( implode( ', ', $changed ), 250 ),
				)
			);
			if ( class_exists( Events::class ) ) {
				Events::emit( 'shield.settings', 'info', __( 'Shield settings changed', 'helix' ), array( 'changed' => $changed ) );
			}
		}
		return $this->ok( array_merge( $this->summary_data(), $payload ) );
	}

	/**
	 * Whether a settings set can block or lock anyone.
	 *
	 * @param array $s Settings.
	 * @return bool
	 */
	private function blocking( array $s ) {
		if ( ! empty( $s['login_limit'] ) || ! empty( $s['captcha_login'] ) || ! empty( $s['twofa'] ) ) {
			return true;
		}
		if ( empty( $s['firewall'] ) ) {
			return false;
		}
		foreach ( Feature::RULES as $r ) {
			if ( 'block' === $s[ 'rule_' . $r ] ) {
				return true;
			}
		}
		foreach ( Feature::RATES as $r ) {
			if ( 'block' === $s[ 'rate_' . $r ] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Clamp numbers.
	 *
	 * @param string $key Key.
	 * @param int    $v   Value.
	 * @return int
	 */
	private function clamp( $key, $v ) {
		$ranges = array(
			'rate_xmlrpc_limit'  => array( 5, 1000 ),
			'rate_rest_limit'    => array( 20, 5000 ),
			'rate_404_limit'     => array( 5, 1000 ),
			'rate_block_minutes' => array( 1, 1440 ),
			'login_max'          => array( 2, 50 ),
			'login_window'       => array( 1, 1440 ),
			'login_lockout'      => array( 1, 1440 ),
			'captcha_bits'       => array( 12, 22 ),
			'retention_days'     => array( 1, 365 ),
		);
		if ( ! isset( $ranges[ $key ] ) ) {
			return $v;
		}
		return max( $ranges[ $key ][0], min( $ranges[ $key ][1], $v ) );
	}

	/**
	 * GET /shield/events.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function events( $request ) {
		$args = $this->query_args( $request );
		list( $items, $total ) = Store::query( $args );
		return $this->list_response( $items, $total, $args['page'], $args['per_page'] );
	}

	/**
	 * GET /shield/events/export → { filename, csv, rows } (max 10,000 rows).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function export( $request ) {
		$args             = $this->query_args( $request );
		$args['per_page'] = 100;
		$cell             = static function ( $v ) {
			$v = (string) $v;
			if ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
				$v = "'" . $v;
			}
			return '"' . str_replace( '"', '""', $v ) . '"';
		};
		$lines = array( implode( ',', array_map( $cell, array( 'Reference', 'Time (UTC)', 'Kind', 'Rule', 'Action', 'IP', 'Method', 'Address', 'User', 'Detail', 'User agent' ) ) ) );
		$rows  = 0;
		for ( $page = 1; $page <= 100; $page++ ) {
			$args['page']          = $page;
			list( $items, $total ) = Store::query( $args );
			foreach ( $items as $it ) {
				$lines[] = implode( ',', array_map( $cell, array( $it['ref'], gmdate( 'Y-m-d H:i:s', strtotime( $it['created_at'] ) ), $it['kind'], $it['rule'], $it['action'], $it['ip'], $it['method'], $it['uri'], $it['user_login'], $it['detail'], $it['ua'] ) ) );
				++$rows;
			}
			if ( ! $items || $page * $args['per_page'] >= $total ) {
				break;
			}
		}
		return $this->ok(
			array(
				'filename' => 'helix-security-log-' . gmdate( 'Y-m-d' ) . '.csv',
				'rows'     => $rows,
				'csv'      => implode( "\r\n", $lines ) . "\r\n",
			)
		);
	}

	/**
	 * GET /shield/lockouts.
	 *
	 * @return \WP_REST_Response
	 */
	public function lockouts() {
		return $this->ok( array( 'items' => Store::lockouts() ) );
	}

	/**
	 * POST /shield/lockouts/release.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function release( $request ) {
		$ip = Ip::normalize( (string) $request['ip'] );
		$n  = Store::release( (array) $request['ids'], $ip, (bool) $request['all'] );
		if ( $n ) {
			Store::log(
				array(
					'kind'       => 'lockout',
					'rule'       => 'manual',
					'action'     => 'released',
					'ip'         => $this->my_ip(),
					'user_id'    => get_current_user_id(),
					'user_login' => wp_get_current_user()->user_login,
					/* translators: %d: count */
					'detail'     => sprintf( __( '%d lockouts released by an administrator', 'helix' ), $n ),
				)
			);
		}
		return $this->ok(
			array(
				'released' => $n,
				'items'    => Store::lockouts(),
			)
		);
	}

	/**
	 * POST /shield/recovery → { url } shown once.
	 *
	 * @return \WP_REST_Response
	 */
	public function recovery() {
		$url = Recovery::create();
		Store::log(
			array(
				'kind'       => 'admin',
				'rule'       => 'recovery',
				'action'     => 'changed',
				'ip'         => $this->my_ip(),
				'user_id'    => get_current_user_id(),
				'user_login' => wp_get_current_user()->user_login,
				'detail'     => __( 'New recovery link created (the old one stopped working)', 'helix' ),
			)
		);
		return $this->ok(
			array(
				'url'      => $url,
				'recovery' => Recovery::info(),
			)
		);
	}

	/**
	 * POST /shield/loader.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function loader( $request ) {
		$res = 'install' === $request['action'] ? MuLoader::install() : MuLoader::remove();
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		Store::log(
			array(
				'kind'       => 'admin',
				'rule'       => 'loader',
				'action'     => 'changed',
				'ip'         => $this->my_ip(),
				'user_id'    => get_current_user_id(),
				'user_login' => wp_get_current_user()->user_login,
				'detail'     => 'install' === $request['action'] ? __( 'Early loader installed', 'helix' ) : __( 'Early loader removed', 'helix' ),
			)
		);
		return $this->ok( array( 'loader' => MuLoader::status() ) );
	}

	/**
	 * GET /shield/users.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function users( $request ) {
		$role = (string) $request['role'];
		if ( '' !== $role && ! isset( wp_roles()->roles[ $role ] ) ) {
			$role = '';
		}
		$args = array(
			'role'     => $role,
			'status'   => (string) $request['status'],
			'q'        => (string) $request['q'],
			'page'     => max( 1, (int) $request['page'] ),
			'per_page' => $request['per_page'] ? (int) $request['per_page'] : 25,
		);
		list( $items, $total ) = TwoFactor::users( $args );
		return $this->list_response( $items, $total, $args['page'], $args['per_page'] );
	}

	/**
	 * POST /shield/users/<id>/reset.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function reset_user( $request ) {
		$uid = (int) $request['id'];
		if ( ! get_userdata( $uid ) ) {
			return $this->error( 'helix_not_found', __( 'User not found.', 'helix' ), 404 );
		}
		if ( ! current_user_can( 'edit_user', $uid ) ) {
			return $this->error( 'helix_forbidden', __( 'You cannot edit this user.', 'helix' ), 403 );
		}
		TwoFactor::disable( $uid, 'admin' );
		return $this->ok( array( 'reset' => true ) );
	}

	/**
	 * POST /shield/test: which rules would match a value / IP / user agent (nothing is stored).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function test( $request ) {
		$cfg    = $this->feature->settings();
		$value  = (string) $request['value'];
		$out    = array();
		if ( '' !== $value ) {
			foreach ( array( 'sqli', 'xss', 'traversal', 'object' ) as $r ) {
				$hit = Rules::check( $r, array( $value ) );
				if ( '' === $hit && 'traversal' === $r ) {
					$hit = Rules::check_path( $value );
				}
				$out[] = array(
					'rule'  => $r,
					'match' => '' !== $hit,
					'hit'   => $hit,
					'mode'  => $cfg[ 'rule_' . $r ],
				);
			}
		}
		$ua = (string) $request['ua'];
		if ( '' !== $ua ) {
			$hit   = Rules::check_bot( $ua );
			$out[] = array(
				'rule'  => 'bots',
				'match' => '' !== $hit,
				'hit'   => $hit,
				'mode'  => $cfg['rule_bots'],
			);
		}
		$ip_info = null;
		$ip      = Ip::normalize( (string) $request['ip'] );
		if ( '' !== $ip ) {
			$ip_info = array(
				'ip'      => $ip,
				'allowed' => Ip::in_list( $ip, Firewall::allow_list( $cfg ) ),
				'blocked' => Ip::in_list( $ip, Ip::parse_list( $cfg['block_ips'] ) ),
				'lockout' => Store::active_lockout( $ip, 'login' ) || Store::active_lockout( $ip, 'rate' ),
			);
		} elseif ( '' !== (string) $request['ip'] ) {
			$ip_info = array( 'invalid' => true );
		}
		return $this->ok(
			array(
				'rules' => $out,
				'ip'    => $ip_info,
			)
		);
	}
}
