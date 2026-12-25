<?php
/**
 * Performance diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ScanContext;
use Helix\Diagnostics\Modules\Performance\FrontendChecks;
use Helix\Diagnostics\Modules\Performance\PerfHelpers;
use Helix\Helpers\Environment;

/**
 * Server-side performance measurements (PHP, database, caches, cron, autoload) and a
 * loopback analysis of the home page (response time, compression, cache headers, assets,
 * images, fonts and third-party domains).
 *
 * Everything here is measured from the server itself. It is not a Lighthouse score and not
 * Core Web Vitals field data; every check says so in data['notice'].
 */
class PerformanceModule extends Module {

	use PerfHelpers;
	use FrontendChecks;

	/**
	 * Peak memory share of memory_limit that is reported.
	 */
	const MEMORY_WARN_RATIO = 0.8;

	/**
	 * Standard query slower than this (ms) is reported (low).
	 */
	const QUERY_SLOW_MS = 100.0;

	/**
	 * Standard query slower than this (ms) is reported (medium).
	 */
	const QUERY_VERY_SLOW_MS = 300.0;

	/**
	 * DB round trip median above this (ms) is reported (low).
	 */
	const LATENCY_LOW_MS = 5.0;

	/**
	 * DB round trip median above this (ms) is reported (medium).
	 */
	const LATENCY_MEDIUM_MS = 20.0;

	/**
	 * Estimated cron runs per hour above which the workload is reported.
	 */
	const CRON_RUNS_PER_HOUR = 60;

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'performance';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Performance', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Caching, response time, page weight and front-end assets.', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function checks(): array {
		return array(
			'memory'            => __( 'PHP memory and execution time', 'helix' ),
			'db_queries'        => __( 'Database queries and timing', 'helix' ),
			'db_latency'        => __( 'Database round-trip latency', 'helix' ),
			'object_cache'      => __( 'Persistent object cache', 'helix' ),
			'opcache'           => __( 'OPcache efficiency', 'helix' ),
			'cron_workload'     => __( 'Scheduled task workload', 'helix' ),
			'autoload'          => __( 'Autoloaded options size', 'helix' ),
			'heavy_tables'      => __( 'Heaviest database tables', 'helix' ),
			'frontend_response' => __( 'Home page response time and size', 'helix' ),
			'page_cache'        => __( 'Page cache', 'helix' ),
			'compression'       => __( 'Compression (gzip / Brotli)', 'helix' ),
			'browser_cache'     => __( 'Browser cache headers', 'helix' ),
			'page_assets'       => __( 'Scripts, styles, images and embeds', 'helix' ),
			'render_blocking'   => __( 'Render-blocking scripts in <head>', 'helix' ),
			'image_dimensions'  => __( 'Images without width and height', 'helix' ),
			'large_assets'      => __( 'Large local CSS, JavaScript and images', 'helix' ),
			'image_formats'     => __( 'Image formats (WebP / AVIF)', 'helix' ),
			'fonts'             => __( 'Font loading (Google Fonts, font-display)', 'helix' ),
			'third_party'       => __( 'Third-party domains', 'helix' ),
			'second_url'        => __( 'Second page response time', 'helix' ),
		);
	}

	/**
	 * Run one check.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Scan context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		switch ( $check ) {
			case 'memory':
				$r = $this->check_memory( $check );
				break;
			case 'db_queries':
				$r = $this->check_db_queries( $check );
				break;
			case 'db_latency':
				$r = $this->check_db_latency( $check );
				break;
			case 'object_cache':
				$r = $this->check_object_cache( $check );
				break;
			case 'opcache':
				$r = $this->check_opcache( $check );
				break;
			case 'cron_workload':
				$r = $this->check_cron_workload( $check );
				break;
			case 'autoload':
				$r = $this->check_autoload( $check );
				break;
			case 'heavy_tables':
				$r = $this->check_heavy_tables( $check );
				break;
			case 'frontend_response':
				$r = $this->check_frontend_response( $check, $ctx );
				break;
			case 'page_cache':
				$r = $this->check_page_cache( $check, $ctx );
				break;
			case 'compression':
				$r = $this->check_compression( $check, $ctx );
				break;
			case 'browser_cache':
				$r = $this->check_browser_cache( $check, $ctx );
				break;
			case 'page_assets':
				$r = $this->check_page_assets( $check, $ctx );
				break;
			case 'render_blocking':
				$r = $this->check_render_blocking( $check, $ctx );
				break;
			case 'image_dimensions':
				$r = $this->check_image_dimensions( $check, $ctx );
				break;
			case 'large_assets':
				$r = $this->check_large_assets( $check, $ctx );
				break;
			case 'image_formats':
				$r = $this->check_image_formats( $check, $ctx );
				break;
			case 'fonts':
				$r = $this->check_fonts( $check, $ctx );
				break;
			case 'third_party':
				$r = $this->check_third_party( $check, $ctx );
				break;
			case 'second_url':
				$r = $this->check_second_url( $check, $ctx );
				break;
			default:
				return $this->unknown_check( $check );
		}
		return $r->data( array( 'notice' => $this->notice() ) );
	}

	// Server side.

	/**
	 * PHP memory and execution time of the current (scan) request.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	protected function check_memory( $check ) {
		$r        = $this->result( $check );
		$peak     = (int) memory_get_peak_usage( true );
		$peak_raw = (int) memory_get_peak_usage( false );
		$current  = (int) memory_get_usage( true );
		$ini      = (string) ini_get( 'memory_limit' );
		$limit    = Environment::bytes( $ini );
		$elapsed  = function_exists( 'timer_float' ) ? (float) timer_float() * 1000 : 0.0;
		$max_exec = (int) ini_get( 'max_execution_time' );
		$ratio    = $limit > 0 ? $peak / $limit : 0.0;

		$r->data(
			array(
				'peak_bytes'          => $peak,
				'peak_used_bytes'     => $peak_raw,
				'current_bytes'       => $current,
				'memory_limit'        => $ini,
				'memory_limit_bytes'  => $limit,
				'peak_percent'        => $limit > 0 ? round( $ratio * 100, 1 ) : null,
				'wp_memory_limit'     => defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : '',
				'wp_max_memory_limit' => defined( 'WP_MAX_MEMORY_LIMIT' ) ? (string) WP_MAX_MEMORY_LIMIT : '',
				'request_elapsed_ms'  => round( $elapsed, 1 ),
				'max_execution_time'  => $max_exec,
				'sapi'                => PHP_SAPI,
				'measured_in'         => 'cli' === PHP_SAPI ? 'cli' : 'admin_request',
			)
		);
		$r->limitation( __( 'Measured inside the diagnostics request (WordPress, the active plugins and the scan itself), not during a visitor page view.', 'helix' ) );

		if ( $limit > 0 && $ratio >= self::MEMORY_WARN_RATIO ) {
			$r->finding(
				$this->finding( $check, $ratio >= 0.95 ? 'high' : 'medium', __( 'PHP memory use is close to the memory limit', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'likely' )
					/* translators: 1: peak memory, 2: memory limit, 3: percent */
					->description( sprintf( __( 'This request reached a peak of %1$s of the %2$s PHP memory limit (%3$s%%). Heavier pages, imports or admin screens may exceed it and fail with "Allowed memory size exhausted".', 'helix' ), $this->size( $peak ), $this->size( $limit ), number_format_i18n( $ratio * 100, 0 ) ) )
					->evidence(
						array(
							'peak'         => $this->size( $peak ),
							'memory_limit' => $ini,
							'percent'      => round( $ratio * 100, 1 ),
						)
					)
					->source( 'server' )
					->fingerprint_parts( $this->fp( array( 'memory', 'near_limit' ) ) )
					->recommendation(
						array(
							'what'               => __( 'Peak PHP memory is near memory_limit.', 'helix' ),
							'why'                => __( 'When a request needs more memory than allowed, PHP stops with a fatal error and the visitor or administrator sees a broken page.', 'helix' ),
							'impact'             => __( 'Large pages, admin screens, imports, backups and page builders.', 'helix' ),
							'how'                => __( 'Raise memory_limit (php.ini, hosting panel or WP_MEMORY_LIMIT / WP_MAX_MEMORY_LIMIT in wp-config.php), and look for plugins with unusually high memory use.', 'helix' ),
							'current'            => $ini,
							'suggested'          => '256M',
							'where'              => __( 'php.ini / hosting control panel, or wp-config.php', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => $ratio >= 0.95 ? 'high' : 'medium',
						)
					)
			);
		}

		$this->status_from_findings( $r );
		/* translators: 1: peak memory, 2: memory limit, 3: elapsed time */
		return $r->message( sprintf( __( 'Peak memory %1$s of %2$s; this request has run for %3$s.', 'helix' ), $this->size( $peak ), $limit > 0 ? $this->size( $limit ) : __( 'unlimited', 'helix' ), $this->ms( $elapsed ) ) );
	}

	/**
	 * Query count of the current request and timing of a set of standard read queries.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	protected function check_db_queries( $check ) {
		global $wpdb;
		$r      = $this->result( $check );
		$before = (int) $wpdb->num_queries;

		$values = function_exists( 'wp_autoload_values_to_autoload' ) ? (array) wp_autoload_values_to_autoload() : array( 'yes' );
		$in     = implode( ', ', array_fill( 0, count( $values ), '%s' ) );

		$queries = array(
			'autoloaded_options' => array(
				__( 'Load all autoloaded options', 'helix' ),
				$wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE autoload IN ( {$in} )", $values ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			),
			'recent_posts'       => array(
				__( 'Ten newest published posts', 'helix' ),
				"SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'post' AND post_status = 'publish' ORDER BY post_date DESC LIMIT 10",
			),
			'count_posts'        => array(
				__( 'Count posts by status', 'helix' ),
				"SELECT post_status, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type = 'post' GROUP BY post_status",
			),
			'page_templates'     => array(
				__( 'Pages joined with their template meta', 'helix' ),
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID WHERE p.post_type = 'page' AND p.post_status = 'publish' AND pm.meta_key = '_wp_page_template' LIMIT 50",
			),
			'meta_lookup'        => array(
				__( 'Featured image meta lookup', 'helix' ),
				"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' LIMIT 50",
			),
			'categories'         => array(
				__( 'Category list with counts', 'helix' ),
				"SELECT t.term_id, t.name, tt.count FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = 'category' ORDER BY t.name LIMIT 100",
			),
			'recent_comments'    => array(
				__( 'Ten newest approved comments', 'helix' ),
				"SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = '1' ORDER BY comment_date_gmt DESC LIMIT 10",
			),
			'user_count'         => array(
				__( 'Count users', 'helix' ),
				"SELECT COUNT(*) FROM {$wpdb->users}",
			),
		);

		$timings  = array();
		$total_ms = 0.0;
		$slow     = array();
		$failed   = 0;
		$start    = microtime( true );
		foreach ( $queries as $key => $q ) {
			// Three runs, median: one-off spikes on a busy server must not raise an issue.
			$runs  = array();
			$rows  = null;
			$error = false;
			for ( $i = 0; $i < 3; $i++ ) {
				$wpdb->flush();
				$t0     = microtime( true );
				$rows   = $wpdb->get_results( $q[1], ARRAY_N ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
				$runs[] = ( microtime( true ) - $t0 ) * 1000;
				$error  = '' !== (string) $wpdb->last_error;
				if ( $error || microtime( true ) - $start > 2.0 ) {
					break;
				}
			}
			$ms        = round( $this->median( $runs ), 2 );
			$failed   += $error ? 1 : 0;
			$total_ms += $ms;
			$timings[] = array(
				'key'   => $key,
				'label' => $q[0],
				'ms'    => $ms,
				'runs'  => array_map(
					static function ( $v ) {
						return round( $v, 2 );
					},
					$runs
				),
				'rows'  => is_array( $rows ) ? count( $rows ) : 0,
				'error' => $error,
			);
			if ( ! $error && count( $runs ) >= 3 && $ms >= self::QUERY_SLOW_MS ) {
				$slow[] = array(
					'query' => $q[0],
					'ms'    => $ms,
				);
			}
			unset( $rows );
		}
		$wpdb->flush();

		$saved = array();
		if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES && ! empty( $wpdb->queries ) && is_array( $wpdb->queries ) ) {
			$sum = 0.0;
			$top = array();
			foreach ( $wpdb->queries as $entry ) {
				$t     = isset( $entry[1] ) ? (float) $entry[1] : 0.0;
				$sum  += $t;
				$top[] = array(
					'sql' => $this->sql_shape( isset( $entry[0] ) ? (string) $entry[0] : '' ),
					'ms'  => round( $t * 1000, 2 ),
				);
			}
			usort(
				$top,
				static function ( $a, $b ) {
					return $b['ms'] <=> $a['ms'];
				}
			);
			$saved = array(
				'count'    => count( $wpdb->queries ),
				'total_ms' => round( $sum * 1000, 1 ),
				'slowest'  => array_slice( $top, 0, 5 ),
			);
		}

		$r->data(
			array(
				'request_queries'   => $before,
				'standard_queries'  => $timings,
				'standard_total_ms' => round( $total_ms, 2 ),
				'savequeries'       => $saved,
			)
		);
		$r->limitation( __( 'The query count is that of the diagnostics request itself. Per-page query counts and slow queries of visitor requests need a query monitor (SAVEQUERIES or a profiling plugin).', 'helix' ) );
		if ( $failed > 0 ) {
			/* translators: %d: number of queries */
			$r->limitation( sprintf( _n( '%d standard query failed and is not timed.', '%d standard queries failed and are not timed.', $failed, 'helix' ), $failed ) );
		}

		if ( ! empty( $slow ) ) {
			$worst = 0.0;
			foreach ( $slow as $s ) {
				$worst = max( $worst, $s['ms'] );
			}
			$sev = $worst >= self::QUERY_VERY_SLOW_MS ? 'medium' : 'low';
			$r->finding(
				$this->finding( $check, $sev, __( 'Standard WordPress queries are slow', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'likely' )
							/* translators: 1: number of queries, 2: threshold, 3: slowest time */
					->description( sprintf( __( '%1$d of the standard read queries WordPress runs on most pages took longer than %2$s (median of three runs, slowest %3$s). Normally each takes a few milliseconds.', 'helix' ), count( $slow ), $this->ms( self::QUERY_SLOW_MS ), $this->ms( $worst ) ) . ( $this->is_local() ? ' ' . __( 'Measured on a local installation; database speed on the live server may differ.', 'helix' ) : '' ) )
					->evidence( array( 'slow_queries' => $slow ) )
					->source( 'database' )
					->fingerprint_parts( $this->fp( array( 'db_queries', 'slow_standard' ) ) )
					->recommendation(
						array(
							'what'               => __( 'Basic queries on core tables take too long.', 'helix' ),
							'why'                => __( 'Every page runs dozens of similar queries, so slow basic queries multiply into slow pages.', 'helix' ),
							'impact'             => __( 'Page generation time on every request, including the admin.', 'helix' ),
							'how'                => __( 'Check the Database category for very large tables, autoloaded options and missing indexes; ask the host about database server load, and consider a persistent object cache.', 'helix' ),
							/* translators: %s: time */
							'current'            => sprintf( __( 'slowest %s', 'helix' ), $this->ms( $worst ) ),
							/* translators: %s: time */
							'suggested'          => sprintf( __( 'under %s each', 'helix' ), $this->ms( self::QUERY_SLOW_MS ) ),
							'where'              => __( 'Database server / hosting', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => $sev,
						)
					)
			);
		}

		$this->status_from_findings( $r );
		/* translators: 1: number of queries, 2: total time, 3: query count of this request */
		return $r->message( sprintf( __( '%1$d standard queries took %2$s in total (median of three runs each); this request has run %3$d queries.', 'helix' ), count( $timings ), $this->ms( $total_ms ), $before ) );
	}

	/**
	 * Strip literals from a SQL statement (shape only).
	 *
	 * @param string $sql SQL.
	 * @return string
	 */
	private function sql_shape( $sql ) {
		$sql = (string) preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/s", "'?'", $sql );
		$sql = (string) preg_replace( '/"(?:[^"\\\\]|\\\\.)*"/s', '"?"', $sql );
		$sql = (string) preg_replace( '/\b\d+\b/', '?', $sql );
		$sql = trim( (string) preg_replace( '/\s+/', ' ', $sql ) );
		return strlen( $sql ) > 200 ? substr( $sql, 0, 197 ) . '...' : $sql;
	}

	/**
	 * Database round-trip latency (SELECT 1, five times, median).
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	protected function check_db_latency( $check ) {
		global $wpdb;
		$r       = $this->result( $check );
		$samples = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$t0  = microtime( true );
			$val = $wpdb->get_var( 'SELECT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( null === $val ) {
				break;
			}
			$samples[] = round( ( microtime( true ) - $t0 ) * 1000, 3 );
		}
		if ( count( $samples ) < 5 ) {
			return $r->status( 'error' )
				->message( __( 'The database did not answer the latency probe.', 'helix' ) )
				->data( array( 'samples_ms' => $samples ) )
				->limitation( __( 'Latency could not be measured because SELECT 1 failed.', 'helix' ) );
		}
		$median = $this->median( $samples );
		$host   = defined( 'DB_HOST' ) ? (string) DB_HOST : '';
		$remote = '' !== $host && ! preg_match( '/^(localhost|127\.|::1|\[::1\]|localhost:|\/|.*\.sock$)/i', $host );
		$r->data(
			array(
				'samples_ms'    => $samples,
				'median_ms'     => round( $median, 3 ),
				'min_ms'        => min( $samples ),
				'max_ms'        => max( $samples ),
				'db_on_network' => $remote,
			)
		);

		if ( $median >= self::LATENCY_LOW_MS ) {
			$sev = $median >= self::LATENCY_MEDIUM_MS ? 'medium' : 'low';
			$r->finding(
				$this->finding( $check, $this->host_sev( $sev ), __( 'High database round-trip latency', 'helix' ) )
					->type( 'PRF' )
					->confidence( $this->host_conf( 'likely' ) )
					/* translators: %s: median time */
					->description( sprintf( __( 'A trivial query (SELECT 1) takes a median of %s to return. A database on the same server usually answers in well under a millisecond; pages that run 50–200 queries add this delay to every one of them.', 'helix' ), $this->ms( $median ) ) . $this->local_note() )
					->evidence(
						array(
							'median_ms' => round( $median, 3 ),
							'samples'   => $samples,
						)
					)
					->source( 'database' )
					->fingerprint_parts( $this->fp( array( 'db_latency', 'high' ) ) )
					->recommendation(
						array(
							'what'               => __( 'Slow connection between PHP and the database server.', 'helix' ),
							'why'                => __( 'Latency is paid once per query, so it scales with the number of queries per page.', 'helix' ),
							'impact'             => __( 'Every uncached page view and admin request.', 'helix' ),
							'how'                => __( 'Ask the host whether the database runs on a distant or overloaded server; use a persistent object cache and page cache to reduce the number of queries.', 'helix' ),
							/* translators: %s: time */
							'current'            => sprintf( __( 'median %s', 'helix' ), $this->ms( $median ) ),
							/* translators: %s: time */
							'suggested'          => sprintf( __( 'under %s', 'helix' ), $this->ms( 1 ) ),
							'where'              => __( 'Hosting / database server', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => $sev,
						)
					)
			);
		}
		$this->status_from_findings( $r );
		/* translators: 1: median, 2: min, 3: max */
		return $r->message( sprintf( __( 'Median round trip %1$s (min %2$s, max %3$s).', 'helix' ), $this->ms( $median ), $this->ms( min( $samples ) ), $this->ms( max( $samples ) ) ) );
	}

	/**
	 * Persistent object cache.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	protected function check_object_cache( $check ) {
		global $wpdb;
		$r      = $this->result( $check );
		$using  = (bool) wp_using_ext_object_cache();
		$dropin = file_exists( WP_CONTENT_DIR . '/object-cache.php' );
		$name   = '';
		if ( $dropin ) {
			if ( ! function_exists( 'get_dropins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$dropins = get_dropins();
			if ( isset( $dropins['object-cache.php']['Name'] ) ) {
				$name = wp_strip_all_tags( (string) $dropins['object-cache.php']['Name'] );
			}
		}
		$extensions = array();
		foreach ( array( 'redis', 'relay', 'memcached', 'memcache', 'apcu' ) as $ext ) {
			if ( extension_loaded( $ext ) ) {
				$extensions[] = $ext;
			}
		}

		// Round trip through the cache API (own non-persistent-safe key, removed again).
		$key       = 'hlx_probe_' . wp_generate_password( 8, false, false );
		$roundtrip = false;
		if ( wp_cache_set( $key, 'ok', 'helix', 30 ) ) {
			$roundtrip = 'ok' === wp_cache_get( $key, 'helix' );
			wp_cache_delete( $key, 'helix' );
		}

		$posts   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$options = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$r->data(
			array(
				'persistent'    => $using,
				'dropin'        => $dropin,
				'dropin_name'   => $name,
				'extensions'    => $extensions,
				'api_roundtrip' => $roundtrip,
				'posts_rows'    => $posts,
				'options_rows'  => $options,
			)
		);

		if ( $dropin && ! $using ) {
			$r->finding(
				$this->finding( $check, 'medium', __( 'The object cache drop-in is installed but not in use', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'likely' )
					->description( __( 'wp-content/object-cache.php exists, but WordPress reports that no external object cache is active. The cache server (for example Redis or Memcached) may be unreachable, or the drop-in is left over from a removed plugin.', 'helix' ) )
					->evidence(
						array(
							'dropin'      => 'wp-content/object-cache.php',
							'dropin_name' => $name,
							'extensions'  => $extensions,
						)
					)
					->source( 'dropin', 'object-cache.php', WP_CONTENT_DIR . '/object-cache.php' )
					->fingerprint_parts( $this->fp( array( 'object_cache', 'dropin_inactive' ) ) )
					->recommendation(
						array(
							'what'               => __( 'Object cache drop-in without a working cache backend.', 'helix' ),
							'why'                => __( 'Every page falls back to database queries, and a broken drop-in can add connection timeouts to each request.', 'helix' ),
							'impact'             => __( 'Page generation time on every request.', 'helix' ),
							'how'                => __( 'Check the object cache plugin status screen and the cache server; if no object cache is used any more, disable it in its plugin (which removes the drop-in).', 'helix' ),
							'current'            => __( 'Drop-in present, cache inactive', 'helix' ),
							'suggested'          => __( 'Working persistent cache, or no drop-in', 'helix' ),
							'where'              => 'wp-content/object-cache.php',
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => 'medium',
						)
					)
			);
		} elseif ( ! $using ) {
			$big = $posts > 10000 || $options > 5000;
			$sev = $big ? 'medium' : 'low';
			$r->finding(
				$this->finding( $check, $this->host_sev( $sev ), __( 'No persistent object cache', 'helix' ) )
					->type( 'PRF' )
					->confidence( $this->host_conf( 'possible' ) )
					->description(
						__( 'WordPress keeps its object cache only for the duration of one request, so options, posts, terms and query results are loaded from the database again on every page view.', 'helix' )
						. ( ! empty( $extensions ) ? ' ' . sprintf( /* translators: %s: PHP extensions */ __( 'The PHP extension(s) %s are available, so a persistent cache could be enabled with a suitable plugin.', 'helix' ), implode( ', ', $extensions ) ) : '' )
						. $this->local_note()
					)
					->evidence(
						array(
							'persistent' => false,
							'extensions' => $extensions,
							'posts_rows' => $posts,
						)
					)
					->source( 'server' )
					->fingerprint_parts( $this->fp( array( 'object_cache', 'none' ) ) )
					->recommendation(
						array(
							'what'               => __( 'No Redis, Memcached or similar persistent object cache.', 'helix' ),
							'why'                => __( 'A persistent cache keeps frequently used data in memory between requests and reduces database work, which matters most for logged-in users, WooCommerce and sites that cannot use a full page cache.', 'helix' ),
							'impact'             => __( 'Uncached page views, admin, AJAX and REST requests.', 'helix' ),
							'how'                => __( 'Ask the host whether Redis or Memcached is available, then install the matching object cache plugin (for example "Redis Object Cache"). Small brochure sites with a page cache gain little.', 'helix' ),
							'current'            => __( 'Non-persistent (per request)', 'helix' ),
							'suggested'          => __( 'Redis or Memcached object cache', 'helix' ),
							'where'              => __( 'Hosting control panel and a cache plugin', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => $sev,
						)
					)
			);
		}

		$this->status_from_findings( $r );
		if ( $using ) {
			/* translators: %s: drop-in name */
			return $r->message( sprintf( __( 'A persistent object cache is active (%s).', 'helix' ), '' !== $name ? $name : 'object-cache.php' ) );
		}
		return $r->message( $dropin ? __( 'object-cache.php is present but the persistent cache is not active.', 'helix' ) : __( 'No persistent object cache; data is cached per request only.', 'helix' ) );
	}

	/**
	 * OPcache efficiency (hit rate, keys, restarts). "OPcache off/full" is reported by Server & PHP.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	protected function check_opcache( $check ) {
		$r       = $this->result( $check );
		$loaded  = extension_loaded( 'Zend OPcache' );
		$ini_key = 'cli' === PHP_SAPI ? 'opcache.enable_cli' : 'opcache.enable';
		$enabled = $loaded && filter_var( ini_get( $ini_key ), FILTER_VALIDATE_BOOLEAN );
		if ( 'cli' === PHP_SAPI ) {
			$r->limitation( __( 'Measured from the command line; OPcache of web requests is configured separately.', 'helix' ) );
		}
		if ( ! $enabled ) {
			return $r->status( $this->is_local() ? 'info' : 'warn' )
				->data(
					array(
						'loaded'  => $loaded,
						'enabled' => false,
					)
				)
				->message( __( 'OPcache is not enabled for this PHP process. This is reported as an issue in the Server & PHP category.', 'helix' ) );
		}
		$status = function_exists( 'opcache_get_status' ) ? @opcache_get_status( false ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $status ) ) {
			return $r->status( 'skip' )
				->data(
					array(
						'loaded'  => $loaded,
						'enabled' => true,
					)
				)
				->message( __( 'OPcache is enabled, but its statistics are not readable.', 'helix' ) )
				->limitation( __( 'opcache_get_status() is disabled or restricted (opcache.restrict_api), so hit rate and memory use are unknown.', 'helix' ) );
		}
		return $this->evaluate_opcache( $r, $check, $status );
	}

	/**
	 * Evaluate an opcache_get_status( false ) array.
	 *
	 * @param CheckResult $r      Result.
	 * @param string      $check  Check slug.
	 * @param array       $status Status array.
	 * @return CheckResult
	 */
	protected function evaluate_opcache( CheckResult $r, $check, array $status ) {
		$mem    = isset( $status['memory_usage'] ) ? (array) $status['memory_usage'] : array();
		$stat   = isset( $status['opcache_statistics'] ) ? (array) $status['opcache_statistics'] : array();
		$used   = isset( $mem['used_memory'] ) ? (int) $mem['used_memory'] : 0;
		$free   = isset( $mem['free_memory'] ) ? (int) $mem['free_memory'] : 0;
		$wasted = isset( $mem['wasted_memory'] ) ? (int) $mem['wasted_memory'] : 0;
		$total  = $used + $free + $wasted;
		$hits   = isset( $stat['hits'] ) ? (int) $stat['hits'] : 0;
		$misses = isset( $stat['misses'] ) ? (int) $stat['misses'] : 0;
		$rate   = isset( $stat['opcache_hit_rate'] ) ? (float) $stat['opcache_hit_rate'] : ( $hits + $misses > 0 ? $hits / ( $hits + $misses ) * 100 : 0.0 );
		$keys   = isset( $stat['num_cached_keys'] ) ? (int) $stat['num_cached_keys'] : 0;
		$max    = isset( $stat['max_cached_keys'] ) ? (int) $stat['max_cached_keys'] : 0;
		$oom    = isset( $stat['oom_restarts'] ) ? (int) $stat['oom_restarts'] : 0;
		$hashr  = isset( $stat['hash_restarts'] ) ? (int) $stat['hash_restarts'] : 0;

		$r->data(
			array(
				'loaded'         => true,
				'enabled'        => ! empty( $status['opcache_enabled'] ),
				'memory_used'    => $used,
				'memory_free'    => $free,
				'memory_wasted'  => $wasted,
				'memory_total'   => $total,
				'memory_percent' => $total > 0 ? round( ( $used + $wasted ) / $total * 100, 1 ) : null,
				'hit_rate'       => round( $rate, 2 ),
				'hits'           => $hits,
				'misses'         => $misses,
				'cached_scripts' => isset( $stat['num_cached_scripts'] ) ? (int) $stat['num_cached_scripts'] : 0,
				'cached_entries' => $keys,
				'max_entries'    => $max,
				'oom_restarts'   => $oom,
				'hash_restarts'  => $hashr,
				'cache_full'     => ! empty( $status['cache_full'] ),
				'jit'            => isset( $status['jit']['enabled'] ) ? (bool) $status['jit']['enabled'] : null,
			)
		);

		if ( $hits + $misses >= 10000 && $rate < 90.0 ) {
			$r->finding(
				$this->finding( $check, $this->host_sev( 'low' ), __( 'Low OPcache hit rate', 'helix' ) )
					->type( 'PRF' )
					->confidence( $this->host_conf( 'likely' ) )
					/* translators: %s: hit rate */
					->description( sprintf( __( 'Only %s%% of PHP file loads are served from OPcache. A warmed-up cache normally reaches 95–99%%; a low rate means files are compiled again often (cache too small, frequent resets or file timestamps being revalidated on every request).', 'helix' ), number_format_i18n( $rate, 1 ) ) . $this->local_note() )
					->evidence(
						array(
							'hit_rate'      => round( $rate, 2 ),
							'hits'          => $hits,
							'misses'        => $misses,
							'oom_restarts'  => $oom,
							'hash_restarts' => $hashr,
						)
					)
					->source( 'server' )
					->fingerprint_parts( $this->fp( array( 'opcache', 'hit_rate' ) ) )
					->recommendation(
						array(
							'what'               => __( 'OPcache misses are frequent.', 'helix' ),
							'why'                => __( 'Each miss means PHP compiles the file again, which costs CPU time on the request.', 'helix' ),
							'impact'             => __( 'Server response time.', 'helix' ),
							'how'                => __( 'Increase opcache.memory_consumption and opcache.max_accelerated_files, and avoid tools that reset OPcache on every deploy or request.', 'helix' ),
							'current'            => number_format_i18n( $rate, 1 ) . '%',
							'suggested'          => '≥ 95%',
							'where'              => 'php.ini (opcache.*)',
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => 'low',
						)
					)
			);
		}
		if ( $max > 0 && $keys >= 0.95 * $max ) {
			$r->finding(
				$this->finding( $check, $this->host_sev( 'low' ), __( 'OPcache file slots are nearly exhausted', 'helix' ) )
					->type( 'PRF' )
					->confidence( $this->host_conf( 'likely' ) )
					/* translators: 1: used slots, 2: maximum */
					->description( sprintf( __( 'OPcache holds %1$s of at most %2$s file entries. When the table is full, new files are not cached or the cache restarts.', 'helix' ), number_format_i18n( $keys ), number_format_i18n( $max ) ) . $this->local_note() )
					->evidence(
						array(
							'cached_entries' => $keys,
							'max_entries'    => $max,
							'hash_restarts'  => $hashr,
						)
					)
					->source( 'server' )
					->fingerprint_parts( $this->fp( array( 'opcache', 'keys_full' ) ) )
					->recommendation(
						array(
							'what'               => __( 'opcache.max_accelerated_files is too low for this installation.', 'helix' ),
							'why'                => __( 'WordPress with many plugins easily loads more than 10,000 PHP files.', 'helix' ),
							'impact'             => __( 'Server response time.', 'helix' ),
							'how'                => __( 'Raise opcache.max_accelerated_files (for example to 20000 or more) and restart PHP.', 'helix' ),
							'current'            => (string) $max,
							'suggested'          => '20000',
							'where'              => 'php.ini (opcache.max_accelerated_files)',
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => 'low',
						)
					)
			);
		}
		if ( $hits + $misses < 10000 ) {
			$r->limitation( __( 'OPcache has served too few requests since its last restart for the hit rate to be meaningful.', 'helix' ) );
		}

		$this->status_from_findings( $r );
		/* translators: 1: hit rate, 2: memory used percent */
		return $r->message( sprintf( __( 'OPcache hit rate %1$s%%, memory %2$s%% used.', 'helix' ), number_format_i18n( $rate, 1 ), $total > 0 ? number_format_i18n( ( $used + $wasted ) / $total * 100, 0 ) : '?' ) );
	}

	/**
	 * Estimated scheduled-task workload.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	protected function check_cron_workload( $check ) {
		$r     = $this->result( $check );
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		if ( ! is_array( $crons ) ) {
			$crons = array();
		}
		$now      = time();
		$events   = 0;
		$per_hour = 0.0;
		$overdue  = 0;
		$hooks    = array();
		foreach ( $crons as $timestamp => $cronhooks ) {
			if ( ! is_array( $cronhooks ) ) {
				continue;
			}
			foreach ( $cronhooks as $hook => $instances ) {
				foreach ( (array) $instances as $event ) {
					++$events;
					$interval = isset( $event['interval'] ) ? (int) $event['interval'] : 0;
					if ( $interval > 0 ) {
						$runs = HOUR_IN_SECONDS / max( 60, $interval );
					} else {
						$runs = ( (int) $timestamp >= $now && (int) $timestamp < $now + HOUR_IN_SECONDS ) ? 1 : 0;
					}
					$per_hour += $runs;
					if ( (int) $timestamp < $now - 10 * MINUTE_IN_SECONDS ) {
						++$overdue;
					}
					$hook = (string) $hook;
					if ( ! isset( $hooks[ $hook ] ) ) {
						$hooks[ $hook ] = array(
							'hook'          => $hook,
							'events'        => 0,
							'runs_per_hour' => 0.0,
							'interval'      => $interval,
						);
					}
					++$hooks[ $hook ]['events'];
					$hooks[ $hook ]['runs_per_hour'] += $runs;
				}
			}
		}
		usort(
			$hooks,
			static function ( $a, $b ) {
				return $b['runs_per_hour'] <=> $a['runs_per_hour'];
			}
		);
		foreach ( $hooks as $i => $h ) {
			$hooks[ $i ]['runs_per_hour'] = round( $h['runs_per_hour'], 2 );
		}
		$wp_cron  = ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
		$per_hour = round( $per_hour, 1 );
		$r->data(
			array(
				'events'            => $events,
				'runs_per_hour'     => $per_hour,
				'overdue'           => $overdue,
				'wp_cron_on_visits' => $wp_cron,
				'alternate_cron'    => defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
				'busiest_hooks'     => array_slice( $hooks, 0, 10 ),
			)
		);
		$r->limitation( __( 'The workload is estimated from the schedule; the actual run time of each task is not measured. Overdue and orphaned events are reported by the Cron category.', 'helix' ) );

		if ( $wp_cron && $per_hour > self::CRON_RUNS_PER_HOUR ) {
			$top = array();
			foreach ( array_slice( $hooks, 0, 5 ) as $h ) {
				$top[] = $h['hook'] . ' (' . $h['runs_per_hour'] . '/h)';
			}
			$r->finding(
				$this->finding( $check, 'low', __( 'Heavy scheduled task workload runs on visitor requests', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'possible' )
					/* translators: 1: runs per hour, 2: hooks */
					->description( sprintf( __( 'About %1$s scheduled task runs per hour are expected, and WP-Cron starts them from visitor page loads. The most frequent: %2$s.', 'helix' ), number_format_i18n( $per_hour, 0 ), implode( ', ', $top ) ) )
					->evidence(
						array(
							'runs_per_hour' => $per_hour,
							'events'        => $events,
							'busiest'       => $top,
						)
					)
					->source( 'config' )
					->fingerprint_parts( $this->fp( array( 'cron', 'workload' ) ) )
					->recommendation(
						array(
							'what'               => __( 'Many frequent WP-Cron runs triggered by page views.', 'helix' ),
							'why'                => __( 'Each WP-Cron spawn starts an extra PHP request on the server; frequent heavy tasks compete with visitors for PHP workers.', 'helix' ),
							'impact'             => __( 'Server load and response time at busy times.', 'helix' ),
							'how'                => __( 'Review which plugin schedules the most frequent tasks; set DISABLE_WP_CRON to true and run wp-cron.php from a real server cron every 5 minutes.', 'helix' ),
							/* translators: %s: runs per hour */
							'current'            => sprintf( __( '%s runs/hour via WP-Cron', 'helix' ), number_format_i18n( $per_hour, 0 ) ),
							'suggested'          => __( 'Server cron, fewer frequent tasks', 'helix' ),
							'where'              => __( 'wp-config.php (DISABLE_WP_CRON) and the server crontab', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => 'low',
						)
					)
			);
		}
		$this->status_from_findings( $r );
		/* translators: 1: events, 2: runs per hour */
		return $r->message( sprintf( __( '%1$d scheduled events, about %2$s runs per hour.', 'helix' ), $events, number_format_i18n( $per_hour, 1 ) ) );
	}

	/**
	 * Autoloaded options size and the ten largest (names and sizes only).
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	protected function check_autoload( $check ) {
		global $wpdb;
		$r      = $this->result( $check );
		$values = function_exists( 'wp_autoload_values_to_autoload' ) ? (array) wp_autoload_values_to_autoload() : array( 'yes' );
		$in     = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)), 0) AS bytes FROM {$wpdb->options} WHERE autoload IN ( {$in} )", $values ), ARRAY_A );
		$top = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE autoload IN ( {$in} ) ORDER BY bytes DESC LIMIT 10", $values ), ARRAY_A );
		// phpcs:enable
		$bytes = isset( $row['bytes'] ) ? (int) $row['bytes'] : 0;
		$count = isset( $row['n'] ) ? (int) $row['n'] : 0;
		$limit = (int) apply_filters( 'site_status_autoloaded_options_size_limit', 800000 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		$list  = array();
		foreach ( (array) $top as $opt ) {
			$list[] = array(
				'name'  => (string) $opt['option_name'],
				'bytes' => (int) $opt['bytes'],
				'size'  => $this->size( (int) $opt['bytes'] ),
			);
		}
		$r->data(
			array(
				'total_bytes' => $bytes,
				'total'       => $this->size( $bytes ),
				'count'       => $count,
				'limit_bytes' => $limit,
				'largest'     => $list,
			)
		);
		if ( $bytes > $limit ) {
			$r->status( 'warn' )->limitation( __( 'The issue for a large autoload size is tracked in the Database category, so it is not counted twice here.', 'helix' ) );
			/* translators: 1: size, 2: count, 3: limit */
			return $r->message( sprintf( __( '%2$d autoloaded options total %1$s, above the recommended %3$s; WordPress loads them on every request.', 'helix' ), $this->size( $bytes ), $count, $this->size( $limit ) ) );
		}
		/* translators: 1: size, 2: count */
		return $r->status( 'pass' )->message( sprintf( __( '%2$d autoloaded options total %1$s.', 'helix' ), $this->size( $bytes ), $count ) );
	}

	/**
	 * The heaviest tables of this installation (data + index size).
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	protected function check_heavy_tables( $check ) {
		global $wpdb;
		$r    = $this->result( $check );
		$like = $wpdb->esc_like( $wpdb->base_prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT TABLE_NAME AS name, TABLE_ROWS AS row_estimate, DATA_LENGTH AS data_bytes, INDEX_LENGTH AS index_bytes, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC LIMIT 10',
				DB_NAME,
				$like
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return $r->status( 'skip' )
				->message( __( 'Table sizes are not available.', 'helix' ) )
				->limitation( __( 'information_schema.TABLES returned no rows for this database (missing privilege or unusual setup).', 'helix' ) );
		}
		$list  = array();
		$total = 0;
		foreach ( $rows as $row ) {
			$size   = (int) $row['data_bytes'] + (int) $row['index_bytes'];
			$total += $size;
			$list[] = array(
				'name'        => (string) $row['name'],
				'rows'        => (int) $row['row_estimate'],
				'data_bytes'  => (int) $row['data_bytes'],
				'index_bytes' => (int) $row['index_bytes'],
				'size'        => $this->size( $size ),
				'engine'      => (string) $row['engine'],
			);
		}
		$r->data(
			array(
				'tables'    => $list,
				'top_bytes' => $total,
			)
		);
		$r->limitation( __( 'Row counts are InnoDB estimates. Unusually large tables are reported as issues by the Database category.', 'helix' ) );
		/* translators: 1: table name, 2: size */
		return $r->status( 'info' )->message( sprintf( __( 'Largest table: %1$s (%2$s).', 'helix' ), $list[0]['name'], $list[0]['size'] ) );
	}
}
