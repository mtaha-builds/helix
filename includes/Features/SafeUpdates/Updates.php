<?php
/**
 * Available updates with a heuristic risk estimate.
 *
 * Reads only the update data WordPress already keeps (update_plugins / update_themes /
 * update_core site transients). Nothing is fetched unless the user asks for a refresh and
 * "external checks" is on.
 *
 * @package Helix
 */

namespace Helix\Features\SafeUpdates;

use Helix\Helpers\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Update list.
 */
final class Updates {

	/**
	 * Load admin includes needed for plugin/theme data.
	 *
	 * @return void
	 */
	public static function includes() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'get_core_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}
	}

	/**
	 * Vulnerabilities from other features (helix_component_vulnerabilities), indexed by slug.
	 *
	 * @return array slug => list
	 */
	private static function vulns() {
		$raw = apply_filters( 'helix_component_vulnerabilities', array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $v ) {
			if ( ! is_array( $v ) ) {
				continue;
			}
			$slug = '';
			foreach ( array( 'slug', 'component' ) as $k ) {
				if ( ! empty( $v[ $k ] ) ) {
					$slug = sanitize_key( (string) $v[ $k ] );
					break;
				}
			}
			if ( '' !== $slug ) {
				$out[ $slug ][] = array(
					'title'    => isset( $v['title'] ) ? (string) $v['title'] : '',
					'severity' => isset( $v['severity'] ) ? (string) $v['severity'] : '',
					'fixed_in' => isset( $v['fixed_in'] ) ? (string) $v['fixed_in'] : '',
				);
			}
		}
		return $out;
	}

	/**
	 * Semver-ish jump between two versions.
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 * @return string major|minor|patch|unknown
	 */
	public static function jump( $from, $to ) {
		$a = array_map( 'intval', explode( '.', preg_replace( '/[^0-9.].*$/', '', (string) $from ) ) );
		$b = array_map( 'intval', explode( '.', preg_replace( '/[^0-9.].*$/', '', (string) $to ) ) );
		if ( ! $a || ! $b || '' === (string) $from || '' === (string) $to ) {
			return 'unknown';
		}
		$a = array_pad( $a, 3, 0 );
		$b = array_pad( $b, 3, 0 );
		if ( $b[0] !== $a[0] ) {
			return 'major';
		}
		if ( $b[1] !== $a[1] ) {
			return 'minor';
		}
		return 'patch';
	}

	/**
	 * Risk from facts. Honest heuristic: "estimated".
	 *
	 * @param array $f jump, tested, requires_php, requires_wp, vulns, active.
	 * @return array level, score, reasons[]
	 */
	public static function risk( array $f ) {
		global $wp_version;
		$score   = 0;
		$reasons = array();
		if ( 'major' === $f['jump'] ) {
			$score    += 3;
			$reasons[] = array(
				'tone' => 'warning',
				'text' => __( 'Major version jump: behaviour may change.', 'helix' ),
			);
		} elseif ( 'minor' === $f['jump'] ) {
			$score    += 1;
			$reasons[] = array(
				'tone' => 'neutral',
				'text' => __( 'Minor version: new features, usually compatible.', 'helix' ),
			);
		} elseif ( 'patch' === $f['jump'] ) {
			$reasons[] = array(
				'tone' => 'success',
				'text' => __( 'Patch release: usually fixes only.', 'helix' ),
			);
		} else {
			$score    += 1;
			$reasons[] = array(
				'tone' => 'neutral',
				'text' => __( 'Version numbers are not comparable.', 'helix' ),
			);
		}
		if ( ! empty( $f['tested'] ) ) {
			$wp_short = implode( '.', array_slice( explode( '.', $wp_version ), 0, 2 ) );
			if ( version_compare( $f['tested'], $wp_short, '<' ) ) {
				$score    += 1;
				/* translators: 1: tested up to version, 2: WordPress version */
				$reasons[] = array(
					'tone' => 'warning',
					'text' => sprintf( __( 'Tested up to WordPress %1$s; this site runs %2$s.', 'helix' ), $f['tested'], $wp_version ),
				);
			}
		} elseif ( 'plugin' === $f['kind'] ) {
			$reasons[] = array(
				'tone' => 'neutral',
				'text' => __( 'No "tested up to" information.', 'helix' ),
			);
		}
		if ( ! empty( $f['requires_php'] ) && version_compare( PHP_VERSION, $f['requires_php'], '<' ) ) {
			$score    += 10;
			/* translators: 1: required PHP, 2: current PHP */
			$reasons[] = array(
				'tone' => 'danger',
				'text' => sprintf( __( 'Needs PHP %1$s; this server runs %2$s. The update will not work.', 'helix' ), $f['requires_php'], PHP_VERSION ),
			);
		}
		if ( ! empty( $f['requires_wp'] ) && version_compare( $wp_version, $f['requires_wp'], '<' ) ) {
			$score    += 10;
			/* translators: %s: required WordPress version */
			$reasons[] = array(
				'tone' => 'danger',
				'text' => sprintf( __( 'Needs WordPress %s or newer.', 'helix' ), $f['requires_wp'] ),
			);
		}
		if ( ! empty( $f['active'] ) ) {
			$score    += 1;
			$reasons[] = array(
				'tone' => 'neutral',
				'text' => __( 'Active: a problem would show on the site.', 'helix' ),
			);
		} else {
			$reasons[] = array(
				'tone' => 'success',
				'text' => __( 'Inactive: updating does not change the running site.', 'helix' ),
			);
		}
		if ( ! empty( $f['vulns'] ) ) {
			$reasons[] = array(
				'tone' => 'danger',
				'text' => __( 'The installed version has a known vulnerability. Updating is recommended.', 'helix' ),
			);
		}
		$level = $score >= 10 ? 'blocked' : ( $score >= 4 ? 'high' : ( $score >= 2 ? 'medium' : 'low' ) );
		return array(
			'level'   => $level,
			'score'   => $score,
			'reasons' => $reasons,
		);
	}

	/**
	 * All available updates.
	 *
	 * @param bool $with_env Include the environment probe (get_filesystem_method writes a temp file; skip it in scans).
	 * @return array items, checked_at, environment.
	 */
	public static function available( $with_env = true ) {
		self::includes();
		$vulns   = self::vulns();
		$items   = array();
		$plugins = get_site_transient( 'update_plugins' );
		$all     = get_plugins();
		$checked = 0;
		if ( is_object( $plugins ) ) {
			$checked = isset( $plugins->last_checked ) ? (int) $plugins->last_checked : 0;
			foreach ( (array) ( isset( $plugins->response ) ? $plugins->response : array() ) as $file => $u ) {
				$u = (array) $u;
				if ( ! isset( $all[ $file ] ) || empty( $u['new_version'] ) ) {
					continue;
				}
				$slug   = isset( $u['slug'] ) ? sanitize_key( (string) $u['slug'] ) : sanitize_key( dirname( $file ) );
				$from   = (string) $all[ $file ]['Version'];
				$to     = (string) $u['new_version'];
				$active = is_plugin_active( $file );
				$v      = isset( $vulns[ $slug ] ) ? $vulns[ $slug ] : array();
				$facts  = array(
					'kind'         => 'plugin',
					'jump'         => self::jump( $from, $to ),
					'tested'       => isset( $u['tested'] ) ? (string) $u['tested'] : '',
					'requires_php' => isset( $u['requires_php'] ) ? (string) $u['requires_php'] : '',
					'requires_wp'  => isset( $u['requires'] ) ? (string) $u['requires'] : '',
					'vulns'        => $v,
					'active'       => $active,
				);
				$items[] = array(
					'kind'          => 'plugin',
					'target'        => (string) $file,
					'slug'          => $slug,
					'name'          => wp_strip_all_tags( (string) $all[ $file ]['Name'] ),
					'from'          => $from,
					'to'            => $to,
					'active'        => $active,
					'jump'          => $facts['jump'],
					'tested'        => $facts['tested'],
					'requires_php'  => $facts['requires_php'],
					'requires_wp'   => $facts['requires_wp'],
					'vulns'         => $v,
					'has_package'   => ! empty( $u['package'] ),
					'changelog_url' => self::changelog_url( 'plugin', $slug, $u ),
					'risk'          => self::risk( $facts ),
				);
			}
		}
		$themes = get_site_transient( 'update_themes' );
		if ( is_object( $themes ) ) {
			$checked = max( $checked, isset( $themes->last_checked ) ? (int) $themes->last_checked : 0 );
			$current = get_stylesheet();
			$parent  = get_template();
			foreach ( (array) ( isset( $themes->response ) ? $themes->response : array() ) as $slug => $u ) {
				$u     = (array) $u;
				$theme = wp_get_theme( $slug );
				if ( ! $theme->exists() || empty( $u['new_version'] ) ) {
					continue;
				}
				$from   = (string) $theme->get( 'Version' );
				$to     = (string) $u['new_version'];
				$active = in_array( $slug, array( $current, $parent ), true );
				$key    = sanitize_key( $slug );
				$v      = isset( $vulns[ $key ] ) ? $vulns[ $key ] : array();
				$facts  = array(
					'kind'         => 'theme',
					'jump'         => self::jump( $from, $to ),
					'tested'       => '',
					'requires_php' => isset( $u['requires_php'] ) ? (string) $u['requires_php'] : '',
					'requires_wp'  => isset( $u['requires'] ) ? (string) $u['requires'] : '',
					'vulns'        => $v,
					'active'       => $active,
				);
				$items[] = array(
					'kind'          => 'theme',
					'target'        => (string) $slug,
					'slug'          => $key,
					'name'          => wp_strip_all_tags( (string) $theme->get( 'Name' ) ),
					'from'          => $from,
					'to'            => $to,
					'active'        => $active,
					'jump'          => $facts['jump'],
					'tested'        => '',
					'requires_php'  => $facts['requires_php'],
					'requires_wp'   => $facts['requires_wp'],
					'vulns'         => $v,
					'has_package'   => ! empty( $u['package'] ),
					'changelog_url' => self::changelog_url( 'theme', $key, $u ),
					'risk'          => self::risk( $facts ),
				);
			}
		}
		usort(
			$items,
			static function ( $a, $b ) {
				$va = empty( $a['vulns'] ) ? 0 : 1;
				$vb = empty( $b['vulns'] ) ? 0 : 1;
				if ( $va !== $vb ) {
					return $vb - $va;
				}
				return strcasecmp( $a['name'], $b['name'] );
			}
		);
		return array(
			'items'       => $items,
			'checked_at'  => $checked ? gmdate( 'c', $checked ) : null,
			'core'        => self::core(),
			'environment' => $with_env ? self::environment() : null,
		);
	}

	/**
	 * Core update (informational on WordPress.com; Helix never updates core).
	 *
	 * @return array
	 */
	private static function core() {
		global $wp_version;
		$out     = array(
			'current'     => $wp_version,
			'available'   => null,
			'host_managed' => Http::is_wpcom(),
		);
		$updates = function_exists( 'get_core_updates' ) ? get_core_updates( array( 'dismissed' => false ) ) : array();
		foreach ( (array) $updates as $u ) {
			if ( is_object( $u ) && isset( $u->response ) && 'upgrade' === $u->response && ! empty( $u->current ) ) {
				$out['available'] = (string) $u->current;
				break;
			}
		}
		return $out;
	}

	/**
	 * Changelog link (not fetched).
	 *
	 * @param string $kind Kind.
	 * @param string $slug Slug.
	 * @param array  $u    Update data.
	 * @return string
	 */
	private static function changelog_url( $kind, $slug, array $u ) {
		if ( ! empty( $u['url'] ) && wp_http_validate_url( (string) $u['url'] ) ) {
			$url = (string) $u['url'];
			if ( 'plugin' === $kind && false !== strpos( $url, 'wordpress.org/plugins/' ) ) {
				return trailingslashit( $url ) . '#developers';
			}
			return $url;
		}
		return '';
	}

	/**
	 * What the server allows.
	 *
	 * @return array
	 */
	public static function environment() {
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$method = get_filesystem_method( array(), WP_PLUGIN_DIR );
		$mods   = ! ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS );
		return array(
			'wpcom'           => Http::is_wpcom(),
			'local'           => Http::is_local(),
			'fs_method'       => $method,
			'fs_direct'       => 'direct' === $method,
			'file_mods'       => $mods,
			'zip'             => class_exists( 'ZipArchive' ),
			'external_checks' => (bool) \Helix\Core\Settings::get( 'external_checks' ),
			'can_update'      => $mods && 'direct' === $method && class_exists( 'ZipArchive' ) && current_user_can( 'update_plugins' ),
			'php'             => PHP_VERSION,
		);
	}

	/**
	 * Find one available update.
	 *
	 * @param string $kind   plugin|theme.
	 * @param string $target Plugin file or theme stylesheet.
	 * @return array|null
	 */
	public static function find( $kind, $target ) {
		$all = self::available();
		foreach ( $all['items'] as $item ) {
			if ( $item['kind'] === $kind && $item['target'] === $target ) {
				return $item;
			}
		}
		return null;
	}
}
