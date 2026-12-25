<?php
/**
 * Scan module: turns stored vulnerability and integrity data into findings. Makes no external
 * request (the daily job refreshes the data).
 *
 * @package Helix
 */

namespace Helix\Features\Vulnerabilities;

use Helix\Core\Settings;
use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Module "vulnerabilities".
 */
class VulnModule extends Module {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'vulnerabilities';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Vulnerabilities', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Known vulnerabilities, closed or abandoned plugins and file integrity.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'known'     => __( 'Known vulnerabilities in installed components', 'helix' ),
			'closed'    => __( 'Plugins closed on wordpress.org', 'helix' ),
			'abandoned' => __( 'Plugins without updates for a long time', 'helix' ),
			'files'     => __( 'File integrity', 'helix' ),
		);
	}

	/**
	 * Run a check.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		unset( $ctx );
		switch ( $check ) {
			case 'known':
				return $this->known();
			case 'closed':
			case 'abandoned':
				return $this->flags( $check );
			case 'files':
				return $this->files();
		}
		return $this->unknown_check( $check );
	}

	/**
	 * Vulnerable components (one finding per component).
	 *
	 * @return CheckResult
	 */
	private function known() {
		$result = $this->result( 'known' );
		$state  = Store::state();
		if ( empty( $state['last_checked'] ) ) {
			$result->status( 'skip' );
			$result->message( Settings::get( 'external_checks' ) ? __( 'No vulnerability check has run yet. Open Vulnerabilities and select "Check now".', 'helix' ) : __( 'External checks are off, so components are not compared with the vulnerability database.', 'helix' ) );
			return $result;
		}
		$groups = array();
		foreach ( Store::open_vulns( 1000 ) as $v ) {
			$k = $v['component_type'] . ':' . $v['slug'];
			if ( ! isset( $groups[ $k ] ) ) {
				$groups[ $k ] = array();
			}
			$groups[ $k ][] = $v;
		}
		foreach ( $groups as $list ) {
			$first  = $list[0];
			$worst  = $first['severity'];
			$fix    = '';
			$no_fix = 0;
			$cves   = array();
			foreach ( $list as $v ) {
				if ( Store::rank( $v['severity'] ) < Store::rank( $worst ) ) {
					$worst = $v['severity'];
				}
				if ( $v['unfixed'] || '' === $v['fixed_in'] ) {
					++$no_fix;
				} elseif ( '' === $fix || version_compare( $v['fixed_in'], $fix, '>' ) ) {
					$fix = $v['fixed_in'];
				}
				if ( $v['cve'] && count( $cves ) < 10 ) {
					$cves[] = $v['cve'];
				}
			}
			$n     = count( $list );
			/* translators: 1: component, 2: version, 3: count */
			$title = sprintf( _n( '%1$s %2$s has %3$d known vulnerability', '%1$s %2$s has %3$d known vulnerabilities', $n, 'helix' ), $first['name'], $first['version'], $n );
			if ( $fix && ! $no_fix ) {
				/* translators: %s: version */
				$what = sprintf( __( 'Update to %s or later; that release fixes every listed vulnerability.', 'helix' ), $fix );
			} elseif ( $fix ) {
				/* translators: %s: version */
				$what = sprintf( __( 'Update to %s or later. Some vulnerabilities have no fix yet: consider replacing or deactivating the component.', 'helix' ), $fix );
			} else {
				$what = __( 'No fixed version is known. Consider replacing or deactivating the component until the author ships a fix.', 'helix' );
			}
			$result->finding(
				$this->finding( 'known', $worst, $title )
					->pillar( 'security' )
					->confidence( 'likely' )
					->type( 'SEC' )
					->description( $first['title'] . ( $n > 1 ? ' (+' . ( $n - 1 ) . ')' : '' ) )
					->evidence(
						array(
							'component'       => $first['name'],
							'type'            => $first['component_type'],
							'installed'       => $first['version'],
							'fixed_in'        => $fix ? $fix : __( 'none known', 'helix' ),
							'cves'            => $cves ? implode( ', ', $cves ) : '',
							'vulnerabilities' => $n,
							'source'          => 'WPVulnerability.net',
						)
					)
					->recommendation(
						array(
							'what'               => $what,
							'why'                => __( 'Published vulnerabilities are scanned for automatically by attackers soon after disclosure.', 'helix' ),
							'current'            => $first['version'],
							'suggested'          => $fix,
							'where'              => 'core' === $first['component_type'] ? 'wp-admin/update-core.php' : ( 'theme' === $first['component_type'] ? 'wp-admin/themes.php' : 'wp-admin/plugins.php' ),
							'priority'           => in_array( $worst, array( 'critical', 'high' ), true ) ? 'high' : 'medium',
							'developer_required' => false,
						)
					)
					->source( $first['component_type'], $first['slug'] )
					->fingerprint_parts( array( 'vuln', $first['component_type'], $first['slug'] ) )
			);
		}
		if ( ! $groups ) {
			/* translators: %d: components */
			$result->message( sprintf( __( 'No known vulnerabilities in %d checked components.', 'helix' ), (int) $state['checked'] ) );
		}
		return $result;
	}

	/**
	 * Closed / abandoned plugins.
	 *
	 * @param string $check closed|abandoned.
	 * @return CheckResult
	 */
	private function flags( $check ) {
		$result = $this->result( $check );
		$years  = max( 1, (int) Feature::config()['abandoned_years'] );
		foreach ( Store::flagged_components() as $c ) {
			if ( 'closed' === $check && $c['closed'] ) {
				/* translators: %s: plugin */
				$title = sprintf( __( '%s was closed on wordpress.org', 'helix' ), $c['name'] );
				$result->finding(
					$this->finding( 'closed', $c['active'] ? 'high' : 'medium', $title )
						->pillar( 'security' )
						->confidence( 'confirmed' )
						->description( $c['closed_reason'] ? sprintf( /* translators: %s: reason */ __( 'Reason given by wordpress.org: %s. Closed plugins receive no updates, including security fixes.', 'helix' ), $c['closed_reason'] ) : __( 'Closed plugins receive no updates, including security fixes.', 'helix' ) )
						->evidence(
							array(
								'plugin'      => $c['name'],
								'version'     => $c['version'],
								'active'      => $c['active'] ? 'yes' : 'no',
								'closed_date' => (string) $c['closed_date'],
							)
						)
						->recommendation(
							array(
								'what'     => __( 'Replace the plugin with a maintained alternative, then remove it.', 'helix' ),
								'priority' => $c['active'] ? 'high' : 'medium',
							)
						)
						->source( 'plugin', $c['slug'] )
						->fingerprint_parts( array( 'closed', $c['slug'] ) )
				);
			}
			if ( 'abandoned' === $check && $c['abandoned'] && ! $c['closed'] ) {
				/* translators: 1: plugin, 2: years */
				$title = sprintf( __( '%1$s has not been updated in over %2$d years', 'helix' ), $c['name'], $years );
				$result->finding(
					$this->finding( 'abandoned', 'low', $title )
						->pillar( 'maintenance' )
						->confidence( 'possible' )
						->description( __( 'A long gap without releases often means the plugin is no longer maintained. It may still work fine; check the support forum before deciding.', 'helix' ) )
						->evidence(
							array(
								'plugin'       => $c['name'],
								'version'      => $c['version'],
								'last_updated' => (string) $c['last_updated'],
							)
						)
						->recommendation(
							array(
								'what'     => __( 'Look for a maintained alternative and plan a replacement.', 'helix' ),
								'priority' => 'low',
							)
						)
						->source( $c['component_type'], $c['slug'] )
						->fingerprint_parts( array( 'abandoned', $c['slug'] ) )
				);
			}
		}
		return $result;
	}

	/**
	 * File integrity summary findings.
	 *
	 * @return CheckResult
	 */
	private function files() {
		$result = $this->result( 'files' );
		$sum    = Integrity::summary();
		$counts = $sum['counts'];
		if ( empty( $sum['baseline_at'] ) ) {
			$result->status( 'skip' );
			$result->message( __( 'No file baseline yet. Open File integrity to create one.', 'helix' ) );
			return $result;
		}
		if ( $counts['suspicious'] > 0 ) {
			/* translators: %d: files */
			$result->finding(
				$this->finding( 'files', 'high', sprintf( _n( '%d executable file in the uploads folder', '%d executable files in the uploads folder', $counts['suspicious'], 'helix' ), $counts['suspicious'] ) )
					->pillar( 'security' )
					->confidence( 'likely' )
					->description( __( 'Uploads should only contain media. PHP files there are a common sign of a compromised site, although some plugins store small protective files.', 'helix' ) )
					->recommendation(
						array(
							'what'     => __( 'Review each file on the File integrity page. Remove anything you do not recognise (Helix never deletes files).', 'helix' ),
							'priority' => 'high',
						)
					)
					->fingerprint_parts( array( 'uploads_php' ) )
			);
		}
		if ( $counts['official_mismatch'] > 0 ) {
			/* translators: %d: files */
			$result->finding(
				$this->finding( 'files', 'high', sprintf( _n( '%d plugin file differs from the wordpress.org release', '%d plugin files differ from the wordpress.org release', $counts['official_mismatch'], 'helix' ), $counts['official_mismatch'] ) )
					->pillar( 'security' )
					->confidence( 'likely' )
					->description( __( 'These files do not match the official checksums of the installed version. Someone edited them, or the files were tampered with.', 'helix' ) )
					->recommendation(
						array(
							'what'     => __( 'Reinstall the affected plugins from wordpress.org (the same version), after checking whether the edits were intentional.', 'helix' ),
							'priority' => 'high',
						)
					)
					->fingerprint_parts( array( 'official_mismatch' ) )
			);
		}
		$changed = $counts['modified'] + $counts['added'] + $counts['removed'];
		if ( $changed > 0 ) {
			/* translators: %d: files */
			$result->finding(
				$this->finding( 'files', 'medium', sprintf( _n( '%d code file changed since the baseline', '%d code files changed since the baseline', $changed, 'helix' ), $changed ) )
					->pillar( 'security' )
					->confidence( 'possible' )
					->description( __( 'Files were added, modified or removed without a matching plugin or theme update. This is often a developer edit, sometimes an intrusion.', 'helix' ) )
					->evidence( array_intersect_key( $counts, array_flip( array( 'added', 'modified', 'removed' ) ) ) )
					->recommendation(
						array(
							'what'     => __( 'Review the changes and select "Accept changes" for the ones you expect.', 'helix' ),
							'priority' => 'medium',
						)
					)
					->fingerprint_parts( array( 'baseline_changes' ) )
			);
		}
		$core = is_array( $sum['core'] ) ? $sum['core'] : array();
		if ( ! Http::is_wpcom() && empty( $core['skipped'] ) && ( ! empty( $core['modified'] ) || ! empty( $core['unknown'] ) ) ) {
			$n = count( (array) ( isset( $core['modified'] ) ? $core['modified'] : array() ) ) + count( (array) ( isset( $core['unknown'] ) ? $core['unknown'] : array() ) );
			/* translators: %d: files */
			$result->finding(
				$this->finding( 'files', 'high', sprintf( _n( '%d WordPress core file is modified or unknown', '%d WordPress core files are modified or unknown', $n, 'helix' ), $n ) )
					->pillar( 'security' )
					->confidence( 'likely' )
					->description( __( 'Core files that differ from the official release, or extra PHP files inside wp-admin / wp-includes, are rarely legitimate.', 'helix' ) )
					->recommendation(
						array(
							'what'     => __( 'Reinstall WordPress from Dashboard > Updates ("Re-install version"), after a backup.', 'helix' ),
							'priority' => 'high',
						)
					)
					->fingerprint_parts( array( 'core_modified' ) )
			);
		}
		return $result;
	}
}
