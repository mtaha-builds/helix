<?php
/**
 * PDF export.
 *
 * @package Helix
 */

namespace Helix\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Lays out the report with PdfWriter.
 */
final class PdfExporter {

	/**
	 * MIME type.
	 */
	const MIME = 'application/pdf';

	/**
	 * File extension.
	 */
	const EXT = 'pdf';

	/**
	 * Severity colours (text is always printed too; never colour alone).
	 *
	 * @var array
	 */
	const SEVERITY_COLORS = array(
		'critical' => '#B91C1C',
		'high'     => '#C2410C',
		'medium'   => '#A16207',
		'low'      => '#1D4ED8',
		'info'     => '#475569',
	);

	/**
	 * Overall status colours.
	 *
	 * @var array
	 */
	const STATUS_COLORS = array(
		'healthy'   => '#15803D',
		'attention' => '#A16207',
		'at_risk'   => '#C2410C',
		'critical'  => '#B91C1C',
		'unknown'   => '#475569',
	);

	/**
	 * Check status colours.
	 *
	 * @var array
	 */
	const CHECK_COLORS = array(
		'pass'  => '#15803D',
		'warn'  => '#A16207',
		'fail'  => '#B91C1C',
		'error' => '#B91C1C',
		'info'  => '#1D4ED8',
		'skip'  => '#475569',
		'na'    => '#475569',
	);

	/**
	 * Export a report.
	 *
	 * @param array $report Report from ReportBuilder::build().
	 * @return string PDF bytes.
	 */
	public static function export( array $report ) {
		$snap = $report['snapshot'];
		$site = $report['site'];

		$pdf = new PdfWriter(
			array(
				/* translators: 1: site name, 2: snapshot number */
				'title'             => sprintf( __( 'Site health report: %1$s (%2$s)', 'helix' ), $site['name'], $snap['number'] ),
				'subject'           => __( 'Helix diagnostics and support report', 'helix' ),
				'author'            => 'Helix',
				'keywords'          => (string) $snap['number'],
				'header_left'       => 'Helix',
				/* translators: 1: site name, 2: snapshot number */
				'header_right'      => sprintf( __( '%1$s  ·  %2$s', 'helix' ), $site['name'], $snap['number'] ),
				/* translators: %s: generation date */
				'footer_left'       => sprintf( __( 'Generated %s  ·  Confidential: contains diagnostic information about this site', 'helix' ), self::date( $report['generated_at'] ) ),
				/* translators: 1: current page, 2: total pages */
				'page_label'        => __( 'Page %1$d of %2$d', 'helix' ),
				'skip_header_first' => true,
			)
		);
		$pdf->add_page();

		self::cover( $pdf, $report );
		self::website( $pdf, $report );
		self::health( $pdf, $report );
		self::environment( $pdf, $report );
		self::findings( $pdf, $report );
		self::recommendations( $pdf, $report );
		self::limitations( $pdf, $report );
		self::closing( $pdf, $report );

		return $pdf->output();
	}

	/**
	 * Cover band, score card and severity tiles.
	 *
	 * @param PdfWriter $pdf    Writer.
	 * @param array     $report Report.
	 * @return void
	 */
	private static function cover( PdfWriter $pdf, array $report ) {
		$snap   = $report['snapshot'];
		$site   = $report['site'];
		$health = $report['health'];
		$w      = PdfWriter::PAGE_W;
		$left   = $pdf->left();
		$right  = $left + $pdf->content_width();

		// Band.
		$pdf->rect( 0, 0, $w, 178, '#1E1B4B' );
		$pdf->rect( 0, 178, $w, 4, '#6366F1' );
		// Heartbeat line (brand motif).
		$base   = 150.0;
		$points = array( array( 0, $base ) );
		$x      = 0.0;
		while ( $x < $w ) {
			$points[] = array( $x + 60, $base );
			$points[] = array( $x + 70, $base - 8 );
			$points[] = array( $x + 78, $base + 10 );
			$points[] = array( $x + 88, $base - 30 );
			$points[] = array( $x + 98, $base + 14 );
			$points[] = array( $x + 106, $base );
			$x       += 150;
		}
		$points[] = array( $w, $base );
		$pdf->polyline( $points, '#3730A3', 1.6 );

		$pdf->text( $left, 34, 'HELIX', 'bold', 9, '#A5B4FC' );
		$pdf->text( $left, 52, __( 'Site health report', 'helix' ), 'bold', 26, '#FFFFFF' );
		$pdf->text( $left, 88, self::fit( $site['name'], 'regular', 14, 330 ), 'regular', 14, '#E0E7FF' );
		$pdf->text( $left, 108, self::fit( $site['url'], 'regular', 9.5, 330 ), 'regular', 9.5, '#C7D2FE' );

		$pdf->text( $right, 36, (string) $snap['number'], 'bold', 12, '#FFFFFF', 'right' );
		$pdf->text( $right, 54, self::date( $snap['completed_at'] ? $snap['completed_at'] : $snap['created_at'] ), 'regular', 9, '#C7D2FE', 'right' );
		/* translators: %s: snapshot type */
		$pdf->text( $right, 68, sprintf( __( '%s scan', 'helix' ), ucfirst( (string) $snap['type'] ) ), 'regular', 9, '#C7D2FE', 'right' );
		$env_label = '' !== (string) $site['environment'] ? ucfirst( (string) $site['environment'] ) : '';
		if ( '' !== $env_label ) {
			$pw = PdfWriter::width( $env_label, 'bold', 7.5 ) + 12;
			$pdf->pill( $right - $pw, 84, $env_label, '#4338CA', '#FFFFFF', 7.5 );
		}

		// Score card.
		$y      = 206.0;
		$status = (string) $health['status'];
		$color  = isset( self::STATUS_COLORS[ $status ] ) ? self::STATUS_COLORS[ $status ] : self::STATUS_COLORS['unknown'];
		$pdf->round_rect( $left, $y, $pdf->content_width(), 128, 10, '#F8FAFC', '#E2E8F0', 0.8 );
		$pdf->text( $left + 20, $y + 16, __( 'HEALTH SCORE', 'helix' ), 'bold', 8, '#64748B' );
		$score = null === $health['score'] ? '–' : (string) (int) $health['score'];
		$sw    = $pdf->text( $left + 20, $y + 30, $score, 'bold', 44, '#0F172A' );
		$pdf->text( $left + 24 + $sw, $y + 54, '/ 100', 'regular', 12, '#64748B' );
		$pdf->pill( $left + 20, $y + 86, (string) $health['status_label'], $color, '#FFFFFF', 8.5 );
		$pdf->bar( $left + 20, $y + 110, 170, 7, null === $health['score'] ? 0 : $health['score'] / 100, $color );

		// Severity tiles (2 rows × 3).
		$tiles = array();
		foreach ( array( 'critical', 'high', 'medium', 'low', 'info' ) as $sev ) {
			$tiles[] = array( ReportBuilder::severity_label( $sev ), (int) $health['counts'][ $sev ], self::SEVERITY_COLORS[ $sev ] );
		}
		$tiles[] = array( __( 'Checks passed', 'helix' ), (int) $health['passed'] . ' / ' . (int) $health['total_checks'], '#15803D' );
		$gx      = $left + 220;
		$gw      = ( $right - 16 - $gx ) / 3;
		foreach ( $tiles as $i => $tile ) {
			$tx = $gx + ( $i % 3 ) * $gw;
			$ty = $y + 16 + (int) floor( $i / 3 ) * 54;
			$pdf->round_rect( $tx, $ty, $gw - 8, 46, 6, '#FFFFFF', '#E2E8F0', 0.6 );
			$pdf->rect( $tx, $ty + 8, 3, 30, $tile[2] );
			$pdf->text( $tx + 11, $ty + 8, strtoupper( $tile[0] ), 'bold', 7, '#64748B' );
			$pdf->text( $tx + 11, $ty + 21, (string) $tile[1], 'bold', 16, '#0F172A' );
		}

		$pdf->set_y( $y + 128 + 22 );

		// At a glance.
		$checks = $health['checks'];
		$sync   = is_array( $health['sync'] ) ? $health['sync'] : null;
		$rows   = array(
			array( __( 'Snapshot', 'helix' ), (string) $snap['number'] ),
			array( __( 'Scanned at', 'helix' ), self::date( $snap['completed_at'] ? $snap['completed_at'] : $snap['created_at'] ) ),
			array( __( 'Scan duration', 'helix' ), self::duration( (int) $health['duration_ms'] ) ),
			array( __( 'Modules scanned', 'helix' ), implode( ', ', (array) $health['modules'] ) ),
			/* translators: 1: total, 2: passed, 3: warnings, 4: failed, 5: skipped */
			array( __( 'Checks', 'helix' ), sprintf( __( '%1$d total: %2$d passed, %3$d warnings, %4$d failed, %5$d skipped or not applicable', 'helix' ), (int) $checks['total'], (int) $health['passed'], (int) $health['warnings'], (int) $health['failed'], (int) $health['skipped'] ) ),
			array( __( 'Open issues', 'helix' ), (string) (int) $health['open_issues'] ),
		);
		if ( $sync ) {
			/* translators: 1: new, 2: reopened, 3: resolved */
			$rows[] = array( __( 'Changes in this scan', 'helix' ), sprintf( __( '%1$d new, %2$d reopened, %3$d resolved', 'helix' ), (int) $sync['new'], (int) $sync['reopened'], (int) $sync['resolved'] ) );
		}
		$pdf->heading( __( 'At a glance', 'helix' ), 2 );
		$pdf->key_values( $rows, 0.28 );

		$pdf->heading( __( 'About this report', 'helix' ), 3 );
		foreach ( $report['notes'] as $note ) {
			$pdf->paragraph(
				$note,
				array(
					'size'  => 8.5,
					'color' => '#4B5563',
					'after' => 3,
				)
			);
		}
	}

	/**
	 * Section A.
	 *
	 * @param PdfWriter $pdf    Writer.
	 * @param array     $report Report.
	 * @return void
	 */
	private static function website( PdfWriter $pdf, array $report ) {
		$site = $report['site'];
		$pdf->add_page();
		$pdf->heading( __( 'A. Website information', 'helix' ), 1 );
		$pdf->key_values(
			array(
				array( __( 'Site name', 'helix' ), $site['name'] ),
				array( __( 'Site URL', 'helix' ), $site['url'] ),
				array( __( 'WordPress version', 'helix' ), $site['wp'] ),
				array( __( 'PHP version', 'helix' ), $site['php'] ),
				array( __( 'Active theme', 'helix' ), trim( $site['theme'] . ' ' . $site['theme_version'] ) ),
				array( __( 'Active plugins', 'helix' ), (string) (int) $site['active_plugins'] ),
				array( __( 'Web server', 'helix' ), '' !== $site['server'] ? $site['server'] : __( 'Not available', 'helix' ) ),
				array( __( 'Environment type', 'helix' ), $site['environment'] ),
				array( __( 'Multisite', 'helix' ), $site['multisite'] ? __( 'Yes', 'helix' ) : __( 'No', 'helix' ) ),
				array( __( 'Timezone', 'helix' ), '' !== $site['timezone'] ? $site['timezone'] : __( 'Not available', 'helix' ) ),
				array( __( 'Site language', 'helix' ), '' !== $site['locale'] ? $site['locale'] : __( 'Not available', 'helix' ) ),
			)
		);
	}

	/**
	 * Section B.
	 *
	 * @param PdfWriter $pdf    Writer.
	 * @param array     $report Report.
	 * @return void
	 */
	private static function health( PdfWriter $pdf, array $report ) {
		$health = $report['health'];
		$pdf->heading( __( 'B. Health summary', 'helix' ), 1 );

		$status = (string) $health['status'];
		$color  = isset( self::STATUS_COLORS[ $status ] ) ? self::STATUS_COLORS[ $status ] : self::STATUS_COLORS['unknown'];
		$pdf->ensure( 40 );
		$y  = $pdf->get_y();
		$x  = $pdf->left();
		$pw = $pdf->pill( $x, $y, (string) $health['status_label'], $color, '#FFFFFF', 8.5 );
		/* translators: %s: score */
		$label = null === $health['score'] ? __( 'Score not available', 'helix' ) : sprintf( __( 'Score %s / 100', 'helix' ), (int) $health['score'] );
		$pdf->text( $x + $pw + 10, $y + 2, $label, 'bold', 11, '#0F172A' );
		$pdf->bar( $x + $pw + 120, $y + 4, $pdf->content_width() - $pw - 120, 8, null === $health['score'] ? 0 : $health['score'] / 100, $color );
		$pdf->set_y( $y + 28 );

		// Severity distribution: label + count + proportional bar.
		$max = max( 1, max( array_map( 'intval', $health['counts'] ) ) );
		foreach ( array( 'critical', 'high', 'medium', 'low', 'info' ) as $sev ) {
			$pdf->ensure( 18 );
			$y = $pdf->get_y();
			$n = (int) $health['counts'][ $sev ];
			$pdf->pill( $x, $y, ReportBuilder::severity_label( $sev ), self::SEVERITY_COLORS[ $sev ], '#FFFFFF', 7.5 );
			$pdf->text( $x + 80, $y + 2, (string) $n, 'bold', 9.5, '#0F172A' );
			$pdf->bar( $x + 110, $y + 4, $pdf->content_width() - 110, 6, $n / $max, self::SEVERITY_COLORS[ $sev ], '#F1F5F9' );
			$pdf->set_y( $y + 18 );
		}
		$pdf->space( 8 );

		if ( ! empty( $report['checks'] ) ) {
			$pdf->heading( __( 'Checks by module', 'helix' ), 2 );
			$rows = array();
			foreach ( $report['checks'] as $m ) {
				$rows[] = array(
					array(
						'text'  => $m['label'],
						'style' => 'bold',
					),
					(string) $m['total'],
					(string) $m['pass'],
					(string) $m['warn'],
					(string) ( $m['fail'] + $m['error'] ),
					(string) $m['info'],
					(string) ( $m['skip'] + $m['na'] ),
				);
			}
			$pdf->table(
				array(
					array(
						'label' => __( 'Module', 'helix' ),
						'width' => 0.34,
					),
					array(
						'label' => __( 'Checks', 'helix' ),
						'width' => 0.11,
						'align' => 'right',
					),
					array(
						'label' => __( 'Passed', 'helix' ),
						'width' => 0.11,
						'align' => 'right',
					),
					array(
						'label' => __( 'Warn', 'helix' ),
						'width' => 0.11,
						'align' => 'right',
					),
					array(
						'label' => __( 'Failed', 'helix' ),
						'width' => 0.11,
						'align' => 'right',
					),
					array(
						'label' => __( 'Info', 'helix' ),
						'width' => 0.10,
						'align' => 'right',
					),
					array(
						'label' => __( 'Skipped', 'helix' ),
						'width' => 0.12,
						'align' => 'right',
					),
				),
				$rows
			);
		}
	}

	/**
	 * Section C.
	 *
	 * @param PdfWriter $pdf    Writer.
	 * @param array     $report Report.
	 * @return void
	 */
	private static function environment( PdfWriter $pdf, array $report ) {
		$env = $report['environment'];
		$pdf->heading( __( 'C. Technical environment', 'helix' ), 1 );
		foreach ( $env['groups'] as $group ) {
			$pdf->heading( (string) $group['title'], 2 );
			$pdf->key_values( $group['rows'] );
		}
		foreach ( array(
			'plugins' => __( 'Plugins', 'helix' ),
			'themes'  => __( 'Themes', 'helix' ),
		) as $key => $title ) {
			$items = (array) $env[ $key ];
			$pdf->heading( $title . ' (' . count( $items ) . ')', 2 );
			if ( empty( $items ) ) {
				$pdf->paragraph( __( 'None recorded.', 'helix' ) );
				continue;
			}
			$rows = array();
			foreach ( $items as $item ) {
				$rows[] = array(
					array(
						'text'  => $item['name'],
						'style' => 'bold',
					),
					array(
						'text'  => $item['slug'],
						'style' => 'mono',
						'color' => '#4B5563',
					),
					$item['version'],
					array(
						'text' => $item['active'] ? __( 'Active', 'helix' ) : __( 'Inactive', 'helix' ),
						'pill' => $item['active'] ? '#15803D' : '#64748B',
					),
				);
			}
			$pdf->table(
				array(
					array(
						'label' => __( 'Name', 'helix' ),
						'width' => 0.32,
					),
					array(
						'label' => __( 'Slug', 'helix' ),
						'width' => 0.38,
					),
					array(
						'label' => __( 'Version', 'helix' ),
						'width' => 0.14,
					),
					array(
						'label' => __( 'Status', 'helix' ),
						'width' => 0.16,
					),
				),
				$rows
			);
		}
	}

	/**
	 * Section D.
	 *
	 * @param PdfWriter $pdf    Writer.
	 * @param array     $report Report.
	 * @return void
	 */
	private static function findings( PdfWriter $pdf, array $report ) {
		$pdf->add_page();
		$pdf->heading( __( 'D. Findings', 'helix' ), 1 );
		$groups = $report['findings']['groups'];
		if ( empty( $groups ) ) {
			$pdf->paragraph( __( 'No open issues were recorded in this snapshot. This does not prove the site is free of problems; see the scan limitations.', 'helix' ) );
		} else {
			/* translators: %d: number of issues */
			$pdf->paragraph( sprintf( _n( '%d open issue, grouped by severity and then by category.', '%d open issues, grouped by severity and then by category.', (int) $report['findings']['total'], 'helix' ), (int) $report['findings']['total'] ), array( 'color' => '#4B5563' ) );
		}

		foreach ( $groups as $group ) {
			$sev   = (string) $group['severity'];
			$color = isset( self::SEVERITY_COLORS[ $sev ] ) ? self::SEVERITY_COLORS[ $sev ] : '#475569';
			$pdf->ensure( 90 );
			$pdf->space( 6 );
			$y  = $pdf->get_y();
			$pw = $pdf->pill( $pdf->left(), $y, strtoupper( (string) $group['label'] ), $color, '#FFFFFF', 9 );
			/* translators: %d: number of issues */
			$pdf->text( $pdf->left() + $pw + 8, $y + 2.5, sprintf( _n( '%d issue', '%d issues', (int) $group['count'], 'helix' ), (int) $group['count'] ), 'bold', 10.5, '#1F2937' );
			$pdf->set_y( $y + 26 );

			foreach ( $group['categories'] as $cat ) {
				$pdf->heading( $cat['label'] . ' (' . (int) $cat['count'] . ')', 3 );
				foreach ( $cat['issues'] as $issue ) {
					self::issue( $pdf, $issue, $color );
				}
			}
		}

		if ( ! empty( $report['excluded'] ) ) {
			$pdf->heading( __( 'Issues marked as ignored, false positive or accepted risk', 'helix' ), 2 );
			$rows = array();
			foreach ( $report['excluded'] as $issue ) {
				$rows[] = array(
					array(
						'text'  => $issue['number'],
						'style' => 'bold',
					),
					array(
						'text' => $issue['severity_label'],
						'pill' => isset( self::SEVERITY_COLORS[ $issue['severity'] ] ) ? self::SEVERITY_COLORS[ $issue['severity'] ] : '#475569',
					),
					$issue['title'],
					$issue['status_label'],
				);
			}
			$pdf->table(
				array(
					array(
						'label' => __( 'Issue', 'helix' ),
						'width' => 0.18,
					),
					array(
						'label' => __( 'Severity', 'helix' ),
						'width' => 0.14,
					),
					array(
						'label' => __( 'Title', 'helix' ),
						'width' => 0.50,
					),
					array(
						'label' => __( 'Status', 'helix' ),
						'width' => 0.18,
					),
				),
				$rows
			);
		}
	}

	/**
	 * One issue block with a severity stripe.
	 *
	 * @param PdfWriter $pdf   Writer.
	 * @param array     $issue Issue.
	 * @param string    $color Severity colour.
	 * @return void
	 */
	private static function issue( PdfWriter $pdf, array $issue, $color ) {
		$indent = 14.0;
		$pdf->ensure( 72 );
		$start_page = $pdf->current_page();
		$start_y    = $pdf->get_y();
		$x          = $pdf->left() + $indent;

		// Title line: severity pill, number, title.
		$pw = $pdf->pill( $x, $start_y, (string) $issue['severity_label'], $color, '#FFFFFF', 7 );
		$pdf->text( $x + $pw + 6, $start_y + 1.5, (string) $issue['number'], 'bold', 9, '#4338CA' );
		$pdf->set_y( $start_y + 18 );
		$pdf->paragraph(
			(string) $issue['title'],
			array(
				'style'  => 'bold',
				'size'   => 10.5,
				'color'  => '#0F172A',
				'indent' => $indent,
				'after'  => 2,
			)
		);

		$meta = array(
			/* translators: %s: confidence */
			sprintf( __( 'Confidence: %s', 'helix' ), $issue['confidence_label'] ),
			/* translators: %s: status */
			sprintf( __( 'Status: %s', 'helix' ), $issue['status_label'] ),
			/* translators: %d: occurrences */
			sprintf( _n( '%d occurrence', '%d occurrences', (int) $issue['occurrence_count'], 'helix' ), (int) $issue['occurrence_count'] ),
			/* translators: %s: date */
			sprintf( __( 'First seen %s', 'helix' ), self::date( $issue['first_detected'], false ) ),
			/* translators: %s: date */
			sprintf( __( 'Last seen %s', 'helix' ), self::date( $issue['last_detected'], false ) ),
		);
		$pdf->paragraph(
			implode( '  ·  ', $meta ),
			array(
				'size'   => 8,
				'color'  => '#6B7280',
				'indent' => $indent,
				'after'  => 4,
			)
		);
		if ( '' !== (string) $issue['description'] ) {
			$pdf->paragraph(
				(string) $issue['description'],
				array(
					'indent' => $indent,
					'after'  => 4,
				)
			);
		}
		if ( '' !== (string) $issue['file'] ) {
			$pdf->labelled( __( 'Location', 'helix' ), $issue['file'] . ( $issue['line'] > 0 ? ':' . (int) $issue['line'] : '' ), $indent, 92, 'mono' );
		}
		$evidence = ReportBuilder::flatten_evidence( is_array( $issue['evidence'] ) ? $issue['evidence'] : array(), '', 6 );
		if ( $evidence ) {
			$pdf->labelled( __( 'Evidence', 'helix' ), implode( "\n", $evidence ), $indent, 92, 'mono' );
		}
		$rec = is_array( $issue['recommendation'] ) ? $issue['recommendation'] : array();
		foreach ( array(
			'how'       => __( 'Recommendation', 'helix' ),
			'current'   => __( 'Current value', 'helix' ),
			'suggested' => __( 'Suggested value', 'helix' ),
			'where'     => __( 'Where', 'helix' ),
		) as $key => $label ) {
			if ( isset( $rec[ $key ] ) && is_scalar( $rec[ $key ] ) && '' !== (string) $rec[ $key ] ) {
				$pdf->labelled( $label, (string) $rec[ $key ], $indent, 92 );
			}
		}

		$end_page = $pdf->current_page();
		$end_y    = $pdf->get_y();
		$stripe_x = $pdf->left();
		if ( $end_page === $start_page ) {
			$pdf->rect( $stripe_x, $start_y, 3, max( 10, $end_y - $start_y ), $color );
		} else {
			$bottom = $pdf->bottom();
			$top    = $pdf->top();
			$pdf->with_page(
				$start_page,
				static function ( PdfWriter $w ) use ( $stripe_x, $start_y, $bottom, $color ) {
					$w->rect( $stripe_x, $start_y, 3, max( 4, $bottom - $start_y ), $color );
				}
			);
			for ( $p = $start_page + 1; $p < $end_page; $p++ ) {
				$pdf->with_page(
					$p,
					static function ( PdfWriter $w ) use ( $stripe_x, $top, $bottom, $color ) {
						$w->rect( $stripe_x, $top, 3, $bottom - $top, $color );
					}
				);
			}
			$pdf->rect( $stripe_x, $top, 3, max( 4, $end_y - $top ), $color );
		}
		$pdf->space( 12 );
	}

	/**
	 * Section E.
	 *
	 * @param PdfWriter $pdf    Writer.
	 * @param array     $report Report.
	 * @return void
	 */
	private static function recommendations( PdfWriter $pdf, array $report ) {
		$pdf->heading( __( 'E. Recommendations', 'helix' ), 1 );
		if ( empty( $report['recommendations'] ) ) {
			$pdf->paragraph( __( 'No recommendations for this snapshot.', 'helix' ) );
			return;
		}
		$pdf->paragraph( __( 'Ordered by priority. Each action refers to the issue number in the findings section.', 'helix' ), array( 'color' => '#4B5563' ) );
		$rows = array();
		foreach ( $report['recommendations'] as $i => $rec ) {
			$action = '' !== $rec['how'] ? $rec['how'] : $rec['what'];
			if ( '' !== $rec['suggested'] ) {
				/* translators: %s: suggested value */
				$action .= ' ' . sprintf( __( '(suggested: %s)', 'helix' ), $rec['suggested'] );
			}
			$needs = array();
			if ( $rec['developer_required'] ) {
				$needs[] = __( 'Developer', 'helix' );
			}
			if ( $rec['hosting_access'] ) {
				$needs[] = __( 'Hosting access', 'helix' );
			}
			$rows[] = array(
				(string) ( $i + 1 ),
				array(
					'text' => $rec['priority_label'],
					'pill' => isset( self::SEVERITY_COLORS[ $rec['priority'] ] ) ? self::SEVERITY_COLORS[ $rec['priority'] ] : '#475569',
				),
				array(
					'text'  => $rec['issue'] . "\n" . $rec['title'],
					'style' => 'bold',
				),
				$action,
				$needs ? implode( ', ', $needs ) : __( 'Site admin', 'helix' ),
			);
		}
		$pdf->table(
			array(
				array(
					'label' => '#',
					'width' => 0.05,
				),
				array(
					'label' => __( 'Priority', 'helix' ),
					'width' => 0.13,
				),
				array(
					'label' => __( 'Issue', 'helix' ),
					'width' => 0.30,
				),
				array(
					'label' => __( 'Action', 'helix' ),
					'width' => 0.38,
				),
				array(
					'label' => __( 'Needs', 'helix' ),
					'width' => 0.14,
				),
			),
			$rows
		);
	}

	/**
	 * Section F.
	 *
	 * @param PdfWriter $pdf    Writer.
	 * @param array     $report Report.
	 * @return void
	 */
	private static function limitations( PdfWriter $pdf, array $report ) {
		$pdf->heading( __( 'F. Scan limitations', 'helix' ), 1 );
		if ( empty( $report['limitations'] ) ) {
			$pdf->paragraph( __( 'Every selected check ran. Some problems can still be invisible to automated checks.', 'helix' ) );
			return;
		}
		$pdf->paragraph( __( 'These checks were skipped, not applicable, failed to run or returned partial results. Their areas were not fully examined.', 'helix' ), array( 'color' => '#4B5563' ) );
		$rows = array();
		foreach ( $report['limitations'] as $lim ) {
			$status = (string) $lim['status'];
			$rows[] = array(
				\Helix\Diagnostics\ModuleRegistry::label( (string) $lim['module'] ),
				array(
					'text'  => (string) $lim['title'],
					'style' => 'bold',
				),
				array(
					'text' => ReportBuilder::check_status_label( $status ),
					'pill' => isset( self::CHECK_COLORS[ $status ] ) ? self::CHECK_COLORS[ $status ] : '#475569',
				),
				(string) $lim['note'],
			);
		}
		$pdf->table(
			array(
				array(
					'label' => __( 'Module', 'helix' ),
					'width' => 0.18,
				),
				array(
					'label' => __( 'Check', 'helix' ),
					'width' => 0.26,
				),
				array(
					'label' => __( 'Status', 'helix' ),
					'width' => 0.16,
				),
				array(
					'label' => __( 'Note', 'helix' ),
					'width' => 0.40,
				),
			),
			$rows
		);
	}

	/**
	 * Closing block.
	 *
	 * @param PdfWriter $pdf    Writer.
	 * @param array     $report Report.
	 * @return void
	 */
	private static function closing( PdfWriter $pdf, array $report ) {
		$pdf->hr( '#E5E7EB', 10 );
		$pdf->paragraph(
			sprintf(
				/* translators: 1: plugin version, 2: report format version, 3: generation date */
				__( 'Generated by Helix %1$s (report format %2$s) on %3$s.', 'helix' ),
				$report['generator']['version'],
				$report['report_version'],
				self::date( $report['generated_at'] )
			),
			array(
				'size'  => 8,
				'color' => '#6B7280',
			)
		);
	}

	/**
	 * Truncate text with an ellipsis to fit a width.
	 *
	 * @param string $text  Text.
	 * @param string $style Style.
	 * @param float  $size  Size.
	 * @param float  $max_w Width.
	 * @return string
	 */
	private static function fit( $text, $style, $size, $max_w ) {
		$text = (string) $text;
		if ( PdfWriter::width( $text, $style, $size ) <= $max_w ) {
			return $text;
		}
		$mb = function_exists( 'mb_substr' );
		$n  = $mb ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
		while ( $n > 1 ) {
			--$n;
			$cut = ( $mb ? mb_substr( $text, 0, $n, 'UTF-8' ) : substr( $text, 0, $n ) ) . '…';
			if ( PdfWriter::width( $cut, $style, $size ) <= $max_w ) {
				return $cut;
			}
		}
		return '…';
	}

	/**
	 * ISO date as "Y-m-d H:i UTC".
	 *
	 * @param string|null $iso  ISO string.
	 * @param bool        $time Include time.
	 * @return string
	 */
	private static function date( $iso, $time = true ) {
		if ( empty( $iso ) ) {
			return '-';
		}
		$ts = strtotime( (string) $iso );
		if ( false === $ts ) {
			return '-';
		}
		return $time ? gmdate( 'Y-m-d H:i', $ts ) . ' UTC' : gmdate( 'Y-m-d', $ts );
	}

	/**
	 * Human duration.
	 *
	 * @param int $ms Milliseconds.
	 * @return string
	 */
	private static function duration( $ms ) {
		if ( $ms < 1000 ) {
			/* translators: %d: milliseconds */
			return sprintf( __( '%d ms', 'helix' ), $ms );
		}
		$s = $ms / 1000;
		if ( $s < 120 ) {
			/* translators: %s: seconds */
			return sprintf( __( '%s s', 'helix' ), number_format_i18n( $s, 1 ) );
		}
		/* translators: 1: minutes, 2: seconds */
		return sprintf( __( '%1$d min %2$d s', 'helix' ), (int) floor( $s / 60 ), (int) $s % 60 );
	}
}
