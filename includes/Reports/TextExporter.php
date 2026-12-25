<?php
/**
 * Plain-text export.
 *
 * @package Helix
 */

namespace Helix\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Readable plain-text report (78 columns).
 */
final class TextExporter {

	/**
	 * MIME type.
	 */
	const MIME = 'text/plain; charset=utf-8';

	/**
	 * File extension.
	 */
	const EXT = 'txt';

	/**
	 * Line width.
	 */
	const WIDTH = 78;

	/**
	 * Export a report.
	 *
	 * @param array $report Report from ReportBuilder::build().
	 * @return string
	 */
	public static function export( array $report ) {
		$snap   = $report['snapshot'];
		$site   = $report['site'];
		$health = $report['health'];
		$l      = array();

		$l[] = str_repeat( '=', self::WIDTH );
		$l[] = self::center( __( 'HELIX SITE HEALTH REPORT', 'helix' ) );
		$l[] = self::center( (string) $site['name'] );
		$l[] = str_repeat( '=', self::WIDTH );
		$l[] = self::kv( __( 'Snapshot', 'helix' ), (string) $snap['number'] );
		$l[] = self::kv( __( 'Snapshot type', 'helix' ), (string) $snap['type'] );
		$l[] = self::kv( __( 'Scanned at', 'helix' ), self::date( $snap['completed_at'] ? $snap['completed_at'] : $snap['created_at'] ) );
		$l[] = self::kv( __( 'Report generated', 'helix' ), self::date( $report['generated_at'] ) );
		$l[] = self::kv( __( 'Generator', 'helix' ), 'Helix ' . $report['generator']['version'] . ' (report format ' . $report['report_version'] . ')' );
		$l[] = '';

		// A. Website information.
		$l   = array_merge( $l, self::section( 'A', __( 'Website information', 'helix' ) ) );
		$l[] = self::kv( __( 'Site name', 'helix' ), $site['name'] );
		$l[] = self::kv( __( 'Site URL', 'helix' ), $site['url'] );
		$l[] = self::kv( __( 'WordPress', 'helix' ), $site['wp'] );
		$l[] = self::kv( __( 'PHP', 'helix' ), $site['php'] );
		$l[] = self::kv( __( 'Active theme', 'helix' ), trim( $site['theme'] . ' ' . $site['theme_version'] ) );
		$l[] = self::kv( __( 'Active plugins', 'helix' ), (string) $site['active_plugins'] );
		$l[] = self::kv( __( 'Web server', 'helix' ), '' !== $site['server'] ? $site['server'] : __( 'Not available', 'helix' ) );
		$l[] = self::kv( __( 'Environment', 'helix' ), $site['environment'] );
		$l[] = self::kv( __( 'Multisite', 'helix' ), $site['multisite'] ? __( 'Yes', 'helix' ) : __( 'No', 'helix' ) );
		$l[] = '';

		// B. Health summary.
		$l   = array_merge( $l, self::section( 'B', __( 'Health summary', 'helix' ) ) );
		$l[] = self::kv( __( 'Health score', 'helix' ), null === $health['score'] ? __( 'Not available', 'helix' ) : $health['score'] . ' / 100' );
		$l[] = self::kv( __( 'Overall status', 'helix' ), $health['status_label'] );
		$l[] = self::kv( __( 'Checks run', 'helix' ), (string) $health['total_checks'] );
		/* translators: 1: passed, 2: warnings, 3: failed, 4: skipped/not applicable */
		$l[]    = self::kv( __( 'Check results', 'helix' ), sprintf( __( '%1$d passed, %2$d warnings, %3$d failed, %4$d skipped or not applicable', 'helix' ), $health['passed'], $health['warnings'], $health['failed'], $health['skipped'] ) );
		$l[]    = self::kv( __( 'Open issues', 'helix' ), (string) $health['open_issues'] );
		$counts = array();
		foreach ( $health['counts'] as $sev => $n ) {
			$counts[] = ReportBuilder::severity_label( $sev ) . ' ' . (int) $n;
		}
		$l[] = self::kv( __( 'By severity', 'helix' ), implode( ' | ', $counts ) );
		$l[] = self::kv( __( 'Modules scanned', 'helix' ), implode( ', ', (array) $health['modules'] ) );
		$l[] = '';

		// C. Technical environment.
		$l = array_merge( $l, self::section( 'C', __( 'Technical environment', 'helix' ) ) );
		foreach ( $report['environment']['groups'] as $group ) {
			$l[] = '  ' . $group['title'];
			foreach ( $group['rows'] as $row ) {
				$l[] = self::kv( $row[0], $row[1], 4 );
			}
			$l[] = '';
		}
		foreach ( array(
			'plugins' => __( 'Plugins', 'helix' ),
			'themes'  => __( 'Themes', 'helix' ),
		) as $key => $title ) {
			$items = $report['environment'][ $key ];
			$l[]   = '  ' . $title . ' (' . count( $items ) . ')';
			foreach ( $items as $item ) {
				$state = $item['active'] ? __( 'active', 'helix' ) : __( 'inactive', 'helix' );
				$l     = array_merge( $l, self::wrap( '- ' . $item['name'] . ' ' . $item['version'] . ' [' . $state . '] (' . $item['slug'] . ')', 4, 6 ) );
			}
			$l[] = '';
		}

		// D. Findings.
		$l = array_merge( $l, self::section( 'D', __( 'Findings', 'helix' ) ) );
		if ( empty( $report['findings']['groups'] ) ) {
			$l   = array_merge( $l, self::wrap( __( 'No open issues were recorded in this snapshot. This does not prove the site is free of problems; see the scan limitations below.', 'helix' ), 2 ) );
			$l[] = '';
		}
		foreach ( $report['findings']['groups'] as $group ) {
			$l[] = '  ' . strtoupper( $group['label'] ) . ' (' . $group['count'] . ')';
			$l[] = '  ' . str_repeat( '-', self::WIDTH - 2 );
			foreach ( $group['categories'] as $cat ) {
				$l[] = '  ' . $cat['label'] . ':';
				foreach ( $cat['issues'] as $issue ) {
					$l = array_merge( $l, self::issue( $issue ) );
				}
			}
			$l[] = '';
		}
		if ( ! empty( $report['excluded'] ) ) {
			$l[] = '  ' . __( 'Issues marked as ignored, false positive or accepted risk', 'helix' );
			foreach ( $report['excluded'] as $issue ) {
				$l = array_merge( $l, self::wrap( '- ' . $issue['number'] . ' [' . $issue['severity_label'] . ', ' . $issue['status_label'] . '] ' . $issue['title'], 4, 6 ) );
			}
			$l[] = '';
		}

		// E. Recommendations.
		$l = array_merge( $l, self::section( 'E', __( 'Recommendations', 'helix' ) ) );
		if ( empty( $report['recommendations'] ) ) {
			$l[] = '  ' . __( 'No recommendations.', 'helix' );
		}
		foreach ( $report['recommendations'] as $i => $rec ) {
			$l = array_merge( $l, self::wrap( ( $i + 1 ) . '. [' . $rec['priority_label'] . '] ' . $rec['issue'] . ' ' . $rec['title'], 2, 6 ) );
			foreach ( array(
				'how'       => __( 'How to fix', 'helix' ),
				'why'       => __( 'Why', 'helix' ),
				'current'   => __( 'Current', 'helix' ),
				'suggested' => __( 'Suggested', 'helix' ),
				'where'     => __( 'Where', 'helix' ),
			) as $key => $label ) {
				if ( '' !== $rec[ $key ] ) {
					$l = array_merge( $l, self::wrap( $label . ': ' . $rec[ $key ], 6, 8 ) );
				}
			}
			$flags = array();
			if ( $rec['developer_required'] ) {
				$flags[] = __( 'developer needed', 'helix' );
			}
			if ( $rec['hosting_access'] ) {
				$flags[] = __( 'hosting access needed', 'helix' );
			}
			if ( $flags ) {
				$l[] = '      ' . implode( ', ', $flags );
			}
		}
		$l[] = '';

		// F. Scan limitations.
		$l = array_merge( $l, self::section( 'F', __( 'Scan limitations', 'helix' ) ) );
		if ( empty( $report['limitations'] ) ) {
			$l[] = '  ' . __( 'Every check ran.', 'helix' );
		}
		foreach ( $report['limitations'] as $lim ) {
			$l = array_merge( $l, self::wrap( '- [' . ReportBuilder::check_status_label( $lim['status'] ) . '] ' . $lim['title'] . ': ' . $lim['note'], 2, 4 ) );
		}
		$l[] = '';

		$l[] = str_repeat( '-', self::WIDTH );
		foreach ( $report['notes'] as $note ) {
			$l = array_merge( $l, self::wrap( $note, 0 ) );
		}
		$l[] = '';

		return implode( "\n", $l ) . "\n";
	}

	/**
	 * Lines for one issue.
	 *
	 * @param array $issue Issue.
	 * @return string[]
	 */
	private static function issue( array $issue ) {
		$l    = array();
		$l    = array_merge( $l, self::wrap( '* ' . $issue['number'] . '  ' . $issue['title'], 4, 6 ) );
		$meta = sprintf(
			/* translators: 1: confidence, 2: status, 3: occurrences */
			__( 'Confidence: %1$s | Status: %2$s | Occurrences: %3$d', 'helix' ),
			$issue['confidence_label'],
			$issue['status_label'],
			$issue['occurrence_count']
		);
		$l[] = '      ' . $meta;
		/* translators: 1: first detected, 2: last detected */
		$l[] = '      ' . sprintf( __( 'First seen: %1$s | Last seen: %2$s', 'helix' ), self::date( $issue['first_detected'] ), self::date( $issue['last_detected'] ) );
		if ( '' !== $issue['file'] ) {
			$l = array_merge( $l, self::wrap( __( 'File:', 'helix' ) . ' ' . $issue['file'] . ( $issue['line'] > 0 ? ':' . $issue['line'] : '' ), 6, 8 ) );
		}
		if ( '' !== $issue['description'] ) {
			$l = array_merge( $l, self::wrap( $issue['description'], 6 ) );
		}
		$evidence = ReportBuilder::flatten_evidence( $issue['evidence'], '', 6 );
		if ( $evidence ) {
			$l[] = '      ' . __( 'Evidence:', 'helix' );
			foreach ( $evidence as $line ) {
				$l = array_merge( $l, self::wrap( '- ' . $line, 8, 10 ) );
			}
		}
		$rec = $issue['recommendation'];
		if ( ! empty( $rec['how'] ) && is_scalar( $rec['how'] ) ) {
			$l = array_merge( $l, self::wrap( __( 'Recommendation:', 'helix' ) . ' ' . $rec['how'], 6, 8 ) );
		}
		$l[] = '';
		return $l;
	}

	/**
	 * Section header lines.
	 *
	 * @param string $letter Letter.
	 * @param string $title  Title.
	 * @return string[]
	 */
	private static function section( $letter, $title ) {
		$text = $letter . '. ' . self::upper( $title );
		return array( $text, str_repeat( '-', min( self::WIDTH, self::len( $text ) ) ) );
	}

	/**
	 * "Label ...: value" line(s).
	 *
	 * @param string $label  Label.
	 * @param string $value  Value.
	 * @param int    $indent Indent.
	 * @return string
	 */
	private static function kv( $label, $value, $indent = 2 ) {
		$label = (string) $label;
		$pad   = max( 1, 24 - self::len( $label ) );
		$first = str_repeat( ' ', $indent ) . $label . ':' . str_repeat( ' ', $pad );
		$lines = self::wrap( (string) $value, 0, 0, self::WIDTH - self::len( $first ) );
		$out   = $first . array_shift( $lines );
		foreach ( $lines as $line ) {
			$out .= "\n" . str_repeat( ' ', self::len( $first ) ) . $line;
		}
		return $out;
	}

	/**
	 * Word-wrap with indent and hanging indent (multibyte safe).
	 *
	 * @param string   $text    Text.
	 * @param int      $indent  First-line indent.
	 * @param int|null $hanging Continuation indent (default = indent).
	 * @param int|null $width   Width (default WIDTH − indent).
	 * @return string[]
	 */
	private static function wrap( $text, $indent = 0, $hanging = null, $width = null ) {
		$hanging = null === $hanging ? $indent : $hanging;
		$out     = array();
		foreach ( explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", (string) $text ) ) as $para ) {
			$words = preg_split( '/ +/u', trim( $para ) );
			$line  = '';
			$first = empty( $out );
			foreach ( (array) $words as $word ) {
				$max = null !== $width ? $width : self::WIDTH - ( $first ? $indent : $hanging );
				while ( self::len( $word ) > $max ) {
					if ( '' !== $line ) {
						$out[] = str_repeat( ' ', $first ? $indent : $hanging ) . $line;
						$line  = '';
						$first = false;
						$max   = null !== $width ? $width : self::WIDTH - $hanging;
					}
					$out[] = str_repeat( ' ', $first ? $indent : $hanging ) . self::sub( $word, 0, $max );
					$word  = self::sub( $word, $max );
					$first = false;
					$max   = null !== $width ? $width : self::WIDTH - $hanging;
				}
				if ( '' === $line ) {
					$line = $word;
				} elseif ( self::len( $line ) + 1 + self::len( $word ) <= $max ) {
					$line .= ' ' . $word;
				} else {
					$out[] = str_repeat( ' ', $first ? $indent : $hanging ) . $line;
					$line  = $word;
					$first = false;
				}
			}
			$out[] = str_repeat( ' ', $first ? $indent : $hanging ) . $line;
		}
		if ( null !== $width ) {
			// Callers that pass a width handle indentation themselves.
			return array_map( 'ltrim', $out );
		}
		return $out;
	}

	/**
	 * Centred line.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function center( $text ) {
		$pad = max( 0, (int) floor( ( self::WIDTH - self::len( $text ) ) / 2 ) );
		return str_repeat( ' ', $pad ) . $text;
	}

	/**
	 * Multibyte length.
	 *
	 * @param string $s String.
	 * @return int
	 */
	private static function len( $s ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $s, 'UTF-8' ) : strlen( (string) $s );
	}

	/**
	 * Multibyte substring.
	 *
	 * @param string   $s     String.
	 * @param int      $start Start.
	 * @param int|null $len   Length.
	 * @return string
	 */
	private static function sub( $s, $start, $len = null ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( (string) $s, $start, $len, 'UTF-8' );
		}
		return null === $len ? substr( (string) $s, $start ) : substr( (string) $s, $start, $len );
	}

	/**
	 * Multibyte upper case.
	 *
	 * @param string $s String.
	 * @return string
	 */
	private static function upper( $s ) {
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( (string) $s, 'UTF-8' ) : strtoupper( (string) $s );
	}

	/**
	 * ISO date as "Y-m-d H:i UTC".
	 *
	 * @param string|null $iso ISO string.
	 * @return string
	 */
	private static function date( $iso ) {
		if ( empty( $iso ) ) {
			return '-';
		}
		$ts = strtotime( (string) $iso );
		return false === $ts ? '-' : gmdate( 'Y-m-d H:i', $ts ) . ' UTC';
	}
}
