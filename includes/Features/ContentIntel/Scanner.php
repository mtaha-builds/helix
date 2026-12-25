<?php
/**
 * Resumable content scan (Helix\Core\Jobs handler), safe on sites with thousands of posts.
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

defined( 'ABSPATH' ) || exit;

/**
 * Phases: posts (batched by ID, time-boxed) → duplicates (LSH over stored signatures) → cleanup.
 */
final class Scanner {

	/**
	 * Job type.
	 */
	const JOB = 'content_intel_scan';

	/**
	 * Option holding the last finished scan (not autoloaded).
	 */
	const LAST_OPTION = 'helix_content_intel_last';

	/**
	 * Public types that never hold readable content.
	 *
	 * @var string[]
	 */
	const SKIP = array( 'attachment', 'elementor_library', 'e-floating-buttons', 'e-landing-page', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation' );

	/**
	 * Post types that are scanned.
	 *
	 * @param array $settings Feature settings.
	 * @return string[]
	 */
	public static function post_types( array $settings ) {
		$chosen = isset( $settings['post_types'] ) ? array_filter( array_map( 'sanitize_key', (array) $settings['post_types'] ) ) : array();
		$out    = array();
		foreach ( get_post_types( array( 'public' => true ), 'names' ) as $pt ) {
			if ( in_array( $pt, self::SKIP, true ) ) {
				continue;
			}
			if ( $chosen ? in_array( $pt, $chosen, true ) : post_type_supports( $pt, 'editor' ) ) {
				$out[] = $pt;
			}
		}
		return $out;
	}

	/**
	 * Public post types that can be scanned (for the settings form).
	 *
	 * @return array<int,array{type:string,label:string,editor:bool}>
	 */
	public static function available_types() {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt => $obj ) {
			if ( in_array( $pt, self::SKIP, true ) ) {
				continue;
			}
			$out[] = array(
				'type'   => (string) $pt,
				'label'  => (string) $obj->labels->name,
				'editor' => post_type_supports( $pt, 'editor' ),
			);
		}
		return $out;
	}

	/**
	 * Count published posts in scope.
	 *
	 * @param string[] $types Types.
	 * @return int
	 */
	private static function count( array $types ) {
		global $wpdb;
		if ( ! $types ) {
			return 0;
		}
		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in})", $types ) );
	}

	/**
	 * Next batch of IDs.
	 *
	 * @param string[] $types   Types.
	 * @param int      $after   Last processed ID.
	 * @param int      $limit   Limit.
	 * @return int[]
	 */
	private static function next_ids( array $types, $after, $limit ) {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$in}) AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( $types, array( (int) $after, (int) $limit ) ) ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Cursor (null on first pass).
	 * @param array $args     Args.
	 * @param float $deadline microtime deadline.
	 * @return array
	 */
	public static function handle( $cursor, array $args, $deadline ) {
		$settings = Feature::current_settings();
		$types    = self::post_types( $settings );
		if ( ! is_array( $cursor ) ) {
			$cursor = array(
				'phase'   => 'posts',
				'after'   => 0,
				'done'    => 0,
				'total'   => self::count( $types ),
				'started' => gmdate( 'Y-m-d H:i:s', time() - 1 ),
			);
		}
		$total = max( 1, (int) $cursor['total'] );
		// Two extra progress units for the duplicate and cleanup phases.
		$units = $total + 2;

		if ( 'posts' === $cursor['phase'] ) {
			while ( microtime( true ) < $deadline - 1.5 ) {
				$ids = $types ? self::next_ids( $types, (int) $cursor['after'], 20 ) : array();
				if ( ! $ids ) {
					$cursor['phase'] = 'dups';
					break;
				}
				foreach ( $ids as $id ) {
					$post = get_post( $id );
					if ( $post instanceof \WP_Post ) {
						try {
							Repository::save( Analyzer::analyse( $post, $settings ) );
						} catch ( \Throwable $e ) {
							// One unusual post must not stop the scan; it is simply skipped.
							unset( $e );
						}
					}
					$cursor['after'] = $id;
					++$cursor['done'];
					if ( microtime( true ) >= $deadline - 1.5 ) {
						break;
					}
				}
				// Keep memory flat on long passes.
				if ( function_exists( 'wp_cache_flush_runtime' ) ) {
					wp_cache_flush_runtime();
				}
			}
			return array(
				'cursor'   => $cursor,
				'done'     => false,
				'progress' => min( $total, (int) $cursor['done'] ),
				'total'    => $units,
				/* translators: 1: posts analysed, 2: total */
				'message'  => sprintf( __( 'Analysed %1$d of %2$d', 'helix' ), min( $total, (int) $cursor['done'] ), (int) $cursor['total'] ),
			);
		}

		if ( 'dups' === $cursor['phase'] ) {
			$pairs           = self::duplicates();
			$cursor['phase'] = 'cleanup';
			$cursor['pairs'] = $pairs;
			return array(
				'cursor'   => $cursor,
				'done'     => false,
				'progress' => $total + 1,
				'total'    => $units,
				'message'  => __( 'Comparing posts for near-duplicates', 'helix' ),
			);
		}

		Repository::delete_older_than( (string) $cursor['started'] );
		$summary = Repository::summary();
		update_option(
			self::LAST_OPTION,
			array(
				'finished_at' => gmdate( 'c' ),
				'total'       => $summary['total'],
				'avg_score'   => $summary['avg_score'],
			),
			false
		);
		if ( class_exists( '\Helix\Core\Events' ) ) {
			\Helix\Core\Events::emit(
				'content.scan_completed',
				'info',
				/* translators: %d: number of posts */
				sprintf( __( 'Content scan finished: %d posts analysed', 'helix' ), $summary['total'] ),
				array( 'avg_score' => $summary['avg_score'] )
			);
		}
		return array(
			'cursor'   => $cursor,
			'done'     => true,
			'progress' => $units,
			'total'    => $units,
			'message'  => __( 'Content scan complete', 'helix' ),
			'result'   => array(
				'total'      => $summary['total'],
				'avg_score'  => $summary['avg_score'],
				'duplicates' => isset( $cursor['pairs'] ) ? (int) $cursor['pairs'] : 0,
			),
		);
	}

	/**
	 * Near-duplicate and duplicate-title pass over stored rows.
	 *
	 * @return int Near-duplicate pairs found.
	 */
	public static function duplicates() {
		$rows    = Repository::signatures();
		$buckets = array();
		$titles  = array();
		$byid    = array();
		foreach ( $rows as $r ) {
			$id          = (int) $r['post_id'];
			$byid[ $id ] = $r;
			if ( '' !== $r['title_hash'] && md5( '' ) !== $r['title_hash'] ) {
				$titles[ $r['post_type'] . '|' . $r['lang'] . '|' . $r['title_hash'] ][] = $id;
			}
			if ( strlen( $r['minhash'] ) === MinHash::HASHES * 8 ) {
				foreach ( MinHash::bands( $r['minhash'] ) as $band ) {
					$buckets[ $r['lang'] . '|' . $band ][] = $id;
				}
			}
		}

		// Candidate pairs from LSH buckets, confirmed by the signature estimate.
		$best  = array();
		$seen  = array();
		$pairs = 0;
		foreach ( $buckets as $ids ) {
			$n = count( $ids );
			if ( $n < 2 || $n > 200 ) {
				continue; // Huge buckets are shared boilerplate, not duplicates.
			}
			for ( $i = 0; $i < $n; $i++ ) {
				for ( $j = $i + 1; $j < $n; $j++ ) {
					$a   = min( $ids[ $i ], $ids[ $j ] );
					$b   = max( $ids[ $i ], $ids[ $j ] );
					$key = $a . '-' . $b;
					if ( isset( $seen[ $key ] ) ) {
						continue;
					}
					$seen[ $key ] = true;
					$sim          = MinHash::similarity( $byid[ $a ]['minhash'], $byid[ $b ]['minhash'] );
					if ( $sim < 0.8 ) {
						continue;
					}
					++$pairs;
					foreach ( array( array( $a, $b ), array( $b, $a ) ) as $pair ) {
						if ( ! isset( $best[ $pair[0] ] ) || $best[ $pair[0] ][1] < $sim ) {
							$best[ $pair[0] ] = array( $pair[1], $sim );
						}
					}
				}
			}
		}
		foreach ( $best as $id => $match ) {
			Repository::add_flag(
				$id,
				'duplicate',
				array(
					'dup_of'  => $match[0],
					'dup_sim' => (int) round( $match[1] * 100 ),
				)
			);
		}
		foreach ( $titles as $ids ) {
			if ( count( $ids ) > 1 ) {
				foreach ( $ids as $id ) {
					Repository::add_flag( $id, 'dup_title' );
				}
			}
		}
		return $pairs;
	}
}
