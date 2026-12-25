<?php
/**
 * Example feature (folders starting with "_" are never loaded). Copy to includes/Features/<Studly>/.
 *
 * @package Helix
 */

namespace Helix\Features\_Example;

use Helix\Core\Jobs;
use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ScanContext;
use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal feature: a table, a setting, a scan module, a knowledge entry and a job.
 */
class Feature extends BaseFeature {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'example';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Example', 'helix' );
	}

	/**
	 * Tier.
	 *
	 * @return string
	 */
	public function tier() {
		return 'early-access';
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Shows how a Helix feature is put together.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return array( 'threshold' => 10 );
	}

	/**
	 * Schema ({prefix} = wp_hlx_, {charset} = charset collate).
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			'CREATE TABLE {prefix}example_items (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL DEFAULT \'\',
  created_at datetime NOT NULL DEFAULT \'0000-00-00 00:00:00\',
  PRIMARY KEY  (id)
) {charset};',
		);
	}

	/**
	 * Hooks (only when enabled). Keep public-page cost at zero: register admin/REST/cron hooks only.
	 *
	 * @return void
	 */
	public function register(): void {
		Jobs::register(
			'example_count',
			static function ( $cursor, array $args, $deadline ) {
				$i = (int) $cursor;
				while ( $i < 100 && microtime( true ) < $deadline ) {
					++$i;
				}
				return array(
					'cursor'   => $i,
					'done'     => $i >= 100,
					'progress' => $i,
					'total'    => 100,
				);
			}
		);
		add_action(
			'helix_event',
			static function ( $event ) {
				unset( $event ); // React to events here.
			}
		);
	}

	/**
	 * Modules joining the main scan.
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new ExampleModule() );
	}

	/**
	 * Knowledge entries.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		return array(
			'example.hello' => array(
				'title'        => __( 'Example guide', 'helix' ),
				'summary'      => __( 'One sentence on what is wrong.', 'helix' ),
				'why'          => __( 'Why it matters.', 'helix' ),
				'steps'        => array( __( 'Step one.', 'helix' ), __( 'Step two.', 'helix' ) ),
				'snippet'      => "define( 'EXAMPLE', true );",
				'snippet_lang' => 'php',
				'docs'         => array( array( 'WordPress developer docs', 'https://developer.wordpress.org/' ) ),
				'effort'       => 'minutes',
				'impact'       => 'low',
				'pillar'       => 'maintenance',
			),
		);
	}
}

/**
 * Example scan module.
 */
class ExampleModule extends Module {

	/**
	 * Slug (also the finding category).
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'example';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Example', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Example checks.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array( 'hello' => __( 'Hello check', 'helix' ) );
	}

	/**
	 * Run one check.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		if ( 'hello' !== $check ) {
			return $this->unknown_check( $check );
		}
		$result = $this->result( $check );
		$result->finding(
			$this->finding( $check, 'info', __( 'Example finding', 'helix' ) )
				->pillar( 'maintenance' )
				->confidence( 'informational' )
				->description( __( 'Findings carry a pillar; see docs/HELIX.md.', 'helix' ) )
		);
		return $result;
	}
}
