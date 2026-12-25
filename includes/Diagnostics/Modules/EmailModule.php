<?php
/**
 * Email & communication diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ModuleRegistry;
use Helix\Diagnostics\Modules\Cron\CallbackInspector;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Environment;
use Helix\Security\Redactor;

/**
 * Module "email": wp_mail transport, email plugins, sender address, admin email, SPF/DMARC and
 * recorded sending failures.
 *
 * Never sends email. The manual test email lives in Rest\ToolsController (POST /tools/test-email).
 */
class EmailModule extends Module {

	/**
	 * Known email plugins: directory slug => role (transport | logging | marketing).
	 *
	 * @var array
	 */
	const KNOWN_PLUGINS = array(
		'wp-mail-smtp'                         => 'transport',
		'wp-mail-smtp-pro'                     => 'transport',
		'post-smtp'                            => 'transport',
		'easy-wp-smtp'                         => 'transport',
		'fluent-smtp'                          => 'transport',
		'smtp-mailer'                          => 'transport',
		'wp-smtp'                              => 'transport',
		'gmail-smtp'                           => 'transport',
		'wp-mail-bank'                         => 'transport',
		'wp-ses'                               => 'transport',
		'wp-offload-ses'                       => 'transport',
		'mailgun'                              => 'transport',
		'sendgrid-email-delivery-simplified'   => 'transport',
		'postmark-approved-wordpress-plugin'   => 'transport',
		'sparkpost'                            => 'transport',
		'smtp2go'                              => 'transport',
		'mailersend-official-smtp-integration' => 'transport',
		'elastic-email-sender'                 => 'transport',
		'suremails'                            => 'transport',
		'site-mailer'                          => 'transport',
		'mailin'                               => 'transport',
		'mailjet-for-wordpress'                => 'transport',
		'wp-mail-logging'                      => 'logging',
		'email-log'                            => 'logging',
		'check-email'                          => 'logging',
		'wp-mail-log'                          => 'logging',
		'mail-log'                             => 'logging',
		'mailpoet'                             => 'marketing',
		'newsletter'                           => 'marketing',
		'mailchimp-for-wp'                     => 'marketing',
	);

	/**
	 * Free mailbox providers whose domains publish strict DMARC policies.
	 *
	 * @var string[]
	 */
	const FREE_MAIL = array( 'gmail.com', 'googlemail.com', 'yahoo.com', 'yahoo.co.uk', 'ymail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com', 'aol.com', 'icloud.com', 'me.com', 'gmx.com', 'gmx.de', 'web.de', 'mail.com', 'proton.me', 'protonmail.com', 'yandex.com', 'yandex.ru', 'zoho.com' );

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'email';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Email & communication', 'helix' );
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'How wp_mail sends email, SMTP and email plugins, the sender address and domain, the admin email, SPF and DMARC records and recorded sending failures. No email is sent during a scan.', 'helix' );
	}

	/**
	 * Checks.
	 *
	 * @return array
	 */
	public function checks(): array {
		return array(
			'transport'   => __( 'Mail transport (wp_mail)', 'helix' ),
			'plugins'     => __( 'SMTP and email plugins', 'helix' ),
			'sender'      => __( 'Sender address and domain', 'helix' ),
			'admin_email' => __( 'Admin email domain', 'helix' ),
			'dns'         => __( 'SPF and DMARC records', 'helix' ),
			'failures'    => __( 'Recorded sending failures', 'helix' ),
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
			case 'transport':
				return $this->check_transport( $ctx );
			case 'plugins':
				return $this->check_plugins( $ctx );
			case 'sender':
				return $this->check_sender( $ctx );
			case 'admin_email':
				return $this->check_admin_email( $ctx );
			case 'dns':
				return $this->check_dns( $ctx );
			case 'failures':
				return $this->check_failures( $ctx );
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
	 * @param array  $component   Component {type, slug}.
	 * @return Finding
	 */
	private function make( $check, $key, $severity, $confidence, $title, $description, array $rec, array $evidence = array(), array $component = array() ) {
		if ( ! isset( $rec['priority'] ) ) {
			$rec['priority'] = $severity;
		}
		$f    = $this->finding( $check, $severity, $title )
			->confidence( $confidence )
			->description( $description )
			->evidence( $evidence )
			->recommendation( $rec )
			->fingerprint_parts( array( 'email', $check, $key ) );
		$type = isset( $component['type'] ) ? (string) $component['type'] : '';
		if ( in_array( $type, array( 'plugin', 'mu-plugin', 'theme', 'core', 'dropin', 'server', 'config' ), true ) ) {
			$f->source( $type, isset( $component['slug'] ) ? (string) $component['slug'] : '' );
		} else {
			$f->source( 'config', 'email' );
		}
		return $f;
	}

	/**
	 * Site domain without "www.".
	 *
	 * @return string
	 */
	private static function site_domain() {
		$host = strtolower( (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) );
		return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}

	/**
	 * Domain part of an email.
	 *
	 * @param string $email Email.
	 * @return string
	 */
	private static function domain_of( $email ) {
		$email = (string) $email;
		$at    = strrpos( $email, '@' );
		return false === $at ? '' : strtolower( trim( substr( $email, $at + 1 ) ) );
	}

	/**
	 * Whether two domains belong together (same, or one is a subdomain of the other).
	 *
	 * @param string $a Domain.
	 * @param string $b Domain.
	 * @return bool
	 */
	private static function domains_related( $a, $b ) {
		if ( '' === $a || '' === $b ) {
			return false;
		}
		if ( $a === $b ) {
			return true;
		}
		return substr( $a, -strlen( '.' . $b ) ) === '.' . $b || substr( $b, -strlen( '.' . $a ) ) === '.' . $a;
	}

	/**
	 * Whether a domain cannot exist on the public internet.
	 *
	 * @param string $domain Domain.
	 * @return bool
	 */
	private static function is_non_public_domain( $domain ) {
		$domain = strtolower( (string) $domain );
		if ( '' === $domain || false === strpos( $domain, '.' ) ) {
			return true;
		}
		if ( filter_var( $domain, FILTER_VALIDATE_IP ) ) {
			return true;
		}
		return (bool) preg_match( '/\.(test|local|localhost|invalid|example|internal|lan|home|localdomain)$/', $domain )
			|| in_array( $domain, array( 'example.com', 'example.org', 'example.net' ), true );
	}

	/**
	 * Installed email plugins with their state.
	 *
	 * @param ScanContext $ctx Context.
	 * @return array[] slug => {slug, name, role, active, version}
	 */
	private function email_plugins( ScanContext $ctx ) {
		return $ctx->cache(
			'email_plugins',
			static function () {
				if ( ! function_exists( 'get_plugins' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				$out = array();
				foreach ( (array) get_plugins() as $file => $data ) {
					$dir = false !== strpos( $file, '/' ) ? strtok( $file, '/' ) : preg_replace( '/\.php$/', '', $file );
					if ( ! isset( self::KNOWN_PLUGINS[ $dir ] ) ) {
						continue;
					}
					$active = is_plugin_active( $file ) || ( is_multisite() && is_plugin_active_for_network( $file ) );
					if ( isset( $out[ $dir ] ) && $out[ $dir ]['active'] ) {
						continue;
					}
					$out[ $dir ] = array(
						'slug'    => (string) $dir,
						'name'    => isset( $data['Name'] ) ? (string) $data['Name'] : (string) $dir,
						'role'    => self::KNOWN_PLUGINS[ $dir ],
						'active'  => $active,
						'version' => isset( $data['Version'] ) ? (string) $data['Version'] : '',
					);
				}
				return $out;
			}
		);
	}

	/**
	 * Mail transport analysis (memoised).
	 *
	 * @param ScanContext $ctx Context.
	 * @return array
	 */
	private function transport_info( ScanContext $ctx ) {
		return $ctx->cache(
			'email_transport',
			static function () {
				$override = '';
				try {
					$ref  = new \ReflectionFunction( 'wp_mail' );
					$file = Environment::normalize( (string) $ref->getFileName() );
					if ( false === strpos( $file, '/wp-includes/pluggable.php' ) ) {
						$override = $file;
					}
				} catch ( \Throwable $e ) {
					$override = '';
				}
				$hooks = array();
				foreach ( array( 'pre_wp_mail', 'phpmailer_init', 'wp_mail', 'wp_mail_from', 'wp_mail_from_name', 'wp_mail_content_type', 'wp_mail_failed', 'wp_mail_succeeded' ) as $hook ) {
					$rows           = CallbackInspector::hook_callbacks( $hook );
					$hooks[ $hook ] = array_map(
						static function ( $row ) {
							return array(
								'callback'  => $row['callback'],
								'priority'  => $row['priority'],
								'component' => $row['component']['name'],
								'type'      => $row['component']['type'],
								'slug'      => $row['component']['slug'],
							);
						},
						$rows
					);
				}
				$non_core = static function ( array $rows ) {
					return array_values(
						array_filter(
							$rows,
							static function ( $row ) {
								return 'core' !== $row['type'];
							}
						)
					);
				};
				$pre      = $non_core( $hooks['pre_wp_mail'] );
				$init     = $non_core( $hooks['phpmailer_init'] );
				$mode     = 'php_mail';
				$owner    = null;
				if ( '' !== $override ) {
					$mode  = 'wp_mail_replaced';
					$owner = Environment::component_for_path( $override );
				} elseif ( ! empty( $pre ) ) {
					$mode  = 'pre_wp_mail';
					$owner = array(
						'type' => $pre[0]['type'],
						'slug' => $pre[0]['slug'],
					);
				} elseif ( ! empty( $init ) ) {
					$mode  = 'phpmailer_init';
					$owner = array(
						'type' => $init[0]['type'],
						'slug' => $init[0]['slug'],
					);
				}
				$disabled      = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
				$mail_function = function_exists( 'mail' ) && ! in_array( 'mail', $disabled, true );
				$is_windows    = 'WIN' === strtoupper( substr( PHP_OS, 0, 3 ) );
				return array(
					'mode'           => $mode,
					'owner'          => $owner,
					'wp_mail_file'   => '' === $override ? 'wp-includes/pluggable.php' : Environment::relative_path( $override ),
					'hooks'          => $hooks,
					'pre_wp_mail'    => $pre,
					'phpmailer_init' => $init,
					'mail_function'  => $mail_function,
					'sendmail_path'  => $is_windows ? '' : (string) ini_get( 'sendmail_path' ),
					'smtp_ini'       => $is_windows ? (string) ini_get( 'SMTP' ) . ':' . (string) ini_get( 'smtp_port' ) : '',
					'windows'        => $is_windows,
				);
			}
		);
	}

	/**
	 * Translated transport description.
	 *
	 * @param string $mode Mode.
	 * @return string
	 */
	private static function mode_label( $mode ) {
		switch ( $mode ) {
			case 'wp_mail_replaced':
				return __( 'wp_mail() replaced by a plugin', 'helix' );
			case 'pre_wp_mail':
				return __( 'Sending taken over through pre_wp_mail (API or custom transport)', 'helix' );
			case 'phpmailer_init':
				return __( 'PHPMailer reconfigured through phpmailer_init (usually SMTP)', 'helix' );
		}
		return __( 'PHP mail() (WordPress default)', 'helix' );
	}

	/**
	 * Check: mail transport.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_transport( ScanContext $ctx ) {
		$r                  = $this->result( 'transport' );
		$info               = $this->transport_info( $ctx );
		$local              = Environment::is_local();
		$prod               = Environment::is_production();
		$data               = $info;
		$data['mode_label'] = self::mode_label( $info['mode'] );
		if ( null !== $info['owner'] ) {
			$data['owner_name'] = CallbackInspector::component_name( $info['owner']['type'], $info['owner']['slug'] );
		}
		$r->data( $data );
		$r->limitation( __( 'The transport is inferred from hooks and plugins; whether the SMTP server or API accepts mail can only be confirmed with the manual test email.', 'helix' ) );

		// Several components taking over sending.
		$takers = array();
		foreach ( array_merge( $info['pre_wp_mail'], $info['phpmailer_init'] ) as $row ) {
			if ( in_array( $row['type'], array( 'plugin', 'mu-plugin', 'theme' ), true ) ) {
				$takers[ $row['type'] . ':' . $row['slug'] ] = $row['component'];
			}
		}
		if ( count( $takers ) > 1 ) {
			$r->finding(
				$this->make(
					'transport',
					'multiple_transports',
					'medium',
					'possible',
					__( 'Several components change how email is sent', 'helix' ),
					/* translators: %s: component names */
					sprintf( __( 'More than one plugin or theme hooks into pre_wp_mail or phpmailer_init: %s. When two components configure the mailer, the last one wins and settings of the other are silently ignored.', 'helix' ), implode( ', ', $takers ) ),
					array(
						'what'               => __( 'Multiple mail transport configurations are active.', 'helix' ),
						'why'                => __( 'Competing SMTP/API settings make delivery unpredictable.', 'helix' ),
						'impact'             => __( 'Emails sent through the wrong server, failing authentication or landing in spam.', 'helix' ),
						'how'                => __( 'Keep one mail plugin responsible for sending and disable the mailer features of the others (form plugins and page builders often have their own SMTP option).', 'helix' ),
						'current'            => implode( ', ', $takers ),
						'suggested'          => __( 'One transport', 'helix' ),
						'where'              => __( 'Plugins › Installed plugins and each plugin\'s email settings', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
					),
					array( 'components' => array_values( $takers ) )
				)
			);
		}

		if ( 'php_mail' !== $info['mode'] ) {
			$r->status( count( $takers ) > 1 ? 'warn' : 'pass' )
				/* translators: 1: transport label, 2: component name */
				->message( sprintf( __( '%1$s by %2$s.', 'helix' ), self::mode_label( $info['mode'] ), isset( $data['owner_name'] ) ? $data['owner_name'] : __( 'an unknown component', 'helix' ) ) );
			return $r;
		}

		if ( ! $info['mail_function'] ) {
			$msg = __( 'WordPress uses PHP mail(), but mail() is disabled on this server and no SMTP or API plugin is configured.', 'helix' );
			if ( $local ) {
				$r->status( 'info' )->message( $msg . ' ' . __( 'This is common on local development sites.', 'helix' ) );
				return $r;
			}
			$r->status( 'fail' )->message( $msg )->finding(
				$this->make(
					'transport',
					'no_transport',
					$prod ? 'high' : 'medium',
					'likely',
					__( 'WordPress has no working way to send email', 'helix' ),
					__( 'No plugin configures SMTP or an email API, and the PHP mail() function is disabled on the server, so password resets, notifications and form emails cannot be sent.', 'helix' ),
					array(
						'what'               => __( 'Email cannot be sent.', 'helix' ),
						'why'                => __( 'wp_mail() falls back to PHP mail(), which the host disabled.', 'helix' ),
						'impact'             => __( 'Lost password resets, order emails and contact form messages.', 'helix' ),
						'how'                => __( 'Install and configure an SMTP or transactional email plugin (with the host\'s SMTP server or a provider such as Postmark, Mailgun or Amazon SES).', 'helix' ),
						'current'            => __( 'mail() disabled, no SMTP', 'helix' ),
						'suggested'          => __( 'Authenticated SMTP or API', 'helix' ),
						'where'              => __( 'Plugins › Add New', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
					),
					array( 'mail_function' => false )
				)
			);
			return $r;
		}

		$msg = __( 'WordPress sends email with PHP mail() (default); no SMTP or email API plugin is configured.', 'helix' );
		if ( $local || ! $prod ) {
			$r->status( 'info' )->message( $msg . ( $local ? ' ' . __( 'Email delivery is not assessed on local development sites.', 'helix' ) : '' ) );
			return $r;
		}
		$r->status( 'warn' )->message( $msg )->finding(
			$this->make(
				'transport',
				'php_mail',
				'low',
				'possible',
				__( 'Email is sent without authenticated SMTP', 'helix' ),
				__( 'wp_mail() uses PHP mail(), which hands messages to the web server\'s local mail system without authentication. Such messages often fail SPF/DKIM/DMARC checks and land in spam or are rejected.', 'helix' ),
				array(
					'what'               => __( 'No SMTP or email API is configured.', 'helix' ),
					'why'                => __( 'Mailbox providers trust authenticated mail from servers authorised for the sender domain.', 'helix' ),
					'impact'             => __( 'Password resets, orders and form notifications going to spam or getting lost.', 'helix' ),
					'how'                => __( 'Configure an SMTP or transactional email plugin with credentials for the sender domain, then send a test email from Helix.', 'helix' ),
					'current'            => 'PHP mail()',
					'suggested'          => __( 'Authenticated SMTP or API', 'helix' ),
					'where'              => __( 'Plugins › Add New (SMTP plugin)', 'helix' ),
					'hosting_access'     => false,
					'developer_required' => false,
				),
				array( 'mode' => 'php_mail' )
			)
		);
		return $r;
	}

	/**
	 * Check: email-related plugins.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_plugins( ScanContext $ctx ) {
		$r          = $this->result( 'plugins' );
		$plugins    = $this->email_plugins( $ctx );
		$active     = array_filter(
			$plugins,
			static function ( $p ) {
				return $p['active'];
			}
		);
		$transports = array_filter(
			$active,
			static function ( $p ) {
				return 'transport' === $p['role'];
			}
		);
		$loggers    = array_filter(
			$active,
			static function ( $p ) {
				return 'logging' === $p['role'];
			}
		);
		$r->data(
			array(
				'plugins'           => array_values( $plugins ),
				'active_transport'  => array_values( wp_list_pluck( $transports, 'name' ) ),
				'active_logging'    => array_values( wp_list_pluck( $loggers, 'name' ) ),
				'known_slugs_count' => count( self::KNOWN_PLUGINS ),
			)
		);
		$r->limitation( __( 'Plugins are recognised from a list of known SMTP, logging and newsletter plugins; form plugins and page builders with their own mail settings are not listed.', 'helix' ) );

		if ( count( $transports ) > 1 ) {
			$names = array_values( wp_list_pluck( $transports, 'name' ) );
			$r->status( 'warn' )
				/* translators: %s: plugin names */
				->message( sprintf( __( 'More than one SMTP/email delivery plugin is active: %s.', 'helix' ), implode( ', ', $names ) ) )
				->finding(
					$this->make(
						'plugins',
						'multiple_smtp',
						'medium',
						'likely',
						__( 'More than one SMTP plugin is active', 'helix' ),
						/* translators: %s: plugin names */
						sprintf( __( 'These email delivery plugins are active at the same time: %s. Each reconfigures PHPMailer or replaces wp_mail(), so only one configuration takes effect.', 'helix' ), implode( ', ', $names ) ),
						array(
							'what'               => __( 'Competing email delivery plugins.', 'helix' ),
							'why'                => __( 'Two transports cannot both send the same message.', 'helix' ),
							'impact'             => __( 'Unpredictable delivery and confusing settings.', 'helix' ),
							'how'                => __( 'Keep the plugin you configured and deactivate the other ones (after checking which one is actually sending with a test email).', 'helix' ),
							'current'            => implode( ', ', $names ),
							'suggested'          => __( 'One SMTP plugin', 'helix' ),
							'where'              => __( 'Plugins › Installed plugins', 'helix' ),
							'hosting_access'     => false,
							'developer_required' => false,
						),
						array( 'plugins' => $names ),
						array(
							'type' => 'plugin',
							'slug' => (string) key( $transports ),
						)
					)
				);
			return $r;
		}
		if ( empty( $plugins ) ) {
			$r->status( 'info' )->message( __( 'No known SMTP, email logging or newsletter plugin is installed.', 'helix' ) );
			return $r;
		}
		$parts = array();
		foreach ( $plugins as $p ) {
			$parts[] = $p['name'] . ' (' . ( $p['active'] ? __( 'active', 'helix' ) : __( 'inactive', 'helix' ) ) . ')';
		}
		$r->status( 'pass' )
			/* translators: %s: plugin list */
			->message( sprintf( __( 'Email plugins: %s.', 'helix' ), implode( ', ', $parts ) ) );
		return $r;
	}

	/**
	 * Effective sender (memoised).
	 *
	 * @param ScanContext $ctx Context.
	 * @return array{email:string,name:string,default:string}
	 */
	private function sender( ScanContext $ctx ) {
		return $ctx->cache(
			'email_sender',
			static function () {
				$host    = (string) wp_parse_url( network_home_url(), PHP_URL_HOST );
				$host    = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
				$default = 'wordpress@' . $host;
				/** This filter is documented in wp-includes/pluggable.php */
				$email = (string) apply_filters( 'wp_mail_from', $default ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
				/** This filter is documented in wp-includes/pluggable.php */
				$name = (string) apply_filters( 'wp_mail_from_name', 'WordPress' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
				return array(
					'email'   => $email,
					'name'    => $name,
					'default' => $default,
				);
			}
		);
	}

	/**
	 * Check: sender address.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_sender( ScanContext $ctx ) {
		$r        = $this->result( 'sender' );
		$sender   = $this->sender( $ctx );
		$email    = $sender['email'];
		$domain   = self::domain_of( $email );
		$site     = self::site_domain();
		$local    = Environment::is_local();
		$prod     = Environment::is_production();
		$valid    = (bool) is_email( $email );
		$free     = in_array( $domain, self::FREE_MAIL, true );
		$filtered = $email !== $sender['default'];
		$owners   = array_values( wp_list_pluck( CallbackInspector::hook_components( 'wp_mail_from', true ), 'name' ) );

		$r->data(
			array(
				'from_email'       => Redactor::mask_email( $email ),
				'from_name'        => sanitize_text_field( $sender['name'] ),
				'from_domain'      => $domain,
				'site_domain'      => $site,
				'matches_site'     => self::domains_related( $domain, $site ),
				'valid'            => $valid,
				'filtered'         => $filtered,
				'filtered_by'      => $owners,
				'free_mail_domain' => $free,
			)
		);
		$r->limitation( __( 'The sender is the value wp_mail_from returns outside a real send; plugins that set the sender per message (forms, shops) may use a different address.', 'helix' ) );

		if ( ! $valid ) {
			$msg = sprintf(
				/* translators: %s: masked email */
				__( 'The sender address "%s" is not a valid email address.', 'helix' ),
				Redactor::mask_email( $email )
			);
			if ( $local ) {
				$r->status( 'info' )->message( $msg . ' ' . __( 'On local sites the default sender uses the local host name, which is expected.', 'helix' ) );
				return $r;
			}
			$r->status( 'fail' )->message( $msg )->finding(
				$this->make(
					'sender',
					'invalid',
					$prod ? 'medium' : 'low',
					'confirmed',
					__( 'The email sender address is invalid', 'helix' ),
					__( 'wp_mail() would send from an invalid address. PHPMailer rejects it ("Invalid address: (From)") and the email is not sent.', 'helix' ),
					array(
						'what'               => __( 'Invalid From address.', 'helix' ),
						'why'                => __( 'PHPMailer validates the From address before sending.', 'helix' ),
						'impact'             => __( 'All emails from WordPress fail.', 'helix' ),
						'how'                => __( 'Set a valid sender on your domain in the SMTP plugin, or fix the code filtering wp_mail_from.', 'helix' ),
						'current'            => Redactor::mask_email( $email ),
						/* translators: %s: domain */
						'suggested'          => sprintf( __( 'An address @%s', 'helix' ), $site ),
						'where'              => empty( $owners ) ? __( 'Site URL / SMTP plugin settings', 'helix' ) : implode( ', ', $owners ),
						'hosting_access'     => false,
						'developer_required' => ! empty( $owners ),
					),
					array( 'from_domain' => $domain )
				)
			);
			return $r;
		}

		$summary = sprintf(
			/* translators: 1: masked email, 2: domain */
			__( 'Emails are sent from %1$s (domain %2$s).', 'helix' ),
			Redactor::mask_email( $email ),
			$domain
		);
		if ( $local ) {
			$r->status( 'info' )->message( $summary . ' ' . __( 'Sender alignment is not assessed on local development sites.', 'helix' ) );
			return $r;
		}
		if ( $free ) {
			$r->status( 'warn' )->message( $summary )->finding(
				$this->make(
					'sender',
					'free_mail_domain',
					$prod ? 'medium' : 'low',
					'likely',
					__( 'Emails are sent from a free mailbox domain', 'helix' ),
					/* translators: %s: domain */
					sprintf( __( 'The sender uses %s. That provider publishes a strict DMARC policy, so messages from your server claiming to come from it are rejected or sent to spam by Gmail, Yahoo, Outlook and others.', 'helix' ), $domain ),
					array(
						'what'               => __( 'The From address belongs to a free email provider.', 'helix' ),
						'why'                => __( 'Only the provider\'s own servers are authorised to send for its domain.', 'helix' ),
						'impact'             => __( 'Most site emails are not delivered.', 'helix' ),
						'how'                => __( 'Send from an address on your own domain (and set Reply-To to the free mailbox if needed), or send through that provider\'s SMTP with its credentials.', 'helix' ),
						'current'            => $domain,
						'suggested'          => $site,
						'where'              => empty( $owners ) ? __( 'SMTP plugin settings', 'helix' ) : implode( ', ', $owners ),
						'hosting_access'     => false,
						'developer_required' => false,
					),
					array(
						'from_domain' => $domain,
						'site_domain' => $site,
					)
				)
			);
			return $r;
		}
		if ( ! self::domains_related( $domain, $site ) ) {
			$r->status( 'warn' )->message( $summary . ' ' . __( 'The sender domain differs from the site domain.', 'helix' ) )->finding(
				$this->make(
					'sender',
					'domain_mismatch',
					'low',
					'possible',
					__( 'Sender domain differs from the site domain', 'helix' ),
					/* translators: 1: sender domain, 2: site domain */
					sprintf( __( 'Emails are sent from %1$s while the site runs on %2$s. This is fine if the mail server is authorised for %1$s (SPF/DKIM), but often means a leftover or copied configuration.', 'helix' ), $domain, $site ),
					array(
						'what'               => __( 'The From domain is not the site domain.', 'helix' ),
						'why'                => __( 'Receivers check that the sending server is authorised for the From domain.', 'helix' ),
						'impact'             => __( 'Possible spam placement if the domain is not authorised.', 'helix' ),
						'how'                => __( 'Confirm the sender domain is intended and authorised (see the SPF/DMARC check), or change the sender to the site domain.', 'helix' ),
						'current'            => $domain,
						'suggested'          => $site,
						'where'              => empty( $owners ) ? __( 'SMTP plugin settings', 'helix' ) : implode( ', ', $owners ),
						'hosting_access'     => false,
						'developer_required' => false,
					),
					array(
						'from_domain' => $domain,
						'site_domain' => $site,
					)
				)
			);
			return $r;
		}
		$r->status( 'pass' )->message( $summary . ' ' . __( 'The sender domain matches the site.', 'helix' ) );
		return $r;
	}

	/**
	 * Check: admin email domain.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_admin_email( ScanContext $ctx ) {
		$r      = $this->result( 'admin_email' );
		$email  = (string) get_option( 'admin_email' );
		$domain = self::domain_of( $email );
		$site   = self::site_domain();
		$sender = self::domain_of( $this->sender( $ctx )['email'] );
		$valid  = (bool) is_email( $email );
		$r->data(
			array(
				'admin_email'         => Redactor::mask_email( $email ),
				'domain'              => $domain,
				'valid'               => $valid,
				'site_domain'         => $site,
				'matches_site_domain' => self::domains_related( $domain, $site ),
				'free_mail_domain'    => in_array( $domain, self::FREE_MAIL, true ),
				'same_as_sender'      => $domain === $sender,
				'checked_in_config'   => null !== ModuleRegistry::get( 'config' ),
			)
		);
		if ( ! $valid ) {
			$msg = __( 'The administration email address is not valid.', 'helix' );
			if ( null !== ModuleRegistry::get( 'config' ) ) {
				$r->status( 'warn' )->message( $msg . ' ' . __( 'The related issue is reported under Site configuration.', 'helix' ) );
				return $r;
			}
			$r->status( 'fail' )->message( $msg )->finding(
				$this->make(
					'admin_email',
					'invalid',
					'medium',
					'confirmed',
					__( 'The administration email address is invalid', 'helix' ),
					__( 'WordPress sends security notices, update results and recovery-mode links to the administration email. With an invalid address these messages are lost.', 'helix' ),
					array(
						'what'               => __( 'Invalid admin email.', 'helix' ),
						'why'                => __( 'Critical notifications go to this address.', 'helix' ),
						'impact'             => __( 'Missed fatal-error recovery links and security notifications.', 'helix' ),
						'how'                => __( 'Set a monitored address in Settings › General and confirm it from the email WordPress sends.', 'helix' ),
						'current'            => Redactor::mask_email( $email ),
						'suggested'          => __( 'A monitored address', 'helix' ),
						'where'              => __( 'Settings › General', 'helix' ),
						'hosting_access'     => false,
						'developer_required' => false,
					)
				)
			);
			return $r;
		}
		if ( self::domains_related( $domain, $site ) ) {
			/* translators: %s: domain */
			$r->status( 'pass' )->message( sprintf( __( 'The administration email uses the site domain (%s).', 'helix' ), $domain ) );
			return $r;
		}
		$r->status( 'info' )
			/* translators: 1: admin email domain, 2: site domain */
			->message( sprintf( __( 'The administration email is on %1$s, not the site domain %2$s. This is common (for example a personal mailbox); make sure it is monitored.', 'helix' ), $domain, $site ) );
		return $r;
	}

	/**
	 * TXT records of a host.
	 *
	 * @param string $host Host.
	 * @return string[]|null Null when the lookup failed.
	 */
	private static function txt_records( $host ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$records = @dns_get_record( $host, DNS_TXT );
		if ( false === $records ) {
			return null;
		}
		$out = array();
		foreach ( (array) $records as $rec ) {
			if ( isset( $rec['entries'] ) && is_array( $rec['entries'] ) ) {
				$out[] = implode( '', $rec['entries'] );
			} elseif ( isset( $rec['txt'] ) ) {
				$out[] = (string) $rec['txt'];
			}
		}
		return $out;
	}

	/**
	 * Parse SPF / DMARC records of a domain.
	 *
	 * @param string $domain Domain.
	 * @return array
	 */
	public static function dns_policy( $domain ) {
		$out   = array(
			'domain'      => $domain,
			'spf'         => array(),
			'spf_all'     => '',
			'dmarc'       => '',
			'dmarc_from'  => '',
			'dmarc_p'     => '',
			'lookup_ok'   => true,
			'duration_ms' => 0,
		);
		$start = microtime( true );
		$txt   = self::txt_records( $domain );
		if ( null === $txt ) {
			$out['lookup_ok']   = false;
			$out['duration_ms'] = round( ( microtime( true ) - $start ) * 1000, 1 );
			return $out;
		}
		foreach ( $txt as $record ) {
			if ( 0 === stripos( trim( $record ), 'v=spf1' ) ) {
				$out['spf'][] = trim( $record );
			}
		}
		if ( 1 === count( $out['spf'] ) && preg_match( '/(^|\s)([+\-~?]?)all(\s|$)/i', $out['spf'][0], $m ) ) {
			$out['spf_all'] = ( '' === $m[2] ? '+' : $m[2] ) . 'all';
		}
		$hosts = array( '_dmarc.' . $domain );
		$parts = explode( '.', $domain );
		if ( count( $parts ) > 2 ) {
			// Organisational domain fallback (approximation: last two labels).
			$hosts[] = '_dmarc.' . implode( '.', array_slice( $parts, -2 ) );
		}
		foreach ( $hosts as $host ) {
			$recs = self::txt_records( $host );
			if ( null === $recs ) {
				continue;
			}
			foreach ( $recs as $record ) {
				if ( 0 === stripos( trim( $record ), 'v=DMARC1' ) ) {
					$out['dmarc']      = trim( $record );
					$out['dmarc_from'] = substr( $host, 7 );
					if ( preg_match( '/(?:^|;)\s*p\s*=\s*(none|quarantine|reject)/i', $record, $m ) ) {
						$out['dmarc_p'] = strtolower( $m[1] );
					}
					break 2;
				}
			}
		}
		$out['duration_ms'] = round( ( microtime( true ) - $start ) * 1000, 1 );
		return $out;
	}

	/**
	 * Check: SPF and DMARC for the sender domain.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_dns( ScanContext $ctx ) {
		$r      = $this->result( 'dns' );
		$domain = self::domain_of( $this->sender( $ctx )['email'] );
		$r->limitation( __( 'DKIM cannot be checked without knowing the selector your mail provider uses, and SPF is not evaluated against the actual sending server.', 'helix' ) );

		if ( Environment::is_local() ) {
			$r->status( 'na' )->message( __( 'Not applicable on local development sites.', 'helix' ) );
			return $r;
		}
		if ( ! $ctx->external_allowed() ) {
			$r->status( 'skip' )
				->message( __( 'Skipped: external reference checks are turned off in Helix settings.', 'helix' ) )
				->limitation( __( 'DNS lookups are external requests; enable "External reference checks" to run them.', 'helix' ) );
			return $r;
		}
		if ( ! function_exists( 'dns_get_record' ) ) {
			$r->status( 'skip' )
				->message( __( 'Skipped: dns_get_record() is not available on this server.', 'helix' ) );
			return $r;
		}
		if ( self::is_non_public_domain( $domain ) || in_array( $domain, self::FREE_MAIL, true ) ) {
			$r->status( 'na' )
				/* translators: %s: domain */
				->message( sprintf( __( 'The sender domain "%s" is not a domain you control, so its DNS records are not checked.', 'helix' ), $domain ) );
			return $r;
		}

		$policy = self::dns_policy( $domain );
		$r->data( $policy );
		if ( ! $policy['lookup_ok'] ) {
			$r->status( 'skip' )
				/* translators: %s: domain */
				->message( sprintf( __( 'Skipped: the DNS lookup for %s failed.', 'helix' ), $domain ) )
				->limitation( __( 'The server could not resolve TXT records; DNS may be restricted on this host.', 'helix' ) );
			return $r;
		}

		$problems = 0;
		$where    = __( 'DNS zone of the sender domain (registrar or DNS provider)', 'helix' );
		if ( empty( $policy['spf'] ) ) {
			++$problems;
			$r->finding(
				$this->make(
					'dns',
					'spf_missing',
					'medium',
					'likely',
					__( 'The sender domain has no SPF record', 'helix' ),
					/* translators: %s: domain */
					sprintf( __( 'No SPF (v=spf1) TXT record exists for %s. Receivers cannot tell which servers may send for the domain, and Gmail and Yahoo require SPF or DKIM authentication.', 'helix' ), $domain ),
					array(
						'what'               => __( 'Missing SPF record.', 'helix' ),
						'why'                => __( 'SPF authorises sending servers for a domain.', 'helix' ),
						'impact'             => __( 'Site emails marked as spam or rejected.', 'helix' ),
						'how'                => __( 'Add a TXT record such as "v=spf1 include:<your mail provider> ~all" as documented by your email provider or host.', 'helix' ),
						'current'            => __( 'none', 'helix' ),
						'suggested'          => 'v=spf1 include:… ~all',
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array( 'domain' => $domain )
				)
			);
		} elseif ( count( $policy['spf'] ) > 1 ) {
			++$problems;
			$r->finding(
				$this->make(
					'dns',
					'spf_multiple',
					'medium',
					'confirmed',
					__( 'The sender domain has more than one SPF record', 'helix' ),
					/* translators: 1: domain, 2: count */
					sprintf( __( '%1$s publishes %2$d SPF records. RFC 7208 allows only one; receivers treat this as a permanent error and SPF fails for every message.', 'helix' ), $domain, count( $policy['spf'] ) ),
					array(
						'what'               => __( 'Duplicate SPF records.', 'helix' ),
						'why'                => __( 'Multiple v=spf1 records make SPF evaluation fail.', 'helix' ),
						'impact'             => __( 'Emails fail authentication.', 'helix' ),
						'how'                => __( 'Merge all mechanisms into a single v=spf1 TXT record.', 'helix' ),
						'current'            => implode( ' | ', $policy['spf'] ),
						'suggested'          => __( 'One combined v=spf1 record', 'helix' ),
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array( 'records' => $policy['spf'] )
				)
			);
		} elseif ( '+all' === $policy['spf_all'] ) {
			++$problems;
			$r->finding(
				$this->make(
					'dns',
					'spf_pass_all',
					'medium',
					'confirmed',
					__( 'The SPF record allows any server to send', 'helix' ),
					/* translators: %s: domain */
					sprintf( __( 'The SPF record of %s ends with "+all", which authorises every server on the internet to send email for the domain.', 'helix' ), $domain ),
					array(
						'what'               => __( 'Permissive SPF policy.', 'helix' ),
						'why'                => __( '"+all" makes SPF meaningless and helps spoofing.', 'helix' ),
						'impact'             => __( 'Spoofed emails pass SPF; reputation of the domain suffers.', 'helix' ),
						'how'                => __( 'Replace "+all" with "~all" (or "-all" once all senders are listed).', 'helix' ),
						'current'            => $policy['spf'][0],
						'suggested'          => '~all',
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array( 'record' => $policy['spf'][0] )
				)
			);
		}
		if ( '' === $policy['dmarc'] ) {
			++$problems;
			$r->finding(
				$this->make(
					'dns',
					'dmarc_missing',
					'low',
					'likely',
					__( 'The sender domain has no DMARC record', 'helix' ),
					/* translators: %s: domain */
					sprintf( __( 'No DMARC record was found at _dmarc.%s. Major mailbox providers expect DMARC for domains that send regularly, and without it you receive no reports about spoofing.', 'helix' ), $domain ),
					array(
						'what'               => __( 'Missing DMARC record.', 'helix' ),
						'why'                => __( 'DMARC tells receivers how to treat mail failing SPF/DKIM and sends you reports.', 'helix' ),
						'impact'             => __( 'Lower deliverability and no visibility into spoofing.', 'helix' ),
						'how'                => __( 'Add a TXT record at _dmarc.<domain>, starting with "v=DMARC1; p=none; rua=mailto:<reports address>" and tightening later.', 'helix' ),
						'current'            => __( 'none', 'helix' ),
						'suggested'          => 'v=DMARC1; p=none; rua=mailto:…',
						'where'              => $where,
						'hosting_access'     => true,
						'developer_required' => false,
					),
					array( 'domain' => $domain )
				)
			);
		}

		if ( $problems > 0 ) {
			$r->status( 'warn' )
				/* translators: %s: domain */
				->message( sprintf( __( 'Email authentication records for %s need attention.', 'helix' ), $domain ) );
			return $r;
		}
		$r->status( 'pass' )
			/* translators: 1: domain, 2: SPF all qualifier, 3: DMARC policy */
			->message( sprintf( __( '%1$s has an SPF record (%2$s) and a DMARC policy (p=%3$s).', 'helix' ), $domain, '' === $policy['spf_all'] ? __( 'no "all" term', 'helix' ) : $policy['spf_all'], '' === $policy['dmarc_p'] ? '?' : $policy['dmarc_p'] ) );
		return $r;
	}

	/**
	 * Check: failures recorded by known mail plugins.
	 *
	 * @param ScanContext $ctx Context.
	 * @return CheckResult
	 */
	private function check_failures( ScanContext $ctx ) {
		$r       = $this->result( 'failures' );
		$plugins = $this->email_plugins( $ctx );
		$sources = array();
		$errors  = array();

		if ( ( isset( $plugins['wp-mail-smtp'] ) && $plugins['wp-mail-smtp']['active'] ) || ( isset( $plugins['wp-mail-smtp-pro'] ) && $plugins['wp-mail-smtp-pro']['active'] ) ) {
			$sources[] = 'WP Mail SMTP';
			$debug     = get_option( 'wp_mail_smtp_debug', array() );
			foreach ( (array) $debug as $entry ) {
				if ( is_string( $entry ) && '' !== trim( $entry ) ) {
					$errors[] = Redactor::redact_string( substr( wp_strip_all_tags( $entry ), 0, 300 ) );
				}
			}
		}

		$r->data(
			array(
				'sources' => $sources,
				'errors'  => array_slice( $errors, 0, 10 ),
				'count'   => count( $errors ),
			)
		);
		$r->limitation( __( 'WordPress does not keep a record of failed emails. Failures are only visible when a mail plugin stores them (supported: WP Mail SMTP debug log).', 'helix' ) );

		if ( empty( $sources ) ) {
			$r->status( 'na' )->message( __( 'No supported email log source is installed, so recorded failures cannot be read.', 'helix' ) );
			return $r;
		}
		if ( empty( $errors ) ) {
			/* translators: %s: source names */
			$r->status( 'pass' )->message( sprintf( __( 'No sending errors recorded by %s.', 'helix' ), implode( ', ', $sources ) ) );
			return $r;
		}
		$r->status( 'fail' )
			/* translators: %d: number of errors */
			->message( sprintf( _n( '%d recent email sending error is recorded.', '%d recent email sending errors are recorded.', count( $errors ), 'helix' ), count( $errors ) ) )
			->finding(
				$this->make(
					'failures',
					'wp_mail_smtp_debug',
					'high',
					'confirmed',
					__( 'Recent emails failed to send', 'helix' ),
					/* translators: %s: last error */
					sprintf( __( 'WP Mail SMTP recorded sending errors. Latest: %s', 'helix' ), $errors[ count( $errors ) - 1 ] ),
					array(
						'what'               => __( 'The mailer reported delivery errors.', 'helix' ),
						'why'                => __( 'Messages that fail at the SMTP/API stage are never delivered.', 'helix' ),
						'impact'             => __( 'Lost notifications, password resets and orders emails.', 'helix' ),
						'how'                => __( 'Read the error (authentication, port blocked, sender not verified), correct the mailer settings, then send a test email from Helix.', 'helix' ),
						'current'            => $errors[ count( $errors ) - 1 ],
						'suggested'          => __( 'No errors', 'helix' ),
						'where'              => 'WP Mail SMTP › Settings',
						'hosting_access'     => false,
						'developer_required' => false,
					),
					array( 'errors' => array_slice( $errors, 0, 5 ) ),
					array(
						'type' => 'plugin',
						'slug' => 'wp-mail-smtp',
					)
				)
			);
		return $r;
	}
}
