<?php
/**
 * Plain-language client summary built from the site's Helix data.
 *
 * @package Helix
 */

namespace Helix\Features\Assistant;

use Helix\Diagnostics\Pillars;
use Helix\Knowledge\Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the summary as structured sections and as Markdown.
 */
final class Summary {

	/**
	 * Build the summary.
	 *
	 * @return array { generated_at, has_scan, sections[ {id,title,paragraphs[],items[]} ], markdown }
	 */
	public static function build() {
		$snaps    = SiteState::snapshots( 2 );
		$site     = get_bloginfo( 'name' );
		$sections = array();
		if ( ! $snaps ) {
			return array(
				'generated_at' => gmdate( 'c' ),
				'has_scan'     => false,
				'sections'     => array(),
				'markdown'     => '',
			);
		}
		$latest = $snaps[0];
		$prev   = isset( $snaps[1] ) ? $snaps[1] : null;
		$rating = SiteState::rating();
		$counts = SiteState::counts();
		$date   = wp_date( get_option( 'date_format' ), strtotime( $latest['created_at'] . ' UTC' ) );

		// Overview.
		$para = array();
		if ( null !== $rating['score'] ) {
			$para[] = $rating['grade']
				/* translators: 1: site name, 2: date, 3: score, 4: grade */
				? sprintf( __( 'We checked %1$s on %2$s. Its overall health score is %3$d out of 100 (grade %4$s).', 'helix' ), $site, $date, $rating['score'], $rating['grade'] )
				/* translators: 1: site name, 2: date, 3: score */
				: sprintf( __( 'We checked %1$s on %2$s. Its overall health score is %3$d out of 100.', 'helix' ), $site, $date, $rating['score'] );
		}
		if ( $prev && null !== $prev['health_score'] && null !== $latest['health_score'] ) {
			$d = (int) $latest['health_score'] - (int) $prev['health_score'];
			if ( 0 !== $d ) {
				$para[] = $d > 0
					/* translators: %d: points */
					? sprintf( _n( 'The latest scan scored %d point higher than the one before.', 'The latest scan scored %d points higher than the one before.', $d, 'helix' ), $d )
					/* translators: %d: points */
					: sprintf( _n( 'The latest scan scored %d point lower than the one before.', 'The latest scan scored %d points lower than the one before.', -$d, 'helix' ), -$d );
			} else {
				$para[] = __( 'The scan score is unchanged since the previous check.', 'helix' );
			}
		}
		$serious = $counts['severity']['critical'] + $counts['severity']['high'];
		$para[]  = 0 === $serious
			? __( 'No urgent problems were found.', 'helix' )
			/* translators: %d: number of urgent items */
			: sprintf( _n( '%d item needs attention soon.', '%d items need attention soon.', $serious, 'helix' ), $serious );
		$sections[] = array(
			'id'         => 'overview',
			'title'      => __( 'Overview', 'helix' ),
			'paragraphs' => $para,
			'items'      => array(),
		);

		// Areas.
		if ( $rating['pillars'] ) {
			$items = array();
			foreach ( $rating['pillars'] as $p ) {
				if ( null === $p['score'] ) {
					continue;
				}
				$word    = $p['score'] >= 90 ? __( 'good', 'helix' ) : ( $p['score'] >= 70 ? __( 'fair', 'helix' ) : __( 'needs work', 'helix' ) );
				$items[] = sprintf( '%s: %d / 100 (%s)', $p['label'], $p['score'], $word );
			}
			if ( $items ) {
				$sections[] = array(
					'id'         => 'areas',
					'title'      => __( 'By area', 'helix' ),
					'paragraphs' => array(),
					'items'      => $items,
				);
			}
		}

		// Needs attention.
		$open  = SiteState::open_issues( array( 'limit' => 40 ) );
		$items = array();
		foreach ( $open as $i ) {
			if ( ! in_array( $i['severity'], array( 'critical', 'high', 'medium' ), true ) ) {
				continue;
			}
			$g       = Registry::get( $i['code'] );
			$items[] = $g ? $g['title'] . ' — ' . $g['why'] : $i['title'];
			if ( count( $items ) >= 6 ) {
				break;
			}
		}
		$sections[] = array(
			'id'         => 'attention',
			'title'      => __( 'What needs attention', 'helix' ),
			'paragraphs' => $items ? array() : array( __( 'Nothing above low priority is open.', 'helix' ) ),
			'items'      => $items,
		);

		// Fixed.
		if ( $prev ) {
			$fixed = array();
			foreach ( SiteState::resolved_since( $prev['created_at'], 8 ) as $i ) {
				$g       = Registry::get( $i['code'] );
				$fixed[] = $g ? $g['title'] : $i['title'];
			}
			if ( $fixed ) {
				$sections[] = array(
					'id'         => 'fixed',
					'title'      => __( 'Fixed since last check', 'helix' ),
					'paragraphs' => array(),
					'items'      => $fixed,
				);
			}
		}

		// Next steps.
		$next = array();
		if ( $serious > 0 ) {
			$next[] = __( 'Fix the urgent items above first; most take minutes to an hour.', 'helix' );
		}
		if ( $counts['pillar']['maintenance'] > 0 ) {
			$next[] = __( 'Apply pending updates after a backup.', 'helix' );
		}
		$next[] = __( 'Keep a weekly scan running so new problems are caught early.', 'helix' );
		$env    = SiteState::environment();
		if ( $env['wpcom'] ) {
			$next[] = __( 'Hosting, core updates, SSL and backups are handled by WordPress.com.', 'helix' );
		}
		$sections[] = array(
			'id'         => 'next',
			'title'      => __( 'Recommended next steps', 'helix' ),
			'paragraphs' => array(),
			'items'      => $next,
		);

		return array(
			'generated_at' => gmdate( 'c' ),
			'has_scan'     => true,
			'sections'     => $sections,
			/* translators: %s: site name */
			'markdown'     => self::markdown( sprintf( __( 'Site health summary — %s', 'helix' ), $site ), $sections ),
		);
	}

	/**
	 * Markdown rendering.
	 *
	 * @param string $title    Title.
	 * @param array  $sections Sections.
	 * @return string
	 */
	public static function markdown( $title, array $sections ) {
		$out = '# ' . $title . "\n";
		foreach ( $sections as $s ) {
			$out .= "\n## " . $s['title'] . "\n\n";
			if ( $s['paragraphs'] ) {
				$out .= implode( ' ', $s['paragraphs'] ) . "\n";
			}
			foreach ( $s['items'] as $item ) {
				$out .= '- ' . $item . "\n";
			}
		}
		return $out;
	}

	/**
	 * Report section for helix_report_sections.
	 *
	 * @param array $sections Sections.
	 * @param array $context  Context.
	 * @return array
	 */
	public static function report_section( $sections, $context = array() ) {
		unset( $context );
		if ( ! is_array( $sections ) ) {
			$sections = array();
		}
		try {
			$sum = self::build();
		} catch ( \Throwable $e ) {
			return $sections;
		}
		if ( empty( $sum['has_scan'] ) ) {
			return $sections;
		}
		$blocks = array();
		foreach ( $sum['sections'] as $s ) {
			$blocks[] = array(
				'type' => 'paragraph',
				'text' => $s['paragraphs'] ? $s['title'] . ': ' . implode( ' ', $s['paragraphs'] ) : $s['title'],
			);
			if ( $s['items'] ) {
				$blocks[] = array(
					'type'  => 'list',
					'items' => $s['items'],
				);
			}
		}
		$sections['assistant_summary'] = array(
			'title'  => __( 'Plain-language summary', 'helix' ),
			'blocks' => $blocks,
		);
		return $sections;
	}

	/**
	 * Labels for pillars (kept for API consumers).
	 *
	 * @return array
	 */
	public static function pillar_labels() {
		return Pillars::labels();
	}
}
