<?php
/**
 * Link scan job: collect links, prune, then check in throttled batches.
 *
 * @package Helix
 */

namespace Helix\Features\Links;

use Helix\Core\Events;
use Helix\Core\Jobs;
use Helix\Core\Notifications;
use Helix\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Job handler for Jobs::register( 'links_scan' ).
 */
final class Scanner {

	/**
	 * Job type.
	 */
	const JOB = 'links_scan';

	/**
	 * Run state option (not autoloaded).
	 */
	const STATE = 'helix_links_state';

	/**
	 * Posts per extraction batch.
	 */
	const BATCH = 40;

	/**
	 * Minimum seconds between requests to one host.
	 */
	const HOST_GAP = 1.0;

	/**
	 * Feature settings with defaults.
	 *
	 * @return array
	 */
	public static function settings() {
		return Settings::feature(
			'links',
			array(
				'enabled'        => true,
				'check_external' => true,
				'weekly_recheck' => false,
				'max_per_run'    => 500,
				'timeout'        => 10,
			)
		);
	}

	/**
	 * Start (or join) a run.
	 *
	 * @param string $mode    full|check.
	 * @param string $trigger manual|schedule|recheck.
	 * @return string|\WP_Error Job id.
	 */
	public static function start( $mode = 'full', $trigger = 'manual' ) {
		if ( ! Repository::ready() ) {
			\Helix\Features\FeatureRegistry::maybe_install( true );
		}
		return Jobs::start(
			self::JOB,
			array(
				'mode'    => 'check' === $mode ? 'check' : 'full',
				'trigger' => sanitize_key( $trigger ),
			),
			true
		);
	}

	/**
	 * Stored run state.
	 *
	 * @return array
	 */
	public static function state() {
		$s = get_option( self::STATE, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Cursor.
	 * @param array $args     Args.
	 * @param float $deadline microtime deadline.
	 * @return array
	 */
	public static function handle( $cursor, array $args, $deadline ) {
		$cfg  = self::settings();
		$mode = isset( $args['mode'] ) && 'check' === $args['mode'] ? 'check' : 'full';
		$c    = is_array( $cursor ) ? $cursor : self::init( $mode, $args );

		if ( 'posts' === $c['phase'] ) {
			self::extract_posts( $c, $deadline );
		}
		if ( 'menus' === $c['phase'] && microtime( true ) < $deadline ) {
			$now = gmdate( 'Y-m-d H:i:s' );
			foreach ( Extractor::from_menus() as $menu_id => $links ) {
				Repository::replace_sources( 'menu', $menu_id, $links, $now );
			}
			$c['phase'] = 'widgets';
		}
		if ( 'widgets' === $c['phase'] && microtime( true ) < $deadline ) {
			$now = gmdate( 'Y-m-d H:i:s' );
			foreach ( Extractor::from_widgets() as $w ) {
				Repository::replace_sources( 'widget', $w['id'], $w['links'], $now );
			}
			$c['phase'] = 'prune';
		}
		if ( 'prune' === $c['phase'] && microtime( true ) < $deadline ) {
			Repository::prune( $c['run_start'] );
			$c['phase']       = 'check';
			$c['check_total'] = min( (int) $cfg['max_per_run'], Repository::due_count( $c['before'], Checker::external_allowed() ) );
		}
		if ( 'check' === $c['phase'] ) {
			$finished = self::check_batch( $c, $deadline, $cfg );
			if ( $finished ) {
				return self::finish( $c, $mode, $args );
			}
		}

		return array(
			'cursor'   => $c,
			'done'     => false,
			'progress' => (int) $c['posts_done'] + (int) $c['checked'],
			'total'    => max( 1, (int) $c['posts_total'] + (int) $c['check_total'] ),
			'message'  => self::message( $c ),
		);
	}

	/**
	 * Initial cursor.
	 *
	 * @param string $mode Mode.
	 * @param array  $args Args.
	 * @return array
	 */
	private static function init( $mode, array $args ) {
		global $wpdb;
		$now   = gmdate( 'Y-m-d H:i:s' );
		$total = 0;
		if ( 'full' === $mode ) {
			$types = Extractor::post_types();
			if ( $types ) {
				$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders
				$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in})", $types ) );
			}
		}
		$state = self::state();
		if ( 'full' === $mode ) {
			$state['last_run_started'] = $now;
		}
		// "check" runs pick up rows marked due (NULL) plus rows a capped full run left behind.
		$before                     = 'full' === $mode ? $now : ( ! empty( $state['continue_before'] ) ? (string) $state['continue_before'] : '1970-01-01 00:00:01' );
		$state['last_trigger']      = isset( $args['trigger'] ) ? sanitize_key( $args['trigger'] ) : 'manual';
		$state['running']           = true;
		update_option( self::STATE, $state, false );

		$cfg    = self::settings();
		$max    = max( 1, (int) $cfg['max_per_run'] );
		$counts = Repository::counts();
		return array(
			'phase'       => 'full' === $mode ? 'posts' : 'check',
			'run_start'   => $now,
			// Full runs re-check everything not checked since the run started.
			'before'      => $before,
			'last_id'     => 0,
			'posts_total' => $total,
			'posts_done'  => 0,
			'links_found' => 0,
			'checked'     => 0,
			'check_total' => 'full' === $mode ? min( $max, (int) $counts['total'] ) : min( $max, Repository::due_count( $before, Checker::external_allowed() ) ),
			'new_broken'  => 0,
			'hosts'       => array(),
		);
	}

	/**
	 * Extract links from the next posts.
	 *
	 * @param array $c        Cursor (by ref).
	 * @param float $deadline Deadline.
	 * @return void
	 */
	private static function extract_posts( array &$c, $deadline ) {
		global $wpdb;
		$types = Extractor::post_types();
		if ( ! $types ) {
			$c['phase'] = 'menus';
			return;
		}
		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		while ( microtime( true ) < $deadline - 1 ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( $types, array( (int) $c['last_id'], self::BATCH ) ) ) );
			if ( ! $ids ) {
				$c['phase'] = 'menus';
				return;
			}
			$now = gmdate( 'Y-m-d H:i:s' );
			foreach ( $ids as $id ) {
				$post = get_post( (int) $id );
				if ( $post ) {
					$c['links_found'] += Repository::replace_sources( 'post', $post->ID, Extractor::from_post( $post ), $now );
				}
				$c['last_id'] = (int) $id;
				++$c['posts_done'];
				if ( microtime( true ) >= $deadline - 1 ) {
					break;
				}
			}
			self::flush_runtime();
		}
	}

	/**
	 * Check due URLs until the budget or the per-run cap is reached.
	 *
	 * @param array $c        Cursor (by ref).
	 * @param float $deadline Deadline.
	 * @param array $cfg      Settings.
	 * @return bool Finished.
	 */
	private static function check_batch( array &$c, $deadline, array $cfg ) {
		$max      = max( 1, min( 2000, (int) $cfg['max_per_run'] ) );
		$timeout  = max( 3, min( 20, (int) $cfg['timeout'] ) );
		$external = Checker::external_allowed();

		while ( microtime( true ) < $deadline - 0.5 ) {
			if ( $c['checked'] >= $max ) {
				return true;
			}
			$now  = microtime( true );
			$long = array();
			foreach ( $c['hosts'] as $host => $next ) {
				if ( $next - $now > 3 ) {
					$long[] = (string) $host; // Retry-After or repeated waits: leave for the next run.
				}
			}
			$rows = Repository::due( $c['before'], $external, $long, 40 );
			if ( ! $rows ) {
				return true;
			}
			$did  = false;
			$wait = null;
			foreach ( $rows as $row ) {
				if ( $c['checked'] >= $max || microtime( true ) >= $deadline - 0.5 ) {
					break;
				}
				$host = (string) $row['host'];
				$next = isset( $c['hosts'][ $host ] ) ? (float) $c['hosts'][ $host ] : 0.0;
				if ( $next > microtime( true ) ) {
					$wait = null === $wait ? $next : min( $wait, $next );
					continue;
				}
				// A request may take up to $timeout seconds per hop: stop when it might overrun the budget badly.
				if ( microtime( true ) + min( $timeout, 4 ) > $deadline ) {
					return false;
				}
				$result = Checker::check( (string) $row['url'], $timeout, (int) $row['fail_count'] );
				Repository::save_result( (int) $row['id'], $result, (int) $row['fail_count'] );
				if ( 'broken' === $result['status'] && 'broken' !== $row['status'] ) {
					++$c['new_broken'];
				}
				$c['hosts'][ $host ] = microtime( true ) + ( $result['retry_after'] > 0 ? $result['retry_after'] : self::HOST_GAP );
				++$c['checked'];
				$did = true;
			}
			if ( count( $c['hosts'] ) > 300 ) {
				$c['hosts'] = array_slice( $c['hosts'], -300, null, true );
			}
			if ( ! $did ) {
				$sleep = null === $wait ? 0.2 : max( 0.05, $wait - microtime( true ) );
				if ( microtime( true ) + $sleep >= $deadline - 0.5 ) {
					return false;
				}
				usleep( (int) ( min( 1.0, $sleep ) * 1000000 ) );
			}
		}
		return false;
	}

	/**
	 * Final result, state, event and notification.
	 *
	 * @param array  $c    Cursor.
	 * @param string $mode Mode.
	 * @param array  $args Args.
	 * @return array
	 */
	private static function finish( array $c, $mode, array $args ) {
		$counts = Repository::counts();
		$left   = Repository::due_count( $c['before'], Checker::external_allowed() );
		$state  = self::state();
		$now    = gmdate( 'Y-m-d H:i:s' );
		if ( 'full' === $mode ) {
			$state = array_merge(
				$state,
				array(
					'last_run_finished' => $now,
					'checked_last_run'  => (int) $c['checked'],
					'posts_scanned'     => (int) $c['posts_done'],
					'new_broken'        => (int) $c['new_broken'],
					'continue_before'   => $left > 0 ? (string) $c['run_start'] : '',
				)
			);
		} else {
			$state['last_recheck_finished'] = $now;
			if ( 0 === $left ) {
				$state['continue_before'] = '';
			}
		}
		$state['running']       = false;
		$state['last_mode']     = $mode;
		$state['left_for_next'] = $left;
		update_option( self::STATE, $state, false );

		$title = sprintf(
			/* translators: 1: links checked, 2: broken links */
			__( 'Link check finished: %1$d checked, %2$d broken', 'helix' ),
			(int) $c['checked'],
			(int) $counts['broken']
		);
		Events::emit(
			'links.scan_completed',
			$c['new_broken'] > 0 ? 'medium' : 'info',
			$title,
			array(
				'checked'    => (int) $c['checked'],
				'broken'     => (int) $counts['broken'],
				'new_broken' => (int) $c['new_broken'],
				'left'       => $left,
				'trigger'    => isset( $args['trigger'] ) ? (string) $args['trigger'] : 'manual',
			)
		);
		if ( $c['new_broken'] > 0 ) {
			Notifications::add(
				array(
					'type'     => 'links.broken',
					'severity' => 'medium',
					'title'    => sprintf( /* translators: %d: count */ _n( '%d new broken link found', '%d new broken links found', (int) $c['new_broken'], 'helix' ), (int) $c['new_broken'] ),
					'body'     => __( 'Open Links to see where each one is used.', 'helix' ),
					'link'     => 'admin.php?page=helix#/links?status=broken',
					'dedupe'   => 'links.broken.' . gmdate( 'Y-m-d' ) . '.' . (int) $counts['broken'],
				)
			);
		}

		return array(
			'cursor'   => $c,
			'done'     => true,
			'progress' => (int) $c['posts_done'] + (int) $c['checked'],
			'total'    => max( 1, (int) $c['posts_done'] + (int) $c['checked'] ),
			'message'  => $title,
			'result'   => array(
				'checked'    => (int) $c['checked'],
				'posts'      => (int) $c['posts_done'],
				'links'      => (int) $counts['total'],
				'broken'     => (int) $counts['broken'],
				'new_broken' => (int) $c['new_broken'],
				'left'       => $left,
			),
		);
	}

	/**
	 * Free the runtime object cache between batches (memory on large sites).
	 *
	 * @return void
	 */
	private static function flush_runtime() {
		if ( function_exists( 'wp_cache_supports' ) && function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * Progress message.
	 *
	 * @param array $c Cursor.
	 * @return string
	 */
	private static function message( array $c ) {
		if ( in_array( $c['phase'], array( 'posts', 'menus', 'widgets', 'prune' ), true ) ) {
			/* translators: 1: posts done, 2: posts total */
			return sprintf( __( 'Collecting links: %1$d of %2$d posts', 'helix' ), (int) $c['posts_done'], (int) $c['posts_total'] );
		}
		/* translators: 1: links checked, 2: links due */
		return sprintf( __( 'Checking links: %1$d of %2$d', 'helix' ), (int) $c['checked'], (int) $c['check_total'] );
	}
}

