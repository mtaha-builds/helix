<?php
/**
 * Accessibility audit runs: targets, result intake (from the admin-side axe runner), aggregation.
 *
 * @package Helix
 */

namespace Helix\Features\Audits;

use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * axe-core runs in the admin browser (hidden same-origin iframe); this class validates and stores.
 */
final class A11yService {

	/**
	 * Max pages in one run.
	 */
	const MAX_PAGES = 50;

	/**
	 * Impacts, most severe first.
	 */
	const IMPACTS = array( 'critical', 'serious', 'moderate', 'minor' );

	/**
	 * Suggested targets: home, menu pages, recent posts and pages.
	 *
	 * @return array[] { url, label, source }
	 */
	public static function targets() {
		$out = array();
		$add = static function ( $url, $label, $source ) use ( &$out ) {
			$url = esc_url_raw( (string) $url );
			if ( '' === $url || ! self::valid_url( $url ) ) {
				return;
			}
			$key = SeoAnalyzer::norm( $url );
			if ( isset( $out[ $key ] ) || count( $out ) >= 60 ) {
				return;
			}
			$out[ $key ] = array(
				'url'    => $url,
				'label'  => wp_strip_all_tags( html_entity_decode( (string) $label, ENT_QUOTES, 'UTF-8' ) ),
				'source' => $source,
			);
		};

		$add( home_url( '/' ), __( 'Home page', 'helix' ), 'home' );

		$locations = get_nav_menu_locations();
		$menus     = array_unique( array_filter( array_map( 'intval', (array) $locations ) ) );
		$menu_n    = 0;
		foreach ( $menus as $menu_id ) {
			$items = wp_get_nav_menu_items( $menu_id, array( 'update_post_term_cache' => false ) );
			foreach ( (array) $items as $item ) {
				if ( $menu_n >= 20 ) {
					break 2;
				}
				if ( ! empty( $item->url ) && false === strpos( (string) $item->url, '#' ) ) {
					$add( $item->url, $item->title, 'menu' );
					++$menu_n;
				}
			}
		}

		foreach ( array( 'post', 'page' ) as $type ) {
			$posts = get_posts(
				array(
					'post_type'        => $type,
					'post_status'      => 'publish',
					'posts_per_page'   => 6,
					'orderby'          => 'modified',
					'order'            => 'DESC',
					'has_password'     => false,
					'suppress_filters' => true,
					'no_found_rows'    => true,
				)
			);
			foreach ( $posts as $post ) {
				$add( get_permalink( $post ), get_the_title( $post ), 'page' === $type ? 'page' : 'post' );
			}
		}
		return array_values( $out );
	}

	/**
	 * A URL the auditor may load: same site, front end, http(s).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function valid_url( $url ) {
		$url = (string) $url;
		if ( ! preg_match( '#^https?://#i', $url ) || strlen( $url ) > 2000 || ! SeoCrawler::same_host( $url ) ) {
			return false;
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( preg_match( '#/(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php)#i', $path ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Start a run over URLs.
	 *
	 * @param string[] $urls URLs.
	 * @return array|\WP_Error Run.
	 */
	public static function start( array $urls, $viewport = 'desktop' ) {
		$clean = array();
		foreach ( $urls as $u ) {
			$u = esc_url_raw( trim( (string) $u ) );
			if ( self::valid_url( $u ) ) {
				$clean[ SeoAnalyzer::norm( $u ) ] = $u;
			}
		}
		$clean = array_slice( array_values( $clean ), 0, self::MAX_PAGES );
		if ( ! $clean ) {
			return new \WP_Error( 'helix_a11y_no_urls', __( 'Choose at least one page on this site.', 'helix' ), array( 'status' => 400 ) );
		}
		$active = Repository::active_run( 'a11y' );
		if ( $active ) {
			// A new run replaces an abandoned one (the browser that drove it is gone).
			Repository::update_run(
				$active['id'],
				array(
					'status'      => 'cancelled',
					'finished_at' => Repository::now(),
				)
			);
		}
		$id = Repository::create_run( 'a11y', $clean );
		Repository::update_run(
			$id,
			array(
				'summary' => array( 'viewport' => 'mobile' === $viewport ? 'mobile' : 'desktop' ),
			)
		);
		return Repository::run( $id );
	}

	/**
	 * Store one page result posted by the runner.
	 *
	 * @param int   $run_id Run id.
	 * @param array $p      Payload.
	 * @return array|\WP_Error Updated run.
	 */
	public static function save_page( $run_id, array $p ) {
		$run = Repository::run( $run_id );
		if ( ! $run || 'a11y' !== $run['kind'] ) {
			return new \WP_Error( 'helix_not_found', __( 'Audit run not found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( 'running' !== $run['status'] ) {
			return new \WP_Error( 'helix_a11y_closed', __( 'This audit run is no longer running.', 'helix' ), array( 'status' => 409 ) );
		}
		$url   = esc_url_raw( isset( $p['url'] ) ? (string) $p['url'] : '' );
		$queue = array();
		foreach ( $run['queue'] as $q ) {
			$queue[ SeoAnalyzer::norm( $q ) ] = $q;
		}
		if ( ! isset( $queue[ SeoAnalyzer::norm( $url ) ] ) ) {
			return new \WP_Error( 'helix_a11y_url', __( 'That page is not part of this run.', 'helix' ), array( 'status' => 400 ) );
		}
		$url = $queue[ SeoAnalyzer::norm( $url ) ];
		if ( Repository::has_page( 'a11y', $run_id, $url ) ) {
			return Repository::run( $run_id );
		}

		$error  = isset( $p['error'] ) ? sanitize_key( (string) $p['error'] ) : '';
		$counts = array_fill_keys( self::IMPACTS, 0 );
		$viol   = array();
		$nodes  = 0;
		if ( '' === $error ) {
			foreach ( array_slice( isset( $p['violations'] ) && is_array( $p['violations'] ) ? $p['violations'] : array(), 0, 120 ) as $v ) {
				$v = self::clean_violation( $v );
				if ( ! $v ) {
					continue;
				}
				$viol[]                  = $v;
				$nodes                  += $v['count'];
				$counts[ $v['impact'] ] += 1;
			}
			usort(
				$viol,
				static function ( $a, $b ) {
					$ia = array_search( $a['impact'], self::IMPACTS, true );
					$ib = array_search( $b['impact'], self::IMPACTS, true );
					return $ia === $ib ? $b['count'] - $a['count'] : $ia - $ib;
				}
			);
		}

		Repository::insert_page(
			'a11y',
			array(
				'run_id'     => (int) $run_id,
				'url'        => $url,
				'title'      => self::cut( sanitize_text_field( isset( $p['title'] ) ? (string) $p['title'] : '' ), 255 ),
				'status'     => '' === $error ? 'ok' : 'error',
				'error'      => $error,
				'violations' => count( $viol ),
				'nodes'      => $nodes,
				'critical'   => $counts['critical'],
				'serious'    => $counts['serious'],
				'moderate'   => $counts['moderate'],
				'minor'      => $counts['minor'],
				'passes'     => isset( $p['passes'] ) ? min( 100000, absint( $p['passes'] ) ) : 0,
				'incomplete' => isset( $p['incomplete'] ) ? min( 100000, absint( $p['incomplete'] ) ) : 0,
				'results'    => $viol,
				'scanned_at' => Repository::now(),
			)
		);
		Repository::bump_done( $run_id );
		$run = Repository::run( $run_id );
		if ( $run && $run['done'] >= $run['total'] ) {
			self::finish( $run_id );
			$run = Repository::run( $run_id );
		}
		return $run;
	}

	/**
	 * Sanitize one axe violation.
	 *
	 * @param mixed $v Raw.
	 * @return array|null
	 */
	private static function clean_violation( $v ) {
		if ( ! is_array( $v ) || empty( $v['id'] ) ) {
			return null;
		}
		$id = strtolower( preg_replace( '/[^a-z0-9\-]/i', '', (string) $v['id'] ) );
		if ( '' === $id ) {
			return null;
		}
		$impact = isset( $v['impact'] ) && in_array( $v['impact'], self::IMPACTS, true ) ? $v['impact'] : 'minor';
		$wcag   = array();
		$level  = '';
		foreach ( isset( $v['tags'] ) ? (array) $v['tags'] : array() as $tag ) {
			$tag = strtolower( (string) $tag );
			if ( preg_match( '/^wcag(\d)(\d)(\d{1,2})$/', $tag, $m ) ) {
				$wcag[] = $m[1] . '.' . $m[2] . '.' . $m[3];
			} elseif ( preg_match( '/^wcag(2|21|22)(a|aa|aaa)$/', $tag, $m ) ) {
				$level = strtoupper( $m[2] );
			} elseif ( 'best-practice' === $tag && '' === $level ) {
				$level = 'BP';
			}
		}
		$nodes = array();
		foreach ( array_slice( isset( $v['nodes'] ) ? (array) $v['nodes'] : array(), 0, 25 ) as $n ) {
			if ( ! is_array( $n ) ) {
				continue;
			}
			$target  = isset( $n['target'] ) ? implode( ' ', array_map( 'strval', array_filter( (array) $n['target'], 'is_scalar' ) ) ) : '';
			$html    = isset( $n['html'] ) ? (string) $n['html'] : '';
			$html    = class_exists( Redactor::class ) ? Redactor::redact_string( $html ) : $html;
			$nodes[] = array(
				'target'  => self::cut( wp_check_invalid_utf8( $target ), 400 ),
				'html'    => self::cut( wp_check_invalid_utf8( $html ), 400 ),
				'summary' => self::cut( sanitize_textarea_field( isset( $n['failureSummary'] ) ? (string) $n['failureSummary'] : '' ), 600 ),
			);
		}
		$count = isset( $v['count'] ) ? absint( $v['count'] ) : count( $nodes );
		return array(
			'id'     => $id,
			'impact' => $impact,
			'help'   => self::cut( sanitize_text_field( isset( $v['help'] ) ? (string) $v['help'] : '' ), 250 ),
			'wcag'   => array_slice( array_values( array_unique( $wcag ) ), 0, 6 ),
			'level'  => $level,
			'count'  => max( count( $nodes ), min( 10000, $count ) ),
			'nodes'  => $nodes,
		);
	}

	/**
	 * Close a run and compute its summary.
	 *
	 * @param int  $run_id   Run id.
	 * @param bool $complete Whether every page was handled (false = stopped early).
	 * @return array|null
	 */
	public static function finish( $run_id, $complete = true ) {
		$run = Repository::run( $run_id );
		if ( ! $run || 'a11y' !== $run['kind'] ) {
			return null;
		}
		if ( 'running' !== $run['status'] ) {
			return $run;
		}
		$pages  = Repository::run_pages( 'a11y', $run_id, 'id, url, status, violations, nodes, critical, serious, moderate, minor, results' );
		$totals = array(
			'pages'    => 0,
			'failed'   => 0,
			'clean'    => 0,
			'rules'    => 0,
			'nodes'    => 0,
			'critical' => 0,
			'serious'  => 0,
			'moderate' => 0,
			'minor'    => 0,
		);
		$rules  = array();
		foreach ( $pages as $page ) {
			++$totals['pages'];
			if ( 'ok' !== $page['status'] ) {
				++$totals['failed'];
				continue;
			}
			if ( 0 === (int) $page['critical'] + (int) $page['serious'] ) {
				++$totals['clean'];
			}
			$totals['nodes'] += (int) $page['nodes'];
			foreach ( self::IMPACTS as $i ) {
				$totals[ $i ] += (int) $page[ $i ];
			}
			$results = json_decode( (string) $page['results'], true );
			foreach ( is_array( $results ) ? $results : array() as $v ) {
				$rid = $v['id'];
				if ( ! isset( $rules[ $rid ] ) ) {
					$rules[ $rid ] = array(
						'id'     => $rid,
						'impact' => $v['impact'],
						'help'   => $v['help'],
						'wcag'   => $v['wcag'],
						'level'  => isset( $v['level'] ) ? $v['level'] : '',
						'pages'  => 0,
						'nodes'  => 0,
					);
				}
				++$rules[ $rid ]['pages'];
				$rules[ $rid ]['nodes'] += (int) $v['count'];
			}
		}
		$totals['rules'] = count( $rules );
		$rules           = array_values( $rules );
		usort(
			$rules,
			static function ( $a, $b ) {
				$ia = array_search( $a['impact'], self::IMPACTS, true );
				$ib = array_search( $b['impact'], self::IMPACTS, true );
				return $ia === $ib ? $b['pages'] - $a['pages'] : $ia - $ib;
			}
		);
		$summary            = $run['summary'];
		$summary['totals']  = $totals;
		$summary['rules']   = array_slice( $rules, 0, 80 );
		$summary['partial'] = ! $complete;
		Repository::update_run(
			$run_id,
			array(
				'status'      => 'done',
				'finished_at' => Repository::now(),
				'summary'     => $summary,
			)
		);
		Feature::emit( 'audits.a11y.completed', $totals );
		return Repository::run( $run_id );
	}

	/**
	 * Cut a string.
	 *
	 * @param string $s   Text.
	 * @param int    $max Max.
	 * @return string
	 */
	private static function cut( $s, $max ) {
		$s = (string) $s;
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max, 'UTF-8' ) : substr( $s, 0, $max );
	}
}
