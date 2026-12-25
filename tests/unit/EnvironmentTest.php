<?php
/**
 * Environment tests.
 *
 * @package Helix
 */

use PHPUnit\Framework\TestCase;
use Helix\Helpers\Environment;

// phpcs:disable

final class EnvironmentTest extends TestCase {

	/**
	 * @dataProvider local_hosts
	 */
	public function test_local_hosts( $host ) {
		$this->assertTrue( Environment::is_local_host( $host ), $host );
	}

	public function local_hosts() {
		return array(
			array( 'localhost' ),
			array( 'LOCALHOST.' ),
			array( '127.0.0.1' ),
			array( '127.10.20.30' ),
			array( '::1' ),
			array( '[::1]' ),
			array( 'site.localhost' ),
			array( 'shop.local' ),
			array( 'my-site.test' ),
			array( 'proj.ddev.site' ),
			array( 'proj.lndo.site' ),
		);
	}

	/**
	 * @dataProvider public_hosts
	 */
	public function test_public_hosts( $host ) {
		$this->assertFalse( Environment::is_local_host( $host ), $host );
	}

	public function public_hosts() {
		return array(
			array( 'example.com' ),
			array( 'localhost.example.com' ),
			array( 'test' ),
			array( 'local' ),
			array( '128.0.0.1' ),
			array( 'mytest.com' ),
			array( '' ),
		);
	}

	public function test_is_local_uses_home_url() {
		$prev                     = $GLOBALS['hlx_test_home'];
		$GLOBALS['hlx_test_home'] = 'http://localhost/wp';
		$this->assertTrue( Environment::is_local() );
		$GLOBALS['hlx_test_home'] = 'https://www.example.com';
		$this->assertFalse( Environment::is_local() );
		$GLOBALS['hlx_test_home'] = $prev;
	}

	public function test_bytes_and_format() {
		$this->assertSame( 128 * 1024 * 1024, Environment::bytes( '128M' ) );
		$this->assertSame( 1024 * 1024 * 1024, Environment::bytes( '1G' ) );
		$this->assertSame( 2048, Environment::bytes( '2k' ) );
		$this->assertStringContainsString( 'MB', Environment::format_bytes( 5 * 1024 * 1024 ) );
	}

	public function test_relative_path() {
		$this->assertSame( 'wp-content/plugins/a/b.php', Environment::relative_path( '/var/www/html/wp-content/plugins/a/b.php' ) );
		$this->assertSame( 'wp-config.php', Environment::relative_path( '/var/www/html/wp-config.php' ) );
		$this->assertSame( '[outside-root]/php.ini', Environment::relative_path( '/etc/php/8.2/php.ini' ) );
	}
}
