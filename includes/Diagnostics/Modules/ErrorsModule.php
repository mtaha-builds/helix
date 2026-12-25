<?php
/**
 * Errors & logs module.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

use Helix\Core\Schema;
use Helix\Core\Settings;
use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ScanContext;
use Helix\Errors\LogParser;
use Helix\Errors\LogReader;
use Helix\Helpers\Environment;
use Helix\Helpers\Json;
use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * Reads PHP / WordPress error logs (grouped), recovery mode state, runtime-captured PHP errors
 * and browser JavaScript errors.
 */
class ErrorsModule extends Module {

	/**
	 * Max findings per log check.
	 *
	 * @var int
	 */
	const MAX_FINDINGS = 40;

	/**
	 * Log types per check.
	 *
	 * @var array
	 */
	const LOG_CHECKS = array(
		'log_fatal'      => array( 'fatal', 'parse' ),
		'log_exceptions' => array( 'exception' ),
		'log_database'   => array( 'database' ),
		'log_warnings'   => array( 'warning' ),
		'log_notices'    => array( 'notice', 'deprecated' ),
	);

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'errors';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Errors & logs', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'PHP and database errors from the logs, grouped, plus recovery mode, captured runtime and browser errors.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'log_sources'    => __( 'Error log sources', 'helix' ),
			'log_read'       => __( 'Read and group log entries', 'helix' ),
			'log_fatal'      => __( 'Fatal and parse errors', 'helix' ),
			'log_exceptions' => __( 'Uncaught exceptions', 'helix' ),
			'log_database'   => __( 'Database errors', 'helix' ),
			'log_warnings'   => __( 'PHP warnings', 'helix' ),
			'log_notices'    => __( 'Notices and deprecations', 'helix' ),
			'log_requests'   => __( 'Errors in cron, AJAX and REST requests', 'helix' ),
			'recovery_mode'  => __( 'Recovery mode and paused extensions', 'helix' ),
			'runtime_events' => __( 'Runtime-captured PHP errors', 'helix' ),
			'js_errors'      => __( 'Browser JavaScript errors', 'helix' ),
		);
	}

	/**
	 * Run a check.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		switch ( $check ) {
			case 'log_sources':
				return $this->check_sources( $check );
			case 'log_read':
				return $this->check_read( $check, $ctx );
			case 'log_requests':
				return $this->check_requests( $check, $ctx );
			case 'recovery_mode':
				return $this->check_recovery( $check );
			case 'runtime_events':
				return $this->check_runtime( $check, $ctx );
			case 'js_errors':
				return $this->check_js( $check );
		}
		if ( isset( self::LOG_CHECKS[ $check ] ) ) {
			return $this->check_log_types( $check, self::LOG_CHECKS[ $check ], $ctx );
		}
		return $this->unknown_check( $check );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Log sources.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Logging configuration (for data and recommendations).
	 *
	 * @return array
	 */
	private function logging_config() {
		$debug_log = defined( 'WP_DEBUG_LOG' ) ? WP_DEBUG_LOG : false;
		if ( is_string( $debug_log ) && ! in_array( strtolower( $debug_log ), array( '', '0', '1', 'true', 'false' ), true ) ) {
			$debug_log_label = Environment::relative_path( $debug_log );
		} else {
			$debug_log_label = $debug_log ? 'true' : 'false';
		}
		$ini = (string) ini_get( 'error_log' );
		return array(
			'wp_debug'          => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'wp_debug_log'      => $debug_log_label,
			'wp_debug_display'  => defined( 'WP_DEBUG_DISPLAY' ) ? (bool) WP_DEBUG_DISPLAY : true,
			'log_errors'        => (bool) ini_get( 'log_errors' ),
			'error_log'         => '' === $ini ? '' : ( ( 'syslog' === strtolower( $ini ) || 0 === strpos( $ini, 'php://' ) ) ? $ini : Environment::relative_path( $ini ) ),
			'error_reporting'   => (int) error_reporting(), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting, WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting
			'log_max_mb'        => (int) Settings::get( 'log_max_mb' ),
			'capture_php'       => (bool) Settings::get( 'capture_php_errors' ),
			'capture_js'        => (bool) Settings::get( 'capture_js_errors' ),
			'fatal_handler_off' => defined( 'WP_DISABLE_FATAL_ERROR_HANDLER' ) && WP_DISABLE_FATAL_ERROR_HANDLER,
		);
	}

	/**
	 * Check: log sources found / readable.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_sources( $check ) {
		$result  = $this->result( $check );
		$config  = $this->logging_config();
		$sources = LogReader::sources();
		$rows    = array();
		$read_ok = 0;
		foreach ( $sources as $source ) {
			$rows[] = array(
				'label'    => $source['label'],
				'origin'   => $source['origin'],
				'active'   => $source['active'],
				'exists'   => $source['exists'],
				'readable' => $source['readable'],
				'size'     => $source['size'],
				'size_h'   => Environment::format_bytes( $source['size'] ),
				'modified' => $source['modified'],
			);
			if ( $source['readable'] ) {
				++$read_ok;
			}

			if ( $source['exists'] && ! $source['readable'] ) {
				$result->finding(
					$this->finding( $check, 'low', __( 'An error log exists but cannot be read', 'helix' ) )
						->type( 'ERR' )
						->confidence( 'confirmed' )
						/* translators: %s: log file */
						->description( sprintf( __( 'The log file %s exists but PHP cannot read it, so errors written there are not analysed.', 'helix' ), $source['label'] ) )
						->evidence(
							array(
								'file'   => $source['label'],
								'origin' => $source['origin'],
							)
						)
						->recommendation(
							array(
								'what'               => __( 'An error log Helix cannot read.', 'helix' ),
								'why'                => __( 'Errors in an unreadable log stay invisible to diagnostics.', 'helix' ),
								'impact'             => __( 'Fatal errors and warnings may go unnoticed.', 'helix' ),
								'how'                => __( 'Make the file readable by the web server user (for example permission 0640 with the web server group), or point WP_DEBUG_LOG to a readable path outside the web root.', 'helix' ),
								'current'            => __( 'Not readable', 'helix' ),
								'suggested'          => __( 'Readable by the PHP user', 'helix' ),
								'where'              => $source['label'],
								'hosting_access'     => true,
								'developer_required' => false,
								'priority'           => 'low',
							)
						)
						->source( 'server', '', '', 0 )
						->fingerprint_parts( array( 'errors', 'log_unreadable', $source['label'] ) )
				);
			}

			if ( $source['readable'] && $source['size'] > 100 * 1048576 ) {
				$result->finding(
					$this->finding( $check, 'low', __( 'An error log file is very large', 'helix' ) )
						->type( 'BUG' )
						->confidence( 'confirmed' )
						/* translators: 1: log file, 2: size */
						->description( sprintf( __( '%1$s is %2$s. Large logs waste disk space, and only the most recent part is analysed.', 'helix' ), $source['label'], Environment::format_bytes( $source['size'] ) ) )
						->evidence(
							array(
								'file' => $source['label'],
								'size' => Environment::format_bytes( $source['size'] ),
							)
						)
						->recommendation(
							array(
								'what'               => __( 'An oversized error log.', 'helix' ),
								'why'                => __( 'Logs that are never rotated keep growing and usually contain the same repeated errors.', 'helix' ),
								'impact'             => __( 'Disk space usage and slower troubleshooting.', 'helix' ),
								'how'                => __( 'Fix the most frequent errors listed in this report, then archive or rotate the log (keep a copy if you still need it). Ask your host to enable log rotation.', 'helix' ),
								'current'            => Environment::format_bytes( $source['size'] ),
								'suggested'          => __( 'Under 100 MB with rotation', 'helix' ),
								'where'              => $source['label'],
								'hosting_access'     => true,
								'developer_required' => false,
								'priority'           => 'low',
							)
						)
						->source( 'server', '', '', 0 )
						->fingerprint_parts( array( 'errors', 'log_large', $source['label'] ) )
				);
			}
		}

		$result->data(
			array(
				'sources' => $rows,
				'config'  => $config,
			)
		);

		if ( 0 === $read_ok ) {
			$how = __( 'To record PHP errors, add these lines to wp-config.php above "That\'s all, stop editing!": define( \'WP_DEBUG\', true ); define( \'WP_DEBUG_LOG\', true ); define( \'WP_DEBUG_DISPLAY\', false ); — errors are then written to wp-content/debug.log without being shown to visitors. A custom path outside the web root is safer, e.g. define( \'WP_DEBUG_LOG\', \'/path/outside/webroot/debug.log\' ). Turn WP_DEBUG off again when you are done on a production site.', 'helix' );
			$result->status( 'warn' )
				->message( __( 'No readable error log was found, so PHP and database errors cannot be analysed from logs.', 'helix' ) )
				->limitation( __( 'No error log is accessible. Absence of logged errors here does not mean the site has no errors.', 'helix' ) )
				->finding(
					$this->finding( $check, 'info', __( 'No error log is available for analysis', 'helix' ) )
						->type( 'REC' )
						->confidence( 'informational' )
						->description( __( 'Helix could not find a readable PHP or WordPress error log. Errors that happen on this site are therefore not visible in this report.', 'helix' ) )
						->evidence( $config )
						->recommendation(
							array(
								'what'               => __( 'Error logging is off or the log is not accessible.', 'helix' ),
								'why'                => __( 'Without a log, fatal errors, warnings and database errors cannot be detected or grouped.', 'helix' ),
								'impact'             => __( 'Bugs can remain unnoticed until visitors report them.', 'helix' ),
								'how'                => $how,
								'current'            => sprintf( 'WP_DEBUG=%s, WP_DEBUG_LOG=%s, log_errors=%s', $config['wp_debug'] ? 'true' : 'false', $config['wp_debug_log'], $config['log_errors'] ? 'On' : 'Off' ),
								'suggested'          => 'WP_DEBUG=true, WP_DEBUG_LOG=true, WP_DEBUG_DISPLAY=false',
								'where'              => 'wp-config.php',
								'hosting_access'     => false,
								'developer_required' => false,
								'priority'           => 'info',
							)
						)
						->source( 'config', '', 'wp-config.php', 0 )
						->fingerprint_parts( array( 'errors', 'no_log_available' ) )
				);
			if ( ! $config['capture_php'] ) {
				$result->limitation( __( 'Runtime error capture is also off (Settings → Capture PHP errors).', 'helix' ) );
			}
			return $result;
		}

		$stale = true;
		foreach ( $sources as $source ) {
			if ( $source['readable'] && $source['active'] ) {
				$stale = false;
			}
		}
		$result->status( 'pass' )
			/* translators: %d: number of logs */
			->message( sprintf( _n( '%d readable error log found.', '%d readable error logs found.', $read_ok, 'helix' ), $read_ok ) )
			->limitation( __( 'Only errors that PHP or WordPress wrote to these logs are visible; errors hidden by error_reporting, sent to other logs or to syslog are not.', 'helix' ) );
		if ( $stale ) {
			$result->limitation( __( 'None of the found logs is the currently configured destination, so they may only contain older errors.', 'helix' ) );
		}
		return $result;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Log reading and grouped findings.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Reading budget for one pass.
	 *
	 * @param ScanContext $ctx Context.
	 * @return float
	 */
	private function budget( ScanContext $ctx ) {
		return max( 0.5, min( 2.5, $ctx->time_left() - 0.4 ) );
	}

	/**
	 * Check: read and group the logs (batched).
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_read( $check, ScanContext $ctx ) {
		$result = $this->result( $check );
		$read   = LogReader::result( $ctx, $this->budget( $ctx ) );
		if ( ! $read['complete'] ) {
			$ctx->again( $check );
			$bytes = (int) $read['stats']['bytes'];
			/* translators: %s: bytes read */
			return $result->status( 'info' )->message( sprintf( __( 'Reading logs… %s so far.', 'helix' ), Environment::format_bytes( $bytes ) ) );
		}
		$counts = array();
		foreach ( LogParser::TYPES as $type ) {
			$counts[ $type ] = array(
				'groups'      => 0,
				'occurrences' => 0,
			);
		}
		foreach ( $read['groups'] as $group ) {
			if ( isset( $counts[ $group['type'] ] ) ) {
				++$counts[ $group['type'] ]['groups'];
				$counts[ $group['type'] ]['occurrences'] += (int) $group['count'];
			}
		}
		$stats = $read['stats'];
		$result->data(
			array(
				'sources' => $read['sources'],
				'stats'   => array(
					'bytes_read'   => (int) $stats['bytes'],
					'bytes_read_h' => Environment::format_bytes( (int) $stats['bytes'] ),
					'entries'      => (int) $stats['entries'],
					'other_lines'  => (int) $stats['other'],
					'groups'       => count( $read['groups'] ),
					'window_from'  => $this->iso( $stats['from'] ),
					'window_to'    => $this->iso( $stats['to'] ),
				),
				'by_type' => $counts,
			)
		);
		foreach ( $read['limitations'] as $note ) {
			$result->limitation( $note );
		}
		if ( empty( $read['sources'] ) ) {
			return $result->status( 'na' )
				->message( __( 'There is no readable, non-empty error log to analyse.', 'helix' ) )
				->limitation( __( 'No error log content was available, so no logged errors could be found. This does not prove the site has no errors.', 'helix' ) );
		}
		$result->status( 'pass' )->message(
			sprintf(
				/* translators: 1: bytes, 2: logs, 3: entries, 4: groups */
				__( 'Read %1$s from %2$d log(s): %3$d entries in %4$d distinct errors.', 'helix' ),
				Environment::format_bytes( (int) $stats['bytes'] ),
				count( $read['sources'] ),
				(int) $stats['entries'],
				count( $read['groups'] )
			)
		);
		return $result;
	}

	/**
	 * Check: findings for some log entry types.
	 *
	 * @param string      $check Check.
	 * @param string[]    $types Types.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_log_types( $check, array $types, ScanContext $ctx ) {
		$result = $this->result( $check );
		$read   = LogReader::result( $ctx, $this->budget( $ctx ) );
		if ( ! $read['complete'] ) {
			$ctx->again( $check );
			return $result->status( 'info' )->message( __( 'Reading logs…', 'helix' ) );
		}
		$label = $this->types_label( $types );
		if ( empty( $read['sources'] ) ) {
			return $result->status( 'na' )
				/* translators: %s: error types */
				->message( sprintf( __( 'No error log could be read, so %s cannot be detected from logs.', 'helix' ), $label ) )
				->limitation( __( 'No error log is accessible. This does not mean none occurred.', 'helix' ) );
		}

		$groups = array();
		foreach ( $read['groups'] as $group ) {
			if ( in_array( $group['type'], $types, true ) ) {
				$groups[] = $group;
			}
		}
		$rows = array();
		foreach ( array_slice( $groups, 0, 50 ) as $group ) {
			$rows[] = $this->group_row( $group );
		}
		$result->data(
			array(
				'groups' => $rows,
				'total'  => count( $groups ),
			)
		);
		foreach ( $read['limitations'] as $note ) {
			$result->limitation( $note );
		}
		$result->limitation( __( 'Only errors written to the readable logs within the analysed window are visible.', 'helix' ) );

		if ( empty( $groups ) ) {
			/* translators: %s: error types */
			return $result->status( 'pass' )->message( sprintf( __( 'No %s in the analysed logs.', 'helix' ), $label ) );
		}

		$occurrences = 0;
		$recent      = 0;
		foreach ( $groups as $i => $group ) {
			$occurrences += (int) $group['count'];
			if ( $this->age_days( $group['last_seen'] ) <= 7 ) {
				++$recent;
			}
			if ( $i < self::MAX_FINDINGS ) {
				$result->finding( $this->group_finding( $check, $group, $ctx ) );
			}
		}
		if ( count( $groups ) > self::MAX_FINDINGS ) {
			/* translators: 1: shown, 2: total */
			$result->limitation( sprintf( __( 'Only the %1$d most important of %2$d distinct errors are reported as issues; the rest are listed in the data.', 'helix' ), self::MAX_FINDINGS, count( $groups ) ) );
		}
		$severe = (bool) array_intersect( $types, array( 'fatal', 'parse', 'exception', 'database' ) );
		$result->status( $severe ? 'fail' : 'warn' )->message(
			sprintf(
				/* translators: 1: distinct errors, 2: error types, 3: occurrences, 4: recent groups */
				__( '%1$d distinct %2$s (%3$d occurrences); %4$d seen in the last 7 days.', 'helix' ),
				count( $groups ),
				$label,
				$occurrences,
				$recent
			)
		);
		return $result;
	}

	/**
	 * Translated label for a type set.
	 *
	 * @param string[] $types Types.
	 * @return string
	 */
	private function types_label( array $types ) {
		$map = array(
			'fatal'      => __( 'fatal errors', 'helix' ),
			'parse'      => __( 'parse errors', 'helix' ),
			'exception'  => __( 'uncaught exceptions', 'helix' ),
			'database'   => __( 'database errors', 'helix' ),
			'warning'    => __( 'PHP warnings', 'helix' ),
			'notice'     => __( 'notices', 'helix' ),
			'deprecated' => __( 'deprecations', 'helix' ),
		);
		$out = array();
		foreach ( $types as $type ) {
			if ( isset( $map[ $type ] ) ) {
				$out[] = $map[ $type ];
			}
		}
		return implode( ' / ', $out );
	}

	/**
	 * Short label for one type.
	 *
	 * @param string $type Type.
	 * @return string
	 */
	private function type_title( $type ) {
		$map = array(
			'fatal'      => __( 'PHP fatal error', 'helix' ),
			'parse'      => __( 'PHP parse error', 'helix' ),
			'exception'  => __( 'Uncaught exception', 'helix' ),
			'database'   => __( 'Database error', 'helix' ),
			'warning'    => __( 'PHP warning', 'helix' ),
			'notice'     => __( 'PHP notice', 'helix' ),
			'deprecated' => __( 'PHP deprecation', 'helix' ),
			'js'         => __( 'JavaScript error', 'helix' ),
		);
		return isset( $map[ $type ] ) ? $map[ $type ] : __( 'Error', 'helix' );
	}

	/**
	 * Severity for a log type.
	 *
	 * @param string $type Type.
	 * @return string
	 */
	private function severity_for( $type ) {
		switch ( $type ) {
			case 'fatal':
			case 'parse':
				return 'critical';
			case 'exception':
			case 'database':
				return 'high';
			case 'warning':
				return 'medium';
		}
		return 'low';
	}

	/**
	 * Confidence from recency: the error is confirmed by the log, but an old one may be fixed.
	 *
	 * @param string|null $last_seen UTC.
	 * @return string
	 */
	private function confidence_for( $last_seen ) {
		$age = $this->age_days( $last_seen );
		if ( $age <= 7 ) {
			return 'confirmed';
		}
		if ( $age <= 30 ) {
			return 'likely';
		}
		return 'possible';
	}

	/**
	 * Age in days (PHP_INT_MAX/2 when unknown → treated as old; unknown times count as 8 days).
	 *
	 * @param string|null $utc UTC datetime.
	 * @return float
	 */
	private function age_days( $utc ) {
		if ( empty( $utc ) ) {
			return 8.0;
		}
		$ts = strtotime( $utc . ' UTC' );
		if ( ! $ts ) {
			return 8.0;
		}
		return max( 0.0, ( time() - $ts ) / DAY_IN_SECONDS );
	}

	/**
	 * ISO 8601 or null.
	 *
	 * @param string|null $utc UTC datetime.
	 * @return string|null
	 */
	private function iso( $utc ) {
		if ( empty( $utc ) ) {
			return null;
		}
		return gmdate( 'c', strtotime( $utc . ' UTC' ) );
	}

	/**
	 * Group → data row for the UI.
	 *
	 * @param array $group Group.
	 * @return array
	 */
	private function group_row( array $group ) {
		return array(
			'type'       => $group['type'],
			'message'    => $group['message'],
			'file'       => $group['file'],
			'line'       => (int) $group['line'],
			'count'      => (int) $group['count'],
			'first_seen' => $this->iso( $group['first_seen'] ),
			'last_seen'  => $this->iso( $group['last_seen'] ),
			'component'  => $group['component'],
			'contexts'   => $group['contexts'],
		);
	}

	/**
	 * Human name of a component.
	 *
	 * @param array       $component { type, slug }.
	 * @param ScanContext $ctx       Context.
	 * @return string
	 */
	private function component_name( array $component, ScanContext $ctx ) {
		$type = isset( $component['type'] ) ? $component['type'] : 'other';
		$slug = isset( $component['slug'] ) ? (string) $component['slug'] : '';
		if ( 'plugin' === $type && '' !== $slug ) {
			$plugins = $ctx->cache(
				'errors_get_plugins',
				static function () {
					if ( ! function_exists( 'get_plugins' ) ) {
						require_once ABSPATH . 'wp-admin/includes/plugin.php';
					}
					return get_plugins();
				}
			);
			foreach ( (array) $plugins as $file => $data ) {
				if ( 0 === strpos( $file, $slug . '/' ) || $slug . '.php' === $file ) {
					/* translators: %s: plugin name */
					return sprintf( __( 'plugin "%s"', 'helix' ), $data['Name'] );
				}
			}
			/* translators: %s: plugin folder */
			return sprintf( __( 'plugin "%s"', 'helix' ), $slug );
		}
		if ( 'theme' === $type && '' !== $slug ) {
			$theme = wp_get_theme( $slug );
			/* translators: %s: theme name */
			return sprintf( __( 'theme "%s"', 'helix' ), $theme->exists() ? $theme->get( 'Name' ) : $slug );
		}
		if ( 'mu-plugin' === $type ) {
			/* translators: %s: file */
			return sprintf( __( 'must-use plugin "%s"', 'helix' ), $slug );
		}
		if ( 'dropin' === $type ) {
			/* translators: %s: file */
			return sprintf( __( 'drop-in "%s"', 'helix' ), $slug );
		}
		if ( 'core' === $type ) {
			return __( 'WordPress core', 'helix' );
		}
		return __( 'an unknown component', 'helix' );
	}

	/**
	 * Finding source type for a component type.
	 *
	 * @param string $type Component type.
	 * @return string
	 */
	private function source_type( $type ) {
		return in_array( $type, array( 'core', 'plugin', 'theme', 'mu-plugin', 'dropin' ), true ) ? $type : 'other';
	}

	/**
	 * Build a finding for a log group.
	 *
	 * @param string      $check Check.
	 * @param array       $group Group.
	 * @param ScanContext $ctx   Context.
	 * @return Finding
	 */
	private function group_finding( $check, array $group, ScanContext $ctx ) {
		$type       = $group['type'];
		$severity   = $this->severity_for( $type );
		$confidence = $this->confidence_for( $group['last_seen'] );
		$component  = $group['component'];
		$name       = $this->component_name( $component, $ctx );
		$short      = 'exception' === $type ? (string) preg_replace( '/^Uncaught\s+/', '', $group['message'] ) : $group['message'];
		$title      = sprintf( '%s: %s', $this->type_title( $type ), LogParser::cut( $short, 140 ) );
		$hint       = $this->hint( $group, $name );
		$age        = $this->age_days( $group['last_seen'] );

		$desc = sprintf(
			/* translators: 1: error type, 2: count, 3: component */
			_n( 'A %1$s was logged %2$d time, attributed to %3$s.', 'A %1$s was logged %2$d times, attributed to %3$s.', (int) $group['count'], 'helix' ),
			strtolower( $this->type_title( $type ) ),
			(int) $group['count'],
			$name
		);
		if ( '' !== $group['file'] ) {
			/* translators: 1: file, 2: line */
			$desc .= ' ' . sprintf( __( 'Location: %1$s line %2$d.', 'helix' ), $group['file'], (int) $group['line'] );
		}
		if ( ! empty( $group['contexts'] ) ) {
			/* translators: %s: request types */
			$desc .= ' ' . sprintf( __( 'Seen during %s requests.', 'helix' ), implode( ', ', array_map( 'strtoupper', $group['contexts'] ) ) );
		}
		if ( $age > 30 ) {
			/* translators: %d: days */
			$desc .= ' ' . sprintf( __( 'Last seen %d days ago; it may already be fixed.', 'helix' ), (int) $age );
		}
		if ( 'stack' === $group['via'] ) {
			$desc .= ' ' . __( 'The error was raised inside WordPress core, but the stack trace points to this component as the caller.', 'helix' );
		} elseif ( 'textdomain' === $group['via'] ) {
			$desc .= ' ' . __( 'Attributed by the text domain named in the notice.', 'helix' );
		} elseif ( 'output' === $group['via'] ) {
			$desc .= ' ' . __( 'Attributed to the file that started the output.', 'helix' );
		} elseif ( 'caller' === $group['via'] ) {
			$desc .= ' ' . __( 'Attributed to the function that ran the query.', 'helix' );
		}

		$evidence = array(
			'type'           => $type,
			'level'          => $group['level'],
			'message'        => $group['message'],
			'file'           => $group['file'],
			'line'           => (int) $group['line'],
			'lines'          => $group['lines'],
			'occurrences'    => (int) $group['count'],
			'component'      => $component,
			'attributed_via' => $group['via'],
			'contexts'       => $group['contexts'],
			'log_sources'    => $group['sources'],
			'sample'         => $group['sample'],
		);
		if ( ! empty( $group['trace_components'] ) ) {
			$evidence['stack_components'] = $group['trace_components'];
		}
		if ( ! empty( $group['related'] ) ) {
			$evidence['related'] = $group['related'];
		}
		if ( 'database' === $type ) {
			$evidence['query']  = $group['query'];
			$evidence['caller'] = $group['caller'];
		}
		if ( ! empty( $hint['evidence'] ) ) {
			$evidence = array_merge( $evidence, $hint['evidence'] );
		}

		$priority = $severity;
		if ( 'possible' === $confidence && in_array( $priority, array( 'critical', 'high' ), true ) ) {
			$priority = 'medium';
		}

		return $this->finding( $check, $severity, $title )
			->type( 'database' === $type ? 'DB' : 'ERR' )
			->confidence( $confidence )
			->description( $desc )
			->evidence( $evidence )
			->recommendation(
				array(
					'what'               => $hint['what'],
					'why'                => $hint['why'],
					'impact'             => $hint['impact'],
					'how'                => $hint['how'],
					'current'            => isset( $hint['current'] ) ? $hint['current'] : '',
					'suggested'          => isset( $hint['suggested'] ) ? $hint['suggested'] : '',
					'where'              => isset( $hint['where'] ) ? $hint['where'] : ( '' !== $group['file'] ? $group['file'] : $name ),
					'hosting_access'     => ! empty( $hint['hosting_access'] ),
					'developer_required' => ! isset( $hint['developer_required'] ) || $hint['developer_required'],
					'priority'           => $priority,
				)
			)
			->source( $this->source_type( $component['type'] ), (string) $component['slug'], (string) $group['file'], (int) $group['line'] )
			->fingerprint_parts( LogReader::fingerprint_parts( array( $type, $group['norm'], $group['key_file'] ) ) )
			->occurrences( (int) $group['count'], $group['first_seen'], $group['last_seen'] );
	}

	/**
	 * Resolution hints by error pattern.
	 *
	 * @param array  $group Group (type, message, file, related, component).
	 * @param string $name  Component name.
	 * @return array what, why, impact, how, current?, suggested?, where?, hosting_access?, developer_required?, evidence?
	 */
	private function hint( array $group, $name ) {
		$msg  = (string) $group['message'];
		$type = (string) $group['type'];
		/* translators: %s: component name */
		$update = sprintf( __( 'Update %s to its latest version; if the error persists, report it to its developer with the log sample.', 'helix' ), $name );

		if ( preg_match( '/Allowed memory size of (\d+) bytes exhausted/i', $msg, $m ) ) {
			$limit = (int) $m[1];
			$wp    = defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '';
			return array(
				'what'               => __( 'PHP ran out of memory.', 'helix' ),
				'why'                => __( 'A request needed more memory than the memory_limit allows, so PHP stopped it.', 'helix' ),
				'impact'             => __( 'Affected pages, imports, backups or admin screens fail with a critical error or white screen.', 'helix' ),
				'how'                => sprintf(
					/* translators: %s: component */
					__( 'Raise the limit (WP_MEMORY_LIMIT in wp-config.php, or memory_limit in php.ini / hosting panel). If memory use is unusual, find what consumes it — often a large query or loop in %s — rather than only raising the limit.', 'helix' ),
					$name
				),
				'current'            => sprintf( 'memory_limit=%s%s', (string) ini_get( 'memory_limit' ), '' !== $wp ? ', WP_MEMORY_LIMIT=' . $wp : '' ),
				'suggested'          => Environment::format_bytes( max( 268435456, $limit * 2 ) ),
				'where'              => __( 'wp-config.php (WP_MEMORY_LIMIT) or php.ini / hosting control panel (memory_limit)', 'helix' ),
				'hosting_access'     => true,
				'developer_required' => false,
				'evidence'           => array( 'limit_at_error' => Environment::format_bytes( $limit ) ),
			);
		}
		if ( preg_match( '/Maximum execution time of (\d+) seconds? exceeded/i', $msg, $m ) ) {
			return array(
				'what'               => __( 'A request ran longer than PHP allows.', 'helix' ),
				'why'                => __( 'PHP stops scripts that exceed max_execution_time.', 'helix' ),
				'impact'             => __( 'Long operations (imports, backups, remote API calls, heavy queries) fail half-way.', 'helix' ),
				/* translators: %s: component */
				'how'                => sprintf( __( 'Find the slow operation in %s (slow remote calls or queries are typical). Raise max_execution_time only for legitimate long tasks, or move them to background processing.', 'helix' ), $name ),
				'current'            => sprintf( 'max_execution_time=%s (%d s at error time)', (string) ini_get( 'max_execution_time' ), (int) $m[1] ),
				'suggested'          => __( '60–120 s for admin tasks, or fix the slow code', 'helix' ),
				'where'              => __( 'php.ini / hosting control panel', 'helix' ),
				'hosting_access'     => true,
				'developer_required' => true,
			);
		}
		if ( preg_match( '/Cannot redeclare (?:function )?([^\s(]+)/i', $msg, $m ) || preg_match( '/Cannot declare (?:class|interface|trait|enum) ([^\s,]+), because the name is already in use/i', $msg, $m ) ) {
			$other = ! empty( $group['related']['component']['slug'] ) ? $group['related']['component']['type'] . ' "' . $group['related']['component']['slug'] . '"' : __( 'another component', 'helix' );
			return array(
				'what'     => __( 'Two pieces of code define the same function or class (potential conflict).', 'helix' ),
				'why'      => __( 'PHP cannot load a name twice; the second definition stops the request.', 'helix' ),
				'impact'   => __( 'The site or admin can fail with a critical error whenever both are loaded.', 'helix' ),
				/* translators: 1: component, 2: other component */
				'how'      => sprintf( __( 'Check whether %1$s and %2$s bundle the same library or are two copies of the same plugin. Keep one, update both, or ask the developers to wrap the definition in function_exists()/class_exists().', 'helix' ), $name, $other ),
				'where'    => $group['file'],
				'evidence' => array(
					'conflicting_name' => $m[1],
					'conflict'         => ! empty( $group['related'] ) ? 'potential' : 'unknown_counterpart',
				),
			);
		}
		if ( preg_match( '/Call to undefined function ([A-Za-z0-9_\\\\]+)\(/i', $msg, $m ) ) {
			$fn  = ltrim( $m[1], '\\' );
			$ext = $this->extension_for_function( $fn );
			if ( '' !== $ext ) {
				return array(
					/* translators: %s: extension */
					'what'               => sprintf( __( 'A PHP extension is missing (%s).', 'helix' ), $ext ),
					/* translators: 1: function, 2: extension */
					'why'                => sprintf( __( '%1$s() belongs to the %2$s extension, which is not loaded on this server.', 'helix' ), $fn, $ext ),
					'impact'             => __( 'Features that need it fail with a fatal error.', 'helix' ),
					/* translators: %s: extension */
					'how'                => sprintf( __( 'Enable the %s extension in php.ini or the hosting control panel, then restart PHP.', 'helix' ), $ext ),
					'current'            => extension_loaded( $ext ) ? __( 'loaded now', 'helix' ) : __( 'not loaded', 'helix' ),
					'suggested'          => __( 'loaded', 'helix' ),
					'where'              => __( 'php.ini / hosting control panel', 'helix' ),
					'hosting_access'     => true,
					'developer_required' => false,
				);
			}
			return array(
				/* translators: %s: function */
				'what'   => sprintf( __( 'Code calls a function that does not exist: %s().', 'helix' ), $fn ),
				'why'    => __( 'Usually a required plugin is inactive or missing, files are incomplete after an update, or code calls a function before the file that defines it is loaded.', 'helix' ),
				'impact' => __( 'The request stops with a critical error.', 'helix' ),
				/* translators: %s: component */
				'how'    => sprintf( __( 'Check that every plugin %1$s depends on is installed and active, reinstall %2$s to restore missing files, and update it.', 'helix' ), $name, $name ),
			);
		}
		if ( preg_match( '/Class ["\']?([A-Za-z0-9_\\\\]+)["\']? not found/i', $msg, $m ) || preg_match( '/Interface ["\']?([A-Za-z0-9_\\\\]+)["\']? not found/i', $msg, $m ) ) {
			return array(
				/* translators: %s: class */
				'what'   => sprintf( __( 'A class could not be found: %s.', 'helix' ), $m[1] ),
				'why'    => __( 'A dependency (plugin or Composer library) is missing or inactive, the autoloader is broken, or files are incomplete.', 'helix' ),
				'impact' => __( 'The request stops with a critical error.', 'helix' ),
				/* translators: %s: component */
				'how'    => sprintf( __( 'Reinstall %s from a clean copy, make sure plugins it requires are active, and update it.', 'helix' ), $name ),
			);
		}
		if ( 'parse' === $type || preg_match( '/syntax error, unexpected/i', $msg ) ) {
			return array(
				'what'   => __( 'A PHP file contains invalid code.', 'helix' ),
				'why'    => __( 'Typical causes are a manual edit, an interrupted update, or code written for a newer PHP version.', 'helix' ),
				'impact' => __( 'Every request that loads the file fails.', 'helix' ),
				/* translators: %s: component */
				'how'    => sprintf( __( 'Restore the file from a backup or reinstall %s from a clean copy. If it was edited manually, undo the edit. Check the PHP version the code requires.', 'helix' ), $name ),
			);
		}
		if ( preg_match( '/headers already sent/i', $msg ) ) {
			$where = ! empty( $group['related']['file'] ) ? $group['related']['file'] . ':' . (int) $group['related']['line'] : $group['file'];
			return array(
				'what'     => __( 'Output was sent before HTTP headers.', 'helix' ),
				'why'      => __( 'Whitespace, a byte-order mark or echo/print before WordPress sends headers breaks redirects, cookies and logins.', 'helix' ),
				'impact'   => __( 'Redirects fail, logins may not stick, downloads or REST responses can be corrupted.', 'helix' ),
				'how'      => __( 'Open the file named in "output started at", remove whitespace or a BOM before "<?php" or after a closing "?>" (closing tags can be removed), or remove the early echo.', 'helix' ),
				'where'    => $where,
				'evidence' => array( 'output_started_at' => $where ),
			);
		}
		if ( 'database' === $type ) {
			return $this->db_hint( $msg, $name );
		}
		if ( preg_match( '/^Uncaught (?:TypeError|ArgumentCountError|ValueError)|must be of type|Unsupported operand types|Argument #\d+ .* must be/i', $msg ) ) {
			return array(
				'what'   => __( 'A function received a value of the wrong type.', 'helix' ),
				'why'    => __( 'PHP 8 is strict about types; code written for older PHP versions or unexpected data often triggers this.', 'helix' ),
				'impact' => __( 'The request stops with a critical error.', 'helix' ),
				/* translators: 1: update text, 2: PHP version */
				'how'    => sprintf( __( '%1$s Check that the component supports PHP %2$s.', 'helix' ), $update, PHP_VERSION ),
			);
		}
		if ( preg_match( '/_load_textdomain_just_in_time|Translation loading for the/i', $msg ) ) {
			return array(
				'what'               => __( 'Translations are loaded too early.', 'helix' ),
				'why'                => __( 'Since WordPress 6.7 translations must be loaded at the init action or later.', 'helix' ),
				'impact'             => __( 'Usually harmless, but strings may stay untranslated and the log fills up.', 'helix' ),
				/* translators: %s: component */
				'how'                => sprintf( __( 'Update %s. Developers: move translation calls (__(), load_plugin_textdomain()) to the init hook or later.', 'helix' ), $name ),
				'developer_required' => true,
			);
		}
		if ( preg_match( '/was called <strong>incorrectly<\/strong>|was called incorrectly/i', $msg ) ) {
			return array(
				'what'   => __( 'A WordPress function was used incorrectly.', 'helix' ),
				'why'    => __( 'WordPress reports API misuse (wrong hook timing, wrong arguments) as a notice.', 'helix' ),
				'impact' => __( 'The feature may misbehave now or break in a future WordPress version.', 'helix' ),
				'how'    => $update,
			);
		}
		if ( 'deprecated' === $type || preg_match( '/is deprecated|deprecated since/i', $msg ) ) {
			return array(
				'what'   => __( 'Code uses a deprecated PHP or WordPress feature.', 'helix' ),
				'why'    => __( 'Deprecated features still work but will be removed in a future PHP or WordPress version.', 'helix' ),
				'impact' => __( 'The component can break after a PHP or WordPress upgrade.', 'helix' ),
				/* translators: %s: update text */
				'how'    => sprintf( __( '%s Plan this before upgrading PHP or WordPress.', 'helix' ), $update ),
			);
		}
		if ( preg_match( '/Undefined (?:variable|index|array key|offset|property)|Trying to access array offset on|Attempt to read property .* on (?:null|bool|int|string)/i', $msg ) ) {
			return array(
				'what'   => __( 'Code reads a variable, array key or property that does not exist.', 'helix' ),
				'why'    => __( 'Missing checks for empty data; often appears after a PHP upgrade or when expected data is missing.', 'helix' ),
				'impact' => __( 'Usually the feature still runs but may show wrong or empty values; it also fills the log.', 'helix' ),
				'how'    => $update,
			);
		}
		if ( preg_match( '/Failed to open stream|failed opening required|No such file or directory/i', $msg ) ) {
			return array(
				'what'               => __( 'A file could not be opened.', 'helix' ),
				'why'                => __( 'The file is missing (incomplete upload or update), the path is wrong, or permissions block access.', 'helix' ),
				'impact'             => __( 'Features that need the file fail; for required files the request stops.', 'helix' ),
				/* translators: %s: component */
				'how'                => sprintf( __( 'Reinstall %s to restore missing files and check file permissions.', 'helix' ), $name ),
				'developer_required' => false,
			);
		}
		if ( preg_match( '/Permission denied/i', $msg ) ) {
			return array(
				'what'               => __( 'PHP was denied access to a file or directory.', 'helix' ),
				'why'                => __( 'File ownership or permissions do not allow the web server user to read or write it.', 'helix' ),
				'impact'             => __( 'Uploads, caches, updates or logs may fail.', 'helix' ),
				'how'                => __( 'Fix ownership/permissions of the path in the message (typically 0644 for files and 0755 for directories, owned by the web server user).', 'helix' ),
				'hosting_access'     => true,
				'developer_required' => false,
			);
		}
		if ( preg_match( '/cURL error (?:28|7|6|35|60)|Operation timed out|Could not resolve host|SSL certificate problem/i', $msg ) ) {
			return array(
				'what'               => __( 'An outgoing HTTP request failed.', 'helix' ),
				'why'                => __( 'The remote service was slow or unreachable, DNS failed, or the server cannot verify the SSL certificate.', 'helix' ),
				'impact'             => __( 'Integrations, license checks, updates or API features fail.', 'helix' ),
				'how'                => __( 'Check the remote service status and outbound connectivity from the server (firewall, DNS, CA certificates). Ask the host if outgoing requests are blocked.', 'helix' ),
				'hosting_access'     => true,
				'developer_required' => false,
			);
		}
		if ( 'exception' === $type ) {
			return array(
				'what'   => __( 'Code threw an exception that nothing caught.', 'helix' ),
				'why'    => __( 'An unexpected condition (failed API call, missing data, invalid state) was not handled.', 'helix' ),
				'impact' => __( 'The request stops with a critical error.', 'helix' ),
				/* translators: %s: update text */
				'how'    => sprintf( __( '%s Developers: catch the exception and handle the failure gracefully.', 'helix' ), $update ),
			);
		}
		if ( 'fatal' === $type ) {
			return array(
				'what'   => __( 'A fatal PHP error stopped a request.', 'helix' ),
				'why'    => __( 'The code hit an error PHP cannot recover from.', 'helix' ),
				'impact' => __( 'Visitors or administrators see a critical error page or a blank screen.', 'helix' ),
				'how'    => $update,
			);
		}
		if ( 'warning' === $type ) {
			return array(
				'what'   => __( 'PHP reported a warning.', 'helix' ),
				'why'    => __( 'Something went wrong but PHP continued, often with an unexpected result.', 'helix' ),
				'impact' => __( 'The feature may behave incorrectly; repeated warnings also fill the log.', 'helix' ),
				'how'    => $update,
			);
		}
		return array(
			'what'   => __( 'PHP reported a notice.', 'helix' ),
			'why'    => __( 'Notices point to code quality problems that can hide real bugs.', 'helix' ),
			'impact' => __( 'Usually low, but they make real errors harder to spot.', 'helix' ),
			'how'    => $update,
		);
	}

	/**
	 * Database error hints.
	 *
	 * @param string $msg  Message.
	 * @param string $name Component.
	 * @return array
	 */
	private function db_hint( $msg, $name ) {
		if ( preg_match( "/Table '?([^' ]+)'? doesn't exist/i", $msg, $m ) ) {
			return array(
				/* translators: %s: table */
				'what'     => sprintf( __( 'A database table is missing: %s.', 'helix' ), $m[1] ),
				'why'      => __( 'The plugin or theme that uses it did not create it (failed activation or update), or the table was dropped or not migrated.', 'helix' ),
				'impact'   => __( 'Features relying on this table fail and keep logging errors.', 'helix' ),
				/* translators: %s: component */
				'how'      => sprintf( __( 'Run the database update or setup routine of %s (often deactivating and reactivating it recreates tables — do this in a maintenance window), or restore the table from a backup. If the plugin was removed, remove the leftover code that queries it.', 'helix' ), $name ),
				'evidence' => array( 'missing_table' => $m[1] ),
			);
		}
		if ( preg_match( "/Unknown column '?([^' ]+)'?/i", $msg, $m ) ) {
			return array(
				/* translators: %s: column */
				'what'   => sprintf( __( 'A query uses a column that does not exist: %s.', 'helix' ), $m[1] ),
				'why'    => __( 'The database schema is older or newer than the code expects (an update did not run its migration).', 'helix' ),
				'impact' => __( 'The related feature fails.', 'helix' ),
				/* translators: %s: component */
				'how'    => sprintf( __( 'Run the database update of %s, or update the plugin to a version that matches the schema.', 'helix' ), $name ),
			);
		}
		if ( preg_match( '/Deadlock found|Lock wait timeout/i', $msg ) ) {
			return array(
				'what'               => __( 'Database lock contention.', 'helix' ),
				'why'                => __( 'Several requests updated the same rows at the same time.', 'helix' ),
				'impact'             => __( 'Some writes fail and must be retried; can indicate heavy background jobs.', 'helix' ),
				'how'                => __( 'Find concurrent heavy jobs (imports, cron tasks, high traffic writes) and spread them out; check slow queries and indexes.', 'helix' ),
				'hosting_access'     => true,
				'developer_required' => true,
			);
		}
		if ( preg_match( '/MySQL server has gone away|Lost connection to MySQL/i', $msg ) ) {
			return array(
				'what'               => __( 'The database connection was lost during a query.', 'helix' ),
				'why'                => __( 'A query or packet exceeded max_allowed_packet, a long request outlived wait_timeout, or the database server restarted.', 'helix' ),
				'impact'             => __( 'Requests fail randomly, especially long-running ones.', 'helix' ),
				'how'                => __( 'Ask the host to check MySQL/MariaDB logs, max_allowed_packet and wait_timeout; reduce very large queries.', 'helix' ),
				'hosting_access'     => true,
				'developer_required' => false,
			);
		}
		if ( preg_match( '/Duplicate entry/i', $msg ) ) {
			return array(
				'what'   => __( 'A query tried to insert a duplicate value into a unique column.', 'helix' ),
				'why'    => __( 'The code does not check for existing rows, or a sequence/auto-increment is out of sync.', 'helix' ),
				'impact' => __( 'The write fails; data may be incomplete.', 'helix' ),
				'how'    => sprintf(
					/* translators: %s: component */
					__( 'Update %s; if the problem persists, report it with the query skeleton from the evidence.', 'helix' ),
					$name
				),
			);
		}
		if ( preg_match( '/error in your SQL syntax/i', $msg ) ) {
			return array(
				'what'   => __( 'A query has invalid SQL syntax.', 'helix' ),
				'why'    => __( 'Code builds a query incorrectly, often with unescaped or empty values.', 'helix' ),
				'impact' => __( 'The query fails every time; with unescaped input it can also be a security risk.', 'helix' ),
				'how'    => sprintf(
					/* translators: %s: component */
					__( 'Update %s and report the query skeleton to its developer. Developers: use $wpdb->prepare().', 'helix' ),
					$name
				),
			);
		}
		if ( preg_match( '/Incorrect string value|Illegal mix of collations/i', $msg ) ) {
			return array(
				'what'               => __( 'Character set or collation mismatch.', 'helix' ),
				'why'                => __( 'Tables or columns use different charsets/collations (for example utf8 vs utf8mb4), or data contains characters the column cannot store.', 'helix' ),
				'impact'             => __( 'Writes with emoji or special characters fail; comparisons can error.', 'helix' ),
				'how'                => __( 'Convert the affected tables to utf8mb4 with a consistent collation (take a backup first).', 'helix' ),
				'hosting_access'     => false,
				'developer_required' => true,
			);
		}
		return array(
			'what'   => __( 'A database query failed.', 'helix' ),
			'why'    => __( 'WordPress logged an error returned by the database server.', 'helix' ),
			'impact' => __( 'The feature that ran the query does not work correctly.', 'helix' ),
			'how'    => sprintf(
				/* translators: %s: component */
				__( 'Update %s and check the database error and query skeleton in the evidence.', 'helix' ),
				$name
			),
		);
	}

	/**
	 * PHP extension that provides a function (common cases).
	 *
	 * @param string $func Function.
	 * @return string Extension or ''.
	 */
	private function extension_for_function( $func ) {
		$func = strtolower( $func );
		$map  = array(
			'mb_'               => 'mbstring',
			'curl_'             => 'curl',
			'imagecreate'       => 'gd',
			'imagecopy'         => 'gd',
			'getimagesize'      => 'gd',
			'gzinflate'         => 'zlib',
			'gzcompress'        => 'zlib',
			'mysqli_'           => 'mysqli',
			'simplexml_'        => 'simplexml',
			'xml_parser_'       => 'xml',
			'iconv'             => 'iconv',
			'openssl_'          => 'openssl',
			'sodium_'           => 'sodium',
			'finfo_'            => 'fileinfo',
			'mime_content_type' => 'fileinfo',
			'bcadd'             => 'bcmath',
			'bcmul'             => 'bcmath',
			'gmp_'              => 'gmp',
			'intl_'             => 'intl',
			'idn_to_'           => 'intl',
			'normalizer_'       => 'intl',
			'exif_'             => 'exif',
			'zip_'              => 'zip',
			'json_'             => 'json',
			'ctype_'            => 'ctype',
			'imap_'             => 'imap',
			'ldap_'             => 'ldap',
			'soap'              => 'soap',
			'apcu_'             => 'apcu',
			'redis'             => 'redis',
		);
		foreach ( $map as $prefix => $ext ) {
			if ( 0 === strpos( $func, $prefix ) ) {
				return $ext;
			}
		}
		return '';
	}

	/*
	 * ---------------------------------------------------------------------
	 * Request context.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Check: cron / AJAX / REST errors in the log (summary; findings are in the type checks).
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_requests( $check, ScanContext $ctx ) {
		$result = $this->result( $check );
		$read   = LogReader::result( $ctx, $this->budget( $ctx ) );
		if ( ! $read['complete'] ) {
			$ctx->again( $check );
			return $result->status( 'info' )->message( __( 'Reading logs…', 'helix' ) );
		}
		if ( empty( $read['sources'] ) ) {
			return $result->status( 'na' )
				->message( __( 'No error log could be read, so request-specific errors cannot be detected.', 'helix' ) )
				->limitation( __( 'No error log is accessible. This does not mean none occurred.', 'helix' ) );
		}
		$by     = array(
			'cron' => array(),
			'ajax' => array(),
			'rest' => array(),
			'cli'  => array(),
		);
		$severe = 0;
		foreach ( $read['groups'] as $group ) {
			foreach ( $group['contexts'] as $context ) {
				if ( ! isset( $by[ $context ] ) ) {
					continue;
				}
				$by[ $context ][] = $group;
				if ( in_array( $group['type'], array( 'fatal', 'parse', 'exception', 'database' ), true ) ) {
					++$severe;
				}
			}
		}
		$data  = array();
		$total = 0;
		foreach ( $by as $context => $groups ) {
			$occ  = 0;
			$rows = array();
			foreach ( $groups as $group ) {
				$occ += (int) $group['count'];
				if ( count( $rows ) < 10 ) {
					$rows[] = $this->group_row( $group );
				}
			}
			$total           += count( $groups );
			$data[ $context ] = array(
				'groups'      => count( $groups ),
				'occurrences' => $occ,
				'top'         => $rows,
			);
		}
		$result->data( array( 'contexts' => $data ) )
			->limitation( __( 'The request type is recognised from stack traces and database "made by" call chains; errors logged without a trace cannot be attributed to cron, AJAX or REST requests.', 'helix' ) );
		if ( 0 === $total ) {
			return $result->status( 'pass' )->message( __( 'No logged errors could be traced to cron, AJAX or REST requests.', 'helix' ) );
		}
		return $result->status( $severe > 0 ? 'warn' : 'info' )->message(
			sprintf(
				/* translators: 1: cron groups, 2: ajax groups, 3: rest groups */
				__( 'Errors traced to background requests — cron: %1$d, AJAX: %2$d, REST: %3$d (listed as issues in the error checks above).', 'helix' ),
				count( $by['cron'] ),
				count( $by['ajax'] ),
				count( $by['rest'] )
			)
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Recovery mode.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Check: recovery mode, paused plugins / themes, recent fatal error emails.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_recovery( $check ) {
		global $wpdb;
		$result = $this->result( $check );
		$paused = array(
			'plugin' => array(),
			'theme'  => array(),
		);
		$active = function_exists( 'wp_recovery_mode' ) && wp_recovery_mode()->is_active();

		// 1. Current recovery-mode session (WordPress API).
		if ( function_exists( 'wp_paused_plugins' ) ) {
			foreach ( (array) wp_paused_plugins()->get_all() as $slug => $error ) {
				$paused['plugin'][ $slug ] = array(
					'error'  => is_array( $error ) ? $error : array(),
					'origin' => 'api',
				);
			}
		}
		if ( function_exists( 'wp_paused_themes' ) ) {
			foreach ( (array) wp_paused_themes()->get_all() as $slug => $error ) {
				$paused['theme'][ $slug ] = array(
					'error'  => is_array( $error ) ? $error : array(),
					'origin' => 'api',
				);
			}
		}

		// 2. Records left by recovery-mode sessions (read-only; may be outdated).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 20", '%' . $wpdb->esc_like( '_paused_extensions' ) ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$value = maybe_unserialize( $row['option_value'] );
			if ( ! is_array( $value ) ) {
				continue;
			}
			foreach ( array( 'plugin', 'theme' ) as $kind ) {
				if ( empty( $value[ $kind ] ) || ! is_array( $value[ $kind ] ) ) {
					continue;
				}
				foreach ( $value[ $kind ] as $slug => $error ) {
					if ( ! isset( $paused[ $kind ][ $slug ] ) ) {
						$paused[ $kind ][ $slug ] = array(
							'error'  => is_array( $error ) ? $error : array(),
							'origin' => 'stored',
						);
					}
				}
			}
		}

		$active_plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active_plugins = array_merge( $active_plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$active_slugs = array();
		foreach ( $active_plugins as $file ) {
			$active_slugs[] = false !== strpos( $file, '/' ) ? dirname( $file ) : preg_replace( '/\.php$/', '', $file );
		}
		$theme_slugs = array_unique( array( get_stylesheet(), get_template() ) );

		$list = array();
		foreach ( $paused as $kind => $items ) {
			foreach ( $items as $slug => $info ) {
				$error     = $info['error'];
				$message   = isset( $error['message'] ) ? LogParser::cut( Redactor::redact_string( wp_strip_all_tags( (string) $error['message'] ) ), 500 ) : '';
				$file      = isset( $error['file'] ) ? Environment::relative_path( (string) $error['file'] ) : '';
				$line      = isset( $error['line'] ) ? (int) $error['line'] : 0;
				$is_active = 'plugin' === $kind ? in_array( $slug, $active_slugs, true ) : in_array( $slug, $theme_slugs, true );
				$list[]    = array(
					'kind'    => $kind,
					'slug'    => $slug,
					'message' => $message,
					'file'    => $file,
					'line'    => $line,
					'origin'  => $info['origin'],
					'active'  => $is_active,
				);
				if ( 'stored' === $info['origin'] && ! $is_active ) {
					continue; // Outdated record for a component that is no longer active.
				}
				$api      = 'api' === $info['origin'];
				$severity = $api ? 'critical' : 'high';
				$label    = 'plugin' === $kind ? __( 'plugin', 'helix' ) : __( 'theme', 'helix' );
				$result->finding(
					/* translators: 1: plugin/theme, 2: slug */
					$this->finding( $check, $severity, sprintf( __( 'Recovery mode paused the %1$s "%2$s" after a fatal error', 'helix' ), $label, $slug ) )
						->type( 'ERR' )
						->confidence( $api ? 'confirmed' : 'likely' )
						->description(
							( $api
								? __( 'WordPress detected a fatal error caused by this extension and paused it for the current recovery-mode session. Other visitors may still hit the error.', 'helix' )
								: __( 'A recovery-mode session recorded a fatal error caused by this extension. The record may be outdated if the problem was fixed since.', 'helix' ) )
							. ( '' !== $message ? ' ' . $message : '' )
						)
						->evidence(
							array(
								'kind'    => $kind,
								'slug'    => $slug,
								'message' => $message,
								'file'    => $file,
								'line'    => $line,
								'record'  => $info['origin'],
								'active'  => $is_active,
							)
						)
						->recommendation(
							array(
								'what'               => __( 'An extension crashed the site and was paused by WordPress recovery mode.', 'helix' ),
								'why'                => __( 'The fatal error breaks pages for visitors whenever the extension is loaded.', 'helix' ),
								'impact'             => __( 'Visitors may see "There has been a critical error on this website".', 'helix' ),
								'how'                => __( 'Use the recovery-mode link from the email WordPress sent to the admin address, fix or update the extension (or keep it deactivated), then resume it from the Plugins or Themes screen.', 'helix' ),
								'where'              => '' !== $file ? $file : $slug,
								'hosting_access'     => false,
								'developer_required' => true,
								'priority'           => $severity,
							)
						)
						->source( $kind, (string) $slug, $file, $line )
						->fingerprint_parts( array( 'errors', 'paused', $kind, $slug ) )
				);
			}
		}

		$last_sent = (int) get_option( 'recovery_mode_email_last_sent', 0 );
		$last_iso  = $last_sent > 0 ? gmdate( 'c', $last_sent ) : null;
		$recent    = $last_sent > 0 && ( time() - $last_sent ) <= 7 * DAY_IN_SECONDS;
		if ( $recent ) {
			$result->finding(
				$this->finding( $check, 'medium', __( 'WordPress handled a fatal error in the last 7 days', 'helix' ) )
					->type( 'ERR' )
					->confidence( 'confirmed' )
					/* translators: %s: date */
					->description( sprintf( __( 'WordPress sent a recovery-mode email on %s, which happens when its fatal error handler catches a crash caused by a plugin or theme.', 'helix' ), gmdate( 'Y-m-d H:i', $last_sent ) . ' UTC' ) )
					->evidence( array( 'recovery_email_sent' => $last_iso ) )
					->recommendation(
						array(
							'what'               => __( 'A recent fatal error was caught by WordPress.', 'helix' ),
							'why'                => __( 'The site showed a critical error page to at least one request.', 'helix' ),
							'impact'             => __( 'Pages may fail for visitors until the cause is fixed.', 'helix' ),
							'how'                => __( 'Check the admin mailbox for the recovery email (it names the plugin or theme and the error), and the fatal errors listed in this report.', 'helix' ),
							'where'              => __( 'Admin email inbox; error log', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
							'priority'           => 'medium',
						)
					)
					->source( 'core', 'WordPress', '', 0 )
					->fingerprint_parts( array( 'errors', 'recovery_email_recent' ) )
			);
		}

		$result->data(
			array(
				'recovery_mode_active' => $active,
				'paused'               => $list,
				'recovery_email_sent'  => $last_iso,
				'fatal_handler'        => ! ( defined( 'WP_DISABLE_FATAL_ERROR_HANDLER' ) && WP_DISABLE_FATAL_ERROR_HANDLER ),
			)
		);
		if ( defined( 'WP_DISABLE_FATAL_ERROR_HANDLER' ) && WP_DISABLE_FATAL_ERROR_HANDLER ) {
			$result->limitation( __( 'WP_DISABLE_FATAL_ERROR_HANDLER is set, so WordPress recovery mode is off and cannot pause failing extensions.', 'helix' ) );
		}
		if ( ! $active ) {
			$result->limitation( __( 'Recovery mode is not active for this request; paused extensions are read from stored recovery-mode records.', 'helix' ) );
		}
		$count = count( $result->get_findings() );
		if ( 0 === $count ) {
			return $result->status( 'pass' )->message( __( 'No plugin or theme is paused by recovery mode and no recent fatal error email was sent.', 'helix' ) );
		}
		$critical = false;
		foreach ( $result->get_findings() as $finding ) {
			if ( in_array( $finding->get_severity(), array( 'critical', 'high' ), true ) ) {
				$critical = true;
			}
		}
		/* translators: %d: count */
		return $result->status( $critical ? 'fail' : 'warn' )->message( sprintf( _n( '%d recovery-mode problem found.', '%d recovery-mode problems found.', $count, 'helix' ), $count ) );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Captured events.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Recent events of a type.
	 *
	 * @param string $type  Event type.
	 * @param int    $limit Limit.
	 * @return array
	 */
	private function events( $type, $limit ) {
		global $wpdb;
		$table = Schema::table( 'events' );
		$since = gmdate( 'Y-m-d H:i:s', time() - max( 1, (int) Settings::get( 'retention_days' ) ) * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, type, severity, fingerprint, message, context, count, first_at, last_at FROM {$table} WHERE type = %s AND last_at >= %s ORDER BY FIELD(severity, 'critical', 'high', 'medium', 'low', 'info'), last_at DESC LIMIT %d", $type, $since, (int) $limit ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Check: runtime-captured PHP errors.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_runtime( $check, ScanContext $ctx ) {
		$result  = $this->result( $check );
		$enabled = (bool) Settings::get( 'capture_php_errors' );
		$rows    = $this->events( 'php_error', 100 );
		if ( ! $enabled && empty( $rows ) ) {
			return $result->status( 'na' )
				->message( __( 'Runtime PHP error capture is off.', 'helix' ) )
				->limitation( __( 'Turn on Settings → "Capture PHP errors" to record future PHP errors (including from requests whose errors are not logged). Capture stores at most 50 distinct errors per request and skips Helix\'s own code.', 'helix' ) );
		}

		// Errors also present in the logs are reported once, by the log checks.
		$in_log = array();
		$state  = $ctx->state( LogReader::STATE_KEY );
		if ( is_array( $state ) && ! empty( $state['groups'] ) ) {
			$in_log = array_flip( array_keys( (array) $state['groups'] ) );
		}

		$list   = array();
		$shown  = 0;
		$skip   = 0;
		$severe = false;
		foreach ( $rows as $row ) {
			$context = Json::decode_array( $row['context'] );
			$list[]  = array(
				'severity' => $row['severity'],
				'message'  => $row['message'],
				'file'     => isset( $context['file'] ) ? $context['file'] : '',
				'line'     => isset( $context['line'] ) ? (int) $context['line'] : 0,
				'count'    => (int) $row['count'],
				'first_at' => $this->iso( $row['first_at'] ),
				'last_at'  => $this->iso( $row['last_at'] ),
				'request'  => isset( $context['request'] ) ? $context['request'] : '',
			);
			if ( isset( $in_log[ $row['fingerprint'] ] ) ) {
				++$skip;
				continue;
			}
			if ( $shown >= self::MAX_FINDINGS ) {
				continue;
			}
			$type = isset( $context['error_type'] ) ? (string) $context['error_type'] : 'warning';
			$key  = isset( $context['key'] ) && is_array( $context['key'] ) && 3 === count( $context['key'] ) ? $context['key'] : null;
			if ( null === $key ) {
				continue;
			}
			$group   = array(
				'type'             => $type,
				'level'            => isset( $context['level'] ) ? $context['level'] : '',
				'message'          => (string) $row['message'],
				'norm'             => (string) $key[1],
				'key_file'         => (string) $key[2],
				'file'             => isset( $context['file'] ) ? (string) $context['file'] : '',
				'line'             => isset( $context['line'] ) ? (int) $context['line'] : 0,
				'lines'            => array(),
				'count'            => (int) $row['count'],
				'first_seen'       => $row['first_at'],
				'last_seen'        => $row['last_at'],
				'component'        => isset( $context['component'] ) && is_array( $context['component'] ) ? $context['component'] : array(
					'type' => 'other',
					'slug' => '',
				),
				'via'              => isset( $context['via'] ) ? (string) $context['via'] : 'file',
				'trace_components' => isset( $context['trace'] ) ? (array) $context['trace'] : array(),
				'related'          => array(),
				'contexts'         => isset( $context['request'] ) && in_array( $context['request'], array( 'cron', 'ajax', 'rest', 'cli' ), true ) ? array( $context['request'] ) : array(),
				'sources'          => array( __( 'runtime capture', 'helix' ) ),
				'sample'           => isset( $context['stack'] ) ? (string) $context['stack'] : '',
				'query'            => '',
				'caller'           => '',
			);
			$finding = $this->group_finding( $check, $group, $ctx );
			$finding->evidence(
				array(
					'request' => isset( $context['request'] ) ? $context['request'] : '',
					'path'    => isset( $context['path'] ) ? $context['path'] : '',
					'source'  => 'runtime_capture',
				)
			);
			$result->finding( $finding );
			++$shown;
			if ( in_array( $row['severity'], array( 'critical', 'high' ), true ) ) {
				$severe = true;
			}
		}
		$result->data(
			array(
				'enabled' => $enabled,
				'events'  => array_slice( $list, 0, 50 ),
				'total'   => count( $rows ),
				'in_log'  => $skip,
			)
		)->limitation( __( 'Runtime capture only sees errors raised after it was turned on, in requests where Helix was loaded; errors before plugins load (for example in wp-config.php) are not captured.', 'helix' ) );
		if ( ! $enabled ) {
			$result->limitation( __( 'Capture is currently off; these events were recorded earlier.', 'helix' ) );
		}
		if ( empty( $rows ) ) {
			return $result->status( 'pass' )->message( __( 'No PHP errors were captured at runtime.', 'helix' ) );
		}
		$status = $severe ? 'fail' : ( $shown > 0 ? 'warn' : 'pass' );
		return $result->status( $status )->message(
			sprintf(
				/* translators: 1: events, 2: also in log */
				__( '%1$d distinct PHP errors captured at runtime (%2$d also found in the logs).', 'helix' ),
				count( $rows ),
				$skip
			)
		);
	}

	/**
	 * Check: browser JavaScript errors.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_js( $check ) {
		$result  = $this->result( $check );
		$enabled = (bool) Settings::get( 'capture_js_errors' );
		$rows    = $this->events( 'js_error', 60 );
		if ( ! $enabled && empty( $rows ) ) {
			return $result->status( 'na' )
				->message( __( 'Browser JavaScript error capture is off.', 'helix' ) )
				->limitation( __( 'Turn on Settings → "Capture JavaScript errors" to record errors that happen in the browsers of logged-in administrators on wp-admin pages. Front-end visitor errors are never collected.', 'helix' ) );
		}
		$list  = array();
		$shown = 0;
		foreach ( $rows as $row ) {
			$context   = Json::decode_array( $row['context'] );
			$source    = isset( $context['source'] ) ? (string) $context['source'] : '';
			$component = isset( $context['component'] ) && is_array( $context['component'] ) ? $context['component'] : array(
				'type' => 'other',
				'slug' => '',
			);
			$line      = isset( $context['line'] ) ? (int) $context['line'] : 0;
			$list[]    = array(
				'severity' => $row['severity'],
				'message'  => $row['message'],
				'source'   => $source,
				'line'     => $line,
				'count'    => (int) $row['count'],
				'page'     => isset( $context['page'] ) ? $context['page'] : '',
				'last_at'  => $this->iso( $row['last_at'] ),
			);
			if ( $shown >= 30 ) {
				continue;
			}
			++$shown;
			$key      = isset( $context['key'] ) && is_array( $context['key'] ) && 2 === count( $context['key'] ) ? $context['key'] : array( LogReader::safe_norm( LogParser::normalize_message( (string) $row['message'], 'js' ) ), $source );
			$external = ! empty( $context['external'] );
			$where    = '' !== $source ? $source . ( $line ? ':' . $line : '' ) : __( 'inline script or unknown source', 'helix' );
			$generic  = 'script error.' === strtolower( trim( (string) $row['message'] ) );
			$result->finding(
				$this->finding( $check, (string) $row['severity'], sprintf( '%s: %s', $this->type_title( 'js' ), LogParser::cut( (string) $row['message'], 140 ) ) )
					->type( 'ERR' )
					->confidence( $generic ? 'possible' : ( $this->age_days( $row['last_at'] ) <= 30 ? 'likely' : 'possible' ) )
					->description(
						sprintf(
							/* translators: 1: count, 2: script, 3: page */
							__( 'Reported %1$d time(s) from %2$s on %3$s.', 'helix' ),
							(int) $row['count'],
							$where,
							isset( $context['page'] ) && '' !== $context['page'] ? $context['page'] : __( 'an admin page', 'helix' )
						)
						. ( $generic ? ' ' . __( '"Script error." hides details because the script comes from another domain.', 'helix' ) : '' )
					)
					->evidence(
						array(
							'message'   => (string) $row['message'],
							'kind'      => isset( $context['kind'] ) ? $context['kind'] : 'error',
							'source'    => $source,
							'external'  => $external,
							'line'      => $line,
							'column'    => isset( $context['column'] ) ? (int) $context['column'] : 0,
							'page'      => isset( $context['page'] ) ? $context['page'] : '',
							'stack'     => isset( $context['stack'] ) ? $context['stack'] : '',
							'component' => $component,
						)
					)
					->recommendation(
						array(
							'what'               => __( 'A JavaScript error happened in an administrator\'s browser.', 'helix' ),
							'why'                => __( 'Broken scripts can stop buttons, editors, media uploads or settings screens from working.', 'helix' ),
							'impact'             => __( 'Admin features on the affected page may not work.', 'helix' ),
							'how'                => $external
								? __( 'The script is loaded from an external domain: check the integration that adds it, and whether the service is reachable.', 'helix' )
								/* translators: %s: script */
								: sprintf( __( 'Open the page with the browser console, reproduce the error, and update the plugin or theme that ships %s. Script conflicts often come from two plugins loading different versions of the same library.', 'helix' ), '' !== $source ? $source : __( 'the script', 'helix' ) ),
							'where'              => $where,
							'hosting_access'     => false,
							'developer_required' => true,
							'priority'           => (string) $row['severity'],
						)
					)
					->source( $this->source_type( isset( $component['type'] ) ? $component['type'] : 'other' ), isset( $component['slug'] ) ? (string) $component['slug'] : '', $external ? '' : $source, $line )
					->fingerprint_parts( array( 'errors', 'js', (string) $key[0], (string) $key[1] ) )
					->occurrences( (int) $row['count'], $row['first_at'], $row['last_at'] )
			);
		}
		$result->data(
			array(
				'enabled' => $enabled,
				'events'  => array_slice( $list, 0, 50 ),
				'total'   => count( $rows ),
			)
		)->limitation( __( 'Only errors in wp-admin pages opened by users with Helix access are captured (max 10 per page, rate-limited); errors from browser extensions are ignored.', 'helix' ) );
		if ( ! $enabled ) {
			$result->limitation( __( 'Capture is currently off; these errors were recorded earlier.', 'helix' ) );
		}
		if ( empty( $rows ) ) {
			return $result->status( 'pass' )->message( __( 'No JavaScript errors were reported.', 'helix' ) );
		}
		/* translators: %d: count */
		return $result->status( 'warn' )->message( sprintf( _n( '%d distinct JavaScript error reported.', '%d distinct JavaScript errors reported.', count( $rows ), 'helix' ), count( $rows ) ) );
	}
}
