<?php
/**
 * REST routes for staging (helix/v1/staging*), all behind helix_manage.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

use Helix\Core\Events;
use Helix\Helpers\Http;
use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Controller. Every write route also refuses to run while the feature is unavailable on this
 * host (WordPress.com, multisite, read-only files, inside a staging copy).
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
		$name  = '(?P<name>[a-z][a-z0-9\-]{1,19})';
		$admin = array( $this, 'admin_permission' );
		$this->route( '/staging', 'GET', array( $this, 'summary' ) );
		$this->route(
			'/staging/settings',
			'POST',
			array( $this, 'save_settings' ),
			array(
				'opt_in'          => array( 'type' => 'boolean' ),
				'include_uploads' => array( 'type' => 'boolean' ),
				'keep_backups'    => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 5,
				),
				'max_file_mb'     => array(
					'type'    => 'integer',
					'minimum' => 16,
					'maximum' => 2048,
				),
				'stale_days'      => array(
					'type'    => 'integer',
					'minimum' => 7,
					'maximum' => 365,
				),
			),
			$admin
		);
		$this->route(
			'/staging/sites',
			'POST',
			array( $this, 'create' ),
			array(
				'name'            => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => array( Registry::class, 'clean_name' ),
				),
				'include_uploads' => array(
					'type'    => 'boolean',
					'default' => true,
				),
			),
			$admin
		);
		$this->route( '/staging/sites/' . $name . '/tables', 'GET', array( $this, 'tables' ) );
		$this->route(
			'/staging/sites/' . $name . '/plan',
			'POST',
			array( $this, 'plan' ),
			array(
				'areas'          => array(
					'type'    => 'array',
					'items'   => array(
						'type' => 'string',
						'enum' => array_keys( Files::AREAS ),
					),
					'default' => array(),
				),
				'tables'         => array(
					'type'    => 'array',
					'items'   => array( 'type' => 'string' ),
					'default' => array(),
				),
				'remove_deleted' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			),
			$admin
		);
		$this->route( '/staging/plan', 'GET', array( $this, 'get_plan' ) );
		$this->route(
			'/staging/sites/' . $name . '/push',
			'POST',
			array( $this, 'push' ),
			array(
				'token'   => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_key',
				),
				'confirm' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
			$admin
		);
		$this->route(
			'/staging/sites/' . $name . '/delete',
			'POST',
			array( $this, 'delete' ),
			array(
				'confirm' => array(
					'type'              => 'string',
					'required'          => true,
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
			$admin
		);
		$this->route( '/staging/sites/' . $name . '/repair', 'POST', array( $this, 'repair' ), array(), $admin );
		$this->route( '/staging/pushes/(?P<id>\d+)/undo', 'POST', array( $this, 'undo' ), array(), $admin );
		$this->route( '/staging/pushes/(?P<id>\d+)/backup', 'DELETE', array( $this, 'forget_backup' ), array(), $admin );
	}

	/**
	 * Write routes: Helix access plus manage_options. Staging copies hold the whole database
	 * (users included) and a push can replace live tables, so only administrators may act.
	 *
	 * @return true|\WP_Error
	 */
	public function admin_permission() {
		$ok = $this->permission();
		if ( true !== $ok ) {
			return $ok;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'Only administrators can create, push or delete staging copies.', 'helix' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Stop write routes when the host cannot run staging.
	 *
	 * @return \WP_Error|null
	 */
	private function unavailable() {
		$b = Preflight::blockers();
		return $b ? $this->error( 'helix_staging_unavailable', $b[0]['body'], 409 ) : null;
	}

	/**
	 * Preview and push also need the opt-in: turning "Allow Helix to create staging copies"
	 * off stops every change to the live site from staging. Undo, repair and delete stay
	 * available so the admin can always clean up.
	 *
	 * @return \WP_Error|null
	 */
	private function not_opted_in() {
		$cfg = Ops::settings();
		return empty( $cfg['opt_in'] ) ? $this->error( 'helix_staging_opt_in', __( 'Turn on "Allow Helix to create staging copies" first.', 'helix' ), 403 ) : null;
	}

	/**
	 * Site from the route or an error.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	private function site_or_error( $request ) {
		$site = Registry::site( (string) $request['name'] );
		return $site ? $site : $this->error( 'helix_staging_missing', __( 'No staging copy with that name.', 'helix' ), 404 );
	}

	/**
	 * Public shape of a site record (no token, no absolute paths beyond the folder).
	 *
	 * @param array $s Site.
	 * @return array
	 */
	private function site_out( array $s ) {
		$cfg     = Ops::settings();
		$created = strtotime( $s['created_at'] . ' UTC' );
		$age     = $created ? (int) floor( ( time() - $created ) / DAY_IN_SECONDS ) : 0;
		$vis     = 'ready' === $s['status'] ? Module::visibility( $s ) : array( 'problems' => array() );
		return array(
			'name'            => $s['name'],
			'url'             => $s['url'],
			'login_url'       => $s['url'] . '/wp-login.php',
			'admin_url'       => $s['url'] . '/wp-admin/',
			'folder'          => Preflight::ROOT_DIR . '/' . $s['name'],
			'prefix'          => $s['prefix'],
			'status'          => $s['status'],
			'error'           => isset( $s['error'] ) ? (string) $s['error'] : '',
			'warnings'        => isset( $s['warnings'] ) ? array_values( (array) $s['warnings'] ) : array(),
			'space_note'      => isset( $s['space_note'] ) ? (string) $s['space_note'] : '',
			'include_uploads' => ! empty( $s['include_uploads'] ),
			'created_at'      => mysql2date( 'c', $s['created_at'] . '+00:00', false ),
			'ready_at'        => ! empty( $s['ready_at'] ) ? mysql2date( 'c', $s['ready_at'] . '+00:00', false ) : null,
			'age_days'        => $age,
			'stale'           => 'ready' === $s['status'] && $age >= max( 7, (int) $cfg['stale_days'] ),
			'files_bytes'     => (int) $s['files_bytes'],
			'files_count'     => isset( $s['files_count'] ) ? (int) $s['files_count'] : 0,
			'db_bytes'        => (int) $s['db_bytes'],
			'failed_files'    => isset( $s['failed_files'] ) ? array_values( (array) $s['failed_files'] ) : array(),
			'large_files'     => isset( $s['large_files'] ) ? array_values( (array) $s['large_files'] ) : array(),
			'visibility'      => $vis['problems'],
			'last_push_at'    => ! empty( $s['last_push_at'] ) ? mysql2date( 'c', $s['last_push_at'] . '+00:00', false ) : null,
			'nginx_rule'      => SiteWriter::nginx( $s['url'] ),
		);
	}

	/**
	 * Public shape of a push.
	 *
	 * @param array $p      Push.
	 * @param int   $latest Latest undoable push id.
	 * @return array
	 */
	private function push_out( array $p, $latest ) {
		$user = ! empty( $p['user'] ) ? get_userdata( (int) $p['user'] ) : null;
		return array(
			'id'             => (int) $p['id'],
			'site'           => (string) $p['site'],
			'status'         => (string) $p['status'],
			'error'          => isset( $p['error'] ) ? (string) $p['error'] : '',
			'areas'          => array_values( (array) $p['areas'] ),
			'tables'         => array_values( (array) $p['tables'] ),
			'counts'         => isset( $p['counts'] ) ? $p['counts'] : array(),
			'remove_deleted' => ! empty( $p['remove_deleted'] ),
			'started_at'     => mysql2date( 'c', $p['started_at'] . '+00:00', false ),
			'finished_at'    => ! empty( $p['finished_at'] ) ? mysql2date( 'c', $p['finished_at'] . '+00:00', false ) : null,
			'undone_at'      => ! empty( $p['undone_at'] ) ? mysql2date( 'c', $p['undone_at'] . '+00:00', false ) : null,
			'user'           => $user ? $user->display_name : '',
			'has_backup'     => ! empty( $p['backup'] ) && empty( $p['backup_removed'] ),
			'can_undo'       => (int) $p['id'] === (int) $latest && in_array( $p['status'], array( 'done', 'failed' ), true ) && ! empty( $p['backup'] ) && empty( $p['backup_removed'] ),
			'failed_files'   => isset( $p['failed_files'] ) ? array_values( (array) $p['failed_files'] ) : array(),
		);
	}

	/**
	 * Plan shape.
	 *
	 * @param array|null $plan Plan.
	 * @return array|null
	 */
	private function plan_out( $plan ) {
		if ( ! $plan ) {
			return null;
		}
		return array(
			'site'           => $plan['site'],
			'token'          => $plan['token'],
			'areas'          => $plan['areas'],
			'area_counts'    => $plan['area_counts'],
			'tables'         => $plan['tables'],
			'remove_deleted' => (bool) $plan['remove_deleted'],
			'counts'         => $plan['counts'],
			'samples'        => $plan['samples'],
			'created_at'     => mysql2date( 'c', $plan['created_at'] . '+00:00', false ),
			'expired'        => time() - (int) $plan['created_ts'] > Pusher::PLAN_TTL,
		);
	}

	/**
	 * GET /staging.
	 *
	 * @return \WP_REST_Response
	 */
	public function summary() {
		$active   = Ops::active();
		$blockers = Preflight::blockers();
		$cfg      = Ops::settings();
		$sites    = array();
		foreach ( Registry::sites() as $s ) {
			$sites[] = $this->site_out( $s );
		}
		$latest = 0;
		foreach ( Registry::pushes() as $p ) {
			if ( in_array( $p['status'], array( 'done', 'undone', 'failed' ), true ) ) {
				$latest = (int) $p['id'];
				break;
			}
		}
		$pushes = array();
		foreach ( Registry::pushes() as $p ) {
			$pushes[] = $this->push_out( $p, $latest );
		}
		return $this->ok(
			array(
				'available'  => empty( $blockers ),
				'blockers'   => $blockers,
				'checks'     => $blockers ? array() : Preflight::checks(),
				'is_staging' => defined( 'HELIX_STAGING' ),
				'host'       => array(
					'wpcom'   => Http::is_wpcom(),
					'managed' => Preflight::managed_host(),
				),
				'live_url'   => Ops::live_url(),
				'settings'   => array(
					'opt_in'          => (bool) $cfg['opt_in'],
					'include_uploads' => (bool) $cfg['include_uploads'],
					'keep_backups'    => (int) $cfg['keep_backups'],
					'max_file_mb'     => (int) $cfg['max_file_mb'],
					'stale_days'      => (int) $cfg['stale_days'],
				),
				'limits'     => array( 'max_sites' => Registry::MAX_SITES ),
				'sites'      => $sites,
				'pushes'     => $pushes,
				'plan'       => $this->plan_out( Registry::plan() ),
				'active'     => $active ? array(
					'kind' => $active['kind'],
					'site' => $active['site'],
					'push' => (int) $active['push'],
					'job'  => $active['status'],
				) : null,
				'areas'      => array_keys( Files::AREAS ),
			)
		);
	}

	/**
	 * POST /staging/settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function save_settings( $request ) {
		$values = array();
		foreach ( array_keys( Ops::defaults() ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$values[ $key ] = $request->get_param( $key );
			}
		}
		$before = Ops::settings();
		$this->feature->update_settings( $values );
		if ( isset( $values['opt_in'] ) && (bool) $values['opt_in'] !== (bool) $before['opt_in'] ) {
			Events::emit( 'staging.opt_in', 'info', $values['opt_in'] ? __( 'Staging copies allowed', 'helix' ) : __( 'Staging copies turned off', 'helix' ), array() );
		}
		return $this->summary();
	}

	/**
	 * POST /staging/sites.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( $request ) {
		$out = Builder::start( (string) $request['name'], (bool) $request['include_uploads'] );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		return $this->ok(
			array(
				'job'  => \Helix\Core\Jobs::status( $out['job'] ),
				'site' => $this->site_out( Registry::site( $out['site']['name'] ) ),
			)
		);
	}

	/**
	 * GET /staging/sites/<name>/tables.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function tables( $request ) {
		$site = $this->site_or_error( $request );
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		$items = array();
		foreach ( Pusher::tables( $site ) as $t ) {
			$items[] = array(
				'table'     => $t['table'],
				'is_new'    => $t['is_new'],
				'core'      => $t['core'],
				'live_then' => isset( $site['rows'][ $t['table'] ] ) ? (int) $site['rows'][ $t['table'] ] : null,
			);
		}
		return $this->ok( array( 'items' => $items ) );
	}

	/**
	 * POST /staging/sites/<name>/plan.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function plan( $request ) {
		$err = $this->unavailable();
		$err = $err ? $err : $this->not_opted_in();
		if ( $err ) {
			return $err;
		}
		$site = $this->site_or_error( $request );
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		$tables = array_map( 'sanitize_text_field', (array) $request['tables'] );
		$job    = Pusher::start_plan(
			$site,
			array(
				'areas'          => (array) $request['areas'],
				'tables'         => $tables,
				'remove_deleted' => (bool) $request['remove_deleted'],
			)
		);
		return is_wp_error( $job ) ? $job : $this->ok( array( 'job' => \Helix\Core\Jobs::status( $job ) ) );
	}

	/**
	 * GET /staging/plan.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_plan() {
		return $this->ok( array( 'plan' => $this->plan_out( Registry::plan() ) ) );
	}

	/**
	 * POST /staging/sites/<name>/push.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function push( $request ) {
		$err = $this->unavailable();
		$err = $err ? $err : $this->not_opted_in();
		if ( $err ) {
			return $err;
		}
		$site = $this->site_or_error( $request );
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		if ( 'push' !== strtolower( trim( (string) $request['confirm'] ) ) ) {
			return $this->error( 'helix_staging_confirm', __( 'Type "push" to confirm.', 'helix' ), 400 );
		}
		$out = Pusher::start_push( $site, (string) $request['token'] );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		return $this->ok( array( 'job' => \Helix\Core\Jobs::status( $out['job'] ) ) );
	}

	/**
	 * POST /staging/sites/<name>/delete.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( $request ) {
		$site = $this->site_or_error( $request );
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		$job = Remover::start( $site, (string) $request['confirm'] );
		return is_wp_error( $job ) ? $job : $this->ok( array( 'job' => \Helix\Core\Jobs::status( $job ) ) );
	}

	/**
	 * POST /staging/sites/<name>/repair: put back the guard plugin and noindex in the copy.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function repair( $request ) {
		$err = $this->unavailable();
		if ( $err ) {
			return $err;
		}
		$site = $this->site_or_error( $request );
		if ( is_wp_error( $site ) ) {
			return $site;
		}
		if ( 'ready' !== $site['status'] || ! Remover::owns_folder( $site ) ) {
			return $this->error( 'helix_staging_repair', __( 'This copy is not in a state Helix can repair. Delete it and make a new one.', 'helix' ), 409 );
		}
		wp_mkdir_p( $site['dir'] . '/wp-content/mu-plugins' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === file_put_contents( $site['dir'] . '/wp-content/mu-plugins/helix-staging.php', SiteWriter::mu_plugin( $site['name'], Ops::live_url() ) ) ) {
			return $this->error( 'helix_staging_repair', __( 'Helix could not write the guard plugin into the staging folder. Check that PHP can write there, or delete the copy.', 'helix' ), 500 );
		}
		$table = $site['prefix'] . 'options';
		if ( Database::exists( $table ) ) {
			global $wpdb;
			try {
				Database::on_own( $table, $wpdb->prepare( 'UPDATE {t} SET option_value = %s WHERE option_name = %s', '0', 'blog_public' ) );
			} catch ( \Throwable $e ) {
				return $this->error( 'helix_staging_repair', __( 'The guard plugin is back, but "Discourage search engines" could not be turned on in the copy.', 'helix' ), 500 );
			}
		}
		Events::emit( 'staging.repaired', 'info', sprintf( /* translators: %s: name */ __( 'Protection repaired on staging copy "%s"', 'helix' ), $site['name'] ), array() );
		return $this->ok( array( 'site' => $this->site_out( Registry::site( $site['name'] ) ) ) );
	}

	/**
	 * POST /staging/pushes/<id>/undo.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function undo( $request ) {
		$err = $this->unavailable();
		if ( $err ) {
			return $err;
		}
		$push = Registry::push( (int) $request['id'] );
		if ( ! $push ) {
			return $this->error( 'helix_staging_missing', __( 'No push with that number.', 'helix' ), 404 );
		}
		$job = Pusher::start_undo( $push );
		return is_wp_error( $job ) ? $job : $this->ok( array( 'job' => \Helix\Core\Jobs::status( $job ) ) );
	}

	/**
	 * DELETE /staging/pushes/<id>/backup.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function forget_backup( $request ) {
		$push = Registry::push( (int) $request['id'] );
		if ( ! $push ) {
			return $this->error( 'helix_staging_missing', __( 'No push with that number.', 'helix' ), 404 );
		}
		$job = Remover::start_backup( $push );
		return is_wp_error( $job ) ? $job : $this->ok( array( 'job' => \Helix\Core\Jobs::status( $job ) ) );
	}
}
