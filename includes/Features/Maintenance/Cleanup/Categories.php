<?php
/**
 * Database cleanup categories: counting, previews, batched selection and deletion.
 *
 * @package Helix
 */

namespace Helix\Features\Maintenance\Cleanup;

defined( 'ABSPATH' ) || exit;

/**
 * Every query here is read-only except delete(), which only runs from Cleaner after a backup export.
 *
 * Identifiers ("ids") per category:
 * - posts categories: post ID; comments: comment_ID; meta: meta_id / umeta_id;
 * - term_relationships: "object_id:term_taxonomy_id"; transients: option_name of the timeout row;
 * - as_logs: log_id.
 */
final class Categories {

	/**
	 * Revisions kept per post.
	 */
	const KEEP_REVISIONS = 5;

	/**
	 * Auto-drafts younger than this many days are left alone (an editor may still be open).
	 */
	const AUTO_DRAFT_DAYS = 7;

	/**
	 * Action Scheduler logs older than this many days.
	 */
	const AS_LOG_DAYS = 30;

	/**
	 * Category definitions (labels are translated at call time).
	 *
	 * @return array id => definition
	 */
	public static function all() {
		$keep = self::keep_revisions();
		$defs = array(
			'revisions'       => array(
				'label'       => __( 'Old post revisions', 'helix' ),
				'description' => sprintf(
					/* translators: %d: number of revisions kept per post */
					__( 'Saved copies of earlier versions of posts and pages. The newest %d revisions of every post and all autosaves are kept.', 'helix' ),
					$keep
				),
				'group'       => 'content',
				'risk'        => 'low',
				'code'        => 'maintenance.revisions',
			),
			'auto_drafts'     => array(
				'label'       => __( 'Auto-drafts', 'helix' ),
				'description' => sprintf(
					/* translators: %d: days */
					__( 'Empty drafts WordPress creates when the editor opens. Only auto-drafts older than %d days are included.', 'helix' ),
					self::AUTO_DRAFT_DAYS
				),
				'group'       => 'content',
				'risk'        => 'low',
				'code'        => 'maintenance.auto_drafts',
			),
			'trashed_posts'   => array(
				'label'       => __( 'Trashed posts and pages', 'helix' ),
				'description' => __( 'Items in the trash, with their meta, terms and comments. Media in the trash is excluded so no files are deleted.', 'helix' ),
				'group'       => 'content',
				'risk'        => 'medium',
				'code'        => 'maintenance.trashed_posts',
			),
			'spam_comments'   => array(
				'label'       => __( 'Spam comments', 'helix' ),
				'description' => __( 'Comments marked as spam, with their comment meta.', 'helix' ),
				'group'       => 'comments',
				'risk'        => 'low',
				'code'        => 'maintenance.spam_comments',
			),
			'trashed_comments' => array(
				'label'       => __( 'Trashed comments', 'helix' ),
				'description' => __( 'Comments in the trash, with their comment meta.', 'helix' ),
				'group'       => 'comments',
				'risk'        => 'low',
				'code'        => 'maintenance.trashed_comments',
			),
			'orphan_postmeta' => array(
				'label'       => __( 'Orphaned post meta', 'helix' ),
				'description' => __( 'Post meta rows whose post no longer exists.', 'helix' ),
				'group'       => 'orphans',
				'risk'        => 'low',
				'code'        => 'maintenance.orphan_postmeta',
			),
			'orphan_commentmeta' => array(
				'label'       => __( 'Orphaned comment meta', 'helix' ),
				'description' => __( 'Comment meta rows whose comment no longer exists.', 'helix' ),
				'group'       => 'orphans',
				'risk'        => 'low',
				'code'        => 'maintenance.orphan_commentmeta',
			),
			'orphan_termmeta' => array(
				'label'       => __( 'Orphaned term meta', 'helix' ),
				'description' => __( 'Term meta rows whose category, tag or term no longer exists.', 'helix' ),
				'group'       => 'orphans',
				'risk'        => 'low',
				'code'        => 'maintenance.orphan_termmeta',
			),
			'orphan_term_relationships' => array(
				'label'       => __( 'Orphaned term relationships', 'helix' ),
				'description' => __( 'Links between a term and a post that no longer exists. Only taxonomies registered for post types are checked; link categories and user taxonomies are skipped.', 'helix' ),
				'group'       => 'orphans',
				'risk'        => 'low',
				'code'        => 'maintenance.orphan_term_relationships',
			),
			'orphan_usermeta' => array(
				'label'       => __( 'Orphaned user meta', 'helix' ),
				'description' => __( 'User meta rows whose user account no longer exists.', 'helix' ),
				'group'       => 'orphans',
				'risk'        => 'low',
				'code'        => 'maintenance.orphan_usermeta',
			),
			'expired_transients' => array(
				'label'       => __( 'Expired transients', 'helix' ),
				'description' => wp_using_ext_object_cache()
					? __( 'Expired cached values left in the options table. This site uses a persistent object cache, so live transients are not stored here; these rows are leftovers.', 'helix' )
					: __( 'Cached values in the options table whose expiry time has passed. WordPress recreates them when needed.', 'helix' ),
				'group'       => 'cache',
				'risk'        => 'low',
				'code'        => 'maintenance.expired_transients',
			),
			'oembed_cache'    => array(
				'label'       => __( 'oEmbed cache', 'helix' ),
				'description' => __( 'Cached embed HTML (YouTube, Vimeo and similar) stored as post meta. WordPress fetches it again the next time the post is viewed or edited.', 'helix' ),
				'group'       => 'cache',
				'risk'        => 'low',
				'code'        => 'maintenance.oembed_cache',
			),
		);
		if ( self::has_action_scheduler() ) {
			$defs['as_logs'] = array(
				'label'       => __( 'Action Scheduler logs', 'helix' ),
				'description' => sprintf(
					/* translators: %d: days */
					__( 'Log lines of background tasks (WooCommerce and others) older than %d days. Scheduled tasks themselves are not touched.', 'helix' ),
					self::AS_LOG_DAYS
				),
				'group'       => 'cache',
				'risk'        => 'low',
				'code'        => 'maintenance.as_logs',
			);
		}
		foreach ( $defs as $id => $def ) {
			$defs[ $id ]['id'] = $id;
		}
		return $defs;
	}

	/**
	 * Whether a category id exists.
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public static function exists( $id ) {
		$all = self::all();
		return isset( $all[ (string) $id ] );
	}

	/**
	 * Revisions kept (filterable, minimum 1).
	 *
	 * @return int
	 */
	public static function keep_revisions() {
		return max( 1, (int) apply_filters( 'helix_maintenance_keep_revisions', self::KEEP_REVISIONS ) );
	}

	/**
	 * Whether the Action Scheduler logs table exists.
	 *
	 * @return bool
	 */
	public static function has_action_scheduler() {
		global $wpdb;
		static $has = null;
		if ( null === $has ) {
			$table = $wpdb->prefix . 'actionscheduler_logs';
			$has   = ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $has;
	}

	/**
	 * Optional restriction used by tests: array of ids (or parent ids for revisions). Null = no restriction.
	 *
	 * @param string $id Category.
	 * @return array|null
	 */
	private static function only( $id ) {
		$only = apply_filters( 'helix_maintenance_cleanup_only', null, $id );
		return is_array( $only ) ? array_values( $only ) : null;
	}

	/**
	 * SQL "AND col IN (...)" for the test restriction.
	 *
	 * @param string $id     Category.
	 * @param string $column Column.
	 * @param bool   $ints   Integer ids.
	 * @return string
	 */
	private static function only_sql( $id, $column, $ints = true ) {
		$only = self::only( $id );
		if ( null === $only ) {
			return '';
		}
		if ( empty( $only ) ) {
			return ' AND 1=0';
		}
		return ' AND ' . $column . ' IN (' . self::in_list( $only, $ints ) . ')';
	}

	/**
	 * Escaped IN() list.
	 *
	 * @param array $values Values.
	 * @param bool  $ints   Integers.
	 * @return string
	 */
	public static function in_list( array $values, $ints = true ) {
		global $wpdb;
		if ( $ints ) {
			$values = array_map( 'absint', $values );
			return implode( ',', $values ? $values : array( 0 ) );
		}
		$out = array();
		foreach ( $values as $v ) {
			$out[] = "'" . $wpdb->remove_placeholder_escape( esc_sql( (string) $v ) ) . "'";
		}
		return implode( ',', $out ? $out : array( "''" ) );
	}

	/**
	 * Taxonomies (term_taxonomy.taxonomy values) whose relationships point to posts.
	 *
	 * @return string[]
	 */
	private static function post_taxonomies() {
		$post_types = get_post_types();
		$out        = array();
		foreach ( get_taxonomies( array(), 'objects' ) as $name => $tax ) {
			if ( 'link_category' === $name ) {
				continue;
			}
			if ( array_intersect( (array) $tax->object_type, $post_types ) && ! in_array( 'user', (array) $tax->object_type, true ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * WHERE/FROM fragments per category for the simple (row-per-id) categories.
	 *
	 * @param string $id Category.
	 * @return array|null { from, where, key, size, label, date, table }
	 */
	private static function spec( $id ) {
		global $wpdb;
		$days_ad = (int) self::AUTO_DRAFT_DAYS;
		switch ( $id ) {
			case 'auto_drafts':
				return array(
					'table' => $wpdb->posts,
					'from'  => "{$wpdb->posts} p",
					'where' => "p.post_status = 'auto-draft' AND p.post_date < DATE_SUB(NOW(), INTERVAL {$days_ad} DAY)" . self::only_sql( $id, 'p.ID' ),
					'key'   => 'p.ID',
					'size'  => 'LENGTH(p.post_content) + LENGTH(p.post_title) + 512',
					'label' => "CONCAT(p.post_type, ' #', p.ID)",
					'date'  => 'p.post_date',
				);
			case 'trashed_posts':
				return array(
					'table' => $wpdb->posts,
					'from'  => "{$wpdb->posts} p",
					'where' => "p.post_status = 'trash' AND p.post_type NOT IN ('attachment','revision')" . self::only_sql( $id, 'p.ID' ),
					'key'   => 'p.ID',
					'size'  => 'LENGTH(p.post_content) + LENGTH(p.post_title) + LENGTH(p.post_excerpt) + 512',
					'label' => "CONCAT(IF(p.post_title = '', CONCAT('#', p.ID), p.post_title), ' (', p.post_type, ')')",
					'date'  => 'p.post_modified',
				);
			case 'spam_comments':
			case 'trashed_comments':
				$status = 'spam_comments' === $id ? 'spam' : 'trash';
				return array(
					'table' => $wpdb->comments,
					'from'  => "{$wpdb->comments} c",
					'where' => "c.comment_approved = '{$status}'" . self::only_sql( $id, 'c.comment_ID' ),
					'key'   => 'c.comment_ID',
					'size'  => 'LENGTH(c.comment_content) + LENGTH(c.comment_author) + LENGTH(c.comment_author_url) + 256',
					'label' => "CONCAT(LEFT(c.comment_content, 80))",
					'date'  => 'c.comment_date',
				);
			case 'orphan_postmeta':
				return array(
					'table' => $wpdb->postmeta,
					'from'  => "{$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id",
					'where' => 'p.ID IS NULL' . self::only_sql( $id, 'm.meta_id' ),
					'key'   => 'm.meta_id',
					'size'  => 'LENGTH(m.meta_key) + LENGTH(m.meta_value) + 32',
					'label' => "CONCAT(m.meta_key, ' (post #', m.post_id, ')')",
					'date'  => 'NULL',
				);
			case 'orphan_commentmeta':
				return array(
					'table' => $wpdb->commentmeta,
					'from'  => "{$wpdb->commentmeta} m LEFT JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id",
					'where' => 'c.comment_ID IS NULL' . self::only_sql( $id, 'm.meta_id' ),
					'key'   => 'm.meta_id',
					'size'  => 'LENGTH(m.meta_key) + LENGTH(m.meta_value) + 32',
					'label' => "CONCAT(m.meta_key, ' (comment #', m.comment_id, ')')",
					'date'  => 'NULL',
				);
			case 'orphan_termmeta':
				return array(
					'table' => $wpdb->termmeta,
					'from'  => "{$wpdb->termmeta} m LEFT JOIN {$wpdb->terms} t ON t.term_id = m.term_id",
					'where' => 't.term_id IS NULL' . self::only_sql( $id, 'm.meta_id' ),
					'key'   => 'm.meta_id',
					'size'  => 'LENGTH(m.meta_key) + LENGTH(m.meta_value) + 32',
					'label' => "CONCAT(m.meta_key, ' (term #', m.term_id, ')')",
					'date'  => 'NULL',
				);
			case 'orphan_usermeta':
				return array(
					'table' => $wpdb->usermeta,
					'from'  => "{$wpdb->usermeta} m LEFT JOIN {$wpdb->users} u ON u.ID = m.user_id",
					'where' => 'u.ID IS NULL' . self::only_sql( $id, 'm.umeta_id' ),
					'key'   => 'm.umeta_id',
					'size'  => 'LENGTH(m.meta_key) + LENGTH(m.meta_value) + 32',
					'label' => "CONCAT(m.meta_key, ' (user #', m.user_id, ')')",
					'date'  => 'NULL',
				);
			case 'orphan_term_relationships':
				$taxes = self::post_taxonomies();
				return array(
					'table' => $wpdb->term_relationships,
					'from'  => "{$wpdb->term_relationships} r INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id LEFT JOIN {$wpdb->posts} p ON p.ID = r.object_id",
					'where' => 'p.ID IS NULL AND tt.taxonomy IN (' . self::in_list( $taxes, false ) . ')' . self::only_sql( $id, 'r.object_id' ),
					'key'   => "CONCAT(r.object_id, ':', r.term_taxonomy_id)",
					'size'  => '24',
					'label' => "CONCAT(tt.taxonomy, ' term #', tt.term_id, ' on object #', r.object_id)",
					'date'  => 'NULL',
				);
			case 'expired_transients':
				$now = time();
				return array(
					'table' => $wpdb->options,
					'from'  => "{$wpdb->options} o LEFT JOIN {$wpdb->options} v ON v.option_name = IF(o.option_name LIKE '\\_site\\_transient\\_timeout\\_%', CONCAT('_site_transient_', SUBSTRING(o.option_name, 25)), CONCAT('_transient_', SUBSTRING(o.option_name, 20)))",
					'where' => "(o.option_name LIKE '\\_transient\\_timeout\\_%' OR o.option_name LIKE '\\_site\\_transient\\_timeout\\_%') AND CAST(o.option_value AS UNSIGNED) < {$now}" . self::only_sql( $id, 'o.option_name', false ),
					'key'   => 'o.option_name',
					'size'  => 'LENGTH(o.option_value) + IFNULL(LENGTH(v.option_value), 0) + 64',
					'label' => 'o.option_name',
					'date'  => 'FROM_UNIXTIME(CAST(o.option_value AS UNSIGNED))',
				);
			case 'oembed_cache':
				return array(
					'table' => $wpdb->postmeta,
					'from'  => "{$wpdb->postmeta} m",
					'where' => "m.meta_key LIKE '\\_oembed\\_%'" . self::only_sql( $id, 'm.meta_id' ),
					'key'   => 'm.meta_id',
					'size'  => 'LENGTH(m.meta_key) + LENGTH(m.meta_value) + 32',
					'label' => "CONCAT(m.meta_key, ' (post #', m.post_id, ')')",
					'date'  => 'NULL',
				);
			case 'as_logs':
				if ( ! self::has_action_scheduler() ) {
					return null;
				}
				$table = $wpdb->prefix . 'actionscheduler_logs';
				$days  = (int) self::AS_LOG_DAYS;
				return array(
					'table' => $table,
					'from'  => "{$table} l",
					'where' => "l.log_date_gmt < DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY)" . self::only_sql( $id, 'l.log_id' ),
					'key'   => 'l.log_id',
					'size'  => 'LENGTH(l.message) + 48',
					'label' => 'LEFT(l.message, 80)',
					'date'  => 'l.log_date_gmt',
				);
		}
		return null;
	}

	/**
	 * Preview of one category: count, estimated bytes, up to $sample sample rows.
	 *
	 * @param string $id     Category.
	 * @param int    $sample Sample size.
	 * @return array
	 */
	public static function preview( $id, $sample = 10 ) {
		global $wpdb;
		$start  = microtime( true );
		$sample = max( 0, min( 50, (int) $sample ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fragments are built from fixed SQL and escaped values.
		if ( 'revisions' === $id ) {
			$keep   = self::keep_revisions();
			$scope  = self::only_sql( $id, 'post_parent' );
			$groups = "SELECT post_parent, COUNT(*) AS c FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_name NOT LIKE '%autosave%'{$scope} GROUP BY post_parent HAVING c > {$keep}";
			$count  = (int) $wpdb->get_var( "SELECT IFNULL(SUM(c - {$keep}), 0) FROM ({$groups}) g" );
			$avg    = $count ? (float) $wpdb->get_var( "SELECT AVG(LENGTH(post_content) + LENGTH(post_title) + LENGTH(post_excerpt)) FROM {$wpdb->posts} WHERE post_type = 'revision'" ) : 0;
			$rows   = array();
			if ( $count && $sample ) {
				$res = $wpdb->get_results( "SELECT g.post_parent AS id, g.c AS total, p.post_title AS title, p.post_type AS type, p.post_modified AS modified FROM ({$groups}) g LEFT JOIN {$wpdb->posts} p ON p.ID = g.post_parent ORDER BY g.c DESC LIMIT {$sample}", ARRAY_A );
				foreach ( (array) $res as $r ) {
					$rows[] = array(
						'id'     => (string) $r['id'],
						'label'  => '' !== (string) $r['title'] ? (string) $r['title'] : sprintf( /* translators: %d: post id */ __( '(no title) #%d', 'helix' ), $r['id'] ),
						'detail' => sprintf(
							/* translators: 1: total revisions, 2: removable, 3: post type */
							__( '%1$d revisions, %2$d removable (%3$s)', 'helix' ),
							(int) $r['total'],
							(int) $r['total'] - $keep,
							(string) $r['type']
						),
						'date'   => self::iso( $r['modified'] ),
						'bytes'  => null,
					);
				}
			}
			return array(
				'count'      => $count,
				'bytes'      => (int) round( $count * ( $avg + 512 ) ),
				'sample'     => $rows,
				'elapsed_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
			);
		}
		$spec = self::spec( $id );
		if ( ! $spec ) {
			return array(
				'count'      => 0,
				'bytes'      => 0,
				'sample'     => array(),
				'elapsed_ms' => 0,
			);
		}
		$agg   = $wpdb->get_row( "SELECT COUNT(*) AS c, IFNULL(SUM({$spec['size']}), 0) AS b FROM {$spec['from']} WHERE {$spec['where']}", ARRAY_A );
		$count = $agg ? (int) $agg['c'] : 0;
		$rows  = array();
		if ( $count && $sample ) {
			$res = $wpdb->get_results( "SELECT {$spec['key']} AS id, {$spec['label']} AS label, {$spec['date']} AS d, ({$spec['size']}) AS b FROM {$spec['from']} WHERE {$spec['where']} LIMIT {$sample}", ARRAY_A );
			foreach ( (array) $res as $r ) {
				$label  = wp_strip_all_tags( (string) $r['label'] );
				$rows[] = array(
					'id'     => (string) $r['id'],
					'label'  => self::redact( $id, $label ),
					'detail' => '',
					'date'   => self::iso( $r['d'] ),
					'bytes'  => (int) $r['b'],
				);
			}
		}
		// phpcs:enable
		return array(
			'count'      => $count,
			'bytes'      => $agg ? (int) $agg['b'] : 0,
			'sample'     => $rows,
			'elapsed_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
		);
	}

	/**
	 * Keep sample labels free of personal data (comment text is shown trimmed, emails never).
	 *
	 * @param string $id    Category.
	 * @param string $label Label.
	 * @return string
	 */
	private static function redact( $id, $label ) {
		$label = preg_replace( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $label );
		if ( function_exists( 'mb_substr' ) ) {
			$label = mb_substr( $label, 0, 120 );
		}
		return trim( preg_replace( '/\s+/', ' ', $label ) );
	}

	/**
	 * MySQL datetime to ISO 8601 (site timezone assumed for local columns, UTC for *_gmt).
	 *
	 * @param string|null $value Value.
	 * @return string|null
	 */
	private static function iso( $value ) {
		if ( empty( $value ) || '0000-00-00 00:00:00' === $value ) {
			return null;
		}
		$ts = strtotime( (string) $value . ' UTC' );
		return $ts ? gmdate( 'c', $ts ) : null;
	}

	/**
	 * Next batch of ids to delete.
	 *
	 * @param string $id    Category.
	 * @param int    $limit Limit.
	 * @return array
	 */
	public static function next_ids( $id, $limit = 500 ) {
		global $wpdb;
		$limit = max( 1, min( 500, (int) $limit ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		if ( 'revisions' === $id ) {
			$keep    = self::keep_revisions();
			$scope   = self::only_sql( $id, 'post_parent' );
			$parents = $wpdb->get_col( "SELECT post_parent FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_name NOT LIKE '%autosave%'{$scope} GROUP BY post_parent HAVING COUNT(*) > {$keep} LIMIT 100" );
			$ids     = array();
			foreach ( $parents as $parent ) {
				$more = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_name NOT LIKE %s AND post_parent = %d ORDER BY post_date DESC, ID DESC LIMIT %d, 5000",
						'%autosave%',
						(int) $parent,
						$keep
					)
				);
				$ids = array_merge( $ids, $more );
				if ( count( $ids ) >= $limit ) {
					break;
				}
			}
			return array_slice( array_map( 'intval', $ids ), 0, $limit );
		}
		$spec = self::spec( $id );
		if ( ! $spec ) {
			return array();
		}
		$ids = $wpdb->get_col( "SELECT {$spec['key']} FROM {$spec['from']} WHERE {$spec['where']} LIMIT {$limit}" );
		// phpcs:enable
		return array_values( array_filter( array_map( 'strval', (array) $ids ), 'strlen' ) );
	}

	/**
	 * Rows to export before deleting $ids: table => [ column, values, ints ].
	 *
	 * @param string $id  Category.
	 * @param array  $ids Ids.
	 * @return array List of [ table, where-SQL ].
	 */
	public static function export_plan( $id, array $ids ) {
		global $wpdb;
		if ( empty( $ids ) ) {
			return array();
		}
		switch ( $id ) {
			case 'revisions':
			case 'auto_drafts':
			case 'trashed_posts':
				$in   = self::in_list( $ids );
				$plan = array(
					array( $wpdb->posts, "ID IN ({$in})" ),
					array( $wpdb->postmeta, "post_id IN ({$in})" ),
				);
				if ( 'revisions' !== $id ) {
					$plan[] = array( $wpdb->term_relationships, "object_id IN ({$in})" );
					$plan[] = array( $wpdb->comments, "comment_post_ID IN ({$in})" );
					$plan[] = array( $wpdb->commentmeta, "comment_id IN (SELECT comment_ID FROM {$wpdb->comments} WHERE comment_post_ID IN ({$in}))" );
				}
				return $plan;
			case 'spam_comments':
			case 'trashed_comments':
				$in = self::in_list( $ids );
				return array(
					array( $wpdb->comments, "comment_ID IN ({$in})" ),
					array( $wpdb->commentmeta, "comment_id IN ({$in})" ),
				);
			case 'orphan_postmeta':
			case 'oembed_cache':
				return array( array( $wpdb->postmeta, 'meta_id IN (' . self::in_list( $ids ) . ')' ) );
			case 'orphan_commentmeta':
				return array( array( $wpdb->commentmeta, 'meta_id IN (' . self::in_list( $ids ) . ')' ) );
			case 'orphan_termmeta':
				return array( array( $wpdb->termmeta, 'meta_id IN (' . self::in_list( $ids ) . ')' ) );
			case 'orphan_usermeta':
				return array( array( $wpdb->usermeta, 'umeta_id IN (' . self::in_list( $ids ) . ')' ) );
			case 'orphan_term_relationships':
				return array( array( $wpdb->term_relationships, self::pair_where( $ids ) ) );
			case 'expired_transients':
				return array( array( $wpdb->options, 'option_name IN (' . self::in_list( self::transient_rows( $ids ), false ) . ')' ) );
			case 'as_logs':
				return array( array( $wpdb->prefix . 'actionscheduler_logs', 'log_id IN (' . self::in_list( $ids ) . ')' ) );
		}
		return array();
	}

	/**
	 * WHERE for "object:tt" pairs.
	 *
	 * @param array $ids Pairs.
	 * @return string
	 */
	private static function pair_where( array $ids ) {
		$parts = array();
		foreach ( $ids as $pair ) {
			$bits = explode( ':', (string) $pair );
			if ( 2 === count( $bits ) ) {
				$parts[] = sprintf( '(object_id = %d AND term_taxonomy_id = %d)', absint( $bits[0] ), absint( $bits[1] ) );
			}
		}
		return $parts ? '(' . implode( ' OR ', $parts ) . ')' : '1=0';
	}

	/**
	 * Timeout option names plus their value option names.
	 *
	 * @param array $ids Timeout option names.
	 * @return string[]
	 */
	private static function transient_rows( array $ids ) {
		$rows = array();
		foreach ( $ids as $name ) {
			$name = (string) $name;
			if ( 0 === strpos( $name, '_site_transient_timeout_' ) ) {
				$rows[] = $name;
				$rows[] = '_site_transient_' . substr( $name, 24 );
			} elseif ( 0 === strpos( $name, '_transient_timeout_' ) ) {
				$rows[] = $name;
				$rows[] = '_transient_' . substr( $name, 19 );
			}
		}
		return $rows;
	}

	/**
	 * Delete one batch. Uses core APIs where they exist so caches and hooks stay correct.
	 *
	 * @param string $id  Category.
	 * @param array  $ids Ids.
	 * @return int Rows/items removed.
	 */
	public static function delete( $id, array $ids ) {
		global $wpdb;
		$done = 0;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		switch ( $id ) {
			case 'revisions':
				foreach ( $ids as $pid ) {
					$post = get_post( (int) $pid );
					if ( $post && 'revision' === $post->post_type && wp_delete_post_revision( $post ) ) {
						++$done;
					}
				}
				break;
			case 'auto_drafts':
			case 'trashed_posts':
				foreach ( $ids as $pid ) {
					$post = get_post( (int) $pid );
					if ( ! $post || 'attachment' === $post->post_type ) {
						continue;
					}
					$want = 'auto_drafts' === $id ? 'auto-draft' : 'trash';
					if ( $want === $post->post_status && wp_delete_post( $post->ID, true ) ) {
						++$done;
					}
				}
				break;
			case 'spam_comments':
			case 'trashed_comments':
				$want = 'spam_comments' === $id ? 'spam' : 'trash';
				foreach ( $ids as $cid ) {
					$comment = get_comment( (int) $cid );
					if ( $comment && $want === $comment->comment_approved && wp_delete_comment( $comment, true ) ) {
						++$done;
					}
				}
				break;
			case 'orphan_postmeta':
			case 'oembed_cache':
				$in    = self::in_list( $ids );
				$posts = $wpdb->get_col( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_id IN ({$in})" );
				$done  = (int) $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_id IN ({$in})" );
				foreach ( $posts as $post_id ) {
					wp_cache_delete( (int) $post_id, 'post_meta' );
				}
				break;
			case 'orphan_commentmeta':
				$done = (int) $wpdb->query( "DELETE FROM {$wpdb->commentmeta} WHERE meta_id IN (" . self::in_list( $ids ) . ')' );
				break;
			case 'orphan_termmeta':
				$done = (int) $wpdb->query( "DELETE FROM {$wpdb->termmeta} WHERE meta_id IN (" . self::in_list( $ids ) . ')' );
				break;
			case 'orphan_usermeta':
				$done = (int) $wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE umeta_id IN (" . self::in_list( $ids ) . ')' );
				break;
			case 'orphan_term_relationships':
				$done = (int) $wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE " . self::pair_where( $ids ) );
				break;
			case 'expired_transients':
				foreach ( self::transient_rows( $ids ) as $name ) {
					if ( delete_option( $name ) && false !== strpos( $name, '_timeout_' ) ) {
						++$done;
					}
				}
				break;
			case 'as_logs':
				if ( self::has_action_scheduler() ) {
					$done = (int) $wpdb->query( "DELETE FROM {$wpdb->prefix}actionscheduler_logs WHERE log_id IN (" . self::in_list( $ids ) . ')' );
				}
				break;
		}
		// phpcs:enable
		return $done;
	}
}
