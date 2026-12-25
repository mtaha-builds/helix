<?php
/**
 * Log parser tests.
 *
 * @package Helix
 */

use PHPUnit\Framework\TestCase;
use Helix\Errors\LogParser;

// phpcs:disable

final class LogParserTest extends TestCase {

	private function entries() {
		return LogParser::parse( (string) file_get_contents( __DIR__ . '/fixtures/debug.log' ) );
	}

	public function test_entry_count_and_types() {
		$e = $this->entries();
		$this->assertCount( 9, $e );
		$this->assertSame(
			array( 'fatal', 'warning', 'notice', 'deprecated', 'database', 'parse', 'fatal', 'exception', 'warning' ),
			array_column( $e, 'type' )
		);
	}

	public function test_uncaught_error_with_trace() {
		$e = $this->entries()[0];
		$this->assertSame( '2026-12-23 10:00:01', $e['time'] );
		$this->assertSame( '/var/www/html/wp-content/plugins/foo/foo.php', $e['file'] );
		$this->assertSame( 12, $e['line'] );
		$this->assertGreaterThanOrEqual( 2, count( $e['frames'] ) );
		$this->assertStringContainsString( 'Call to undefined function foo_missing()', $e['message'] );
	}

	public function test_location_on_line_format() {
		$e = $this->entries()[1];
		$this->assertSame( '/var/www/html/wp-content/themes/twenty/functions.php', $e['file'] );
		$this->assertSame( 40, $e['line'] );
		$this->assertStringNotContainsString( ' on line ', $e['message'] );
	}

	public function test_database_error() {
		$e = $this->entries()[4];
		$this->assertSame( 'database', $e['type'] );
		$this->assertStringContainsString( 'SELECT * FROM wp_foo', $e['query'] );
		$this->assertStringContainsString( 'foo_query', $e['caller'] );
	}

	public function test_redeclare_related_file() {
		$e = $this->entries()[6];
		$this->assertSame( '/var/www/html/wp-content/plugins/a/a.php', $e['related_file'] );
		$this->assertSame( 5, $e['related_line'] );
	}

	public function test_normalisation_groups_identical_errors() {
		$e = $this->entries();
		// Same warning on two lines with different keys/line numbers groups together.
		$this->assertNotSame( '', LogParser::normalize_message( $e[1]['message'], 'warning' ) );
		$a = LogParser::normalize_message( 'Undefined offset: 12 in /var/www/html/wp-content/plugins/foo/a.php', 'notice' );
		$b = LogParser::normalize_message( 'Undefined offset: 99 in /var/www/html/wp-content/plugins/foo/a.php', 'notice' );
		$this->assertSame( $a, $b );
		$this->assertStringNotContainsString( '/var/www/html', $a );
	}

	public function test_entry_start_detection() {
		$this->assertTrue( LogParser::is_entry_start( '[23-Dec-2026 10:00:01 UTC] PHP Notice: x' ) );
		$this->assertTrue( LogParser::is_entry_start( 'PHP Warning:  y' ) );
		$this->assertFalse( LogParser::is_entry_start( '#0 {main}' ) );
	}

	public function test_garbage_does_not_crash() {
		$this->assertSame( array(), LogParser::parse( '' ) );
		$out = LogParser::parse( "random text\nmore text" );
		$this->assertIsArray( $out );
	}
}
