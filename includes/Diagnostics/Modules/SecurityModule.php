<?php
/**
 * Security diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\Modules\Security\CodeScanner;
use Helix\Diagnostics\Modules\Security\ExposureProbe;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Environment;
use Helix\Security\Redactor;

/**
 * Security configuration, exposure tests (loopback requests to the site itself), users and
 * roles, security headers and malware indicators. Read-only: nothing is changed or deleted.
 *
 * Findings that only matter when attackers can reach the site (exposure, headers, brute-force
 * targets) are reported on public sites only; on a local development site the check shows
 * what it found as information instead.
 */
class SecurityModule extends Module {

	/**
	 * Seconds one pass of a batched file check may use before it starts a new root.
	 */
	const PASS_SECONDS = 1.0;

	/**
	 * Hard cap for one pass, in seconds.
	 */
	const PASS_HARD_SECONDS = 3.0;

	/**
	 * Most per-file findings created by one batched check.
	 */
	const MAX_FILE_FINDINGS = 50;

	/**
	 * Capabilities that give administrator-level control over the site.
	 *
	 * @var string[]
	 */
	const DANGEROUS_CAPS = array( 'manage_options', 'edit_users', 'promote_users', 'create_users', 'delete_users', 'activate_plugins', 'install_plugins', 'edit_plugins', 'delete_plugins', 'update_plugins', 'install_themes', 'edit_themes', 'delete_themes', 'update_core', 'edit_files', 'unfiltered_upload', 'manage_network', 'manage_sites' );

	/**
	 * Known login protection / two-factor plugins: directory => name.
	 *
	 * @var array
	 */
	const LOGIN_PLUGINS = array(
		'wordfence'                           => 'Wordfence Security',
		'wordfence-login-security'            => 'Wordfence Login Security',
		'limit-login-attempts-reloaded'       => 'Limit Login Attempts Reloaded',
		'limit-login-attempts'                => 'Limit Login Attempts',
		'wp-limit-login-attempts'             => 'WP Limit Login Attempts',
		'loginizer'                           => 'Loginizer',
		'login-lockdown'                      => 'Login LockDown',
		'all-in-one-wp-security-and-firewall' => 'All-In-One Security (AIOS)',
		'better-wp-security'                  => 'Solid Security (iThemes Security)',
		'ithemes-security-pro'                => 'Solid Security Pro',
		'wp-cerber'                           => 'WP Cerber Security',
		'wp-simple-firewall'                  => 'Shield Security',
		'defender-security'                   => 'Defender Security',
		'security-malware-firewall'           => 'CleanTalk Security',
		'ninjafirewall'                       => 'NinjaFirewall',
		'bulletproof-security'                => 'BulletProof Security',
		'two-factor'                          => 'Two Factor',
		'wp-2fa'                              => 'WP 2FA',
		'miniorange-2-factor-authentication'  => 'miniOrange 2-Factor',
		'google-authenticator'                => 'Google Authenticator',
		'two-factor-authentication'           => 'Two Factor Authentication',
		'wp-fail2ban'                         => 'WP fail2ban',
		'sucuri-scanner'                      => 'Sucuri Security',
		'jetpack'                             => 'Jetpack (Brute Force Protection)',
		'jetpack-protect'                     => 'Jetpack Protect',
		'cloudflare'                          => 'Cloudflare',
		'really-simple-ssl'                   => 'Really Simple Security',
		'really-simple-ssl-pro'               => 'Really Simple Security Pro',
		'simple-cloudflare-turnstile'         => 'Simple Cloudflare Turnstile',
		'advanced-google-recaptcha'           => 'Advanced Google reCAPTCHA',
		'login-recaptcha'                     => 'Login No Captcha reCAPTCHA',
	);

	/**
	 * Core callbacks on the authenticate filter.
	 *
	 * @var string[]
	 */
	const CORE_AUTH_CALLBACKS = array( 'wp_authenticate_username_password', 'wp_authenticate_email_password', 'wp_authenticate_application_password', 'wp_authenticate_spam_check', 'wp_authenticate_cookie' );

	/**
	 * User meta keys used by common plugins to store the last login time.
	 *
	 * @var string[]
	 */
	const LAST_LOGIN_KEYS = array( 'last_login', 'wp-last-login', 'when_last_login', '_last_login', 'last_login_time', 'wfls-last-login', 'aiowps_last_login_time', 'itsec_user_activity_last_seen' );

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'security';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Security', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Configuration, users and roles, headers and malware indicators.', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function checks(): array {
		return array(
			'https'                 => __( 'HTTPS configuration', 'helix' ),
			'ssl_certificate'       => __( 'SSL certificate', 'helix' ),
			'debug_display'         => __( 'Error display to visitors', 'helix' ),
			'file_editor'           => __( 'Plugin and theme file editor', 'helix' ),
			'xmlrpc'                => __( 'XML-RPC availability', 'helix' ),
			'rest_users'            => __( 'User enumeration via the REST API', 'helix' ),
			'author_enumeration'    => __( 'User enumeration via author archives', 'helix' ),
			'directory_listing'     => __( 'Uploads directory listing', 'helix' ),
			'security_headers'      => __( 'Security headers', 'helix' ),
			'application_passwords' => __( 'Application passwords', 'helix' ),
			'registration'          => __( 'User registration and default role', 'helix' ),
			'admin_username'        => __( 'Default "admin" username', 'helix' ),
			'login_protection'      => __( 'Login protection', 'helix' ),
			'db_prefix'             => __( 'Database table prefix', 'helix' ),
			'administrators'        => __( 'Administrator accounts', 'helix' ),
			'privileges'            => __( 'Roles and capabilities', 'helix' ),
			'duplicate_accounts'    => __( 'Possible duplicate privileged accounts', 'helix' ),
			'registration_bursts'   => __( 'Registration bursts', 'helix' ),
			'admin_last_login'      => __( 'Administrator last login', 'helix' ),
			'uploads_executables'   => __( 'Executable files in uploads', 'helix' ),
			'code_patterns'         => __( 'Suspicious code patterns in plugins and themes', 'helix' ),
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
			case 'https':
				return $this->check_https( $check );
			case 'ssl_certificate':
				return $this->check_ssl_certificate( $check );
			case 'debug_display':
				return $this->check_debug_display( $check );
			case 'file_editor':
				return $this->check_file_editor( $check );
			case 'xmlrpc':
				return $this->check_xmlrpc( $check, $ctx );
			case 'rest_users':
				return $this->check_rest_users( $check, $ctx );
			case 'author_enumeration':
				return $this->check_author_enumeration( $check, $ctx );
			case 'directory_listing':
				return $this->check_directory_listing( $check, $ctx );
			case 'security_headers':
				return $this->check_security_headers( $check, $ctx );
			case 'application_passwords':
				return $this->check_application_passwords( $check );
			case 'registration':
				return $this->check_registration( $check );
			case 'admin_username':
				return $this->check_admin_username( $check );
			case 'login_protection':
				return $this->check_login_protection( $check );
			case 'db_prefix':
				return $this->check_db_prefix( $check );
			case 'administrators':
				return $this->check_administrators( $check );
			case 'privileges':
				return $this->check_privileges( $check );
			case 'duplicate_accounts':
				return $this->check_duplicate_accounts( $check );
			case 'registration_bursts':
				return $this->check_registration_bursts( $check );
			case 'admin_last_login':
				return $this->check_admin_last_login( $check );
			case 'uploads_executables':
				return $this->check_uploads_executables( $check, $ctx );
			case 'code_patterns':
				return $this->check_code_patterns( $check, $ctx );
		}
		return $this->unknown_check( $check );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Helpers
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Whether attackers can plausibly reach this site (not a local development install).
	 *
	 * @return bool
	 */
	private function is_public() {
		return ! Environment::is_local();
	}

	/**
	 * Note appended on local sites where a public-only finding is held back.
	 *
	 * @return string
	 */
	private function local_note() {
		return __( 'This is a local development site, so this is shown as information only. On a public site it would be reported as an issue.', 'helix' );
	}

	/**
	 * Mark a result as "would be reported on a public site".
	 *
	 * @param CheckResult $result  Result.
	 * @param string      $message Message.
	 * @return CheckResult
	 */
	private function local_only( CheckResult $result, $message ) {
		return $result->status( 'info' )
			->message( $message . ' ' . $this->local_note() )
			->data( array( 'held_back_on_local' => true ) );
	}

	/**
	 * Status for a list of findings.
	 *
	 * @param Finding[] $findings Findings.
	 * @return string
	 */
	private function status_for( array $findings ) {
		$status = 'pass';
		foreach ( $findings as $finding ) {
			$sev = $finding->get_severity();
			if ( in_array( $sev, array( 'critical', 'high' ), true ) ) {
				return 'fail';
			}
			if ( in_array( $sev, array( 'medium', 'low' ), true ) ) {
				$status = 'warn';
			} elseif ( 'pass' === $status ) {
				$status = 'info';
			}
		}
		return $status;
	}

	/**
	 * Path of a URL (with query) for display.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private function url_path( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		return ( isset( $parts['path'] ) ? $parts['path'] : '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	/**
	 * Limitation used when a loopback request failed.
	 *
	 * @param array $r ExposureProbe::fetch() result.
	 * @return string
	 */
	private function loopback_failed_note( array $r ) {
		/* translators: %s: transport error */
		return sprintf( __( 'The site could not request itself (loopback request failed: %s), so this could not be tested. Firewalls, basic authentication or DNS on the server can block loopback requests.', 'helix' ), '' !== $r['error'] ? ExposureProbe::short_error( $r['error'] ) : __( 'no response', 'helix' ) );
	}

	/**
	 * Whether a role grants more than reading.
	 *
	 * @param string $role Role slug.
	 * @return array{exists:bool,elevated:bool,admin_like:bool,caps:array}
	 */
	private function role_power( $role ) {
		$obj = get_role( (string) $role );
		if ( ! $obj ) {
			return array(
				'exists'     => false,
				'elevated'   => false,
				'admin_like' => false,
				'caps'       => array(),
			);
		}
		$caps = array();
		foreach ( (array) $obj->capabilities as $cap => $grant ) {
			if ( $grant && ! in_array( $cap, array( 'read', 'level_0' ), true ) ) {
				$caps[] = (string) $cap;
			}
		}
		$admin_like = (bool) array_intersect( $caps, array_merge( self::DANGEROUS_CAPS, array( 'unfiltered_html' ) ) );
		return array(
			'exists'     => true,
			'elevated'   => ! empty( $caps ),
			'admin_like' => $admin_like,
			'caps'       => $caps,
		);
	}

	/**
	 * Valid UTC registration date or null.
	 *
	 * @param string $date DB date.
	 * @return string|null ISO 8601.
	 */
	private function iso_date( $date ) {
		$date = (string) $date;
		if ( '' === $date || 0 === strpos( $date, '0000-00-00' ) ) {
			return null;
		}
		$ts = strtotime( $date . ' UTC' );
		return $ts ? gmdate( 'c', $ts ) : null;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Configuration
	 * ---------------------------------------------------------------------
	 */

	/**
	 * HTTPS.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_https( $check ) {
		$result     = $this->result( $check );
		$home       = home_url( '/' );
		$site       = site_url( '/' );
		$home_https = 'https' === strtolower( (string) wp_parse_url( $home, PHP_URL_SCHEME ) );
		$site_https = 'https' === strtolower( (string) wp_parse_url( $site, PHP_URL_SCHEME ) );
		$force      = defined( 'FORCE_SSL_ADMIN' ) && FORCE_SSL_ADMIN;
		$result->data(
			array(
				'home_url_scheme'       => $home_https ? 'https' : 'http',
				'site_url_scheme'       => $site_https ? 'https' : 'http',
				'force_ssl_admin'       => $force,
				'current_request_https' => is_ssl(),
			)
		);

		if ( $home_https && $site_https ) {
			return $result->status( 'pass' )->message( __( 'The Home URL and the Site URL both use HTTPS.', 'helix' ) );
		}
		if ( ! $this->is_public() ) {
			return $result->status( 'info' )->message( __( 'This local development site is served over HTTP. HTTPS is not expected here, but the live site must use it.', 'helix' ) );
		}

		if ( ! $home_https && ! $site_https ) {
			$finding = $this->finding( $check, 'high', __( 'The site is not served over HTTPS', 'helix' ) )
				->confidence( 'confirmed' )
				->description( __( 'Both the Home URL and the Site URL start with http://. Logins, cookies and form data travel unencrypted.', 'helix' ) )
				->evidence(
					array(
						'home_url' => $home,
						'site_url' => $site,
					)
				)
				->source( 'config', 'siteurl' )
				->recommendation(
					array(
						'what'               => __( 'The Home URL and Site URL use http://.', 'helix' ),
						'why'                => __( 'Without HTTPS, passwords and session cookies can be intercepted on public networks, and browsers mark the site as "Not secure".', 'helix' ),
						'impact'             => __( 'Every visitor and every administrator login.', 'helix' ),
						'how'                => __( 'Install a TLS certificate (most hosts offer free Let\'s Encrypt certificates), then change both URLs in Settings → General to https:// and redirect HTTP to HTTPS on the server. Take a backup first and test the site afterwards.', 'helix' ),
						'current'            => 'http://',
						'suggested'          => 'https://',
						'where'              => __( 'Hosting control panel (certificate) and Settings → General (URLs).', 'helix' ),
						'hosting_access'     => true,
						'developer_required' => false,
						'priority'           => 'high',
					)
				)
				->fingerprint_parts( array( 'security', 'https', 'not_https' ) );
			return $result->status( 'fail' )->message( __( 'The site is not served over HTTPS.', 'helix' ) )->finding( $finding );
		}

		$finding = $this->finding( $check, 'medium', __( 'The Home URL and the Site URL use different schemes', 'helix' ) )
			->confidence( 'confirmed' )
			->description( __( 'One of the two URLs uses HTTPS and the other HTTP. This causes mixed content, redirect loops or logins over HTTP.', 'helix' ) )
			->evidence(
				array(
					'home_url' => $home,
					'site_url' => $site,
				)
			)
			->source( 'config', 'siteurl' )
			->recommendation(
				array(
					'what'               => __( 'Home URL and Site URL schemes differ.', 'helix' ),
					'why'                => __( 'Part of the site (often wp-admin and the login) may be served without encryption.', 'helix' ),
					'impact'             => __( 'Logins, admin pages and links generated by WordPress.', 'helix' ),
					'how'                => __( 'Set both URLs to https:// in Settings → General (or WP_HOME / WP_SITEURL in wp-config.php).', 'helix' ),
					'current'            => ( $home_https ? 'https' : 'http' ) . ' / ' . ( $site_https ? 'https' : 'http' ),
					'suggested'          => 'https / https',
					'where'              => __( 'Settings → General, or wp-config.php', 'helix' ),
					'hosting_access'     => false,
					'developer_required' => false,
					'priority'           => 'medium',
				)
			)
			->fingerprint_parts( array( 'security', 'https', 'scheme_mismatch' ) );
		return $result->status( 'warn' )->message( __( 'The Home URL and the Site URL use different schemes.', 'helix' ) )->finding( $finding );
	}

	/**
	 * SSL certificate validity and expiry.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_ssl_certificate( $check ) {
		$result = $this->result( $check );
		$home   = home_url( '/' );
		$scheme = strtolower( (string) wp_parse_url( $home, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $home, PHP_URL_HOST );
		$port   = (int) wp_parse_url( $home, PHP_URL_PORT );
		$port   = $port > 0 ? $port : 443;

		if ( 'https' !== $scheme ) {
			return $result->status( 'na' )->message( __( 'The Home URL does not use HTTPS, so there is no certificate to check.', 'helix' ) );
		}
		if ( ! $this->is_public() ) {
			return $result->status( 'skip' )
				->message( __( 'Certificate checks are skipped on local development sites.', 'helix' ) )
				->limitation( __( 'Local sites usually use self-signed development certificates, so validity and expiry are not tested here.', 'helix' ) );
		}
		if ( ! function_exists( 'stream_socket_client' ) || ! function_exists( 'openssl_x509_parse' ) ) {
			return $result->status( 'skip' )
				->message( __( 'The OpenSSL functions needed to read the certificate are not available.', 'helix' ) )
				->limitation( __( 'PHP was built without OpenSSL stream support, so the certificate could not be read.', 'helix' ) );
		}

		$read = $this->read_certificate( $host, $port, false );
		if ( ! $read['ok'] ) {
			return $result->status( 'skip' )
				->message( __( 'The server could not open a TLS connection to its own host name.', 'helix' ) )
				->data( array( 'error' => ExposureProbe::short_error( $read['error'] ) ) )
				->limitation( __( 'Some servers cannot connect to their own public address (NAT, firewall). Check the certificate with an external SSL test instead.', 'helix' ) );
		}
		$cert      = $read['cert'];
		$verified  = $this->read_certificate( $host, $port, true );
		$valid_to  = isset( $cert['validTo_time_t'] ) ? (int) $cert['validTo_time_t'] : 0;
		$days_left = $valid_to > 0 ? (int) floor( ( $valid_to - time() ) / DAY_IN_SECONDS ) : null;
		$issuer    = isset( $cert['issuer']['O'] ) ? (string) $cert['issuer']['O'] : ( isset( $cert['issuer']['CN'] ) ? (string) $cert['issuer']['CN'] : '' );
		$subject   = isset( $cert['subject']['CN'] ) ? (string) $cert['subject']['CN'] : '';
		$result->data(
			array(
				'host'       => $host,
				'issuer'     => is_array( $issuer ) ? implode( ', ', $issuer ) : $issuer,
				'subject'    => is_array( $subject ) ? implode( ', ', $subject ) : $subject,
				'valid_from' => isset( $cert['validFrom_time_t'] ) ? gmdate( 'c', (int) $cert['validFrom_time_t'] ) : null,
				'valid_to'   => $valid_to > 0 ? gmdate( 'c', $valid_to ) : null,
				'days_left'  => $days_left,
				'trusted'    => (bool) $verified['ok'],
			)
		);

		$findings = array();
		$base_rec = array(
			'where'              => __( 'Hosting control panel or certificate provider', 'helix' ),
			'hosting_access'     => true,
			'developer_required' => false,
		);
		if ( null !== $days_left && $days_left < 0 ) {
			$findings[] = $this->finding( $check, 'critical', __( 'The SSL certificate has expired', 'helix' ) )
				->confidence( 'confirmed' )
				/* translators: %s: expiry date */
				->description( sprintf( __( 'The certificate presented for this host expired on %s. Browsers show a full-page security warning to every visitor.', 'helix' ), gmdate( 'Y-m-d', $valid_to ) ) )
				->evidence( array( 'valid_to' => gmdate( 'c', $valid_to ) ) )
				->source( 'server', 'tls' )
				->recommendation(
					$base_rec + array(
						'what'      => __( 'Expired TLS certificate.', 'helix' ),
						'why'       => __( 'Visitors cannot reach the site without bypassing a security warning; API clients refuse to connect.', 'helix' ),
						'impact'    => __( 'The whole site, logins, payments and integrations.', 'helix' ),
						'how'       => __( 'Renew or reissue the certificate now and enable automatic renewal.', 'helix' ),
						'current'   => gmdate( 'Y-m-d', $valid_to ),
						'suggested' => __( 'A valid certificate with auto-renewal', 'helix' ),
						'priority'  => 'critical',
					)
				)
				->fingerprint_parts( array( 'security', 'ssl_certificate', 'expired' ) );
		} elseif ( null !== $days_left && $days_left < 30 ) {
			$severity   = $days_left < 14 ? 'high' : 'medium';
			$findings[] = $this->finding( $check, $severity, __( 'The SSL certificate expires soon', 'helix' ) )
				->confidence( 'confirmed' )
				/* translators: 1: days, 2: date */
				->description( sprintf( __( 'The certificate expires in %1$d days (%2$s). If automatic renewal is not working, visitors will see a security warning.', 'helix' ), $days_left, gmdate( 'Y-m-d', $valid_to ) ) )
				->evidence(
					array(
						'valid_to'  => gmdate( 'c', $valid_to ),
						'days_left' => $days_left,
					)
				)
				->source( 'server', 'tls' )
				->recommendation(
					$base_rec + array(
						'what'      => __( 'Certificate close to expiry.', 'helix' ),
						'why'       => __( 'An expired certificate blocks visitors with a browser warning.', 'helix' ),
						'impact'    => __( 'The whole site once it expires.', 'helix' ),
						'how'       => __( 'Confirm that automatic renewal is configured (Let\'s Encrypt renews 30 days before expiry), or renew it manually.', 'helix' ),
						/* translators: %d: days */
						'current'   => sprintf( __( '%d days left', 'helix' ), $days_left ),
						'suggested' => __( 'Renewed certificate', 'helix' ),
						'priority'  => $severity,
					)
				)
				->fingerprint_parts( array( 'security', 'ssl_certificate', 'expiring' ) );
		}
		if ( ! $verified['ok'] && ( null === $days_left || $days_left >= 0 ) ) {
			$findings[] = $this->finding( $check, 'high', __( 'The SSL certificate is not trusted for this host name', 'helix' ) )
				->confidence( 'likely' )
				->description( __( 'The certificate could be read, but verification against the trusted certificate authorities (and the host name) failed. It may be self-signed, issued for another name, or missing an intermediate certificate.', 'helix' ) )
				->evidence( array( 'verification_error' => ExposureProbe::short_error( $verified['error'] ) ) )
				->source( 'server', 'tls' )
				->recommendation(
					$base_rec + array(
						'what'      => __( 'Certificate verification failed.', 'helix' ),
						'why'       => __( 'Browsers and API clients may refuse the connection or show a warning.', 'helix' ),
						'impact'    => __( 'Visitors, loopback requests, REST integrations and payment callbacks.', 'helix' ),
						'how'       => __( 'Install a certificate issued for this exact host name by a public authority, including the full intermediate chain. Confirm with an external SSL test.', 'helix' ),
						'current'   => __( 'Not trusted', 'helix' ),
						'suggested' => __( 'Trusted certificate with full chain', 'helix' ),
						'priority'  => 'high',
					)
				)
				->fingerprint_parts( array( 'security', 'ssl_certificate', 'untrusted' ) );
		}
		foreach ( $findings as $finding ) {
			$result->finding( $finding );
		}
		if ( empty( $findings ) ) {
			/* translators: %d: days */
			return $result->status( 'pass' )->message( null !== $days_left ? sprintf( __( 'The certificate is trusted and valid for %d more days.', 'helix' ), $days_left ) : __( 'The certificate is trusted.', 'helix' ) );
		}
		return $result->status( $this->status_for( $findings ) )->message( $findings[0]->get_title() . '.' );
	}

	/**
	 * Open a TLS connection and read the peer certificate.
	 *
	 * @param string $host   Host.
	 * @param int    $port   Port.
	 * @param bool   $verify Verify peer and name.
	 * @return array{ok:bool,cert:array,error:string}
	 */
	private function read_certificate( $host, $port, $verify ) {
		$ssl    = array(
			'capture_peer_cert' => true,
			'verify_peer'       => (bool) $verify,
			'verify_peer_name'  => (bool) $verify,
			'allow_self_signed' => ! $verify,
			'SNI_enabled'       => true,
			'peer_name'         => $host,
		);
		$bundle = ABSPATH . WPINC . '/certificates/ca-bundle.crt';
		if ( $verify && is_readable( $bundle ) ) {
			$ssl['cafile'] = $bundle;
		}
		$context = stream_context_create( array( 'ssl' => $ssl ) );
		$errno   = 0;
		$errstr  = '';
		$client  = @stream_socket_client( 'ssl://' . $host . ':' . (int) $port, $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $context ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $client ) {
			$last = error_get_last();
			return array(
				'ok'    => false,
				'cert'  => array(),
				'error' => '' !== $errstr ? $errstr : ( isset( $last['message'] ) ? (string) $last['message'] : 'connect failed' ),
			);
		}
		$params = stream_context_get_params( $client );
		fclose( $client ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$cert = isset( $params['options']['ssl']['peer_certificate'] ) ? openssl_x509_parse( $params['options']['ssl']['peer_certificate'] ) : false;
		return array(
			'ok'    => is_array( $cert ),
			'cert'  => is_array( $cert ) ? $cert : array(),
			'error' => is_array( $cert ) ? '' : 'no certificate',
		);
	}

	/**
	 * Errors displayed to visitors.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_debug_display( $check ) {
		$result     = $this->result( $check );
		$wp_debug   = defined( 'WP_DEBUG' ) && WP_DEBUG;
		$wp_display = defined( 'WP_DEBUG_DISPLAY' ) ? WP_DEBUG_DISPLAY : true;
		$all        = function_exists( 'ini_get_all' ) ? @ini_get_all( null, true ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$ini_master = isset( $all['display_errors']['global_value'] ) ? (string) $all['display_errors']['global_value'] : (string) ini_get( 'display_errors' );
		$ini_on     = in_array( strtolower( trim( $ini_master ) ), array( '1', 'on', 'true', 'yes', 'stdout' ), true );

		if ( $wp_debug && $wp_display ) {
			$effective = true;
			$source    = 'WP_DEBUG_DISPLAY';
		} elseif ( $wp_debug && null !== $wp_display ) {
			$effective = false;
			$source    = 'WP_DEBUG_DISPLAY';
		} else {
			$effective = $ini_on;
			$source    = 'php.ini display_errors';
		}
		$result->data(
			array(
				'wp_debug'             => $wp_debug,
				'wp_debug_display'     => null === $wp_display ? null : (bool) $wp_display,
				'php_display_errors'   => $ini_master,
				'errors_shown_on_page' => $effective,
				'controlled_by'        => $source,
			)
		)->limitation( __( 'Per-directory overrides (.htaccess php_flag or .user.ini) are not visible to PHP code and may change this value for front-end requests.', 'helix' ) );

		if ( ! $effective ) {
			return $result->status( 'pass' )->message( __( 'PHP errors are not displayed to visitors.', 'helix' ) );
		}
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, __( 'PHP errors and notices are displayed on the page, which is normal while developing.', 'helix' ) );
		}

		$severity = $wp_debug ? 'high' : 'medium';
		$finding  = $this->finding( $check, $severity, $wp_debug ? __( 'Debug messages are displayed to visitors', 'helix' ) : __( 'PHP is configured to display errors to visitors', 'helix' ) )
			->confidence( $wp_debug ? 'confirmed' : 'likely' )
			->description( __( 'When a warning or error happens, PHP prints it into the page. Messages reveal server paths, plugin names and sometimes query details, and they break layouts and JSON responses.', 'helix' ) )
			->evidence(
				array(
					'wp_debug'           => $wp_debug,
					'wp_debug_display'   => null === $wp_display ? null : (bool) $wp_display,
					'php_display_errors' => $ini_master,
				)
			)
			->source( 'config', $wp_debug ? 'WP_DEBUG_DISPLAY' : 'display_errors' )
			->recommendation(
				array(
					'what'               => __( 'Errors are printed to the page on a public site.', 'helix' ),
					'why'                => __( 'Error output discloses internal details useful to attackers and can break pages, AJAX and REST responses.', 'helix' ),
					'impact'             => __( 'Any page where a PHP notice, warning or error occurs.', 'helix' ),
					'how'                => $wp_debug
						? __( 'In wp-config.php set define( \'WP_DEBUG_DISPLAY\', false ); and, if you need logs, define( \'WP_DEBUG_LOG\', true ); — or switch WP_DEBUG off on production.', 'helix' )
						: __( 'Set display_errors = Off in php.ini (or ask the host). Keep log_errors = On so errors still reach the log.', 'helix' ),
					'current'            => $wp_debug ? 'WP_DEBUG_DISPLAY = true' : 'display_errors = ' . $ini_master,
					'suggested'          => $wp_debug ? 'WP_DEBUG_DISPLAY = false' : 'display_errors = Off',
					'where'              => $wp_debug ? 'wp-config.php' : 'php.ini / hosting control panel',
					'hosting_access'     => ! $wp_debug,
					'developer_required' => false,
					'priority'           => $severity,
				)
			)
			->fingerprint_parts( array( 'security', 'debug_display' ) );
		return $result->status( $wp_debug ? 'fail' : 'warn' )->message( $finding->get_title() . '.' )->finding( $finding );
	}

	/**
	 * Built-in file editor.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_file_editor( $check ) {
		$result = $this->result( $check );
		$edit   = defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT;
		$mods   = defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS;
		$result->data(
			array(
				'disallow_file_edit' => $edit,
				'disallow_file_mods' => $mods,
				'editor_enabled'     => ! $edit && ! $mods,
			)
		);
		if ( $edit || $mods ) {
			return $result->status( 'pass' )->message( __( 'The plugin and theme file editor is disabled.', 'helix' ) );
		}
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, __( 'The plugin and theme file editor is enabled.', 'helix' ) );
		}
		$finding = $this->finding( $check, 'low', __( 'The plugin and theme file editor is enabled', 'helix' ) )
			->confidence( 'confirmed' )
			->description( __( 'Administrators can edit PHP files from Appearance → Theme File Editor and Plugins → Plugin File Editor. If an administrator account is ever compromised, the attacker can run any code on the server in seconds.', 'helix' ) )
			->evidence( array( 'DISALLOW_FILE_EDIT' => false ) )
			->source( 'config', 'DISALLOW_FILE_EDIT' )
			->recommendation(
				array(
					'what'               => __( 'File editing from wp-admin is allowed.', 'helix' ),
					'why'                => __( 'It turns a stolen administrator session into full code execution, and a typo in the editor can take the site down.', 'helix' ),
					'impact'             => __( 'All plugin and theme PHP files.', 'helix' ),
					'how'                => __( 'Add define( \'DISALLOW_FILE_EDIT\', true ); to wp-config.php above the "That\'s all, stop editing!" line. Edit code through version control or SFTP instead.', 'helix' ),
					'current'            => __( 'not defined (editor on)', 'helix' ),
					'suggested'          => 'DISALLOW_FILE_EDIT = true',
					'where'              => 'wp-config.php',
					'hosting_access'     => true,
					'developer_required' => false,
					'priority'           => 'low',
				)
			)
			->fingerprint_parts( array( 'security', 'file_editor' ) );
		return $result->status( 'warn' )->message( __( 'The plugin and theme file editor is enabled.', 'helix' ) )->finding( $finding );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Exposure (loopback)
	 * ---------------------------------------------------------------------
	 */

	/**
	 * XML-RPC.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_xmlrpc( $check, ScanContext $ctx ) {
		$result = $this->result( $check );
		$url    = site_url( 'xmlrpc.php' );
		$body   = '<?xml version="1.0"?><methodCall><methodName>system.listMethods</methodName><params></params></methodCall>';
		$r      = ExposureProbe::fetch(
			$ctx,
			$url,
			array(
				'method'  => 'POST',
				'body'    => $body,
				'headers' => array( 'Content-Type' => 'text/xml' ),
			)
		);
		$probe  = ExposureProbe::summary( $this->url_path( $url ), $r );
		$result->data(
			array(
				'probe'                 => $probe,
				'xmlrpc_enabled_filter' => (bool) apply_filters( 'xmlrpc_enabled', true ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
			)
		);
		if ( ! $r['tested'] ) {
			return $result->status( 'skip' )->message( __( 'XML-RPC could not be tested.', 'helix' ) )->limitation( $this->loopback_failed_note( $r ) );
		}

		$is_response = 200 === $r['code'] && false !== strpos( $r['body'], '<methodResponse' );
		if ( ! $is_response ) {
			if ( in_array( $r['code'], array( 401, 403, 404, 405, 410, 444 ), true ) ) {
				/* translators: %d: HTTP status */
				return $result->status( 'pass' )->message( sprintf( __( 'XML-RPC is blocked (HTTP %d).', 'helix' ), $r['code'] ) );
			}
			if ( $r['code'] >= 500 ) {
				/* translators: %d: HTTP status */
				return $result->status( 'skip' )->message( sprintf( __( 'xmlrpc.php answered with a server error (HTTP %d), so XML-RPC could not be tested.', 'helix' ), $r['code'] ) );
			}
			/* translators: %d: HTTP status */
			return $result->status( 'info' )->message( sprintf( __( 'xmlrpc.php answered with HTTP %d but not with an XML-RPC response; it appears to be disabled or filtered.', 'helix' ), $r['code'] ) );
		}
		if ( false !== strpos( $r['body'], '<fault>' ) ) {
			return $result->status( 'pass' )->message( __( 'xmlrpc.php answers, but refused to list its methods (restricted).', 'helix' ) );
		}

		$methods   = (int) substr_count( $r['body'], '<string>' );
		$multicall = false !== strpos( $r['body'], 'system.multicall' );
		$pingback  = false !== strpos( $r['body'], 'pingback.ping' );
		$result->data(
			array(
				'methods'   => $methods,
				'multicall' => $multicall,
				'pingback'  => $pingback,
			)
		);
		/* translators: %d: number of methods */
		$message = sprintf( __( 'XML-RPC is enabled and lists %d methods.', 'helix' ), $methods );
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, $message );
		}
		if ( \Helix\Helpers\Http::is_wpcom() ) {
			// WordPress.com needs XML-RPC for Jetpack and protects it at its edge: informational only.
			return $result->status( 'info' )->message(
				$message . ' ' . __( 'WordPress.com manages this and Jetpack needs XML-RPC to stay connected, so leave it enabled. Login abuse is filtered at the WordPress.com edge.', 'helix' )
			);
		}
		$jetpack = $this->plugin_active( 'jetpack/jetpack.php' ) || defined( 'JETPACK__VERSION' ) || class_exists( 'Jetpack', false );
		$finding = $this->finding( $check, 'low', __( 'XML-RPC is enabled and reachable', 'helix' ) )
			->confidence( 'confirmed' )
			->description( __( 'xmlrpc.php accepts requests from anyone. It is a common target for password-guessing (system.multicall lets one request try hundreds of passwords) and pingback abuse. It is only needed by the old mobile apps, Jetpack and a few remote publishing tools.', 'helix' ) )
			->evidence(
				array(
					'url'       => $this->url_path( $url ),
					'status'    => $r['code'],
					'methods'   => $methods,
					'multicall' => $multicall,
					'pingback'  => $pingback,
				)
			)
			->source( 'core', 'xmlrpc' )
			->recommendation(
				array(
					'what'               => __( 'XML-RPC is publicly available.', 'helix' ),
					'why'                => __( 'It allows amplified brute-force login attempts and pingback requests that bypass most login limits.', 'helix' ),
					'impact'             => __( 'Administrator accounts and server resources.', 'helix' ),
					'how'                => $jetpack
						? __( 'Jetpack is active and uses XML-RPC, so do not block it completely. Enable Jetpack\'s brute force protection or restrict xmlrpc.php to Jetpack\'s IP ranges.', 'helix' )
						: __( 'If nothing on the site uses XML-RPC, block xmlrpc.php at the server (e.g. Apache "<Files xmlrpc.php> Require all denied </Files>" or an nginx location rule), or add the filter add_filter( \'xmlrpc_enabled\', \'__return_false\' ); in a small plugin.', 'helix' ),
					'current'            => __( 'Enabled', 'helix' ),
					'suggested'          => __( 'Blocked, or limited to the services that need it', 'helix' ),
					'where'              => __( 'Web server configuration or a security plugin', 'helix' ),
					'hosting_access'     => true,
					'developer_required' => false,
					'priority'           => 'low',
				)
			)
			->fingerprint_parts( array( 'security', 'xmlrpc', 'enabled' ) );
		return $result->status( 'warn' )->message( $message )->finding( $finding );
	}

	/**
	 * REST API users endpoint.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_rest_users( $check, ScanContext $ctx ) {
		$result = $this->result( $check );
		$url    = rest_url( 'wp/v2/users' );
		$r      = ExposureProbe::fetch(
			$ctx,
			$url,
			array(
				'get_only'    => true,
				'redirection' => 2,
			)
		);
		$result->data( array( 'probe' => ExposureProbe::summary( $this->url_path( $url ), $r ) ) );
		if ( ! $r['tested'] ) {
			return $result->status( 'skip' )->message( __( 'The REST users endpoint could not be tested.', 'helix' ) )->limitation( $this->loopback_failed_note( $r ) );
		}
		$json = json_decode( $r['body'], true );
		if ( $r['code'] >= 500 ) {
			return $result->status( 'skip' )
				/* translators: %d: HTTP status */
				->message( sprintf( __( 'The REST API answered with a server error (HTTP %d), so user enumeration could not be tested.', 'helix' ), $r['code'] ) )
				->limitation( __( 'A server error on the REST API usually comes from a PHP error in a plugin or theme; see the Errors & logs category.', 'helix' ) );
		}
		if ( 200 !== $r['code'] || ! is_array( $json ) ) {
			$code = is_array( $json ) && isset( $json['code'] ) ? (string) $json['code'] : '';
			if ( in_array( $r['code'], array( 401, 403, 404, 410 ), true ) ) {
				if ( '' !== $code ) {
					/* translators: 1: HTTP status, 2: error code */
					return $result->status( 'pass' )->message( sprintf( __( 'The users endpoint is not public (HTTP %1$d, %2$s).', 'helix' ), $r['code'], $code ) );
				}
				/* translators: %d: HTTP status */
				return $result->status( 'pass' )->message( sprintf( __( 'The users endpoint is not public (HTTP %d).', 'helix' ), $r['code'] ) );
			}
			/* translators: %d: HTTP status */
			return $result->status( 'info' )->message( sprintf( __( 'The users endpoint answered with HTTP %d and no user list.', 'helix' ), $r['code'] ) );
		}
		$listed      = 0;
		$login_match = 0;
		$admin_login = false;
		foreach ( $json as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['slug'] ) ) {
				continue;
			}
			++$listed;
			$user = get_user_by( 'slug', (string) $item['slug'] );
			if ( $user && 0 === strcasecmp( (string) $user->user_login, (string) $item['slug'] ) ) {
				++$login_match;
				if ( user_can( $user, 'manage_options' ) ) {
					$admin_login = true;
				}
			}
		}
		$result->data(
			array(
				'users_listed'         => $listed,
				'slugs_equal_to_login' => $login_match,
				'admin_login_exposed'  => $admin_login,
			)
		);
		if ( 0 === $listed ) {
			return $result->status( 'pass' )->message( __( 'The users endpoint answers but lists no users to anonymous visitors.', 'helix' ) );
		}
		/* translators: %d: number of users */
		$message = sprintf( _n( 'The REST API lists %d user to anonymous visitors.', 'The REST API lists %d users to anonymous visitors.', $listed, 'helix' ), $listed );
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, $message );
		}
		$severity = $admin_login ? 'medium' : 'low';
		$finding  = $this->finding( $check, $severity, __( 'The REST API lists user accounts to anonymous visitors', 'helix' ) )
			->confidence( 'confirmed' )
			->description( __( 'GET /wp/v2/users returns the authors of published content with their user slugs. When a slug equals the login name, attackers get half of the credentials needed for password guessing.', 'helix' ) )
			->evidence(
				array(
					'url'                  => $this->url_path( $url ),
					'users_listed'         => $listed,
					'slugs_equal_to_login' => $login_match,
					'admin_login_exposed'  => $admin_login,
				)
			)
			->source( 'core', 'rest-api' )
			->recommendation(
				array(
					'what'               => __( 'User slugs are listed by the REST API without authentication.', 'helix' ),
					'why'                => __( 'It makes user enumeration trivial; combined with weak passwords it eases account takeover.', 'helix' ),
					'impact'             => __( 'Accounts that have published content, including administrators.', 'helix' ),
					'how'                => __( 'Use strong passwords and two-factor authentication. Optionally restrict the users endpoint to logged-in users with a security plugin or a rest_endpoints filter, and make sure author slugs (nicename) differ from login names.', 'helix' ),
					/* translators: %d: number of users */
					'current'            => sprintf( __( '%d users listed', 'helix' ), $listed ),
					'suggested'          => __( 'Endpoint restricted to authenticated users', 'helix' ),
					'where'              => __( 'Security plugin or a small custom plugin', 'helix' ),
					'hosting_access'     => false,
					'developer_required' => true,
					'priority'           => $severity,
				)
			)
			->fingerprint_parts( array( 'security', 'rest_users', 'exposed' ) );
		return $result->status( 'warn' )->message( $message )->finding( $finding );
	}

	/**
	 * Author archive enumeration (?author=N).
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_author_enumeration( $check, ScanContext $ctx ) {
		global $wpdb;
		$result = $this->result( $check );
		$min_id = (int) $wpdb->get_var( "SELECT MIN(ID) FROM {$wpdb->users}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$min_id = $min_id > 0 ? $min_id : 1;
		$url    = add_query_arg( 'author', $min_id, home_url( '/' ) );
		$r      = ExposureProbe::fetch( $ctx, $url, array( 'get_only' => true ) );
		$result->data(
			array(
				'probe'     => ExposureProbe::summary( $this->url_path( $url ), $r ),
				'tested_id' => $min_id,
			)
		);
		if ( ! $r['tested'] ) {
			return $result->status( 'skip' )->message( __( 'Author enumeration could not be tested.', 'helix' ) )->limitation( $this->loopback_failed_note( $r ) );
		}
		if ( $r['code'] >= 500 ) {
			/* translators: %d: HTTP status */
			return $result->status( 'skip' )->message( sprintf( __( 'The home page answered with a server error (HTTP %d), so author enumeration could not be tested.', 'helix' ), $r['code'] ) );
		}
		$slug = '';
		if ( $r['code'] >= 300 && $r['code'] < 400 && preg_match( '#/author/([^/?\#]+)#i', $r['location'], $m ) ) {
			$slug = rawurldecode( $m[1] );
		} elseif ( 200 === $r['code'] && preg_match( '#<body[^>]*class=["\'][^"\']*\bauthor-([a-z0-9_.\-]+)#i', $r['body'], $m ) && ! ctype_digit( $m[1] ) ) {
			$slug = $m[1];
		}
		if ( '' === $slug ) {
			$where = '' !== $r['location'] ? $this->url_path( $r['location'] ) : '';
			/* translators: 1: HTTP status, 2: redirect target */
			return $result->status( 'pass' )->message( '' !== $where ? sprintf( __( '?author= does not reveal a user name (HTTP %1$d to %2$s).', 'helix' ), $r['code'], $where ) : sprintf( __( '?author= does not reveal a user name (HTTP %d).', 'helix' ), $r['code'] ) );
		}
		$user     = get_user_by( 'slug', $slug );
		$is_login = $user && 0 === strcasecmp( (string) $user->user_login, $slug );
		$is_admin = $user && user_can( $user, 'manage_options' );
		$result->data(
			array(
				'slug_revealed' => true,
				'slug_is_login' => $is_login,
				'user_is_admin' => $is_admin,
			)
		);
		$message = __( 'Requesting ?author=ID reveals the user\'s author slug.', 'helix' );
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, $message );
		}
		$severity = ( $is_login && $is_admin ) ? 'medium' : 'low';
		$finding  = $this->finding( $check, $severity, __( 'Author archives reveal user names (?author= enumeration)', 'helix' ) )
			->confidence( 'confirmed' )
			->description( __( 'Requesting the home page with ?author=ID redirects to /author/<slug>/, so user slugs can be collected by counting IDs. When the slug equals the login name this exposes login names.', 'helix' ) )
			->evidence(
				array(
					'url'           => $this->url_path( $url ),
					'status'        => $r['code'],
					'slug_is_login' => $is_login,
					'user_is_admin' => $is_admin,
				)
			)
			->source( 'core', 'author-archives' )
			->recommendation(
				array(
					'what'               => __( 'User slugs can be enumerated through author archives.', 'helix' ),
					'why'                => __( 'Knowing login names makes password guessing easier.', 'helix' ),
					'impact'             => __( 'All accounts with an author archive.', 'helix' ),
					'how'                => __( 'Use strong passwords and two-factor authentication. Make the author slug (nicename) differ from the login name, and optionally block ?author= requests for anonymous visitors with a security plugin or a template_redirect rule.', 'helix' ),
					'current'            => __( 'Slug revealed', 'helix' ),
					'suggested'          => __( 'Slug differs from login, or ?author= blocked', 'helix' ),
					'where'              => __( 'Security plugin, server rule or user profile', 'helix' ),
					'hosting_access'     => false,
					'developer_required' => false,
					'priority'           => $severity,
				)
			)
			->fingerprint_parts( array( 'security', 'author_enumeration' ) );
		return $result->status( 'warn' )->message( $message )->finding( $finding );
	}

	/**
	 * Uploads directory listing.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_directory_listing( $check, ScanContext $ctx ) {
		$result  = $this->result( $check );
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['baseurl'] ) || empty( $uploads['basedir'] ) || ! is_dir( $uploads['basedir'] ) ) {
			return $result->status( 'na' )->message( __( 'The uploads directory does not exist.', 'helix' ) );
		}
		$urls = array( trailingslashit( $uploads['baseurl'] ) );
		// The newest year folder, where most files live.
		$years = array();
		foreach ( (array) @scandir( $uploads['basedir'] ) as $item ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( preg_match( '/^(19|20)\d{2}$/', (string) $item ) && is_dir( $uploads['basedir'] . '/' . $item ) ) {
				$years[] = (string) $item;
			}
		}
		if ( $years ) {
			rsort( $years );
			$urls[] = trailingslashit( $uploads['baseurl'] ) . $years[0] . '/';
		}

		$probes  = array();
		$exposed = array();
		$tested  = 0;
		foreach ( $urls as $url ) {
			$r        = ExposureProbe::fetch( $ctx, $url );
			$probes[] = ExposureProbe::summary( $this->url_path( $url ), $r );
			if ( ! $r['tested'] ) {
				continue;
			}
			++$tested;
			if ( ExposureProbe::has_content( $r['code'] ) && preg_match( '#<title>\s*Index of\b|<h1>\s*Index of\b|\[To Parent Directory\]|<title>\s*Directory listing for#i', $r['body'] ) ) {
				$exposed[] = $this->url_path( $url );
			}
		}
		$result->data(
			array(
				'probes'  => $probes,
				'exposed' => $exposed,
			)
		);
		if ( 0 === $tested ) {
			return $result->status( 'skip' )->message( __( 'Directory listing could not be tested.', 'helix' ) )->limitation( __( 'The site could not request its uploads folder (loopback request failed).', 'helix' ) );
		}
		if ( empty( $exposed ) ) {
			return $result->status( 'pass' )->message( __( 'The uploads folder does not show a directory listing.', 'helix' ) );
		}
		$message = __( 'The web server shows a file listing for the uploads folder.', 'helix' );
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, $message );
		}
		$finding = $this->finding( $check, 'medium', __( 'Directory listing is enabled for the uploads folder', 'helix' ) )
			->confidence( 'confirmed' )
			->description( __( 'Anyone can browse every uploaded file, including files that were never linked publicly (form uploads, exports, backups, private documents).', 'helix' ) )
			->evidence( array( 'listed_urls' => $exposed ) )
			->source( 'server', 'directory-listing' )
			->recommendation(
				array(
					'what'               => __( 'The server returns "Index of" pages for upload folders.', 'helix' ),
					'why'                => __( 'It exposes the full list of uploaded files to search engines and attackers.', 'helix' ),
					'impact'             => __( 'All files in wp-content/uploads.', 'helix' ),
					'how'                => __( 'Disable indexes on the server: Apache "Options -Indexes" in .htaccess or the vhost, nginx "autoindex off;". An empty index.php in each folder is a fallback.', 'helix' ),
					'current'            => __( 'Listing on', 'helix' ),
					'suggested'          => __( 'Listing off', 'helix' ),
					'where'              => __( 'Web server configuration (.htaccess / nginx site config)', 'helix' ),
					'hosting_access'     => true,
					'developer_required' => false,
					'priority'           => 'medium',
				)
			)
			->fingerprint_parts( array( 'security', 'directory_listing', 'uploads' ) );
		return $result->status( 'warn' )->message( $message )->finding( $finding );
	}

	/**
	 * Security headers of the home page.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_security_headers( $check, ScanContext $ctx ) {
		$result = $this->result( $check );
		$url    = home_url( '/' );
		$r      = $ctx->http()->loopback_request(
			$url,
			array(
				'method'      => 'HEAD',
				'timeout'     => ExposureProbe::TIMEOUT,
				'redirection' => 3,
			)
		);
		if ( 0 === (int) $r['code'] || in_array( (int) $r['code'], array( 405, 501 ), true ) ) {
			$r = $ctx->http()->loopback_request( $url );
		}
		if ( 0 === (int) $r['code'] ) {
			$fail = array(
				'error' => $r['error'],
			);
			return $result->status( 'skip' )->message( __( 'The home page could not be requested, so headers were not checked.', 'helix' ) )->limitation( $this->loopback_failed_note( $fail ) );
		}
		$h     = $r['headers'];
		$https = 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$csp   = isset( $h['content-security-policy'] ) ? (string) $h['content-security-policy'] : '';
		$get   = static function ( $name ) use ( $h ) {
			return isset( $h[ $name ] ) ? substr( (string) $h[ $name ], 0, 200 ) : '';
		};

		$rows   = array();
		$issues = array();

		// HSTS.
		$hsts = $get( 'strict-transport-security' );
		if ( ! $https ) {
			$rows[] = array( 'Strict-Transport-Security', $hsts, 'na' );
		} elseif ( '' === $hsts ) {
			$rows[]   = array( 'Strict-Transport-Security', '', 'missing' );
			$issues[] = array( 'hsts', 'low', __( 'Strict-Transport-Security (HSTS) header is missing', 'helix' ), __( 'Browsers may still try plain HTTP first, which allows downgrade attacks on public Wi-Fi.', 'helix' ), 'Strict-Transport-Security: max-age=31536000' );
		} else {
			$max_age = preg_match( '/max-age\s*=\s*"?(\d+)/i', $hsts, $m ) ? (int) $m[1] : 0;
			$weak    = $max_age < 15552000;
			$rows[]  = array( 'Strict-Transport-Security', $hsts, $weak ? 'weak' : 'ok' );
			if ( $weak ) {
				$issues[] = array( 'hsts_short', 'info', __( 'HSTS max-age is shorter than six months', 'helix' ), __( 'A short max-age gives less protection between visits.', 'helix' ), 'max-age=31536000' );
			}
		}

		// X-Content-Type-Options.
		$xcto   = $get( 'x-content-type-options' );
		$ok     = false !== stripos( $xcto, 'nosniff' );
		$rows[] = array( 'X-Content-Type-Options', $xcto, $ok ? 'ok' : 'missing' );
		if ( ! $ok ) {
			$issues[] = array( 'nosniff', 'low', __( 'X-Content-Type-Options: nosniff header is missing', 'helix' ), __( 'Browsers may guess ("sniff") content types, which can turn an uploaded file into executable script.', 'helix' ), 'X-Content-Type-Options: nosniff' );
		}

		// Framing.
		$xfo       = $get( 'x-frame-options' );
		$frame_csp = false !== stripos( $csp, 'frame-ancestors' );
		$frame_ok  = '' !== $xfo || $frame_csp;
		$rows[]    = array( 'X-Frame-Options', $xfo, '' !== $xfo ? 'ok' : ( $frame_csp ? 'ok' : 'missing' ) );
		if ( ! $frame_ok ) {
			$issues[] = array( 'framing', 'low', __( 'No clickjacking protection header (X-Frame-Options or CSP frame-ancestors)', 'helix' ), __( 'Other sites can embed your pages in an invisible frame and trick visitors into clicking buttons (clickjacking). WordPress protects wp-admin and the login page itself; this concerns front-end pages.', 'helix' ), 'X-Frame-Options: SAMEORIGIN' );
		}

		// CSP.
		$rows[] = array( 'Content-Security-Policy', substr( $csp, 0, 200 ), '' !== $csp ? 'ok' : 'missing' );
		if ( '' === $csp ) {
			$issues[] = array( 'csp', 'info', __( 'Content-Security-Policy header is not set', 'helix' ), __( 'A CSP limits where scripts may load from and reduces the impact of cross-site scripting. It is defence in depth and needs careful testing with your plugins.', 'helix' ), "Content-Security-Policy: frame-ancestors 'self'; upgrade-insecure-requests" );
		}

		// Referrer-Policy.
		$ref    = $get( 'referrer-policy' );
		$rows[] = array( 'Referrer-Policy', $ref, '' !== $ref ? 'ok' : 'missing' );
		if ( '' === $ref ) {
			$issues[] = array( 'referrer', 'info', __( 'Referrer-Policy header is not set', 'helix' ), __( 'Modern browsers default to strict-origin-when-cross-origin, so the practical impact is small; setting it explicitly keeps full URLs from leaking to other sites in older browsers.', 'helix' ), 'Referrer-Policy: strict-origin-when-cross-origin' );
		}

		// Permissions-Policy.
		$pp     = $get( 'permissions-policy' );
		$rows[] = array( 'Permissions-Policy', $pp, '' !== $pp ? 'ok' : 'missing' );
		if ( '' === $pp ) {
			$issues[] = array( 'permissions', 'info', __( 'Permissions-Policy header is not set', 'helix' ), __( 'It lets you switch off browser features the site does not use (camera, microphone, geolocation) for embedded third-party content.', 'helix' ), 'Permissions-Policy: camera=(), microphone=(), geolocation=()' );
		}

		// Version disclosure.
		$server  = $get( 'server' );
		$powered = $get( 'x-powered-by' );
		$leaks   = array();
		if ( '' !== $powered && preg_match( '/\d+\.\d+/', $powered ) ) {
			$leaks['X-Powered-By'] = $powered;
		}
		if ( '' !== $server && preg_match( '/\d+\.\d+/', $server ) ) {
			$leaks['Server'] = $server;
		}
		$rows[] = array( 'Server / X-Powered-By', trim( $server . ' | ' . $powered, ' |' ), $leaks ? 'weak' : 'ok' );
		if ( $leaks ) {
			$issues[] = array( 'version_disclosure', 'info', __( 'Server software versions are disclosed in response headers', 'helix' ), __( 'Exact PHP and web server versions help attackers pick known exploits for outdated software.', 'helix' ), __( 'Remove X-Powered-By (expose_php = Off) and the Server version (ServerTokens Prod / server_tokens off)', 'helix' ) );
		}

		$table = array();
		foreach ( $rows as $row ) {
			$table[] = array(
				'header' => $row[0],
				'value'  => $row[1],
				'status' => $row[2],
			);
		}
		$result->data(
			array(
				'url'     => $this->url_path( $url ),
				'status'  => (int) $r['code'],
				'headers' => $table,
				'https'   => $https,
			)
		)->limitation( __( 'Headers are read from the home page only. Caches or CDNs in front of the site may add or remove headers for real visitors.', 'helix' ) );

		$missing_real = 0;
		foreach ( $issues as $issue ) {
			if ( 'info' !== $issue[1] ) {
				++$missing_real;
			}
		}
		if ( empty( $issues ) ) {
			return $result->status( 'pass' )->message( __( 'All recommended security headers are present.', 'helix' ) );
		}
		/* translators: %d: number of items */
		$message = sprintf( _n( '%d security header recommendation.', '%d security header recommendations.', count( $issues ), 'helix' ), count( $issues ) );
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, $message );
		}
		foreach ( $issues as $issue ) {
			list( $key, $severity, $title, $why, $suggested ) = $issue;
			$result->finding(
				$this->finding( $check, $severity, $title )
					->confidence( 'confirmed' )
					->description( $why )
					->evidence(
						array(
							'url'    => $this->url_path( $url ),
							'header' => $key,
						)
					)
					->source( 'server', 'headers' )
					->recommendation(
						array(
							'what'               => $title . '.',
							'why'                => $why,
							'impact'             => __( 'Visitors\' browsers on front-end pages.', 'helix' ),
							'how'                => __( 'Add the header in the web server configuration (Apache: Header always set …; nginx: add_header … always;), in your CDN, or with a security/headers plugin. Test the site afterwards.', 'helix' ),
							'current'            => __( 'Not set', 'helix' ),
							'suggested'          => $suggested,
							'where'              => __( 'Web server, CDN or security plugin', 'helix' ),
							'hosting_access'     => true,
							'developer_required' => false,
							'priority'           => $severity,
						)
					)
					->fingerprint_parts( array( 'security', 'security_headers', $key ) )
			);
		}
		return $result->status( $missing_real > 0 ? 'warn' : 'info' )->message( $message );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Accounts and authentication
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Application passwords.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_application_passwords( $check ) {
		global $wpdb;
		$result    = $this->result( $check );
		$supported = function_exists( 'wp_is_application_passwords_supported' ) ? wp_is_application_passwords_supported() : false;
		$available = function_exists( 'wp_is_application_passwords_available' ) ? wp_is_application_passwords_available() : false;
		$cap_key   = $wpdb->get_blog_prefix() . 'capabilities';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$users = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value NOT IN ('', 'a:0:{}')", '_application_passwords' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$admins = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT a.user_id) FROM {$wpdb->usermeta} a INNER JOIN {$wpdb->usermeta} c ON c.user_id = a.user_id AND c.meta_key = %s AND c.meta_value LIKE %s WHERE a.meta_key = %s AND a.meta_value NOT IN ('', 'a:0:{}')", $cap_key, '%' . $wpdb->esc_like( '"administrator"' ) . '%', '_application_passwords' ) );
		$result->data(
			array(
				'app_pw_supported' => (bool) $supported,
				'app_pw_available' => (bool) $available,
				'app_pw_users'     => $users,
				'app_pw_admins'    => $admins,
			)
		);
		if ( ! $available ) {
			$message = $supported
				? __( 'Application passwords are switched off on this site.', 'helix' )
				: __( 'Application passwords are not available (they require HTTPS or a local environment type).', 'helix' );
			return $result->status( 'pass' )->message( $message );
		}
		/* translators: 1: users, 2: administrators */
		$message = sprintf( __( 'Application passwords are available. %1$d users have at least one (%2$d administrators).', 'helix' ), $users, $admins );
		$result->message( $message . ' ' . __( 'Review them under Users → Profile → Application Passwords and revoke unused ones.', 'helix' ) );
		return $result->status( 'info' );
	}

	/**
	 * Registration and default role.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_registration( $check ) {
		$result = $this->result( $check );
		if ( is_multisite() ) {
			$mode = (string) get_site_option( 'registration', 'none' );
			$open = in_array( $mode, array( 'user', 'all' ), true );
		} else {
			$mode = get_option( 'users_can_register' ) ? 'open' : 'closed';
			$open = (bool) get_option( 'users_can_register' );
		}
		$role  = (string) get_option( 'default_role', 'subscriber' );
		$power = $this->role_power( $role );
		$result->data(
			array(
				'registration'      => $mode,
				'open'              => $open,
				'default_role'      => $role,
				'role_exists'       => $power['exists'],
				'role_capabilities' => array_slice( $power['caps'], 0, 40 ),
			)
		);
		if ( ! $open ) {
			$msg = __( 'Anyone-can-register is off.', 'helix' );
			if ( $power['elevated'] ) {
				/* translators: %s: role */
				$msg .= ' ' . sprintf( __( 'Note: the default role "%s" has more than read access; keep registration closed or change it to Subscriber before opening it.', 'helix' ), $role );
			}
			return $result->status( 'pass' )->message( $msg );
		}
		if ( ! $power['elevated'] ) {
			/* translators: %s: role */
			return $result->status( 'info' )->message( sprintf( __( 'Registration is open; new users get the low-privilege role "%s". Expect spam sign-ups unless a CAPTCHA or approval step is used.', 'helix' ), $role ) );
		}
		$severity = $power['admin_like'] ? 'critical' : 'high';
		$finding  = $this->finding( $check, $severity, __( 'Open registration gives new users an elevated role', 'helix' ) )
			->confidence( 'confirmed' )
			/* translators: %s: role */
			->description( sprintf( __( 'Anyone can create an account and immediately receives the role "%s", which can do more than read. This is a common way for attackers to gain editing or administrative access.', 'helix' ), $role ) )
			->evidence(
				array(
					'registration' => $mode,
					'default_role' => $role,
					'capabilities' => array_slice( $power['caps'], 0, 20 ),
				)
			)
			->source( 'config', 'default_role' )
			->recommendation(
				array(
					'what'               => __( 'Registration is open and the default role is not Subscriber.', 'helix' ),
					'why'                => __( 'Any visitor can register and get publishing or administrative capabilities.', 'helix' ),
					'impact'             => __( 'Site content, users and possibly the whole site.', 'helix' ),
					'how'                => __( 'Settings → General: set "New User Default Role" to Subscriber (or Customer for shops), or untick "Anyone can register". Then review users created since registration was opened.', 'helix' ),
					'current'            => $role,
					'suggested'          => 'subscriber',
					'where'              => __( 'Settings → General', 'helix' ),
					'hosting_access'     => false,
					'developer_required' => false,
					'priority'           => $severity,
				)
			)
			->fingerprint_parts( array( 'security', 'registration', 'elevated_default_role' ) );
		return $result->status( 'fail' )->message( $finding->get_title() . '.' )->finding( $finding );
	}

	/**
	 * Default "admin" username.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_admin_username( $check ) {
		$result = $this->result( $check );
		$user   = get_user_by( 'login', 'admin' );
		if ( ! $user ) {
			return $result->status( 'pass' )->message( __( 'No account uses the login name "admin".', 'helix' ) );
		}
		$is_admin = user_can( $user, 'manage_options' ) || ( is_multisite() && is_super_admin( $user->ID ) );
		$result->data(
			array(
				'user_id'  => (int) $user->ID,
				'is_admin' => $is_admin,
			)
		);
		if ( ! $is_admin ) {
			return $result->status( 'info' )->message( __( 'An account named "admin" exists but it is not an administrator.', 'helix' ) );
		}
		$message = __( 'An administrator account uses the login name "admin".', 'helix' );
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, $message );
		}
		$finding = $this->finding( $check, 'low', __( 'An administrator uses the login name "admin"', 'helix' ) )
			->confidence( 'confirmed' )
			->description( __( '"admin" is the first name every brute-force tool tries. With a known login name, only the password stands between an attacker and the site.', 'helix' ) )
			->evidence( array( 'user_id' => (int) $user->ID ) )
			->source( 'config', 'users' )
			->recommendation(
				array(
					'what'               => __( 'Predictable administrator login name.', 'helix' ),
					'why'                => __( 'It halves the work for password-guessing attacks.', 'helix' ),
					'impact'             => __( 'Full control of the site if the password is guessed.', 'helix' ),
					'how'                => __( 'Create a new administrator with a unique login and a strong password, log in with it, then delete the "admin" user and attribute its content to the new account. Enable two-factor authentication.', 'helix' ),
					'current'            => 'admin',
					'suggested'          => __( 'A unique, non-obvious login name', 'helix' ),
					'where'              => __( 'Users → Add New', 'helix' ),
					'hosting_access'     => false,
					'developer_required' => false,
					'priority'           => 'low',
				)
			)
			->fingerprint_parts( array( 'security', 'admin_username' ) );
		return $result->status( 'warn' )->message( $message )->finding( $finding );
	}

	/**
	 * Login protection detection.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_login_protection( $check ) {
		global $wp_filter;
		$result = $this->result( $check );
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$found = array();
		foreach ( $active as $file ) {
			$dir = strtok( (string) $file, '/' );
			if ( isset( self::LOGIN_PLUGINS[ $dir ] ) ) {
				if ( 'jetpack' === $dir && class_exists( '\Jetpack' ) && method_exists( '\Jetpack', 'is_module_active' ) ) {
					if ( ! \Jetpack::is_module_active( 'protect' ) && ! \Jetpack::is_module_active( 'brute-force' ) ) {
						continue;
					}
				}
				$found[] = self::LOGIN_PLUGINS[ $dir ];
			}
		}
		$mu_files = glob( trailingslashit( WPMU_PLUGIN_DIR ) . '*.php' );
		foreach ( is_array( $mu_files ) ? $mu_files : array() as $mu ) {
			$base = basename( $mu, '.php' );
			if ( isset( self::LOGIN_PLUGINS[ $base ] ) ) {
				$found[] = self::LOGIN_PLUGINS[ $base ];
			}
		}

		$custom = array();
		foreach ( array( 'authenticate', 'wp_login_failed', 'login_form_login' ) as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) || ! is_object( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( (array) $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( (array) $callbacks as $cb ) {
					$name = $this->callback_name( isset( $cb['function'] ) ? $cb['function'] : null );
					if ( '' === $name || in_array( $name, self::CORE_AUTH_CALLBACKS, true ) ) {
						continue;
					}
					if ( 0 === strpos( $name, 'Helix\\' ) ) {
						continue;
					}
					$custom[] = $hook . ': ' . $name;
				}
			}
		}
		/**
		 * Declare that login protection exists outside WordPress (WAF, fail2ban, CDN) or in custom code.
		 *
		 * @param bool $declared Whether protection is declared.
		 */
		$declared = (bool) apply_filters( 'helix_login_protection', false );
		$found    = array_values( array_unique( $found ) );
		$custom   = array_values( array_unique( $custom ) );
		$result->data(
			array(
				'plugins'      => $found,
				'custom_hooks' => array_slice( $custom, 0, 20 ),
				'declared'     => $declared,
			)
		)->limitation( __( 'Protection at the server, firewall or CDN level (fail2ban, a WAF, Cloudflare rules) is not visible to WordPress. Declare it with the helix_login_protection filter to silence this check.', 'helix' ) );

		if ( $found ) {
			/* translators: %s: plugin names */
			return $result->status( 'pass' )->message( sprintf( __( 'Login protection detected: %s.', 'helix' ), implode( ', ', $found ) ) );
		}
		if ( $declared ) {
			return $result->status( 'pass' )->message( __( 'Login protection is declared by the site (helix_login_protection filter).', 'helix' ) );
		}
		if ( $custom ) {
			/* translators: %d: number of callbacks */
			return $result->status( 'info' )->message( sprintf( __( 'No known login protection plugin, but %d custom login hooks are registered; they may limit login attempts. Verify manually.', 'helix' ), count( $custom ) ) );
		}
		$message = __( 'No login protection (attempt limiting or two-factor authentication) was detected.', 'helix' );
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, $message );
		}
		$finding = $this->finding( $check, 'low', __( 'No login protection detected', 'helix' ) )
			->confidence( 'possible' )
			->description( __( 'WordPress allows unlimited login attempts by default. No plugin that limits attempts or adds two-factor authentication was found. Protection may still exist at the server or CDN level.', 'helix' ) )
			->evidence( array( 'plugins_checked' => count( self::LOGIN_PLUGINS ) ) )
			->source( 'config', 'login' )
			->recommendation(
				array(
					'what'               => __( 'Login attempts appear to be unlimited.', 'helix' ),
					'why'                => __( 'Automated password guessing against wp-login.php and XML-RPC is constant on public WordPress sites.', 'helix' ),
					'impact'             => __( 'All accounts, especially administrators with weak or reused passwords.', 'helix' ),
					'how'                => __( 'Install a reputable login protection plugin (attempt limiting and/or two-factor authentication), or confirm that your host/CDN rate-limits wp-login.php and xmlrpc.php.', 'helix' ),
					'current'            => __( 'None detected', 'helix' ),
					'suggested'          => __( 'Attempt limiting and two-factor authentication for administrators', 'helix' ),
					'where'              => __( 'Plugins → Add New, or hosting/CDN security settings', 'helix' ),
					'hosting_access'     => false,
					'developer_required' => false,
					'priority'           => 'low',
				)
			)
			->fingerprint_parts( array( 'security', 'login_protection', 'none' ) );
		return $result->status( 'warn' )->message( $message )->finding( $finding );
	}

	/**
	 * Readable name of a callback.
	 *
	 * @param mixed $cb Callback.
	 * @return string
	 */
	private function callback_name( $cb ) {
		if ( is_string( $cb ) ) {
			return $cb;
		}
		if ( is_array( $cb ) && 2 === count( $cb ) ) {
			$class = is_object( $cb[0] ) ? get_class( $cb[0] ) : (string) $cb[0];
			return $class . '::' . (string) $cb[1];
		}
		if ( $cb instanceof \Closure ) {
			try {
				$ref = new \ReflectionFunction( $cb );
				return 'closure@' . Environment::relative_path( (string) $ref->getFileName() );
			} catch ( \ReflectionException $e ) {
				return 'closure';
			}
		}
		return is_object( $cb ) ? get_class( $cb ) : '';
	}

	/**
	 * Database prefix.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_db_prefix( $check ) {
		global $wpdb;
		$result = $this->result( $check );
		$prefix = (string) $wpdb->base_prefix;
		$result->data( array( 'prefix' => $prefix ) );
		if ( 'wp_' !== $prefix ) {
			return $result->status( 'pass' )->message( __( 'The database uses a custom table prefix.', 'helix' ) );
		}
		$message = __( 'The database uses the default table prefix "wp_". This is informational only; it is not a vulnerability.', 'helix' );
		if ( ! $this->is_public() ) {
			return $result->status( 'info' )->message( $message );
		}
		$finding = $this->finding( $check, 'info', __( 'Default database table prefix "wp_"', 'helix' ) )
			->confidence( 'informational' )
			->description( __( 'A custom prefix only slightly hinders automated SQL injection payloads that assume wp_ tables. It does not protect against a real SQL injection flaw.', 'helix' ) )
			->evidence( array( 'prefix' => $prefix ) )
			->source( 'database', 'prefix' )
			->recommendation(
				array(
					'what'               => __( 'Tables use the default "wp_" prefix.', 'helix' ),
					'why'                => __( 'Observation only. Keeping plugins updated matters far more.', 'helix' ),
					'impact'             => __( 'None on its own.', 'helix' ),
					'how'                => __( 'Do not rename tables on a live site just for this; it is risky and easy to break. Consider a custom prefix for new installations.', 'helix' ),
					'current'            => 'wp_',
					'suggested'          => __( 'A custom prefix on new installs', 'helix' ),
					'where'              => 'wp-config.php ($table_prefix)',
					'hosting_access'     => true,
					'developer_required' => true,
					'priority'           => 'info',
				)
			)
			->fingerprint_parts( array( 'security', 'db_prefix', 'wp_' ) );
		return $result->status( 'info' )->message( $message )->finding( $finding );
	}

	/**
	 * Administrator accounts.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_administrators( $check ) {
		$result = $this->result( $check );
		$query  = new \WP_User_Query(
			array(
				'role'        => 'administrator',
				'number'      => 200,
				'count_total' => true,
				'orderby'     => 'ID',
				'fields'      => array( 'ID', 'user_login', 'user_email', 'user_registered' ),
			)
		);
		$admins = (array) $query->get_results();
		$total  = (int) $query->get_total();
		$supers = is_multisite() ? (array) get_super_admins() : array();
		$list   = array();
		$recent = array();
		$week   = time() - 7 * DAY_IN_SECONDS;
		foreach ( $admins as $admin ) {
			$iso    = $this->iso_date( $admin->user_registered );
			$list[] = array(
				'id'         => (int) $admin->ID,
				'login'      => (string) $admin->user_login,
				'email'      => Redactor::mask_email( (string) $admin->user_email ),
				'registered' => $iso,
			);
			if ( null !== $iso && strtotime( $iso ) >= $week ) {
				$recent[] = $admin;
			}
		}
		$result->data(
			array(
				'administrators'      => $total,
				'super_admins'        => count( $supers ),
				'accounts'            => array_slice( $list, 0, 50 ),
				'created_last_7_days' => count( $recent ),
			)
		);
		/* translators: %d: number of administrators */
		$message = sprintf( _n( '%d administrator account.', '%d administrator accounts.', $total, 'helix' ), $total );
		if ( $recent ) {
			/* translators: %d: number of administrators */
			$message .= ' ' . sprintf( _n( '%d was created in the last 7 days.', '%d were created in the last 7 days.', count( $recent ), 'helix' ), count( $recent ) );
		}
		if ( $total <= 5 && empty( $recent ) ) {
			return $result->status( 'pass' )->message( $message );
		}
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, $message );
		}
		$findings = array();
		if ( $total > 5 ) {
			$severity   = $total > 10 ? 'medium' : 'low';
			$findings[] = $this->finding( $check, $severity, __( 'Many administrator accounts', 'helix' ) )
				->confidence( 'possible' )
				/* translators: %d: number of administrators */
				->description( sprintf( __( 'The site has %d administrators. Every administrator account is a full-control entry point; old or shared accounts are a frequent cause of compromises.', 'helix' ), $total ) )
				->evidence( array( 'administrators' => $total ) )
				->source( 'config', 'users' )
				->recommendation(
					array(
						'what'               => __( 'More administrators than most sites need.', 'helix' ),
						'why'                => __( 'Each account adds password and phishing risk.', 'helix' ),
						'impact'             => __( 'Full site control through any of these accounts.', 'helix' ),
						'how'                => __( 'Review Users → Administrator. Downgrade people who only manage content to Editor, and remove accounts of former staff or agencies.', 'helix' ),
						'current'            => (string) $total,
						'suggested'          => __( 'Only the people who manage plugins, users and settings', 'helix' ),
						'where'              => __( 'Users', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => $severity,
					)
				)
				->fingerprint_parts( array( 'security', 'administrators', 'many' ) );
		}
		foreach ( $recent as $admin ) {
			$findings[] = $this->finding( $check, 'medium', __( 'Administrator account created recently', 'helix' ) )
				->confidence( 'possible' )
				/* translators: 1: login, 2: date */
				->description( sprintf( __( 'The administrator "%1$s" was registered on %2$s. If nobody on your team created it, treat it as a sign of compromise.', 'helix' ), $admin->user_login, gmdate( 'Y-m-d H:i', strtotime( $admin->user_registered . ' UTC' ) ) . ' UTC' ) )
				->evidence(
					array(
						'user_id'    => (int) $admin->ID,
						'login'      => (string) $admin->user_login,
						'email'      => Redactor::mask_email( (string) $admin->user_email ),
						'registered' => $this->iso_date( $admin->user_registered ),
					)
				)
				->source( 'config', 'users' )
				->recommendation(
					array(
						'what'               => __( 'A new administrator appeared in the last 7 days.', 'helix' ),
						'why'                => __( 'Attackers commonly create a hidden administrator after exploiting a plugin.', 'helix' ),
						'impact'             => __( 'Full site control.', 'helix' ),
						'how'                => __( 'Confirm with your team who created the account. If unknown: remove it, change all administrator passwords, update every plugin and theme, and scan the files for malware.', 'helix' ),
						'current'            => (string) $admin->user_login,
						'suggested'          => __( 'Only known, approved administrators', 'helix' ),
						'where'              => __( 'Users', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
						'priority'           => 'medium',
					)
				)
				->fingerprint_parts( array( 'security', 'administrators', 'recent', (string) $admin->ID ) );
		}
		foreach ( $findings as $finding ) {
			$result->finding( $finding );
		}
		return $result->status( 'warn' )->message( $message );
	}

	/**
	 * Roles and direct user capabilities.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_privileges( $check ) {
		global $wpdb;
		$result  = $this->result( $check );
		$roles   = wp_roles()->roles;
		$risky   = array();
		$summary = array();
		foreach ( (array) $roles as $slug => $role ) {
			$caps  = isset( $role['capabilities'] ) ? (array) $role['capabilities'] : array();
			$power = array();
			foreach ( self::DANGEROUS_CAPS as $cap ) {
				if ( ! empty( $caps[ $cap ] ) ) {
					$power[] = $cap;
				}
			}
			$summary[] = array(
				'role'         => (string) $slug,
				'name'         => isset( $role['name'] ) ? translate_user_role( (string) $role['name'] ) : (string) $slug,
				'capabilities' => count( array_filter( $caps ) ),
				'admin_level'  => $power,
			);
			if ( 'administrator' !== $slug && $power ) {
				$risky[ $slug ] = $power;
			}
		}

		// Users with administrator-level capabilities granted directly (not through a role).
		$cap_key = $wpdb->get_blog_prefix() . 'capabilities';
		$likes   = array();
		$args    = array( $cap_key );
		foreach ( array( 'manage_options', 'edit_users', 'promote_users', 'install_plugins', 'edit_plugins', 'activate_plugins' ) as $cap ) {
			$likes[] = 'meta_value LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( '"' . $cap . '"' ) . '%';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $likes holds only "meta_value LIKE %s" placeholders.
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND (" . implode( ' OR ', $likes ) . ') LIMIT 100', $args ) );
		$direct = array();
		foreach ( (array) $rows as $row ) {
			$caps = maybe_unserialize( $row->meta_value );
			if ( ! is_array( $caps ) ) {
				continue;
			}
			$granted = array();
			foreach ( $caps as $cap => $grant ) {
				if ( $grant && ! isset( $roles[ $cap ] ) && in_array( $cap, self::DANGEROUS_CAPS, true ) ) {
					$granted[] = (string) $cap;
				}
			}
			if ( $granted ) {
				$direct[ (int) $row->user_id ] = $granted;
			}
		}
		$result->data(
			array(
				'roles'            => $summary,
				'risky_roles'      => array_keys( $risky ),
				'direct_cap_users' => count( $direct ),
			)
		);
		if ( empty( $risky ) && empty( $direct ) ) {
			return $result->status( 'pass' )->message( __( 'Only the Administrator role has administrator-level capabilities.', 'helix' ) );
		}
		foreach ( $risky as $slug => $caps ) {
			$name = isset( $roles[ $slug ]['name'] ) ? translate_user_role( (string) $roles[ $slug ]['name'] ) : $slug;
			$result->finding(
				$this->finding( $check, 'medium', __( 'A non-administrator role has administrator-level capabilities', 'helix' ) )
					->confidence( 'possible' )
					/* translators: 1: role name, 2: capabilities */
					->description( sprintf( __( 'The role "%1$s" can %2$s. Users with this role effectively control the site. Some plugins grant such capabilities on purpose (for example shop managers editing customers), so confirm it is intended.', 'helix' ), $name, implode( ', ', $caps ) ) )
					->evidence(
						array(
							'role'         => (string) $slug,
							'capabilities' => $caps,
						)
					)
					->source( 'config', 'roles' )
					->recommendation(
						array(
							'what'               => __( 'Elevated capabilities on a custom or modified role.', 'helix' ),
							'why'                => __( 'Capabilities like install_plugins or edit_users let a user take over the site.', 'helix' ),
							'impact'             => __( 'Everyone with this role.', 'helix' ),
							'how'                => __( 'Check which plugin added the capabilities. Remove the ones the role does not need with a role editor plugin or remove_cap(), and review who holds the role.', 'helix' ),
							'current'            => implode( ', ', $caps ),
							'suggested'          => __( 'Only the capabilities the role needs', 'helix' ),
							'where'              => __( 'Role editor plugin or custom code', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => true,
							'priority'           => 'medium',
						)
					)
					->fingerprint_parts( array( 'security', 'privileges', 'role', (string) $slug ) )
			);
		}
		foreach ( $direct as $user_id => $caps ) {
			$result->finding(
				$this->finding( $check, 'medium', __( 'A user has administrator-level capabilities granted directly', 'helix' ) )
					->confidence( 'possible' )
					/* translators: 1: user id, 2: capabilities */
					->description( sprintf( __( 'User #%1$d holds %2$s directly on the account, outside any role. Direct grants are easy to overlook in user reviews.', 'helix' ), $user_id, implode( ', ', $caps ) ) )
					->evidence(
						array(
							'user_id'      => $user_id,
							'capabilities' => $caps,
						)
					)
					->source( 'config', 'users' )
					->recommendation(
						array(
							'what'               => __( 'Capabilities assigned directly to a user.', 'helix' ),
							'why'                => __( 'It grants administrator powers without showing the Administrator role.', 'helix' ),
							'impact'             => __( 'Site settings, users and code.', 'helix' ),
							'how'                => __( 'Confirm the grant is intended; otherwise remove it with a role/capability editor plugin or WP_User::remove_cap().', 'helix' ),
							'current'            => implode( ', ', $caps ),
							'suggested'          => __( 'Capabilities through roles only', 'helix' ),
							'where'              => __( 'Users / role editor plugin', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => true,
							'priority'           => 'medium',
						)
					)
					->fingerprint_parts( array( 'security', 'privileges', 'user', (string) $user_id ) )
			);
		}
		return $result->status( 'warn' )->message( __( 'Administrator-level capabilities exist outside the Administrator role.', 'helix' ) );
	}

	/**
	 * Duplicate privileged accounts by e-mail local part.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_duplicate_accounts( $check ) {
		$roles = array( 'administrator', 'editor' );
		foreach ( (array) wp_roles()->roles as $slug => $role ) {
			$caps = isset( $role['capabilities'] ) ? (array) $role['capabilities'] : array();
			foreach ( self::DANGEROUS_CAPS as $cap ) {
				if ( ! empty( $caps[ $cap ] ) ) {
					$roles[] = (string) $slug;
					break;
				}
			}
		}
		$roles  = array_values( array_unique( $roles ) );
		$result = $this->result( $check );
		$users  = get_users(
			array(
				'role__in' => $roles,
				'number'   => 1000,
				'fields'   => array( 'ID', 'user_login', 'user_email' ),
			)
		);
		$groups = array();
		foreach ( (array) $users as $user ) {
			$email = strtolower( trim( (string) $user->user_email ) );
			if ( false === strpos( $email, '@' ) ) {
				continue;
			}
			list( $local, $domain ) = explode( '@', $email, 2 );
			$local                  = (string) preg_replace( '/\+.*$/', '', $local );
			if ( in_array( $domain, array( 'gmail.com', 'googlemail.com' ), true ) ) {
				$local = str_replace( '.', '', $local );
			}
			if ( strlen( $local ) < 3 || in_array( $local, array( 'admin', 'info', 'contact', 'office', 'webmaster', 'support', 'hello' ), true ) ) {
				continue;
			}
			$groups[ $local ][] = $user;
		}
		$dupes = array_filter(
			$groups,
			static function ( $g ) {
				return count( $g ) > 1;
			}
		);
		$result->data(
			array(
				'privileged_users_checked' => count( (array) $users ),
				'roles_checked'            => $roles,
				'groups'                   => count( $dupes ),
			)
		)->limitation( __( 'Generic mailbox names (admin@, info@ …) are ignored, and matching e-mail names are only a hint: different people can share a name.', 'helix' ) );
		if ( empty( $dupes ) ) {
			return $result->status( 'pass' )->message( __( 'No privileged accounts share the same e-mail name.', 'helix' ) );
		}
		/* translators: %d: number of groups */
		$message = sprintf( _n( '%d group of privileged accounts shares the same e-mail name.', '%d groups of privileged accounts share the same e-mail name.', count( $dupes ), 'helix' ), count( $dupes ) );
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, $message );
		}
		foreach ( $dupes as $local => $group ) {
			$accounts = array();
			foreach ( $group as $user ) {
				$accounts[] = array(
					'id'    => (int) $user->ID,
					'login' => (string) $user->user_login,
					'email' => Redactor::mask_email( (string) $user->user_email ),
				);
			}
			$result->finding(
				$this->finding( $check, 'low', __( 'Possible duplicate privileged accounts', 'helix' ) )
					->confidence( 'possible' )
					/* translators: %d: number of accounts */
					->description( sprintf( __( '%d privileged accounts use e-mail addresses with the same name part. One person with several powerful accounts, or an impostor account, increases risk.', 'helix' ), count( $group ) ) )
					->evidence( array( 'accounts' => $accounts ) )
					->source( 'config', 'users' )
					->recommendation(
						array(
							'what'               => __( 'Similar e-mail addresses on several privileged accounts.', 'helix' ),
							'why'                => __( 'Duplicate accounts are often forgotten and keep old passwords; impostor accounts mimic real staff.', 'helix' ),
							'impact'             => __( 'Accounts with editing or administrative rights.', 'helix' ),
							'how'                => __( 'Confirm each account belongs to a known person and is still needed; merge or remove the extras.', 'helix' ),
							/* translators: %d: number of accounts */
							'current'            => sprintf( __( '%d accounts', 'helix' ), count( $group ) ),
							'suggested'          => __( 'One account per person', 'helix' ),
							'where'              => __( 'Users', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
							'priority'           => 'low',
						)
					)
					->fingerprint_parts( array( 'security', 'duplicate_accounts', md5( $local ) ) )
			);
		}
		return $result->status( 'warn' )->message( $message );
	}

	/**
	 * Registration bursts in the last 30 days.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_registration_bursts( $check ) {
		global $wpdb;
		$result = $this->result( $check );
		$since  = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(user_registered) AS d, COUNT(*) AS n FROM {$wpdb->users} WHERE user_registered >= %s GROUP BY DATE(user_registered) ORDER BY d", $since ) );
		$day  = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$last24 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_registered >= %s", $day ) );
		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row->d ] = (int) $row->n;
		}
		$series = array();
		for ( $i = 29; $i >= 0; $i-- ) {
			$d        = gmdate( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
			$series[] = isset( $counts[ $d ] ) ? $counts[ $d ] : 0;
		}
		$sorted = $series;
		sort( $sorted );
		$median  = ( $sorted[14] + $sorted[15] ) / 2;
		$total   = array_sum( $series );
		$max     = max( $series );
		$max_day = $max > 0 ? gmdate( 'Y-m-d', time() - ( 29 - array_search( $max, $series, true ) ) * DAY_IN_SECONDS ) : null;
		$result->data(
			array(
				'registrations_30_days' => $total,
				'registrations_24h'     => $last24,
				'busiest_day'           => $max_day,
				'busiest_day_count'     => $max,
				'daily_median'          => $median,
				'daily'                 => $series,
			)
		);
		$burst = $max >= 20 && $max >= 5 * max( 1, $median );
		$flood = $last24 >= 50;
		if ( ! $burst && ! $flood ) {
			/* translators: %d: number of registrations */
			return $result->status( 'pass' )->message( sprintf( __( '%d new accounts in the last 30 days, with no unusual spikes.', 'helix' ), $total ) );
		}
		/* translators: 1: count, 2: date */
		$message = sprintf( __( 'Registration spike: %1$d new accounts on %2$s.', 'helix' ), $max, (string) $max_day );
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, $message );
		}
		$severity = $flood ? 'medium' : 'low';
		$finding  = $this->finding( $check, $severity, __( 'Unusual burst of new user registrations', 'helix' ) )
			->confidence( 'possible' )
			/* translators: 1: count, 2: date, 3: median */
			->description( sprintf( __( '%1$d accounts were registered on %2$s, against a daily median of %3$s. Bursts usually mean spam bots, but can also follow an import or a campaign.', 'helix' ), $max, (string) $max_day, (string) $median ) )
			->evidence(
				array(
					'busiest_day'       => $max_day,
					'busiest_day_count' => $max,
					'registrations_24h' => $last24,
					'daily_median'      => $median,
				)
			)
			->source( 'config', 'users' )
			->recommendation(
				array(
					'what'               => __( 'A spike in account creation.', 'helix' ),
					'why'                => __( 'Bot accounts send spam, abuse comments and forms, and can exploit plugins that trust logged-in users.', 'helix' ),
					'impact'             => __( 'User table, e-mail reputation and plugins that grant features to members.', 'helix' ),
					'how'                => __( 'Check the new accounts in Users (sort by registration date). If they are spam, delete them, add a CAPTCHA or e-mail confirmation to registration, or close registration if it is not needed.', 'helix' ),
					'current'            => (string) $max,
					'suggested'          => __( 'Registrations from real people only', 'helix' ),
					'where'              => __( 'Users, Settings → General', 'helix' ),
					'hosting_access'     => false,
					'developer_required' => false,
					'priority'           => $severity,
				)
			)
			->fingerprint_parts( array( 'security', 'registration_bursts' ) );
		return $result->status( 'warn' )->message( $message )->finding( $finding );
	}

	/**
	 * Administrators' last login where a plugin records it.
	 *
	 * @param string $check Check.
	 * @return CheckResult
	 */
	private function check_admin_last_login( $check ) {
		global $wpdb;
		$result = $this->result( $check );
		$ids    = get_users(
			array(
				'role'   => 'administrator',
				'number' => 200,
				'fields' => 'ID',
			)
		);
		$ids    = array_map( 'intval', (array) $ids );
		if ( empty( $ids ) ) {
			return $result->status( 'na' )->message( __( 'No administrator accounts found.', 'helix' ) );
		}
		$id_ph  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$key_ph = implode( ',', array_fill( 0, count( self::LAST_LOGIN_KEYS ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id IN ($id_ph) AND meta_key IN ($key_ph)", array_merge( $ids, self::LAST_LOGIN_KEYS ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$signed_in = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} WHERE user_id IN ($id_ph) AND meta_key = 'session_tokens' AND meta_value NOT IN ('', 'a:0:{}')", $ids ) );

		$last = array();
		foreach ( (array) $rows as $row ) {
			$value = maybe_unserialize( $row->meta_value );
			$ts    = is_numeric( $value ) ? (int) $value : ( is_string( $value ) ? (int) strtotime( $value ) : 0 );
			if ( $ts > 946684800 && $ts <= time() + DAY_IN_SECONDS ) {
				$uid          = (int) $row->user_id;
				$last[ $uid ] = isset( $last[ $uid ] ) ? max( $last[ $uid ], $ts ) : $ts;
			}
		}
		$result->data(
			array(
				'administrators'   => count( $ids ),
				'with_login_data'  => count( $last ),
				'signed_in_admins' => $signed_in,
			)
		);
		if ( empty( $last ) ) {
			return $result->status( 'skip' )
				->message( __( 'Last-login times are not recorded on this site.', 'helix' ) )
				->limitation( __( 'WordPress does not store login times. This check uses data written by common security or activity plugins, and none was found.', 'helix' ) );
		}
		$limit = time() - 180 * DAY_IN_SECONDS;
		$stale = array();
		foreach ( $last as $uid => $ts ) {
			if ( $ts < $limit ) {
				$stale[ $uid ] = $ts;
			}
		}
		$result->limitation( __( 'Login times come from plugin data and only cover administrators the plugin has seen.', 'helix' ) );
		if ( empty( $stale ) ) {
			return $result->status( 'pass' )->message( __( 'All administrators with login data signed in within the last 180 days.', 'helix' ) );
		}
		/* translators: %d: number of administrators */
		$message = sprintf( _n( '%d administrator has not signed in for more than 180 days.', '%d administrators have not signed in for more than 180 days.', count( $stale ), 'helix' ), count( $stale ) );
		if ( ! $this->is_public() ) {
			return $this->local_only( $result, $message );
		}
		foreach ( $stale as $uid => $ts ) {
			$user = get_userdata( $uid );
			$result->finding(
				$this->finding( $check, 'low', __( 'Administrator account has not been used for a long time', 'helix' ) )
					->confidence( 'possible' )
					/* translators: 1: login, 2: date */
					->description( sprintf( __( 'The administrator "%1$s" last signed in on %2$s. Unused administrator accounts often belong to former staff and keep old passwords.', 'helix' ), $user ? $user->user_login : '#' . $uid, gmdate( 'Y-m-d', $ts ) ) )
					->evidence(
						array(
							'user_id'    => $uid,
							'last_login' => gmdate( 'c', $ts ),
						)
					)
					->source( 'config', 'users' )
					->recommendation(
						array(
							'what'               => __( 'Dormant administrator account.', 'helix' ),
							'why'                => __( 'Accounts nobody watches are ideal targets for password reuse attacks.', 'helix' ),
							'impact'             => __( 'Full site control if taken over.', 'helix' ),
							'how'                => __( 'Ask whether the person still needs administrator access; downgrade or delete the account otherwise.', 'helix' ),
							'current'            => gmdate( 'Y-m-d', $ts ),
							'suggested'          => __( 'Remove or downgrade unused administrators', 'helix' ),
							'where'              => __( 'Users', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
							'priority'           => 'low',
						)
					)
					->fingerprint_parts( array( 'security', 'admin_last_login', (string) $uid ) )
			);
		}
		return $result->status( 'warn' )->message( $message );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Malware indicators (batched)
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Executable files in the uploads folder.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_uploads_executables( $check, ScanContext $ctx ) {
		$result  = $this->result( $check );
		$uploads = wp_get_upload_dir();
		$base    = isset( $uploads['basedir'] ) ? rtrim( str_replace( '\\', '/', (string) $uploads['basedir'] ), '/' ) : '';
		if ( '' === $base || ! is_dir( $base ) ) {
			return $result->status( 'na' )->message( __( 'The uploads directory does not exist.', 'helix' ) );
		}
		$key   = 'security.uploads';
		$state = $ctx->state( $key );
		if ( ! is_array( $state ) ) {
			// Roots: [ relative dir, recursive ]. Two levels deep (e.g. 2026/12) so one pass never lists a huge tree.
			$roots = array( array( '', false ) );
			foreach ( $this->subdirs( $base ) as $first ) {
				$roots[] = array( $first, false );
				foreach ( $this->subdirs( $base . '/' . $first ) as $second ) {
					$roots[] = array( $first . '/' . $second, true );
				}
			}
			$state = array(
				'roots' => $roots,
				'i'     => 0,
				'files' => 0,
				'stubs' => 0,
				'large' => 0,
				'hits'  => array(),
				'more'  => 0,
			);
		}
		$start = microtime( true );
		$count = count( $state['roots'] );
		while ( $state['i'] < $count ) {
			if ( microtime( true ) - $start > self::PASS_SECONDS && $state['i'] > 0 ) {
				break;
			}
			list( $sub, $recursive ) = $state['roots'][ $state['i'] ];
			$dir                     = '' === $sub ? $base : $base . '/' . $sub;
			$files                   = CodeScanner::list_files( $dir, (bool) $recursive, array() );
			$state['files']         += count( $files );
			foreach ( $files as $file ) {
				$hit = $this->classify_upload( $file, $state );
				if ( null === $hit ) {
					continue;
				}
				if ( count( $state['hits'] ) < 200 ) {
					$state['hits'][] = $hit;
				} else {
					++$state['more'];
				}
			}
			++$state['i'];
		}
		if ( $state['i'] < $count ) {
			$ctx->set_state( $key, $state );
			$ctx->again( $check );
			/* translators: 1: done, 2: total */
			return $result->status( 'info' )->message( sprintf( __( 'Scanning uploads: %1$d of %2$d folders…', 'helix' ), $state['i'], $count ) );
		}
		$ctx->set_state( $key, null );

		$result->data(
			array(
				'files_checked'      => (int) $state['files'],
				'folders_checked'    => $count,
				'silent_index_files' => (int) $state['stubs'],
				'large_php_skipped'  => (int) $state['large'],
				'suspicious'         => count( $state['hits'] ) + (int) $state['more'],
				'items'              => array_slice( $state['hits'], 0, 100 ),
			)
		)->limitation( __( 'This looks for files that should not be in the uploads folder; it is not a complete malware scan and cannot prove the site is clean.', 'helix' ) );

		if ( empty( $state['hits'] ) ) {
			/* translators: 1: files, 2: silent index files */
			return $result->status( 'pass' )->message( sprintf( __( 'No PHP or executable files found among %1$d uploaded files (%2$d empty "silence" index.php files ignored).', 'helix' ), (int) $state['files'], (int) $state['stubs'] ) );
		}
		$findings = array();
		foreach ( array_slice( $state['hits'], 0, self::MAX_FILE_FINDINGS ) as $hit ) {
			$findings[] = $this->upload_finding( $check, $hit );
		}
		foreach ( $findings as $finding ) {
			$result->finding( $finding );
		}
		$total = count( $state['hits'] ) + (int) $state['more'];
		if ( $total > self::MAX_FILE_FINDINGS ) {
			/* translators: %d: number of files */
			$result->limitation( sprintf( __( 'Only the first %d files are reported as separate issues; see the data list for the rest.', 'helix' ), self::MAX_FILE_FINDINGS ) );
		}
		/* translators: %d: number of files */
		return $result->status( $this->status_for( $findings ) )->message( sprintf( _n( '%d suspicious file found in uploads.', '%d suspicious files found in uploads.', $total, 'helix' ), $total ) );
	}

	/**
	 * Sub-directory names of a directory (no links), sorted.
	 *
	 * @param string $dir Directory.
	 * @return string[]
	 */
	private function subdirs( $dir ) {
		$out = array();
		foreach ( (array) @scandir( $dir ) as $item ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$item = (string) $item;
			if ( '' !== $item && '.' !== $item && '..' !== $item && ! in_array( $item, CodeScanner::SKIP_DIRS, true ) && is_dir( $dir . '/' . $item ) && ! is_link( $dir . '/' . $item ) ) {
				$out[] = $item;
			}
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Classify one uploaded file.
	 *
	 * @param string $file  Absolute path.
	 * @param array  $state State (by ref, counters).
	 * @return array|null Hit or null.
	 */
	private function classify_upload( $file, array &$state ) {
		$name = basename( $file );
		$ext  = CodeScanner::ext( $name );
		$rel  = Environment::relative_path( $file );
		if ( in_array( $ext, CodeScanner::PHP_EXTENSIONS, true ) ) {
			if ( CodeScanner::is_benign_stub( $file ) ) {
				++$state['stubs'];
				return null;
			}
			$scan = CodeScanner::scan_file( $file );
			if ( 'large' === $scan['status'] ) {
				++$state['large'];
			}
			return array(
				'file'     => $rel,
				'kind'     => 'php',
				'patterns' => $this->compact_matches( $scan['matches'] ),
			);
		}
		if ( preg_match( '/\.(?:php\d?|phtml|phar|pht)\.[a-z0-9]{2,5}$/i', $name ) ) {
			return array(
				'file'     => $rel,
				'kind'     => 'double_extension',
				'patterns' => array(),
			);
		}
		if ( '.htaccess' === $name || '.user.ini' === $name ) {
			$content = (string) @file_get_contents( $file, false, null, 0, 65536 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( preg_match( '/^\s*(?:AddHandler|SetHandler|AddType|ForceType)\b[^\r\n]*(?:php|x-httpd)/im', $content ) || preg_match( '/auto_(?:prepend|append)_file/i', $content ) ) {
				return array(
					'file'     => $rel,
					'kind'     => 'php_handler',
					'patterns' => array(),
				);
			}
			return null;
		}
		if ( in_array( $ext, CodeScanner::OTHER_EXECUTABLES, true ) ) {
			return array(
				'file'     => $rel,
				'kind'     => 'executable',
				'patterns' => array(),
			);
		}
		return null;
	}

	/**
	 * Compact match list for state/evidence.
	 *
	 * @param array $matches CodeScanner matches.
	 * @return array
	 */
	private function compact_matches( array $matches ) {
		$out = array();
		foreach ( $matches as $m ) {
			$out[] = array(
				'pattern'    => $m['pattern'],
				'line'       => (int) $m['line'],
				'count'      => (int) $m['count'],
				'confidence' => $m['confidence'],
				'severity'   => $m['severity'],
			);
		}
		return $out;
	}

	/**
	 * Strongest severity/confidence of a match list.
	 *
	 * @param array $matches Matches.
	 * @return array{0:string,1:string}
	 */
	private function strongest( array $matches ) {
		$order = array(
			'info'     => 0,
			'low'      => 1,
			'medium'   => 2,
			'high'     => 3,
			'critical' => 4,
		);
		$sev   = 'info';
		$conf  = 'possible';
		foreach ( $matches as $m ) {
			if ( $order[ $m['severity'] ] > $order[ $sev ] ) {
				$sev = $m['severity'];
			}
			if ( 'likely' === $m['confidence'] ) {
				$conf = 'likely';
			}
		}
		return array( $sev, $conf );
	}

	/**
	 * Pattern list for evidence (names, lines; never code).
	 *
	 * @param array $matches Matches.
	 * @return array
	 */
	private function pattern_evidence( array $matches ) {
		$out = array();
		foreach ( $matches as $m ) {
			$out[] = array(
				'pattern' => CodeScanner::label( $m['pattern'] ),
				'line'    => (int) $m['line'],
				'matches' => (int) $m['count'],
			);
		}
		return $out;
	}

	/**
	 * Finding for an uploads hit.
	 *
	 * @param string $check Check.
	 * @param array  $hit   Hit.
	 * @return Finding
	 */
	private function upload_finding( $check, array $hit ) {
		$file = (string) $hit['file'];
		$rec  = array(
			'where'              => $file,
			'hosting_access'     => true,
			'developer_required' => true,
		);
		switch ( $hit['kind'] ) {
			case 'php':
				list( $sev, $conf ) = $hit['patterns'] ? $this->strongest( $hit['patterns'] ) : array( 'medium', 'possible' );
				if ( 'likely' !== $conf ) {
					$sev = 'medium';
				}
				$finding = $this->finding( $check, $sev, __( 'PHP file found in the uploads folder', 'helix' ) )
					->confidence( $conf )
					->description(
						$hit['patterns']
							? __( 'A PHP file in wp-content/uploads contains code patterns typical of back doors. Uploads should only contain media and documents.', 'helix' )
							: __( 'Uploads should only contain media and documents. A PHP file here is a classic sign of a back door, although a few plugins store PHP there on purpose.', 'helix' )
					)
					->evidence(
						array(
							'file'     => $file,
							'patterns' => $this->pattern_evidence( $hit['patterns'] ),
						)
					);
				$rec    += array(
					'what'      => __( 'Executable PHP code inside the uploads folder.', 'helix' ),
					'why'       => __( 'Attackers upload PHP shells to uploads because the folder is writable; if the server executes PHP there, they get full control.', 'helix' ),
					'impact'    => __( 'Possibly the whole site and server account.', 'helix' ),
					'how'       => __( 'Check which plugin created the file (folder name, date). If no plugin explains it, download a copy for analysis, remove it, change all passwords and salts, update everything, and block PHP execution in uploads at the server level.', 'helix' ),
					'current'   => $file,
					'suggested' => __( 'No PHP files in uploads; PHP execution disabled there', 'helix' ),
					'priority'  => $sev,
				);
				break;
			case 'php_handler':
				$sev     = 'high';
				$finding = $this->finding( $check, 'high', __( 'Uploads contain a rule that makes files executable as PHP', 'helix' ) )
					->confidence( 'likely' )
					->description( __( 'An .htaccess or .user.ini file inside uploads tells the server to run files as PHP or to prepend code to every request. This is rarely legitimate.', 'helix' ) )
					->evidence( array( 'file' => $file ) );
				$rec    += array(
					'what'      => __( 'PHP handler or auto_prepend rule inside uploads.', 'helix' ),
					'why'       => __( 'It lets uploaded "images" run as code, or injects code into every page.', 'helix' ),
					'impact'    => __( 'Possibly the whole site.', 'helix' ),
					'how'       => __( 'Inspect the file. Unless a known plugin created it for a documented reason, remove the handler lines, look for recently uploaded files with odd names, and change passwords.', 'helix' ),
					'current'   => $file,
					'suggested' => __( 'No handler rules in uploads', 'helix' ),
					'priority'  => 'high',
				);
				break;
			case 'double_extension':
				$sev     = 'low';
				$finding = $this->finding( $check, 'low', __( 'File with a double PHP extension in uploads', 'helix' ) )
					->confidence( 'possible' )
					->description( __( 'Names like image.php.jpg are used to slip PHP past upload filters; some server configurations execute them.', 'helix' ) )
					->evidence( array( 'file' => $file ) );
				$rec    += array(
					'what'      => __( 'Suspicious double extension.', 'helix' ),
					'why'       => __( 'On misconfigured servers such files can run as PHP.', 'helix' ),
					'impact'    => __( 'Possibly the site, if executed.', 'helix' ),
					'how'       => __( 'Check the file contents and where it came from; remove it if it is not a genuine media file.', 'helix' ),
					'current'   => $file,
					'suggested' => __( 'Media files with a single extension', 'helix' ),
					'priority'  => 'low',
				);
				break;
			default:
				$sev     = 'low';
				$finding = $this->finding( $check, 'low', __( 'Executable or script file in uploads', 'helix' ) )
					->confidence( 'possible' )
					->description( __( 'A program or script file (for example .exe, .sh, .py) was found in uploads. Media libraries normally do not need them.', 'helix' ) )
					->evidence( array( 'file' => $file ) );
				$rec    += array(
					'what'      => __( 'Unexpected executable file type.', 'helix' ),
					'why'       => __( 'Such files can be malware distributed through your domain or tools left by an attacker.', 'helix' ),
					'impact'    => __( 'Visitors who download it, or the server if executed.', 'helix' ),
					'how'       => __( 'Confirm whether someone uploaded it on purpose; otherwise remove it.', 'helix' ),
					'current'   => $file,
					'suggested' => __( 'Only media and documents in uploads', 'helix' ),
					'priority'  => 'low',
				);
		}
		return $finding->source( 'other', 'uploads', $file )
			->recommendation( $rec )
			->fingerprint_parts( array( 'security', 'uploads_executables', (string) $hit['kind'], $file ) );
	}

	/**
	 * Obfuscated / dangerous code patterns in plugins, themes, mu-plugins and drop-ins.
	 *
	 * @param string      $check Check.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_code_patterns( $check, ScanContext $ctx ) {
		$result = $this->result( $check );
		$key    = 'security.code';
		$state  = $ctx->state( $key );
		if ( ! is_array( $state ) ) {
			$state = array(
				'roots'      => $this->code_roots(),
				'ri'         => 0,
				'fi'         => 0,
				'scanned'    => 0,
				'large'      => 0,
				'unreadable' => 0,
				'hits'       => array(),
				'more'       => 0,
				'recent'     => array(),
			);
		}
		$start    = microtime( true );
		$count    = count( $state['roots'] );
		$own      = CodeScanner::cmp_path( WP_PLUGIN_DIR . '/' . dirname( plugin_basename( HELIX_FILE ) ) );
		$list_key = 'helix_seclist_' . $ctx->scan_id();
		$hard     = max( 0.5, min( self::PASS_HARD_SECONDS, $ctx->time_left() ) );
		while ( $state['ri'] < $count ) {
			$elapsed = microtime( true ) - $start;
			if ( $elapsed > self::PASS_SECONDS && ( $state['ri'] > 0 || $state['fi'] > 0 ) && $elapsed > 0.1 ) {
				break;
			}
			$root = $state['roots'][ $state['ri'] ];
			// A component split across passes keeps its file list in a short-lived transient.
			$cached = (int) $state['fi'] > 0 ? get_transient( $list_key ) : false;
			if ( is_array( $cached ) && isset( $cached['ri'], $cached['files'] ) && (int) $cached['ri'] === (int) $state['ri'] ) {
				$files = (array) $cached['files'];
			} else {
				$files = CodeScanner::list_files( $root['p'], ! empty( $root['r'] ), CodeScanner::CODE_EXTENSIONS, array( $own ) );
			}
			if ( 0 === (int) $state['fi'] && ! empty( $root['r'] ) ) {
				$recent = $this->recent_outliers( $files );
				if ( $recent ) {
					$state['recent'][] = array(
						't'       => $root['t'],
						's'       => $root['s'],
						'count'   => $recent['count'],
						'samples' => $recent['samples'],
					);
				}
			}
			$total = count( $files );
			for ( $i = (int) $state['fi']; $i < $total; $i++ ) {
				if ( $i > (int) $state['fi'] && microtime( true ) - $start > $hard ) {
					$state['fi'] = $i;
					set_transient(
						$list_key,
						array(
							'ri'    => (int) $state['ri'],
							'files' => $files,
						),
						30 * MINUTE_IN_SECONDS
					);
					break 2;
				}
				$scan = CodeScanner::scan_file( $files[ $i ] );
				++$state['scanned'];
				if ( 'large' === $scan['status'] ) {
					++$state['large'];
					continue;
				}
				if ( 'unreadable' === $scan['status'] ) {
					++$state['unreadable'];
					continue;
				}
				if ( $scan['matches'] ) {
					if ( count( $state['hits'] ) < 200 ) {
						$state['hits'][] = array(
							'file'     => Environment::relative_path( $files[ $i ] ),
							't'        => $root['t'],
							's'        => $root['s'],
							'patterns' => $this->compact_matches( $scan['matches'] ),
						);
					} else {
						++$state['more'];
					}
				}
			}
			if ( (int) $state['fi'] > 0 ) {
				delete_transient( $list_key );
			}
			++$state['ri'];
			$state['fi'] = 0;
		}
		if ( $state['ri'] < $count ) {
			$ctx->set_state( $key, $state );
			$ctx->again( $check );
			/* translators: 1: done, 2: total, 3: files */
			return $result->status( 'info' )->message( sprintf( __( 'Scanning code: %1$d of %2$d components, %3$d files so far…', 'helix' ), $state['ri'], $count, $state['scanned'] ) );
		}
		$ctx->set_state( $key, null );

		$items = array();
		foreach ( array_slice( $state['hits'], 0, 100 ) as $hit ) {
			$items[] = array(
				'file'     => $hit['file'],
				'patterns' => $this->pattern_evidence( $hit['patterns'] ),
			);
		}
		$result->data(
			array(
				'components_scanned'  => $count,
				'files_scanned'       => (int) $state['scanned'],
				'large_files_skipped' => (int) $state['large'],
				'unreadable_files'    => (int) $state['unreadable'],
				'files_with_matches'  => count( $state['hits'] ) + (int) $state['more'],
				'matches'             => $items,
				'recently_modified'   => $state['recent'],
				'patterns_checked'    => array_values( CodeScanner::labels() ),
			)
		)->limitation( __( 'Pattern matching finds common malware indicators only. It is not a full malware scanner: legitimate code can match, obfuscated malware can avoid every pattern, and a clean result does not prove the site is clean.', 'helix' ) )
			->limitation( __( 'Helix\'s own files are not scanned because they contain the pattern definitions.', 'helix' ) );
		if ( $state['large'] > 0 ) {
			/* translators: %d: number of files */
			$result->limitation( sprintf( __( '%d files larger than 1 MB were skipped.', 'helix' ), (int) $state['large'] ) );
		}

		$findings = array();
		foreach ( array_slice( $state['hits'], 0, self::MAX_FILE_FINDINGS ) as $hit ) {
			$findings[] = $this->code_finding( $check, $hit );
		}
		if ( $this->is_public() ) {
			foreach ( $state['recent'] as $recent ) {
				$findings[] = $this->recent_finding( $check, $recent );
			}
		} elseif ( $state['recent'] ) {
			$result->limitation( __( 'Recently modified files are listed in the data only on local development sites, where editing files is expected.', 'helix' ) );
		}
		foreach ( $findings as $finding ) {
			$result->finding( $finding );
		}
		$total = count( $state['hits'] ) + (int) $state['more'];
		if ( $total > self::MAX_FILE_FINDINGS ) {
			/* translators: %d: number of files */
			$result->limitation( sprintf( __( 'Only the first %d files with matches are reported as separate issues.', 'helix' ), self::MAX_FILE_FINDINGS ) );
		}
		if ( empty( $findings ) ) {
			/* translators: 1: files, 2: components */
			return $result->status( 'pass' )->message( sprintf( __( 'No suspicious code patterns found in %1$d PHP files across %2$d plugins, themes and other components.', 'helix' ), (int) $state['scanned'], $count ) );
		}
		if ( 0 === $total ) {
			return $result->status( $this->status_for( $findings ) )->message( __( 'No suspicious code patterns found, but some components contain recently modified files.', 'helix' ) );
		}
		/* translators: %d: number of files */
		return $result->status( $this->status_for( $findings ) )->message( sprintf( _n( '%d file contains code patterns that need a manual review.', '%d files contain code patterns that need a manual review.', $total, 'helix' ), $total ) );
	}

	/**
	 * Component roots scanned by code_patterns.
	 *
	 * @return array List of [ p => abs path, r => recursive, t => type, s => slug ].
	 */
	private function code_roots() {
		$roots = array();
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			$roots[] = array(
				'p' => WPMU_PLUGIN_DIR,
				'r' => true,
				't' => 'mu-plugin',
				's' => '',
			);
		}
		$roots[] = array(
			'p' => WP_CONTENT_DIR,
			'r' => false,
			't' => 'dropin',
			's' => '',
		);
		$own     = dirname( plugin_basename( HELIX_FILE ) );
		if ( is_dir( WP_PLUGIN_DIR ) ) {
			$roots[] = array(
				'p' => WP_PLUGIN_DIR,
				'r' => false,
				't' => 'plugin',
				's' => '',
			);
			$items   = (array) @scandir( WP_PLUGIN_DIR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			sort( $items, SORT_STRING );
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item || $own === $item || ! is_dir( WP_PLUGIN_DIR . '/' . $item ) ) {
					continue;
				}
				$roots[] = array(
					'p' => WP_PLUGIN_DIR . '/' . $item,
					'r' => true,
					't' => 'plugin',
					's' => (string) $item,
				);
			}
		}
		$seen = array();
		foreach ( wp_get_themes( array( 'errors' => null ) ) as $stylesheet => $theme ) {
			$dir = $theme->get_stylesheet_directory();
			$cmp = CodeScanner::cmp_path( $dir );
			if ( isset( $seen[ $cmp ] ) || ! is_dir( $dir ) ) {
				continue;
			}
			$seen[ $cmp ] = true;
			$roots[]      = array(
				'p' => $dir,
				'r' => true,
				't' => 'theme',
				's' => (string) $stylesheet,
			);
		}
		return $roots;
	}

	/**
	 * Files modified in the last 7 days inside a component whose other files are much older.
	 *
	 * @param string[] $files Files.
	 * @return array|null [ count, samples ].
	 */
	private function recent_outliers( array $files ) {
		if ( count( $files ) < 5 ) {
			return null;
		}
		$mtimes = array();
		foreach ( $files as $file ) {
			$m = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $m ) {
				$mtimes[ $file ] = (int) $m;
			}
		}
		if ( count( $mtimes ) < 5 ) {
			return null;
		}
		$values = array_values( $mtimes );
		sort( $values );
		$median = $values[ (int) floor( count( $values ) / 2 ) ];
		$week   = time() - 7 * DAY_IN_SECONDS;
		$recent = array();
		foreach ( $mtimes as $file => $m ) {
			if ( $m >= $week && $m - $median > 30 * DAY_IN_SECONDS ) {
				$recent[ $file ] = $m;
			}
		}
		if ( empty( $recent ) || count( $recent ) > count( $mtimes ) / 2 ) {
			return null;
		}
		arsort( $recent );
		$samples = array();
		foreach ( array_slice( $recent, 0, 5, true ) as $file => $m ) {
			$samples[] = array(
				'file'     => Environment::relative_path( $file ),
				'modified' => gmdate( 'c', $m ),
			);
		}
		return array(
			'count'   => count( $recent ),
			'samples' => $samples,
		);
	}

	/**
	 * Finding for a file with pattern matches.
	 *
	 * @param string $check Check.
	 * @param array  $hit   Hit.
	 * @return Finding
	 */
	private function code_finding( $check, array $hit ) {
		list( $sev, $conf ) = $this->strongest( $hit['patterns'] );
		$file               = (string) $hit['file'];
		$first              = $hit['patterns'][0];
		$names              = array();
		foreach ( $hit['patterns'] as $m ) {
			$names[] = CodeScanner::label( $m['pattern'] );
		}
		$type = in_array( $hit['t'], array( 'plugin', 'theme', 'mu-plugin', 'dropin' ), true ) ? $hit['t'] : 'other';
		return $this->finding( $check, $sev, __( 'Suspicious code pattern in a PHP file', 'helix' ) )
			->confidence( $conf )
			/* translators: 1: file, 2: line, 3: pattern names */
			->description( sprintf( __( '%1$s (line %2$d) matches: %3$s. These constructs are common in back doors and obfuscated malware, but some legitimate libraries use them too.', 'helix' ), $file, (int) $first['line'], implode( '; ', $names ) ) )
			->evidence(
				array(
					'file'     => $file,
					'patterns' => $this->pattern_evidence( $hit['patterns'] ),
				)
			)
			->source( $type, (string) $hit['s'], $file, (int) $first['line'] )
			->recommendation(
				array(
					'what'               => __( 'Code matching malware indicator patterns.', 'helix' ),
					'why'                => __( 'Back doors hide in plugin and theme files using encoded payloads and code built from request data.', 'helix' ),
					'impact'             => 'likely' === $conf ? __( 'If malicious: full control of the site and data.', 'helix' ) : __( 'Needs a manual review; it may be harmless library code.', 'helix' ),
					'how'                => __( 'Compare the file with a fresh copy of the same plugin/theme version (re-download it from the official source). If it differs and you cannot explain the change, replace the component with a clean copy, change all passwords and salts, and review administrator accounts. Do not just delete code you do not understand on a live site.', 'helix' ),
					/* translators: %d: line */
					'current'            => $file . ':' . (int) $first['line'],
					'suggested'          => __( 'Identical to the official release', 'helix' ),
					'where'              => $file,
					'hosting_access'     => true,
					'developer_required' => true,
					'priority'           => $sev,
				)
			)
			->fingerprint_parts( array( 'security', 'code_patterns', $file ) );
	}

	/**
	 * Finding for recently modified files in an otherwise old component.
	 *
	 * @param string $check  Check.
	 * @param array  $recent Recent entry.
	 * @return Finding
	 */
	private function recent_finding( $check, array $recent ) {
		$type  = in_array( $recent['t'], array( 'plugin', 'theme', 'mu-plugin' ), true ) ? $recent['t'] : 'other';
		$label = '' !== $recent['s'] ? $recent['s'] : $type;
		return $this->finding( $check, 'low', __( 'Recently modified files in an otherwise unchanged component', 'helix' ) )
			->confidence( 'possible' )
			/* translators: 1: count, 2: component */
			->description( sprintf( __( '%1$d PHP files in "%2$s" changed in the last 7 days while most of its files are much older. Updates replace all files at once; single changed files can mean manual edits or injected code.', 'helix' ), (int) $recent['count'], $label ) )
			->evidence(
				array(
					'component' => $label,
					'files'     => $recent['samples'],
					'count'     => (int) $recent['count'],
				)
			)
			->source( $type, (string) $recent['s'] )
			->recommendation(
				array(
					'what'               => __( 'Isolated recent file modifications.', 'helix' ),
					'why'                => __( 'Attackers often modify one file of a trusted plugin or theme.', 'helix' ),
					'impact'             => __( 'The component and possibly the site.', 'helix' ),
					'how'                => __( 'Ask your developer whether the files were edited on purpose. If not, compare them with the official release and reinstall the component.', 'helix' ),
					/* translators: %d: count */
					'current'            => sprintf( __( '%d recently changed files', 'helix' ), (int) $recent['count'] ),
					'suggested'          => __( 'Explained changes only', 'helix' ),
					'where'              => $label,
					'hosting_access'     => true,
					'developer_required' => true,
					'priority'           => 'low',
				)
			)
			->fingerprint_parts( array( 'security', 'code_patterns', 'recent', $type, (string) $recent['s'] ) );
	}

	/**
	 * Whether a plugin is active (without loading wp-admin/includes/plugin.php).
	 *
	 * @param string $file Plugin file.
	 * @return bool
	 */
	private function plugin_active( $file ) {
		$active = (array) get_option( 'active_plugins', array() );
		if ( in_array( $file, $active, true ) ) {
			return true;
		}
		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', array() );
			return isset( $network[ $file ] );
		}
		return false;
	}
}
