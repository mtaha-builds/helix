<?php
/**
 * REST routes of the agency kit (all require helix_manage).
 *
 * @package Helix
 */

namespace Helix\Features\Agency;

use Helix\Rest\Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Routes under helix/v1/agency/*.
 */
class RestController extends Controller {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$id = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
		);
		$this->route( '/agency/settings', 'GET', array( $this, 'get_settings' ) );
		$this->route( '/agency/settings', 'POST', array( $this, 'save_settings' ) );
		$this->route( '/agency/logos', 'GET', array( $this, 'logos' ) );
		$this->route( '/agency/overview', 'GET', array( $this, 'overview' ) );

		$this->route( '/agency/report/sections', 'GET', array( $this, 'sections' ) );
		$this->route( '/agency/report/preview', 'POST', array( $this, 'preview' ) );
		$this->route(
			'/agency/report/export',
			'POST',
			array( $this, 'export' ),
			array(
				'format' => array(
					'type' => 'string',
					'enum' => Renderer::FORMATS,
				),
			)
		);
		$this->route( '/agency/reports', 'GET', array( $this, 'reports' ), $this->pagination_args() );

		$this->route( '/agency/templates', 'GET', array( $this, 'templates' ) );
		$this->route( '/agency/templates', 'POST', array( $this, 'save_template' ) );
		$this->route( '/agency/templates/(?P<id>\d+)', 'POST', array( $this, 'save_template' ), $id );
		$this->route( '/agency/templates/(?P<id>\d+)', 'DELETE', array( $this, 'delete_template' ), $id );

		$this->route( '/agency/channels', 'GET', array( $this, 'channels' ) );
		$this->route( '/agency/channels', 'POST', array( $this, 'save_channel' ) );
		$this->route( '/agency/channels/(?P<id>\d+)', 'POST', array( $this, 'save_channel' ), $id );
		$this->route( '/agency/channels/(?P<id>\d+)', 'DELETE', array( $this, 'delete_channel' ), $id );
		$this->route( '/agency/channels/(?P<id>\d+)/test', 'POST', array( $this, 'test_channel' ), $id );
		$this->route( '/agency/channels/(?P<id>\d+)/secret', 'POST', array( $this, 'channel_secret' ), $id );
		$this->route( '/agency/deliveries', 'GET', array( $this, 'deliveries' ), $this->pagination_args() );

		$this->route( '/agency/schedules', 'GET', array( $this, 'schedules' ) );
		$this->route( '/agency/schedules', 'POST', array( $this, 'save_schedule' ) );
		$this->route( '/agency/schedules/(?P<id>\d+)', 'POST', array( $this, 'save_schedule' ), $id );
		$this->route( '/agency/schedules/(?P<id>\d+)', 'DELETE', array( $this, 'delete_schedule' ), $id );
		$this->route( '/agency/schedules/(?P<id>\d+)/run', 'POST', array( $this, 'run_schedule' ), $id );
	}

	/**
	 * Error when the feature tables are missing.
	 *
	 * @return \WP_Error|null
	 */
	private function not_ready() {
		if ( Repo::ready() ) {
			return null;
		}
		return $this->error( 'helix_agency_not_installed', __( 'The agency tables are not installed yet. Reload the Helix dashboard once to finish setup.', 'helix' ), 503 );
	}

	/**
	 * Request body as array.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array
	 */
	private function body( $request ) {
		$p = $request->get_json_params();
		if ( ! is_array( $p ) || ! $p ) {
			$p = $request->get_body_params();
		}
		return is_array( $p ) ? $p : array();
	}

	/**
	 * Paged list.
	 *
	 * @param array            $res     items,total.
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	private function paged( array $res, $request ) {
		$per = max( 1, min( 100, (int) ( $request->get_param( 'per_page' ) ? $request->get_param( 'per_page' ) : 25 ) ) );
		return $this->list_response( $res['items'], $res['total'], max( 1, (int) $request->get_param( 'page' ) ), $per );
	}

	// White-label.

	/**
	 * GET settings.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_settings() {
		return $this->ok( WhiteLabel::to_api() );
	}

	/**
	 * POST settings.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_settings( $request ) {
		$clean = WhiteLabel::validate( $this->body( $request ) );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		Feature::instance()->update_settings( $clean );
		\Helix\Core\Events::emit( 'agency.settings', 'info', __( 'Agency settings updated', 'helix' ), array( 'keys' => array_keys( $clean ) ) );
		return $this->ok( WhiteLabel::to_api() );
	}

	/**
	 * GET logos: recent image attachments for the logo picker.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function logos( $request ) {
		$q     = new \WP_Query(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => array( 'image/png', 'image/svg+xml', 'image/jpeg', 'image/webp', 'image/gif' ),
				'posts_per_page' => 48,
				'paged'          => max( 1, (int) $request->get_param( 'page' ) ),
				's'              => sanitize_text_field( (string) $request->get_param( 'search' ) ),
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => false,
			)
		);
		$items = array();
		foreach ( $q->posts as $p ) {
			$url = wp_get_attachment_image_url( $p->ID, 'thumbnail' );
			if ( ! $url ) {
				continue;
			}
			$items[] = array(
				'id'    => (int) $p->ID,
				'title' => get_the_title( $p ),
				'thumb' => (string) $url,
				'url'   => (string) wp_get_attachment_image_url( $p->ID, 'medium' ),
			);
		}
		return $this->list_response( $items, (int) $q->found_posts, max( 1, (int) $request->get_param( 'page' ) ), 48 );
	}

	/**
	 * GET overview: counts for the /agency landing page.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function overview() {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$channels  = Repo::channel_rows();
		$schedules = Repo::schedule_rows();
		$reports   = Repo::reports( 1, 5 );
		$deliv     = Repo::deliveries( array( 'per_page' => 5 ) );
		return $this->ok(
			array(
				'brand'      => WhiteLabel::brand(),
				'channels'   => array(
					'total'      => count( $channels ),
					'enabled'    => count( wp_list_filter( $channels, array( 'enabled' => '1' ) ) ),
					'failed_24h' => Repo::failed_since( DAY_IN_SECONDS ),
				),
				'schedules'  => array(
					'total'   => count( $schedules ),
					'enabled' => count( wp_list_filter( $schedules, array( 'enabled' => '1' ) ) ),
					'next'    => $this->next_schedule( $schedules ),
				),
				'templates'  => count( Repo::templates() ),
				'reports'    => $reports,
				'deliveries' => $deliv,
				'cli'        => array(
					'available' => true,
					'commands'  => Cli::commands(),
				),
				'wpcom'      => \Helix\Helpers\Http::is_wpcom(),
			)
		);
	}

	/**
	 * Earliest next run.
	 *
	 * @param array $rows Schedules.
	 * @return array|null
	 */
	private function next_schedule( array $rows ) {
		$best = null;
		foreach ( $rows as $r ) {
			if ( (int) $r['enabled'] && $r['next_run_at'] && ( null === $best || $r['next_run_at'] < $best['next_run_at'] ) ) {
				$best = $r;
			}
		}
		return $best ? array(
			'id'          => (int) $best['id'],
			'name'        => (string) $best['name'],
			'next_run_at' => Repo::iso( $best['next_run_at'] ),
		) : null;
	}

	// Reports.

	/**
	 * GET sections.
	 *
	 * @return \WP_REST_Response
	 */
	public function sections() {
		return $this->ok(
			array(
				'items'   => ReportData::available(),
				'formats' => Renderer::FORMATS,
				'periods' => array(
					array(
						'value' => '7d',
						'label' => __( 'Last 7 days', 'helix' ),
					),
					array(
						'value' => '30d',
						'label' => __( 'Last 30 days', 'helix' ),
					),
					array(
						'value' => '90d',
						'label' => __( 'Last 90 days', 'helix' ),
					),
					array(
						'value' => 'since_last',
						'label' => __( 'Since the last report', 'helix' ),
					),
					array(
						'value' => 'custom',
						'label' => __( 'Custom range', 'helix' ),
					),
				),
			)
		);
	}

	/**
	 * POST preview: { html, report }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview( $request ) {
		$cfg = ReportData::config( $this->body( $request ) );
		if ( ! $cfg['sections'] ) {
			return $this->error( 'helix_agency_sections', __( 'Choose at least one section.', 'helix' ) );
		}
		$report = ReportData::build( $cfg );
		return $this->ok(
			array(
				'html'   => Renderer::html( $report ),
				'report' => $report,
			)
		);
	}

	/**
	 * POST export: { filename, mime, content (base64 for pdf, text otherwise), encoding }.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function export( $request ) {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$body   = $this->body( $request );
		$format = isset( $body['format'] ) && in_array( $body['format'], Renderer::FORMATS, true ) ? $body['format'] : 'pdf';
		$cfg    = ReportData::config( $body );
		if ( ! $cfg['sections'] ) {
			return $this->error( 'helix_agency_sections', __( 'Choose at least one section.', 'helix' ) );
		}
		$report = ReportData::build( $cfg );
		$out    = Renderer::render( $report, $format );
		$log_id = Repo::log_report( $report, $cfg, $format );
		\Helix\Core\Events::emit(
			'agency.report_exported',
			'info',
			__( 'Client report exported', 'helix' ),
			array(
				'format'    => $format,
				'report_id' => $log_id,
			)
		);
		$binary = 'pdf' === $format;
		return $this->ok(
			array(
				'id'       => $log_id,
				'filename' => $out['filename'],
				'mime'     => $out['mime'],
				'encoding' => $binary ? 'base64' : 'utf8',
				'content'  => $binary ? base64_encode( $out['content'] ) : $out['content'], // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary PDF over JSON.
				'bytes'    => strlen( $out['content'] ),
			)
		);
	}

	/**
	 * GET reports history.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function reports( $request ) {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		return $this->paged( Repo::reports( (int) $request->get_param( 'page' ), (int) ( $request->get_param( 'per_page' ) ? $request->get_param( 'per_page' ) : 25 ) ), $request );
	}

	// Templates.

	/**
	 * GET templates.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function templates() {
		$e = $this->not_ready();
		return $e ? $e : $this->ok( array( 'items' => Repo::templates() ) );
	}

	/**
	 * POST template (create / update).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_template( $request ) {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$id   = (int) $request->get_param( 'id' );
		$body = $this->body( $request );
		if ( $id && ! Repo::template( $id ) ) {
			return $this->error( 'helix_agency_not_found', __( 'Template not found.', 'helix' ), 404 );
		}
		$name = isset( $body['name'] ) ? trim( sanitize_text_field( (string) $body['name'] ) ) : '';
		if ( '' === $name ) {
			return $this->error( 'helix_agency_name', __( 'Give the template a name.', 'helix' ) );
		}
		$cfg = ReportData::config( isset( $body['config'] ) && is_array( $body['config'] ) ? $body['config'] : array() );
		unset( $cfg['template_id'] );
		$id = Repo::save_template( $id, $name, $cfg );
		return $this->ok( Repo::template( $id ) );
	}

	/**
	 * DELETE template.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_template( $request ) {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$id = (int) $request->get_param( 'id' );
		if ( ! Repo::template( $id ) ) {
			return $this->error( 'helix_agency_not_found', __( 'Template not found.', 'helix' ), 404 );
		}
		Repo::delete_template( $id );
		return $this->ok( array( 'deleted' => true ) );
	}

	// Channels.

	/**
	 * GET channels.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function channels() {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$groups = array();
		foreach ( Dispatcher::event_groups() as $value => $label ) {
			$groups[] = array(
				'value' => $value,
				'label' => $label,
			);
		}
		return $this->ok(
			array(
				'items'        => array_map( array( Repo::class, 'channel_api' ), Repo::channel_rows() ),
				'types'        => Sender::TYPES,
				'event_groups' => $groups,
				'max_rate'     => Dispatcher::MAX_RATE,
			)
		);
	}

	/**
	 * POST channel (create / update).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_channel( $request ) {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$id       = (int) $request->get_param( 'id' );
		$existing = $id ? Repo::channel_row( $id ) : null;
		if ( $id && ! $existing ) {
			return $this->error( 'helix_agency_not_found', __( 'Channel not found.', 'helix' ), 404 );
		}
		$b    = $this->body( $request );
		$type = isset( $b['type'] ) ? sanitize_key( (string) $b['type'] ) : ( $existing ? $existing['type'] : 'webhook' );
		if ( ! in_array( $type, Sender::TYPES, true ) ) {
			return $this->error( 'helix_agency_type', __( 'Unknown channel type.', 'helix' ) );
		}
		$data = array( 'type' => $type );
		if ( isset( $b['name'] ) || ! $existing ) {
			$name = isset( $b['name'] ) ? trim( sanitize_text_field( (string) $b['name'] ) ) : '';
			if ( '' === $name ) {
				return $this->error( 'helix_agency_name', __( 'Give the channel a name.', 'helix' ) );
			}
			$data['name'] = substr( $name, 0, 120 );
		}
		$url = isset( $b['url'] ) ? trim( (string) $b['url'] ) : '';
		if ( '' !== $url ) {
			$valid = Sender::validate_url( $type, $url );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$data['url'] = esc_url_raw( $url, array( 'http', 'https' ) );
		} elseif ( ! $existing ) {
			return $this->error( 'helix_agency_url', __( 'Paste the webhook URL.', 'helix' ) );
		} elseif ( $existing['type'] !== $type ) {
			$valid = Sender::validate_url( $type, (string) $existing['url'] );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
		if ( isset( $b['min_severity'] ) ) {
			$data['min_severity'] = in_array( $b['min_severity'], \Helix\Core\Events::SEVERITIES, true ) ? $b['min_severity'] : 'high';
		}
		if ( isset( $b['events'] ) ) {
			$allowed        = array_keys( Dispatcher::event_groups() );
			$data['events'] = array_values( array_intersect( array_map( 'strval', (array) $b['events'] ), $allowed ) );
		}
		if ( isset( $b['rate_limit'] ) ) {
			$data['rate_limit'] = max( 1, min( Dispatcher::MAX_RATE, (int) $b['rate_limit'] ) );
		}
		if ( isset( $b['enabled'] ) ) {
			$data['enabled'] = rest_sanitize_boolean( $b['enabled'] ) ? 1 : 0;
		}
		if ( 'webhook' === $type && ( ! $existing || '' === (string) $existing['secret'] || ! empty( $b['rotate_secret'] ) ) ) {
			$data['secret'] = wp_generate_password( 40, false );
		}
		$id = Repo::save_channel( $id, $data );
		return $this->ok( Repo::channel_api( Repo::channel_row( $id ) ) );
	}

	/**
	 * DELETE channel.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_channel( $request ) {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$id = (int) $request->get_param( 'id' );
		if ( ! Repo::channel_row( $id ) ) {
			return $this->error( 'helix_agency_not_found', __( 'Channel not found.', 'helix' ), 404 );
		}
		Repo::delete_channel( $id );
		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * POST test: sends one test message right away.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function test_channel( $request ) {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$channel = Repo::channel_row( (int) $request->get_param( 'id' ) );
		if ( ! $channel ) {
			return $this->error( 'helix_agency_not_found', __( 'Channel not found.', 'helix' ), 404 );
		}
		$key = 'helix_agency_test_' . (int) $channel['id'];
		if ( get_transient( $key ) ) {
			return $this->error( 'helix_agency_slow_down', __( 'Wait a few seconds before sending another test.', 'helix' ), 429 );
		}
		set_transient( $key, 1, 5 );
		$brand  = WhiteLabel::brand();
		$result = Dispatcher::send_now(
			$channel,
			array(
				'type'     => 'agency.test',
				'severity' => 'info',
				/* translators: %s: brand name */
				'title'    => sprintf( __( 'Test message from %s', 'helix' ), $brand['name'] ),
				'text'     => __( 'If you can read this, the channel is connected.', 'helix' ),
				'link'     => admin_url( 'admin.php?page=helix&p=/integrations' ),
			)
		);
		return $this->ok(
			array(
				'ok'          => (bool) $result['ok'],
				'code'        => (int) $result['code'],
				'error'       => (string) $result['error'],
				'ms'          => (int) $result['ms'],
				'delivery_id' => (int) $result['delivery_id'],
				'channel'     => Repo::channel_api( Repo::channel_row( (int) $channel['id'] ) ),
			)
		);
	}

	/**
	 * POST secret: reveal the webhook signing secret (manager only, never in lists).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function channel_secret( $request ) {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$channel = Repo::channel_row( (int) $request->get_param( 'id' ) );
		if ( ! $channel || 'webhook' !== $channel['type'] ) {
			return $this->error( 'helix_agency_not_found', __( 'Webhook channel not found.', 'helix' ), 404 );
		}
		return $this->ok( array( 'secret' => (string) $channel['secret'] ) );
	}

	/**
	 * GET deliveries.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function deliveries( $request ) {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$res = Repo::deliveries(
			array(
				'channel'  => (int) $request->get_param( 'channel' ),
				'schedule' => (int) $request->get_param( 'schedule' ),
				'status'   => sanitize_key( (string) $request->get_param( 'status' ) ),
				'page'     => (int) $request->get_param( 'page' ),
				'per_page' => (int) ( $request->get_param( 'per_page' ) ? $request->get_param( 'per_page' ) : 25 ),
			)
		);
		return $this->paged( $res, $request );
	}

	// Schedules.

	/**
	 * GET schedules.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function schedules() {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		return $this->ok(
			array(
				'items'    => array_map( array( Repo::class, 'schedule_api' ), Repo::schedule_rows() ),
				'timezone' => wp_timezone_string(),
				'cron'     => array(
					'disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
					'next'     => wp_next_scheduled( Schedules::CRON ) ? gmdate( 'c', (int) wp_next_scheduled( Schedules::CRON ) ) : null,
				),
			)
		);
	}

	/**
	 * POST schedule.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_schedule( $request ) {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$id       = (int) $request->get_param( 'id' );
		$existing = $id ? Repo::schedule_row( $id ) : null;
		if ( $id && ! $existing ) {
			return $this->error( 'helix_agency_not_found', __( 'Schedule not found.', 'helix' ), 404 );
		}
		$clean = Schedules::validate( $this->body( $request ), $existing ? Repo::schedule_api( $existing ) : array() );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$id = Repo::save_schedule( $id, $clean );
		Schedules::sync_cron();
		return $this->ok( Repo::schedule_api( Repo::schedule_row( $id ) ) );
	}

	/**
	 * DELETE schedule.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_schedule( $request ) {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$id = (int) $request->get_param( 'id' );
		if ( ! Repo::schedule_row( $id ) ) {
			return $this->error( 'helix_agency_not_found', __( 'Schedule not found.', 'helix' ), 404 );
		}
		Repo::delete_schedule( $id );
		Schedules::sync_cron();
		return $this->ok( array( 'deleted' => true ) );
	}

	/**
	 * POST run now.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run_schedule( $request ) {
		$e = $this->not_ready();
		if ( $e ) {
			return $e;
		}
		$row = Repo::schedule_row( (int) $request->get_param( 'id' ) );
		if ( ! $row ) {
			return $this->error( 'helix_agency_not_found', __( 'Schedule not found.', 'helix' ), 404 );
		}
		$key = 'helix_agency_run_' . (int) $row['id'];
		if ( get_transient( $key ) ) {
			return $this->error( 'helix_agency_slow_down', __( 'This schedule ran a moment ago. Try again in a minute.', 'helix' ), 429 );
		}
		set_transient( $key, 1, 60 );
		$result = Schedules::run( $row );
		return $this->ok(
			array(
				'ok'       => (bool) $result['ok'],
				'message'  => (string) $result['message'],
				'schedule' => Repo::schedule_api( Repo::schedule_row( (int) $row['id'] ) ),
			)
		);
	}
}
