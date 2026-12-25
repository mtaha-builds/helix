<?php
/**
 * PDF writer structure tests.
 *
 * @package Helix
 */

use PHPUnit\Framework\TestCase;
use Helix\Reports\PdfWriter;

// phpcs:disable

final class PdfWriterTest extends TestCase {

	private function build( $paragraphs = 3 ) {
		$pdf = new PdfWriter( array( 'title' => 'Test (report) \\ é', 'header_left' => 'Helix' ) );
		$pdf->add_page();
		$pdf->heading( 'Héllo – “world”', 1 );
		for ( $i = 0; $i < $paragraphs; $i++ ) {
			$pdf->paragraph( str_repeat( 'Lorem ipsum dolor sit amet (with parens) and \\ backslash. ', 12 ) );
		}
		$pdf->table(
			array(
				array( 'label' => 'A', 'width' => 0.5 ),
				array( 'label' => 'B', 'width' => 0.5 ),
			),
			array( array( 'one', 'two' ), array( 'three', 'four' ) )
		);
		return $pdf;
	}

	public function test_header_trailer_and_xref_offsets() {
		$bytes = $this->build()->output();
		$this->assertStringStartsWith( '%PDF-1.4', $bytes );
		$this->assertStringEndsWith( "%%EOF\n", $bytes );

		$this->assertSame( 1, preg_match( '/startxref\n(\d+)\n%%EOF\n$/', $bytes, $m ) );
		$xref = (int) $m[1];
		$this->assertSame( 'xref', substr( $bytes, $xref, 4 ) );

		$this->assertSame( 1, preg_match( '/^xref\n0 (\d+)\n/', substr( $bytes, $xref ), $h ) );
		$size  = (int) $h[1];
		$lines = explode( "\n", substr( $bytes, $xref + strlen( $h[0] ) ) );
		$this->assertSame( '0000000000 65535 f ', $lines[0] );
		for ( $id = 1; $id < $size; $id++ ) {
			$this->assertSame( 1, preg_match( '/^(\d{10}) 00000 n $/', $lines[ $id ], $om ), "xref line {$id}" );
			$offset = (int) $om[1];
			$this->assertSame( $id . ' 0 obj', substr( $bytes, $offset, strlen( $id . ' 0 obj' ) ), "object {$id} at its xref offset" );
		}
	}

	public function test_stream_lengths_match() {
		$bytes = $this->build()->output();
		preg_match_all( '/<< \/Length (\d+)(?: \/Filter \/FlateDecode)? >>\nstream\n/', $bytes, $mm, PREG_OFFSET_CAPTURE );
		$this->assertNotEmpty( $mm[0] );
		foreach ( $mm[0] as $i => $match ) {
			$len   = (int) $mm[1][ $i ][0];
			$start = $match[1] + strlen( $match[0] );
			$this->assertSame( "\nendstream", substr( $bytes, $start + $len, 10 ) );
		}
	}

	public function test_page_breaks() {
		$pdf = $this->build( 60 );
		$this->assertGreaterThan( 1, $pdf->page_count() );
		$bytes = $pdf->output();
		$this->assertSame( 1, preg_match( '/\/Count (\d+)/', $bytes, $m ) );
		$this->assertSame( $pdf->page_count(), (int) $m[1] );
	}

	public function test_encoding_and_escaping() {
		$this->assertSame( "caf\xE9", PdfWriter::encode( 'café' ) );
		$this->assertSame( '\\(a\\) \\\\', PdfWriter::escape( '(a) \\' ) );
		$this->assertGreaterThan( PdfWriter::width( 'iii', 'regular', 10 ), PdfWriter::width( 'WWW', 'regular', 10 ) );
	}

	public function test_wrap_respects_width() {
		$lines = PdfWriter::wrap( str_repeat( 'word ', 100 ), 'regular', 10, 200 );
		$this->assertGreaterThan( 1, count( $lines ) );
		foreach ( $lines as $line ) {
			$this->assertLessThanOrEqual( 200.5, PdfWriter::width( is_array( $line ) ? implode( '', $line ) : $line, 'regular', 10 ) );
		}
	}
}
