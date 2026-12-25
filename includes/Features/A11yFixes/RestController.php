<?php
/**
 * REST routes under helix/v1/a11y-fix/*, all behind helix_manage (cookie auth + wp_rest nonce).
 * Writes additionally require edit_post on the object and an explicit "confirm": true.
 *
 * @package Helix
 */

namespace Helix\Features\A11yFixes;

use Helix\Core\Events;
use Helix\Helpers\Http;
use Helix\Issues\IssueRepository;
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
		$id      = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);
		$confirm = array(
			'confirm' => array(
				'type'     => 'boolean',
				'required' => true,
			),
		);
		$this->route( '/a11y-fix/overview', 'GET', array( $this, 'overview' ) );
		$this->route(
			'/a11y-fix/fixes',
			'POST',
			array( $this, 'save_fixes' ),
			array(
				'fixes'   => array(
					'type'     => 'object',
					'required' => true,
				),
				'confirm' => array(
					'type'    => 'boolean',
					'default' => false,
				),
			)
		);
		$this->route(
			'/a11y-fix/preview-url',
			'GET',
			array( $this, 'preview_url' ),
			array(
				'fixes' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'url'   => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'esc_url_raw',
				),
			)
		);
		$this->route( '/a11y-fix/scan', 'POST', array( $this, 'scan' ) );
		$this->route(
			'/a11y-fix/images',
			'GET',
			array( $this, 'images' ),
			array_merge(
				$this->pagination_args(),
				array(
					'status' => array(
						'type'    => 'string',
						'enum'    => array_merge( array( '', 'open', 'done' ), Repository::STATUSES ),
						'default' => 'open',
					),
					'source' => array(
						'type'    => 'string',
						'enum'    => array( '', 'media', 'content' ),
						'default' => '',
					),
					'q'      => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				)
			)
		);
		$this->route(
			'/a11y-fix/images/(?P<id>\d+)/apply',
			'POST',
			array( $this, 'apply_image' ),
			array_merge(
				$id,
				$confirm,
				array(
					'alt'        => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'decorative' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				)
			)
		);
		$this->route(
			'/a11y-fix/images/(?P<id>\d+)/status',
			'POST',
			array( $this, 'image_status' ),
			array_merge(
				$id,
				array(
					'status' => array(
						'type'     => 'string',
						'enum'     => array( 'ignored', 'restore' ),
						'required' => true,
					),
				)
			)
		);
		$this->route( '/a11y-fix/undo/(?P<id>\d+)', 'POST', array( $this, 'undo' ), $id );
		$this->route( '/a11y-fix/changes', 'GET', array( $this, 'changes' ) );
		$this->route( '/a11y-fix/markup', 'GET', array( $this, 'markup' ), $this->pagination_args() );
		$this->route(
			'/a11y-fix/writer/posts',
			'GET',
			array( $this, 'writer_posts' ),
			array(
				'q' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);
		$this->route(
			'/a11y-fix/writer/analyze',
			'GET',
			array( $this, 'writer_analyze' ),
			array(
				'post_id' => array(
					'type'     => 'integer',
					'minimum'  => 1,
					'required' => true,
				),
			)
		);
		$this->route(
			'/a11y-fix/writer/text',
			'POST',
			array( $this, 'writer_text' ),
			array(
				'text'  => array(
					'type'     => 'string',
					'required' => true,
				),
				'title' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
				'lang'  => array(
					'type'    => 'string',
					'default' => '',
					'sanitize_callback' => 'sanitize_key',
				),
			)
		);
		$this->route(
			'/a11y-fix/writer/apply',
			'POST',
			array( $this, 'writer_apply' ),
			array_merge(
				$confirm,
				array(
					'post_id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'field'   => array(
						'type'     => 'string',
						'enum'     => array( 'title', 'meta' ),
						'required' => true,
					),
					'value'   => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				)
			)
		);
		$this->route(
			'/a11y-fix/howto',
			'GET',
			array( $this, 'howto' ),
			array(
				'issue' => array(
					'type'    => 'integer',
					'default' => 0,
				),
				'code'  => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			)
		);
	}

	/**
	 * Fixes with state, for the API.
	 *
	 * @return array
	 */
	private function fixes_payload() {
		$settings = $this->feature->settings();
		$wpcom    = Http::is_wpcom();
		$out      = array();
		foreach ( Fixes::catalogue() as $id => $fix ) {
			$out[] = array(
				'id'      => $id,
				'title'   => $fix['title'],
				'summary' => $fix['summary'],
				'changes' => $fix['changes'],
				'rules'   => $fix['rules'],
				'wcag'    => $fix['wcag'],
				'before'  => $fix['before'],
				'after'   => $fix['after'],
				'enabled' => ! empty( $settings[ Fixes::key( $id ) ] ),
				'guide'   => 'a11y-fix.fix.' . $id,
				'host'    => $wpcom && 'reduced_motion' !== $id
					? __( 'Runs in the visitor’s browser, so it works the same behind the WordPress.com page cache. Nothing on the server changes.', 'helix' )
					: '',
			);
		}
		return $out;
	}

	/**
	 * GET overview.
	 *
	 * @return \WP_REST_Response
	 */
	public function overview() {
		$settings = $this->feature->settings();
		$enabled  = Fixes::enabled_ids( $settings );
		$state    = Scanner::state();
		return $this->ok(
			array(
				'fixes'      => $this->fixes_payload(),
				'enabled'    => $enabled,
				'killed'     => Fixes::killed(),
				'host'       => array(
					'wpcom' => Http::is_wpcom(),
					'local' => Http::is_local(),
				),
				'audit'      => Service::audit_link( $enabled ),
				'images'     => Repository::image_counts(),
				'markup'     => Repository::markup_counts(),
				'scan'       => array(
					'last_run_finished' => isset( $state['last_run_finished'] ) ? Repository::iso( $state['last_run_finished'] ) : null,
					'media_checked'     => isset( $state['media_checked'] ) ? (int) $state['media_checked'] : 0,
					'content_checked'   => isset( $state['content_checked'] ) ? (int) $state['content_checked'] : 0,
					'capped'            => ! empty( $state['capped'] ),
					'job'               => Scanner::active_job(),
				),
				'payload_kb' => file_exists( HELIX_DIR . 'assets/a11y-fix/fixes.js' ) ? round( filesize( HELIX_DIR . 'assets/a11y-fix/fixes.js' ) / 1024, 1 ) : 0,
			)
		);
	}

	/**
	 * POST fixes { fixes: { id: bool }, confirm }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_fixes( $request ) {
		$input   = (array) $request->get_param( 'fixes' );
		$current = $this->feature->settings();
		$values  = array();
		$turning = array();
		foreach ( Fixes::IDS as $id ) {
			if ( array_key_exists( $id, $input ) ) {
				$on                         = rest_sanitize_boolean( $input[ $id ] );
				$values[ Fixes::key( $id ) ] = $on;
				if ( $on && empty( $current[ Fixes::key( $id ) ] ) ) {
					$turning[] = $id;
				}
			}
		}
		if ( ! $values ) {
			return $this->error( 'helix_a11y_fix_nothing', __( 'No known fix in the request.', 'helix' ), 400 );
		}
		if ( $turning && ! $request->get_param( 'confirm' ) ) {
			return $this->error( 'helix_a11y_fix_confirm', __( 'Switching a fix on changes what visitors get. Confirm to continue.', 'helix' ), 428 );
		}
		$this->feature->update_settings( $values );
		Events::emit(
			'a11y_fix.toggled',
			'info',
			__( 'Accessibility fixes updated', 'helix' ),
			array(
				'fixes' => $values,
			)
		);
		return $this->overview();
	}

	/**
	 * GET preview-url.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function preview_url( $request ) {
		$ids = array_filter( array_map( 'sanitize_key', explode( ',', (string) $request->get_param( 'fixes' ) ) ) );
		if ( ! $ids ) {
			$ids = Fixes::IDS;
		}
		return $this->ok(
			array(
				'url'     => Fixes::preview_url( $ids, (string) $request->get_param( 'url' ) ),
				'expires' => __( 'The link works for about a day, only while you are logged in.', 'helix' ),
			)
		);
	}

	/**
	 * POST scan.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function scan() {
		$id = Scanner::start();
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return $this->ok( \Helix\Core\Jobs::status( $id ) );
	}

	/**
	 * GET images.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function images( $request ) {
		if ( ! Repository::ready() ) {
			return $this->list_response( array(), 0, 1, 25 );
		}
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = (int) $request->get_param( 'per_page' ) ? (int) $request->get_param( 'per_page' ) : 25;
		list( $rows, $total ) = Repository::query_images(
			array(
				'status'   => (string) $request->get_param( 'status' ),
				'source'   => (string) $request->get_param( 'source' ),
				'q'        => (string) $request->get_param( 'q' ),
				'page'     => $page,
				'per_page' => $per_page,
			)
		);
		return $this->list_response( array_map( array( Service::class, 'image_to_api' ), $rows ), $total, $page, $per_page );
	}

	/**
	 * POST images/<id>/apply { alt, decorative, confirm }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function apply_image( $request ) {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return $this->error( 'helix_a11y_fix_confirm', __( 'Confirm the alt text before saving.', 'helix' ), 428 );
		}
		$row = Repository::image( (int) $request['id'] );
		if ( ! $row ) {
			return $this->error( 'helix_a11y_fix_not_found', __( 'Image not found. Run the check again.', 'helix' ), 404 );
		}
		$res = Service::apply_alt( $row, (string) $request->get_param( 'alt' ), (bool) $request->get_param( 'decorative' ) );
		return is_wp_error( $res ) ? $res : $this->ok( $res );
	}

	/**
	 * POST images/<id>/status { status: ignored|restore }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function image_status( $request ) {
		$row = Repository::image( (int) $request['id'] );
		if ( ! $row ) {
			return $this->error( 'helix_a11y_fix_not_found', __( 'Image not found. Run the check again.', 'helix' ), 404 );
		}
		$to = 'ignored' === $request->get_param( 'status' ) ? 'ignored' : 'missing';
		Repository::update_image( (int) $row['id'], array( 'status' => $to ) );
		return $this->ok( Service::image_to_api( Repository::image( (int) $row['id'] ) ) );
	}

	/**
	 * POST undo/<log id>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function undo( $request ) {
		$res = Service::undo( (int) $request['id'] );
		return is_wp_error( $res ) ? $res : $this->ok( $res );
	}

	/**
	 * GET changes (recent change log).
	 *
	 * @return \WP_REST_Response
	 */
	public function changes() {
		$items = array();
		foreach ( Repository::recent( 50 ) as $r ) {
			$user    = get_userdata( (int) $r['user_id'] );
			$items[] = array(
				'id'         => (int) $r['id'],
				'action'     => (string) $r['action'],
				'object_id'  => (int) $r['object_id'],
				'title'      => get_the_title( (int) $r['object_id'] ),
				'old'        => (string) $r['old_value'],
				'new'        => (string) $r['new_value'],
				'user'       => $user ? $user->display_name : '',
				'created_at' => Repository::iso( $r['created_at'] ),
				'undone_at'  => Repository::iso( $r['undone_at'] ),
				'edit_url'   => get_edit_post_link( (int) $r['object_id'], 'raw' ),
			);
		}
		return $this->ok( array( 'items' => $items ) );
	}

	/**
	 * GET markup.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function markup( $request ) {
		if ( ! Repository::ready() ) {
			return $this->list_response( array(), 0, 1, 25 );
		}
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = (int) $request->get_param( 'per_page' ) ? (int) $request->get_param( 'per_page' ) : 25;
		list( $rows, $total ) = Repository::query_markup( $page, $per_page );
		$items = array();
		foreach ( $rows as $r ) {
			$post = get_post( $r['post_id'] );
			if ( ! $post ) {
				continue;
			}
			$dupes = array();
			$empty = 0;
			$tags  = '';
			foreach ( $r['items'] as $it ) {
				if ( 'duplicate_id' === $it['kind'] ) {
					$dupes[] = array(
						'id'    => (string) $it['detail'],
						'count' => (int) $it['count'],
					);
				} else {
					$empty = (int) $it['count'];
					$tags  = (string) $it['detail'];
				}
			}
			$items[] = array(
				'post_id'        => (int) $post->ID,
				'title'          => get_the_title( $post ),
				'type'           => Service::type_label( $post->post_type ),
				'edit_url'       => get_edit_post_link( $post->ID, 'raw' ),
				'view_url'       => get_permalink( $post ),
				'duplicate_ids'  => $dupes,
				'empty_headings' => $empty,
				'heading_tags'   => $tags,
			);
		}
		return $this->list_response( $items, $total, $page, $per_page );
	}

	/**
	 * GET writer/posts?q= : published posts and pages to analyse.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function writer_posts( $request ) {
		$q     = new \WP_Query(
			array(
				'post_type'              => Scanner::post_types(),
				'post_status'            => 'publish',
				's'                      => (string) $request->get_param( 'q' ),
				'posts_per_page'         => 20,
				'orderby'                => '' === (string) $request->get_param( 'q' ) ? 'modified' : 'relevance',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$items = array();
		foreach ( $q->posts as $p ) {
			$items[] = array(
				'id'       => (int) $p->ID,
				'title'    => get_the_title( $p ),
				'type'     => Service::type_label( $p->post_type ),
				'modified' => mysql2date( 'c', $p->post_modified_gmt . '+00:00', false ),
			);
		}
		return $this->ok( array( 'items' => $items ) );
	}

	/**
	 * GET writer/analyze?post_id=.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function writer_analyze( $request ) {
		$post = get_post( (int) $request->get_param( 'post_id' ) );
		if ( ! $post || ( 'publish' !== $post->post_status && ! current_user_can( 'edit_post', $post->ID ) ) ) {
			return $this->error( 'helix_a11y_fix_not_found', __( 'Post not found.', 'helix' ), 404 );
		}
		return $this->ok( Service::analyze_post( $post ) );
	}

	/**
	 * POST writer/text { text, title, lang }: analyse pasted text (nothing is stored).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function writer_text( $request ) {
		$raw = (string) $request->get_param( 'text' );
		if ( strlen( $raw ) > 200000 ) {
			return $this->error( 'helix_a11y_fix_too_long', __( 'That text is too long to analyse here (limit about 30,000 words).', 'helix' ), 413 );
		}
		$text  = Writer::plain_text( wp_kses_post( $raw ) );
		$title = (string) $request->get_param( 'title' );
		$lang  = (string) $request->get_param( 'lang' );
		$lang  = '' !== $lang ? Writer::lang( $lang ) : Writer::lang( get_locale() );
		return $this->ok(
			array(
				'meta'        => Writer::meta_suggestions( $text, $title ),
				'titles'      => '' !== $title ? Writer::title_suggestions( $title, get_bloginfo( 'name' ) ) : array(),
				'readability' => Writer::readability( $text, $lang ),
				'limits'      => array(
					'meta_min'  => Writer::META_MIN,
					'meta_max'  => Writer::META_MAX,
					'title_min' => Writer::TITLE_MIN,
					'title_max' => Writer::TITLE_MAX,
				),
			)
		);
	}

	/**
	 * POST writer/apply { post_id, field, value, confirm }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function writer_apply( $request ) {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return $this->error( 'helix_a11y_fix_confirm', __( 'Confirm the change before saving.', 'helix' ), 428 );
		}
		$post = get_post( (int) $request->get_param( 'post_id' ) );
		if ( ! $post ) {
			return $this->error( 'helix_a11y_fix_not_found', __( 'Post not found.', 'helix' ), 404 );
		}
		$res = Service::apply_writer( $post, (string) $request->get_param( 'field' ), (string) $request->get_param( 'value' ) );
		return is_wp_error( $res ) ? $res : $this->ok( $res );
	}

	/**
	 * GET howto?issue=<id>|code=<knowledge code>.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function howto( $request ) {
		$issue = array();
		$code  = strtolower( (string) $request->get_param( 'code' ) );
		if ( (int) $request->get_param( 'issue' ) ) {
			$row = IssueRepository::get( (int) $request->get_param( 'issue' ) );
			if ( ! $row ) {
				return $this->error( 'helix_a11y_fix_not_found', __( 'Issue not found.', 'helix' ), 404 );
			}
			$issue = IssueRepository::to_api( $row );
			if ( '' === $code ) {
				$code = Service::code_for_issue( array_merge( (array) $row, $issue ) );
			}
		}
		$out = Service::howto( $code, $issue );
		if ( ! $out ) {
			return $this->error( 'helix_a11y_fix_no_guide', __( 'There is no step-by-step guide for this issue yet. Its description and recommendation still apply.', 'helix' ), 404 );
		}
		return $this->ok( $out );
	}
}
