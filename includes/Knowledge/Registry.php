<?php
/**
 * Knowledge base registry (fix guides keyed by code).
 *
 * @package Helix
 */

namespace Helix\Knowledge;

use Helix\Features\FeatureRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Entry shape: title, summary, why, steps[], snippet, snippet_lang, docs[[label,url]],
 * effort minutes|hour|day, impact low|medium|high, pillar.
 */
final class Registry {

	/**
	 * Entries keyed by code.
	 *
	 * @var array
	 */
	private static $entries = array();

	/**
	 * Add or replace an entry.
	 *
	 * @param string $code  Code (e.g. "seo.missing_title" or a check id).
	 * @param array  $entry Entry.
	 * @return void
	 */
	public static function add( $code, array $entry ) {
		$code = strtolower( preg_replace( '/[^A-Za-z0-9_.:\-]/', '', (string) $code ) );
		if ( '' === $code ) {
			return;
		}
		$docs = array();
		foreach ( isset( $entry['docs'] ) ? (array) $entry['docs'] : array() as $doc ) {
			$doc = array_values( (array) $doc );
			if ( isset( $doc[1] ) ) {
				$docs[] = array( (string) $doc[0], esc_url_raw( (string) $doc[1] ) );
			}
		}
		$effort = isset( $entry['effort'] ) ? (string) $entry['effort'] : 'minutes';
		$impact = isset( $entry['impact'] ) ? (string) $entry['impact'] : 'medium';
		$pillar = isset( $entry['pillar'] ) ? (string) $entry['pillar'] : 'reliability';

		self::$entries[ $code ] = array(
			'code'         => $code,
			'title'        => isset( $entry['title'] ) ? (string) $entry['title'] : '',
			'summary'      => isset( $entry['summary'] ) ? (string) $entry['summary'] : '',
			'why'          => isset( $entry['why'] ) ? (string) $entry['why'] : '',
			'steps'        => array_values( array_map( 'strval', isset( $entry['steps'] ) ? (array) $entry['steps'] : array() ) ),
			'snippet'      => isset( $entry['snippet'] ) ? (string) $entry['snippet'] : '',
			'snippet_lang' => isset( $entry['snippet_lang'] ) ? sanitize_key( $entry['snippet_lang'] ) : '',
			'docs'         => $docs,
			'effort'       => in_array( $effort, array( 'minutes', 'hour', 'day' ), true ) ? $effort : 'minutes',
			'impact'       => in_array( $impact, array( 'low', 'medium', 'high' ), true ) ? $impact : 'medium',
			'pillar'       => \Helix\Diagnostics\Pillars::is_valid( $pillar ) ? $pillar : 'reliability',
		);
	}

	/**
	 * One entry.
	 *
	 * @param string $code Code.
	 * @return array|null
	 */
	public static function get( $code ) {
		$all  = self::all();
		$code = strtolower( (string) $code );
		return isset( $all[ $code ] ) ? $all[ $code ] : null;
	}

	/**
	 * Every entry (feature knowledge loaded lazily; filter helix_knowledge).
	 *
	 * @return array
	 */
	public static function all() {
		FeatureRegistry::load_knowledge();
		/**
		 * Filters the knowledge base.
		 *
		 * @param array $entries code => entry.
		 */
		return (array) apply_filters( 'helix_knowledge', self::$entries );
	}

	/**
	 * Reset (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$entries = array();
	}
}
