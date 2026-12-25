<?php
/**
 * CSV formula-injection tests.
 *
 * @package Helix
 */

use PHPUnit\Framework\TestCase;
use Helix\Reports\CsvExporter;

// phpcs:disable

final class CsvExporterTest extends TestCase {

	/**
	 * @dataProvider dangerous
	 */
	public function test_formula_cells_are_neutralised( $value ) {
		$this->assertSame( "'" . $value, CsvExporter::cell( $value ) );
	}

	public function dangerous() {
		return array(
			array( '=HYPERLINK("http://evil","x")' ),
			array( '+1+1' ),
			array( '-2+3' ),
			array( '@SUM(A1:A2)' ),
			array( "\tcmd" ),
		);
	}

	public function test_carriage_return_start_neutralised() {
		$this->assertSame( "'\n=1", CsvExporter::cell( "\r=1" ) );
	}

	public function test_safe_cells_unchanged() {
		$this->assertSame( 'Hello', CsvExporter::cell( 'Hello' ) );
		$this->assertSame( '12', CsvExporter::cell( 12 ) );
		$this->assertSame( '', CsvExporter::cell( array( 'x' ) ) );
		$this->assertSame( "a\nb", CsvExporter::cell( "a\r\nb" ) );
	}
}
