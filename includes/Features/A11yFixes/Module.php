<?php
/**
 * Scan module: findings from stored results only (no HTTP, no content parsing during the main scan).
 *
 * @package Helix
 */

namespace Helix\Features\A11yFixes;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module as BaseModule;
use Helix\Diagnostics\ScanContext;
use Helix\Features\FeatureRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * "a11y-fix" category.
 */
class Module extends BaseModule {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'a11y-fix';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Accessibility fixes', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Images without alt text, empty headings and repeated ids in content, and switchable fixes for problems the accessibility audit found.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'fixes_available'    => __( 'Fixes available but off', 'helix' ),
			'images_missing_alt' => __( 'Images missing alt text', 'helix' ),
			'duplicate_ids'      => __( 'Repeated ids in content', 'helix' ),
			'empty_headings'     => __( 'Empty headings in content', 'helix' ),
		);
	}

	/**
	 * Run.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		if ( ! array_key_exists( $check, $this->checks() ) ) {
			return $this->unknown_check( $check );
		}
		$result = $this->result( $check );
		if ( 'fixes_available' === $check ) {
			return $this->fixes_available( $result );
		}
		$state = Scanner::state();
		if ( ! Repository::ready() || empty( $state['last_run_finished'] ) ) {
			return $result->status( 'skip' )
				->message( __( 'The alt text and markup check has not run yet. Start it from Accessibility fixes.', 'helix' ) )
				->limitation( __( 'This check reads stored results from its own background job.', 'helix' ) );
		}
		if ( 'images_missing_alt' === $check ) {
			return $this->images( $result, $state );
		}
		return $this->markup( $check, $result );
	}

	/**
	 * Fixes that address rules failing in the last audit but are switched off.
	 *
	 * @param CheckResult $result Result.
	 * @return CheckResult
	 */
	private function fixes_available( CheckResult $result ) {
		$feature = FeatureRegistry::get( 'a11y-fix' );
		$enabled = $feature ? Fixes::enabled_ids( $feature->settings() ) : array();
		$audit   = Service::audit_link( $enabled );
		if ( ! $audit['available'] || ! $audit['run_at'] ) {
			return $result->status( 'skip' )
				->message( __( 'No finished accessibility audit to compare with.', 'helix' ) )
				->limitation( __( 'Run an accessibility audit (Audits) so Helix can tell which fixes would help.', 'helix' ) );
		}
		$suggest = array();
		$rules   = array();
		foreach ( $audit['rules'] as $r ) {
			$off = array_diff( $r['fixes'], $r['fixes_on'] );
			if ( $r['fixes'] && $off && ! $r['fixes_on'] ) {
				foreach ( $off as $fix ) {
					$suggest[ $fix ] = true;
				}
				$rules[] = $r['id'] . ' (' . sprintf( /* translators: %d: pages */ _n( '%d page', '%d pages', $r['pages'], 'helix' ), $r['pages'] ) . ')';
			}
		}
		if ( ! $suggest ) {
			return $result->status( 'pass' )->message( __( 'No switched-off fix matches a failing audit rule.', 'helix' ) );
		}
		$cat    = Fixes::catalogue();
		$titles = array();
		foreach ( array_keys( $suggest ) as $id ) {
			$titles[] = $cat[ $id ]['title'];
		}
		$n = count( $titles );
		$result->status( 'warn' )->message( sprintf( /* translators: %d: count */ _n( '%d fix could help with failing audit rules.', '%d fixes could help with failing audit rules.', $n, 'helix' ), $n ) );
		$result->finding(
			$this->finding( 'fixes_available', 'low', sprintf( /* translators: %d: count */ _n( '%d accessibility fix is available but switched off', '%d accessibility fixes are available but switched off', $n, 'helix' ), $n ) )
				->type( 'REC' )
				->pillar( 'accessibility' )
				->confidence( 'likely' )
				->description( __( 'The last accessibility audit found problems that a switchable Helix fix addresses. The fixes are off until you preview and switch them on.', 'helix' ) )
				->evidence(
					array(
						'fixes'        => $titles,
						'fix_ids'      => array_keys( $suggest ),
						'audit_rules'  => $rules,
						'audit_run_at' => $audit['run_at'],
					)
				)
				->recommendation(
					array(
						'what'     => __( 'Preview the suggested fixes and switch on the ones you want', 'helix' ),
						'how'      => __( 'Open Accessibility fixes, use Preview on each suggested fix, then switch it on. Ask a developer to make the lasting change in the theme.', 'helix' ),
						'priority' => 'medium',
					)
				)
				->fingerprint_parts( array( 'a11y-fix', 'fixes_available' ) )
		);
		return $result;
	}

	/**
	 * Images missing alt.
	 *
	 * @param CheckResult $result Result.
	 * @param array       $state  Scanner state.
	 * @return CheckResult
	 */
	private function images( CheckResult $result, array $state ) {
		$c = Repository::image_counts();
		$result->data( array( 'images' => $c ) );
		if ( ! $c['open'] ) {
			return $result->status( 'pass' )->message( __( 'Every image checked has alt text or was marked decorative.', 'helix' ) );
		}
		$severity = $c['missing'] >= 50 ? 'medium' : ( $c['missing'] ? 'low' : 'info' );
		$result->status( $c['missing'] ? 'warn' : 'info' )->message( sprintf( /* translators: %d: count */ _n( '%d image needs alt text.', '%d images need alt text.', $c['open'], 'helix' ), $c['open'] ) );
		list( $rows ) = Repository::query_images(
			array(
				'status'   => 'open',
				'page'     => 1,
				'per_page' => 10,
			)
		);
		$examples = array();
		foreach ( $rows as $r ) {
			$examples[] = ( $r['file'] ? $r['file'] : $r['src'] ) . ( 'content' === $r['source'] ? ' (' . get_the_title( (int) $r['post_id'] ) . ')' : '' );
		}
		$result->finding(
			$this->finding( 'images_missing_alt', $severity, sprintf( /* translators: %d: count */ _n( '%d image has no alt text', '%d images have no alt text', $c['open'], 'helix' ), $c['open'] ) )
				->type( 'REC' )
				->pillar( 'accessibility' )
				->confidence( $c['missing'] ? 'confirmed' : 'possible' )
				->description(
					$c['empty']
						? sprintf( /* translators: %d: count */ __( 'Includes %d images in content with an empty alt (alt=""). That is right for decorative images, so review them before changing anything.', 'helix' ), $c['empty'] )
						: __( 'These images have no text alternative for screen readers.', 'helix' )
				)
				->evidence(
					array(
						'missing'      => $c['missing'],
						'empty_alt'    => $c['empty'],
						'media'        => $c['media'],
						'content'      => $c['content'],
						'examples'     => $examples,
						'last_checked' => Repository::iso( $state['last_run_finished'] ),
					)
				)
				->recommendation(
					array(
						'what' => __( 'Review and approve alt text in the alt text editor', 'helix' ),
						'how'  => __( 'Open Accessibility fixes > Alt text. Each image has suggestions from its own file name, caption and nearby heading; edit one, then save.', 'helix' ),
					)
				)
				->fingerprint_parts( array( 'a11y-fix', 'images_missing_alt' ) )
		);
		return $result;
	}

	/**
	 * Duplicate ids / empty headings.
	 *
	 * @param string      $check  Check.
	 * @param CheckResult $result Result.
	 * @return CheckResult
	 */
	private function markup( $check, CheckResult $result ) {
		$c    = Repository::markup_counts();
		$kind = 'duplicate_ids' === $check ? 'duplicate_id' : 'empty_heading';
		$n    = (int) $c[ $kind ];
		if ( ! $n ) {
			return $result->status( 'pass' )->message( 'duplicate_id' === $kind ? __( 'No repeated ids in published content.', 'helix' ) : __( 'No empty headings in published content.', 'helix' ) );
		}
		$title = 'duplicate_id' === $kind
			? sprintf( /* translators: %d: count */ _n( '%d id is repeated in published content', '%d ids are repeated in published content', $n, 'helix' ), $n )
			: sprintf( /* translators: %d: count */ _n( '%d empty heading in published content', '%d empty headings in published content', $n, 'helix' ), $n );
		$result->status( 'warn' )->message( $title );
		$result->finding(
			$this->finding( $check, 'low', $title )
				->type( 'REC' )
				->pillar( 'accessibility' )
				->confidence( 'confirmed' )
				->description(
					'duplicate_id' === $kind
						? __( 'The same id appears more than once in a post. Theme and plugin markup around the content is not included; the accessibility audit checks full pages.', 'helix' )
						: __( 'Heading elements with no text were found in post content.', 'helix' )
				)
				->evidence( array( 'count' => $n ) )
				->recommendation(
					array(
						'what' => 'duplicate_id' === $kind ? __( 'Give each element its own id', 'helix' ) : __( 'Delete or fill empty headings', 'helix' ),
						'how'  => __( 'Open Accessibility fixes > Markup report and edit each listed post.', 'helix' ),
					)
				)
				->fingerprint_parts( array( 'a11y-fix', $check ) )
		);
		return $result;
	}
}
