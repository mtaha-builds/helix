<?php
/**
 * WP-CLI commands: wp helix scan|score|issues|report|snapshot|vulnerabilities.
 *
 * @package Helix
 */

namespace Helix\Features\Agency;

use Helix\Diagnostics\ScanManager;
use Helix\Issues\IssueRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Registered only when WP_CLI is defined. Output goes through WP_CLI so it is scriptable
 * (--format=json|csv|table|yaml for list commands).
 */
class Cli {

	/**
	 * Command list (also shown in the UI).
	 *
	 * @return array [ { command, description } ]
	 */
	public static function commands() {
		return array(
			array(
				'command'     => 'wp helix scan [--modules=<list>] [--type=<type>]',
				'description' => __( 'Run a scan to completion and print the score.', 'helix' ),
			),
			array(
				'command'     => 'wp helix score [--format=json]',
				'description' => __( 'Print the latest health score and open issue counts.', 'helix' ),
			),
			array(
				'command'     => 'wp helix issues [--severity=<list>] [--status=<list>] [--per-page=<n>] [--format=<format>]',
				'description' => __( 'List issues.', 'helix' ),
			),
			array(
				'command'     => 'wp helix report [--format=pdf|html|md] [--period=30d] [--sections=<list>] [--output=<file>]',
				'description' => __( 'Build a client report and write it to a file or stdout.', 'helix' ),
			),
			array(
				'command'     => 'wp helix snapshot [<id>] [--format=<format>]',
				'description' => __( 'List snapshots, or show one.', 'helix' ),
			),
			array(
				'command'     => 'wp helix vulnerabilities [--format=<format>]',
				'description' => __( 'List known vulnerabilities reported by vulnerability sources.', 'helix' ),
			),
		);
	}

	/**
	 * Register the command.
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}
		\WP_CLI::add_command( 'helix', new self() );
	}

	/**
	 * Format helper.
	 *
	 * @param array  $items  Rows.
	 * @param array  $fields Fields.
	 * @param string $format Format.
	 * @return void
	 */
	private function out( array $items, array $fields, $format ) {
		$format = in_array( $format, array( 'table', 'json', 'csv', 'yaml', 'count', 'ids' ), true ) ? $format : 'table';
		if ( function_exists( '\WP_CLI\Utils\format_items' ) ) {
			\WP_CLI\Utils\format_items( $format, $items, $fields );
			return;
		}
		\WP_CLI::line( (string) wp_json_encode( $items ) );
	}

	/**
	 * Run a scan to completion.
	 *
	 * ## OPTIONS
	 *
	 * [--modules=<list>]
	 * : Comma-separated module slugs. Default: all.
	 *
	 * [--type=<type>]
	 * : Snapshot type. Default: full.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function scan( $args, $assoc ) {
		$modules = isset( $assoc['modules'] ) ? array_filter( array_map( 'sanitize_key', explode( ',', (string) $assoc['modules'] ) ) ) : array( 'all' );
		$type    = isset( $assoc['type'] ) ? sanitize_key( (string) $assoc['type'] ) : 'full';
		$started = ScanManager::start( $modules ? $modules : array( 'all' ), $type, 'cli' );
		if ( is_wp_error( $started ) ) {
			\WP_CLI::error( $started->get_error_message() );
			return;
		}
		$progress = null;
		$deadline = microtime( true ) + 900;
		do {
			$progress = ScanManager::step( (int) $started['scan_id'], 5.0 );
			if ( is_wp_error( $progress ) ) {
				\WP_CLI::error( $progress->get_error_message() );
				return;
			}
			if ( isset( $progress['done'], $progress['total'] ) ) {
				\WP_CLI::log( sprintf( '%d / %d checks', (int) $progress['done'], (int) $progress['total'] ) );
			}
		} while ( empty( $progress['finished'] ) && microtime( true ) < $deadline );
		if ( empty( $progress['finished'] ) ) {
			\WP_CLI::warning( __( 'The scan is still running in the background.', 'helix' ) );
			return;
		}
		$this->score( array(), array() );
		\WP_CLI::success( __( 'Scan finished.', 'helix' ) );
	}

	/**
	 * Latest score.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table or json.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function score( $args, $assoc ) {
		$d    = ClientMode::data();
		$data = array(
			'score'     => $d['score'],
			'status'    => $d['status'],
			'checked'   => $d['checked'] ? gmdate( 'c', strtotime( $d['checked'] . ' UTC' ) ) : null,
			'critical'  => $d['counts']['critical'],
			'high'      => $d['counts']['high'],
			'medium'    => $d['counts']['medium'],
			'low'       => $d['counts']['low'],
			'info'      => $d['counts']['info'],
			'fixed_30d' => $d['fixed_30d'],
		);
		if ( isset( $assoc['format'] ) && 'json' === $assoc['format'] ) {
			\WP_CLI::line( (string) wp_json_encode( $data ) );
			return;
		}
		$this->out( array( $data ), array_keys( $data ), 'table' );
	}

	/**
	 * List issues.
	 *
	 * ## OPTIONS
	 *
	 * [--severity=<list>]
	 * : critical,high,medium,low,info.
	 *
	 * [--status=<list>]
	 * : Status list or "active". Default: active.
	 *
	 * [--per-page=<n>]
	 * : Max rows (1-100). Default: 50.
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml, count.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function issues( $args, $assoc ) {
		$res   = IssueRepository::query(
			array(
				'severity' => isset( $assoc['severity'] ) ? (string) $assoc['severity'] : null,
				'status'   => isset( $assoc['status'] ) ? (string) $assoc['status'] : 'active',
				'per_page' => isset( $assoc['per-page'] ) ? (int) $assoc['per-page'] : 50,
				'orderby'  => 'severity',
			)
		);
		$items = array();
		foreach ( (array) $res['items'] as $row ) {
			$i       = IssueRepository::to_api( $row );
			$items[] = array(
				'number'        => $i['number'],
				'severity'      => $i['severity'],
				'pillar'        => $i['pillar'],
				'status'        => $i['status'],
				'title'         => $i['title'],
				'last_detected' => $i['last_detected'],
			);
		}
		$this->out( $items, array( 'number', 'severity', 'pillar', 'status', 'title', 'last_detected' ), isset( $assoc['format'] ) ? (string) $assoc['format'] : 'table' );
	}

	/**
	 * Build a client report.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : pdf, html or md. Default: md.
	 *
	 * [--period=<period>]
	 * : 7d, 30d, 90d or since_last. Default: 30d.
	 *
	 * [--sections=<list>]
	 * : Section ids. Default: all built-in sections.
	 *
	 * [--template=<id>]
	 * : Use a saved template.
	 *
	 * [--output=<file>]
	 * : Write to a file instead of stdout (required for pdf).
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function report( $args, $assoc ) {
		if ( ! Repo::ready() ) {
			\WP_CLI::error( __( 'Agency tables are not installed. Open the Helix dashboard once.', 'helix' ) );
			return;
		}
		$format = isset( $assoc['format'] ) && in_array( $assoc['format'], Renderer::FORMATS, true ) ? $assoc['format'] : 'md';
		$raw    = array();
		if ( ! empty( $assoc['template'] ) ) {
			$tpl = Repo::template( (int) $assoc['template'] );
			if ( ! $tpl ) {
				\WP_CLI::error( __( 'Template not found.', 'helix' ) );
				return;
			}
			$raw                = (array) $tpl['config'];
			$raw['template_id'] = (int) $tpl['id'];
		}
		if ( isset( $assoc['period'] ) ) {
			$raw['period'] = (string) $assoc['period'];
		}
		if ( isset( $assoc['sections'] ) ) {
			$raw['sections'] = (string) $assoc['sections'];
		}
		$cfg    = ReportData::config( $raw );
		$report = ReportData::build( $cfg );
		$out    = Renderer::render( $report, $format );
		Repo::log_report( $report, $cfg, $format );
		if ( empty( $assoc['output'] ) ) {
			if ( 'pdf' === $format ) {
				\WP_CLI::error( __( 'PDF needs --output=<file>.', 'helix' ) );
				return;
			}
			\WP_CLI::line( $out['content'] );
			return;
		}
		// Constrain the output path to a protected helix/ folder inside the WordPress
		// uploads directory, and to a safe, fixed extension matching the requested
		// format. Operator-supplied paths (absolute paths outside uploads, or
		// executable extensions) are rejected so a private report cannot be written
		// into a publicly reachable or server-executed location.
		$name_in = wp_basename( (string) $assoc['output'] );
		$name    = sanitize_file_name( $name_in );
		if ( '' === $name ) {
			\WP_CLI::error( __( 'Provide a simple filename for --output.', 'helix' ) );
			return;
		}
		$allowed_ext = array( 'md', 'txt', 'html', 'json', 'csv', 'pdf' );
		$want_ext    = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $want_ext, $allowed_ext, true ) || $want_ext !== strtolower( $format ) ) {
			$name     = preg_replace( '/\.[^.]+$/', '', $name );
			$name    .= '.' . $format;
		}
		$uploads = wp_get_upload_dir();
		$dir     = trailingslashit( $uploads['basedir'] ) . 'helix/reports';
		if ( ! wp_mkdir_p( $dir ) ) {
			\WP_CLI::error( __( 'Could not create the reports folder in uploads.', 'helix' ) );
			return;
		}
		// Protect the folder from direct web access.
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		$path = $dir . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- written inside our own protected uploads folder.
		if ( false === file_put_contents( $path, $out['content'] ) ) {
			\WP_CLI::error( __( 'Could not write the file.', 'helix' ) );
			return;
		}
		/* translators: 1: path, 2: bytes */
		\WP_CLI::success( sprintf( __( 'Wrote %1$s (%2$d bytes).', 'helix' ), $path, strlen( $out['content'] ) ) );
	}

	/**
	 * List snapshots or show one.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : Snapshot id or number.
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function snapshot( $args, $assoc ) {
		$format = isset( $assoc['format'] ) ? (string) $assoc['format'] : 'table';
		if ( ! empty( $args[0] ) ) {
			$key = (string) $args[0];
			$row = ctype_digit( $key ) ? \Helix\Snapshots\SnapshotRepository::get( (int) $key, false ) : \Helix\Snapshots\SnapshotRepository::get_by_number( $key, false );
			if ( ! $row ) {
				\WP_CLI::error( __( 'Snapshot not found.', 'helix' ) );
				return;
			}
			$item = array(
				'id'           => (int) $row['id'],
				'number'       => (string) $row['number'],
				'type'         => (string) $row['type'],
				'status'       => (string) $row['status'],
				'score'        => isset( $row['health_score'] ) ? $row['health_score'] : null,
				'created_at'   => (string) $row['created_at'],
				'completed_at' => (string) $row['completed_at'],
			);
			$this->out( array( $item ), array_keys( $item ), $format );
			return;
		}
		$res   = \Helix\Snapshots\SnapshotRepository::query( array( 'per_page' => 50 ) );
		$items = array();
		foreach ( (array) ( isset( $res['items'] ) ? $res['items'] : array() ) as $row ) {
			$items[] = array(
				'id'         => isset( $row['id'] ) ? (int) $row['id'] : 0,
				'number'     => isset( $row['number'] ) ? (string) $row['number'] : '',
				'type'       => isset( $row['type'] ) ? (string) $row['type'] : '',
				'status'     => isset( $row['status'] ) ? (string) $row['status'] : '',
				'score'      => isset( $row['health_score'] ) ? $row['health_score'] : ( isset( $row['score'] ) ? $row['score'] : null ),
				'created_at' => isset( $row['created_at'] ) ? (string) $row['created_at'] : '',
			);
		}
		$this->out( $items, array( 'id', 'number', 'type', 'status', 'score', 'created_at' ), $format );
	}

	/**
	 * Known vulnerabilities.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml, count.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function vulnerabilities( $args, $assoc ) {
		$vulns = apply_filters( 'helix_component_vulnerabilities', array() );
		$items = array();
		foreach ( is_array( $vulns ) ? $vulns : array() as $v ) {
			if ( ! is_array( $v ) ) {
				continue;
			}
			$items[] = array(
				'component' => isset( $v['component'] ) ? (string) $v['component'] : ( isset( $v['slug'] ) ? (string) $v['slug'] : '' ),
				'version'   => isset( $v['version'] ) ? (string) $v['version'] : '',
				'severity'  => isset( $v['severity'] ) ? (string) $v['severity'] : '',
				'title'     => isset( $v['title'] ) ? (string) $v['title'] : '',
			);
		}
		if ( ! $items && ! has_filter( 'helix_component_vulnerabilities' ) ) {
			\WP_CLI::warning( __( 'No vulnerability source is enabled.', 'helix' ) );
		}
		$this->out( $items, array( 'component', 'version', 'severity', 'title' ), isset( $assoc['format'] ) ? (string) $assoc['format'] : 'table' );
	}
}
