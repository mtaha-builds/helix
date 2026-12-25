<?php
/**
 * Maintenance feature: database cleanup and the hardening & fix center.
 *
 * @package Helix
 */

namespace Helix\Features\Maintenance;

use Helix\Features\BaseFeature;
use Helix\Features\Maintenance\Cleanup\Backups;
use Helix\Features\Maintenance\Cleanup\Categories;
use Helix\Features\Maintenance\Cleanup\Cleaner;
use Helix\Features\Maintenance\Hardening\Hardening;
use Helix\Features\Maintenance\Hardening\LoginGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only until an administrator acts: previews are SELECT queries, cleanups need explicit
 * confirmation and export every row first, and every hardening rule starts switched off.
 */
class Feature extends BaseFeature {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'maintenance';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Maintenance', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Database cleanup with previews and backups, plus reversible hardening rules.', 'helix' );
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array( LoginGuard::schema() );
	}

	/**
	 * Hooks. Public requests only read one small autoloaded option (helix_hardening) and add the
	 * hooks of rules that are switched on; nothing is enqueued.
	 *
	 * @return void
	 */
	public function register(): void {
		Hardening::boot();
		Cleaner::boot();
		if ( is_admin() ) {
			Backups::boot();
			// Store the (empty) state once so public requests read it from alloptions instead of
			// querying a missing option on every page view.
			if ( false === get_option( Hardening::OPTION, false ) ) {
				add_option( Hardening::OPTION, array( 'rules' => array() ), '', 'yes' );
			}
		}
		add_filter( 'helix_pillar_metrics', array( Integrations::class, 'pillar_metrics' ) );
		add_filter( 'helix_report_sections', array( Integrations::class, 'report_sections' ), 10, 2 );
		add_action( 'rest_api_init', array( new Controller(), 'register_routes' ) );
	}

	/**
	 * Scan modules.
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new Module() );
	}

	/**
	 * Knowledge entries for every code this feature emits.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		$docs_opt = array( 'WordPress: Optimization', 'https://developer.wordpress.org/advanced-administration/performance/optimization/' );
		$kb       = array(
			'maintenance.db_cleanup' => array(
				'title'   => __( 'Database has removable clutter', 'helix' ),
				'summary' => __( 'Old revisions, expired transients, spam and orphaned rows take space and slow some queries.', 'helix' ),
				'why'     => __( 'A lean database backs up faster and keeps admin screens and option lookups quick. The rows listed are not used by WordPress any more.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix > Maintenance > Database cleanup.', 'helix' ),
					__( 'Review the count and sample rows of each category.', 'helix' ),
					__( 'Clean one category at a time. Helix saves a backup of every removed row first.', 'helix' ),
				),
				'docs'    => array( $docs_opt ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'maintenance',
			),
			'maintenance.table_overhead' => array(
				'title'   => __( 'Tables have reclaimable overhead', 'helix' ),
				'summary' => __( 'MyISAM tables keep the space of deleted rows until they are optimized.', 'helix' ),
				'why'     => __( 'Overhead makes tables larger on disk and in backups. InnoDB manages free space itself, so only MyISAM tables are optimized.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix > Maintenance > Database cleanup > Tables.', 'helix' ),
					__( 'Optimize tables with overhead during a quiet period; MyISAM tables are locked while this runs.', 'helix' ),
				),
				'snippet'      => 'OPTIMIZE TABLE `wp_options`;',
				'snippet_lang' => 'sql',
				'docs'    => array( array( 'MySQL: OPTIMIZE TABLE', 'https://dev.mysql.com/doc/refman/8.0/en/optimize-table.html' ) ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'performance',
			),
			'maintenance.hardening' => array(
				'title'   => __( 'Optional hardening rules are available', 'helix' ),
				'summary' => __( 'Some low-risk protections are not in place yet.', 'helix' ),
				'why'     => __( 'Each rule removes one common attack path. None is required, and each one explains what it changes before you switch it on.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix > Maintenance > Hardening.', 'helix' ),
					__( 'Read the risk note of each rule, then switch on the ones that suit this site.', 'helix' ),
					__( 'Use "Revert all" if anything behaves differently.', 'helix' ),
				),
				'docs'    => array( array( 'WordPress: Hardening WordPress', 'https://developer.wordpress.org/advanced-administration/security/hardening/' ) ),
				'effort'  => 'minutes',
				'impact'  => 'medium',
				'pillar'  => 'security',
			),
		);
		foreach ( Categories::all() as $def ) {
			$kb[ $def['code'] ] = array(
				'title'   => $def['label'],
				'summary' => $def['description'],
				'why'     => __( 'These rows are no longer used by WordPress. Removing them makes the database smaller and backups faster.', 'helix' ),
				'steps'   => array(
					__( 'Open Helix > Maintenance > Database cleanup.', 'helix' ),
					__( 'Check the sample rows, then choose Clean and confirm.', 'helix' ),
					__( 'A gzip SQL backup of the removed rows is kept (last five cleanups) and can be downloaded or imported to restore.', 'helix' ),
				),
				'docs'    => array( $docs_opt ),
				'effort'  => 'minutes',
				'impact'  => 'low',
				'pillar'  => 'maintenance',
			);
		}
		foreach ( Hardening::definitions() as $def ) {
			$snippet = ! empty( $def['snippets'] ) ? $def['snippets'][0] : null;
			$kb[ $def['code'] ] = array(
				'title'        => $def['title'],
				'summary'      => $def['summary'],
				'why'          => $def['why'],
				'steps'        => array(
					__( 'Open Helix > Maintenance > Hardening.', 'helix' ),
					/* translators: %s: what changes */
					sprintf( __( 'What changes: %s', 'helix' ), $def['changes'] ),
					/* translators: %s: risk */
					sprintf( __( 'Risk: %s', 'helix' ), $def['risk_text'] ),
				),
				'snippet'      => $snippet ? $snippet[2] : '',
				'snippet_lang' => $snippet ? $snippet[0] : '',
				'docs'         => array( array( 'WordPress: Hardening WordPress', 'https://developer.wordpress.org/advanced-administration/security/hardening/' ) ),
				'effort'       => 'minutes',
				'impact'       => 'high' === $def['risk'] ? 'low' : 'medium',
				'pillar'       => 'security',
			);
		}
		return $kb;
	}
}
