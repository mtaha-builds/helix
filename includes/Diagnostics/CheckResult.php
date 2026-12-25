<?php
/**
 * Result of one check.
 *
 * @package Helix
 */

namespace Helix\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Fluent value object returned by Module::run().
 */
final class CheckResult {

	/**
	 * Allowed statuses.
	 *
	 * @var string[]
	 */
	const STATUSES = array( 'pass', 'warn', 'fail', 'info', 'skip', 'na', 'error' );

	/**
	 * Module slug.
	 *
	 * @var string
	 */
	private $module;

	/**
	 * Check slug.
	 *
	 * @var string
	 */
	private $check;

	/**
	 * Title.
	 *
	 * @var string
	 */
	private $title;

	/**
	 * Status.
	 *
	 * @var string
	 */
	private $status = 'info';

	/**
	 * Message.
	 *
	 * @var string
	 */
	private $message = '';

	/**
	 * Data.
	 *
	 * @var array
	 */
	private $data = array();

	/**
	 * Findings.
	 *
	 * @var Finding[]
	 */
	private $findings = array();

	/**
	 * Limitation notes.
	 *
	 * @var string[]
	 */
	private $limitations = array();

	/**
	 * Duration in ms.
	 *
	 * @var float
	 */
	private $duration_ms = 0.0;

	/**
	 * Constructor.
	 *
	 * @param string $module Module.
	 * @param string $check  Check.
	 * @param string $title  Title.
	 */
	private function __construct( string $module, string $check, string $title ) {
		$this->module = $module;
		$this->check  = $check;
		$this->title  = $title;
	}

	/**
	 * Factory.
	 *
	 * @param string $module Module slug.
	 * @param string $check  Check slug.
	 * @param string $title  Title.
	 * @return self
	 */
	public static function make( string $module, string $check, string $title ): self {
		return new self( $module, $check, $title );
	}

	/**
	 * Set status.
	 *
	 * @param string $status Status.
	 * @return self
	 */
	public function status( string $status ): self {
		$status       = strtolower( $status );
		$this->status = in_array( $status, self::STATUSES, true ) ? $status : 'info';
		return $this;
	}

	/**
	 * Set message.
	 *
	 * @param string $message Message.
	 * @return self
	 */
	public function message( string $message ): self {
		$this->message = $message;
		return $this;
	}

	/**
	 * Set data (merged).
	 *
	 * @param array $data Data.
	 * @return self
	 */
	public function data( array $data ): self {
		$this->data = array_merge( $this->data, $data );
		return $this;
	}

	/**
	 * Add a finding.
	 *
	 * @param Finding $finding Finding.
	 * @return self
	 */
	public function finding( Finding $finding ): self {
		if ( '' === $finding->get_check() ) {
			$finding->check( $this->check );
		}
		$this->findings[] = $finding;
		return $this;
	}

	/**
	 * Add a limitation note.
	 *
	 * @param string $note Note.
	 * @return self
	 */
	public function limitation( string $note ): self {
		$note = trim( $note );
		if ( '' !== $note && ! in_array( $note, $this->limitations, true ) ) {
			$this->limitations[] = $note;
		}
		return $this;
	}

	/**
	 * Set duration (used by ScanManager).
	 *
	 * @param float $ms Milliseconds.
	 * @return self
	 */
	public function duration( float $ms ): self {
		$this->duration_ms = round( $ms, 1 );
		return $this;
	}

	/**
	 * Module slug.
	 *
	 * @return string
	 */
	public function get_module(): string {
		return $this->module;
	}

	/**
	 * Check slug.
	 *
	 * @return string
	 */
	public function get_check(): string {
		return $this->check;
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function get_title(): string {
		return $this->title;
	}

	/**
	 * Status.
	 *
	 * @return string
	 */
	public function get_status(): string {
		return $this->status;
	}

	/**
	 * Message.
	 *
	 * @return string
	 */
	public function get_message(): string {
		return $this->message;
	}

	/**
	 * Data.
	 *
	 * @return array
	 */
	public function get_data(): array {
		return $this->data;
	}

	/**
	 * Findings.
	 *
	 * @return Finding[]
	 */
	public function get_findings(): array {
		return $this->findings;
	}

	/**
	 * Limitation text ('' when none).
	 *
	 * @return string
	 */
	public function get_limitation(): string {
		return implode( ' ', $this->limitations );
	}

	/**
	 * Duration in ms.
	 *
	 * @return float
	 */
	public function get_duration_ms(): float {
		return $this->duration_ms;
	}

	/**
	 * Stored shape.
	 *
	 * @return array
	 */
	public function to_array(): array {
		$findings = array();
		foreach ( $this->findings as $finding ) {
			$findings[] = $finding->to_array();
		}
		return array(
			'module'      => $this->module,
			'check'       => $this->check,
			'title'       => $this->title,
			'status'      => $this->status,
			'message'     => $this->message,
			'data'        => $this->data,
			'findings'    => $findings,
			'limitation'  => $this->get_limitation(),
			'duration_ms' => $this->duration_ms,
		);
	}
}
