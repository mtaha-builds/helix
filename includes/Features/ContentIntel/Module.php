<?php
/**
 * Content checks in the main Helix scan. Reads stored content-scan results (cheap) and turns
 * them into grouped findings: one finding per problem type, with example posts as evidence.
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;

defined( 'ABSPATH' ) || exit;

/**
 * Category "content" (pillar content).
 */
class Module extends BaseModule {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'content';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Content', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Placeholder text, duplicates, freshness, readability and images in published content.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'defaults'    => __( 'WordPress default content', 'helix' ),
			'placeholder' => __( 'Placeholder and dummy text', 'helix' ),
			'empty'       => __( 'Empty published pages', 'helix' ),
			'duplicate'   => __( 'Near-duplicate content', 'helix' ),
			'dup_title'   => __( 'Duplicate titles', 'helix' ),
			'thin'        => __( 'Thin content', 'helix' ),
			'stale'       => __( 'Content freshness', 'helix' ),
			'readability' => __( 'Readability', 'helix' ),
			'headings'    => __( 'Heading structure', 'helix' ),
			'img_alt'     => __( 'Images without alt text', 'helix' ),
			'no_featured' => __( 'Missing featured images', 'helix' ),
			'ai_style'    => __( 'Possible machine-written text', 'helix' ),
		);
	}

	/**
	 * Per check: flag, severity, confidence and the finding title for $n posts.
	 *
	 * @param string $check Check.
	 * @param int    $n     Affected posts.
	 * @return array [ flag, severity, confidence, title ]
	 */
	private function spec( $check, $n ) {
		switch ( $check ) {
			case 'placeholder':
				/* translators: %d: number of posts */
				return array( 'placeholder', 'medium', 'likely', sprintf( _n( '%d published post contains placeholder text', '%d published posts contain placeholder text', $n, 'helix' ), $n ) );
			case 'empty':
				/* translators: %d: number of posts */
				return array( 'empty', 'medium', 'likely', sprintf( _n( '%d published post has no content', '%d published posts have no content', $n, 'helix' ), $n ) );
			case 'duplicate':
				/* translators: %d: number of posts */
				return array( 'duplicate', 'medium', 'likely', sprintf( _n( '%d post is a near-duplicate of another post', '%d posts are near-duplicates of another post', $n, 'helix' ), $n ) );
			case 'dup_title':
				/* translators: %d: number of posts */
				return array( 'dup_title', 'low', 'confirmed', sprintf( _n( '%d post shares its title with another post', '%d posts share their title with another post', $n, 'helix' ), $n ) );
			case 'thin':
				/* translators: %d: number of posts */
				return array( 'thin', 'low', 'likely', sprintf( _n( '%d post has thin content', '%d posts have thin content', $n, 'helix' ), $n ) );
			case 'stale':
				/* translators: %d: number of posts */
				return array( 'stale', 'low', 'possible', sprintf( _n( '%d post may be out of date', '%d posts may be out of date', $n, 'helix' ), $n ) );
			case 'readability':
				/* translators: %d: number of posts */
				return array( 'readability', 'low', 'possible', sprintf( _n( '%d post is very hard to read', '%d posts are very hard to read', $n, 'helix' ), $n ) );
			case 'headings':
				/* translators: %d: number of posts */
				return array( 'headings', 'low', 'likely', sprintf( _n( '%d post has heading-structure problems', '%d posts have heading-structure problems', $n, 'helix' ), $n ) );
			case 'img_alt':
				/* translators: %d: number of posts */
				return array( 'img_alt', 'medium', 'likely', sprintf( _n( '%d post contains images without alt text', '%d posts contain images without alt text', $n, 'helix' ), $n ) );
			case 'no_featured':
				/* translators: %d: number of posts */
				return array( 'no_featured', 'low', 'confirmed', sprintf( _n( '%d post has no featured image', '%d posts have no featured image', $n, 'helix' ), $n ) );
			case 'ai_style':
				/* translators: %d: number of posts */
				return array( 'ai_likely', 'info', 'possible', sprintf( _n( '%d post reads like machine-written text (estimate)', '%d posts read like machine-written text (estimate)', $n, 'helix' ), $n ) );
		}
		return array( '', 'info', 'possible', '' );
	}

	/**
	 * Run one check.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		if ( ! isset( $this->checks()[ $check ] ) ) {
			return $this->unknown_check( $check );
		}
		$result = $this->result( $check );
		if ( 'defaults' === $check ) {
			return $this->defaults( $result );
		}
		if ( ! Repository::exists() || ! get_option( Scanner::LAST_OPTION ) ) {
			return $result->status( 'skip' )->message( __( 'No content scan yet. Run one from Helix > Content.', 'helix' ) );
		}

		list( $flag )                            = $this->spec( $check, 0 );
		list( $rows, $total )                    = Repository::with_flag( $flag, 10 );
		list( , $severity, $confidence, $title ) = $this->spec( $check, (int) $total );
		if ( 0 === (int) $total ) {
			return $result->status( 'pass' )->message( __( 'No posts affected in the last content scan.', 'helix' ) );
		}
		$examples = array();
		foreach ( $rows as $r ) {
			$examples[] = sprintf( '%s (#%d)', '' !== $r['title'] ? $r['title'] : __( '(no title)', 'helix' ), (int) $r['post_id'] );
		}
		$kb = Knowledge::entries();
		$en = isset( $kb[ 'content.' . $check ] ) ? $kb[ 'content.' . $check ] : array();

		$finding = $this->finding( $check, $severity, $title )
			->type( 'REC' )
			->pillar( 'content' )
			->confidence( $confidence )
			->source( 'other', 'content' )
			->fingerprint_parts( array( 'content-intel', $check ) )
			->description( isset( $en['summary'] ) ? $en['summary'] : '' )
			->evidence(
				array(
					'affected' => (int) $total,
					'examples' => implode( '; ', $examples ),
					'where'    => admin_url( 'admin.php?page=helix#/content?flag=' . rawurlencode( $flag ) ),
				)
			)
			->recommendation(
				array(
					'what' => isset( $en['title'] ) ? $en['title'] : '',
					'why'  => isset( $en['why'] ) ? $en['why'] : '',
					'how'  => isset( $en['steps'] ) ? implode( ' ', $en['steps'] ) : '',
				)
			);
		if ( 'ai_style' === $check ) {
			$finding->confidence( 'possible' );
		}
		return $result->status( 'info' === $severity || 'low' === $severity ? 'info' : 'warn' )
			->message( $title )
			->finding( $finding )
			->limitation( 'ai_style' === $check ? __( 'Heuristic estimate from writing-style signals; it cannot prove who or what wrote a text.', 'helix' ) : '' );
	}

	/**
	 * Site-level WordPress defaults (direct, cheap queries; no scan needed).
	 *
	 * @param CheckResult $result Result.
	 * @return CheckResult
	 */
	private function defaults( CheckResult $result ) {
		$found   = array();
		$tagline = trim( (string) get_option( 'blogdescription' ) );
		if ( in_array( $tagline, array( 'Just another WordPress site', 'Un site utilisant WordPress', 'Juste un autre site WordPress' ), true ) ) {
			$found[] = sprintf( /* translators: %s: tagline */ __( 'Default tagline "%s"', 'helix' ), $tagline );
		}
		$hello = get_post( 1 );
		if ( $hello instanceof \WP_Post && 'publish' === $hello->post_status && 'post' === $hello->post_type && preg_match( '/^(Hello world!?|Bonjour tout le monde\s?!?)$/iu', trim( $hello->post_title ) ) ) {
			$found[] = __( 'The default "Hello world!" post is published', 'helix' );
		}
		$sample = get_post( 2 );
		if ( $sample instanceof \WP_Post && 'publish' === $sample->post_status && 'page' === $sample->post_type && preg_match( '/^(Sample Page|Page d.exemple)$/iu', trim( $sample->post_title ) ) ) {
			$found[] = __( 'The default "Sample Page" is published', 'helix' );
		}
		$comment = get_comment( 1 );
		if ( $comment && '1' === (string) $comment->comment_approved && in_array( $comment->comment_author, array( 'A WordPress Commenter', 'Un commentateur WordPress' ), true ) ) {
			$found[] = __( 'The default "A WordPress Commenter" comment is approved', 'helix' );
		}
		if ( ! $found ) {
			return $result->status( 'pass' )->message( __( 'No WordPress default content is live.', 'helix' ) );
		}
		$kb = Knowledge::entries();
		$en = $kb['content.defaults'];
		return $result->status( 'warn' )
			->message( implode( '; ', $found ) )
			->finding(
				$this->finding( 'defaults', 'low', __( 'WordPress default content is still live', 'helix' ) )
					->type( 'REC' )
					->pillar( 'content' )
					->confidence( 'confirmed' )
					->source( 'core' )
					->fingerprint_parts( array( 'content-intel', 'defaults' ) )
					->description( $en['summary'] )
					->evidence( array( 'found' => implode( '; ', $found ) ) )
					->recommendation(
						array(
							'what' => $en['title'],
							'why'  => $en['why'],
							'how'  => implode( ' ', $en['steps'] ),
						)
					)
			);
	}
}
