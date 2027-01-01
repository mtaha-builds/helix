<?php
/**
 * Redirect rules: storage, cached matching on the front end, loop detection and CSV.
 *
 * @package Helix
 */

namespace Helix\Features\SeoSuite;

defined( 'ABSPATH' ) || exit;

/**
 * Matching reads one cached option (exact rules as a hash map, regex rules as a short list),
 * so a request without a match costs a single array lookup plus the regex list.
 */
final class Redirects {

	const CACHE_OPTION = 'helix_seo_suite_redirect_cache';
	const CODES        = array( 301, 302, 307, 410, 451 );
	const MATCH_TYPES  = array( 'exact', 'regex' );
	const QUERY_MODES  = array( 'ignore', 'exact', 'pass' );
	const MAX_REGEX    = 300;

	/**
	 * Table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'hlx_seo_redirects';
	}

	/**
	 * Whether the table exists (cached per request).
	 *
	 * @return bool
	 */
	public static function ready() {
		static $ready = null;
		if ( null === $ready ) {
			global $wpdb;
			$ready = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) );
		}
		return $ready;
	}

	/**
	 * Normalise a path for exact matching: path only, leading slash, no trailing slash, lower-case
	 * percent-decoding kept as typed. Query string handled separately.
	 *
	 * @param string $url URL or path.
	 * @return array [ path, query ]
	 */
	public static function split( $url ) {
		$url   = trim( (string) $url );
		$parts = wp_parse_url( $url );
		$path  = isset( $parts['path'] ) ? $parts['path'] : '/';
		$query = isset( $parts['query'] ) ? $parts['query'] : '';
		$home  = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home  = $home ? rtrim( $home, '/' ) : '';
		if ( isset( $parts['host'] ) && ! self::same_host( $parts['host'] ) ) {
			return array( '', '' );
		}
		if ( '' !== $home && 0 === strpos( $path, $home . '/' ) && isset( $parts['host'] ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		$path = '/' . ltrim( $path, '/' );
		if ( strlen( $path ) > 1 ) {
			$path = rtrim( $path, '/' );
		}
		return array( strtolower( $path ), $query );
	}

	/**
	 * Same host as the site.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	private static function same_host( $host ) {
		$own = wp_parse_url( home_url(), PHP_URL_HOST );
		return strtolower( preg_replace( '/^www\./i', '', (string) $host ) ) === strtolower( preg_replace( '/^www\./i', '', (string) $own ) );
	}

	/**
	 * Sort query args for exact query comparison.
	 *
	 * @param string $query Query string.
	 * @return string
	 */
	public static function normal_query( $query ) {
		if ( '' === (string) $query ) {
			return '';
		}
		parse_str( (string) $query, $args );
		ksort( $args );
		return http_build_query( $args );
	}

	/**
	 * Build (or read) the compiled rule cache.
	 *
	 * @return array [ exact => [ path => [ rules ] ], regex => [ rules ] ]
	 */
	public static function compiled() {
		$cache = get_option( self::CACHE_OPTION, null );
		if ( is_array( $cache ) && isset( $cache['v'] ) && 1 === $cache['v'] ) {
			return $cache;
		}
		$cache = array(
			'v'     => 1,
			'exact' => array(),
			'regex' => array(),
		);
		if ( self::ready() ) {
			global $wpdb;
			$rows = $wpdb->get_results( 'SELECT id, source, match_type, query_mode, target, status_code FROM ' . self::table() . ' WHERE enabled = 1 ORDER BY position ASC, id ASC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
			foreach ( (array) $rows as $r ) {
				$rule = array(
					'id' => (int) $r['id'],
					't'  => (string) $r['target'],
					'c'  => (int) $r['status_code'],
					'q'  => (string) $r['query_mode'],
				);
				if ( 'regex' === $r['match_type'] ) {
					if ( count( $cache['regex'] ) < self::MAX_REGEX ) {
						$rule['s']        = (string) $r['source'];
						$cache['regex'][] = $rule;
					}
					continue;
				}
				list( $path, $query ) = self::split( $r['source'] );
				if ( '' === $path ) {
					continue;
				}
				$rule['sq']                       = self::normal_query( $query );
				$cache['exact'][ $path ][] = $rule;
			}
		}
		update_option( self::CACHE_OPTION, $cache, true );
		return $cache;
	}

	/**
	 * Drop the compiled cache (after any rule change).
	 *
	 * @return void
	 */
	public static function flush_cache() {
		delete_option( self::CACHE_OPTION );
	}

	/**
	 * No-op hook target kept cheap: rules do not depend on posts, so nothing to flush on save.
	 *
	 * @return void
	 */
	public static function flush_cache_on_save() {}

	/**
	 * Compile a user regex safely: delimiters added, invalid patterns rejected.
	 *
	 * @param string $source Pattern without delimiters.
	 * @return string|false
	 */
	public static function regex( $source ) {
		static $memo = array();
		$source = (string) $source;
		if ( isset( $memo[ $source ] ) ) {
			return $memo[ $source ];
		}
		$pattern = '@' . str_replace( '@', '\\@', $source ) . '@i';
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			function () {
				return true;
			}
		);
		$ok = preg_match( $pattern, '' );
		restore_error_handler();
		$memo[ $source ] = false === $ok ? false : $pattern;
		return $memo[ $source ];
	}

	/**
	 * Find the rule for a request path + query.
	 *
	 * @param string $path  Request path (relative to home).
	 * @param string $query Query string.
	 * @return array|null [ id, code, target ]
	 */
	public static function match( $path, $query ) {
		$cache = self::compiled();
		$key   = strtolower( strlen( $path ) > 1 ? rtrim( $path, '/' ) : $path );
		if ( isset( $cache['exact'][ $key ] ) ) {
			$nq = self::normal_query( $query );
			foreach ( $cache['exact'][ $key ] as $rule ) {
				if ( 'exact' === $rule['q'] && $rule['sq'] !== $nq ) {
					continue;
				}
				return array(
					'id'     => $rule['id'],
					'code'   => $rule['c'],
					'target' => self::with_query( $rule['t'], 'pass' === $rule['q'] ? $query : '' ),
				);
			}
		}
		$subject = $path . ( '' !== $query ? '?' . $query : '' );
		foreach ( $cache['regex'] as $rule ) {
			$pattern = self::regex( $rule['s'] );
			if ( ! $pattern ) {
				continue;
			}
			$against = 'ignore' === $rule['q'] ? $path : $subject;
			if ( preg_match( $pattern, $against ) ) {
				$target = '' !== $rule['t'] ? preg_replace( $pattern, $rule['t'], $against ) : '';
				return array(
					'id'     => $rule['id'],
					'code'   => $rule['c'],
					'target' => self::with_query( (string) $target, 'pass' === $rule['q'] ? $query : '' ),
				);
			}
		}
		return null;
	}

	/**
	 * Append a query string to a target.
	 *
	 * @param string $target Target.
	 * @param string $query  Query.
	 * @return string
	 */
	private static function with_query( $target, $query ) {
		if ( '' === (string) $query || '' === (string) $target ) {
			return (string) $target;
		}
		return $target . ( false === strpos( $target, '?' ) ? '?' : '&' ) . $query;
	}

	/**
	 * Absolute target URL (relative targets are resolved against home).
	 *
	 * @param string $target Target.
	 * @return string
	 */
	public static function absolute( $target ) {
		if ( preg_match( '#^https?://#i', $target ) ) {
			return $target;
		}
		return home_url( '/' . ltrim( $target, '/' ) );
	}

	/**
	 * Front-end hook (init, priority 1): redirect when a rule matches. Skips admin, REST, AJAX,
	 * cron, CLI, non-GET/HEAD requests and logged-in previews of wp-admin / wp-login.
	 *
	 * @return void
	 */
	public static function maybe_redirect() {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$uri = (string) $uri;
		if ( preg_match( '#/(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php)#i', $uri ) ) {
			return;
		}
		$parts = wp_parse_url( $uri );
		$path  = isset( $parts['path'] ) ? rawurldecode( $parts['path'] ) : '/';
		$home  = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home  = $home ? rtrim( $home, '/' ) : '';
		if ( '' !== $home && ( $path === $home || 0 === strpos( $path, $home . '/' ) ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		$path  = '/' . ltrim( $path, '/' );
		$query = isset( $parts['query'] ) ? $parts['query'] : '';
		$query = preg_replace( '/(^|&)hlx_nc=[^&]*/', '', $query );
		$query = ltrim( (string) $query, '&' );
		$hit   = self::match( $path, $query );
		if ( ! $hit ) {
			return;
		}
		if ( Feature::$instance && Feature::$instance->setting( 'redirect_hits', true ) ) {
			self::count_hit( $hit['id'] );
		}
		if ( in_array( (int) $hit['code'], array( 410, 451 ), true ) ) {
			status_header( (int) $hit['code'] );
			nocache_headers();
			header( 'X-Redirect-By: Helix' );
			$msg = 410 === (int) $hit['code'] ? __( 'This page has been removed.', 'helix' ) : __( 'This page is unavailable for legal reasons.', 'helix' );
			wp_die( esc_html( $msg ), esc_html( get_bloginfo( 'name' ) ), array( 'response' => (int) $hit['code'] ) );
		}
		$target = self::absolute( $hit['target'] );
		if ( '' === $hit['target'] || self::is_self( $target, $path, $query ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.SafeRedirect -- targets are admin-defined and may be external.
		wp_redirect( esc_url_raw( $target ), (int) $hit['code'], 'Helix' );
		exit;
	}

	/**
	 * Whether a target points back at the request itself.
	 *
	 * @param string $target Absolute target.
	 * @param string $path   Request path.
	 * @param string $query  Request query.
	 * @return bool
	 */
	private static function is_self( $target, $path, $query ) {
		list( $tp, $tq ) = self::split( $target );
		$rp              = strtolower( strlen( $path ) > 1 ? rtrim( $path, '/' ) : $path );
		return '' !== $tp && $tp === $rp && self::normal_query( $tq ) === self::normal_query( $query );
	}

	/**
	 * Increment a hit counter (one cheap indexed UPDATE).
	 *
	 * @param int $id Rule id.
	 * @return void
	 */
	private static function count_hit( $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET hits = hits + 1, last_hit = %s WHERE id = %d', current_time( 'mysql', true ), (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Validate and normalise a rule payload.
	 *
	 * @param array $in Input.
	 * @return array|\WP_Error
	 */
	public static function sanitize_rule( array $in ) {
		$match = isset( $in['match_type'] ) && in_array( $in['match_type'], self::MATCH_TYPES, true ) ? $in['match_type'] : 'exact';
		$code  = isset( $in['status_code'] ) ? (int) $in['status_code'] : 301;
		if ( ! in_array( $code, self::CODES, true ) ) {
			$code = 301;
		}
		$source = isset( $in['source'] ) ? trim( wp_strip_all_tags( (string) $in['source'] ) ) : '';
		$target = isset( $in['target'] ) ? trim( wp_strip_all_tags( (string) $in['target'] ) ) : '';
		if ( '' === $source ) {
			return new \WP_Error( 'helix_seo_source', __( 'Enter the old address to redirect from.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( 'regex' === $match && ! self::regex( $source ) ) {
			return new \WP_Error( 'helix_seo_regex', __( 'That pattern is not a valid regular expression.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( 'exact' === $match ) {
			list( $p ) = self::split( $source );
			if ( '' === $p ) {
				return new \WP_Error( 'helix_seo_source_host', __( 'The old address must be on this site.', 'helix' ), array( 'status' => 400 ) );
			}
		}
		if ( ! in_array( $code, array( 410, 451 ), true ) ) {
			if ( '' === $target ) {
				return new \WP_Error( 'helix_seo_target', __( 'Enter the new address to send visitors to.', 'helix' ), array( 'status' => 400 ) );
			}
			if ( ! preg_match( '#^(https?://|/)#i', $target ) ) {
				$target = '/' . $target;
			}
			if ( preg_match( '#^https?://#i', $target ) && ! wp_http_validate_url( $target ) && false === strpos( $target, '$' ) ) {
				return new \WP_Error( 'helix_seo_target_url', __( 'The new address is not a valid URL.', 'helix' ), array( 'status' => 400 ) );
			}
		} else {
			$target = '';
		}
		return array(
			'source'      => substr( $source, 0, 700 ),
			'source_hash' => md5( 'exact' === $match ? implode( '?', self::split( $source ) ) : $source ),
			'match_type'  => $match,
			'query_mode'  => isset( $in['query_mode'] ) && in_array( $in['query_mode'], self::QUERY_MODES, true ) ? $in['query_mode'] : 'ignore',
			'target'      => substr( $target, 0, 1000 ),
			'status_code' => $code,
			'enabled'     => isset( $in['enabled'] ) ? ( $in['enabled'] ? 1 : 0 ) : 1,
			'note'        => isset( $in['note'] ) ? substr( sanitize_text_field( (string) $in['note'] ), 0, 255 ) : '',
		);
	}

	/**
	 * Save (insert or update) a rule. Rejects a rule that would create a loop.
	 *
	 * @param array $in Input.
	 * @param int   $id Existing id (0 = new).
	 * @return array|\WP_Error Saved row.
	 */
	public static function save( array $in, $id = 0 ) {
		global $wpdb;
		$rule = self::sanitize_rule( $in );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		$dupe = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE source_hash = %s AND match_type = %s AND id <> %d LIMIT 1', $rule['source_hash'], $rule['match_type'], (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		if ( $dupe ) {
			return new \WP_Error(
				'helix_seo_duplicate',
				__( 'A redirect from this address already exists.', 'helix' ),
				array(
					'status' => 409,
					'existing' => $dupe,
				)
			);
		}
		if ( $rule['enabled'] ) {
			$loop = self::loop_for( $rule, (int) $id );
			if ( $loop ) {
				return new \WP_Error(
					'helix_seo_loop',
					sprintf( /* translators: %s: chain */ __( 'This redirect would create a loop: %s', 'helix' ), implode( ' → ', $loop ) ),
					array(
						'status' => 409,
						'chain' => $loop,
					)
				);
			}
		}
		$now                = current_time( 'mysql', true );
		$rule['updated_at'] = $now;
		if ( $id ) {
			$wpdb->update( self::table(), $rule, array( 'id' => (int) $id ) );
		} else {
			$rule['created_at'] = $now;
			$wpdb->insert( self::table(), $rule );
			$id = (int) $wpdb->insert_id;
		}
		self::flush_cache();
		return self::get( $id );
	}

	/**
	 * One rule.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return $row ? self::shape( $row ) : null;
	}

	/**
	 * Public shape.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	public static function shape( array $row ) {
		return array(
			'id'          => (int) $row['id'],
			'source'      => (string) $row['source'],
			'match_type'  => (string) $row['match_type'],
			'query_mode'  => (string) $row['query_mode'],
			'target'      => (string) $row['target'],
			'status_code' => (int) $row['status_code'],
			'enabled'     => (bool) (int) $row['enabled'],
			'note'        => (string) $row['note'],
			'hits'        => (int) $row['hits'],
			'last_hit'    => $row['last_hit'] ? mysql_to_rfc3339( $row['last_hit'] ) : null,
			'created_at'  => mysql_to_rfc3339( $row['created_at'] ),
		);
	}

	/**
	 * Follow the chain from a (candidate) rule through the enabled rules. Returns the chain when it
	 * comes back to an address already visited, else null. Max 10 hops.
	 *
	 * @param array $rule       Candidate (sanitised) rule.
	 * @param int   $exclude_id Rule being edited.
	 * @return array|null
	 */
	public static function loop_for( array $rule, $exclude_id = 0 ) {
		if ( in_array( (int) $rule['status_code'], array( 410, 451 ), true ) || 'regex' === $rule['match_type'] ) {
			return null;
		}
		$rules = self::enabled_rules( $exclude_id );
		list( $start ) = self::split( $rule['source'] );
		return self::follow( $start, $rule['target'], $rules );
	}

	/**
	 * Every enabled exact rule as path => target (plus regex rules), excluding one id.
	 *
	 * @param int $exclude_id Id.
	 * @return array
	 */
	private static function enabled_rules( $exclude_id = 0 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, source, match_type, target, status_code FROM ' . self::table() . ' WHERE enabled = 1 AND id <> %d', (int) $exclude_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$out  = array(
			'exact' => array(),
			'regex' => array(),
		);
		foreach ( (array) $rows as $r ) {
			if ( in_array( (int) $r['status_code'], array( 410, 451 ), true ) ) {
				continue;
			}
			if ( 'regex' === $r['match_type'] ) {
				$out['regex'][] = $r;
				continue;
			}
			list( $p ) = self::split( $r['source'] );
			if ( '' !== $p && ! isset( $out['exact'][ $p ] ) ) {
				$out['exact'][ $p ] = $r['target'];
			}
		}
		return $out;
	}

	/**
	 * Pure chain follower (also used by the loop scan).
	 *
	 * @param string $start  Start path.
	 * @param string $target First target.
	 * @param array  $rules  [ exact => [ path => target ], regex => [ rows ] ].
	 * @return array|null Chain when it loops.
	 */
	public static function follow( $start, $target, array $rules ) {
		$seen  = array( $start => true );
		$chain = array( $start );
		$next  = $target;
		for ( $i = 0; $i < 10; $i++ ) {
			list( $p ) = self::split( $next );
			if ( '' === $p ) {
				return null; // External: chain ends.
			}
			$chain[] = $p;
			if ( isset( $seen[ $p ] ) ) {
				return $chain;
			}
			$seen[ $p ] = true;
			if ( isset( $rules['exact'][ $p ] ) ) {
				$next = $rules['exact'][ $p ];
				continue;
			}
			$found = false;
			foreach ( $rules['regex'] as $r ) {
				$pattern = self::regex( $r['source'] );
				if ( $pattern && preg_match( $pattern, $p ) ) {
					$next  = (string) preg_replace( $pattern, $r['target'], $p );
					$found = true;
					break;
				}
			}
			if ( ! $found ) {
				return null;
			}
		}
		return $chain;
	}

	/**
	 * Every loop among the current enabled rules (for the scan module and the list badge).
	 *
	 * @return array [ rule_id => chain ]
	 */
	public static function loops() {
		if ( ! self::ready() ) {
			return array();
		}
		global $wpdb;
		$rows  = $wpdb->get_results( 'SELECT id, source, target, status_code FROM ' . self::table() . " WHERE enabled = 1 AND match_type = 'exact' LIMIT 5000", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$rules = self::enabled_rules( 0 );
		$out   = array();
		foreach ( (array) $rows as $r ) {
			if ( in_array( (int) $r['status_code'], array( 410, 451 ), true ) ) {
				continue;
			}
			list( $p ) = self::split( $r['source'] );
			$chain     = self::follow( $p, $r['target'], $rules );
			if ( $chain ) {
				$out[ (int) $r['id'] ] = $chain;
			}
		}
		return $out;
	}

	/**
	 * List.
	 *
	 * @param array $args page, per_page, q, status (enabled|disabled), code, sort.
	 * @return array
	 */
	public static function query( array $args ) {
		global $wpdb;
		$where = array( '1=1' );
		$vals  = array();
		if ( ! empty( $args['q'] ) ) {
			$like    = '%' . $wpdb->esc_like( $args['q'] ) . '%';
			$where[] = '(source LIKE %s OR target LIKE %s OR note LIKE %s)';
			array_push( $vals, $like, $like, $like );
		}
		if ( 'enabled' === ( isset( $args['status'] ) ? $args['status'] : '' ) ) {
			$where[] = 'enabled = 1';
		} elseif ( 'disabled' === ( isset( $args['status'] ) ? $args['status'] : '' ) ) {
			$where[] = 'enabled = 0';
		}
		if ( ! empty( $args['code'] ) ) {
			$where[] = 'status_code = %d';
			$vals[]  = (int) $args['code'];
		}
		$sorts    = array(
			'hits'     => 'hits',
			'source'   => 'source',
			'last_hit' => 'last_hit',
			'created'  => 'id',
		);
		$sort     = isset( $args['sort'], $sorts[ $args['sort'] ] ) ? $sorts[ $args['sort'] ] : 'id';
		$order    = isset( $args['order'] ) && 'asc' === $args['order'] ? 'ASC' : 'DESC';
		$per      = max( 1, min( 200, (int) $args['per_page'] ) );
		$page     = max( 1, (int) $args['page'] );
		$sql_w    = implode( ' AND ', $where );
		$count_q  = 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . $sql_w;
		$list_q   = 'SELECT * FROM ' . self::table() . ' WHERE ' . $sql_w . " ORDER BY $sort $order LIMIT %d OFFSET %d";
		$total    = (int) ( $vals ? $wpdb->get_var( $wpdb->prepare( $count_q, $vals ) ) : $wpdb->get_var( $count_q ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$rows     = $wpdb->get_results( $wpdb->prepare( $list_q, array_merge( $vals, array( $per, ( $page - 1 ) * $per ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$loops    = self::loops();
		$items    = array();
		foreach ( (array) $rows as $row ) {
			$item         = self::shape( $row );
			$item['loop'] = isset( $loops[ $item['id'] ] ) ? $loops[ $item['id'] ] : null;
			$items[]      = $item;
		}
		return array(
			'items'    => $items,
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per,
			'pages'    => (int) ceil( $total / $per ),
		);
	}

	/**
	 * Delete rules.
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
		$n = (int) $wpdb->query( 'DELETE FROM ' . self::table() . ' WHERE id IN (' . implode( ',', $ids ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL -- ints only.
		$wpdb->query( 'UPDATE ' . NotFoundLog::table() . ' SET redirect_id = 0 WHERE redirect_id IN (' . implode( ',', $ids ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL
		self::flush_cache();
		return $n;
	}

	/**
	 * Enable / disable rules.
	 *
	 * @param int[] $ids     Ids.
	 * @param bool  $enabled State.
	 * @return int
	 */
	public static function set_enabled( array $ids, $enabled ) {
		global $wpdb;
		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( ! $ids ) {
			return 0;
		}
		$n = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET enabled = %d WHERE id IN (' . implode( ',', $ids ) . ')', $enabled ? 1 : 0 ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		self::flush_cache();
		return $n;
	}

	/**
	 * CSV export (source,target,code,match,query,enabled,note,hits).
	 *
	 * @return string
	 */
	public static function export_csv() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY id ASC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$fh   = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $fh, array( 'source', 'target', 'code', 'match', 'query', 'enabled', 'note', 'hits' ) );
		foreach ( (array) $rows as $r ) {
			fputcsv( $fh, array_map( array( __CLASS__, 'csv_safe' ), array( $r['source'], $r['target'], $r['status_code'], $r['match_type'], $r['query_mode'], $r['enabled'], $r['note'], $r['hits'] ) ) );
		}
		rewind( $fh );
		$csv = stream_get_contents( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return (string) $csv;
	}

	/**
	 * Neutralise spreadsheet formula injection.
	 *
	 * @param string $v Value.
	 * @return string
	 */
	public static function csv_safe( $v ) {
		$v = (string) $v;
		return preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v;
	}

	/**
	 * Parse CSV text into rule payloads (header row optional; columns as in the export).
	 *
	 * @param string $csv CSV.
	 * @return array [ rows, errors ]
	 */
	public static function parse_csv( $csv ) {
		$lines  = preg_split( '/\r\n|\r|\n/', (string) $csv );
		$rows   = array();
		$errors = array();
		foreach ( $lines as $n => $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$cols = str_getcsv( $line );
			if ( 0 === $n && isset( $cols[0] ) && 'source' === strtolower( trim( $cols[0] ) ) ) {
				continue;
			}
			if ( count( $cols ) < 2 ) {
				$errors[] = array(
					'line'    => $n + 1,
					'message' => __( 'Needs at least a source and a target column.', 'helix' ),
				);
				continue;
			}
			$unquote = function ( $v ) {
				$v = trim( (string) $v );
				return 0 === strpos( $v, "'" ) && preg_match( '/^\'[=+\-@]/', $v ) ? substr( $v, 1 ) : $v;
			};
			$rows[] = array(
				'line'        => $n + 1,
				'source'      => $unquote( $cols[0] ),
				'target'      => $unquote( $cols[1] ),
				'status_code' => isset( $cols[2] ) && '' !== trim( $cols[2] ) ? (int) $cols[2] : 301,
				'match_type'  => isset( $cols[3] ) && 'regex' === trim( $cols[3] ) ? 'regex' : 'exact',
				'query_mode'  => isset( $cols[4] ) && in_array( trim( $cols[4] ), self::QUERY_MODES, true ) ? trim( $cols[4] ) : 'ignore',
				'enabled'     => isset( $cols[5] ) && '' !== trim( $cols[5] ) ? (bool) (int) $cols[5] : true,
				'note'        => isset( $cols[6] ) ? $unquote( $cols[6] ) : '',
			);
		}
		return array( $rows, $errors );
	}

	/**
	 * Import parsed rows (max 5000), skipping duplicates and loops.
	 *
	 * @param string $csv     CSV text.
	 * @param bool   $dry_run Preview only.
	 * @return array
	 */
	public static function import_csv( $csv, $dry_run = false ) {
		list( $rows, $errors ) = self::parse_csv( $csv );
		$rows                  = array_slice( $rows, 0, 5000 );
		$added                 = 0;
		foreach ( $rows as $r ) {
			$line = $r['line'];
			unset( $r['line'] );
			if ( $dry_run ) {
				$clean = self::sanitize_rule( $r );
				if ( is_wp_error( $clean ) ) {
					$errors[] = array(
						'line'    => $line,
						'message' => $clean->get_error_message(),
					);
				} else {
					++$added;
				}
				continue;
			}
			$saved = self::save( $r );
			if ( is_wp_error( $saved ) ) {
				$errors[] = array(
					'line'    => $line,
					'message' => $saved->get_error_message(),
				);
			} else {
				++$added;
			}
		}
		return array(
			'rows'    => count( $rows ),
			'added'   => $added,
			'errors'  => array_slice( $errors, 0, 100 ),
			'dry_run' => (bool) $dry_run,
		);
	}

	/**
	 * Counts.
	 *
	 * @return array
	 */
	public static function counts() {
		if ( ! self::ready() ) {
			return array(
				'total'   => 0,
				'enabled' => 0,
				'hits'    => 0,
			);
		}
		global $wpdb;
		$row = $wpdb->get_row( 'SELECT COUNT(*) AS total, SUM(enabled) AS enabled, SUM(hits) AS hits FROM ' . self::table(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array(
			'total'   => (int) $row['total'],
			'enabled' => (int) $row['enabled'],
			'hits'    => (int) $row['hits'],
		);
	}
}
