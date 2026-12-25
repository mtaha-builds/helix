<?php
/**
 * Site configuration diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ModuleRegistry;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Environment;
use Helix\Security\Redactor;

/**
 * Module "config": settings under Settings › General / Reading / Discussion / Permalinks / Media.
 *
 * Read-only: never changes a setting.
 */
class ConfigModule extends Module {

	/**
	 * Capabilities that make a default role "elevated".
	 *
	 * @var string[]
	 */
	const ELEVATED_CAPS = array( 'edit_posts', 'upload_files', 'publish_posts', 'edit_pages', 'edit_others_posts', 'moderate_comments', 'manage_categories', 'manage_woocommerce', 'edit_products' );

	/**
	 * Capabilities that make a default role administrator-like.
	 *
	 * @var string[]
	 */
	const ADMIN_CAPS = array( 'manage_options', 'promote_users', 'edit_users', 'create_users', 'delete_users', 'activate_plugins', 'install_plugins', 'edit_plugins', 'edit_theme_options', 'switch_themes', 'unfiltered_html', 'manage_network' );

	/**
	 * Known anti-spam / comment protection plugin directories.
	 *
	 * @var string[]
	 */
	const ANTISPAM_PLUGINS = array( 'akismet', 'antispam-bee', 'cleantalk-spam-protect', 'zero-spam', 'wp-armour-extended', 'honeypot', 'titan-anti-spam', 'stop-spammer-registrations-plugin', 'hcaptcha-for-forms-and-more', 'advanced-google-recaptcha', 'simple-cloudflare-turnstile', 'google-captcha', 'jetpack', 'disable-comments', 'disable-comments-rb', 'wpbruiser', 'cookies-for-comments' );

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'config';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Site configuration', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Search engine visibility, permalinks, timezone, language, admin email, registration, comments, default category, front page, address overrides and uploads path.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'search_visibility' => __( 'Search engine visibility', 'helix' ),
			'permalinks'        => __( 'Permalink structure', 'helix' ),
			'timezone'          => __( 'Timezone', 'helix' ),
			'language'          => __( 'Site language and charset', 'helix' ),
			'admin_email'       => __( 'Administration email address', 'helix' ),
			'registration'      => __( 'Membership and default role', 'helix' ),
			'comments'          => __( 'Comment settings', 'helix' ),
			'default_category'  => __( 'Default post category', 'helix' ),
			'front_page'        => __( 'Front page and posts page', 'helix' ),
			'site_urls'         => __( 'Site and Home URL overrides', 'helix' ),
			'uploads_path'      => __( 'Uploads path settings', 'helix' ),
		);
	}

	/**
	 * Run one check.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		switch ( $check ) {
			case 'search_visibility':
				return $this->check_search_visibility();
			case 'permalinks':
				return $this->check_permalinks();
			case 'timezone':
				return $this->check_timezone();
			case 'language':
				return $this->check_language();
			case 'admin_email':
				return $this->check_admin_email();
			case 'registration':
				return $this->check_registration();
			case 'comments':
				return $this->check_comments();
			case 'default_category':
				return $this->check_default_category();
			case 'front_page':
				return $this->check_front_page();
			case 'site_urls':
				return $this->check_site_urls();
			case 'uploads_path':
				return $this->check_uploads_path();
		}
		return $this->unknown_check( $check );
	}

	/**
	 * Build a finding with stable identity.
	 *
	 * @param string $check       Check slug.
	 * @param string $key         Stable key.
	 * @param string $severity    Severity.
	 * @param string $confidence  Confidence.
	 * @param string $title       Title.
	 * @param string $description Description.
	 * @param array  $rec         Recommendation.
	 * @param array  $evidence    Evidence.
	 * @return Finding
	 */
	private function make( $check, $key, $severity, $confidence, $title, $description, array $rec, array $evidence = array() ) {
		if ( ! isset( $rec['priority'] ) ) {
			$rec['priority'] = $severity;
		}
		return $this->finding( $check, $severity, $title )
			->confidence( $confidence )
			->description( $description )
			->evidence( $evidence )
			->recommendation( $rec )
			->source( 'config' )
			->fingerprint_parts( array( 'config', $check, $key ) );
	}

	/**
	 * Whether another registered module reports this topic.
	 *
	 * @param string $slug Module slug.
	 * @return bool
	 */
	private static function covered_by( $slug ) {
		return null !== ModuleRegistry::get( $slug );
	}

	/**
	 * Whether any of the hooks has callbacks other than WordPress core's own.
	 *
	 * @param string[] $hooks Hook names.
	 * @return bool
	 */
	private static function has_custom_callbacks( array $hooks ) {
		global $wp_filter;
		$core = array( '_config_wp_home', '_config_wp_siteurl' );
		foreach ( $hooks as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) || ! is_object( $wp_filter[ $hook ] ) || empty( $wp_filter[ $hook ]->callbacks ) ) {
				continue;
			}
			foreach ( (array) $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( (array) $callbacks as $cb ) {
					$fn = isset( $cb['function'] ) ? $cb['function'] : null;
					if ( is_string( $fn ) && in_array( $fn, $core, true ) ) {
						continue;
					}
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Active plugin directory slugs (site + network).
	 *
	 * @return string[]
	 */
	private static function active_plugin_dirs() {
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$dirs = array();
		foreach ( $plugins as $file ) {
			$file   = (string) $file;
			$dirs[] = false !== strpos( $file, '/' ) ? strtok( $file, '/' ) : preg_replace( '/\.php$/', '', $file );
		}
		return array_values( array_unique( $dirs ) );
	}

	/**
	 * Check: search engine visibility.
	 *
	 * @return CheckResult
	 */
	private function check_search_visibility() {
		$r      = $this->result( 'search_visibility' );
		$public = '0' !== (string) get_option( 'blog_public' );
		$type   = Environment::type();
		$r->data(
			array(
				'blog_public' => $public,
				'environment' => $type,
			)
		);
		$where = __( 'Settings › Reading › Search engine visibility', 'helix' );

		if ( ! $public ) {
			if ( Environment::is_production() ) {
				return $r->status( 'fail' )
					->message( __( 'Search engines are asked not to index this production site.', 'helix' ) )
					->finding(
						$this->make(
							'search_visibility',
							'discouraged_production',
							'high',
							'confirmed',
							__( 'Search engines are discouraged from indexing the production site', 'helix' ),
							__( '"Discourage search engines from indexing this site" is ticked. WordPress adds a noindex robots directive to every page, so the site disappears from search results.', 'helix' ),
							array(
								'what'               => __( 'The site tells search engines not to index it.', 'helix' ),
								'why'                => __( 'This setting is often left on after launching from a staging copy.', 'helix' ),
								'impact'             => __( 'Pages drop out of Google and other search engines; organic traffic is lost.', 'helix' ),
								'how'                => __( 'Untick "Discourage search engines from indexing this site" in Settings › Reading, unless the site is intentionally private.', 'helix' ),
								'current'            => __( 'Discouraged (blog_public = 0)', 'helix' ),
								'suggested'          => __( 'Allowed (blog_public = 1)', 'helix' ),
								'where'              => $where,
								'hosting_access'     => false,
								'developer_required' => false,
							),
							array( 'blog_public' => 0 )
						)
					);
			}
			/* translators: %s: environment type */
			return $r->status( 'pass' )->message( sprintf( __( 'Search engines are discouraged, which is appropriate for a %s environment.', 'helix' ), $type ) );
		}

		if ( Environment::is_local() ) {
			return $r->status( 'info' )
				->message( __( 'Search engines are allowed to index the site. This local site is not publicly reachable, so it does not matter here; make sure the production site keeps indexing allowed.', 'helix' ) );
		}
		if ( 'staging' === $type || 'development' === $type ) {
			return $r->status( 'warn' )
				/* translators: %s: environment type */
				->message( sprintf( __( 'A %s site allows search engine indexing.', 'helix' ), $type ) )
				->finding(
					$this->make(
						'search_visibility',
						'indexable_non_production',
						'low',
						'likely',
						__( 'A non-production site allows search engine indexing', 'helix' ),
						/* translators: %s: environment type */
						sprintf( __( 'The environment type is "%s" but search engines may index it, creating duplicate content next to the live site.', 'helix' ), $type ),
						array(
							'what'               => __( 'Staging or development copy is indexable.', 'helix' ),
							'why'                => __( 'Duplicate copies compete with the real site in search results and can expose unfinished content.', 'helix' ),
							'impact'             => __( 'SEO dilution and visitors landing on the wrong copy.', 'helix' ),
							'how'                => __( 'Tick "Discourage search engines" on this copy, or protect it with HTTP authentication.', 'helix' ),
							'current'            => __( 'Allowed', 'helix' ),
							'suggested'          => __( 'Discouraged or password protected', 'helix' ),
							'where'              => $where,
							'hosting_access'     => false,
							'developer_required' => false,
						),
						array( 'environment' => $type )
					)
				);
		}
		return $r->status( 'pass' )->message( __( 'Search engines are allowed to index the site.', 'helix' ) );
	}

	/**
	 * Check: permalink structure.
	 *
	 * @return CheckResult
	 */
	private function check_permalinks() {
		$r         = $this->result( 'permalinks' );
		$structure = (string) get_option( 'permalink_structure' );
		$r->data(
			array(
				'structure'     => $structure,
				'category_base' => (string) get_option( 'category_base' ),
				'tag_base'      => (string) get_option( 'tag_base' ),
			)
		);
		$where = __( 'Settings › Permalinks', 'helix' );

		if ( '' === $structure ) {
			return $r->status( 'warn' )
				->message( __( 'Plain permalinks (?p=123) are used.', 'helix' ) )
				->finding(
					$this->make(
						'permalinks',
						'plain',
						'low',
						'confirmed',
						__( 'Plain permalinks are used', 'helix' ),
						__( 'URLs look like ?p=123 instead of readable addresses such as /sample-post/.', 'helix' ),
						array(
							'what'               => __( 'Non-descriptive URLs.', 'helix' ),
							'why'                => __( 'Readable URLs help visitors and search engines, and some plugins expect pretty permalinks.', 'helix' ),
							'impact'             => __( 'Weaker SEO and less shareable links.', 'helix' ),
							'how'                => __( 'Choose "Post name" in Settings › Permalinks. On an established site, add redirects from the old URLs first (WordPress redirects ?p= links automatically).', 'helix' ),
							'current'            => __( 'Plain', 'helix' ),
							'suggested'          => '/%postname%/',
							'where'              => $where,
							'hosting_access'     => false,
							'developer_required' => false,
						)
					)
				);
		}
		if ( 0 === strpos( $structure, '/index.php' ) ) {
			return $r->status( 'warn' )
				/* translators: %s: structure */
				->message( sprintf( __( 'PATHINFO permalinks (%s) are used.', 'helix' ), $structure ) )
				->finding(
					$this->make(
						'permalinks',
						'pathinfo',
						'low',
						'confirmed',
						__( 'Permalinks contain /index.php/', 'helix' ),
						__( 'PATHINFO permalinks are a fallback for servers without URL rewriting; they add index.php to every URL.', 'helix' ),
						array(
							'what'               => __( 'URLs include index.php.', 'helix' ),
							'why'                => __( 'Most hosts support rewriting, which gives cleaner URLs.', 'helix' ),
							'impact'             => __( 'Less readable URLs.', 'helix' ),
							'how'                => __( 'Enable URL rewriting on the server, then choose a structure without /index.php/ and add redirects.', 'helix' ),
							'current'            => $structure,
							'suggested'          => '/%postname%/',
							'where'              => $where,
							'hosting_access'     => true,
							'developer_required' => false,
						)
					)
				);
		}
		/* translators: %s: structure */
		return $r->status( 'pass' )->message( sprintf( __( 'Readable permalinks are used (%s).', 'helix' ), $structure ) );
	}

	/**
	 * Check: timezone.
	 *
	 * @return CheckResult
	 */
	private function check_timezone() {
		$r      = $this->result( 'timezone' );
		$tz     = (string) get_option( 'timezone_string' );
		$offset = (float) get_option( 'gmt_offset' );
		$r->data(
			array(
				'timezone_string' => $tz,
				'gmt_offset'      => $offset,
				'effective'       => function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : $tz,
				'php_default'     => date_default_timezone_get(),
			)
		);
		$where = __( 'Settings › General › Timezone', 'helix' );

		if ( '' !== $tz ) {
			$valid = in_array( $tz, timezone_identifiers_list( \DateTimeZone::ALL_WITH_BC ), true );
			if ( ! $valid ) {
				return $r->status( 'warn' )
					/* translators: %s: timezone */
					->message( sprintf( __( 'The timezone "%s" is not a valid PHP timezone.', 'helix' ), $tz ) )
					->finding(
						$this->make(
							'timezone',
							'invalid',
							'medium',
							'confirmed',
							__( 'The site timezone is invalid', 'helix' ),
							/* translators: %s: timezone */
							sprintf( __( 'The stored timezone "%s" is not recognised by PHP, so WordPress falls back to UTC.', 'helix' ), $tz ),
							array(
								'what'               => __( 'Unknown timezone identifier.', 'helix' ),
								'why'                => __( 'Scheduled posts, event times and cron schedules use the site timezone.', 'helix' ),
								'impact'             => __( 'Posts publish at the wrong time; dates show incorrectly.', 'helix' ),
								'how'                => __( 'Pick the city of the site\'s timezone in Settings › General.', 'helix' ),
								'current'            => $tz,
								'suggested'          => __( 'A city-based timezone, e.g. America/Toronto', 'helix' ),
								'where'              => $where,
								'hosting_access'     => false,
								'developer_required' => false,
							)
						)
					);
			}
			/* translators: %s: timezone */
			return $r->status( 'pass' )->message( sprintf( __( 'The site uses the named timezone %s.', 'helix' ), $tz ) );
		}

		$label = 'UTC' . ( $offset >= 0 ? '+' : '' ) . rtrim( rtrim( number_format( $offset, 2, '.', '' ), '0' ), '.' );
		return $r->status( 'warn' )
			/* translators: %s: UTC offset */
			->message( sprintf( __( 'The site uses a fixed UTC offset (%s) instead of a named timezone.', 'helix' ), $label ) )
			->finding(
				$this->make(
					'timezone',
					'utc_offset',
					'low',
					'possible',
					__( 'The timezone is a fixed UTC offset', 'helix' ),
					/* translators: %s: UTC offset */
					sprintf( __( 'The timezone is set to %s. A fixed offset does not follow daylight saving time, so times shift by an hour for part of the year in most regions.', 'helix' ), $label ),
					array(
						'what'               => __( 'Manual UTC offset instead of a city.', 'helix' ),
						'why'                => __( 'Daylight saving changes are only applied with a named timezone.', 'helix' ),
						'impact'             => __( 'Scheduled posts and displayed times may be one hour off part of the year.', 'helix' ),
						'how'                => __( 'Choose the city of the site\'s timezone in Settings › General (or "UTC" if UTC is intended).', 'helix' ),
						'current'            => $label,
						'suggested'          => __( 'A city-based timezone, e.g. America/Toronto', 'helix' ),
						'where'              => $where,
						'hosting_access'     => false,
						'developer_required' => false,
					),
					array( 'gmt_offset' => $offset )
				)
			);
	}

	/**
	 * Check: site language and charset.
	 *
	 * @return CheckResult
	 */
	private function check_language() {
		$r         = $this->result( 'language' );
		$locale    = get_locale();
		$available = function_exists( 'get_available_languages' ) ? get_available_languages() : array();
		$charset   = (string) get_option( 'blog_charset' );
		$installed = 'en_US' === $locale || in_array( $locale, $available, true );

		$r->data(
			array(
				'locale'              => $locale,
				'installed_languages' => array_values( $available ),
				'translation_present' => $installed,
				'charset'             => $charset,
				'db_charset'          => defined( 'DB_CHARSET' ) ? (string) DB_CHARSET : '',
				'multilingual_plugin' => (bool) array_intersect( self::active_plugin_dirs(), array( 'sitepress-multilingual-cms', 'polylang', 'polylang-pro', 'translatepress-multilingual', 'weglot', 'gtranslate' ) ),
			)
		);

		$count = 0;
		if ( ! $installed ) {
			++$count;
			$r->finding(
				$this->make(
					'language',
					'translation_missing',
					'low',
					'confirmed',
					__( 'The site language is selected but its translation files are missing', 'helix' ),
					/* translators: %s: locale */
					sprintf( __( 'The site language is %s but no core translation file for it is installed, so WordPress shows English.', 'helix' ), $locale ),
					array(
						'what'               => __( 'Missing core language pack.', 'helix' ),
						'why'                => __( 'Without the language pack, dates, admin screens and core front-end strings stay in English.', 'helix' ),
						'impact'             => __( 'Mixed-language pages for visitors.', 'helix' ),
						'how'                => __( 'Re-select the language in Settings › General or run Dashboard › Updates › Update translations.', 'helix' ),
						'current'            => $locale . ' ' . __( '(not installed)', 'helix' ),
						'suggested'          => $locale . ' ' . __( '(installed)', 'helix' ),
						'where'              => __( 'Settings › General › Site Language', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
					)
				)
			);
		}
		if ( '' !== $charset && 'utf-8' !== strtolower( $charset ) ) {
			++$count;
			$r->finding(
				$this->make(
					'language',
					'charset',
					'low',
					'confirmed',
					__( 'The site encoding is not UTF-8', 'helix' ),
					/* translators: %s: charset */
					sprintf( __( 'The site encoding is %s. WordPress, plugins and translations are built for UTF-8.', 'helix' ), $charset ),
					array(
						'what'               => __( 'Legacy character encoding.', 'helix' ),
						'why'                => __( 'Non-UTF-8 sites show garbled accented characters and emoji.', 'helix' ),
						'impact'             => __( 'Broken characters in content, feeds and emails.', 'helix' ),
						'how'                => __( 'Converting requires a careful database conversion by a developer; do not just change the option.', 'helix' ),
						'current'            => $charset,
						'suggested'          => 'UTF-8',
						'where'              => __( 'Option blog_charset and database tables', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => true,
					)
				)
			);
		}

		if ( $count ) {
			return $r->status( 'warn' )->message( __( 'The language or encoding settings need attention.', 'helix' ) );
		}
		/* translators: 1: locale, 2: charset */
		return $r->status( 'pass' )->message( sprintf( __( 'Site language %1$s with %2$s encoding.', 'helix' ), $locale, '' !== $charset ? $charset : 'UTF-8' ) );
	}

	/**
	 * Check: admin email.
	 *
	 * @return CheckResult
	 */
	private function check_admin_email() {
		$r       = $this->result( 'admin_email' );
		$email   = (string) get_option( 'admin_email' );
		$pending = (string) get_option( 'new_admin_email' );
		$domain  = false !== strpos( $email, '@' ) ? strtolower( substr( $email, strrpos( $email, '@' ) + 1 ) ) : '';
		$site    = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$life    = (int) get_option( 'admin_email_lifespan' );

		$r->data(
			array(
				'admin_email'         => Redactor::mask_email( $email ),
				'domain'              => $domain,
				'matches_site_domain' => '' !== $domain && ( $domain === $site || substr( $site, -strlen( '.' . $domain ) ) === '.' . $domain ),
				'change_pending'      => '' !== $pending && $pending !== $email,
				'next_verification'   => $life > 0 ? gmdate( 'c', $life ) : null,
			)
		);
		$where = __( 'Settings › General › Administration Email Address', 'helix' );

		if ( '' === $email || ! is_email( $email ) ) {
			return $r->status( 'fail' )
				->message( __( 'The administration email address is missing or invalid.', 'helix' ) )
				->finding(
					$this->make(
						'admin_email',
						'invalid',
						'medium',
						'confirmed',
						__( 'The administration email address is invalid', 'helix' ),
						__( 'WordPress sends update failures, recovery-mode links and new-user notices to this address.', 'helix' ),
						array(
							'what'               => __( 'Missing or malformed admin email.', 'helix' ),
							'why'                => __( 'Important notifications, including fatal error recovery links, are lost.', 'helix' ),
							'impact'             => __( 'Nobody is told when the site breaks or updates fail.', 'helix' ),
							'how'                => __( 'Enter a monitored mailbox in Settings › General and confirm the verification email.', 'helix' ),
							'current'            => '' === $email ? __( 'empty', 'helix' ) : Redactor::mask_email( $email ),
							'suggested'          => __( 'A monitored address, e.g. webmaster@your-domain', 'helix' ),
							'where'              => $where,
							'hosting_access'     => false,
							'developer_required' => false,
						)
					)
				);
		}

		$placeholder = in_array( $domain, array( 'example.com', 'example.org', 'example.net', 'localhost', 'localhost.localdomain', 'test.com', 'domain.com', 'email.com', 'mailinator.com' ), true )
			|| (bool) preg_match( '/\.(test|local|localhost|invalid|example)$/', $domain );
		if ( $placeholder && ! Environment::is_local() ) {
			return $r->status( 'warn' )
				->message( __( 'The administration email uses a placeholder or non-deliverable domain.', 'helix' ) )
				->finding(
					$this->make(
						'admin_email',
						'placeholder_domain',
						'medium',
						'likely',
						__( 'The administration email address looks like a placeholder', 'helix' ),
						/* translators: %s: domain */
						sprintf( __( 'The admin email domain "%s" is a placeholder or cannot receive mail on the internet.', 'helix' ), $domain ),
						array(
							'what'               => __( 'Non-deliverable admin email.', 'helix' ),
							'why'                => __( 'Recovery-mode links, update failures and security notices go to this address.', 'helix' ),
							'impact'             => __( 'Critical notifications never arrive.', 'helix' ),
							'how'                => __( 'Change it to a real, monitored mailbox in Settings › General.', 'helix' ),
							'current'            => Redactor::mask_email( $email ),
							'suggested'          => __( 'A monitored address on a real domain', 'helix' ),
							'where'              => $where,
							'hosting_access'     => false,
							'developer_required' => false,
						),
						array( 'domain' => $domain )
					)
				);
		}

		$message = __( 'The administration email address is valid.', 'helix' );
		if ( '' !== $pending && $pending !== $email ) {
			$message .= ' ' . __( 'A change of address is waiting for confirmation.', 'helix' );
		}
		$r->limitation( __( 'Whether the mailbox actually receives mail cannot be verified without sending an email.', 'helix' ) );
		return $r->status( 'pass' )->message( $message );
	}

	/**
	 * Check: membership and default role.
	 *
	 * @return CheckResult
	 */
	private function check_registration() {
		$r = $this->result( 'registration' );
		if ( is_multisite() ) {
			$reg  = (string) get_site_option( 'registration', 'none' );
			$open = in_array( $reg, array( 'user', 'all' ), true );
		} else {
			$reg  = (string) get_option( 'users_can_register' );
			$open = '1' === $reg || 1 === (int) $reg;
		}
		$role_slug = (string) get_option( 'default_role' );
		$role      = '' !== $role_slug ? get_role( $role_slug ) : null;
		$caps      = $role ? array_keys( array_filter( (array) $role->capabilities ) ) : array();
		$admin     = array_values( array_intersect( $caps, self::ADMIN_CAPS ) );
		$elevated  = array_values( array_intersect( $caps, self::ELEVATED_CAPS ) );

		$r->data(
			array(
				'registration_open' => $open,
				'registration'      => $reg,
				'default_role'      => $role_slug,
				'role_exists'       => null !== $role,
				'admin_caps'        => $admin,
				'elevated_caps'     => $elevated,
			)
		);
		$where = is_multisite() ? __( 'Network Admin › Settings › Registration settings', 'helix' ) : __( 'Settings › General › Membership and New User Default Role', 'helix' );

		if ( '' !== $role_slug && null === $role ) {
			$r->finding(
				$this->make(
					'registration',
					'role_missing',
					'medium',
					'confirmed',
					__( 'The default role for new users does not exist', 'helix' ),
					/* translators: %s: role */
					sprintf( __( 'New users get the role "%s", which is not registered (often left behind by a removed plugin). They end up with no capabilities.', 'helix' ), $role_slug ),
					array(
						'what'               => __( 'Unknown default role.', 'helix' ),
						'why'                => __( 'New accounts cannot log in to anything useful, and a plugin re-adding the role could grant unexpected rights.', 'helix' ),
						'impact'             => __( 'Broken sign-ups and user management confusion.', 'helix' ),
						'how'                => __( 'Choose an existing role (usually Subscriber or Customer).', 'helix' ),
						'current'            => $role_slug,
						'suggested'          => 'subscriber',
						'where'              => $where,
						'hosting_access'     => false,
						'developer_required' => false,
					)
				)
			);
		}

		if ( ! $open ) {
			/* translators: %s: role */
			return $r->status( null === $role && '' !== $role_slug ? 'warn' : 'pass' )->message( sprintf( __( 'Registration is closed. Default role for new users: %s.', 'helix' ), $role_slug ) );
		}

		if ( ! empty( $admin ) || ! empty( $elevated ) ) {
			$critical = ! empty( $admin );
			$title    = __( 'Anyone can register and receives a privileged role', 'helix' );
			if ( self::covered_by( 'security' ) ) {
				return $r->status( 'fail' )
					/* translators: %s: role */
					->message( sprintf( __( 'Registration is open and new users get the privileged role "%s". The issue is reported in the Security audit.', 'helix' ), $role_slug ) );
			}
			return $r->status( 'fail' )
				/* translators: %s: role */
				->message( sprintf( __( 'Registration is open and new users get the privileged role "%s".', 'helix' ), $role_slug ) )
				->finding(
					$this->make(
						'registration',
						'privileged_default_role',
						$critical ? 'critical' : 'high',
						'confirmed',
						$title,
						/* translators: 1: role, 2: capabilities */
						sprintf( __( 'Membership is open and the default role "%1$s" has the capabilities: %2$s.', 'helix' ), $role_slug, implode( ', ', array_merge( $admin, $elevated ) ) ),
						array(
							'what'               => __( 'Self-registration grants elevated rights.', 'helix' ),
							'why'                => __( 'Any visitor (or bot) can create an account that can publish, upload files or, at worst, administer the site.', 'helix' ),
							'impact'             => $critical ? __( 'Full site takeover by anyone.', 'helix' ) : __( 'Spam publishing, malicious uploads and defacement.', 'helix' ),
							'how'                => __( 'Set "New User Default Role" to Subscriber (or Customer for shops), or close registration. Then review recently registered users.', 'helix' ),
							'current'            => $role_slug,
							'suggested'          => 'subscriber',
							'where'              => $where,
							'hosting_access'     => false,
							'developer_required' => false,
						),
						array(
							'default_role' => $role_slug,
							'capabilities' => array_merge( $admin, $elevated ),
						)
					)
				);
		}

		if ( Environment::is_local() ) {
			/* translators: %s: role */
			return $r->status( 'info' )->message( sprintf( __( 'Registration is open with the default role "%s". Spam sign-ups are not assessed on local sites.', 'helix' ), $role_slug ) );
		}

		$protected = array_intersect( self::active_plugin_dirs(), self::ANTISPAM_PLUGINS );
		if ( ! empty( $protected ) ) {
			/* translators: %s: role */
			return $r->status( 'pass' )->message( sprintf( __( 'Registration is open with the low-privilege role "%s" and an anti-spam plugin is active.', 'helix' ), $role_slug ) );
		}
		return $r->status( 'warn' )
			/* translators: %s: role */
			->message( sprintf( __( 'Registration is open with the low-privilege role "%s".', 'helix' ), $role_slug ) )
			->finding(
				$this->make(
					'registration',
					'open_registration',
					'low',
					'possible',
					__( 'Anyone can register an account', 'helix' ),
					__( 'Membership is open and no known anti-spam or CAPTCHA plugin is active. Open registration attracts automated spam accounts.', 'helix' ),
					array(
						'what'               => __( 'Open self-registration.', 'helix' ),
						'why'                => __( 'Bots create large numbers of fake accounts; each one is an extra login that can be attacked.', 'helix' ),
						'impact'             => __( 'User table bloat, spam notifications, larger attack surface.', 'helix' ),
						'how'                => __( 'Close registration if visitors do not need accounts, or add CAPTCHA / anti-spam protection to the registration form.', 'helix' ),
						'current'            => __( 'Open', 'helix' ),
						'suggested'          => __( 'Closed, or protected by anti-spam', 'helix' ),
						'where'              => $where,
						'hosting_access'     => false,
						'developer_required' => false,
					)
				)
			);
	}

	/**
	 * Check: comment settings.
	 *
	 * @return CheckResult
	 */
	private function check_comments() {
		global $wpdb;
		$r = $this->result( 'comments' );

		$default_open = 'open' === get_option( 'default_comment_status' );
		$pings_open   = 'open' === get_option( 'default_ping_status' );
		$moderation   = '1' === (string) get_option( 'comment_moderation' );
		$previously   = '1' === (string) get_option( 'comment_previously_approved' );
		$registration = '1' === (string) get_option( 'comment_registration' );
		$name_email   = '1' === (string) get_option( 'require_name_email' );
		$max_links    = (int) get_option( 'comment_max_links' );
		$close_old    = '1' === (string) get_option( 'close_comments_for_old_posts' );
		$mod_keys     = '' !== trim( (string) get_option( 'moderation_keys' ) );
		$block_keys   = '' !== trim( (string) get_option( 'disallowed_keys' ) );
		$antispam     = array_values( array_intersect( self::active_plugin_dirs(), self::ANTISPAM_PLUGINS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$open_posts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = %s AND comment_status = %s AND post_type IN ('post','page')", 'publish', 'open' ) );
		$counts     = wp_count_comments();

		$r->data(
			array(
				'default_comment_status'       => $default_open ? 'open' : 'closed',
				'default_ping_status'          => $pings_open ? 'open' : 'closed',
				'comment_moderation'           => $moderation,
				'comment_previously_approved'  => $previously,
				'comment_registration'         => $registration,
				'require_name_email'           => $name_email,
				'comment_max_links'            => $max_links,
				'close_comments_for_old_posts' => $close_old,
				'moderation_keys_set'          => $mod_keys,
				'disallowed_keys_set'          => $block_keys,
				'antispam_plugins'             => $antispam,
				'published_with_comments_open' => $open_posts,
				'comments_approved'            => isset( $counts->approved ) ? (int) $counts->approved : 0,
				'comments_pending'             => isset( $counts->moderated ) ? (int) $counts->moderated : 0,
				'comments_spam'                => isset( $counts->spam ) ? (int) $counts->spam : 0,
			)
		);

		$accepting = $default_open || $open_posts > 0;
		if ( ! $accepting ) {
			return $r->status( 'pass' )->message( __( 'Comments are closed by default and on all published content.', 'helix' ) );
		}
		if ( $registration ) {
			return $r->status( 'pass' )->message( __( 'Only logged-in users can comment.', 'helix' ) );
		}

		$auto_publish = ! $moderation && ! $previously;
		$factors      = array();
		if ( $auto_publish ) {
			$factors[] = __( 'comments from anyone are published without moderation', 'helix' );
		}
		if ( empty( $antispam ) ) {
			$factors[] = __( 'no anti-spam plugin is active', 'helix' );
		}
		if ( $pings_open ) {
			$factors[] = __( 'pingbacks/trackbacks are allowed on new posts', 'helix' );
		}
		if ( $max_links > 2 || 0 === $max_links ) {
			$factors[] = 0 === $max_links ? __( 'comments with links are not held for moderation', 'helix' ) : __( 'comments may contain many links before being held', 'helix' );
		}
		if ( ! $name_email ) {
			$factors[] = __( 'name and email are not required', 'helix' );
		}
		if ( ! $close_old ) {
			$factors[] = __( 'old posts stay open for comments indefinitely', 'helix' );
		}

		$r->data( array( 'spam_risk_factors' => $factors ) );

		if ( ! $auto_publish && ! empty( $antispam ) ) {
			return $r->status( 'pass' )->message( __( 'Comments are open; new commenters are moderated and an anti-spam plugin is active.', 'helix' ) );
		}
		if ( Environment::is_local() ) {
			return $r->status( 'info' )
				/* translators: %s: list of factors */
				->message( sprintf( __( 'Comments are open (%s). Spam exposure is not assessed on local sites; review these settings on the live site.', 'helix' ), implode( '; ', $factors ) ) );
		}

		$severity = $auto_publish ? 'medium' : 'low';
		return $r->status( 'warn' )
			->message( __( 'Comment settings commonly lead to spam.', 'helix' ) )
			->finding(
				$this->make(
					'comments',
					'spam_prone',
					$severity,
					$auto_publish ? 'likely' : 'possible',
					$auto_publish ? __( 'Comments are published without moderation or spam protection', 'helix' ) : __( 'Comments are open without spam protection', 'helix' ),
					/* translators: %s: list of factors */
					sprintf( __( 'Comments are open and %s.', 'helix' ), implode( '; ', $factors ) ),
					array(
						'what'               => __( 'Spam-prone discussion settings.', 'helix' ),
						'why'                => __( 'Automated comment spam targets every open WordPress comment form.', 'helix' ),
						'impact'             => $auto_publish ? __( 'Spam links appear publicly on the site and can hurt SEO and reputation.', 'helix' ) : __( 'A growing moderation queue and database bloat.', 'helix' ),
						'how'                => __( 'Close comments if they are not used; otherwise hold first comments for moderation, close comments on old posts, turn off pingbacks and install an anti-spam plugin.', 'helix' ),
						/* translators: %d: number of posts */
						'current'            => sprintf( __( 'Open on %d published items', 'helix' ), $open_posts ),
						'suggested'          => __( 'Closed, or moderated with anti-spam', 'helix' ),
						'where'              => __( 'Settings › Discussion', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
					),
					array(
						'factors'    => $factors,
						'open_items' => $open_posts,
						'spam'       => isset( $counts->spam ) ? (int) $counts->spam : 0,
					)
				)
			);
	}

	/**
	 * Check: default category.
	 *
	 * @return CheckResult
	 */
	private function check_default_category() {
		$r    = $this->result( 'default_category' );
		$id   = (int) get_option( 'default_category' );
		$term = $id > 0 ? get_term( $id, 'category' ) : null;
		if ( ! $term || is_wp_error( $term ) ) {
			$r->data( array( 'default_category' => $id ) );
			return $r->status( 'warn' )
				->message( __( 'The default post category does not exist.', 'helix' ) )
				->finding(
					$this->make(
						'default_category',
						'missing',
						'medium',
						'confirmed',
						__( 'The default post category is missing', 'helix' ),
						/* translators: %d: term id */
						sprintf( __( 'The default category (term ID %d) does not exist. Posts saved without a category get an invalid category reference.', 'helix' ), $id ),
						array(
							'what'               => __( 'Invalid default category.', 'helix' ),
							'why'                => __( 'WordPress assigns this category to posts without one.', 'helix' ),
							'impact'             => __( 'Posts may not appear in category archives; some plugins error out.', 'helix' ),
							'how'                => __( 'Choose an existing category in Settings › Writing › Default Post Category.', 'helix' ),
							'current'            => (string) $id,
							'suggested'          => __( 'An existing category', 'helix' ),
							'where'              => __( 'Settings › Writing', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
						)
					)
				);
		}

		$r->data(
			array(
				'default_category' => $id,
				'name'             => $term->name,
				'slug'             => $term->slug,
				'posts'            => (int) $term->count,
			)
		);
		if ( 'uncategorized' === $term->slug && (int) $term->count > 0 ) {
			return $r->status( 'info' )
				/* translators: %d: number of posts */
				->message( sprintf( _n( 'The default category is still "Uncategorized" and holds %d post.', 'The default category is still "Uncategorized" and holds %d posts.', (int) $term->count, 'helix' ), (int) $term->count ) )
				->finding(
					$this->make(
						'default_category',
						'uncategorized',
						'info',
						'informational',
						__( 'Posts are filed under "Uncategorized"', 'helix' ),
						__( 'The default category still has its installation name and contains posts; it may show on the site as "Uncategorized".', 'helix' ),
						array(
							'what'               => __( 'Default category never renamed.', 'helix' ),
							'why'                => __( 'An "Uncategorized" label looks unfinished to visitors and gives search engines a meaningless archive page.', 'helix' ),
							'impact'             => __( 'Presentation and SEO only.', 'helix' ),
							'how'                => __( 'Rename the category (Posts › Categories) or re-file the posts and choose another default in Settings › Writing.', 'helix' ),
							'current'            => $term->name,
							'suggested'          => __( 'A meaningful category name', 'helix' ),
							'where'              => __( 'Posts › Categories and Settings › Writing', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
							'priority'           => 'info',
						),
						array( 'posts' => (int) $term->count )
					)
				);
		}
		/* translators: %s: category name */
		return $r->status( 'pass' )->message( sprintf( __( 'Default post category: %s.', 'helix' ), $term->name ) );
	}

	/**
	 * Check: front page settings.
	 *
	 * @return CheckResult
	 */
	private function check_front_page() {
		$r          = $this->result( 'front_page' );
		$show       = (string) get_option( 'show_on_front' );
		$front_id   = (int) get_option( 'page_on_front' );
		$posts_id   = (int) get_option( 'page_for_posts' );
		$front      = $front_id ? get_post( $front_id ) : null;
		$posts_page = $posts_id ? get_post( $posts_id ) : null;

		$describe = static function ( $post ) {
			if ( ! $post ) {
				return null;
			}
			return array(
				'id'     => (int) $post->ID,
				'title'  => '' !== $post->post_title ? wp_strip_all_tags( $post->post_title ) : __( '(no title)', 'helix' ),
				'type'   => $post->post_type,
				'status' => $post->post_status,
			);
		};
		$r->data(
			array(
				'show_on_front'  => $show,
				'page_on_front'  => $describe( $front ),
				'page_for_posts' => $describe( $posts_page ),
			)
		);

		if ( 'page' !== $show ) {
			$r->status( 'pass' )->message( __( 'The front page shows the latest posts.', 'helix' ) );
			if ( $posts_id ) {
				$r->limitation( __( 'A posts page is selected but ignored because the front page shows latest posts.', 'helix' ) );
			}
			return $r;
		}

		$problems = array();
		$where    = __( 'Settings › Reading › Your homepage displays', 'helix' );
		$base     = array(
			'where'              => $where,
			'hosting_access'     => false,
			'developer_required' => false,
		);

		if ( ! $front_id || ! $front ) {
			$problems[] = 'front_missing';
			$r->finding(
				$this->make(
					'front_page',
					'front_missing',
					'high',
					'confirmed',
					__( 'The static front page is not set or no longer exists', 'helix' ),
					__( '"A static page" is selected for the homepage but no existing page is chosen, so WordPress falls back to an unexpected template.', 'helix' ),
					array_merge(
						$base,
						array(
							'what'      => __( 'Missing homepage.', 'helix' ),
							'why'       => __( 'Visitors see the wrong content on the most visited URL.', 'helix' ),
							'impact'    => __( 'Broken or empty homepage.', 'helix' ),
							'how'       => __( 'Choose the intended page as Homepage in Settings › Reading.', 'helix' ),
							'current'   => $front_id ? '#' . $front_id . ' ' . __( '(missing)', 'helix' ) : __( 'none', 'helix' ),
							'suggested' => __( 'A published page', 'helix' ),
						)
					)
				)
			);
		} elseif ( 'publish' !== $front->post_status || 'page' !== $front->post_type ) {
			$problems[] = 'front_unpublished';
			$r->finding(
				$this->make(
					'front_page',
					'front_unpublished',
					'high',
					'confirmed',
					__( 'The static front page is not published', 'helix' ),
					/* translators: %s: post status */
					sprintf( __( 'The page chosen as homepage has status "%s", so visitors cannot see it.', 'helix' ), $front->post_status ),
					array_merge(
						$base,
						array(
							'what'      => __( 'Unpublished homepage.', 'helix' ),
							'why'       => __( 'Only published pages are shown to visitors.', 'helix' ),
							'impact'    => __( 'Visitors may get a 404 or the wrong content on the homepage.', 'helix' ),
							'how'       => __( 'Publish the page or choose another homepage in Settings › Reading.', 'helix' ),
							'current'   => $front->post_status,
							'suggested' => 'publish',
						)
					),
					array( 'page_id' => $front_id )
				)
			);
		}

		if ( $posts_id ) {
			if ( ! $posts_page ) {
				$problems[] = 'posts_missing';
				$r->finding(
					$this->make(
						'front_page',
						'posts_page_missing',
						'medium',
						'confirmed',
						__( 'The posts page no longer exists', 'helix' ),
						__( 'A posts (blog) page is configured but the page has been deleted.', 'helix' ),
						array_merge(
							$base,
							array(
								'what'      => __( 'Missing blog page.', 'helix' ),
								'why'       => __( 'The blog index has no URL.', 'helix' ),
								'impact'    => __( 'Visitors cannot browse the list of posts.', 'helix' ),
								'how'       => __( 'Choose an existing page as Posts page in Settings › Reading.', 'helix' ),
								'current'   => '#' . $posts_id,
								'suggested' => __( 'A published page', 'helix' ),
							)
						)
					)
				);
			} elseif ( 'publish' !== $posts_page->post_status ) {
				$problems[] = 'posts_unpublished';
				$r->finding(
					$this->make(
						'front_page',
						'posts_page_unpublished',
						'medium',
						'confirmed',
						__( 'The posts page is not published', 'helix' ),
						/* translators: %s: status */
						sprintf( __( 'The page chosen as posts page has status "%s".', 'helix' ), $posts_page->post_status ),
						array_merge(
							$base,
							array(
								'what'      => __( 'Unpublished blog page.', 'helix' ),
								'why'       => __( 'Visitors cannot open the blog index.', 'helix' ),
								'impact'    => __( 'Broken blog navigation.', 'helix' ),
								'how'       => __( 'Publish the page or choose another posts page.', 'helix' ),
								'current'   => $posts_page->post_status,
								'suggested' => 'publish',
							)
						),
						array( 'page_id' => $posts_id )
					)
				);
			}
			if ( $front_id && $front_id === $posts_id ) {
				$problems[] = 'same_page';
				$r->finding(
					$this->make(
						'front_page',
						'same_page',
						'medium',
						'confirmed',
						__( 'The homepage and the posts page are the same page', 'helix' ),
						__( 'One page is selected for both the homepage and the posts page, which WordPress does not support.', 'helix' ),
						array_merge(
							$base,
							array(
								'what'      => __( 'Conflicting reading settings.', 'helix' ),
								'why'       => __( 'The page cannot be both; behaviour becomes unpredictable.', 'helix' ),
								'impact'    => __( 'Wrong homepage content or blog index.', 'helix' ),
								'how'       => __( 'Choose two different pages, or set the posts page to "— Select —".', 'helix' ),
								'current'   => '#' . $front_id . ' = #' . $posts_id,
								'suggested' => __( 'Two different pages', 'helix' ),
							)
						)
					)
				);
			}
		}

		if ( $problems ) {
			return $r->status( in_array( 'front_missing', $problems, true ) || in_array( 'front_unpublished', $problems, true ) ? 'fail' : 'warn' )
				->message( __( 'The homepage settings point to missing or unpublished pages.', 'helix' ) );
		}
		$msg = sprintf(
			/* translators: 1: front page title, 2: posts page title */
			__( 'Static homepage "%1$s"; posts page "%2$s".', 'helix' ),
			wp_strip_all_tags( '' !== $front->post_title ? $front->post_title : '#' . $front_id ),
			$posts_page ? wp_strip_all_tags( $posts_page->post_title ) : __( 'none', 'helix' )
		);
		return $r->status( 'pass' )->message( $msg );
	}

	/**
	 * Check: WP_HOME / WP_SITEURL / RELOCATE overrides.
	 *
	 * @return CheckResult
	 */
	private function check_site_urls() {
		global $wpdb;
		$r = $this->result( 'site_urls' );

		// Raw stored values (get_option() returns the constants when they are defined).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN (%s, %s)", 'home', 'siteurl' ), OBJECT_K );
		$db_home = isset( $rows['home'] ) ? (string) $rows['home']->option_value : '';
		$db_site = isset( $rows['siteurl'] ) ? (string) $rows['siteurl']->option_value : '';

		$const_home = defined( 'WP_HOME' ) ? (string) constant( 'WP_HOME' ) : null;
		$const_site = defined( 'WP_SITEURL' ) ? (string) constant( 'WP_SITEURL' ) : null;
		$relocate   = defined( 'RELOCATE' ) && constant( 'RELOCATE' );
		$filtered   = self::has_custom_callbacks( array( 'option_home', 'option_siteurl', 'pre_option_home', 'pre_option_siteurl', 'home_url', 'site_url' ) );

		$r->data(
			array(
				'db_home'           => $db_home,
				'db_siteurl'        => $db_site,
				'WP_HOME'           => $const_home,
				'WP_SITEURL'        => $const_site,
				'RELOCATE'          => $relocate,
				'filters_present'   => (bool) $filtered,
				'home_effective'    => home_url(),
				'siteurl_effective' => site_url(),
			)
		);

		$count = 0;
		$norm  = static function ( $u ) {
			return strtolower( untrailingslashit( (string) $u ) );
		};
		$where = __( 'wp-config.php (WP_HOME / WP_SITEURL) and Settings › General', 'helix' );

		$differs = array();
		if ( null !== $const_home && $norm( $const_home ) !== $norm( $db_home ) ) {
			$differs['home'] = array( $db_home, $const_home );
		}
		if ( null !== $const_site && $norm( $const_site ) !== $norm( $db_site ) ) {
			$differs['siteurl'] = array( $db_site, $const_site );
		}
		if ( $differs ) {
			++$count;
			$current = array();
			foreach ( $differs as $name => $pair ) {
				$current[] = $name . ': ' . $pair[0] . ' → ' . $pair[1];
			}
			$r->finding(
				$this->make(
					'site_urls',
					'constant_differs',
					'low',
					'confirmed',
					__( 'Site address constants override different database values', 'helix' ),
					__( 'WP_HOME and/or WP_SITEURL in wp-config.php differ from the addresses stored in the database. The constants win, but the database values are used by some tools and appear after the constants are removed (for example after a migration).', 'helix' ),
					array(
						'what'               => __( 'Address constants and stored options disagree.', 'helix' ),
						'why'                => __( 'Search-replace tools, backups and some plugins read the stored values; removing the constants later would switch the site to the old address.', 'helix' ),
						'impact'             => __( 'Unexpected redirects to an old domain after configuration changes.', 'helix' ),
						'how'                => __( 'Update the stored values to match the constants (e.g. with WP-CLI: wp option update home …), or remove the constants if not needed.', 'helix' ),
						'current'            => implode( '; ', $current ),
						'suggested'          => __( 'Stored values equal to the constants', 'helix' ),
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array( 'differs' => array_keys( $differs ) )
				)
			);
		}

		if ( $relocate ) {
			++$count;
			$r->finding(
				$this->make(
					'site_urls',
					'relocate',
					Environment::is_local() ? 'low' : 'medium',
					'confirmed',
					__( 'RELOCATE is enabled', 'helix' ),
					__( 'With RELOCATE, WordPress rewrites the WordPress Address to whatever URL wp-login.php is opened with. It is meant only for a one-time move.', 'helix' ),
					array(
						'what'               => __( 'Automatic address relocation is on.', 'helix' ),
						'why'                => __( 'Opening the login page through another host name (e.g. the server IP) changes the site address.', 'helix' ),
						'impact'             => __( 'The site can switch to the wrong address and break.', 'helix' ),
						'how'                => __( 'Remove define( \'RELOCATE\', true ); from wp-config.php once the move is done.', 'helix' ),
						'current'            => 'true',
						'suggested'          => __( 'not defined', 'helix' ),
						'where'              => __( 'wp-config.php', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
					)
				)
			);
		}

		if ( $filtered ) {
			$r->limitation( __( 'A plugin or theme filters the site addresses, so the effective URLs may differ per request.', 'helix' ) );
		}
		if ( $count ) {
			return $r->status( 'warn' )->message( __( 'The site address configuration has overrides that need attention.', 'helix' ) );
		}
		if ( null !== $const_home || null !== $const_site ) {
			return $r->status( 'pass' )->message( __( 'The site addresses are fixed in wp-config.php and match the stored values.', 'helix' ) );
		}
		return $r->status( 'pass' )->message( __( 'The site addresses come from Settings › General; no overrides are defined.', 'helix' ) );
	}

	/**
	 * Check: uploads path settings.
	 *
	 * @return CheckResult
	 */
	private function check_uploads_path() {
		$r          = $this->result( 'uploads_path' );
		$path       = (string) get_option( 'upload_path' );
		$url_path   = (string) get_option( 'upload_url_path' );
		$const      = defined( 'UPLOADS' ) ? (string) UPLOADS : null;
		$dir        = wp_get_upload_dir();
		$basedir    = isset( $dir['basedir'] ) ? (string) $dir['basedir'] : '';
		$baseurl    = isset( $dir['baseurl'] ) ? (string) $dir['baseurl'] : '';
		$default    = Environment::normalize( WP_CONTENT_DIR . '/uploads' );
		$is_default = '' === $path && null === $const && strtolower( untrailingslashit( Environment::normalize( $basedir ) ) ) === strtolower( $default );

		$r->data(
			array(
				'upload_path'        => '' === $path ? '' : ( preg_match( '#^([A-Za-z]:)?[/\\\\]#', $path ) ? Environment::relative_path( $path ) : $path ),
				'upload_url_path'    => $url_path,
				'UPLOADS'            => $const,
				'basedir'            => '' === $basedir ? '' : Environment::relative_path( $basedir ),
				'baseurl'            => $baseurl,
				'default_location'   => $is_default,
				'year_month_folders' => '1' === (string) get_option( 'uploads_use_yearmonth_folders' ),
			)
		);

		$count = 0;
		$where = __( 'Options upload_path / upload_url_path (wp-admin/options.php) or the UPLOADS constant', 'helix' );

		if ( ! empty( $dir['error'] ) && ! self::covered_by( 'media' ) ) {
			++$count;
			$r->finding(
				$this->make(
					'uploads_path',
					'upload_dir_error',
					'high',
					'confirmed',
					__( 'The uploads directory is not usable', 'helix' ),
					Redactor::redact_string( wp_strip_all_tags( (string) $dir['error'] ) ),
					array(
						'what'               => __( 'WordPress cannot use the configured uploads directory.', 'helix' ),
						'why'                => __( 'Media uploads and generated files (thumbnails, caches) are stored there.', 'helix' ),
						'impact'             => __( 'Media uploads fail.', 'helix' ),
						'how'                => __( 'Make sure the uploads directory exists and is writable by the web server, or correct the uploads path setting.', 'helix' ),
						'current'            => Environment::relative_path( $basedir ),
						'suggested'          => 'wp-content/uploads',
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
					)
				)
			);
		}

		if ( '' !== $url_path ) {
			$url_host  = strtolower( (string) wp_parse_url( $url_path, PHP_URL_HOST ) );
			$home_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			if ( '' !== $url_host && $url_host !== $home_host ) {
				$strip = static function ( $h ) {
					return 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : $h;
				};
				$cdn   = $strip( $url_host ) !== $strip( $home_host ) && false === strpos( $url_host, $strip( $home_host ) );
				++$count;
				$r->finding(
					$this->make(
						'uploads_path',
						'url_other_host',
						'medium',
						$cdn ? 'possible' : 'likely',
						__( 'Media URLs point to a different host', 'helix' ),
						/* translators: 1: media host, 2: site host */
						sprintf( __( 'The "Full URL path to files" setting uses %1$s while the site runs on %2$s. This is fine for a deliberate CDN, but is often left over from a migration and breaks every image.', 'helix' ), $url_host, $home_host ),
						array(
							'what'               => __( 'Uploads URL override on another host.', 'helix' ),
							'why'                => __( 'All media links are built from this value.', 'helix' ),
							'impact'             => __( 'Broken images and downloads if the other host does not serve the files.', 'helix' ),
							'how'                => __( 'If no CDN is intended, clear upload_url_path (wp-admin/options.php) so WordPress uses the default URL.', 'helix' ),
							'current'            => $url_path,
							'suggested'          => __( 'empty (default)', 'helix' ),
							'where'              => $where,
							'hosting_access'     => false,
							'developer_required' => false,
						),
						array(
							'media_host' => $url_host,
							'site_host'  => $home_host,
						)
					)
				);
			}
		}

		if ( '' !== $path && null === $const && ! empty( $basedir ) && ! is_dir( $basedir ) && empty( $dir['error'] ) ) {
			++$count;
			$r->finding(
				$this->make(
					'uploads_path',
					'custom_path_missing',
					'medium',
					'confirmed',
					__( 'The custom uploads folder does not exist', 'helix' ),
					__( 'A custom "Store uploads in this folder" path is set but the folder does not exist yet.', 'helix' ),
					array(
						'what'               => __( 'Missing custom uploads folder.', 'helix' ),
						'why'                => __( 'WordPress must be able to create it on first upload.', 'helix' ),
						'impact'             => __( 'Uploads may fail.', 'helix' ),
						'how'                => __( 'Create the folder with write permission for the web server, or clear the setting.', 'helix' ),
						'current'            => Environment::relative_path( $basedir ),
						'suggested'          => 'wp-content/uploads',
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
					)
				)
			);
		}

		if ( $count ) {
			return $r->status( 'warn' )->message( __( 'The uploads location settings need attention.', 'helix' ) );
		}
		if ( $is_default ) {
			return $r->status( 'pass' )->message( __( 'Uploads use the default location (wp-content/uploads).', 'helix' ) );
		}
		/* translators: %s: relative path */
		return $r->status( 'info' )->message( sprintf( __( 'Uploads use a custom location: %s.', 'helix' ), Environment::relative_path( $basedir ) ) );
	}
}
