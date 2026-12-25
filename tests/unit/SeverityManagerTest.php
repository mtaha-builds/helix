<?php
/**
 * Severity / score tests.
 *
 * @package Helix
 */

use PHPUnit\Framework\TestCase;
use Helix\Issues\SeverityManager;

// phpcs:disable

final class SeverityManagerTest extends TestCase {

	private function issue( $sev, $conf = 'confirmed', $status = 'open' ) {
		return array( 'severity' => $sev, 'confidence' => $conf, 'status' => $status );
	}

	public function test_empty_is_healthy_100() {
		$this->assertSame( 100, SeverityManager::score( array() ) );
		$this->assertSame( 'healthy', SeverityManager::status( array() ) );
	}

	public function test_weights_and_confidence() {
		$this->assertSame( 75, SeverityManager::score( array( $this->issue( 'critical' ) ) ) );
		$this->assertSame( 88, SeverityManager::score( array( $this->issue( 'high' ) ) ) );
		$this->assertSame( 95, SeverityManager::score( array( $this->issue( 'medium' ) ) ) );
		$this->assertSame( 99, SeverityManager::score( array( $this->issue( 'low' ) ) ) );
		$this->assertSame( 100, SeverityManager::score( array( $this->issue( 'info' ) ) ) );
		// likely 0.8: 25*0.8 = 20.
		$this->assertSame( 80, SeverityManager::score( array( $this->issue( 'critical', 'likely' ) ) ) );
		// possible 0.5: 12*0.5 = 6.
		$this->assertSame( 94, SeverityManager::score( array( $this->issue( 'high', 'possible' ) ) ) );
		$this->assertSame( 100, SeverityManager::score( array( $this->issue( 'critical', 'informational' ) ) ) );
	}

	public function test_score_floor_zero() {
		$many = array_fill( 0, 10, $this->issue( 'critical' ) );
		$this->assertSame( 0, SeverityManager::score( $many ) );
	}

	public function test_closed_issues_do_not_count() {
		foreach ( array( 'resolved', 'ignored', 'false_positive', 'accepted_risk' ) as $st ) {
			$this->assertSame( 100, SeverityManager::score( array( $this->issue( 'critical', 'confirmed', $st ) ) ), $st );
		}
		foreach ( array( 'new', 'open', 'investigating', 'reopened' ) as $st ) {
			$this->assertSame( 75, SeverityManager::score( array( $this->issue( 'critical', 'confirmed', $st ) ) ), $st );
		}
	}

	public function test_status_rules() {
		$this->assertSame( 'critical', SeverityManager::status( array( $this->issue( 'critical', 'likely' ) ) ) );
		$this->assertSame( 'at_risk', SeverityManager::status( array( $this->issue( 'critical', 'possible' ) ) ) );
		$this->assertSame( 'at_risk', SeverityManager::status( array( $this->issue( 'high' ) ) ) );
		$this->assertSame( 'attention', SeverityManager::status( array( $this->issue( 'medium' ), $this->issue( 'low' ) ) ) );
		$this->assertSame( 'healthy', SeverityManager::status( array( $this->issue( 'low' ) ) ) );
		$this->assertSame( 'healthy', SeverityManager::status( array( $this->issue( 'high', 'confirmed', 'resolved' ) ) ) );
	}

	public function test_counts() {
		$c = SeverityManager::counts( array( $this->issue( 'high' ), $this->issue( 'high' ), $this->issue( 'low' ), $this->issue( 'medium', 'likely', 'resolved' ) ) );
		$this->assertSame( 2, $c['high'] );
		$this->assertSame( 1, $c['low'] );
		$this->assertSame( 0, $c['medium'] );
	}

	public function test_rank_orders_severities() {
		$this->assertLessThan( SeverityManager::rank( 'high' ), SeverityManager::rank( 'critical' ) );
		$this->assertLessThan( SeverityManager::rank( 'info' ), SeverityManager::rank( 'low' ) );
		$this->assertSame( 0, SeverityManager::rank( 'critical' ) );
	}
}
