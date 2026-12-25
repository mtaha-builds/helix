<?php
/**
 * Redactor tests.
 *
 * @package Helix
 */

use PHPUnit\Framework\TestCase;
use Helix\Security\Redactor;

// phpcs:disable

final class RedactorTest extends TestCase {

	public function test_sensitive_keys_are_masked() {
		$out = Redactor::redact(
			array(
				'password'    => 'hunter2secret',
				'db_password' => 'x',
				'api_key'     => 'AbCdEf0123456789XyZ',
				'AUTH_SALT'   => 'some salt value 123',
				'title'       => 'A normal title',
				'nested'      => array( 'smtp_pass' => 'p4ss' ),
			)
		);
		$this->assertSame( Redactor::MASK, $out['password'] );
		$this->assertSame( Redactor::MASK, $out['db_password'] );
		$this->assertSame( Redactor::MASK, $out['api_key'] );
		$this->assertSame( Redactor::MASK, $out['AUTH_SALT'] );
		$this->assertSame( 'A normal title', $out['title'] );
		$this->assertSame( Redactor::MASK, $out['nested']['smtp_pass'] );
	}

	public function test_secrets_inside_strings_are_removed() {
		$text = 'Connect failed: password=hunter2secret&user=admin token=abcdef0123456789ABCDEF';
		$out  = Redactor::redact_string( $text );
		$this->assertStringNotContainsString( 'hunter2secret', $out );
		$this->assertStringNotContainsString( 'abcdef0123456789ABCDEF', $out );
	}

	public function test_authorization_header_and_bearer_tokens() {
		$out = Redactor::redact_string( 'Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOjF9.abcDEF123' );
		$this->assertStringNotContainsString( 'eyJhbGciOiJIUzI1NiJ9', $out );
	}

	public function test_absolute_paths_become_relative() {
		$out = Redactor::redact_string( 'Error in /var/www/html/wp-content/plugins/foo/foo.php on line 3' );
		$this->assertStringNotContainsString( '/var/www/html', $out );
		$this->assertStringContainsString( 'wp-content/plugins/foo/foo.php', $out );
	}

	public function test_paths_outside_root_are_hidden() {
		$out = Redactor::redact_string( 'include(/home/someuser/secret/config.php) failed' );
		$this->assertStringNotContainsString( '/home/someuser', $out );
	}

	public function test_email_masking() {
		$this->assertSame( 'j***@example.com', Redactor::mask_email( 'john.doe@example.com' ) );
		$out = Redactor::redact( array( 'note' => 'mail jane@example.org now' ), array( 'emails' => true ) );
		$this->assertStringNotContainsString( 'jane@example.org', $out['note'] );
		$this->assertStringContainsString( '***@example.org', $out['note'] );
	}

	public function test_emails_kept_when_not_requested() {
		$out = Redactor::redact( array( 'note' => 'mail jane@example.org now' ) );
		$this->assertStringContainsString( 'jane@example.org', $out['note'] );
	}

	public function test_is_sensitive_key() {
		$this->assertTrue( Redactor::is_sensitive_key( 'secretKey', 'value' ) );
		$this->assertTrue( Redactor::is_sensitive_key( 'session_token', 'abc' ) );
		$this->assertFalse( Redactor::is_sensitive_key( 'title', 'hello' ) );
		$this->assertFalse( Redactor::is_sensitive_key( 'cache_key', 'posts' ) );
	}

	public function test_non_string_scalars_survive() {
		$out = Redactor::redact( array( 'count' => 5, 'ok' => true, 'ratio' => 0.5, 'none' => null ) );
		$this->assertSame( 5, $out['count'] );
		$this->assertTrue( $out['ok'] );
		$this->assertSame( 0.5, $out['ratio'] );
		$this->assertNull( $out['none'] );
	}
}
