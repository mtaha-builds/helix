<?php
/**
 * A single finding (becomes an issue).
 *
 * @package Helix
 */

namespace Helix\Diagnostics;

use Helix\Helpers\Environment;
use Helix\Issues\Fingerprint;
use Helix\Issues\SeverityManager;

defined( 'ABSPATH' ) || exit;

/**
 * Fluent value object.
 */
final class Finding {

	/**
	 * Allowed issue types.
	 *
	 * @var string[]
	 */
	const TYPES = array( 'ERR', 'SEC', 'PRF', 'CMP', 'DB', 'BUG', 'REC' );

	/**
	 * Allowed confidences.
	 *
	 * @var string[]
	 */
	const CONFIDENCES = array( 'confirmed', 'likely', 'possible', 'informational' );

	/**
	 * Allowed source types.
	 *
	 * @var string[]
	 */
	const SOURCE_TYPES = array( 'core', 'plugin', 'theme', 'mu-plugin', 'dropin', 'server', 'database', 'config', 'other' );

	/**
	 * Category.
	 *
	 * @var string
	 */
	private $category;

	/**
	 * Pillar ('' = derived from category/check via Pillars::for_check()).
	 *
	 * @var string
	 */
	private $pillar = '';

	/**
	 * Severity.
	 *
	 * @var string
	 */
	private $severity;

	/**
	 * Title.
	 *
	 * @var string
	 */
	private $title;

	/**
	 * Type ('' = default for category).
	 *
	 * @var string
	 */
	private $type = '';

	/**
	 * Confidence.
	 *
	 * @var string
	 */
	private $confidence = 'likely';

	/**
	 * Description.
	 *
	 * @var string
	 */
	private $description = '';

	/**
	 * Evidence.
	 *
	 * @var array
	 */
	private $evidence = array();

	/**
	 * Recommendation.
	 *
	 * @var array
	 */
	private $recommendation = array();

	/**
	 * Source.
	 *
	 * @var array
	 */
	private $source = array(
		'type' => 'other',
		'slug' => '',
		'file' => '',
		'line' => 0,
	);

	/**
	 * Fingerprint parts (empty = default).
	 *
	 * @var array
	 */
	private $parts = array();

	/**
	 * Occurrences.
	 *
	 * @var int
	 */
	private $occurrences = 1;

	/**
	 * First seen (UTC).
	 *
	 * @var string|null
	 */
	private $first_seen = null;

	/**
	 * Last seen (UTC).
	 *
	 * @var string|null
	 */
	private $last_seen = null;

	/**
	 * Check slug.
	 *
	 * @var string
	 */
	private $check = '';

	/**
	 * Constructor.
	 *
	 * @param string $category Category.
	 * @param string $severity Severity.
	 * @param string $title    Title.
	 */
	private function __construct( string $category, string $severity, string $title ) {
		$this->category = sanitize_key( $category );
		$this->severity = SeverityManager::normalize_severity( $severity );
		$this->title    = $title;
	}

	/**
	 * Factory.
	 *
	 * @param string $category Category slug.
	 * @param string $severity critical|high|medium|low|info.
	 * @param string $title    Title.
	 * @return self
	 */
	public static function make( string $category, string $severity, string $title ): self {
		return new self( $category, $severity, $title );
	}

	/**
	 * Issue type.
	 *
	 * @param string $type Type.
	 * @return self
	 */
	public function type( string $type ): self {
		$type       = strtoupper( $type );
		$this->type = in_array( $type, self::TYPES, true ) ? $type : '';
		return $this;
	}

	/**
	 * Pillar override (security|performance|reliability|seo|accessibility|content|maintenance).
	 *
	 * @param string $pillar Pillar.
	 * @return self
	 */
	public function pillar( string $pillar ): self {
		if ( Pillars::is_valid( $pillar ) ) {
			$this->pillar = $pillar;
		}
		return $this;
	}

	/**
	 * Effective pillar.
	 *
	 * @return string
	 */
	public function get_pillar(): string {
		return '' !== $this->pillar ? $this->pillar : Pillars::for_check( $this->category, $this->check );
	}

	/**
	 * Set the confidence.
	 *
	 * @param string $c Confidence.
	 * @return self
	 */
	public function confidence( string $c ): self {
		$c                = strtolower( $c );
		$this->confidence = in_array( $c, self::CONFIDENCES, true ) ? $c : 'likely';
		return $this;
	}

	/**
	 * Description.
	 *
	 * @param string $text Text.
	 * @return self
	 */
	public function description( string $text ): self {
		$this->description = $text;
		return $this;
	}

	/**
	 * Evidence (merged).
	 *
	 * @param array $evidence Evidence.
	 * @return self
	 */
	public function evidence( array $evidence ): self {
		$this->evidence = array_merge( $this->evidence, $evidence );
		return $this;
	}

	/**
	 * Recommendation.
	 *
	 * @param array $r Keys: what, why, impact, how, priority, developer_required, current, suggested, where, hosting_access.
	 * @return self
	 */
	public function recommendation( array $r ): self {
		$out = array();
		foreach ( array( 'what', 'why', 'impact', 'how', 'current', 'suggested', 'where' ) as $key ) {
			if ( isset( $r[ $key ] ) ) {
				$out[ $key ] = is_scalar( $r[ $key ] ) ? (string) $r[ $key ] : $r[ $key ];
			}
		}
		$out['priority']           = SeverityManager::normalize_severity( isset( $r['priority'] ) ? (string) $r['priority'] : $this->severity );
		$out['developer_required'] = ! empty( $r['developer_required'] );
		$out['hosting_access']     = ! empty( $r['hosting_access'] );
		$this->recommendation      = $out;
		return $this;
	}

	/**
	 * Source of the problem.
	 *
	 * @param string $type Source type.
	 * @param string $slug Slug.
	 * @param string $file File (made relative).
	 * @param int    $line Line.
	 * @return self
	 */
	public function source( string $type, string $slug = '', string $file = '', int $line = 0 ): self {
		$type         = strtolower( $type );
		$this->source = array(
			'type' => in_array( $type, self::SOURCE_TYPES, true ) ? $type : 'other',
			'slug' => $slug,
			'file' => '' === $file ? '' : Environment::relative_path( $file ),
			'line' => max( 0, $line ),
		);
		return $this;
	}

	/**
	 * Stable identity parts.
	 *
	 * @param array $parts Parts.
	 * @return self
	 */
	public function fingerprint_parts( array $parts ): self {
		$this->parts = array_values( $parts );
		return $this;
	}

	/**
	 * Occurrences (grouped log errors).
	 *
	 * @param int         $count      Count.
	 * @param string|null $first_seen UTC Y-m-d H:i:s.
	 * @param string|null $last_seen  UTC Y-m-d H:i:s.
	 * @return self
	 */
	public function occurrences( int $count, ?string $first_seen = null, ?string $last_seen = null ): self {
		$this->occurrences = max( 1, $count );
		$this->first_seen  = $first_seen;
		$this->last_seen   = $last_seen;
		return $this;
	}

	/**
	 * Check slug.
	 *
	 * @param string $check Check.
	 * @return self
	 */
	public function check( string $check ): self {
		$this->check = $check;
		return $this;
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
	 * Category.
	 *
	 * @return string
	 */
	public function get_category(): string {
		return $this->category;
	}

	/**
	 * Severity.
	 *
	 * @return string
	 */
	public function get_severity(): string {
		return $this->severity;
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
	 * Resolved type.
	 *
	 * @return string
	 */
	public function get_type(): string {
		return '' !== $this->type ? $this->type : ModuleRegistry::default_type( $this->category );
	}

	/**
	 * Stored shape.
	 *
	 * @return array
	 */
	public function to_array(): array {
		$array                = array(
			'category'       => $this->category,
			'pillar'         => $this->get_pillar(),
			'type'           => $this->get_type(),
			'severity'       => $this->severity,
			'confidence'     => $this->confidence,
			'title'          => $this->title,
			'description'    => $this->description,
			'evidence'       => $this->evidence,
			'recommendation' => $this->recommendation,
			'source'         => $this->source,
			'check'          => $this->check,
			'fingerprint'    => '',
			'occurrences'    => $this->occurrences,
			'first_seen'     => $this->first_seen,
			'last_seen'      => $this->last_seen,
		);
		$array['fingerprint'] = Fingerprint::from_finding( array_merge( $array, array( 'fingerprint_parts' => $this->parts ) ) );
		return HostAdapter::adapt( $array );
	}
}
