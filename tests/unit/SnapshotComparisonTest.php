<?php
/**
 * Snapshot comparison (pure parts) tests.
 *
 * @package Helix
 */

use PHPUnit\Framework\TestCase;
use Helix\Snapshots\SnapshotComparison;

// phpcs:disable

final class SnapshotComparisonTest extends TestCase {

	private function env_a() {
		return array(
			'wp'            => '6.8',
			'php'           => '8.1.2',
			'db_server'     => 'MariaDB 10.4',
			'server'        => 'Apache',
			'theme'         => 'Twenty',
			'theme_version' => '1.0',
			'timezone'      => 'UTC',
			'php_sapi'      => 'cli',
			'plugins'       => array(
				array( 'slug' => 'akismet', 'name' => 'Akismet', 'version' => '5.0', 'active' => true ),
				array( 'slug' => 'hello', 'name' => 'Hello', 'version' => '1.7', 'active' => true ),
				array( 'slug' => 'same', 'name' => 'Same', 'version' => '2.0', 'active' => true ),
			),
			'themes'        => array(),
		);
	}

	private function env_b() {
		$b              = $this->env_a();
		$b['wp']        = '6.9';
		$b['php']       = '8.2.0';
		$b['timezone']  = 'Europe/Paris';
		$b['php_sapi']  = 'apache2handler';
		$b['plugins']   = array(
			array( 'slug' => 'akismet', 'name' => 'Akismet', 'version' => '5.3', 'active' => true ),
			array( 'slug' => 'same', 'name' => 'Same', 'version' => '2.0', 'active' => false ),
			array( 'slug' => 'new', 'name' => 'New One', 'version' => '0.1', 'active' => true ),
		);
		return $b;
	}

	public function test_core_and_php_changes() {
		$s = SnapshotComparison::software( $this->env_a(), $this->env_b() );
		$this->assertSame( array( 'from' => '6.8', 'to' => '6.9', 'changed' => true ), $s['core'] );
		$this->assertTrue( $s['php']['changed'] );
		$this->assertFalse( $s['db']['changed'] );
		$this->assertFalse( $s['theme']['changed'] );
	}

	public function test_plugin_changes() {
		$s       = SnapshotComparison::software( $this->env_a(), $this->env_b() );
		$by_slug = array();
		foreach ( $s['plugins'] as $p ) {
			$by_slug[ $p['slug'] ] = $p;
		}
		$this->assertSame( 'updated', $by_slug['akismet']['change'] );
		$this->assertSame( 'up', $by_slug['akismet']['direction'] );
		$this->assertSame( 'added', $by_slug['new']['change'] );
		$this->assertSame( 'removed', $by_slug['hello']['change'] );
		$this->assertArrayNotHasKey( 'same', $by_slug, 'activation-only change is not a software change' );
	}

	public function test_downgrade_direction() {
		$c = SnapshotComparison::components(
			array( array( 'slug' => 'x', 'version' => '2.0' ) ),
			array( array( 'slug' => 'x', 'version' => '1.9' ) )
		);
		$this->assertSame( 'down', $c[0]['direction'] );
	}

	public function test_environment_changes() {
		$changes = SnapshotComparison::environment_changes( $this->env_a(), $this->env_b() );
		$keys    = array_column( $changes, 'key' );
		$this->assertContains( 'timezone', $keys );
		$this->assertContains( 'plugin_active:same', $keys );
		$this->assertNotContains( 'php_sapi', $keys, 'ignored key' );
		$this->assertNotContains( 'wp', $keys, 'software keys are reported in software' );
	}

	public function test_identical_environments_have_no_changes() {
		$this->assertSame( array(), SnapshotComparison::environment_changes( $this->env_a(), $this->env_a() ) );
		$this->assertSame( array(), SnapshotComparison::components( $this->env_a()['plugins'], $this->env_a()['plugins'] ) );
	}
}
