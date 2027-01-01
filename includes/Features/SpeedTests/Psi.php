<?php
/**
 * Google PageSpeed Insights v5 client, result parser, background job and storage.
 *
 * @package Helix
 */

namespace Helix\Features\SpeedTests;

use Helix\Core\Events;
use Helix\Core\Jobs;
use Helix\Core\Notifications;
use Helix\Core\Settings;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * One PSI request takes 10–40 s on Google's side, so the job runs one test per tick.
 */
final class Psi {

	/**
	 * Job type.
	 */
	const JOB = 'labs_psi';

	/**
	 * API endpoint.
	 */
	const ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';

	/**
	 * Max URLs per run.
	 */
	const MAX_URLS = 10;

	/**
	 * Score below which a mobile result becomes a finding.
	 */
	const POOR_SCORE = 50;

	/**
	 * Table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_labs_psi';
	}

	/**
	 * Why a test cannot run right now ('' when it can).
	 *
	 * @param Feature $feature Feature.
	 * @return string Code: disabled|external_disabled|local|''.
	 */
	public static function blocked( $feature ) {
		if ( ! $feature->setting( 'psi_enabled', false ) ) {
			return 'disabled';
		}
		if ( ! Settings::get( 'external_checks' ) ) {
			return 'external_disabled';
		}
		if ( Http::is_local() && ! apply_filters( 'helix_labs_allow_local_psi', false ) ) {
			return 'local';
		}
		return '';
	}

	/**
	 * Clean a list of URLs: same host as this site only, max MAX_URLS, deduplicated.
	 *
	 * @param array $urls Raw URLs or paths.
	 * @return string[]
	 */
	public static function clean_urls( $urls ) {
		$out = array();
		foreach ( (array) $urls as $u ) {
			$u = trim( (string) $u );
			if ( '' === $u ) {
				continue;
			}
			if ( '/' === $u[0] ) {
				$u = home_url( $u );
			}
			$u = esc_url_raw( $u, array( 'http', 'https' ) );
			if ( '' === $u || ! Http::is_own_host( $u ) ) {
				continue;
			}
			$out[ $u ] = true;
			if ( count( $out ) >= self::MAX_URLS ) {
				break;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Start a background run.
	 *
	 * @param Feature $feature  Feature.
	 * @param array   $urls     URLs (empty = saved list, else the home page).
	 * @param string  $strategy mobile|desktop|both ('' = setting).
	 * @param string  $trigger  manual|schedule.
	 * @return string|\WP_Error Job id.
	 */
	public static function start( $feature, array $urls, $strategy, $trigger ) {
		$why = self::blocked( $feature );
		if ( '' !== $why ) {
			return new \WP_Error( 'helix_labs_psi_' . $why, self::blocked_message( $why ), array( 'status' => 409 ) );
		}
		$urls = self::clean_urls( $urls ? $urls : (array) $feature->setting( 'psi_urls', array() ) );
		if ( ! $urls ) {
			$urls = array( home_url( '/' ) );
		}
		$strategy   = in_array( $strategy, array( 'mobile', 'desktop', 'both' ), true ) ? $strategy : (string) $feature->setting( 'psi_strategy', 'both' );
		$strategies = 'both' === $strategy ? array( 'mobile', 'desktop' ) : array( 'mobile' === $strategy ? 'mobile' : 'desktop' );
		$pairs      = array();
		foreach ( $urls as $u ) {
			foreach ( $strategies as $s ) {
				$pairs[] = array( $u, $s );
			}
		}
		return Jobs::start(
			self::JOB,
			array(
				'pairs'   => $pairs,
				'trigger' => 'schedule' === $trigger ? 'schedule' : 'manual',
				'keep'    => max( 20, (int) $feature->setting( 'psi_keep', 200 ) ),
			)
		);
	}

	/**
	 * Plain-English reason.
	 *
	 * @param string $why Code.
	 * @return string
	 */
	public static function blocked_message( $why ) {
		$map = array(
			'disabled'          => __( 'Speed tests are off. Turn them on in Speed tests › Settings first.', 'helix' ),
			'external_disabled' => __( 'External checks are off in Helix settings, so Helix will not contact Google.', 'helix' ),
			'local'             => __( 'This looks like a local site. Google cannot reach it, so speed tests only work on a public site.', 'helix' ),
		);
		return isset( $map[ $why ] ) ? $map[ $why ] : __( 'Speed tests cannot run right now.', 'helix' );
	}

	/**
	 * Job handler: one PSI request per tick.
	 *
	 * One Google request can take up to ~70 s, longer than the Jobs lock of a UI tick (~38 s). A
	 * per-job "busy" transient and a "done up to" marker make sure an overlapping tick never sends
	 * the same request twice (each one costs quota).
	 *
	 * @param mixed $cursor   Index.
	 * @param array $args     Args.
	 * @param float $deadline Deadline.
	 * @param array $job      Job row (id).
	 * @return array
	 */
	public static function handle( $cursor, array $args, $deadline, $job = array() ) {
		$pairs  = isset( $args['pairs'] ) ? (array) $args['pairs'] : array();
		$total  = count( $pairs );
		$job_id = is_array( $job ) && isset( $job['id'] ) ? (string) $job['id'] : 'none';
		$busy   = 'helix_labs_psi_busy_' . md5( $job_id );
		$mark   = 'helix_labs_psi_mark_' . md5( $job_id );
		$i      = max( (int) $cursor, (int) get_transient( $mark ) );
		$msg    = '';
		if ( $i < $total && get_transient( $busy ) ) {
			return array(
				'cursor'   => $i,
				'done'     => false,
				'progress' => $i,
				'total'    => $total,
				'message'  => __( 'Waiting for Google to finish the current test…', 'helix' ),
			);
		}
		while ( $i < $total ) {
			list( $url, $strategy ) = array_values( (array) $pairs[ $i ] ) + array( '', 'mobile' );
			set_transient( $busy, 1, 120 );
			$row = self::run_one( (string) $url, (string) $strategy, isset( $args['trigger'] ) ? (string) $args['trigger'] : 'manual' );
			++$i;
			set_transient( $mark, $i, DAY_IN_SECONDS );
			delete_transient( $busy );
			$msg = sprintf( /* translators: 1: strategy, 2: URL */ __( 'Tested %2$s (%1$s)', 'helix' ), $strategy, $url );
			if ( 'ok' !== $row['status'] ) {
				$msg = $row['error'];
				if ( 'quota' === $row['status'] ) {
					$i = $total; // No point continuing until the quota resets.
				}
			}
			if ( microtime( true ) + 25 >= $deadline ) {
				break; // One request already used most of this tick.
			}
		}
		$finished = $i >= $total;
		if ( $finished ) {
			delete_transient( $mark );
			self::prune( isset( $args['keep'] ) ? (int) $args['keep'] : 200 );
			Events::emit( 'labs.psi_completed', 'info', __( 'Speed tests finished', 'helix' ), array( 'tests' => $total ) );
		}
		return array(
			'cursor'   => $i,
			'done'     => $finished,
			'progress' => min( $i, $total ),
			'total'    => $total,
			'message'  => $finished ? __( 'Speed tests finished.', 'helix' ) : $msg,
			'result'   => $finished ? array( 'tests' => $total ) : null,
		);
	}

	/**
	 * Run one test and store it.
	 *
	 * @param string $url      URL.
	 * @param string $strategy mobile|desktop.
	 * @param string $trigger  Trigger.
	 * @return array Stored row (shaped).
	 */
	public static function run_one( $url, $strategy, $trigger ) {
		$strategy = 'desktop' === $strategy ? 'desktop' : 'mobile';
		$res      = self::request( $url, $strategy );
		if ( isset( $res['error'] ) ) {
			$parsed = array(
				'status' => $res['status'],
				'error'  => $res['error'],
			);
		} else {
			$parsed           = self::parse( $res['json'] );
			$parsed['status'] = 'ok';
			$parsed['error']  = '';
		}
		$id = self::insert( $url, $strategy, $parsed, $trigger );
		if ( 'ok' === $parsed['status'] && 'mobile' === $strategy && null !== $parsed['perf'] && $parsed['perf'] < self::POOR_SCORE ) {
			Notifications::add(
				array(
					'type'     => 'labs.psi_poor',
					'severity' => 'medium',
					/* translators: 1: score, 2: URL */
					'title'    => sprintf( __( 'Mobile speed score %1$d for %2$s', 'helix' ), (int) $parsed['perf'], wp_parse_url( $url, PHP_URL_PATH ) ? wp_parse_url( $url, PHP_URL_PATH ) : '/' ),
					'body'     => __( 'Google PageSpeed Insights rates this page as slow on phones. Open Speed tests to see what to fix first.', 'helix' ),
					'link'     => admin_url( 'admin.php?page=helix&p=/speed-tests' ),
					'dedupe'   => 'labs-psi-poor-' . md5( $url ),
				)
			);
		}
		$row = self::get( $id );
		return $row ? $row : array_merge( $parsed, array( 'id' => 0 ) );
	}

	/**
	 * Call the API. The key is sent as a query arg (Google's documented method) and never logged.
	 *
	 * @param string $url      URL.
	 * @param string $strategy Strategy.
	 * @return array { json } or { status, error }.
	 */
	public static function request( $url, $strategy ) {
		if ( ! Settings::get( 'external_checks' ) ) {
			return array(
				'status' => 'error',
				'error'  => self::blocked_message( 'external_disabled' ),
			);
		}
		$key   = Secret::get();
		$query = 'url=' . rawurlencode( $url ) . '&strategy=' . $strategy . '&category=performance&category=accessibility&category=best-practices&category=seo&locale=' . rawurlencode( str_replace( '_', '-', get_locale() ) );
		if ( '' !== $key ) {
			$query .= '&key=' . rawurlencode( $key );
		}
		@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		// Direct call (not Http::external) because the response is often larger than its 2 MB cap;
		// the same global "external_checks" switch is honoured above.
		$response = wp_remote_get(
			self::ENDPOINT . '?' . $query,
			array(
				'timeout'             => 70,
				'redirection'         => 0,
				'limit_response_size' => 12 * MB_IN_BYTES,
				'user-agent'          => 'Helix/' . ( defined( 'HELIX_VERSION' ) ? HELIX_VERSION : '2' ) . '; ' . home_url( '/' ),
				'reject_unsafe_urls'  => true,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'status' => 'error',
				'error'  => self::redact( sprintf( /* translators: %s: error */ __( 'Could not reach Google PageSpeed Insights: %s', 'helix' ), $response->get_error_message() ), $key ),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $json ) ) {
			$api_msg = is_array( $json ) && isset( $json['error']['message'] ) ? (string) $json['error']['message'] : '';
			if ( 429 === $code ) {
				return array(
					'status' => 'quota',
					'error'  => '' !== $key
						? __( 'Your PageSpeed Insights API key has used up its quota for now. Try again later.', 'helix' )
						: __( 'Google limits tests without an API key. Add your own free API key in Settings, or try again later.', 'helix' ),
				);
			}
			if ( 400 === $code && false !== stripos( $api_msg, 'key' ) ) {
				return array(
					'status' => 'error',
					'error'  => __( 'Google rejected the API key. Check it in Settings, or remove it to use the free shared quota.', 'helix' ),
				);
			}
			return array(
				'status' => 'error',
				'error'  => self::redact(
					'' !== $api_msg
						? sprintf( /* translators: 1: HTTP code, 2: message from Google */ __( 'Google could not test the page (HTTP %1$d): %2$s', 'helix' ), $code, $api_msg )
						: sprintf( /* translators: %d: HTTP code */ __( 'Google could not test the page (HTTP %d).', 'helix' ), $code ),
					$key
				),
			);
		}
		return array( 'json' => $json );
	}

	/**
	 * Remove the key from any text and clip it.
	 *
	 * @param string $text Text.
	 * @param string $key  Key.
	 * @return string
	 */
	public static function redact( $text, $key ) {
		$text = (string) $text;
		if ( '' !== (string) $key ) {
			$text = str_replace( $key, '[key]', $text );
		}
		$text = preg_replace( '/([?&]key=)[^&\s]+/', '$1[key]', $text );
		return function_exists( 'mb_substr' ) ? mb_substr( wp_strip_all_tags( $text ), 0, 250 ) : substr( wp_strip_all_tags( $text ), 0, 250 );
	}

	/**
	 * Parse a PSI v5 response (pure: no WordPress calls besides Advice text).
	 *
	 * @param array $json Decoded response.
	 * @return array perf,a11y,best,seo,lcp_ms,fcp_ms,tbt_ms,si_ms,cls_x1000,field,opportunities,lighthouse.
	 */
	public static function parse( array $json ) {
		$lh     = isset( $json['lighthouseResult'] ) && is_array( $json['lighthouseResult'] ) ? $json['lighthouseResult'] : array();
		$cats   = isset( $lh['categories'] ) && is_array( $lh['categories'] ) ? $lh['categories'] : array();
		$audits = isset( $lh['audits'] ) && is_array( $lh['audits'] ) ? $lh['audits'] : array();
		$score  = static function ( $id ) use ( $cats ) {
			if ( ! isset( $cats[ $id ]['score'] ) || ! is_numeric( $cats[ $id ]['score'] ) ) {
				return null;
			}
			return (int) round( (float) $cats[ $id ]['score'] * 100 );
		};
		$num    = static function ( $id ) use ( $audits ) {
			if ( ! isset( $audits[ $id ]['numericValue'] ) || ! is_numeric( $audits[ $id ]['numericValue'] ) ) {
				return null;
			}
			return (float) $audits[ $id ]['numericValue'];
		};
		$ms     = static function ( $v ) {
			return null === $v ? null : (int) round( max( 0, $v ) );
		};
		$cls    = $num( 'cumulative-layout-shift' );
		return array(
			'perf'          => $score( 'performance' ),
			'a11y'          => $score( 'accessibility' ),
			'best'          => $score( 'best-practices' ),
			'seo'           => $score( 'seo' ),
			'lcp_ms'        => $ms( $num( 'largest-contentful-paint' ) ),
			'fcp_ms'        => $ms( $num( 'first-contentful-paint' ) ),
			'tbt_ms'        => $ms( $num( 'total-blocking-time' ) ),
			'si_ms'         => $ms( $num( 'speed-index' ) ),
			'cls_x1000'     => null === $cls ? null : (int) round( max( 0, $cls ) * 1000 ),
			'field'         => self::parse_field( $json ),
			'opportunities' => self::parse_opportunities( $audits ),
			'lighthouse'    => isset( $lh['lighthouseVersion'] ) ? substr( (string) $lh['lighthouseVersion'], 0, 20 ) : '',
		);
	}

	/**
	 * CrUX field data: the URL's own data, else the whole origin's.
	 *
	 * @param array $json Response.
	 * @return array|null { scope: url|origin, overall, metrics{ key: { p75, category } } }.
	 */
	public static function parse_field( array $json ) {
		$map = array(
			'LARGEST_CONTENTFUL_PAINT_MS'    => 'lcp',
			'CUMULATIVE_LAYOUT_SHIFT_SCORE'  => 'cls',
			'INTERACTION_TO_NEXT_PAINT'      => 'inp',
			'FIRST_CONTENTFUL_PAINT_MS'      => 'fcp',
			'EXPERIMENTAL_TIME_TO_FIRST_BYTE' => 'ttfb',
		);
		foreach ( array(
			'loadingExperience' => 'url',
			'originLoadingExperience' => 'origin',
		) as $key => $scope ) {
			if ( empty( $json[ $key ]['metrics'] ) || ! is_array( $json[ $key ]['metrics'] ) ) {
				continue;
			}
			if ( 'url' === $scope && ! empty( $json[ $key ]['origin_fallback'] ) ) {
				$scope = 'origin';
			}
			$metrics = array();
			foreach ( $map as $src => $dst ) {
				if ( ! isset( $json[ $key ]['metrics'][ $src ]['percentile'] ) ) {
					continue;
				}
				$p = (float) $json[ $key ]['metrics'][ $src ]['percentile'];
				if ( 'cls' === $dst ) {
					$p = $p / 100; // CrUX reports CLS × 100.
				}
				$metrics[ $dst ] = array(
					'p75'      => 'cls' === $dst ? round( $p, 3 ) : (int) round( $p ),
					'category' => isset( $json[ $key ]['metrics'][ $src ]['category'] ) ? sanitize_key( $json[ $key ]['metrics'][ $src ]['category'] ) : '',
				);
			}
			if ( ! $metrics ) {
				continue;
			}
			return array(
				'scope'   => $scope,
				'overall' => isset( $json[ $key ]['overall_category'] ) ? sanitize_key( $json[ $key ]['overall_category'] ) : '',
				'metrics' => $metrics,
			);
		}
		return null;
	}

	/**
	 * Failing opportunities / insights, biggest estimated saving first (max 12).
	 *
	 * @param array $audits Audits.
	 * @return array[] { id, title, saving_ms, saving_bytes, display, score, advice }.
	 */
	public static function parse_opportunities( array $audits ) {
		$out = array();
		foreach ( $audits as $id => $a ) {
			if ( ! is_array( $a ) || ! isset( $a['score'] ) || ! is_numeric( $a['score'] ) || (float) $a['score'] >= 0.9 ) {
				continue;
			}
			$mode = isset( $a['scoreDisplayMode'] ) ? (string) $a['scoreDisplayMode'] : '';
			if ( in_array( $mode, array( 'notApplicable', 'manual', 'informative', 'error' ), true ) && empty( $a['metricSavings'] ) ) {
				continue;
			}
			$type       = isset( $a['details']['type'] ) ? (string) $a['details']['type'] : '';
			$saving_ms  = isset( $a['details']['overallSavingsMs'] ) ? (float) $a['details']['overallSavingsMs'] : 0.0;
			$has_metric = false;
			if ( isset( $a['metricSavings'] ) && is_array( $a['metricSavings'] ) ) {
				foreach ( array( 'LCP', 'FCP', 'TBT' ) as $m ) {
					if ( isset( $a['metricSavings'][ $m ] ) && is_numeric( $a['metricSavings'][ $m ] ) ) {
						$has_metric = true;
						$saving_ms  = max( $saving_ms, (float) $a['metricSavings'][ $m ] );
					}
				}
				if ( isset( $a['metricSavings']['CLS'] ) && (float) $a['metricSavings']['CLS'] > 0 ) {
					$has_metric = true;
				}
			}
			if ( 'opportunity' !== $type && ! $has_metric && ! Advice::known( (string) $id ) ) {
				continue;
			}
			$id    = sanitize_key( (string) $id );
			$out[] = array(
				'id'           => $id,
				'title'        => isset( $a['title'] ) ? wp_strip_all_tags( (string) $a['title'] ) : $id,
				'saving_ms'    => (int) round( $saving_ms ),
				'saving_bytes' => isset( $a['details']['overallSavingsBytes'] ) ? (int) $a['details']['overallSavingsBytes'] : 0,
				'display'      => isset( $a['displayValue'] ) ? wp_strip_all_tags( (string) $a['displayValue'] ) : '',
				'score'        => round( (float) $a['score'], 2 ),
				'advice'       => Advice::get( $id ),
			);
		}
		usort(
			$out,
			static function ( $a, $b ) {
				if ( $a['saving_ms'] === $b['saving_ms'] ) {
					return $a['score'] <=> $b['score'];
				}
				return $b['saving_ms'] <=> $a['saving_ms'];
			}
		);
		return array_slice( $out, 0, 12 );
	}

	/**
	 * Insert.
	 *
	 * @param string $url      URL.
	 * @param string $strategy Strategy.
	 * @param array  $p        Parsed result + status/error.
	 * @param string $trigger  Trigger.
	 * @return int
	 */
	private static function insert( $url, $strategy, array $p, $trigger ) {
		global $wpdb;
		$row = array(
			'url'           => $url,
			'url_hash'      => md5( $url ),
			'strategy'      => $strategy,
			'status'        => substr( sanitize_key( $p['status'] ), 0, 10 ),
			'error'         => isset( $p['error'] ) ? substr( (string) $p['error'], 0, 255 ) : '',
			'trigger_src'   => substr( sanitize_key( $trigger ), 0, 20 ),
			'created_at'    => current_time( 'mysql', true ),
			'lighthouse'    => isset( $p['lighthouse'] ) ? (string) $p['lighthouse'] : '',
			'field'         => isset( $p['field'] ) && $p['field'] ? wp_json_encode( $p['field'] ) : null,
			'opportunities' => ! empty( $p['opportunities'] ) ? wp_json_encode( $p['opportunities'] ) : null,
		);
		foreach ( array( 'perf', 'a11y', 'best', 'seo', 'lcp_ms', 'fcp_ms', 'tbt_ms', 'si_ms', 'cls_x1000' ) as $k ) {
			if ( isset( $p[ $k ] ) && null !== $p[ $k ] ) {
				$row[ $k ] = (int) $p[ $k ];
			}
		}
		$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->insert_id;
	}

	/**
	 * Keep the newest N rows.
	 *
	 * @param int $keep Keep.
	 * @return void
	 */
	public static function prune( $keep ) {
		global $wpdb;
		$t   = self::table();
		$cut = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} ORDER BY id DESC LIMIT 1 OFFSET %d", max( 20, (int) $keep ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( $cut ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE id <= %d", (int) $cut ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Whether the table exists.
	 *
	 * @return bool
	 */
	public static function ready() {
		global $wpdb;
		$t = self::table();
		return $t === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * One row.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return $row ? self::shape( $row ) : null;
	}

	/**
	 * Latest successful result per URL + strategy.
	 *
	 * @return array[]
	 */
	public static function latest() {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$t    = self::table();
		$rows = $wpdb->get_results( "SELECT p.* FROM {$t} p INNER JOIN ( SELECT MAX(id) AS id FROM {$t} WHERE status = 'ok' GROUP BY url_hash, strategy ) m ON m.id = p.id ORDER BY p.url ASC, p.strategy DESC LIMIT 100", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_map( array( __CLASS__, 'shape' ), (array) $rows );
	}

	/**
	 * History (oldest first) for a URL + strategy, or every recent row.
	 *
	 * @param string $url      URL ('' = all).
	 * @param string $strategy Strategy ('' = all).
	 * @param int    $limit    Limit.
	 * @return array[]
	 */
	public static function history( $url, $strategy, $limit = 60 ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$t     = self::table();
		$where = array( '1=1' );
		$vals  = array();
		if ( '' !== $url ) {
			$where[] = 'url_hash = %s';
			$vals[]  = md5( $url );
		}
		if ( '' !== $strategy ) {
			$where[] = 'strategy = %s';
			$vals[]  = $strategy;
		}
		$vals[] = max( 1, min( 500, (int) $limit ) );
		$sql    = "SELECT * FROM {$t} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d';
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, $vals ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return array_reverse( array_map( array( __CLASS__, 'shape' ), (array) $rows ) );
	}

	/**
	 * Delete rows.
	 *
	 * @param int[] $ids Ids.
	 * @return int
	 */
	public static function delete( array $ids ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return 0;
		}
		$t = self::table();
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Shape for REST.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function shape( array $r ) {
		$int = static function ( $v ) {
			return null === $v || '' === $v ? null : (int) $v;
		};
		$field = $r['field'] ? json_decode( (string) $r['field'], true ) : null;
		$opps  = $r['opportunities'] ? json_decode( (string) $r['opportunities'], true ) : array();
		return array(
			'id'            => (int) $r['id'],
			'url'           => (string) $r['url'],
			'path'          => self::path( (string) $r['url'] ),
			'strategy'      => (string) $r['strategy'],
			'status'        => (string) $r['status'],
			'error'         => (string) $r['error'],
			'scores'        => array(
				'performance'    => $int( $r['perf'] ),
				'accessibility'  => $int( $r['a11y'] ),
				'best_practices' => $int( $r['best'] ),
				'seo'            => $int( $r['seo'] ),
			),
			'lab'           => array(
				'lcp_ms' => $int( $r['lcp_ms'] ),
				'fcp_ms' => $int( $r['fcp_ms'] ),
				'tbt_ms' => $int( $r['tbt_ms'] ),
				'si_ms'  => $int( $r['si_ms'] ),
				'cls'    => null === $int( $r['cls_x1000'] ) ? null : round( (int) $r['cls_x1000'] / 1000, 3 ),
			),
			'field'         => is_array( $field ) ? $field : null,
			'opportunities' => is_array( $opps ) ? $opps : array(),
			'lighthouse'    => (string) $r['lighthouse'],
			'trigger'       => (string) $r['trigger_src'],
			'created_at'    => mysql2date( 'c', $r['created_at'] . '+00:00', false ),
		);
	}

	/**
	 * Path for display.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function path( $url ) {
		$p = (string) wp_parse_url( $url, PHP_URL_PATH );
		$q = (string) wp_parse_url( $url, PHP_URL_QUERY );
		return ( '' === $p ? '/' : $p ) . ( '' !== $q ? '?' . $q : '' );
	}
}
