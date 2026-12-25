<?php
/**
 * External sources: WPVulnerability.net (vulnerabilities), api.wordpress.org (plugin / theme
 * status, core checksums) and downloads.wordpress.org (plugin checksums).
 *
 * @package Helix
 */

namespace Helix\Features\Vulnerabilities;

use Helix\Core\Settings;
use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches and normalises feed data. Every request goes to a fixed https host from an allowlist,
 * carries only a slug and a version, follows no redirects and is cached in a transient.
 */
class Feed {

	/**
	 * Hosts we ever talk to.
	 */
	const HOSTS = array( 'www.wpvulnerability.net', 'api.wordpress.org', 'downloads.wordpress.org' );

	/**
	 * Feed cache lifetime.
	 */
	const TTL = 43200;

	/**
	 * Attribution shown in the UI.
	 *
	 * @return array
	 */
	public static function attribution() {
		return array(
			'name'    => 'WPVulnerability.net',
			'url'     => 'https://www.wpvulnerability.net/',
			'note'    => __( 'Vulnerability data from the free WPVulnerability.net database, which aggregates CVE, Wordfence, WPScan, Patchstack and other public sources. Plugin status from wordpress.org.', 'helix' ),
			'sends'   => __( 'Only component slugs and version numbers are sent. Plugins that declare a non-wordpress.org Update URI and slugs you exclude are never sent.', 'helix' ),
			'enabled' => (bool) Settings::get( 'external_checks' ),
		);
	}

	/**
	 * GET a JSON document from an allowlisted host.
	 *
	 * @param string $url URL.
	 * @return array{ok:bool,code:int,data:mixed,error:string}
	 */
	public static function get_json( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) || ! in_array( strtolower( $parts['host'] ), self::HOSTS, true ) ) {
			return array(
				'ok'    => false,
				'code'  => 0,
				'data'  => null,
				'error' => 'host_not_allowed',
			);
		}
		$res = Http::external(
			$url,
			array(
				'timeout'     => 12,
				'redirection' => 0,
				'no_cache'    => true,
				'headers'     => array( 'Accept' => 'application/json' ),
			)
		);
		$data = null;
		if ( ! empty( $res['body'] ) ) {
			$data = json_decode( (string) $res['body'], true );
		}
		return array(
			'ok'    => ! empty( $res['ok'] ) && is_array( $data ),
			'code'  => isset( $res['code'] ) ? (int) $res['code'] : 0,
			'data'  => $data,
			'error' => ! empty( $res['error'] ) ? (string) $res['error'] : ( is_array( $data ) ? '' : 'bad_response' ),
		);
	}

	/**
	 * Vulnerabilities for a component (cached). Returns raw normalised entries (not yet matched
	 * against the installed version, except core whose endpoint is version-specific).
	 *
	 * @param string $type    core|plugin|theme.
	 * @param string $slug    Slug.
	 * @param string $version Version (core only).
	 * @param bool   $force   Skip the cache.
	 * @return array{ok:bool,error:string,entries:array,closed:bool|null}
	 */
	public static function vulnerabilities( $type, $slug, $version, $force = false ) {
		$key    = 'helix_vf_' . md5( $type . '|' . $slug . ( 'core' === $type ? '|' . $version : '' ) );
		$cached = $force ? false : get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['entries'] ) ) {
			return $cached;
		}
		if ( 'core' === $type ) {
			$url = 'https://www.wpvulnerability.net/core/' . rawurlencode( self::core_version( $version ) ) . '/';
		} else {
			$url = 'https://www.wpvulnerability.net/' . ( 'theme' === $type ? 'theme' : 'plugin' ) . '/' . rawurlencode( $slug ) . '/';
		}
		$res = self::get_json( $url );
		if ( ! $res['ok'] ) {
			return array(
				'ok'      => false,
				'error'   => $res['error'] ? $res['error'] : 'http_' . $res['code'],
				'entries' => array(),
				'closed'  => null,
			);
		}
		$data    = isset( $res['data']['data'] ) && is_array( $res['data']['data'] ) ? $res['data']['data'] : array();
		$list    = isset( $data['vulnerability'] ) && is_array( $data['vulnerability'] ) ? $data['vulnerability'] : array();
		$entries = array();
		foreach ( array_slice( $list, 0, 400 ) as $v ) {
			if ( is_array( $v ) ) {
				$entries[] = self::normalise( $v, $type );
			}
		}
		$out = array(
			'ok'      => true,
			'error'   => '',
			'entries' => $entries,
			'closed'  => isset( $data['closed'] ) ? (bool) $data['closed'] : null,
		);
		set_transient( $key, $out, self::TTL );
		return $out;
	}

	/**
	 * WPVulnerability lists core by "major.minor" when the patch is 0 ("6.2", not "6.2.0").
	 *
	 * @param string $version Version.
	 * @return string
	 */
	private static function core_version( $version ) {
		$version = preg_replace( '/[^0-9.]/', '', (string) $version );
		$version = preg_replace( '/\.0$/', '', (string) $version );
		return (string) $version;
	}

	/**
	 * Normalise one feed entry.
	 *
	 * @param array  $v    Entry.
	 * @param string $type Type.
	 * @return array
	 */
	private static function normalise( array $v, $type ) {
		$op      = isset( $v['operator'] ) && is_array( $v['operator'] ) ? $v['operator'] : array();
		$sources = isset( $v['source'] ) && is_array( $v['source'] ) ? $v['source'] : array();
		$cve     = '';
		$title   = '';
		$best    = 0;
		$desc    = '';
		$date    = '';
		$refs    = array();
		foreach ( $sources as $s ) {
			if ( ! is_array( $s ) ) {
				continue;
			}
			$id   = isset( $s['id'] ) ? (string) $s['id'] : '';
			$name = isset( $s['name'] ) ? html_entity_decode( (string) $s['name'], ENT_QUOTES, 'UTF-8' ) : '';
			if ( '' === $cve && preg_match( '/^CVE-\d{4}-\d{3,}$/', $id ) ) {
				$cve = $id;
			}
			$score = self::title_score( $name );
			if ( $score > $best ) {
				$best  = $score;
				$title = $name;
			}
			if ( '' === $desc && ! empty( $s['description'] ) ) {
				$desc = trim( preg_replace( '/^\[[a-z]{2}\]\s*/', '', html_entity_decode( (string) $s['description'], ENT_QUOTES, 'UTF-8' ) ) );
			}
			if ( '' === $date && ! empty( $s['date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $s['date'] ) ) {
				$date = (string) $s['date'];
			}
			if ( ! empty( $s['link'] ) && count( $refs ) < 6 ) {
				$link = esc_url_raw( (string) $s['link'], array( 'https', 'http' ) );
				if ( $link ) {
					$host   = (string) wp_parse_url( $link, PHP_URL_HOST );
					$refs[] = array(
						'label' => '' !== $id && preg_match( '/^CVE-/', $id ) ? $id : preg_replace( '/^www\./', '', $host ),
						'url'   => $link,
					);
				}
			}
		}
		$cwe = isset( $v['impact']['cwe'][0]['name'] ) ? trim( (string) $v['impact']['cwe'][0]['name'] ) : '';
		if ( $best < 2 ) {
			// Source titles that only repeat the product name: describe the weakness instead.
			if ( preg_match( '/vulnerable to ([^.,;]{4,90}?)(?: via | in | due | through |[.,;]|$)/i', $desc, $m ) || preg_match( '/allows ([^.,;]{4,90}?)(?: via | in |[.,;]|$)/i', $desc, $m ) ) {
				$title = ucfirst( trim( $m[1] ) );
			} elseif ( '' !== $cwe ) {
				$title = preg_match( "/\\('([^']{4,60})'\\)/", $cwe, $m ) ? $m[1] : $cwe;
			}
		}
		if ( '' === $title ) {
			$title = isset( $v['name'] ) ? html_entity_decode( (string) $v['name'], ENT_QUOTES, 'UTF-8' ) : __( 'Vulnerability', 'helix' );
		}
		$title = trim( preg_replace( '/\s*\[[a-z0-9._\-]+\]\s*/', ' ', $title ) );

		$score = null;
		$impact = isset( $v['impact'] ) && is_array( $v['impact'] ) ? $v['impact'] : array();
		foreach ( array( 'cvss3', 'cvss' ) as $k ) {
			if ( null === $score && isset( $impact[ $k ]['score'] ) && is_numeric( $impact[ $k ]['score'] ) ) {
				$score = max( 0.0, min( 10.0, round( (float) $impact[ $k ]['score'], 1 ) ) );
			}
		}

		$fixed   = '';
		$unfixed = isset( $op['unfixed'] ) && '1' === (string) $op['unfixed'];
		$max     = isset( $op['max_version'] ) ? (string) $op['max_version'] : '';
		$max_op  = isset( $op['max_operator'] ) ? (string) $op['max_operator'] : '';
		if ( ! $unfixed && '' !== $max && 'lt' === $max_op ) {
			$fixed = $max;
		}
		if ( '' === $fixed && ! $unfixed && 'core' === $type ) {
			// Core entries carry the fix in the source title: "WordPress Core < 6.2.1 - ...".
			if ( preg_match( '/<\s*([0-9]+(?:\.[0-9]+){1,3})\b/', $title, $m ) ) {
				$fixed = $m[1];
			}
		}

		return array(
			'uuid'        => isset( $v['uuid'] ) ? substr( preg_replace( '/[^a-zA-Z0-9\-]/', '', (string) $v['uuid'] ), 0, 64 ) : md5( $title ),
			'title'       => self::plain( self::short_title( $title ) ),
			'description' => self::plain( substr( $desc, 0, 2000 ) ),
			'cve'         => $cve,
			'cvss'        => $score,
			'severity'    => Store::severity_from_cvss( $score ),
			'rated'       => null !== $score,
			'operator'    => array(
				'min'    => isset( $op['min_version'] ) ? (string) $op['min_version'] : '',
				'min_op' => isset( $op['min_operator'] ) ? (string) $op['min_operator'] : '',
				'max'    => $max,
				'max_op' => $max_op,
			),
			'affected'    => self::describe_range( $op ),
			'fixed_in'    => $fixed,
			'unfixed'     => $unfixed,
			'refs'        => $refs,
			'published'   => $date,
		);
	}

	/**
	 * Plain text without HTML tags. wp_strip_all_tags() would eat '<= 4.3.5 - ...' (it looks like a tag).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function plain( $text ) {
		$text = preg_replace( '#<(script|style)[^>]*>.*?</\\1>#is', '', (string) $text );
		$text = preg_replace( '#</?[a-z][a-z0-9]*(\\s[^>]*)?/?>#i', '', (string) $text );
		return trim( preg_replace( '/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F]/', '', (string) $text ) );
	}

	/**
	 * Drop the 'Product <= 1.2.3 - ' prefix (the component is shown separately).
	 *
	 * @param string $title Title.
	 * @return string
	 */
	private static function short_title( $title ) {
		$parts = explode( ' - ', (string) $title );
		$last  = -1;
		foreach ( $parts as $i => $p ) {
			if ( preg_match( '/\\d+\\.\\d+/', $p ) && $i < count( $parts ) - 1 ) {
				$last = $i;
			}
		}
		if ( $last < 0 ) {
			return (string) $title;
		}
		$short = trim( implode( ' - ', array_slice( $parts, $last + 1 ) ) );
		return strlen( $short ) >= 6 ? $short : (string) $title;
	}

	/**
	 * How descriptive a source title is: 0 = an identifier, 1 = words, 2 = names the weakness.
	 *
	 * @param string $name Title.
	 * @return int
	 */
	private static function title_score( $name ) {
		$name = trim( (string) $name );
		if ( '' === $name || false === strpos( $name, ' ' ) ) {
			return 0;
		}
		if ( preg_match( '/ - |scripting|xss|injection|bypass|disclosure|exposure|forgery|csrf|execution|upload|traversal|redirect|deserial|authori[sz]ation|privilege|denial|inclusion|ssrf|takeover|access control|missing/i', $name ) ) {
			return 2;
		}
		return 1;
	}

	/**
	 * Human range, e.g. "< 5.3.2" or ">= 1.0, <= 2.1".
	 *
	 * @param array $op Operator.
	 * @return string
	 */
	private static function describe_range( array $op ) {
		$symbols = array(
			'lt' => '<',
			'le' => '<=',
			'gt' => '>',
			'ge' => '>=',
			'eq' => '=',
		);
		$parts = array();
		if ( ! empty( $op['min_version'] ) && isset( $op['min_operator'], $symbols[ $op['min_operator'] ] ) ) {
			$parts[] = $symbols[ $op['min_operator'] ] . ' ' . $op['min_version'];
		}
		if ( ! empty( $op['max_version'] ) && isset( $op['max_operator'], $symbols[ $op['max_operator'] ] ) ) {
			$parts[] = $symbols[ $op['max_operator'] ] . ' ' . $op['max_version'];
		}
		return implode( ', ', $parts );
	}

	/**
	 * Whether an entry affects a version.
	 *
	 * @param array  $entry   Normalised entry.
	 * @param string $version Installed version.
	 * @param string $type    Type.
	 * @return bool
	 */
	public static function affects( array $entry, $version, $type ) {
		$map = array(
			'lt' => '<',
			'le' => '<=',
			'gt' => '>',
			'ge' => '>=',
			'eq' => '==',
		);
		$op  = $entry['operator'];
		if ( '' === $op['min'] && '' === $op['max'] ) {
			// Core endpoint is already version-specific; for plugins/themes an entry without a
			// range cannot be matched, so it is only reported when it is unfixed.
			if ( 'core' === $type ) {
				return '' === $entry['fixed_in'] || version_compare( $version, $entry['fixed_in'], '<' );
			}
			return ! empty( $entry['unfixed'] );
		}
		if ( '' !== $op['min'] && isset( $map[ $op['min_op'] ] ) && ! version_compare( $version, $op['min'], $map[ $op['min_op'] ] ) ) {
			return false;
		}
		if ( '' !== $op['max'] && isset( $map[ $op['max_op'] ] ) && ! version_compare( $version, $op['max'], $map[ $op['max_op'] ] ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Plugin / theme status from wordpress.org (cached a day).
	 *
	 * @param string $type plugin|theme.
	 * @param string $slug Slug.
	 * @return array{ok:bool,on_wporg:int,closed:bool,closed_reason:string,closed_date:string,last_updated:string,latest:string,error:string}
	 */
	public static function wporg_info( $type, $slug ) {
		$key    = 'helix_vw_' . md5( $type . '|' . $slug );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['on_wporg'] ) ) {
			return $cached;
		}
		if ( 'theme' === $type ) {
			$url = 'https://api.wordpress.org/themes/info/1.2/?action=theme_information&slug=' . rawurlencode( $slug );
		} else {
			$url = 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&slug=' . rawurlencode( $slug ) . '&fields%5Bsections%5D=0&fields%5Bversions%5D=0&fields%5Breviews%5D=0&fields%5Bbanners%5D=0&fields%5Bicons%5D=0&fields%5Bscreenshots%5D=0&fields%5Bcontributors%5D=0';
		}
		$res = self::get_json( $url );
		$out = array(
			'ok'            => false,
			'on_wporg'      => 2,
			'closed'        => false,
			'closed_reason' => '',
			'closed_date'   => '',
			'last_updated'  => '',
			'latest'        => '',
			'error'         => '',
		);
		$data = is_array( $res['data'] ) ? $res['data'] : array();
		if ( isset( $data['error'] ) && 'closed' === $data['error'] ) {
			$out['ok']            = true;
			$out['on_wporg']      = 1;
			$out['closed']        = true;
			$out['closed_reason'] = isset( $data['reason_text'] ) ? (string) $data['reason_text'] : '';
			$out['closed_date']   = isset( $data['closed_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $data['closed_date'] ) ? (string) $data['closed_date'] : '';
		} elseif ( isset( $data['error'] ) || 404 === $res['code'] ) {
			$out['ok']       = true;
			$out['on_wporg'] = 0;
		} elseif ( $res['ok'] && isset( $data['slug'] ) ) {
			$out['ok']       = true;
			$out['on_wporg'] = 1;
			$out['latest']   = isset( $data['version'] ) ? substr( sanitize_text_field( (string) $data['version'] ), 0, 50 ) : '';
			if ( ! empty( $data['last_updated'] ) ) {
				$ts = strtotime( (string) $data['last_updated'] );
				if ( $ts ) {
					$out['last_updated'] = gmdate( 'Y-m-d H:i:s', $ts );
				}
			}
		} else {
			$out['error'] = $res['error'] ? $res['error'] : 'http_' . $res['code'];
			return $out; // Not cached: try again next time.
		}
		set_transient( $key, $out, DAY_IN_SECONDS );
		return $out;
	}

	/**
	 * Official core checksums (md5) for the running version (cached).
	 *
	 * @return array{ok:bool,sums:array,error:string,locale:string}
	 */
	public static function core_checksums() {
		static $memo = null;
		if ( null !== $memo ) {
			return $memo;
		}
		$memo = self::load_core_checksums();
		return $memo;
	}

	/**
	 * Load core checksums (transient, then API).
	 *
	 * @return array
	 */
	private static function load_core_checksums() {
		global $wp_version;
		$locales = array_values( array_unique( array( (string) get_locale(), 'en_US' ) ) );
		foreach ( $locales as $locale ) {
			$key    = 'helix_vcs_' . md5( $wp_version . '|' . $locale );
			$cached = get_transient( $key );
			if ( is_array( $cached ) && $cached ) {
				return array(
					'ok'     => true,
					'sums'   => $cached,
					'error'  => '',
					'locale' => $locale,
				);
			}
			$res = self::get_json( 'https://api.wordpress.org/core/checksums/1.0/?version=' . rawurlencode( (string) $wp_version ) . '&locale=' . rawurlencode( $locale ) );
			if ( $res['ok'] && isset( $res['data']['checksums'] ) && is_array( $res['data']['checksums'] ) && $res['data']['checksums'] ) {
				$sums = array();
				foreach ( $res['data']['checksums'] as $path => $md5 ) {
					if ( 0 === strpos( (string) $path, 'wp-content/' ) ) {
						continue;
					}
					$sums[ (string) $path ] = is_array( $md5 ) ? array_map( 'strval', $md5 ) : (string) $md5;
				}
				set_transient( $key, $sums, DAY_IN_SECONDS );
				return array(
					'ok'     => true,
					'sums'   => $sums,
					'error'  => '',
					'locale' => $locale,
				);
			}
			if ( ! empty( $res['error'] ) && 'external_disabled' === $res['error'] ) {
				break;
			}
		}
		return array(
			'ok'     => false,
			'sums'   => array(),
			'error'  => isset( $res['error'] ) ? (string) $res['error'] : 'unavailable',
			'locale' => '',
		);
	}

	/**
	 * Official plugin checksums (md5 per path), or null when the plugin/version is not published.
	 *
	 * @param string $slug    Slug.
	 * @param string $version Version.
	 * @return array|null
	 */
	public static function plugin_checksums( $slug, $version ) {
		if ( ! preg_match( Inventory::SLUG_RE, $slug ) || ! preg_match( Inventory::VERSION_RE, $version ) ) {
			return null;
		}
		$key    = 'helix_vps_' . md5( $slug . '|' . $version );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return isset( $cached['none'] ) ? null : $cached;
		}
		$res = self::get_json( 'https://downloads.wordpress.org/plugin-checksums/' . rawurlencode( $slug ) . '/' . rawurlencode( $version ) . '.json' );
		if ( ! $res['ok'] || empty( $res['data']['files'] ) || ! is_array( $res['data']['files'] ) ) {
			if ( 404 === $res['code'] || ( $res['code'] >= 200 && $res['code'] < 300 ) ) {
				set_transient( $key, array( 'none' => 1 ), DAY_IN_SECONDS );
			}
			return null;
		}
		$sums = array();
		foreach ( $res['data']['files'] as $path => $info ) {
			if ( is_array( $info ) && isset( $info['md5'] ) ) {
				$sums[ (string) $path ] = is_array( $info['md5'] ) ? array_map( 'strval', $info['md5'] ) : (string) $info['md5'];
			}
		}
		set_transient( $key, $sums, DAY_IN_SECONDS );
		return $sums;
	}
}
