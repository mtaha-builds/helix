<?php
/**
 * REST routes for backups (helix/v1/backups*), all behind helix_manage.
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

use Helix\Core\Jobs;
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
		$id = array(
			'id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);
		$this->route(
			'/backups/summary',
			'GET',
			array( $this, 'summary' ),
			array(
				'probe' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		$this->route(
			'/backups/archives',
			'GET',
			array( $this, 'items' ),
			array_merge(
				$this->pagination_args(),
				array(
					'status' => array(
						'type'    => 'string',
						'enum'    => array_merge( array( '' ), Archives::STATUSES ),
						'default' => '',
					),
					'kind'   => array(
						'type'    => 'string',
						'enum'    => array_merge( array( '' ), Archives::KINDS ),
						'default' => '',
					),
				)
			)
		);
		$this->route( '/backups/archives/(?P<id>\d+)', 'GET', array( $this, 'item' ), $id );
		$this->route(
			'/backups/archives/(?P<id>\d+)/delete',
			'POST',
			array( $this, 'delete' ),
			array_merge(
				$id,
				array(
					'remote' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				)
			)
		);
		$this->route( '/backups/archives/(?P<id>\d+)/preview', 'GET', array( $this, 'preview' ), $id );
		$this->route( '/backups/archives/(?P<id>\d+)/check', 'POST', array( $this, 'check_remote' ), $id );
		$this->route(
			'/backups/archives/(?P<id>\d+)/restore',
			'POST',
			array( $this, 'restore' ),
			array_merge(
				$id,
				array(
					'db'      => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'roots'   => array(
						'type'    => 'array',
						'items'   => array(
							'type' => 'string',
							'enum' => FileZip::ROOTS,
						),
						'default' => array(),
					),
					'replace' => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'confirm' => array(
						'type'     => 'string',
						'required' => true,
					),
				)
			)
		);
		$this->route(
			'/backups/run',
			'POST',
			array( $this, 'run' ),
			array(
				'kind'        => array(
					'type'    => 'string',
					'enum'    => array( 'full', 'db', 'files', 'uploads' ),
					'default' => 'full',
				),
				'destination' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_key',
				),
				'note'        => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);
		$this->route( '/backups/destinations', 'GET', array( $this, 'destinations' ) );
		$this->route( '/backups/destinations', 'POST', array( $this, 'destination_save' ), $this->destination_args() );
		$this->route( '/backups/destinations/(?P<dest>[a-z0-9]+)', 'POST', array( $this, 'destination_save' ), $this->destination_args() );
		$this->route( '/backups/destinations/(?P<dest>[a-z0-9]+)/delete', 'POST', array( $this, 'destination_delete' ) );
		$this->route( '/backups/destinations/(?P<dest>[a-z0-9]+)/test', 'POST', array( $this, 'destination_test' ) );
		$this->route( '/backups/destinations/(?P<dest>[a-z0-9]+)/discover', 'POST', array( $this, 'destination_discover' ) );
		$this->route( '/backups/settings', 'POST', array( $this, 'save_settings' ) );
	}

	/**
	 * Destination args.
	 *
	 * @return array
	 */
	private function destination_args() {
		return array(
			'type'   => array(
				'type' => 'string',
				'enum' => array( 's3', 'ftp' ),
			),
			'label'  => array( 'type' => 'string' ),
			'config' => array(
				'type'    => 'object',
				'default' => array(),
			),
		);
	}

	/**
	 * Mark records whose job ended without finishing (cancelled, crashed) so they never stay "running".
	 *
	 * @return void
	 */
	private function reconcile() {
		global $wpdb;
		if ( '' === Runner::active_job() ) {
			// A cancelled or crashed restore can leave shadow tables behind; the live tables are never among them.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$left = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'hlxr_' ) . '%' ) );
			if ( $left ) {
				Restorer::drop_shadow( (array) $left );
			}
		}
		foreach ( Archives::query(
			array(
				'status' => 'running',
				'per_page' => 20,
			)
		)['items'] as $row ) {
			if ( '' === (string) $row['job_id'] ) {
				continue;
			}
			$job = Jobs::status( $row['job_id'] );
			if ( ! $job || in_array( $job['status'], array( 'done', 'failed', 'cancelled' ), true ) ) {
				$cancelled = $job && 'cancelled' === $job['status'];
				Archives::update(
					$row['id'],
					array(
						'status'      => $cancelled ? 'cancelled' : 'failed',
						'error'       => $cancelled ? __( 'Cancelled.', 'helix' ) : ( $job && '' !== $job['message'] ? $job['message'] : __( 'The background job stopped unexpectedly.', 'helix' ) ),
						'finished_at' => gmdate( 'Y-m-d H:i:s' ),
					)
				);
				Storage::delete_archive( $row['uid'] );
			}
		}
	}

	/**
	 * GET /backups/summary. ?probe=1 (the Backups page) may run the folder protection check;
	 * the dashboard card only reads the cached result.
	 *
	 * @param \WP_REST_Request|null $request Request.
	 * @return \WP_REST_Response
	 */
	public function summary( $request = null ) {
		$probe = $request instanceof \WP_REST_Request && (bool) $request->get_param( 'probe' );
		if ( ! Archives::ready() ) {
			return $this->error( 'helix_backups_not_installed', __( 'Backups are not installed yet. Reload this page as an administrator.', 'helix' ), 503 );
		}
		$this->reconcile();
		$settings = $this->feature->settings();
		$last     = Archives::latest( array( 'complete', 'remote' ) );
		$failed   = Archives::latest( array( 'complete', 'failed', 'remote' ) );
		$job      = Runner::active_job();
		$next     = wp_next_scheduled( Feature::SCHEDULE_HOOK );
		$wpcom    = Http::is_wpcom();
		return $this->ok(
			array(
				'settings'     => $settings,
				'host'         => array(
					'wpcom' => $wpcom,
					'local' => Http::is_local(),
				),
				'capabilities' => array(
					'zip'    => class_exists( 'ZipArchive' ),
					'gzip'   => function_exists( 'gzopen' ),
					'ftp'    => function_exists( 'ftp_connect' ),
					'ftps'   => function_exists( 'ftp_ssl_connect' ),
					'crypto' => Crypto::available(),
					'multisite' => is_multisite(),
				),
				'kinds'        => Runner::allowed_kinds(),
				'storage'      => array(
					'used'  => Storage::used_bytes(),
					'free'  => Storage::free_bytes(),
					'ready' => '' !== Storage::base( false ),
					'web'   => '' !== Storage::base( false ) ? Storage::web_protection( $probe ) : 'unknown',
				),
				'counts'       => Archives::counts(),
				'last'         => $last ? Archives::to_api( $last ) : null,
				'last_failed'  => $failed && 'failed' === $failed['status'] ? Archives::to_api( $failed ) : null,
				'next_run'     => $next ? gmdate( 'c', (int) $next ) : null,
				'job'          => $job ? Jobs::status( $job ) : null,
				'destinations' => Destinations::public_list(),
				'presets'      => Destinations::PRESETS,
				'site_folder'  => Driver::site_folder(),
			)
		);
	}

	/**
	 * GET /backups/archives.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function items( $request ) {
		$this->reconcile();
		$page = max( 1, (int) $request->get_param( 'page' ) );
		$per  = max( 1, min( 100, (int) $request->get_param( 'per_page' ) ) );
		$res  = Archives::query(
			array(
				'page'     => $page,
				'per_page' => $per,
				'status'   => (string) $request->get_param( 'status' ),
				'kind'     => (string) $request->get_param( 'kind' ),
			)
		);
		return $this->list_response( array_map( array( Archives::class, 'to_api' ), $res['items'] ), $res['total'], $page, $per );
	}

	/**
	 * Load an archive or a 404.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	private function load( $request ) {
		$row = Archives::get( (int) $request['id'] );
		return $row ? $row : $this->error( 'helix_backups_not_found', __( 'That backup no longer exists.', 'helix' ), 404 );
	}

	/**
	 * GET /backups/archives/<id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function item( $request ) {
		$row = $this->load( $request );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$out             = Archives::to_api( $row );
		$out['manifest'] = array(
			'tables'   => isset( $row['manifest']['tables'] ) ? $row['manifest']['tables'] : array(),
			'excluded' => isset( $row['manifest']['excluded'] ) ? $row['manifest']['excluded'] : array(),
			'skipped'  => isset( $row['manifest']['skipped'] ) ? $row['manifest']['skipped'] : array(),
			'php'      => isset( $row['manifest']['php_version'] ) ? $row['manifest']['php_version'] : '',
		);
		return $this->ok( $out );
	}

	/**
	 * GET preview.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview( $request ) {
		$row = $this->load( $request );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( ! in_array( $row['status'], array( 'complete', 'remote' ), true ) ) {
			return $this->error( 'helix_backups_incomplete', __( 'Only complete backups can be restored.', 'helix' ), 400 );
		}
		return $this->ok( Restorer::preview( $row ) );
	}

	/**
	 * POST restore (needs confirm = "RESTORE").
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore( $request ) {
		$row = $this->load( $request );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( 'RESTORE' !== (string) $request->get_param( 'confirm' ) ) {
			return $this->error( 'helix_backups_confirm', __( 'Type RESTORE to confirm.', 'helix' ), 400 );
		}
		if ( ! in_array( $row['status'], array( 'complete', 'remote' ), true ) ) {
			return $this->error( 'helix_backups_incomplete', __( 'Only complete backups can be restored.', 'helix' ), 400 );
		}
		$job = Restorer::start(
			$row,
			array(
				'db'      => (bool) $request->get_param( 'db' ),
				'roots'   => (array) $request->get_param( 'roots' ),
				'replace' => (bool) $request->get_param( 'replace' ),
			)
		);
		return is_wp_error( $job ) ? $job : $this->ok( array( 'job' => $job ) );
	}

	/**
	 * POST check: HEAD every remote file of an archive.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function check_remote( $request ) {
		$row = $this->load( $request );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$results = array();
		foreach ( $row['remote'] as $dest => $info ) {
			if ( ! isset( $info['status'] ) || 'uploaded' !== $info['status'] ) {
				continue;
			}
			$driver = Destinations::driver( $dest );
			if ( is_wp_error( $driver ) ) {
				$results[] = array(
					'destination' => $dest,
					'ok' => false,
					'message' => $driver->get_error_message(),
				);
				continue;
			}
			$site = isset( $info['site'] ) ? (string) $info['site'] : '';
			$ok   = true;
			$msg  = __( 'Every file is present with the right size.', 'helix' );
			foreach ( isset( $row['manifest']['files'] ) ? $row['manifest']['files'] : array() as $f ) {
				$v = $driver->verify( $driver->key( $row['uid'], $f['name'], $site ), (int) $f['size'] );
				if ( is_wp_error( $v ) ) {
					$ok  = false;
					$msg = $f['name'] . ': ' . $v->get_error_message();
					break;
				}
			}
			Destinations::record( $dest, $ok, $msg );
			$results[] = array(
				'destination' => $dest,
				'label' => Destinations::label( $dest ),
				'ok' => $ok,
				'message' => $msg,
			);
		}
		return $this->ok( array( 'results' => $results ) );
	}

	/**
	 * POST delete.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( $request ) {
		$row = $this->load( $request );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( 'running' === $row['status'] ) {
			return $this->error( 'helix_backups_running', __( 'This backup is still running. Cancel it first.', 'helix' ), 409 );
		}
		$remote_deleted = 0;
		if ( $request->get_param( 'remote' ) ) {
			foreach ( $row['remote'] as $dest => $info ) {
				$driver = Destinations::driver( $dest );
				if ( is_wp_error( $driver ) || empty( $info['status'] ) || 'uploaded' !== $info['status'] ) {
					continue;
				}
				$site = isset( $info['site'] ) ? (string) $info['site'] : '';
				$keys = array();
				foreach ( isset( $row['manifest']['files'] ) ? $row['manifest']['files'] : array() as $f ) {
					$keys[] = $driver->key( $row['uid'], $f['name'], $site );
				}
				$keys[]          = $driver->key( $row['uid'], 'manifest.json', $site );
				$remote_deleted += $driver->delete( $keys );
			}
		}
		Storage::delete_archive( $row['uid'] );
		Archives::delete( $row['id'] );
		\Helix\Core\Events::emit( 'backups.deleted', 'medium', sprintf( /* translators: %s: number */ __( 'Backup %s deleted', 'helix' ), Archives::number( $row['id'] ) ), array( 'remote' => (bool) $request->get_param( 'remote' ) ) );
		return $this->ok(
			array(
				'deleted'        => true,
				'remote_deleted' => $remote_deleted,
			)
		);
	}

	/**
	 * POST run.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run( $request ) {
		$r = Runner::start( (string) $request->get_param( 'kind' ), (string) $request->get_param( 'destination' ), 'manual', (string) $request->get_param( 'note' ) );
		return is_wp_error( $r ) ? $r : $this->ok( $r );
	}

	/**
	 * GET destinations.
	 *
	 * @return \WP_REST_Response
	 */
	public function destinations() {
		return $this->ok( array( 'items' => Destinations::public_list() ) );
	}

	/**
	 * POST destination (create or update).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function destination_save( $request ) {
		$id = $request['dest'] ? sanitize_key( (string) $request['dest'] ) : null;
		$r  = Destinations::save(
			array(
				'type'   => (string) $request->get_param( 'type' ),
				'label'  => (string) $request->get_param( 'label' ),
				'config' => (array) $request->get_param( 'config' ),
			),
			$id
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		\Helix\Core\Events::emit( 'backups.destination_saved', 'info', sprintf( /* translators: %s: label */ __( 'Backup destination saved: %s', 'helix' ), $r['label'] ), array( 'type' => $r['type'] ) );
		return $this->ok( $r );
	}

	/**
	 * POST destination delete.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function destination_delete( $request ) {
		$id = sanitize_key( (string) $request['dest'] );
		if ( ! Destinations::remove( $id ) ) {
			return $this->error( 'helix_backups_dest_missing', __( 'That destination no longer exists.', 'helix' ), 404 );
		}
		if ( $this->feature->setting( 'schedule_dest', '' ) === $id ) {
			$this->feature->update_settings( array( 'schedule_dest' => '' ) );
		}
		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * POST test.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function destination_test( $request ) {
		$id     = sanitize_key( (string) $request['dest'] );
		$driver = Destinations::driver( $id );
		if ( is_wp_error( $driver ) ) {
			return $driver;
		}
		$r = $driver->test();
		Destinations::record( $id, ! is_wp_error( $r ), is_wp_error( $r ) ? $r->get_error_message() : __( 'Connected. A test file was written and removed.', 'helix' ) );
		$d = Destinations::get( $id );
		return $this->ok( Destinations::to_api( $d ) );
	}

	/**
	 * POST discover: import backups found on a destination (e.g. from the old site after a move).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function destination_discover( $request ) {
		$id     = sanitize_key( (string) $request['dest'] );
		$driver = Destinations::driver( $id );
		if ( is_wp_error( $driver ) ) {
			return $driver;
		}
		$found = $driver->find_manifests();
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$added = 0;
		$known = 0;
		foreach ( array_slice( $found, 0, 50 ) as $f ) {
			list( $key, $site, $uid ) = $f;
			if ( Archives::by_uid( $uid ) ) {
				++$known;
				continue;
			}
			$body = $driver->read_small( $key );
			$m    = is_string( $body ) ? json_decode( $body, true ) : null;
			if ( ! is_array( $m ) || ! isset( $m['format'] ) || 'helix-backup' !== $m['format'] || ( isset( $m['uid'] ) && $m['uid'] !== $uid ) ) {
				continue;
			}
			$m    = map_deep(
				$m,
				static function ( $v ) {
					return is_string( $v ) ? sanitize_text_field( $v ) : $v;
				}
			);
			$m['files'] = array_values(
				array_filter(
					isset( $m['files'] ) ? (array) $m['files'] : array(),
					static function ( $f ) {
						return is_array( $f ) && isset( $f['name'], $f['role'], $f['size'], $f['sha256'] ) && Storage::valid_name( $f['name'] ) && 'manifest.json' !== $f['name'] && in_array( $f['role'], array( 'database', 'files' ), true ) && preg_match( '/^[a-f0-9]{64}$/', (string) $f['sha256'] );
					}
				)
			);
			$kind = isset( $m['kind'] ) && in_array( $m['kind'], Archives::KINDS, true ) ? $m['kind'] : 'full';
			$row  = Archives::create(
				array(
					'uid'        => $uid,
					'kind'       => $kind,
					'trigger'    => 'imported',
					'status'     => 'remote',
					'destination' => $id,
					'site_url'   => isset( $m['home_url'] ) ? $m['home_url'] : '',
					'note'       => sprintf( /* translators: %s: site folder */ __( 'Found on the destination (%s)', 'helix' ), $site ),
					'created_at' => isset( $m['created'] ) && strtotime( (string) $m['created'] ) ? gmdate( 'Y-m-d H:i:s', strtotime( (string) $m['created'] ) ) : gmdate( 'Y-m-d H:i:s' ),
				)
			);
			if ( $row ) {
				Archives::update(
					$row['id'],
					array(
						'manifest'    => $m,
						'size'        => isset( $m['size'] ) ? (int) $m['size'] : 0,
						'remote'      => array(
							$id => array(
								'status'   => 'uploaded',
								'verified' => 'size',
								'at'       => time(),
								'site'     => $site,
							),
						),
						'finished_at' => gmdate( 'Y-m-d H:i:s' ),
					)
				);
				++$added;
			}
		}
		return $this->ok(
			array(
				'found' => count( $found ),
				'added' => $added,
				'known' => $known,
			)
		);
	}

	/**
	 * POST settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function save_settings( $request ) {
		$in      = (array) $request->get_json_params();
		$allowed = $this->feature->settings_defaults();
		$values  = array();
		foreach ( $allowed as $key => $default ) {
			if ( array_key_exists( $key, $in ) ) {
				$values[ $key ] = $in[ $key ];
			}
		}
		if ( isset( $values['schedule'] ) && ! in_array( $values['schedule'], array( 'off', 'daily', 'weekly', 'monthly' ), true ) ) {
			unset( $values['schedule'] );
		}
		if ( isset( $values['schedule_time'] ) && ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $values['schedule_time'] ) ) {
			unset( $values['schedule_time'] );
		}
		if ( isset( $values['schedule_kind'] ) && ! in_array( $values['schedule_kind'], Runner::allowed_kinds(), true ) ) {
			unset( $values['schedule_kind'] );
		}
		if ( isset( $values['schedule_dest'] ) ) {
			$values['schedule_dest'] = is_scalar( $values['schedule_dest'] ) ? sanitize_key( (string) $values['schedule_dest'] ) : '';
		}
		if ( isset( $values['schedule_dest'] ) && '' !== $values['schedule_dest'] && ! Destinations::get( $values['schedule_dest'] ) ) {
			unset( $values['schedule_dest'] );
		}
		$ranges = array(
			'schedule_weekday'  => array( 0, 6 ),
			'schedule_monthday' => array( 1, 28 ),
			'keep_local'        => array( 1, 30 ),
			'keep_remote'       => array( 1, 90 ),
			'part_size_mb'      => array( 10, 500 ),
			'stale_days'        => array( 1, 60 ),
		);
		foreach ( $ranges as $key => $r ) {
			if ( isset( $values[ $key ] ) ) {
				$values[ $key ] = max( $r[0], min( $r[1], (int) $values[ $key ] ) );
			}
		}
		if ( isset( $values['exclude'] ) ) {
			$values['exclude'] = implode( "\n", array_slice( array_filter( array_map( 'trim', preg_split( '/[\r\n]+/', sanitize_textarea_field( (string) $values['exclude'] ) ) ) ), 0, 100 ) );
		}
		$this->feature->update_settings( $values );
		$this->feature->sync_schedule( true );
		return $this->summary();
	}
}
