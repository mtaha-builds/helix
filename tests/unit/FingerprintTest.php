<?php
/**
 * Fingerprint tests.
 *
 * @package Helix
 */

use PHPUnit\Framework\TestCase;
use Helix\Issues\Fingerprint;

// phpcs:disable

final class FingerprintTest extends TestCase {

	public function test_numbers_and_hex_are_normalised() {
		$this->assertSame( Fingerprint::normalize( 'Line 12 at 0xDEADBEEF' ), Fingerprint::normalize( 'Line 99 at 0x00ff10' ) );
		$this->assertSame( 'line # at #', Fingerprint::normalize( 'Line 12 at 0xDEADBEEF' ) );
	}

	public function test_quoted_strings_collapse() {
		$this->assertSame( Fingerprint::normalize( 'Undefined index "foo"' ), Fingerprint::normalize( "Undefined index 'bar'" ) );
	}

	public function test_case_and_whitespace() {
		$this->assertSame( 'hello world', Fingerprint::normalize( "  Hello \n\t  WORLD " ) );
	}

	public function test_absolute_paths_relative() {
		$a = Fingerprint::normalize( '/var/www/html/wp-content/plugins/foo/a.php' );
		$this->assertSame( 'wp-content/plugins/foo/a.php', $a );
	}

	public function test_from_finding_is_stable_and_sha1() {
		$f  = array(
			'category' => 'errors',
			'check'    => 'fatal',
			'title'    => 'Fatal error in foo.php line 10',
			'source'   => array( 'type' => 'plugin', 'slug' => 'foo', 'file' => 'wp-content/plugins/foo/foo.php' ),
		);
		$g  = $f;
		$g['title'] = 'Fatal error in foo.php line 42';
		$fp = Fingerprint::from_finding( $f );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{40}$/', $fp );
		$this->assertSame( $fp, Fingerprint::from_finding( $g ), 'line numbers must not change identity' );
		$h                   = $f;
		$h['source']['slug'] = 'bar';
		$this->assertNotSame( $fp, Fingerprint::from_finding( $h ) );
	}

	public function test_explicit_parts_win() {
		$a = Fingerprint::from_finding( array( 'title' => 'x', 'fingerprint_parts' => array( 'core', 'debug' ) ) );
		$b = Fingerprint::from_finding( array( 'title' => 'y', 'fingerprint_parts' => array( 'core', 'debug' ) ) );
		$this->assertSame( $a, $b );
		$this->assertSame( $a, Fingerprint::from_parts( array( 'core', 'debug' ) ) );
	}
}
