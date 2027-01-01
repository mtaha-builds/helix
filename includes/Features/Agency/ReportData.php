<?php
/**
 * Client report data: collects real site data into renderer-neutral sections.
 *
 * @package Helix
 */

namespace Helix\Features\Agency;

use Helix\Core\Schema;
use Helix\Diagnostics\Pillars;
use Helix\Issues\IssueRepository;
use Helix\Issues\SeverityManager;

defined( 'ABSPATH' ) || exit;

/**
 * Builds { meta, sections } for a client report.
 */
final class ReportData {

	/**
	 * Built-in sections in display order.
	 *
	 * @return array id => [ title, description ]
	 */
	public static function catalog() {
		return array(
			'summary'         => array( __( 'Client summary', 'helix' ), __( 'A short plain-language overview. Uses your text, or a generated one from the numbers below.', 'helix' ) ),
			'rating'          => array( __( 'Health rating', 'helix' ), __( 'Latest health score, change over the period and open issues per severity.', 'helix' ) ),
			'top_issues'      => array( __( 'Top issues', 'helix' ), __( 'The most severe open issues right now.', 'helix' ) ),
			'fixed'           => array( __( 'Fixed this period', 'helix' ), __( 'Issues marked resolved during the reporting period.', 'helix' ) ),
			'security'        => array( __( 'Security', 'helix' ), __( 'Open security issues and known component vulnerabilities.', 'helix' ) ),
			'speed'           => array( __( 'Speed', 'helix' ), __( 'Open performance issues and the latest performance metrics.', 'helix' ) ),
			'updates'         => array( __( 'Updates', 'helix' ), __( 'Updates recorded during the period and updates still pending.', 'helix' ) ),
			'content'         => array( __( 'Content', 'helix' ), __( 'Posts and pages published during the period and open content issues.', 'helix' ) ),
			'recommendations' => array( __( 'Recommendations', 'helix' ), __( 'Next steps taken from the highest-impact open issues.', 'helix' ) ),
		);
	}

	/**
	 * Sections offered to the builder (built-in + registered by features).
	 *
	 * @return array [ { id, title, description, source } ]
	 */
	public static function available() {
		$out = array();
		foreach ( self::catalog() as $id => $info ) {
			$out[] = array(
				'id'          => $id,
				'title'       => $info[0],
				'description' => $info[1],
				'source'      => 'agency',
			);
		}
		$extra = self::extra_sections(
			array(
				'start'    => gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ),
				'end'      => gmdate( 'Y-m-d H:i:s' ),
				'selected' => array(),
				'probe'    => true,
			)
		);
		foreach ( $extra as $id => $section ) {
			$out[] = array(
				'id'          => $id,
				'title'       => $section['title'],
				'description' => isset( $section['description'] ) ? (string) $section['description'] : '',
				'source'      => 'feature',
			);
		}
		return $out;
	}

	/**
	 * Sanitise a report configuration.
	 *
	 * @param array $in Raw.
	 * @return array title, sections, period, start, end, summary, issue_limit, template_id.
	 */
	public static function config( array $in ) {
		$known    = wp_list_pluck( self::available(), 'id' );
		$sections = array();
		$raw      = isset( $in['sections'] ) ? $in['sections'] : array_keys( self::catalog() );
		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}
		foreach ( (array) $raw as $id ) {
			$id = sanitize_key( (string) $id );
			if ( in_array( $id, $known, true ) && ! in_array( $id, $sections, true ) ) {
				$sections[] = $id;
			}
		}
		$period = isset( $in['period'] ) ? sanitize_key( (string) $in['period'] ) : '30d';
		if ( ! in_array( $period, array( '7d', '30d', '90d', 'since_last', 'custom' ), true ) ) {
			$period = '30d';
		}
		$title = isset( $in['title'] ) ? substr( sanitize_text_field( (string) $in['title'] ), 0, 150 ) : '';
		return array(
			'title'       => '' !== $title ? $title : __( 'Website care report', 'helix' ),
			'sections'    => $sections,
			'period'      => $period,
			'start'       => isset( $in['start'] ) ? sanitize_text_field( (string) $in['start'] ) : '',
			'end'         => isset( $in['end'] ) ? sanitize_text_field( (string) $in['end'] ) : '',
			'summary'     => isset( $in['summary'] ) ? substr( sanitize_textarea_field( (string) $in['summary'] ), 0, 3000 ) : '',
			'issue_limit' => isset( $in['issue_limit'] ) ? max( 3, min( 25, (int) $in['issue_limit'] ) ) : 8,
			'template_id' => isset( $in['template_id'] ) ? absint( $in['template_id'] ) : 0,
		);
	}

	/**
	 * Resolve the reporting window (UTC).
	 *
	 * @param array $cfg Config.
	 * @return array [ start, end ] as Y-m-d H:i:s.
	 */
	public static function window( array $cfg ) {
		$now = time();
		$end = gmdate( 'Y-m-d H:i:s', $now );
		switch ( $cfg['period'] ) {
			case '7d':
				return array( gmdate( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS ), $end );
			case '90d':
				return array( gmdate( 'Y-m-d H:i:s', $now - 90 * DAY_IN_SECONDS ), $end );
			case 'since_last':
				$last = Repo::last_report_at( (int) $cfg['template_id'] );
				return array( $last ? $last : gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS ), $end );
			case 'custom':
				$s = strtotime( (string) $cfg['start'] . ' 00:00:00 UTC' );
				$e = strtotime( (string) $cfg['end'] . ' 23:59:59 UTC' );
				if ( $s && $e && $s < $e && $e - $s <= 366 * DAY_IN_SECONDS ) {
					return array( gmdate( 'Y-m-d H:i:s', $s ), gmdate( 'Y-m-d H:i:s', min( $e, $now ) ) );
				}
				return array( gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS ), $end );
			default:
				return array( gmdate( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS ), $end );
		}
	}

	/**
	 * Build the report.
	 *
	 * @param array $cfg Config from config().
	 * @return array meta, sections.
	 */
	public static function build( array $cfg ) {
		list( $start, $end ) = self::window( $cfg );
		$brand               = WhiteLabel::brand();
		$ctx                 = self::context( $start, $end, (int) $cfg['issue_limit'] );
		$sections            = array();
		$extra               = null;
		foreach ( $cfg['sections'] as $id ) {
			$method = 'section_' . $id;
			if ( method_exists( __CLASS__, $method ) ) {
				$section = self::$method( $ctx, $cfg );
			} else {
				if ( null === $extra ) {
					$extra = self::extra_sections(
						array(
							'start'    => $start,
							'end'      => $end,
							'selected' => $cfg['sections'],
						)
					);
				}
				$section = isset( $extra[ $id ] ) ? $extra[ $id ] : null;
			}
			if ( $section ) {
				$section['id'] = $id;
				$sections[]    = $section;
			}
		}
		return array(
			'meta'     => array(
				'title'        => $cfg['title'],
				'site_name'    => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'site_url'     => home_url( '/' ),
				'period_start' => $start,
				'period_end'   => $end,
				'period_label' => self::period_label( $start, $end ),
				'generated_at' => gmdate( 'Y-m-d H:i:s' ),
				'generated'    => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
				'brand'        => array(
					'name'        => $brand['name'],
					'url'         => $brand['url'],
					'logo'        => $brand['logo'],
					'accent'      => $brand['accent'] ? $brand['accent'] : '#0f5e5a',
					'hide'        => $brand['hide_reports'],
					'footer'      => $brand['footer'],
					'show_credit' => ! empty( $brand['show_credit'] ),
				),
				'score'        => $ctx['score'],
			),
			'sections' => $sections,
		);
	}

	/**
	 * Human period label in the site timezone.
	 *
	 * @param string $start UTC.
	 * @param string $end   UTC.
	 * @return string
	 */
	public static function period_label( $start, $end ) {
		$fmt = get_option( 'date_format' );
		return wp_date( $fmt, strtotime( $start . ' UTC' ) ) . ' – ' . wp_date( $fmt, strtotime( $end . ' UTC' ) );
	}

	/**
	 * Shared data for sections (queried once).
	 *
	 * @param string $start Start.
	 * @param string $end   End.
	 * @param int    $limit Issue list limit.
	 * @return array
	 */
	private static function context( $start, $end, $limit ) {
		global $wpdb;
		$snap_t = Schema::table( 'snapshots' );
		$iss_t  = Schema::table( 'issues' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$latest = $wpdb->get_row( $wpdb->prepare( "SELECT id, number, health_score, overall_status, completed_at FROM {$snap_t} WHERE status = 'complete' AND completed_at <= %s ORDER BY completed_at DESC LIMIT 1", $end ), ARRAY_A );
		$before = $wpdb->get_row( $wpdb->prepare( "SELECT id, health_score, completed_at FROM {$snap_t} WHERE status = 'complete' AND completed_at < %s ORDER BY completed_at DESC LIMIT 1", $start ), ARRAY_A );
		if ( ! $before ) {
			$before = $wpdb->get_row( $wpdb->prepare( "SELECT id, health_score, completed_at FROM {$snap_t} WHERE status = 'complete' AND completed_at >= %s AND completed_at <= %s ORDER BY completed_at ASC LIMIT 1", $start, $end ), ARRAY_A );
		}
		$scans = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$snap_t} WHERE status = 'complete' AND completed_at >= %s AND completed_at <= %s", $start, $end ) );

		$open_statuses = SeverityManager::OPEN_STATUSES;
		$in            = implode( ',', array_fill( 0, count( $open_statuses ), '%s' ) );
		$counts_rows   = $wpdb->get_results( $wpdb->prepare( "SELECT severity, pillar, COUNT(*) AS n FROM {$iss_t} WHERE status IN ({$in}) GROUP BY severity, pillar", $open_statuses ), ARRAY_A );
		$fixed_rows    = $wpdb->get_results( $wpdb->prepare( "SELECT id, number, title, severity, pillar, category, check_slug, resolved_at FROM {$iss_t} WHERE status = 'resolved' AND resolved_at >= %s AND resolved_at <= %s ORDER BY resolved_at DESC LIMIT 200", $start, $end ), ARRAY_A );
		$fixed_total   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$iss_t} WHERE status = 'resolved' AND resolved_at >= %s AND resolved_at <= %s", $start, $end ) );
		$new_total     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$iss_t} WHERE first_detected >= %s AND first_detected <= %s", $start, $end ) );
		// phpcs:enable

		$by_sev    = array_fill_keys( SeverityManager::SEVERITIES, 0 );
		$by_pillar = array();
		foreach ( (array) $counts_rows as $row ) {
			$sev             = isset( $by_sev[ $row['severity'] ] ) ? $row['severity'] : 'info';
			$pillar          = '' !== (string) $row['pillar'] ? (string) $row['pillar'] : 'reliability';
			$by_sev[ $sev ] += (int) $row['n'];
			if ( ! isset( $by_pillar[ $pillar ] ) ) {
				$by_pillar[ $pillar ] = array_fill_keys( SeverityManager::SEVERITIES, 0 );
			}
			$by_pillar[ $pillar ][ $sev ] += (int) $row['n'];
		}

		$top  = IssueRepository::query(
			array(
				'status'   => 'active',
				'orderby'  => 'severity',
				'order'    => 'asc',
				'per_page' => 60,
			)
		);
		$open = array();
		foreach ( (array) $top['items'] as $row ) {
			$open[] = IssueRepository::to_api( $row );
		}
		usort(
			$open,
			static function ( $a, $b ) {
				$r = SeverityManager::rank( $a['severity'] ) - SeverityManager::rank( $b['severity'] );
				return 0 !== $r ? $r : strcmp( (string) $b['last_detected'], (string) $a['last_detected'] );
			}
		);

		$metrics = apply_filters( 'helix_pillar_metrics', array() );

		return array(
			'start'      => $start,
			'end'        => $end,
			'limit'      => $limit,
			'latest'     => $latest,
			'before'     => $before,
			'score'      => $latest && null !== $latest['health_score'] ? (int) $latest['health_score'] : null,
			'scans'      => $scans,
			'by_sev'     => $by_sev,
			'by_pillar'  => $by_pillar,
			'open'       => $open,
			'open_total' => array_sum( $by_sev ),
			'fixed'      => (array) $fixed_rows,
			'fixed_n'    => $fixed_total,
			'new_n'      => $new_total,
			'metrics'    => is_array( $metrics ) ? $metrics : array(),
		);
	}

	/**
	 * Sections contributed by other features.
	 *
	 * @param array $context Context.
	 * @return array id => section.
	 */
	private static function extra_sections( array $context ) {
		$raw = apply_filters( 'helix_report_sections', array(), $context );
		$out = array();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $id => $section ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id || isset( self::catalog()[ $id ] ) || ! is_array( $section ) || empty( $section['title'] ) ) {
				continue;
			}
			$out[ $id ] = array(
				'title'       => sanitize_text_field( (string) $section['title'] ),
				'description' => isset( $section['description'] ) ? sanitize_text_field( (string) $section['description'] ) : '',
				'blocks'      => self::clean_blocks( isset( $section['blocks'] ) ? (array) $section['blocks'] : array() ),
			);
		}
		return $out;
	}

	/**
	 * Keep only known block shapes with plain-text values.
	 *
	 * @param array $blocks Blocks.
	 * @return array
	 */
	private static function clean_blocks( array $blocks ) {
		$out = array();
		$t   = static function ( $v ) {
			return is_scalar( $v ) ? wp_strip_all_tags( (string) $v ) : '';
		};
		foreach ( array_slice( $blocks, 0, 30 ) as $b ) {
			if ( ! is_array( $b ) || empty( $b['type'] ) ) {
				continue;
			}
			switch ( $b['type'] ) {
				case 'paragraph':
					$out[] = array(
						'type' => 'paragraph',
						'text' => $t( isset( $b['text'] ) ? $b['text'] : '' ),
					);
					break;
				case 'list':
					$out[] = array(
						'type'  => 'list',
						'items' => array_map( $t, array_slice( (array) ( isset( $b['items'] ) ? $b['items'] : array() ), 0, 50 ) ),
					);
					break;
				case 'kv':
				case 'stats':
					$key   = 'kv' === $b['type'] ? 'pairs' : 'items';
					$pairs = array();
					foreach ( array_slice( (array) ( isset( $b[ $key ] ) ? $b[ $key ] : array() ), 0, 30 ) as $p ) {
						if ( is_array( $p ) ) {
							$pairs[] = array_map( $t, array_values( $p ) );
						}
					}
					$out[] = array(
						'type' => $b['type'],
						$key   => $pairs,
					);
					break;
				case 'table':
					$rows = array();
					foreach ( array_slice( (array) ( isset( $b['rows'] ) ? $b['rows'] : array() ), 0, 200 ) as $r ) {
						$rows[] = array_map( $t, array_values( (array) $r ) );
					}
					$out[] = array(
						'type'    => 'table',
						'columns' => array_map( $t, array_values( (array) ( isset( $b['columns'] ) ? $b['columns'] : array() ) ) ),
						'rows'    => $rows,
					);
					break;
			}
		}
		return $out;
	}

	/**
	 * Severity label.
	 *
	 * @param string $s Severity.
	 * @return string
	 */
	public static function sev( $s ) {
		$labels = array(
			'critical' => __( 'Critical', 'helix' ),
			'high'     => __( 'High', 'helix' ),
			'medium'   => __( 'Medium', 'helix' ),
			'low'      => __( 'Low', 'helix' ),
			'info'     => __( 'Info', 'helix' ),
		);
		return isset( $labels[ $s ] ) ? $labels[ $s ] : ucfirst( (string) $s );
	}

	/**
	 * Pillar label.
	 *
	 * @param string $p Pillar.
	 * @return string
	 */
	private static function pillar( $p ) {
		$labels = Pillars::labels();
		return isset( $labels[ $p ] ) ? $labels[ $p ] : ucfirst( (string) $p );
	}

	/**
	 * Issue rows for a table.
	 *
	 * @param array $issues Issues (API shape).
	 * @param int   $limit  Limit.
	 * @return array
	 */
	private static function issue_rows( array $issues, $limit ) {
		$rows = array();
		foreach ( array_slice( $issues, 0, $limit ) as $i ) {
			$rows[] = array( (string) $i['number'], (string) $i['title'], self::sev( $i['severity'] ), self::pillar( $i['pillar'] ) );
		}
		return $rows;
	}

	/**
	 * Open issues of a pillar.
	 *
	 * @param array  $ctx    Context.
	 * @param string $pillar Pillar.
	 * @return array
	 */
	private static function open_in( array $ctx, $pillar ) {
		return array_values(
			array_filter(
				$ctx['open'],
				static function ( $i ) use ( $pillar ) {
					return $i['pillar'] === $pillar;
				}
			)
		);
	}

	/**
	 * Pillar metrics as stats.
	 *
	 * @param array  $ctx    Context.
	 * @param string $pillar Pillar.
	 * @return array
	 */
	private static function metric_stats( array $ctx, $pillar ) {
		$items = array();
		if ( empty( $ctx['metrics'][ $pillar ] ) || ! is_array( $ctx['metrics'][ $pillar ] ) ) {
			return $items;
		}
		foreach ( array_slice( $ctx['metrics'][ $pillar ], 0, 6 ) as $m ) {
			if ( is_array( $m ) && isset( $m['label'], $m['value'] ) && is_scalar( $m['value'] ) ) {
				$items[] = array( (string) $m['label'], (string) $m['value'], isset( $m['detail'] ) ? (string) $m['detail'] : '' );
			}
		}
		return $items;
	}

	/**
	 * Sum of a pillar's open issues.
	 *
	 * @param array  $ctx    Context.
	 * @param string $pillar Pillar.
	 * @return int
	 */
	private static function pillar_open( array $ctx, $pillar ) {
		return isset( $ctx['by_pillar'][ $pillar ] ) ? (int) array_sum( $ctx['by_pillar'][ $pillar ] ) : 0;
	}

	/**
	 * Client summary.
	 *
	 * @param array $ctx Context.
	 * @param array $cfg Config.
	 * @return array
	 */
	private static function section_summary( array $ctx, array $cfg ) {
		$text = trim( (string) $cfg['summary'] );
		if ( '' === $text ) {
			$parts = array();
			if ( null !== $ctx['score'] ) {
				/* translators: %d: health score */
				$parts[] = sprintf( __( 'The site currently scores %d out of 100 on the Helix health check.', 'helix' ), $ctx['score'] );
			} else {
				$parts[] = __( 'No completed health scan is available yet, so this report has no score.', 'helix' );
			}
			/* translators: 1: fixed issues, 2: new issues */
			$parts[] = sprintf( __( 'During this period %1$d issues were resolved and %2$d new ones were detected.', 'helix' ), $ctx['fixed_n'], $ctx['new_n'] );
			$urgent  = $ctx['by_sev']['critical'] + $ctx['by_sev']['high'];
			if ( $urgent > 0 ) {
				/* translators: %d: count */
				$parts[] = sprintf( _n( '%d open issue is rated critical or high and should be handled first.', '%d open issues are rated critical or high and should be handled first.', $urgent, 'helix' ), $urgent );
			} elseif ( $ctx['open_total'] > 0 ) {
				$parts[] = __( 'No critical or high issues are open.', 'helix' );
			} else {
				$parts[] = __( 'There are no open issues.', 'helix' );
			}
			$text = implode( ' ', $parts );
		}
		$blocks = array();
		foreach ( preg_split( "/\n\s*\n/", $text ) as $p ) {
			$p = trim( $p );
			if ( '' !== $p ) {
				$blocks[] = array(
					'type' => 'paragraph',
					'text' => $p,
				);
			}
		}
		return array(
			'title'  => __( 'Summary', 'helix' ),
			'blocks' => $blocks,
		);
	}

	/**
	 * Rating.
	 *
	 * @param array $ctx Context.
	 * @return array
	 */
	private static function section_rating( array $ctx ) {
		$score  = $ctx['score'];
		$before = $ctx['before'] && null !== $ctx['before']['health_score'] ? (int) $ctx['before']['health_score'] : null;
		$change = '—';
		if ( null !== $score && null !== $before && (int) $ctx['before']['id'] !== (int) $ctx['latest']['id'] ) {
			$d      = $score - $before;
			$change = ( $d > 0 ? '+' : '' ) . $d;
		}
		$stats    = array(
			array( __( 'Health score', 'helix' ), null === $score ? __( 'No scan yet', 'helix' ) : $score . ' / 100', $ctx['latest'] ? SeverityManager::label( (string) $ctx['latest']['overall_status'] ) : '' ),
			array( __( 'Change in period', 'helix' ), $change, null === $before ? __( 'No earlier scan to compare', 'helix' ) : '' ),
			array( __( 'Open issues', 'helix' ), (string) $ctx['open_total'], '' ),
			array( __( 'Scans in period', 'helix' ), (string) $ctx['scans'], '' ),
		);
		$sev_rows = array();
		foreach ( $ctx['by_sev'] as $sev => $n ) {
			$sev_rows[] = array( self::sev( $sev ), (string) $n );
		}
		$pillar_rows = array();
		foreach ( Pillars::labels() as $p => $label ) {
			$n = self::pillar_open( $ctx, $p );
			if ( $n > 0 ) {
				$c             = $ctx['by_pillar'][ $p ];
				$pillar_rows[] = array( $label, (string) $n, (string) ( $c['critical'] + $c['high'] ) );
			}
		}
		$blocks = array(
			array(
				'type'  => 'stats',
				'items' => $stats,
			),
			array(
				'type'  => 'kv',
				'pairs' => $sev_rows,
			),
		);
		if ( $pillar_rows ) {
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'Area', 'helix' ), __( 'Open', 'helix' ), __( 'Critical + high', 'helix' ) ),
				'rows'    => $pillar_rows,
			);
		}
		return array(
			'title'  => __( 'Health rating', 'helix' ),
			'blocks' => $blocks,
		);
	}

	/**
	 * Top issues.
	 *
	 * @param array $ctx Context.
	 * @return array
	 */
	private static function section_top_issues( array $ctx ) {
		if ( ! $ctx['open'] ) {
			$blocks = array(
				array(
					'type' => 'paragraph',
					'text' => __( 'No open issues. Nothing needs attention right now.', 'helix' ),
				),
			);
		} else {
			$blocks = array(
				array(
					'type'    => 'table',
					'columns' => array( __( 'ID', 'helix' ), __( 'Issue', 'helix' ), __( 'Severity', 'helix' ), __( 'Area', 'helix' ) ),
					'rows'    => self::issue_rows( $ctx['open'], $ctx['limit'] ),
				),
			);
			if ( $ctx['open_total'] > $ctx['limit'] ) {
				$blocks[] = array(
					'type' => 'paragraph',
					/* translators: 1: shown, 2: total */
					'text' => sprintf( __( 'Showing the %1$d most severe of %2$d open issues.', 'helix' ), min( $ctx['limit'], count( $ctx['open'] ) ), $ctx['open_total'] ),
				);
			}
		}
		return array(
			'title'  => __( 'Top issues', 'helix' ),
			'blocks' => $blocks,
		);
	}

	/**
	 * Fixed issues.
	 *
	 * @param array $ctx Context.
	 * @return array
	 */
	private static function section_fixed( array $ctx ) {
		if ( ! $ctx['fixed'] ) {
			$blocks = array(
				array(
					'type' => 'paragraph',
					'text' => __( 'No issues were marked resolved during this period.', 'helix' ),
				),
			);
		} else {
			$rows = array();
			foreach ( array_slice( $ctx['fixed'], 0, 25 ) as $r ) {
				$rows[] = array( (string) $r['number'], (string) $r['title'], self::sev( $r['severity'] ), wp_date( get_option( 'date_format' ), strtotime( $r['resolved_at'] . ' UTC' ) ) );
			}
			$blocks = array(
				array(
					'type'    => 'table',
					'columns' => array( __( 'ID', 'helix' ), __( 'Issue', 'helix' ), __( 'Severity', 'helix' ), __( 'Resolved', 'helix' ) ),
					'rows'    => $rows,
				),
			);
			if ( $ctx['fixed_n'] > 25 ) {
				$blocks[] = array(
					'type' => 'paragraph',
					/* translators: %d: total */
					'text' => sprintf( __( '%d issues were resolved in total; the 25 most recent are listed.', 'helix' ), $ctx['fixed_n'] ),
				);
			}
		}
		return array(
			'title'  => __( 'Fixed this period', 'helix' ),
			'blocks' => $blocks,
		);
	}

	/**
	 * Security.
	 *
	 * @param array $ctx Context.
	 * @return array
	 */
	private static function section_security( array $ctx ) {
		$issues = self::open_in( $ctx, 'security' );
		$vulns  = apply_filters( 'helix_component_vulnerabilities', array() );
		$vulns  = is_array( $vulns ) ? array_values( array_filter( $vulns, 'is_array' ) ) : array();
		$blocks = array(
			array(
				'type'  => 'stats',
				'items' => array(
					array( __( 'Open security issues', 'helix' ), (string) self::pillar_open( $ctx, 'security' ), '' ),
					array( __( 'Known vulnerabilities', 'helix' ), (string) count( $vulns ), has_filter( 'helix_component_vulnerabilities' ) ? '' : __( 'No vulnerability source is enabled', 'helix' ) ),
				),
			),
		);
		if ( $issues ) {
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'ID', 'helix' ), __( 'Issue', 'helix' ), __( 'Severity', 'helix' ), __( 'Area', 'helix' ) ),
				'rows'    => self::issue_rows( $issues, 6 ),
			);
		}
		if ( $vulns ) {
			$rows = array();
			foreach ( array_slice( $vulns, 0, 10 ) as $v ) {
				$rows[] = array(
					isset( $v['component'] ) ? (string) $v['component'] : ( isset( $v['slug'] ) ? (string) $v['slug'] : '' ),
					isset( $v['title'] ) ? (string) $v['title'] : '',
					isset( $v['severity'] ) ? self::sev( (string) $v['severity'] ) : '',
				);
			}
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'Component', 'helix' ), __( 'Vulnerability', 'helix' ), __( 'Severity', 'helix' ) ),
				'rows'    => $rows,
			);
		}
		if ( ! $issues && ! $vulns ) {
			$blocks[] = array(
				'type' => 'paragraph',
				'text' => __( 'No open security issues were found by the latest scan.', 'helix' ),
			);
		}
		return array(
			'title'  => __( 'Security', 'helix' ),
			'blocks' => $blocks,
		);
	}

	/**
	 * Speed.
	 *
	 * @param array $ctx Context.
	 * @return array
	 */
	private static function section_speed( array $ctx ) {
		$issues = self::open_in( $ctx, 'performance' );
		$stats  = array_merge(
			array( array( __( 'Open performance issues', 'helix' ), (string) self::pillar_open( $ctx, 'performance' ), '' ) ),
			self::metric_stats( $ctx, 'performance' )
		);
		$blocks = array(
			array(
				'type'  => 'stats',
				'items' => $stats,
			),
		);
		if ( $issues ) {
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'ID', 'helix' ), __( 'Issue', 'helix' ), __( 'Severity', 'helix' ), __( 'Area', 'helix' ) ),
				'rows'    => self::issue_rows( $issues, 6 ),
			);
		} else {
			$blocks[] = array(
				'type' => 'paragraph',
				'text' => __( 'No open performance issues were found by the latest scan.', 'helix' ),
			);
		}
		return array(
			'title'  => __( 'Speed', 'helix' ),
			'blocks' => $blocks,
		);
	}

	/**
	 * Updates.
	 *
	 * @param array $ctx Context.
	 * @return array
	 */
	private static function section_updates( array $ctx ) {
		$done    = UpdateLog::in_period( $ctx['start'], $ctx['end'] );
		$pending = class_exists( '\Helix\Rest\OverviewController' ) ? \Helix\Rest\OverviewController::updates() : array();
		$core    = isset( $pending['core']['available'] ) && $pending['core']['available'];
		$plugins = isset( $pending['plugins'] ) ? (int) $pending['plugins'] : 0;
		$themes  = isset( $pending['themes'] ) ? (int) $pending['themes'] : 0;
		$blocks  = array(
			array(
				'type'  => 'stats',
				'items' => array(
					array( __( 'Updates recorded', 'helix' ), (string) count( $done ), '' ),
					array( __( 'Plugin updates pending', 'helix' ), (string) $plugins, '' ),
					array( __( 'Theme updates pending', 'helix' ), (string) $themes, '' ),
					array( __( 'WordPress update', 'helix' ), $core ? __( 'Available', 'helix' ) : __( 'Up to date', 'helix' ), \Helix\Helpers\Http::is_wpcom() ? __( 'Managed by WordPress.com', 'helix' ) : '' ),
				),
			),
		);
		if ( $done ) {
			$rows = array();
			foreach ( array_slice( $done, 0, 30 ) as $u ) {
				$rows[] = array( $u['label'], $u['kind'], $u['version'], wp_date( get_option( 'date_format' ), strtotime( $u['at'] . ' UTC' ) ) );
			}
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'Component', 'helix' ), __( 'Type', 'helix' ), __( 'Version', 'helix' ), __( 'Date', 'helix' ) ),
				'rows'    => $rows,
			);
		} else {
			$blocks[] = array(
				'type' => 'paragraph',
				'text' => __( 'No updates were recorded during this period. Updates applied by the host or before Helix was installed are not listed.', 'helix' ),
			);
		}
		return array(
			'title'  => __( 'Updates', 'helix' ),
			'blocks' => $blocks,
		);
	}

	/**
	 * Content.
	 *
	 * @param array $ctx Context.
	 * @return array
	 */
	private static function section_content( array $ctx ) {
		global $wpdb;
		$types = array_values( get_post_types( array( 'public' => true ), 'names' ) );
		$types = array_diff( $types, array( 'attachment' ) );
		$rows  = array();
		if ( $types ) {
			$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_type, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_date_gmt >= %s AND post_date_gmt <= %s AND post_type IN ({$in}) GROUP BY post_type", array_merge( array( $ctx['start'], $ctx['end'] ), $types ) ), ARRAY_A );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$modified = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post','page') AND post_modified_gmt >= %s AND post_modified_gmt <= %s AND post_date_gmt < %s", $ctx['start'], $ctx['end'], $ctx['start'] ) );
		$pairs    = array();
		$total    = 0;
		foreach ( (array) $rows as $r ) {
			$obj     = get_post_type_object( $r['post_type'] );
			$pairs[] = array( $obj ? $obj->labels->name : $r['post_type'], (string) (int) $r['n'] );
			$total  += (int) $r['n'];
		}
		$stats  = array_merge(
			array(
				array( __( 'Published in period', 'helix' ), (string) $total, '' ),
				array( __( 'Posts and pages updated', 'helix' ), (string) $modified, '' ),
				array( __( 'Open content issues', 'helix' ), (string) self::pillar_open( $ctx, 'content' ), '' ),
			),
			self::metric_stats( $ctx, 'content' )
		);
		$blocks = array(
			array(
				'type'  => 'stats',
				'items' => $stats,
			),
		);
		if ( $pairs ) {
			$blocks[] = array(
				'type'  => 'kv',
				'pairs' => $pairs,
			);
		}
		$issues = self::open_in( $ctx, 'content' );
		if ( $issues ) {
			$blocks[] = array(
				'type'    => 'table',
				'columns' => array( __( 'ID', 'helix' ), __( 'Issue', 'helix' ), __( 'Severity', 'helix' ), __( 'Area', 'helix' ) ),
				'rows'    => self::issue_rows( $issues, 6 ),
			);
		}
		return array(
			'title'  => __( 'Content', 'helix' ),
			'blocks' => $blocks,
		);
	}

	/**
	 * Recommendations.
	 *
	 * @param array $ctx Context.
	 * @return array
	 */
	private static function section_recommendations( array $ctx ) {
		$items = array();
		foreach ( $ctx['open'] as $i ) {
			if ( count( $items ) >= min( 8, $ctx['limit'] ) ) {
				break;
			}
			if ( 'info' === $i['severity'] ) {
				continue;
			}
			$rec = is_array( $i['recommendation'] ) ? $i['recommendation'] : array();
			$how = '';
			foreach ( array( 'how', 'what', 'suggested' ) as $k ) {
				if ( ! empty( $rec[ $k ] ) && is_string( $rec[ $k ] ) ) {
					$how = $rec[ $k ];
					break;
				}
			}
			$line    = $i['title'] . ( '' !== $how ? ' — ' . wp_strip_all_tags( $how ) : '' );
			$items[] = '[' . self::sev( $i['severity'] ) . '] ' . wp_html_excerpt( $line, 320, '…' );
		}
		$blocks = $items
			? array(
				array(
					'type'  => 'list',
					'items' => $items,
				),
			)
			: array(
				array(
					'type' => 'paragraph',
					'text' => __( 'No recommendations right now. Keep scanning regularly to stay ahead of new issues.', 'helix' ),
				),
			);
		return array(
			'title'  => __( 'Recommendations', 'helix' ),
			'blocks' => $blocks,
		);
	}
}
