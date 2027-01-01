<?php
/**
 * Renders a client report (from ReportData::build()) to HTML, Markdown or PDF.
 *
 * @package Helix
 */

namespace Helix\Features\Agency;

use Helix\Reports\PdfWriter;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless renderers. All values are plain text and escaped here.
 */
final class Renderer {

	/**
	 * Formats.
	 */
	const FORMATS = array( 'pdf', 'html', 'md' );

	/**
	 * Render.
	 *
	 * @param array  $report Report.
	 * @param string $format pdf|html|md.
	 * @return array { content (string, raw bytes), mime, ext, filename }
	 */
	public static function render( array $report, $format ) {
		$base = sanitize_file_name( sanitize_title( $report['meta']['site_name'] ) . '-' . sanitize_title( $report['meta']['title'] ) . '-' . gmdate( 'Y-m-d' ) );
		switch ( $format ) {
			case 'md':
				return array(
					'content'  => self::markdown( $report ),
					'mime'     => 'text/markdown',
					'ext'      => 'md',
					'filename' => $base . '.md',
				);
			case 'html':
				return array(
					'content'  => self::html( $report ),
					'mime'     => 'text/html',
					'ext'      => 'html',
					'filename' => $base . '.html',
				);
			default:
				return array(
					'content'  => self::pdf( $report ),
					'mime'     => 'application/pdf',
					'ext'      => 'pdf',
					'filename' => $base . '.pdf',
				);
		}
	}

	/**
	 * Footer credit line.
	 *
	 * @param array $meta Meta.
	 * @return string
	 */
	private static function credit( array $meta ) {
		$b     = $meta['brand'];
		$parts = array();
		if ( '' !== $b['footer'] ) {
			$parts[] = $b['footer'];
		}
		// Only display a "Generated with Helix" credit when the administrator
		// has explicitly opted in via the Agency settings. Without opt-in, no
		// Helix attribution appears on user-facing reports.
		if ( ! empty( $b['show_credit'] ) ) {
			$parts[] = __( 'Generated with Helix', 'helix' );
		} elseif ( $b['hide'] && 'Helix' !== $b['name'] ) {
			/* translators: %s: brand name */
			$parts[] = sprintf( __( 'Prepared by %s', 'helix' ), $b['name'] );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Standalone HTML document (inline CSS, print friendly, no scripts).
	 *
	 * @param array $report Report.
	 * @return string
	 */
	public static function html( array $report ) {
		// Standalone HTML exception: this method returns a complete, self-contained
		// HTML document that is either saved to disk, emailed as an attachment or
		// fed to the PDF writer. It is NEVER rendered inside a WordPress page, so
		// wp_enqueue_style() / wp_add_inline_style() are not applicable here — the
		// receiving context has no script/style registry. Inline <style> is
		// required for the output to render with consistent typography when
		// opened outside a browser that has access to external resources.
		$m      = $report['meta'];
		$accent = sanitize_hex_color( $m['brand']['accent'] );
		$accent = $accent ? $accent : '#0f5e5a';
		$h      = '<!DOCTYPE html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
		$h     .= '<title>' . esc_html( $m['title'] . ' — ' . $m['site_name'] ) . '</title>';
		$h     .= '<style>
:root{--a:' . esc_attr( $accent ) . ';--t:#18191b;--m:#5c5f66;--l:#e4e5e7;--s:#f6f7f8}
*{box-sizing:border-box}body{margin:0;background:#fff;color:var(--t);font:14px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;font-variant-numeric:tabular-nums}
.r{max-width:820px;margin:0 auto;padding:40px 32px 56px}
.hd{display:flex;align-items:center;justify-content:space-between;gap:16px;padding-bottom:20px;border-bottom:1px solid var(--l)}
.hd img{max-height:36px;max-width:180px}.brand{font-weight:600;font-size:13px;color:var(--m)}
h1{font-size:24px;line-height:1.25;margin:28px 0 4px;letter-spacing:-.01em}.sub{color:var(--m);margin:0 0 8px}
h2{font-size:16px;margin:36px 0 12px;padding-left:10px;border-left:3px solid var(--a)}
p{margin:0 0 10px}ul{margin:0 0 10px;padding-left:20px}li{margin:0 0 6px}
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:1px;background:var(--l);border:1px solid var(--l);border-radius:8px;overflow:hidden;margin:0 0 14px}
.st{background:#fff;padding:12px 14px}.st b{display:block;font-size:20px;font-weight:600}.st span{display:block;font-size:12px;color:var(--m)}.st i{display:block;font-style:normal;font-size:12px;color:var(--m)}
table{width:100%;border-collapse:collapse;margin:0 0 14px;font-size:13px}th,td{text-align:left;padding:7px 10px;border-bottom:1px solid var(--l);vertical-align:top}th{font-size:12px;color:var(--m);font-weight:600;background:var(--s)}
.kv td:first-child{color:var(--m);width:40%}
.ft{margin-top:48px;padding-top:14px;border-top:1px solid var(--l);font-size:12px;color:var(--m);display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap}
@media print{.r{padding:0}h2{break-after:avoid}table,.stats{break-inside:avoid}}
</style></head><body><main class="r">';
		$h     .= '<header class="hd"><div>';
		if ( $m['brand']['logo'] ) {
			$h .= '<img src="' . esc_url( $m['brand']['logo'] ) . '" alt="' . esc_attr( $m['brand']['name'] ) . '">';
		} elseif ( ! $m['brand']['hide'] || 'Helix' !== $m['brand']['name'] ) {
			$h .= '<span class="brand">' . esc_html( $m['brand']['name'] ) . '</span>';
		}
		$h .= '</div><div class="brand">' . esc_html( $m['site_name'] ) . '</div></header>';
		$h .= '<h1>' . esc_html( $m['title'] ) . '</h1>';
		$h .= '<p class="sub">' . esc_html( $m['site_url'] ) . ' · ' . esc_html( $m['period_label'] ) . '</p>';
		foreach ( $report['sections'] as $s ) {
			$h .= '<section><h2>' . esc_html( $s['title'] ) . '</h2>';
			foreach ( $s['blocks'] as $b ) {
				$h .= self::html_block( $b );
			}
			$h .= '</section>';
		}
		/* translators: %s: date */
		$h .= '<footer class="ft"><span>' . esc_html( sprintf( __( 'Generated %s', 'helix' ), $m['generated'] ) ) . '</span><span>' . esc_html( self::credit( $m ) ) . '</span></footer>';
		$h .= '</main></body></html>';
		return $h;
	}

	/**
	 * One HTML block.
	 *
	 * @param array $b Block.
	 * @return string
	 */
	private static function html_block( array $b ) {
		switch ( $b['type'] ) {
			case 'paragraph':
				return '<p>' . esc_html( $b['text'] ) . '</p>';
			case 'list':
				$o = '<ul>';
				foreach ( $b['items'] as $i ) {
					$o .= '<li>' . esc_html( $i ) . '</li>';
				}
				return $o . '</ul>';
			case 'stats':
				$o = '<div class="stats">';
				foreach ( $b['items'] as $i ) {
					$o .= '<div class="st"><span>' . esc_html( $i[0] ) . '</span><b>' . esc_html( $i[1] ) . '</b>' . ( ! empty( $i[2] ) ? '<i>' . esc_html( $i[2] ) . '</i>' : '' ) . '</div>';
				}
				return $o . '</div>';
			case 'kv':
				$o = '<table class="kv"><tbody>';
				foreach ( $b['pairs'] as $p ) {
					$o .= '<tr><td>' . esc_html( $p[0] ) . '</td><td>' . esc_html( isset( $p[1] ) ? $p[1] : '' ) . '</td></tr>';
				}
				return $o . '</tbody></table>';
			case 'table':
				$o = '<table><thead><tr>';
				foreach ( $b['columns'] as $c ) {
					$o .= '<th scope="col">' . esc_html( $c ) . '</th>';
				}
				$o .= '</tr></thead><tbody>';
				foreach ( $b['rows'] as $r ) {
					$o .= '<tr>';
					foreach ( $r as $c ) {
						$o .= '<td>' . esc_html( $c ) . '</td>';
					}
					$o .= '</tr>';
				}
				return $o . '</tbody></table>';
		}
		return '';
	}

	/**
	 * Markdown escaping for table cells / inline text.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function md( $s ) {
		$s = str_replace( array( "\r", "\n" ), ' ', (string) $s );
		return addcslashes( $s, '\\`*_[]|<>#' );
	}

	/**
	 * Markdown.
	 *
	 * @param array $report Report.
	 * @return string
	 */
	public static function markdown( array $report ) {
		$m    = $report['meta'];
		$out  = '# ' . self::md( $m['title'] ) . "\n\n";
		$out .= '**' . self::md( $m['site_name'] ) . '** · ' . self::md( $m['site_url'] ) . ' · ' . self::md( $m['period_label'] ) . "\n\n";
		foreach ( $report['sections'] as $s ) {
			$out .= '## ' . self::md( $s['title'] ) . "\n\n";
			foreach ( $s['blocks'] as $b ) {
				switch ( $b['type'] ) {
					case 'paragraph':
						$out .= self::md( $b['text'] ) . "\n\n";
						break;
					case 'list':
						foreach ( $b['items'] as $i ) {
							$out .= '- ' . self::md( $i ) . "\n";
						}
						$out .= "\n";
						break;
					case 'stats':
						foreach ( $b['items'] as $i ) {
							$out .= '- ' . self::md( $i[0] ) . ': **' . self::md( $i[1] ) . '**' . ( ! empty( $i[2] ) ? ' (' . self::md( $i[2] ) . ')' : '' ) . "\n";
						}
						$out .= "\n";
						break;
					case 'kv':
						$out .= "| | |\n| --- | --- |\n";
						foreach ( $b['pairs'] as $p ) {
							$out .= '| ' . self::md( $p[0] ) . ' | ' . self::md( isset( $p[1] ) ? $p[1] : '' ) . " |\n";
						}
						$out .= "\n";
						break;
					case 'table':
						$out .= '| ' . implode( ' | ', array_map( array( __CLASS__, 'md' ), $b['columns'] ) ) . " |\n";
						$out .= '|' . str_repeat( ' --- |', max( 1, count( $b['columns'] ) ) ) . "\n";
						foreach ( $b['rows'] as $r ) {
							$out .= '| ' . implode( ' | ', array_map( array( __CLASS__, 'md' ), $r ) ) . " |\n";
						}
						$out .= "\n";
						break;
				}
			}
		}
		/* translators: %s: date */
		$out   .= "---\n\n" . self::md( sprintf( __( 'Generated %s', 'helix' ), $m['generated'] ) );
		$credit = self::credit( $m );
		if ( '' !== $credit ) {
			$out .= ' · ' . self::md( $credit );
		}
		return $out . "\n";
	}

	/**
	 * PDF via the core dependency-free writer.
	 *
	 * @param array $report Report.
	 * @return string
	 */
	public static function pdf( array $report ) {
		$m      = $report['meta'];
		$accent = sanitize_hex_color( $m['brand']['accent'] );
		$accent = $accent ? $accent : '#0f5e5a';
		$brand  = ( $m['brand']['hide'] && 'Helix' === $m['brand']['name'] ) ? '' : $m['brand']['name'];
		$pdf    = new PdfWriter(
			array(
				'title'        => $m['title'] . ' — ' . $m['site_name'],
				'subject'      => $m['period_label'],
				'author'       => $brand,
				'creator'      => $m['brand']['hide'] ? $brand : 'Helix',
				'header_left'  => $m['site_name'],
				'header_right' => $m['title'],
				'footer_left'  => self::credit( $m ),
				'accent'       => $accent,
			)
		);
		$pdf->add_page();
		$x = $pdf->left();
		if ( '' !== $brand ) {
			$pdf->text( $x, $pdf->get_y(), $brand, 'bold', 9, '#5C5F66' );
			$pdf->space( 18 );
		}
		$pdf->text( $x, $pdf->get_y(), $m['title'], 'bold', 20, '#18191B' );
		$pdf->space( 28 );
		$pdf->paragraph( $m['site_url'] . '  ·  ' . $m['period_label'], array( 'color' => '#5C5F66' ) );
		$pdf->hr();
		foreach ( $report['sections'] as $s ) {
			$pdf->heading( $s['title'], 1 );
			foreach ( $s['blocks'] as $b ) {
				switch ( $b['type'] ) {
					case 'paragraph':
						$pdf->paragraph( $b['text'] );
						break;
					case 'list':
						foreach ( $b['items'] as $i ) {
							$pdf->paragraph(
								'•  ' . $i,
								array(
									'indent' => 6.0,
									'after'  => 3.0,
								)
							);
						}
						$pdf->space( 4 );
						break;
					case 'stats':
						$pairs = array();
						foreach ( $b['items'] as $i ) {
							$pairs[] = array( $i[0], $i[1] . ( ! empty( $i[2] ) ? '  (' . $i[2] . ')' : '' ) );
						}
						$pdf->key_values( $pairs );
						$pdf->space( 6 );
						break;
					case 'kv':
						$pairs = array();
						foreach ( $b['pairs'] as $p ) {
							$pairs[] = array( $p[0], isset( $p[1] ) ? $p[1] : '' );
						}
						$pdf->key_values( $pairs );
						$pdf->space( 6 );
						break;
					case 'table':
						$n    = max( 1, count( $b['columns'] ) );
						$w    = self::widths( $n );
						$cols = array();
						foreach ( $b['columns'] as $i => $c ) {
							$cols[] = array(
								'label' => $c,
								'width' => $w[ $i ],
							);
						}
						$pdf->table( $cols, $b['rows'] );
						$pdf->space( 6 );
						break;
				}
			}
		}
		return $pdf->output();
	}

	/**
	 * Column widths: the second column (usually the title) gets the most room.
	 *
	 * @param int $n Columns.
	 * @return float[]
	 */
	private static function widths( $n ) {
		switch ( $n ) {
			case 1:
				return array( 1.0 );
			case 2:
				return array( 0.6, 0.4 );
			case 3:
				return array( 0.3, 0.5, 0.2 );
			case 4:
				return array( 0.17, 0.53, 0.13, 0.17 );
			default:
				return array_fill( 0, $n, 1.0 / $n );
		}
	}
}
