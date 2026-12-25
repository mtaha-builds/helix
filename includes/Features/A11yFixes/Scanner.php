<?php
/**
 * Background job: inventory of images without alt text (media library + published content)
 * and a report of duplicate ids / empty headings in content. Read-only.
 *
 * @package Helix
 */

namespace Helix\Features\A11yFixes;

use Helix\Core\Events;
use Helix\Core\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Job handler for Jobs::register( 'a11y_fix_scan' ).
 */
final class Scanner {

	/**
	 * Job type.
	 */
	const JOB = 'a11y_fix_scan';

	/**
	 * State option.
	 */
	const STATE = 'helix_a11y_fix_state';

	/**
	 * Batch sizes.
	 */
	const MEDIA_BATCH   = 200;
	const CONTENT_BATCH = 40;

	/**
	 * Hard cap on content rows stored per run (very large sites).
	 */
	const MAX_CONTENT_IMAGES = 5000;

	/**
	 * Start (or join) a run.
	 *
	 * @return string|\WP_Error
	 */
	public static function start() {
		if ( ! Repository::ready() ) {
			\Helix\Features\FeatureRegistry::maybe_install( true );
		}
		return Jobs::start( self::JOB, array(), true );
	}

	/**
	 * Stored state.
	 *
	 * @return array
	 */
	public static function state() {
		$s = get_option( self::STATE, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Running job, if any (public status shape).
	 *
	 * @return array|null
	 */
	public static function active_job() {
		$s = self::state();
		if ( empty( $s['job'] ) ) {
			return null;
		}
		$job = Jobs::status( $s['job'] );
		return $job && in_array( $job['status'], array( 'queued', 'running' ), true ) ? $job : null;
	}

	/**
	 * Post types scanned (public, with an editor).
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'names' ) as $type ) {
			if ( 'attachment' !== $type && post_type_supports( $type, 'editor' ) ) {
				$types[] = $type;
			}
		}
		return (array) apply_filters( 'helix_a11y_fix_post_types', $types );
	}

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Cursor.
	 * @param array $args     Args.
	 * @param float $deadline Deadline (microtime).
	 * @param array $row      Job row.
	 * @return array
	 */
	public static function handle( $cursor, array $args, $deadline, $row = array() ) {
		$c = is_array( $cursor ) ? $cursor : self::init( $row );

		while ( microtime( true ) < $deadline && 'done' !== $c['phase'] ) {
			if ( 'media' === $c['phase'] ) {
				self::media_batch( $c );
			} elseif ( 'content' === $c['phase'] ) {
				self::content_batch( $c );
			} elseif ( 'cleanup' === $c['phase'] ) {
				Repository::prune( $c['started'] );
				$c['phase'] = 'done';
			}
		}

		$total    = max( 1, $c['media_total'] + $c['content_total'] );
		$progress = min( $total, $c['media_done'] + $c['content_done'] );

		if ( 'done' !== $c['phase'] ) {
			return array(
				'cursor'   => $c,
				'done'     => false,
				'progress' => $progress,
				'total'    => $total,
				'message'  => 'media' === $c['phase']
					? sprintf( /* translators: 1: done, 2: total */ __( 'Checking the media library: %1$d of %2$d images', 'helix' ), $c['media_done'], $c['media_total'] )
					: sprintf( /* translators: 1: done, 2: total */ __( 'Reading published content: %1$d of %2$d items', 'helix' ), $c['content_done'], $c['content_total'] ),
			);
		}

		$counts = Repository::image_counts();
		$markup = Repository::markup_counts();
		$state  = self::state();
		$state  = array_merge(
			$state,
			array(
				'last_run_started'  => $c['started'],
				'last_run_finished' => Repository::now(),
				'media_checked'     => $c['media_done'],
				'content_checked'   => $c['content_done'],
				'capped'            => ! empty( $c['capped'] ),
				'job'               => '',
			)
		);
		update_option( self::STATE, $state, false );
		Events::emit(
			'a11y_fix.scan_completed',
			$counts['open'] ? 'low' : 'info',
			sprintf( /* translators: %d: images */ _n( 'Alt text check finished: %d image needs alt text.', 'Alt text check finished: %d images need alt text.', $counts['open'], 'helix' ), $counts['open'] ),
			array(
				'images' => $counts,
				'markup' => $markup,
			)
		);
		return array(
			'cursor'   => $c,
			'done'     => true,
			'progress' => $total,
			'total'    => $total,
			'message'  => sprintf( /* translators: %d: images */ _n( '%d image needs alt text.', '%d images need alt text.', $counts['open'], 'helix' ), $counts['open'] ),
			'result'   => array(
				'images' => $counts,
				'markup' => $markup,
			),
		);
	}

	/**
	 * Initial cursor.
	 *
	 * @param array $row Job row.
	 * @return array
	 */
	private static function init( $row ) {
		global $wpdb;
		$types = self::post_types();
		$ph    = $types ? implode( ',', array_fill( 0, count( $types ), '%s' ) ) : "''";
		$state = self::state();
		if ( ! empty( $row['id'] ) ) {
			$state['job'] = (string) $row['id'];
			update_option( self::STATE, $state, false );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$media = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_mime_type LIKE 'image/%'" );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$posts = $types ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$ph})", $types ) ) : 0;
		return array(
			'phase'         => 'media',
			'started'       => Repository::now(),
			'last_id'       => 0,
			'media_total'   => $media,
			'media_done'    => 0,
			'content_total' => $posts,
			'content_done'  => 0,
			'content_rows'  => 0,
			'types'         => $types,
		);
	}

	/**
	 * One batch of media-library images.
	 *
	 * @param array $c Cursor (by reference).
	 * @return void
	 */
	private static function media_batch( array &$c ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_excerpt, p.post_content, p.post_parent, m.meta_value AS alt, f.meta_value AS file
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attachment_image_alt'
				LEFT JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file'
				WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE 'image/%%' AND p.ID > %d
				ORDER BY p.ID ASC LIMIT %d",
				(int) $c['last_id'],
				self::MEDIA_BATCH
			),
			ARRAY_A
		);
		if ( ! $rows ) {
			$c['phase']   = 'content';
			$c['last_id'] = 0;
			return;
		}
		$now = Repository::now();
		foreach ( $rows as $r ) {
			$c['last_id'] = (int) $r['ID'];
			++$c['media_done'];
			if ( '' !== trim( (string) $r['alt'] ) ) {
				continue;
			}
			$parent = (int) $r['post_parent'] ? get_post( (int) $r['post_parent'] ) : null;
			Repository::upsert_image(
				array(
					'hash'          => md5( 'media|' . $r['ID'] ),
					'source'        => 'media',
					'attachment_id' => (int) $r['ID'],
					'post_id'       => $parent ? (int) $parent->ID : 0,
					'src'           => (string) wp_get_attachment_url( (int) $r['ID'] ),
					'file'          => (string) $r['file'],
					'status'        => 'missing',
					'context'       => array(
						'title'       => (string) $r['post_title'],
						'caption'     => (string) $r['post_excerpt'],
						'description' => wp_strip_all_tags( (string) $r['post_content'] ),
						'post_title'  => $parent ? (string) $parent->post_title : '',
					),
				),
				$now
			);
		}
	}

	/**
	 * One batch of published content.
	 *
	 * @param array $c Cursor (by reference).
	 * @return void
	 */
	private static function content_batch( array &$c ) {
		global $wpdb;
		$types = $c['types'];
		if ( ! $types ) {
			$c['phase'] = 'cleanup';
			return;
		}
		$ph   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$args = array_merge( $types, array( (int) $c['last_id'], self::CONTENT_BATCH ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_content, post_type FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ({$ph}) AND ID > %d ORDER BY ID ASC LIMIT %d", $args ), ARRAY_A );
		if ( ! $rows ) {
			$c['phase'] = 'cleanup';
			return;
		}
		$now = Repository::now();
		foreach ( $rows as $r ) {
			$c['last_id'] = (int) $r['ID'];
			++$c['content_done'];
			$html = (string) $r['post_content'];
			Repository::replace_markup( (int) $r['ID'], AltSuggest::markup_problems( $html ), $now );
			if ( $c['content_rows'] >= self::MAX_CONTENT_IMAGES ) {
				$c['capped'] = true;
				continue;
			}
			$builder = 'builder' === get_post_meta( (int) $r['ID'], '_elementor_edit_mode', true );
			$seen    = array();
			foreach ( AltSuggest::images_in_html( $html ) as $img ) {
				if ( $img['decorative'] || ( null !== $img['alt'] && '' !== trim( $img['alt'] ) ) ) {
					continue;
				}
				$nth                 = isset( $seen[ $img['src'] ] ) ? $seen[ $img['src'] ] + 1 : 0;
				$seen[ $img['src'] ] = $nth;
				$near                = AltSuggest::context_in_html( $html, $img['offset'] );
				$library_alt         = $img['attachment_id'] ? (string) get_post_meta( $img['attachment_id'], '_wp_attachment_image_alt', true ) : '';
				$caption             = $img['attachment_id'] ? (string) wp_get_attachment_caption( $img['attachment_id'] ) : '';
				Repository::upsert_image(
					array(
						'hash'          => md5( 'content|' . $r['ID'] . '|' . $img['src'] . '|' . $nth ),
						'source'        => 'content',
						'attachment_id' => $img['attachment_id'],
						'post_id'       => (int) $r['ID'],
						'src'           => $img['src'],
						'file'          => basename( (string) wp_parse_url( $img['src'], PHP_URL_PATH ) ),
						'status'        => null === $img['alt'] ? 'missing' : 'empty',
						'context'       => array(
							'nth'         => $nth,
							'tag_hash'    => md5( $img['tag'] ),
							'figcaption'  => $near['figcaption'],
							'heading'     => $near['heading'],
							'caption'     => $caption,
							'library_alt' => $library_alt,
							'post_title'  => (string) $r['post_title'],
							'builder'     => $builder ? 'elementor' : '',
						),
					),
					$now
				);
				++$c['content_rows'];
			}
		}
	}
}
