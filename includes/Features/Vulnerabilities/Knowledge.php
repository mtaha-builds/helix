<?php
/**
 * Knowledge entries for every code this feature emits.
 *
 * @package Helix
 */

namespace Helix\Features\Vulnerabilities;

defined( 'ABSPATH' ) || exit;

/**
 * KB entries (codes vulnerabilities.<check>).
 */
class Knowledge {

	/**
	 * Entries.
	 *
	 * @return array
	 */
	public static function entries() {
		return array(
			'vulnerabilities.known'     => array(
				'title'        => __( 'Known vulnerability in a component', 'helix' ),
				'summary'      => __( 'An installed version of WordPress, a plugin or a theme is listed in a public vulnerability database.', 'helix' ),
				'why'          => __( 'Once a vulnerability is published, automated scanners probe sites for it within days. Most WordPress compromises use known, already-fixed vulnerabilities.', 'helix' ),
				'steps'        => array(
					__( 'Take a backup (on WordPress.com backups are automatic).', 'helix' ),
					__( 'Update the component to the fixed version shown by Helix.', 'helix' ),
					__( 'If no fix exists, deactivate the component or replace it until one ships.', 'helix' ),
					__( 'Run "Check now" on the Vulnerabilities page to confirm the finding is gone.', 'helix' ),
				),
				'snippet'      => 'wp plugin update <slug>',
				'snippet_lang' => 'bash',
				'docs'         => array(
					array( 'WPVulnerability.net', 'https://www.wpvulnerability.net/' ),
					array( 'Updating WordPress', 'https://wordpress.org/documentation/article/updating-wordpress/' ),
				),
				'effort'       => 'minutes',
				'impact'       => 'high',
				'pillar'       => 'security',
			),
			'vulnerabilities.closed'    => array(
				'title'        => __( 'Plugin closed on wordpress.org', 'helix' ),
				'summary'      => __( 'The plugin was removed from the wordpress.org directory and gets no further updates there.', 'helix' ),
				'why'          => __( 'Plugins are often closed because of an unfixed security issue or because the author stopped maintaining them. Either way, no security fixes will arrive.', 'helix' ),
				'steps'        => array(
					__( 'Read the closure reason shown by Helix.', 'helix' ),
					__( 'Find a maintained plugin that does the same job.', 'helix' ),
					__( 'Switch over on a staging copy first, then deactivate and delete the closed plugin.', 'helix' ),
				),
				'snippet'      => '',
				'snippet_lang' => '',
				'docs'         => array( array( 'Plugin directory guidelines', 'https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/' ) ),
				'effort'       => 'hour',
				'impact'       => 'high',
				'pillar'       => 'security',
			),
			'vulnerabilities.abandoned' => array(
				'title'        => __( 'Plugin without recent updates', 'helix' ),
				'summary'      => __( 'The plugin has not had a release on wordpress.org for longer than the threshold you set (two years by default).', 'helix' ),
				'why'          => __( 'Unmaintained plugins fall behind PHP and WordPress changes and are unlikely to receive security fixes. Some small plugins are simply finished, so this is a prompt to check, not a verdict.', 'helix' ),
				'steps'        => array(
					__( 'Check the support forum and changelog for signs of life.', 'helix' ),
					__( 'If the plugin is unmaintained, plan a replacement.', 'helix' ),
				),
				'snippet'      => '',
				'snippet_lang' => '',
				'docs'         => array( array( 'Choosing plugins', 'https://wordpress.org/documentation/article/manage-plugins/' ) ),
				'effort'       => 'hour',
				'impact'       => 'low',
				'pillar'       => 'maintenance',
			),
			'vulnerabilities.files'     => array(
				'title'        => __( 'File integrity changes', 'helix' ),
				'summary'      => __( 'Code files changed since the baseline, differ from the official release, or executable files sit in the uploads folder.', 'helix' ),
				'why'          => __( 'Attackers who get in usually leave a backdoor: a modified core or plugin file, or a PHP file hidden among uploads. Unexpected changes are worth a look even when they turn out to be a developer edit.', 'helix' ),
				'steps'        => array(
					__( 'Open File integrity and review the files flagged as suspicious or different from wordpress.org first.', 'helix' ),
					__( 'For plugins that differ from wordpress.org, reinstall the same version from wordpress.org.', 'helix' ),
					__( 'For core, use Dashboard > Updates > Re-install (not needed on WordPress.com, where core is host-managed).', 'helix' ),
					__( 'Remove unknown PHP files from uploads through your host file manager or SFTP after confirming they are not needed. Helix never deletes files.', 'helix' ),
					__( 'Once everything is expected, select "Accept changes" to update the baseline.', 'helix' ),
				),
				'snippet'      => "wp core verify-checksums\nwp plugin verify-checksums --all",
				'snippet_lang' => 'bash',
				'docs'         => array(
					array( 'wp core verify-checksums', 'https://developer.wordpress.org/cli/commands/core/verify-checksums/' ),
					array( 'wp plugin verify-checksums', 'https://developer.wordpress.org/cli/commands/plugin/verify-checksums/' ),
					array( 'Hardening WordPress', 'https://developer.wordpress.org/advanced-administration/security/hardening/' ),
				),
				'effort'       => 'hour',
				'impact'       => 'high',
				'pillar'       => 'security',
			),
		);
	}
}
