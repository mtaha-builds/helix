<?php
/**
 * Themes diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ScanContext;
use Helix\Diagnostics\Modules\Plugins\AssetScanner;
use Helix\Diagnostics\Modules\Plugins\LogEvidence;
use Helix\Diagnostics\Modules\Plugins\ResultHelpers;
use Helix\Helpers\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Active and parent theme, template files, assets, updates, requirements, theme.json,
 * theme errors, translations and unused themes. Read-only.
 */
class ThemesModule extends Module {

	use ResultHelpers;

	/**
	 * File extensions treated as static theme assets.
	 */
	const ASSET_EXT = 'css|js|mjs|png|jpe?g|gif|svg|webp|avif|ico|woff2?|ttf|otf|eot|json|mp4|webm|mp3|pdf';

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'themes';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Themes', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Active and parent theme, templates, updates and theme errors.', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function checks(): array {
		return array(
			'active_theme'    => __( 'Active theme', 'helix' ),
			'parent_theme'    => __( 'Parent and child theme', 'helix' ),
			'template_files'  => __( 'Required template files', 'helix' ),
			'page_templates'  => __( 'Page templates in use', 'helix' ),
			'front_assets'    => __( 'Theme assets referenced on the front end', 'helix' ),
			'updates'         => __( 'Theme updates', 'helix' ),
			'requirements'    => __( 'PHP and WordPress requirements', 'helix' ),
			'dependencies'    => __( 'Theme plugin dependencies', 'helix' ),
			'theme_json'      => __( 'theme.json validity', 'helix' ),
			'paused'          => __( 'Themes paused by recovery mode', 'helix' ),
			'php_errors'      => __( 'Theme PHP errors', 'helix' ),
			'deprecated'      => __( 'Deprecated code used by themes', 'helix' ),
			'translations'    => __( 'Text domain and translation files', 'helix' ),
			'inactive_themes' => __( 'Inactive themes', 'helix' ),
			'broken_themes'   => __( 'Installed themes with errors', 'helix' ),
			'stray_files'     => __( 'Archives and backups in the themes folder', 'helix' ),
		);
	}

	/**
	 * Run one check.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Scan context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		switch ( $check ) {
			case 'active_theme':
				return $this->check_active_theme();
			case 'parent_theme':
				return $this->check_parent_theme();
			case 'template_files':
				return $this->check_template_files();
			case 'page_templates':
				return $this->check_page_templates();
			case 'front_assets':
				return $this->check_front_assets( $ctx );
			case 'updates':
				return $this->check_updates();
			case 'requirements':
				return $this->check_requirements();
			case 'dependencies':
				return $this->check_dependencies();
			case 'theme_json':
				return $this->check_theme_json();
			case 'paused':
				return $this->check_paused();
			case 'php_errors':
				return $this->check_php_errors( $ctx, 'php_errors' );
			case 'deprecated':
				return $this->check_php_errors( $ctx, 'deprecated' );
			case 'translations':
				return $this->check_translations();
			case 'inactive_themes':
				return $this->check_inactive_themes();
			case 'broken_themes':
				return $this->check_broken_themes();
			case 'stray_files':
				return $this->check_stray_files( $ctx );
		}
		return $this->unknown_check( $check );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Helpers.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Active theme objects: [ stylesheet theme, parent theme or null ].
	 *
	 * @return array
	 */
	protected static function active() {
		$child  = wp_get_theme();
		$parent = get_stylesheet() !== get_template() ? wp_get_theme( get_template() ) : null;
		return array( $child, $parent );
	}

	/**
	 * Basic row for a theme.
	 *
	 * @param \WP_Theme $theme Theme.
	 * @return array
	 */
	protected static function theme_row( \WP_Theme $theme ) {
		return array(
			'stylesheet'   => $theme->get_stylesheet(),
			'template'     => $theme->get_template(),
			'name'         => self::plain( $theme->get( 'Name' ) ),
			'version'      => (string) $theme->get( 'Version' ),
			'author'       => self::plain( $theme->get( 'Author' ) ),
			'dir'          => Environment::relative_path( $theme->get_stylesheet_directory() ),
			'block_theme'  => method_exists( $theme, 'is_block_theme' ) ? (bool) $theme->is_block_theme() : false,
			'requires_php' => trim( (string) $theme->get( 'RequiresPHP' ) ),
			'requires_wp'  => trim( (string) $theme->get( 'RequiresWP' ) ),
			'text_domain'  => (string) $theme->get( 'TextDomain' ),
			'domain_path'  => (string) $theme->get( 'DomainPath' ),
			'exists'       => $theme->exists(),
			'error'        => $theme->errors() ? $theme->errors()->get_error_code() : '',
		);
	}

	/**
	 * Whether a theme is listed by WordPress.org updates (response or no_update).
	 *
	 * @param string $stylesheet Stylesheet.
	 * @return bool|null Null when no update data exists.
	 */
	protected static function on_wporg( $stylesheet ) {
		$updates = get_site_transient( 'update_themes' );
		if ( ! is_object( $updates ) || ! isset( $updates->last_checked ) ) {
			return null;
		}
		return isset( $updates->response[ $stylesheet ] ) || isset( $updates->no_update[ $stylesheet ] );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Checks.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Active theme summary.
	 *
	 * @return CheckResult
	 */
	protected function check_active_theme() {
		$result            = $this->result( 'active_theme' );
		list( $c, $p )     = self::active();
		$row               = self::theme_row( $c );
		$row['is_child']   = null !== $p;
		$row['parent']     = $p ? self::theme_row( $p ) : null;
		$row['wporg']      = self::on_wporg( $c->get_stylesheet() );
		$row['theme_uri']  = esc_url_raw( (string) $c->get( 'ThemeURI' ) );
		$row['screenshot'] = (bool) $c->get_screenshot();
		$kind              = $row['block_theme'] ? __( 'block theme', 'helix' ) : __( 'classic theme', 'helix' );
		$child             = $p
			/* translators: %s: parent theme */
			? sprintf( __( 'child theme of %s', 'helix' ), self::plain( $p->get( 'Name' ) ) )
			: __( 'no child theme', 'helix' );
		return $result->status( 'info' )
			->data( $row )
			->message(
				sprintf(
					/* translators: 1: theme name, 2: version, 3: kind, 4: child info */
					__( 'Active theme: %1$s %2$s (%3$s, %4$s).', 'helix' ),
					$row['name'],
					$row['version'],
					$kind,
					$child
				)
			);
	}

	/**
	 * Parent availability and child-theme configuration.
	 *
	 * @return CheckResult
	 */
	protected function check_parent_theme() {
		$result        = $this->result( 'parent_theme' );
		list( $c, $p ) = self::active();
		$findings      = array();
		if ( $p ) {
			$data = array(
				'child'          => $c->get_stylesheet(),
				'parent'         => get_template(),
				'parent_exists'  => $p->exists(),
				'parent_version' => (string) $p->get( 'Version' ),
			);
			$result->data( $data );
			if ( ! $p->exists() || ( $c->errors() && 'theme_no_parent' === $c->errors()->get_error_code() ) ) {
				$findings[] = $this->finding( 'parent_theme', 'critical', __( 'The parent theme of the active child theme is missing', 'helix' ) )
					->type( 'BUG' )
					->confidence( 'confirmed' )
					->description(
						sprintf(
							/* translators: 1: child theme, 2: parent folder */
							__( 'The active theme %1$s is a child theme of "%2$s", but that parent theme is not installed. The front end cannot render the theme correctly.', 'helix' ),
							self::plain( $c->get( 'Name' ) ),
							get_template()
						)
					)
					->evidence( $data )
					->source( 'theme', $c->get_stylesheet(), $c->get_stylesheet_directory() . '/style.css' )
					->fingerprint_parts( array( 'themes', 'parent_theme', 'missing', get_template() ) )
					->recommendation(
						array(
							'what'               => __( 'The child theme depends on a parent theme that is not installed.', 'helix' ),
							'why'                => __( 'A child theme only contains changes; templates and most code come from the parent.', 'helix' ),
							'impact'             => __( 'Broken or blank front end; WordPress may switch to a default theme when an administrator opens the dashboard.', 'helix' ),
							'how'                => __( 'Install the parent theme named in the child theme\'s style.css "Template:" header (same version you used before), or correct the header if the folder was renamed.', 'helix' ),
							/* translators: %s: folder */
							'current'            => sprintf( __( 'Template: %s (not found)', 'helix' ), get_template() ),
							'suggested'          => __( 'Parent theme installed', 'helix' ),
							'where'              => 'wp-content/themes/',
							'hosting_access'     => false,
							'developer_required' => false,
							'priority'           => 'critical',
						)
					);
			}
			if ( ! $findings ) {
				return $result->status( 'pass' )->message(
					sprintf(
						/* translators: 1: child, 2: parent, 3: version */
						__( 'Child theme %1$s uses parent theme %2$s %3$s, which is installed.', 'helix' ),
						self::plain( $c->get( 'Name' ) ),
						self::plain( $p->get( 'Name' ) ),
						(string) $p->get( 'Version' )
					)
				);
			}
			return $this->with_findings( $result, $findings )->message( __( 'The parent theme is missing.', 'helix' ) );
		}

		// No child theme: only relevant when the theme receives updates from WordPress.org.
		$wporg = self::on_wporg( $c->get_stylesheet() );
		$result->data(
			array(
				'child'  => null,
				'parent' => $c->get_stylesheet(),
				'wporg'  => $wporg,
			)
		);
		if ( true === $wporg ) {
			$result->finding(
				$this->finding( 'parent_theme', 'info', __( 'No child theme is used for a theme that receives updates', 'helix' ) )
					->type( 'REC' )
					->confidence( 'possible' )
					->description( __( 'The active theme is updated from WordPress.org. Any changes made directly to its files are overwritten by the next update. If you customise template files or functions.php, a child theme keeps those changes safe. Customizer and Site Editor changes are stored in the database and are not affected.', 'helix' ) )
					->evidence( array( 'theme' => $c->get_stylesheet() ) )
					->source( 'theme', $c->get_stylesheet() )
					->fingerprint_parts( array( 'themes', 'parent_theme', 'no_child', $c->get_stylesheet() ) )
					->recommendation(
						array(
							'what'               => __( 'An updatable theme is used directly, without a child theme.', 'helix' ),
							'why'                => __( 'Theme updates replace all theme files.', 'helix' ),
							'impact'             => __( 'Only matters if someone edits the theme\'s files.', 'helix' ),
							'how'                => __( 'If you need code changes, create a child theme and make them there.', 'helix' ),
							'where'              => __( 'Appearance › Themes', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => true,
							'priority'           => 'info',
						)
					)
			);
			return $result->status( 'info' )->message( __( 'No child theme is used; the active theme receives updates from WordPress.org.', 'helix' ) );
		}
		return $result->status( 'pass' )->message( __( 'The active theme is a standalone theme (no parent theme needed).', 'helix' ) );
	}

	/**
	 * Required template files of the active theme (and parent).
	 *
	 * @return CheckResult
	 */
	protected function check_template_files() {
		$result        = $this->result( 'template_files' );
		list( $c, $p ) = self::active();
		$findings      = array();
		$checked       = array();
		$targets       = array( array( $c, true ) );
		if ( $p && $p->exists() ) {
			$targets[] = array( $p, false );
		}
		foreach ( $targets as $target ) {
			list( $theme, $is_stylesheet ) = $target;
			$dir                           = $theme->get_stylesheet_directory();
			$needs_index                   = ! ( $is_stylesheet && $p );
			$block                         = method_exists( $theme, 'is_block_theme' ) && $theme->is_block_theme();
			$missing                       = array();
			$files                         = array( 'style.css' => is_file( $dir . '/style.css' ) );
			if ( $needs_index ) {
				if ( $block ) {
					$files['templates/index.html'] = is_file( $dir . '/templates/index.html' ) || is_file( $dir . '/block-templates/index.html' );
				} else {
					$files['index.php'] = is_file( $dir . '/index.php' );
				}
			}
			foreach ( $files as $file => $ok ) {
				if ( ! $ok ) {
					$missing[] = $file;
				}
			}
			$checked[] = array(
				'theme'   => $theme->get_stylesheet(),
				'files'   => $files,
				'error'   => $theme->errors() ? $theme->errors()->get_error_code() : '',
				'missing' => $missing,
			);
			if ( ! $missing ) {
				continue;
			}
			$findings[] = $this->finding( 'template_files', 'high', sprintf( /* translators: %s: theme */ __( 'Required theme files are missing in %s', 'helix' ), self::plain( $theme->get( 'Name' ) ) ) )
				->type( 'BUG' )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: files, 2: folder */
						__( 'The following required files do not exist in %2$s: %1$s. WordPress treats a theme without them as broken.', 'helix' ),
						implode( ', ', $missing ),
						Environment::relative_path( $dir ) . '/'
					)
				)
				->evidence(
					array(
						'theme'   => $theme->get_stylesheet(),
						'missing' => $missing,
						'block'   => $block,
					)
				)
				->source( 'theme', $theme->get_stylesheet(), $dir )
				->fingerprint_parts( array( 'themes', 'template_files', $theme->get_stylesheet() ) )
				->recommendation(
					array(
						'what'               => __( 'Files every WordPress theme must contain are missing.', 'helix' ),
						'why'                => __( 'style.css identifies the theme; index.php (classic) or templates/index.html (block) is the final fallback template.', 'helix' ),
						'impact'             => __( 'Pages may render blank, and WordPress may switch to a default theme.', 'helix' ),
						'how'                => __( 'Re-upload the complete theme from its original package or your version control.', 'helix' ),
						'current'            => implode( ', ', $missing ) . ' ' . __( 'missing', 'helix' ),
						'suggested'          => __( 'All required files present', 'helix' ),
						'where'              => Environment::relative_path( $dir ) . '/',
						'hosting_access'     => true,
						'developer_required' => true,
						'priority'           => 'high',
					)
				);
		}
		$result->data( array( 'checked' => $checked ) );
		if ( ! $findings ) {
			return $result->status( 'pass' )->message( __( 'The active theme contains all required template files.', 'helix' ) );
		}
		return $this->with_findings( $result, $findings )->message( __( 'Required theme files are missing.', 'helix' ) );
	}

	/**
	 * Page templates assigned to content that the active theme no longer provides.
	 *
	 * @return CheckResult
	 */
	protected function check_page_templates() {
		global $wpdb;
		$result = $this->result( 'page_templates' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_type, pm.meta_value AS template, COUNT(*) AS total, MIN(p.ID) AS example_id
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s AND pm.meta_value <> '' AND pm.meta_value <> %s
				AND p.post_status IN ('publish','private','future','draft','pending')
				GROUP BY p.post_type, pm.meta_value
				LIMIT 200",
				'_wp_page_template',
				'default'
			),
			ARRAY_A
		);
		$theme = wp_get_theme();
		$block = method_exists( $theme, 'is_block_theme' ) && $theme->is_block_theme();
		$used  = array();
		$bad   = array();
		foreach ( (array) $rows as $row ) {
			$type      = (string) $row['post_type'];
			$template  = (string) $row['template'];
			$available = array_keys( (array) $theme->get_page_templates( null, $type ) );
			$ok        = in_array( $template, $available, true );
			if ( ! $ok && '' !== locate_template( $template ) && 'page' === $type ) {
				// File exists but is not declared for this post type: WordPress still loads it for pages.
				$ok = true;
			}
			if ( ! $ok && $block && function_exists( 'get_block_template' ) ) {
				$ok = null !== get_block_template( get_stylesheet() . '//' . $template, 'wp_template' );
			}
			$entry  = array(
				'post_type' => $type,
				'template'  => $template,
				'count'     => (int) $row['total'],
				'available' => $ok,
			);
			$used[] = $entry;
			if ( ! $ok ) {
				$entry['example'] = (int) $row['example_id'];
				$bad[]            = $entry;
			}
		}
		$result->data( array( 'templates' => $used ) );
		if ( ! $used ) {
			return $result->status( 'pass' )->message( __( 'No content uses a custom page template.', 'helix' ) );
		}
		if ( ! $bad ) {
			/* translators: %d: count */
			return $result->status( 'pass' )->message( sprintf( _n( '%d custom page template is in use and available.', 'All %d custom page templates in use are available.', count( $used ), 'helix' ), count( $used ) ) );
		}
		$findings = array();
		foreach ( $bad as $entry ) {
			$findings[] = $this->finding( 'page_templates', 'low', sprintf( /* translators: %s: template */ __( 'Content uses a page template that the theme does not provide: %s', 'helix' ), $entry['template'] ) )
				->type( 'BUG' )
				->confidence( 'likely' )
				->description(
					sprintf(
						/* translators: 1: count, 2: post type, 3: template */
						_n( '%1$d %2$s item is assigned the template "%3$s", which the active theme (and active plugins) no longer register. WordPress falls back to the default template, so the layout may differ from what was designed.', '%1$d %2$s items are assigned the template "%3$s", which the active theme (and active plugins) no longer register. WordPress falls back to the default template, so the layout may differ from what was designed.', $entry['count'], 'helix' ),
						$entry['count'],
						$entry['post_type'],
						$entry['template']
					)
				)
				->evidence( $entry )
				->source( 'theme', get_stylesheet() )
				->fingerprint_parts( array( 'themes', 'page_templates', $entry['post_type'], $entry['template'] ) )
				->recommendation(
					array(
						'what'               => __( 'Posts or pages reference a template that no longer exists.', 'helix' ),
						'why'                => __( 'Usually the theme was switched or updated, or the plugin that provided the template was removed.', 'helix' ),
						'impact'             => __( 'Affected pages display with the default layout.', 'helix' ),
						'how'                => __( 'Open an affected item (see the example ID) and pick an available template in the editor\'s Template setting, or restore the theme/plugin file that provided it.', 'helix' ),
						'current'            => $entry['template'],
						'suggested'          => __( 'An available template', 'helix' ),
						'where'              => __( 'Editor › Page › Template', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => 'low',
					)
				);
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d page template in use is missing.', '%d page templates in use are missing.', count( $bad ), 'helix' ), count( $bad ) )
		);
	}

	/**
	 * Theme assets referenced in the home page that do not exist on disk.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_front_assets( ScanContext $ctx ) {
		$result   = $this->result( 'front_assets' );
		$response = $ctx->http()->loopback_request( '/' );
		if ( ! $response['ok'] || '' === $response['body'] ) {
			return $result->status( 'skip' )
				/* translators: 1: HTTP code, 2: error */
				->message( sprintf( __( 'The home page could not be fetched (HTTP %1$d %2$s).', 'helix' ), (int) $response['code'], (string) $response['error'] ) )
				->limitation( __( 'Theme assets are checked with a loopback request to the home page. The request failed, so missing assets could not be checked.', 'helix' ) );
		}
		// A slow home page can use up the step; continue in the next pass (the response is cached per scan).
		if ( $ctx->time_left() < 1.0 && ! $ctx->state( 'themes.front_assets_retry' ) && $ctx->scan_id() > 0 ) {
			$ctx->set_state( 'themes.front_assets_retry', 1 );
			$ctx->again( 'front_assets' );
			return $result->status( 'info' )->message( __( 'Home page fetched; checking theme files…', 'helix' ) );
		}
		$ctx->set_state( 'themes.front_assets_retry', null );
		$result->limitation( __( 'Only the home page and the theme stylesheets it links were inspected. Assets used on other pages, or loaded by JavaScript, are not covered.', 'helix' ) );

		$themes = array( get_stylesheet() => trailingslashit( Environment::normalize( get_stylesheet_directory() ) ) );
		if ( get_template() !== get_stylesheet() ) {
			$themes[ get_template() ] = trailingslashit( Environment::normalize( get_template_directory() ) );
		}
		$ext_re  = '/\.(' . self::ASSET_EXT . ')$/i';
		$seen    = array();
		$missing = array();
		$css     = array();
		$checked = 0;
		foreach ( AssetScanner::referenced_urls( $response['body'] ) as $ref ) {
			$this->check_theme_url( $ref['url'], 'home', $themes, $ext_re, $seen, $missing, $checked, $css );
		}
		// url() references inside the theme's own stylesheets linked from the page.
		$css_checked = 0;
		if ( count( $css ) > 15 ) {
			/* translators: %d: count */
			$result->limitation( sprintf( __( 'The page links %d theme stylesheets; only the first 15 were inspected for url() references.', 'helix' ), count( $css ) ) );
		}
		foreach ( array_slice( array_keys( $css ), 0, 15 ) as $css_file ) {
			if ( microtime( true ) > $ctx->deadline() ) {
				$result->limitation( __( 'Time limit reached; not every theme stylesheet was inspected.', 'helix' ) );
				break;
			}
			if ( ! is_file( $css_file ) || filesize( $css_file ) > MB_IN_BYTES ) {
				continue;
			}
			++$css_checked;
			$text = (string) file_get_contents( $css_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$text = (string) preg_replace( '#/\*.*?\*/#s', '', $text );
			if ( ! preg_match_all( '#url\(\s*[\'"]?([^\'")]+)[\'"]?\s*\)#i', $text, $m ) ) {
				continue;
			}
			$base = $css[ $css_file ];
			foreach ( $m[1] as $url ) {
				$url = trim( $url );
				if ( '' === $url || 0 === strpos( $url, 'data:' ) || 0 === strpos( $url, '#' ) || false !== strpos( $url, 'var(' ) ) {
					continue;
				}
				if ( ! preg_match( '#^([a-z]+:)?//#i', $url ) && 0 !== strpos( $url, '/' ) ) {
					$url = self::resolve_relative( $base, $url );
				}
				$dummy = array();
				$this->check_theme_url( AssetScanner::absolute( $url ), Environment::relative_path( $css_file ), $themes, $ext_re, $seen, $missing, $checked, $dummy );
			}
		}

		$result->data(
			array(
				'checked'     => $checked,
				'stylesheets' => $css_checked,
				'missing'     => array_values( $missing ),
			)
		);
		if ( ! $missing ) {
			/* translators: 1: assets, 2: stylesheets */
			return $result->status( 'pass' )->message( sprintf( __( '%1$d theme asset references checked (including %2$d theme stylesheets); all files exist.', 'helix' ), $checked, $css_checked ) );
		}
		$by_theme = array();
		foreach ( $missing as $item ) {
			$by_theme[ $item['theme'] ][] = $item;
		}
		$findings = array();
		foreach ( $by_theme as $stylesheet => $items ) {
			$theme      = wp_get_theme( $stylesheet );
			$files      = array_slice( wp_list_pluck( $items, 'file' ), 0, 25 );
			$findings[] = $this->finding( 'front_assets', 'medium', sprintf( /* translators: %s: theme */ __( 'Theme files referenced on the front end are missing (%s)', 'helix' ), self::plain( $theme->get( 'Name' ) ) ) )
				->type( 'BUG' )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: count, 2: files */
						_n( 'The home page or the theme\'s stylesheets reference %1$d file in the theme folder that does not exist: %2$s. Visitors get a 404 for it.', 'The home page or the theme\'s stylesheets reference %1$d files in the theme folder that do not exist: %2$s. Visitors get a 404 for each of them.', count( $items ), 'helix' ),
						count( $items ),
						implode( ', ', $files )
					)
				)
				->evidence(
					array(
						'theme' => $stylesheet,
						'files' => array_slice( $items, 0, 25 ),
						'total' => count( $items ),
					)
				)
				->source( 'theme', $stylesheet, $items[0]['file'] )
				->fingerprint_parts( array( 'themes', 'front_assets', $stylesheet ) )
				->recommendation(
					array(
						'what'               => __( 'The theme links to CSS, JavaScript, images or fonts that are not on the server.', 'helix' ),
						'why'                => __( 'Missing assets cause broken styling, missing icons or fonts, JavaScript errors and wasted requests.', 'helix' ),
						'impact'             => __( 'Visible layout or functionality problems; extra 404 requests on every page view.', 'helix' ),
						'how'                => __( 'Restore the missing files from the theme package or version control, or remove the references (enqueue calls, template markup or CSS url() rules) that point to them.', 'helix' ),
						'current'            => implode( ', ', $files ),
						'suggested'          => __( 'Every referenced file present', 'helix' ),
						'where'              => Environment::relative_path( $theme->get_stylesheet_directory() ) . '/',
						'hosting_access'     => false,
						'developer_required' => true,
						'priority'           => 'medium',
					)
				);
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d referenced theme file is missing.', '%d referenced theme files are missing.', count( $missing ), 'helix' ), count( $missing ) )
		);
	}

	/**
	 * Check one URL against the active theme folders.
	 *
	 * @param string $url      Absolute URL.
	 * @param string $context  Where it was referenced.
	 * @param array  $themes   stylesheet => dir (normalised, trailing slash).
	 * @param string $ext_re   Extension regex.
	 * @param array  $seen     Seen paths (by ref).
	 * @param array  $missing  Missing (by ref).
	 * @param int    $checked  Counter (by ref).
	 * @param array  $css      Theme CSS files found (by ref): abs path => URL.
	 * @return void
	 */
	private function check_theme_url( $url, $context, array $themes, $ext_re, array &$seen, array &$missing, &$checked, array &$css ) {
		if ( '' === $url || ! AssetScanner::is_own_host( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) {
			return;
		}
		$local = AssetScanner::local_path( $url );
		if ( '' === $local ) {
			return;
		}
		$local = Environment::normalize( $local );
		$owner = '';
		foreach ( $themes as $stylesheet => $dir ) {
			if ( 0 === strpos( strtolower( $local ), strtolower( $dir ) ) ) {
				$owner = $stylesheet;
				break;
			}
		}
		if ( '' === $owner || ! preg_match( $ext_re, $local ) || isset( $seen[ $local ] ) ) {
			return;
		}
		$seen[ $local ] = true;
		++$checked;
		if ( is_file( $local ) ) {
			if ( preg_match( '/\.css$/i', $local ) ) {
				$css[ $local ] = $url;
			}
			return;
		}
		$missing[ $local ] = array(
			'theme'         => $owner,
			'file'          => Environment::relative_path( $local ),
			'referenced_in' => $context,
		);
	}

	/**
	 * Resolve a relative URL against a base URL.
	 *
	 * @param string $base Base URL (file).
	 * @param string $rel  Relative URL.
	 * @return string
	 */
	protected static function resolve_relative( $base, $rel ) {
		$base  = (string) preg_replace( '/[?#].*$/', '', $base );
		$rel   = (string) preg_replace( '/[?#].*$/', '', $rel );
		$parts = wp_parse_url( $base );
		$path  = isset( $parts['path'] ) ? dirname( $parts['path'] ) : '/';
		$segs  = array();
		foreach ( explode( '/', $path . '/' . $rel ) as $seg ) {
			if ( '' === $seg || '.' === $seg ) {
				continue;
			}
			if ( '..' === $seg ) {
				array_pop( $segs );
				continue;
			}
			$segs[] = $seg;
		}
		$origin = ( isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '' ) . ( isset( $parts['host'] ) ? $parts['host'] : '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		return $origin . '/' . implode( '/', $segs );
	}

	/**
	 * Theme updates.
	 *
	 * @return CheckResult
	 */
	protected function check_updates() {
		$result  = $this->result( 'updates' );
		$updates = get_site_transient( 'update_themes' );
		if ( ! is_object( $updates ) || ! isset( $updates->last_checked ) ) {
			return $result->status( 'skip' )
				->message( __( 'WordPress has not checked for theme updates yet.', 'helix' ) )
				->limitation( __( 'Update availability comes from WordPress\'s own update check (Dashboard › Updates). Helix does not trigger that check during a scan.', 'helix' ) );
		}
		if ( time() - (int) $updates->last_checked > 3 * DAY_IN_SECONDS ) {
			/* translators: %s: date */
			$result->limitation( sprintf( __( 'Theme update information was last refreshed by WordPress on %s and may be out of date.', 'helix' ), gmdate( 'Y-m-d H:i', (int) $updates->last_checked ) . ' UTC' ) );
		}
		$active   = array_unique( array( get_stylesheet(), get_template() ) );
		$findings = array();
		$rows     = array();
		$response = isset( $updates->response ) ? (array) $updates->response : array();
		$noup     = isset( $updates->no_update ) ? (array) $updates->no_update : array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$is_active = in_array( $stylesheet, $active, true );
			$source    = isset( $response[ $stylesheet ] ) || isset( $noup[ $stylesheet ] ) ? 'wporg' : 'custom';
			$new       = isset( $response[ $stylesheet ]['new_version'] ) ? (string) $response[ $stylesheet ]['new_version'] : '';
			$rows[]    = array(
				'theme'   => $stylesheet,
				'name'    => self::plain( $theme->get( 'Name' ) ),
				'version' => (string) $theme->get( 'Version' ),
				'new'     => $new,
				'active'  => $is_active,
				'source'  => $source,
			);
			if ( '' === $new ) {
				continue;
			}
			$needs_php  = isset( $response[ $stylesheet ]['requires_php'] ) ? (string) $response[ $stylesheet ]['requires_php'] : '';
			$needs_wp   = isset( $response[ $stylesheet ]['requires'] ) ? (string) $response[ $stylesheet ]['requires'] : '';
			$blocked    = ( '' !== $needs_php && version_compare( PHP_VERSION, $needs_php, '<' ) ) || ( '' !== $needs_wp && version_compare( self::wp_version(), $needs_wp, '<' ) );
			$severity   = $is_active ? 'medium' : 'low';
			$findings[] = $this->finding( 'updates', $severity, sprintf( /* translators: %s: theme */ __( 'Update available for theme %s', 'helix' ), self::plain( $theme->get( 'Name' ) ) ) )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: theme, 2: installed, 3: new, 4: state */
						__( '%1$s %2$s is installed (%4$s); version %3$s is available.', 'helix' ),
						self::plain( $theme->get( 'Name' ) ),
						(string) $theme->get( 'Version' ),
						$new,
						$is_active ? __( 'in use', 'helix' ) : __( 'not in use', 'helix' )
					)
				)
				->evidence(
					array(
						'theme'             => $stylesheet,
						'installed_version' => (string) $theme->get( 'Version' ),
						'new_version'       => $new,
						'active'            => $is_active,
						'new_requires_php'  => $needs_php,
						'new_requires_wp'   => $needs_wp,
					)
				)
				->source( 'theme', $stylesheet, $theme->get_stylesheet_directory() )
				->fingerprint_parts( array( 'themes', 'updates', $stylesheet ) )
				->recommendation(
					array(
						'what'               => __( 'A newer version of this theme is available.', 'helix' ),
						'why'                => __( 'Theme updates include bug and security fixes and compatibility with new WordPress versions.', 'helix' ),
						'impact'             => $is_active ? __( 'Known issues of the installed version stay on the site.', 'helix' ) : __( 'The theme is not in use, but its files stay on the server.', 'helix' ),
						'how'                => __( 'Back up the site, then update from Dashboard › Updates. If you edited the theme files directly, move those edits to a child theme first or they will be lost.', 'helix' ) . ( $blocked ? ' ' . __( 'The new version needs a newer PHP or WordPress version first.', 'helix' ) : '' ),
						'current'            => (string) $theme->get( 'Version' ),
						'suggested'          => $new,
						'where'              => __( 'Dashboard › Updates', 'helix' ),
						'hosting_access'     => $blocked,
						'developer_required' => false,
						'priority'           => $severity,
					)
				);
		}
		$custom = count( wp_list_filter( $rows, array( 'source' => 'custom' ) ) );
		$result->data(
			array(
				'themes'       => $rows,
				'last_checked' => gmdate( 'c', (int) $updates->last_checked ),
			)
		);
		if ( $custom ) {
			/* translators: %d: count */
			$result->limitation( sprintf( _n( '%d theme is not hosted on WordPress.org (custom or commercial); its update status cannot be checked here and it is not treated as outdated.', '%d themes are not hosted on WordPress.org (custom or commercial); their update status cannot be checked here and they are not treated as outdated.', $custom, 'helix' ), $custom ) );
		}
		if ( ! $findings ) {
			return $result->status( 'pass' )->message( __( 'No theme updates are pending according to WordPress\'s last update check.', 'helix' ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d theme has an update available.', '%d themes have updates available.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * PHP / WordPress requirements of installed themes.
	 *
	 * @return CheckResult
	 */
	protected function check_requirements() {
		$result   = $this->result( 'requirements' );
		$active   = array_unique( array( get_stylesheet(), get_template() ) );
		$php      = PHP_VERSION;
		$wp       = self::wp_version();
		$findings = array();
		$rows     = array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$req_php = trim( (string) $theme->get( 'RequiresPHP' ) );
			$req_wp  = trim( (string) $theme->get( 'RequiresWP' ) );
			$unmet   = array();
			if ( '' !== $req_php && self::valid_version_header( $req_php ) && version_compare( $php, $req_php, '<' ) ) {
				/* translators: 1: required, 2: running */
				$unmet['php'] = sprintf( __( 'PHP %1$s or newer (running %2$s)', 'helix' ), $req_php, $php );
			}
			if ( '' !== $req_wp && self::valid_version_header( $req_wp ) && version_compare( $wp, $req_wp, '<' ) ) {
				/* translators: 1: required, 2: running */
				$unmet['wp'] = sprintf( __( 'WordPress %1$s or newer (running %2$s)', 'helix' ), $req_wp, $wp );
			}
			$is_active = in_array( $stylesheet, $active, true );
			$rows[]    = array(
				'theme'        => $stylesheet,
				'requires_php' => $req_php,
				'requires_wp'  => $req_wp,
				'active'       => $is_active,
				'met'          => ! $unmet,
			);
			if ( ! $unmet ) {
				continue;
			}
			$severity   = $is_active ? 'high' : 'low';
			$findings[] = $this->finding( 'requirements', $severity, sprintf( /* translators: %s: theme */ __( 'Theme %s requires a newer PHP or WordPress version', 'helix' ), self::plain( $theme->get( 'Name' ) ) ) )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: theme, 2: requirements */
						__( '%1$s declares that it needs %2$s.', 'helix' ),
						self::plain( $theme->get( 'Name' ) ),
						implode( __( ' and ', 'helix' ), $unmet )
					) . ' ' . ( $is_active ? __( 'It is in use anyway, so parts of the site may fail.', 'helix' ) : __( 'WordPress will not let you activate it.', 'helix' ) )
				)
				->evidence(
					array(
						'theme'        => $stylesheet,
						'requires_php' => $req_php,
						'requires_wp'  => $req_wp,
						'running_php'  => $php,
						'running_wp'   => $wp,
						'active'       => $is_active,
					)
				)
				->source( 'theme', $stylesheet, $theme->get_stylesheet_directory() . '/style.css' )
				->fingerprint_parts( array( 'themes', 'requirements', $stylesheet ) )
				->recommendation(
					array(
						'what'               => __( 'The theme needs a newer PHP or WordPress version than this site runs.', 'helix' ),
						'why'                => __( 'The theme may call functions that do not exist here.', 'helix' ),
						'impact'             => $is_active ? __( 'Fatal errors or broken layouts.', 'helix' ) : __( 'The theme cannot be activated.', 'helix' ),
						'how'                => isset( $unmet['php'] ) ? __( 'Upgrade PHP in your hosting control panel (or ask your host), or use a theme version that supports your PHP.', 'helix' ) : __( 'Update WordPress core first.', 'helix' ),
						'current'            => isset( $unmet['php'] ) ? 'PHP ' . $php : 'WordPress ' . $wp,
						'suggested'          => isset( $unmet['php'] ) ? 'PHP ' . $req_php . '+' : 'WordPress ' . $req_wp . '+',
						'where'              => isset( $unmet['php'] ) ? __( 'Hosting control panel (PHP version)', 'helix' ) : __( 'Dashboard › Updates', 'helix' ),
						'hosting_access'     => isset( $unmet['php'] ),
						'developer_required' => false,
						'priority'           => $severity,
					)
				);
		}
		$result->data(
			array(
				'running_php' => $php,
				'running_wp'  => $wp,
				'themes'      => $rows,
			)
		);
		if ( ! $findings ) {
			/* translators: 1: PHP, 2: WP */
			return $result->status( 'pass' )->message( sprintf( __( 'Every installed theme supports PHP %1$s and WordPress %2$s according to its headers.', 'helix' ), $php, $wp ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d theme has unmet requirements.', '%d themes have unmet requirements.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Plugins the active theme declares as required (TGM Plugin Activation).
	 *
	 * @return CheckResult
	 */
	protected function check_dependencies() {
		$result = $this->result( 'dependencies' );
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$tgmpa = isset( $GLOBALS['tgmpa'] ) && is_object( $GLOBALS['tgmpa'] ) ? $GLOBALS['tgmpa'] : null;
		if ( ! $tgmpa || ! class_exists( 'TGM_Plugin_Activation', false ) ) {
			return $result->status( 'na' )
				->message( __( 'The active theme does not declare required plugins through a known mechanism.', 'helix' ) )
				->limitation( __( 'Theme plugin dependencies are read from TGM Plugin Activation, the common library themes use to declare required plugins. Dependencies a theme only assumes in its code cannot be detected.', 'helix' ) );
		}
		$declared = isset( $tgmpa->plugins ) && is_array( $tgmpa->plugins ) ? $tgmpa->plugins : array();
		if ( ! $declared ) {
			return $result->status( 'skip' )
				->message( __( 'The theme uses TGM Plugin Activation, but its plugin list is not registered in this request.', 'helix' ) )
				->limitation( __( 'TGM Plugin Activation registers plugins on admin page loads only in some themes; the list was empty during the scan.', 'helix' ) );
		}
		$installed = array();
		foreach ( array_keys( get_plugins() ) as $file ) {
			$installed[ PluginsModule::plugin_slug( $file ) ] = $file;
		}
		$rows     = array();
		$findings = array();
		foreach ( $declared as $slug => $plugin ) {
			$plugin   = (array) $plugin;
			$slug     = isset( $plugin['slug'] ) ? (string) $plugin['slug'] : (string) $slug;
			$name     = isset( $plugin['name'] ) ? self::plain( $plugin['name'] ) : $slug;
			$required = ! empty( $plugin['required'] );
			$file     = isset( $installed[ $slug ] ) ? $installed[ $slug ] : '';
			$active   = '' !== $file && is_plugin_active( $file );
			$rows[]   = array(
				'slug'      => $slug,
				'name'      => $name,
				'required'  => $required,
				'installed' => '' !== $file,
				'active'    => $active,
			);
			if ( $active || ! $required ) {
				continue;
			}
			$findings[] = $this->finding( 'dependencies', 'medium', sprintf( /* translators: %s: plugin */ __( 'Plugin required by the theme is not active: %s', 'helix' ), $name ) )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: plugin, 2: state */
						__( 'The active theme marks %1$s as required, but it is %2$s. Theme features that rely on it may not work.', 'helix' ),
						$name,
						'' === $file ? __( 'not installed', 'helix' ) : __( 'installed but inactive', 'helix' )
					)
				)
				->evidence(
					array(
						'plugin'    => $slug,
						'installed' => '' !== $file,
						'theme'     => get_stylesheet(),
					)
				)
				->source( 'theme', get_stylesheet() )
				->fingerprint_parts( array( 'themes', 'dependencies', $slug ) )
				->recommendation(
					array(
						'what'               => __( 'A plugin the theme declares as required is missing or inactive.', 'helix' ),
						'why'                => __( 'Themes often rely on companion plugins for blocks, sliders or page building.', 'helix' ),
						'impact'             => __( 'Missing sections, shortcodes shown as text or broken layouts.', 'helix' ),
						'how'                => __( 'Install and activate the plugin from Appearance › Install Plugins (provided by the theme) or Plugins › Add New.', 'helix' ),
						'current'            => '' === $file ? __( 'Not installed', 'helix' ) : __( 'Inactive', 'helix' ),
						'suggested'          => __( 'Installed and active', 'helix' ),
						'where'              => __( 'Appearance › Install Plugins', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => 'medium',
					)
				);
		}
		$result->data( array( 'declared' => $rows ) );
		if ( ! $findings ) {
			/* translators: %d: count */
			return $result->status( 'pass' )->message( sprintf( _n( 'The theme declares %d plugin; required ones are active.', 'The theme declares %d plugins; required ones are active.', count( $rows ), 'helix' ), count( $rows ) ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d required plugin is not active.', '%d required plugins are not active.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Validity of theme.json of the active theme (and parent), plus style variations.
	 *
	 * @return CheckResult
	 */
	protected function check_theme_json() {
		$result        = $this->result( 'theme_json' );
		list( $c, $p ) = self::active();
		$latest        = class_exists( 'WP_Theme_JSON' ) && defined( 'WP_Theme_JSON::LATEST_SCHEMA' ) ? (int) \WP_Theme_JSON::LATEST_SCHEMA : 3;
		$themes        = $p && $p->exists() ? array( $c, $p ) : array( $c );
		$files         = array();
		$findings      = array();
		foreach ( $themes as $theme ) {
			$dir   = $theme->get_stylesheet_directory();
			$block = method_exists( $theme, 'is_block_theme' ) && $theme->is_block_theme();
			$list  = array();
			if ( is_file( $dir . '/theme.json' ) ) {
				$list[] = $dir . '/theme.json';
			}
			foreach ( (array) glob( $dir . '/styles/*.json' ) as $variation ) {
				$list[] = $variation;
				if ( count( $list ) > 30 ) {
					break;
				}
			}
			if ( $block && ! is_file( $dir . '/theme.json' ) && $theme === $c && ! $p ) {
				$findings[] = $this->theme_json_finding( $theme, 'low', $dir . '/theme.json', __( 'The block theme has no theme.json file, so global styles and editor settings fall back to WordPress defaults.', 'helix' ), 'missing' );
			}
			foreach ( $list as $file ) {
				$rel  = Environment::relative_path( $file );
				$size = (int) filesize( $file );
				$row  = array(
					'theme'   => $theme->get_stylesheet(),
					'file'    => $rel,
					'size'    => $size,
					'valid'   => true,
					'version' => null,
				);
				if ( $size > 2 * MB_IN_BYTES ) {
					$row['valid'] = null;
					$files[]      = $row;
					$result->limitation( sprintf( /* translators: %s: file */ __( '%s is larger than 2 MB and was not parsed.', 'helix' ), $rel ) );
					continue;
				}
				$json = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				$main = 'theme.json' === basename( $file );
				if ( ! is_array( $json ) ) {
					$row['valid'] = false;
					$row['error'] = json_last_error_msg();
					$severity     = $main ? ( $block ? 'high' : 'medium' ) : 'low';
					$findings[]   = $this->theme_json_finding(
						$theme,
						$severity,
						$file,
						sprintf(
							/* translators: 1: file, 2: JSON error */
							__( '%1$s is not valid JSON (%2$s). WordPress ignores the whole file, so the theme\'s colours, typography, layout widths and editor settings are not applied.', 'helix' ),
							$rel,
							json_last_error_msg()
						),
						'invalid'
					);
					$files[] = $row;
					continue;
				}
				$version        = isset( $json['version'] ) ? $json['version'] : null;
				$row['version'] = $version;
				if ( $main && null === $version ) {
					$findings[] = $this->theme_json_finding( $theme, 'low', $file, sprintf( /* translators: %s: file */ __( '%s has no "version" property. WordPress then assumes the oldest schema and migrates the settings, which can change how some values are interpreted.', 'helix' ), $rel ), 'no_version' );
				} elseif ( null !== $version && ( ! is_int( $version ) || $version < 1 || $version > $latest ) ) {
					$findings[] = $this->theme_json_finding(
						$theme,
						$main ? 'medium' : 'low',
						$file,
						sprintf(
							/* translators: 1: file, 2: version, 3: latest */
							__( '%1$s declares schema version %2$s, but this WordPress version supports versions 1 to %3$d. Settings from a newer schema may be ignored.', 'helix' ),
							$rel,
							is_scalar( $version ) ? (string) $version : '?',
							$latest
						),
						'version'
					);
				}
				$files[] = $row;
			}
		}
		$result->data(
			array(
				'files'          => $files,
				'latest_version' => $latest,
			)
		);
		if ( ! $files && ! $findings ) {
			return $result->status( 'na' )->message( __( 'The active theme does not use theme.json (classic theme).', 'helix' ) );
		}
		if ( ! $findings ) {
			/* translators: %d: count */
			return $result->status( 'pass' )->message( sprintf( _n( '%d theme.json file checked; it is valid.', '%d theme.json and style variation files checked; all are valid.', count( $files ), 'helix' ), count( $files ) ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d theme.json problem found.', '%d theme.json problems found.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Build a theme.json finding.
	 *
	 * @param \WP_Theme $theme    Theme.
	 * @param string    $severity Severity.
	 * @param string    $file     Absolute file.
	 * @param string    $text     Description.
	 * @param string    $kind     Problem kind.
	 * @return \Helix\Diagnostics\Finding
	 */
	private function theme_json_finding( \WP_Theme $theme, $severity, $file, $text, $kind ) {
		$rel = Environment::relative_path( $file );
		return $this->finding( 'theme_json', $severity, sprintf( /* translators: %s: file */ __( 'theme.json problem: %s', 'helix' ), $rel ) )
			->type( 'BUG' )
			->confidence( 'confirmed' )
			->description( $text )
			->evidence(
				array(
					'theme' => $theme->get_stylesheet(),
					'file'  => $rel,
					'issue' => $kind,
				)
			)
			->source( 'theme', $theme->get_stylesheet(), $file )
			->fingerprint_parts( array( 'themes', 'theme_json', $rel, $kind ) )
			->recommendation(
				array(
					'what'               => __( 'The theme\'s theme.json configuration has a problem.', 'helix' ),
					'why'                => __( 'theme.json controls global styles, the colour palette, typography and editor features.', 'helix' ),
					'impact'             => __( 'Styles or editor settings may be missing or different from the design.', 'helix' ),
					'how'                => 'invalid' === $kind ? __( 'Validate the file with a JSON validator (or the schema at https://schemas.wp.org/trunk/theme.json) and fix the syntax error, or restore the file from the theme package.', 'helix' ) : __( 'Set the "version" property to a schema version supported by your WordPress, or update the theme.', 'helix' ),
					'current'            => $rel,
					'where'              => $rel,
					'hosting_access'     => false,
					'developer_required' => true,
					'priority'           => $severity,
				)
			);
	}

	/**
	 * Themes paused by recovery mode.
	 *
	 * @return CheckResult
	 */
	protected function check_paused() {
		$result   = $this->result( 'paused' );
		$paused   = PluginsModule::paused_extensions( 'theme' );
		$findings = array();
		$list     = array();
		foreach ( $paused as $slug => $error ) {
			$theme      = wp_get_theme( $slug );
			$name       = $theme->exists() ? self::plain( $theme->get( 'Name' ) ) : $slug;
			$message    = isset( $error['message'] ) ? LogEvidence::shorten( (string) $error['message'] ) : '';
			$file       = isset( $error['file'] ) ? Environment::relative_path( (string) $error['file'] ) : '';
			$line       = isset( $error['line'] ) ? (int) $error['line'] : 0;
			$list[]     = array(
				'theme'   => $slug,
				'message' => $message,
				'file'    => $file,
				'line'    => $line,
			);
			$findings[] = $this->finding( 'paused', 'high', sprintf( /* translators: %s: theme */ __( 'Theme paused after a fatal error: %s', 'helix' ), $name ) )
				->type( 'ERR' )
				->confidence( 'confirmed' )
				->description( __( 'WordPress recovery mode caught a fatal error in this theme and paused it for administrators in recovery mode. Visitors may still see the error.', 'helix' ) )
				->evidence( end( $list ) )
				->source( 'theme', $slug, $file, $line )
				->fingerprint_parts( array( 'themes', 'paused', $slug ) )
				->recommendation(
					array(
						'what'               => __( 'The theme caused a fatal PHP error and was paused.', 'helix' ),
						'why'                => __( 'A fatal error in the theme stops pages from rendering.', 'helix' ),
						'impact'             => __( '"There has been a critical error" for visitors.', 'helix' ),
						'how'                => __( 'Use the recovery-mode link from the WordPress email, then fix the file and line shown here, update the theme or restore it from a backup.', 'helix' ),
						'current'            => $message,
						'where'              => '' !== $file ? $file . ( $line ? ':' . $line : '' ) : __( 'Appearance › Themes', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => true,
						'priority'           => 'high',
					)
				);
		}
		$result->data( array( 'paused' => $list ) )
			->limitation( __( 'Recovery mode records paused themes per recovery session; older sessions that WordPress already cleaned up are not visible.', 'helix' ) );
		if ( ! $findings ) {
			return $result->status( 'pass' )->message( __( 'No theme is paused by recovery mode.', 'helix' ) );
		}
		return $this->with_findings( $result, $findings )->message( __( 'A theme is paused by recovery mode.', 'helix' ) );
	}

	/**
	 * Theme PHP errors (non-deprecation) or deprecated code usage, from the log.
	 *
	 * @param ScanContext $ctx   Context.
	 * @param string      $check php_errors|deprecated.
	 * @return CheckResult
	 */
	protected function check_php_errors( ScanContext $ctx, $check ) {
		$result = $this->result( $check );
		$read   = LogEvidence::read( $ctx );
		if ( null === $read ) {
			return $result->status( 'skip' )
				->message( __( 'The error log could not be read, so theme errors are unknown.', 'helix' ) )
				->limitation( LogEvidence::unavailable() );
		}
		if ( ! $read['complete'] ) {
			$ctx->again( $check );
			return $result->status( 'info' )->message( __( 'Reading the error log…', 'helix' ) );
		}
		foreach ( $read['limitations'] as $note ) {
			$result->limitation( $note );
		}
		$result->limitation( LogEvidence::limitation() );
		$deprecated = 'deprecated' === $check;
		if ( $deprecated ) {
			$result->limitation( __( 'WordPress deprecation notices are raised inside core files. They are attributed to a theme only when the log entry includes a stack trace or the notice is raised in a theme file.', 'helix' ) );
		}
		$classes   = $deprecated ? array( 'deprecated' ) : array( 'fatal', 'warning', 'notice', 'database', 'other' );
		$active    = array_unique( array( get_stylesheet(), get_template() ) );
		$installed = wp_get_themes();
		// Component slugs are top-level folder names; map them to stylesheets.
		$by_folder = array();
		foreach ( array_keys( $installed ) as $stylesheet ) {
			$by_folder[ strtok( $stylesheet, '/' ) ][] = $stylesheet;
		}
		$findings = array();
		$summary  = array();
		foreach ( LogEvidence::rollup( $read['groups'], 'theme', $classes ) as $slug => $roll ) {
			$stylesheets = isset( $by_folder[ $slug ] ) ? $by_folder[ $slug ] : array();
			$stylesheet  = $stylesheets ? $stylesheets[0] : $slug;
			foreach ( $stylesheets as $candidate ) {
				foreach ( $roll['samples'] as $sample ) {
					if ( 0 === strpos( $sample['file'], 'wp-content/themes/' . $candidate . '/' ) ) {
						$stylesheet = $candidate;
						break 2;
					}
				}
			}
			$is_active = in_array( $stylesheet, $active, true );
			$exists    = isset( $installed[ $stylesheet ] );
			$name      = $exists ? self::plain( $installed[ $stylesheet ]->get( 'Name' ) ) : $slug;
			foreach ( $installed as $other => $other_theme ) {
				if ( $other !== $stylesheet && strtolower( self::plain( $other_theme->get( 'Name' ) ) ) === strtolower( $name ) ) {
					$name .= ' (' . $stylesheet . ')';
					break;
				}
			}
			if ( $deprecated ) {
				$severity = $is_active ? 'low' : 'info';
			} else {
				$severity = $is_active ? LogEvidence::severity_for( $roll['worst'] ) : 'info';
			}
			$summary[]  = array(
				'theme'       => $stylesheet,
				'name'        => $name,
				'active'      => $is_active,
				'groups'      => $roll['groups'],
				'occurrences' => $roll['occurrences'],
				'worst'       => $roll['worst'],
				'last_seen'   => $roll['last_seen'],
			);
			$state_note = $is_active ? '' : ' ' . ( $exists ? __( 'The theme is not active, so these entries are probably from an earlier period or a preview.', 'helix' ) : __( 'The theme is no longer installed, so these entries are historical.', 'helix' ) );
			if ( $deprecated ) {
				/* translators: %s: theme */
				$title = sprintf( __( 'Theme %s uses deprecated WordPress or PHP code', 'helix' ), $name );
				$desc  = sprintf(
					/* translators: 1: theme, 2: distinct, 3: occurrences */
					__( 'The error log contains %2$d distinct deprecation notices (%3$d occurrences) caused by %1$s. Deprecated functions still work today but will be removed in a future WordPress or PHP version.', 'helix' ),
					$name,
					$roll['groups'],
					$roll['occurrences']
				);
			} else {
				/* translators: %s: theme */
				$title = sprintf( __( 'PHP errors logged from theme %s', 'helix' ), $name );
				$desc  = sprintf(
					/* translators: 1: theme, 2: distinct, 3: occurrences, 4: worst */
					__( 'The error log contains %2$d distinct errors (%3$d occurrences) raised from files of %1$s. The most serious type is: %4$s.', 'helix' ),
					$name,
					$roll['groups'],
					$roll['occurrences'],
					$roll['worst']
				);
			}
			$findings[] = $this->finding( $check, $severity, $title )
				->type( $deprecated ? 'CMP' : 'ERR' )
				->confidence( 'confirmed' )
				->description( $desc . $state_note )
				->evidence(
					array(
						'theme'      => $stylesheet,
						'active'     => $is_active,
						'by_type'    => $roll['by_class'],
						'samples'    => $roll['samples'],
						'first_seen' => $roll['first_seen'],
						'last_seen'  => $roll['last_seen'],
					)
				)
				->occurrences( $roll['occurrences'], '' !== $roll['first_seen'] ? $roll['first_seen'] : null, '' !== $roll['last_seen'] ? $roll['last_seen'] : null )
				->source( 'theme', $stylesheet, isset( $roll['samples'][0]['file'] ) ? $roll['samples'][0]['file'] : '', isset( $roll['samples'][0]['line'] ) ? (int) $roll['samples'][0]['line'] : 0 )
				->fingerprint_parts( array( 'themes', $check, $stylesheet ) )
				->recommendation(
					array(
						'what'               => $deprecated ? __( 'The theme calls functions or uses features that are deprecated.', 'helix' ) : __( 'PHP errors originate from the theme\'s code.', 'helix' ),
						'why'                => $deprecated ? __( 'Deprecated code will stop working when WordPress or PHP removes it.', 'helix' ) : __( 'Theme errors affect every page that uses the faulty template or function.', 'helix' ),
						'impact'             => $deprecated ? __( 'No visible problem yet; future updates may break the theme.', 'helix' ) : ( 'fatal' === $roll['worst'] ? __( 'Pages can fail with a critical error.', 'helix' ) : __( 'Possible incorrect output and larger logs.', 'helix' ) ),
						'how'                => $deprecated ? __( 'Replace each deprecated call with the replacement named in the notice (the samples show file and line), or update the theme.', 'helix' ) : __( 'Open the grouped errors in Issues & Errors for exact files and lines; update the theme or fix the code in a child theme.', 'helix' ),
						'current'            => sprintf( /* translators: %d: count */ _n( '%d logged occurrence', '%d logged occurrences', $roll['occurrences'], 'helix' ), $roll['occurrences'] ),
						'suggested'          => __( 'No new entries after fixing', 'helix' ),
						'where'              => isset( $roll['samples'][0]['file'] ) ? $roll['samples'][0]['file'] : '',
						'hosting_access'     => false,
						'developer_required' => true,
						'priority'           => $severity,
					)
				);
		}
		$result->data( array( 'themes' => $summary ) );
		if ( ! $findings ) {
			return $result->status( 'pass' )->message( $deprecated ? __( 'No logged deprecation notices were traced to theme files.', 'helix' ) : __( 'No logged PHP errors were traced to theme files.', 'helix' ) );
		}
		return $this->with_findings( $result, $findings )->message(
			$deprecated
				/* translators: %d: count */
				? sprintf( _n( '%d theme has logged deprecation notices.', '%d themes have logged deprecation notices.', count( $findings ), 'helix' ), count( $findings ) )
				/* translators: %d: count */
				: sprintf( _n( '%d theme has logged PHP errors.', '%d themes have logged PHP errors.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Text domain and translation files of the active theme.
	 *
	 * @return CheckResult
	 */
	protected function check_translations() {
		$result        = $this->result( 'translations' );
		list( $c, $p ) = self::active();
		$locale        = get_locale();
		$findings      = array();
		$rows          = array();
		foreach ( $p ? array( $c, $p ) : array( $c ) as $theme ) {
			$stylesheet  = $theme->get_stylesheet();
			$domain      = (string) $theme->get( 'TextDomain' );
			$domain_path = (string) $theme->get( 'DomainPath' );
			$dir         = $theme->get_stylesheet_directory();
			$lang_dirs   = array_unique( array_filter( array( '' !== $domain_path ? $dir . '/' . trim( $domain_path, '/' ) : '', $dir . '/languages' ) ) );
			$available   = array();
			foreach ( $lang_dirs as $lang_dir ) {
				foreach ( (array) glob( $lang_dir . '/*.{mo,l10n.php}', GLOB_BRACE ) as $file ) {
					if ( preg_match( '/([a-z]{2,3}(?:_[A-Z]{2})?(?:_[a-z0-9]+)?)\.(?:mo|l10n\.php)$/', basename( $file ), $m ) ) {
						$available[ $m[1] ] = Environment::relative_path( $file );
					}
				}
			}
			$effective = '' !== $domain ? $domain : basename( $stylesheet );
			foreach ( (array) glob( WP_LANG_DIR . '/themes/' . $effective . '-*.{mo,l10n.php}', GLOB_BRACE ) as $file ) {
				if ( preg_match( '/-([a-z]{2,3}(?:_[A-Z]{2})?(?:_[a-z0-9]+)?)\.(?:mo|l10n\.php)$/', basename( $file ), $m ) ) {
					$available[ $m[1] ] = Environment::relative_path( $file );
				}
			}
			$row    = array(
				'theme'        => $stylesheet,
				'text_domain'  => $domain,
				'domain_path'  => $domain_path,
				'translations' => $available,
				'locale'       => $locale,
				'has_locale'   => 'en_US' === $locale || isset( $available[ $locale ] ),
			);
			$rows[] = $row;
			if ( '' === $domain && $theme === $c ) {
				$findings[] = $this->finding( 'translations', 'info', sprintf( /* translators: %s: theme */ __( 'Theme %s has no Text Domain header', 'helix' ), self::plain( $theme->get( 'Name' ) ) ) )
					->type( 'REC' )
					->confidence( 'confirmed' )
					->description( __( 'Without a "Text Domain" header WordPress assumes the folder name as text domain. This works, but translations break if the folder is renamed.', 'helix' ) )
					->evidence( $row )
					->source( 'theme', $stylesheet, $dir . '/style.css' )
					->fingerprint_parts( array( 'themes', 'translations', 'no_domain', $stylesheet ) )
					->recommendation(
						array(
							'what'               => __( 'The theme does not declare its text domain.', 'helix' ),
							'why'                => __( 'The text domain links the theme to its translation files.', 'helix' ),
							'impact'             => __( 'Minor; only relevant for translated sites.', 'helix' ),
							'how'                => __( 'Add "Text Domain: your-theme-slug" to the theme\'s style.css header.', 'helix' ),
							'where'              => Environment::relative_path( $dir . '/style.css' ),
							'hosting_access'     => false,
							'developer_required' => true,
							'priority'           => 'info',
						)
					);
			}
			if ( 'en_US' !== $locale && ! isset( $available[ $locale ] ) ) {
				$findings[] = $this->finding( 'translations', 'low', sprintf( /* translators: 1: theme, 2: locale */ __( 'No %2$s translation found for theme %1$s', 'helix' ), self::plain( $theme->get( 'Name' ) ), $locale ) )
					->type( 'REC' )
					->confidence( 'likely' )
					->description(
						sprintf(
							/* translators: 1: locale, 2: domain */
							__( 'The site language is %1$s, but no translation file for the text domain "%2$s" was found in the theme\'s languages folder or in wp-content/languages/themes. Theme texts are probably shown in English.', 'helix' ),
							$locale,
							$effective
						)
					)
					->evidence( $row )
					->source( 'theme', $stylesheet )
					->fingerprint_parts( array( 'themes', 'translations', 'missing_locale', $stylesheet, $locale ) )
					->recommendation(
						array(
							'what'               => __( 'The theme has no translation for the site language.', 'helix' ),
							'why'                => __( 'Visitors see a mix of languages.', 'helix' ),
							'impact'             => __( 'Untranslated buttons, labels and messages from the theme.', 'helix' ),
							'how'                => __( 'Install the translation from Dashboard › Updates (for WordPress.org themes), or create one with a tool such as Loco Translate or Poedit and place the .mo/.l10n.php file in wp-content/languages/themes/.', 'helix' ),
							'current'            => $available ? implode( ', ', array_keys( $available ) ) : __( 'No translation files', 'helix' ),
							'suggested'          => $effective . '-' . $locale . '.mo',
							'where'              => 'wp-content/languages/themes/',
							'hosting_access'     => false,
							'developer_required' => false,
							'priority'           => 'low',
						)
					);
			}
		}
		$result->data(
			array(
				'locale' => $locale,
				'themes' => $rows,
			)
		)->limitation( __( 'Translations loaded by custom code from other locations (or provided by multilingual plugins) are not detected.', 'helix' ) );
		if ( ! $findings ) {
			$langs = isset( $rows[0]['translations'] ) ? array_keys( $rows[0]['translations'] ) : array();
			return $result->status( 'pass' )->message(
				sprintf(
					/* translators: 1: text domain, 2: locale, 3: available translations */
					__( 'Text domain "%1$s"; site language %2$s is covered. Translations available: %3$s.', 'helix' ),
					$rows[0]['text_domain'],
					$locale,
					$langs ? implode( ', ', $langs ) : __( 'none', 'helix' )
				)
			);
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d translation note.', '%d translation notes.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Installed but unused themes.
	 *
	 * @return CheckResult
	 */
	protected function check_inactive_themes() {
		$result   = $this->result( 'inactive_themes' );
		$active   = array_unique( array( get_stylesheet(), get_template() ) );
		$all      = wp_get_themes();
		$inactive = array();
		$names    = array();
		foreach ( $all as $stylesheet => $theme ) {
			$names[ strtolower( self::plain( $theme->get( 'Name' ) ) ) ][] = $stylesheet;
			if ( in_array( $stylesheet, $active, true ) ) {
				continue;
			}
			$inactive[] = array(
				'theme'   => $stylesheet,
				'name'    => self::plain( $theme->get( 'Name' ) ),
				'version' => (string) $theme->get( 'Version' ),
				'default' => 0 === strpos( $stylesheet, 'twenty' ),
			);
		}
		$default_theme = defined( 'WP_DEFAULT_THEME' ) ? WP_DEFAULT_THEME : '';
		$has_default   = (bool) wp_list_filter( $inactive, array( 'default' => true ) );
		$duplicates    = array();
		foreach ( $names as $name => $list ) {
			if ( count( $list ) > 1 ) {
				$duplicates[] = $list;
			}
		}
		$result->data(
			array(
				'installed'         => count( $all ),
				'inactive'          => $inactive,
				'default_installed' => $has_default,
				'wp_default_theme'  => $default_theme,
				'duplicate_names'   => $duplicates,
			)
		);
		$extra = count( $inactive ) - ( $has_default ? 1 : 0 );
		if ( $extra <= 0 && ! $duplicates ) {
			return $result->status( 'pass' )->message(
				$has_default
					? __( 'Only one default theme is kept as a fallback besides the active theme.', 'helix' )
					: __( 'No inactive themes are installed.', 'helix' )
			);
		}
		$desc = sprintf(
			/* translators: 1: count, 2: names */
			_n( '%1$d theme is installed but not used: %2$s.', '%1$d themes are installed but not used: %2$s.', count( $inactive ), 'helix' ),
			count( $inactive ),
			implode(
				', ',
				array_map(
					static function ( $t ) {
						return $t['name'] . ' (' . $t['theme'] . ')';
					},
					$inactive
				)
			)
		);
		if ( $duplicates ) {
			$desc .= ' ' . sprintf(
				/* translators: %s: lists */
				__( 'Several themes share the same name, which usually means an old copy or backup is installed: %s.', 'helix' ),
				implode(
					'; ',
					array_map(
						static function ( $l ) {
							return implode( ', ', $l );
						},
						$duplicates
					)
				)
			);
		}
		$result->finding(
			$this->finding( 'inactive_themes', 'low', __( 'Unused themes are installed', 'helix' ) )
				->confidence( 'confirmed' )
				->description( $desc )
				->evidence(
					array(
						'inactive'          => $inactive,
						'duplicate_names'   => $duplicates,
						'default_installed' => $has_default,
					)
				)
				->source( 'theme' )
				->fingerprint_parts( array( 'themes', 'inactive_themes' ) )
				->recommendation(
					array(
						'what'               => __( 'Themes that are installed but not in use.', 'helix' ),
						'why'                => __( 'Their PHP files remain reachable on the server and are easy to forget when updating. Backup copies of the active theme keep old code online.', 'helix' ),
						'impact'             => __( 'Larger attack surface and clutter; no effect on speed.', 'helix' ),
						'how'                => __( 'Delete themes you do not need from Appearance › Themes (after a backup). Keep one up-to-date default theme (for example the latest Twenty-something theme) as a fallback for troubleshooting.', 'helix' ),
						/* translators: %d: count */
						'current'            => sprintf( _n( '%d unused theme', '%d unused themes', count( $inactive ), 'helix' ), count( $inactive ) ),
						'suggested'          => __( 'Active theme (and parent) plus one default theme', 'helix' ),
						'where'              => __( 'Appearance › Themes', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => 'low',
					)
				)
		);
		return $result->status( 'warn' )->message(
			/* translators: %d: count */
			sprintf( _n( '%d unused theme installed.', '%d unused themes installed.', count( $inactive ), 'helix' ), count( $inactive ) )
		);
	}

	/**
	 * Installed (inactive) themes that WordPress reports as broken.
	 *
	 * @return CheckResult
	 */
	protected function check_broken_themes() {
		$result   = $this->result( 'broken_themes' );
		$active   = array_unique( array( get_stylesheet(), get_template() ) );
		$findings = array();
		$list     = array();
		foreach ( wp_get_themes( array( 'errors' => true ) ) as $stylesheet => $theme ) {
			if ( in_array( $stylesheet, $active, true ) ) {
				continue; // Covered by template_files / parent_theme.
			}
			$error      = $theme->errors();
			$code       = $error ? $error->get_error_code() : '';
			$list[]     = array(
				'theme' => $stylesheet,
				'error' => $code,
			);
			$findings[] = $this->finding( 'broken_themes', 'low', sprintf( /* translators: %s: theme folder */ __( 'Broken theme installed: %s', 'helix' ), $stylesheet ) )
				->type( 'BUG' )
				->confidence( 'confirmed' )
				->description(
					sprintf(
						/* translators: 1: folder, 2: error */
						__( 'WordPress lists "%1$s" as a broken theme: %2$s', 'helix' ),
						$stylesheet,
						$error ? self::plain( $error->get_error_message() ) : ''
					)
				)
				->evidence( end( $list ) )
				->source( 'theme', $stylesheet, $theme->get_stylesheet_directory() )
				->fingerprint_parts( array( 'themes', 'broken_themes', $stylesheet, $code ) )
				->recommendation(
					array(
						'what'               => __( 'An installed theme is incomplete or misconfigured.', 'helix' ),
						'why'                => __( 'Broken themes cannot be activated and usually come from failed uploads or leftover folders.', 'helix' ),
						'impact'             => __( 'Clutter; leftover PHP files stay on the server.', 'helix' ),
						'how'                => __( 'Delete the theme from Appearance › Themes › Broken Themes, or re-upload it completely if you need it.', 'helix' ),
						'current'            => $code,
						'where'              => Environment::relative_path( $theme->get_stylesheet_directory() ) . '/',
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => 'low',
					)
				);
		}
		$result->data( array( 'broken' => $list ) );
		if ( ! $findings ) {
			return $result->status( 'pass' )->message( __( 'No broken themes are installed.', 'helix' ) );
		}
		return $this->with_findings( $result, $findings )->message(
			/* translators: %d: count */
			sprintf( _n( '%d broken theme installed.', '%d broken themes installed.', count( $findings ), 'helix' ), count( $findings ) )
		);
	}

	/**
	 * Archives and backup copies in the themes folder.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	protected function check_stray_files( ScanContext $ctx ) {
		$result = $this->result( 'stray_files' );
		$root   = get_theme_root();
		$known  = array();
		foreach ( array_keys( wp_get_themes( array( 'errors' => null ) ) ) as $stylesheet ) {
			if ( false === strpos( $stylesheet, '/' ) ) {
				$known[] = $stylesheet;
			}
		}
		$entries = self::stray_entries( $root, $known );
		$result->data( array( 'entries' => $entries ) );
		if ( ! $entries ) {
			return $result->status( 'pass' )->message( __( 'No archives or backup copies were found in the themes folder.', 'helix' ) );
		}
		$finding = PluginsModule::stray_finding( $this, $ctx, 'stray_files', $root, get_theme_root_uri(), $entries, 'theme' );
		return $this->with_findings( $result, array( $finding ) )->message(
			/* translators: %d: count */
			sprintf( _n( '%d archive or backup found in the themes folder.', '%d archives or backups found in the themes folder.', count( $entries ), 'helix' ), count( $entries ) )
		);
	}
}
