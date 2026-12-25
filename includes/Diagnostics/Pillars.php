<?php
/**
 * Pillars: the seven areas every finding belongs to.
 *
 * @package Helix
 */

namespace Helix\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Maps categories and individual checks to a pillar.
 */
final class Pillars {

	/**
	 * Pillar slugs.
	 *
	 * @var string[]
	 */
	const ALL = array( 'security', 'performance', 'reliability', 'seo', 'accessibility', 'content', 'maintenance' );

	/**
	 * Category => pillar default.
	 *
	 * @var array
	 */
	const CATEGORY = array(
		'core'        => 'maintenance',
		'server'      => 'reliability',
		'plugins'     => 'maintenance',
		'themes'      => 'maintenance',
		'database'    => 'performance',
		'security'    => 'security',
		'performance' => 'performance',
		'errors'      => 'reliability',
		'files'       => 'security',
		'cron'        => 'reliability',
		'rest'        => 'reliability',
		'media'       => 'content',
		'email'       => 'reliability',
		'config'      => 'reliability',
		'compat'      => 'maintenance',
	);

	/**
	 * "category.check" => pillar overrides.
	 *
	 * @var array
	 */
	const CHECK = array(
		'core.https'                    => 'security',
		'core.debug'                    => 'security',
		'core.xmlrpc'                   => 'security',
		'core.memory'                   => 'performance',
		'core.limits'                   => 'reliability',
		'core.urls'                     => 'reliability',
		'core.paths'                    => 'reliability',
		'core.multisite'                => 'reliability',
		'core.rest_api'                 => 'reliability',
		'core.wp_cron'                  => 'reliability',
		'core.constants'                => 'reliability',
		'core.site_health'              => 'reliability',
		'core.permalinks'               => 'seo',
		'server.php_version'            => 'maintenance',
		'server.php_memory'             => 'performance',
		'server.opcache'                => 'performance',
		'server.php_error_config'       => 'security',
		'server.disabled_functions'     => 'security',
		'server.crypto_libraries'       => 'security',
		'server.ssl_certificate'        => 'security',
		'server.database_server'        => 'maintenance',
		'plugins.php_errors'            => 'reliability',
		'plugins.conflicts_log'         => 'reliability',
		'plugins.missing_files'         => 'reliability',
		'plugins.paused'                => 'reliability',
		'plugins.duplicate_assets'      => 'performance',
		'plugins.stray_files'           => 'security',
		'themes.php_errors'             => 'reliability',
		'themes.paused'                 => 'reliability',
		'themes.broken_themes'          => 'reliability',
		'themes.front_assets'           => 'performance',
		'themes.stray_files'            => 'security',
		'database.connection'           => 'reliability',
		'database.tables'               => 'reliability',
		'database.core_tables'          => 'reliability',
		'database.orphan_postmeta'      => 'maintenance',
		'database.orphan_commentmeta'   => 'maintenance',
		'database.orphan_termmeta'      => 'maintenance',
		'database.orphan_relationships' => 'maintenance',
		'database.overhead'             => 'maintenance',
		'performance.image_dimensions'  => 'performance',
		'cron.config'                   => 'reliability',
		'rest.availability'             => 'reliability',
		'media.disk_space'              => 'reliability',
		'media.disk_usage'              => 'maintenance',
		'media.file_types'              => 'security',
		'config.search_visibility'      => 'seo',
		'config.permalinks'             => 'seo',
		'config.language'               => 'seo',
		'config.front_page'             => 'content',
		'config.default_category'       => 'content',
		'config.comments'               => 'content',
		'config.registration'           => 'security',
		'config.admin_email'            => 'reliability',
		'email.dns'                     => 'reliability',
	);

	/**
	 * Whether a pillar slug is valid.
	 *
	 * @param string $pillar Pillar.
	 * @return bool
	 */
	public static function is_valid( $pillar ) {
		return in_array( (string) $pillar, self::ALL, true );
	}

	/**
	 * Pillar for a category + check (filter helix_finding_pillar).
	 *
	 * @param string $category Category.
	 * @param string $check    Check slug.
	 * @return string
	 */
	public static function for_check( $category, $check = '' ) {
		$category = (string) $category;
		$check    = (string) $check;
		$key      = $category . '.' . $check;
		if ( isset( self::CHECK[ $key ] ) ) {
			$pillar = self::CHECK[ $key ];
		} elseif ( isset( self::CATEGORY[ $category ] ) ) {
			$pillar = self::CATEGORY[ $category ];
		} elseif ( self::is_valid( $category ) ) {
			$pillar = $category;
		} else {
			$pillar = 'reliability';
		}
		/**
		 * Filters the pillar of a finding.
		 *
		 * @param string $pillar   Pillar.
		 * @param string $category Category.
		 * @param string $check    Check.
		 */
		$pillar = (string) apply_filters( 'helix_finding_pillar', $pillar, $category, $check );
		return self::is_valid( $pillar ) ? $pillar : 'reliability';
	}

	/**
	 * Labels.
	 *
	 * @return array
	 */
	public static function labels() {
		return array(
			'security'      => __( 'Security', 'helix' ),
			'performance'   => __( 'Performance', 'helix' ),
			'reliability'   => __( 'Reliability', 'helix' ),
			'seo'           => __( 'SEO', 'helix' ),
			'accessibility' => __( 'Accessibility', 'helix' ),
			'content'       => __( 'Content', 'helix' ),
			'maintenance'   => __( 'Maintenance', 'helix' ),
		);
	}
}
