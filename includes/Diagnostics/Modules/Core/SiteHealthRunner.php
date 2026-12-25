<?php
/**
 * Runs WordPress Site Health direct tests in time-boxed batches.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Core;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\ScanContext;
use Helix\Diagnostics\Modules\CoreModule;
use Helix\Helpers\Environment;

/**
 * Executes the "direct" Site Health tests safely and maps their results.
 *
 * Status mapping: good → pass; recommended → warn with a low (medium for security-badged
 * tests) finding; critical → fail with a high finding. Async tests are not run.
 */
class SiteHealthRunner {

	/**
	 * State key (shared scan state is namespaced).
	 */
	const STATE = 'core.site_health';

	/**
	 * Stop starting new tests when less than this many seconds are left in the step.
	 */
	const MIN_TIME_LEFT = 1.2;

	/**
	 * Site Health test id => Helix module whose own checks already report it.
	 * 'core' entries are covered by checks of this module.
	 *
	 * @var array
	 */
	const OVERLAP = array(
		'wordpress_version'            => 'core',
		'debug_enabled'                => 'core',
		'rest_availability'            => 'core',
		'search_engine_visibility'     => 'config',
		'insecure_registration'        => 'config',
		'plugin_version'               => 'plugins',
		'theme_version'                => 'themes',
		'php_version'                  => 'server',
		'php_extensions'               => 'server',
		'php_default_timezone'         => 'server',
		'sql_server'                   => 'server',
		'opcode_cache'                 => 'server',
		'file_uploads'                 => 'server',
		'available_updates_disk_space' => 'server',
		'scheduled_events'             => 'cron',
		'autoloaded_options'           => 'database',
		'persistent_object_cache'      => 'performance',
	);

	/**
	 * Tests that are not executed because a Helix check performs the same request.
	 *
	 * @var string[]
	 */
	const NOT_EXECUTED = array( 'rest_availability' );

	/**
	 * Tests whose warnings are expected on local development sites (reported as data only there).
	 *
	 * @var string[]
	 */
	const EXPECTED_ON_LOCAL = array( 'scheduled_events', 'https_status', 'dotorg_communication', 'background_updates' );

	/**
	 * Owning module.
	 *
	 * @var CoreModule
	 */
	private $module;

	/**
	 * Constructor.
	 *
	 * @param CoreModule $module Module.
	 */
	public function __construct( CoreModule $module ) {
		$this->module = $module;
	}

	/**
	 * Load the admin APIs the tests rely on.
	 *
	 * @return bool
	 */
	private function load() {
		$files = array(
			'wp-admin/includes/class-wp-site-health.php',
			'wp-admin/includes/file.php',
			'wp-admin/includes/misc.php',
			'wp-admin/includes/plugin.php',
			'wp-admin/includes/theme.php',
			'wp-admin/includes/update.php',
		);
		foreach ( $files as $file ) {
			if ( file_exists( ABSPATH . $file ) ) {
				require_once ABSPATH . $file;
			}
		}
		return class_exists( '\WP_Site_Health' );
	}

	/**
	 * Module slug covering a test that exists in this installation, or ''.
	 *
	 * @param string $id Test id.
	 * @return string
	 */
	private function covering_module( $id ) {
		if ( ! isset( self::OVERLAP[ $id ] ) ) {
			return '';
		}
		$slug = self::OVERLAP[ $id ];
		if ( 'core' === $slug ) {
			return 'core';
		}
		return CoreModule::covered_by( $slug ) ? $slug : '';
	}

	/**
	 * Plain text from Site Health HTML.
	 *
	 * @param mixed $html HTML.
	 * @param int   $max  Max length.
	 * @return string
	 */
	private static function text( $html, $max = 1500 ) {
		$html = is_scalar( $html ) ? (string) $html : '';
		// Keep paragraph and list boundaries as spaces before stripping tags.
		$html = (string) preg_replace( '#</?(p|br|li|ul|ol|div|h[1-6])\b[^>]*>#i', ' ', $html );
		$text = wp_strip_all_tags( $html );
		$text = html_entity_decode( $text, ENT_QUOTES, get_bloginfo( 'charset' ) );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( strlen( $text ) > $max ) {
			$text = substr( $text, 0, $max - 1 ) . '…';
		}
		return $text;
	}

	/**
	 * Run (a batch of) the direct tests.
	 *
	 * @param CheckResult $r   Result to fill.
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	public function run( CheckResult $r, ScanContext $ctx ) {
		if ( ! $this->load() ) {
			return $r->status( 'skip' )
				->message( __( 'WordPress Site Health is not available on this installation.', 'helix' ) )
				->limitation( __( 'The WP_Site_Health class could not be loaded.', 'helix' ) );
		}

		$tests  = \WP_Site_Health::get_tests();
		$direct = isset( $tests['direct'] ) && is_array( $tests['direct'] ) ? $tests['direct'] : array();
		$async  = isset( $tests['async'] ) && is_array( $tests['async'] ) ? $tests['async'] : array();
		$ids    = array_keys( $direct );
		$health = \WP_Site_Health::get_instance();
		$cursor = $ctx->cursor( 'site_health' );
		$state  = $ctx->state( self::STATE, array() );
		$state  = is_array( $state ) ? $state : array();
		$ran    = 0;
		$total  = count( $ids );

		$security_label    = __( 'Security' ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- compare with core's own badge label.
		$performance_label = __( 'Performance' ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- compare with core's own badge label.

		for ( $i = $cursor; $i < $total; $i++ ) {
			if ( $ran > 0 && $ctx->time_left() < self::MIN_TIME_LEFT ) {
				$ctx->set_cursor( 'site_health', $i );
				$ctx->set_state( self::STATE, $state );
				$ctx->again( 'site_health' );
				/* translators: 1: tests done, 2: total tests */
				return $r->status( 'info' )->message( sprintf( __( 'Ran %1$d of %2$d Site Health tests…', 'helix' ), $i, $total ) );
			}

			$id    = (string) $ids[ $i ];
			$test  = $direct[ $id ];
			$label = isset( $test['label'] ) ? self::text( $test['label'], 200 ) : $id;
			$cover = $this->covering_module( $id );
			$entry = array(
				'id'         => $id,
				'label'      => $label,
				'status'     => '',
				'mapped'     => '',
				'covered_by' => $cover,
				'ms'         => 0,
				'core_test'  => is_array( $test ) && isset( $test['test'] ) && is_string( $test['test'] ),
			);

			if ( in_array( $id, self::NOT_EXECUTED, true ) ) {
				$entry['mapped'] = 'covered';
				$entry['note']   = __( 'Not executed: the same loopback request is made by the Helix REST API check.', 'helix' );
				$state[ $id ]    = $entry;
				continue;
			}
			if ( ! empty( $test['skip_cron'] ) && wp_doing_cron() ) {
				$entry['mapped'] = 'skip';
				$entry['note']   = __( 'Skipped during cron runs (as WordPress does).', 'helix' );
				$state[ $id ]    = $entry;
				continue;
			}

			$callback = null;
			if ( is_array( $test ) && isset( $test['test'] ) && is_string( $test['test'] ) ) {
				$method = 'get_test_' . $test['test'];
				if ( method_exists( $health, $method ) && is_callable( array( $health, $method ) ) ) {
					$callback = array( $health, $method );
				}
			} elseif ( is_array( $test ) && isset( $test['test'] ) && is_callable( $test['test'] ) ) {
				$callback = $test['test'];
			}
			if ( null === $callback ) {
				$entry['mapped'] = 'skip';
				$entry['note']   = __( 'The test callback is not callable.', 'helix' );
				$state[ $id ]    = $entry;
				continue;
			}

			++$ran;
			$t0     = microtime( true );
			$level  = ob_get_level();
			$result = null;
			ob_start();
			try {
				/** This filter is documented in wp-admin/includes/class-wp-site-health.php */
				$result = apply_filters( 'site_status_test_result', call_user_func( $callback ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
			} catch ( \Throwable $e ) {
				$entry['mapped'] = 'error';
				$entry['note']   = substr( get_class( $e ) . ': ' . $e->getMessage(), 0, 300 );
			}
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			$entry['ms'] = round( ( microtime( true ) - $t0 ) * 1000, 1 );

			if ( 'error' !== $entry['mapped'] ) {
				if ( ! is_array( $result ) || ! isset( $result['status'] ) ) {
					$entry['mapped'] = 'error';
					$entry['note']   = __( 'The test returned an invalid result.', 'helix' );
				} else {
					$status            = (string) $result['status'];
					$entry['status']   = $status;
					$entry['label']    = isset( $result['label'] ) && '' !== self::text( $result['label'], 200 ) ? self::text( $result['label'], 200 ) : $label;
					$entry['badge']    = isset( $result['badge']['label'] ) ? self::text( $result['badge']['label'], 60 ) : '';
					$entry['security'] = isset( $result['badge']['label'] ) && $security_label === $result['badge']['label'];
					$entry['perf']     = isset( $result['badge']['label'] ) && $performance_label === $result['badge']['label'];
					if ( 'good' === $status ) {
						$entry['mapped'] = 'pass';
					} elseif ( 'critical' === $status ) {
						$entry['mapped'] = 'fail';
					} elseif ( 'recommended' === $status ) {
						$entry['mapped'] = 'warn';
					} else {
						$entry['mapped'] = 'info';
					}
					if ( in_array( $entry['mapped'], array( 'warn', 'fail' ), true ) ) {
						$entry['description'] = isset( $result['description'] ) ? self::text( $result['description'] ) : '';
						$entry['actions']     = isset( $result['actions'] ) ? self::text( $result['actions'], 500 ) : '';
					}
				}
			}
			$state[ $id ] = $entry;
		}

		$ctx->set_state( self::STATE, null );
		$ctx->set_cursor( 'site_health', 0 );
		return $this->finish( $r, $state, $async );
	}

	/**
	 * Build the final result from collected entries.
	 *
	 * @param CheckResult $r       Result.
	 * @param array       $entries Entries keyed by test id.
	 * @param array       $async   Async tests (not run).
	 * @return CheckResult
	 */
	private function finish( CheckResult $r, array $entries, array $async ) {
		$counts   = array(
			'pass'    => 0,
			'warn'    => 0,
			'fail'    => 0,
			'info'    => 0,
			'skip'    => 0,
			'error'   => 0,
			'covered' => 0,
		);
		$worst    = 'pass';
		$findings = 0;
		$tests    = array();

		foreach ( $entries as $id => $e ) {
			$mapped = isset( $e['mapped'] ) ? (string) $e['mapped'] : 'info';
			$key    = isset( $counts[ $mapped ] ) ? $mapped : 'info';
			++$counts[ $key ];

			$tests[] = array(
				'id'         => (string) $id,
				'label'      => isset( $e['label'] ) ? (string) $e['label'] : (string) $id,
				'status'     => isset( $e['status'] ) ? (string) $e['status'] : '',
				'result'     => $mapped,
				'covered_by' => isset( $e['covered_by'] ) ? (string) $e['covered_by'] : '',
				'badge'      => isset( $e['badge'] ) ? (string) $e['badge'] : '',
				'ms'         => isset( $e['ms'] ) ? (float) $e['ms'] : 0,
				'note'       => isset( $e['note'] ) ? (string) $e['note'] : '',
			);

			if ( ! in_array( $mapped, array( 'warn', 'fail' ), true ) ) {
				continue;
			}
			if ( Environment::is_local() && in_array( (string) $id, self::EXPECTED_ON_LOCAL, true ) ) {
				// E.g. WP-Cron only runs while pages are visited on a local site, so late events are expected.
				$tests[ count( $tests ) - 1 ]['note'] = __( 'Expected on a local development site; not reported as an issue.', 'helix' );
				continue;
			}
			if ( '' !== (string) $e['covered_by'] ) {
				// Reported by a Helix check; keep the Site Health verdict as data only.
				continue;
			}

			if ( 'fail' === $mapped ) {
				$worst = 'fail';
			} elseif ( 'pass' === $worst ) {
				$worst = 'warn';
			}
			++$findings;

			$severity    = 'fail' === $mapped ? 'high' : ( ! empty( $e['security'] ) ? 'medium' : 'low' );
			$description = isset( $e['description'] ) ? (string) $e['description'] : '';
			$actions     = isset( $e['actions'] ) ? (string) $e['actions'] : '';
			$finding     = $this->module->make_finding(
				'site_health',
				(string) $id,
				$severity,
				'fail' === $mapped ? 'confirmed' : 'likely',
				(string) $e['label'],
				'' !== $description ? $description : __( 'WordPress Site Health reported a problem.', 'helix' ),
				array(
					'what'               => (string) $e['label'],
					'why'                => '' !== $description ? $description : __( 'Site Health flags conditions that affect security, performance or reliability.', 'helix' ),
					/* translators: %s: Site Health status */
					'impact'             => sprintf( __( 'WordPress rates this as "%s".', 'helix' ), (string) $e['status'] ),
					'how'                => '' !== $actions ? $actions : __( 'Open Tools › Site Health for the full explanation and suggested actions.', 'helix' ),
					'current'            => (string) $e['status'],
					'suggested'          => 'good',
					'where'              => __( 'Tools › Site Health › Status', 'helix' ),
					'hosting_access'     => false,
					'developer_required' => false,
				),
				array(
					'site_health_test'   => (string) $id,
					'site_health_status' => (string) $e['status'],
					'badge'              => isset( $e['badge'] ) ? (string) $e['badge'] : '',
				),
				! empty( $e['core_test'] ) ? 'core' : 'other'
			);
			$finding->type( ! empty( $e['security'] ) ? 'SEC' : ( ! empty( $e['perf'] ) ? 'PRF' : 'CMP' ) );
			$r->finding( $finding );
		}

		$async_ids = array();
		foreach ( $async as $id => $test ) {
			$async_ids[] = array(
				'id'    => (string) $id,
				'label' => isset( $test['label'] ) ? self::text( $test['label'], 200 ) : (string) $id,
			);
		}

		$r->data(
			array(
				'tests'       => $tests,
				'counts'      => $counts,
				'async_tests' => $async_ids,
			)
		);
		if ( ! empty( $async_ids ) ) {
			$r->limitation( __( 'Asynchronous Site Health tests (such as loopback, background updates, WordPress.org communication, HTTPS status, page cache and authorization header) are not run here; see Tools › Site Health.', 'helix' ) );
		}
		if ( $counts['error'] > 0 ) {
			/* translators: %d: number of tests */
			$r->limitation( sprintf( _n( '%d Site Health test failed to run.', '%d Site Health tests failed to run.', $counts['error'], 'helix' ), $counts['error'] ) );
		}

		$run = $counts['pass'] + $counts['warn'] + $counts['fail'] + $counts['info'];
		$r->status( 0 === $run && 0 === $counts['covered'] ? 'skip' : $worst )
			->message(
				sprintf(
					/* translators: 1: tests run, 2: good, 3: recommended, 4: critical, 5: findings */
					__( '%1$d Site Health tests run: %2$d good, %3$d recommended, %4$d critical; %5$d reported as issues here (problems that other Helix checks report are not duplicated).', 'helix' ),
					$run,
					$counts['pass'],
					$counts['warn'],
					$counts['fail'],
					$findings
				)
			);
		return $r;
	}
}
