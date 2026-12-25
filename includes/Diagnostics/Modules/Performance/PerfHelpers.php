<?php
/**
 * Shared helpers for the Performance module.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Performance;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;
use Helix\Helpers\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Severity/environment mapping, status, formatting and component helpers.
 */
trait PerfHelpers {

	/**
	 * Severity rank.
	 *
	 * @var array
	 */
	private static $perf_rank = array(
		'info'     => 0,
		'low'      => 1,
		'medium'   => 2,
		'high'     => 3,
		'critical' => 4,
	);

	/**
	 * Memoised plugin list.
	 *
	 * @var array|null
	 */
	private $perf_plugins = null;

	/**
	 * Statement stored in data['notice'] of every check.
	 *
	 * @return string
	 */
	protected function notice() {
		return __( 'Server-side measurements taken by this server (PHP and database timers and loopback requests to the site itself). They are not a Lighthouse score or Core Web Vitals field data; real visitors also depend on their network, device, CDN and browser cache.', 'helix' );
	}

	/**
	 * Whether this is a local installation.
	 *
	 * @return bool
	 */
	protected function is_local() {
		return Environment::is_local();
	}

	/**
	 * Severity for a hosting-dependent finding: information only on local installations.
	 *
	 * @param string $severity Severity on a real server.
	 * @return string
	 */
	protected function host_sev( $severity ) {
		return $this->is_local() ? 'info' : $severity;
	}

	/**
	 * Confidence matching host_sev().
	 *
	 * @param string $confidence Confidence on a real server.
	 * @return string
	 */
	protected function host_conf( $confidence ) {
		return $this->is_local() ? 'informational' : $confidence;
	}

	/**
	 * Note appended to hosting-dependent descriptions on local installations.
	 *
	 * @return string
	 */
	protected function local_note() {
		return $this->is_local() ? ' ' . __( 'This is a local development installation, where hosting-level caching, compression and server speed differ from the live server, so this is reported for information only. Run the same check on the live site.', 'helix' ) : '';
	}

	/**
	 * Set the status of a result from its findings.
	 *
	 * @param CheckResult $r    Result.
	 * @param string      $none Status when there are no findings.
	 * @return CheckResult
	 */
	protected function status_from_findings( CheckResult $r, $none = 'pass' ) {
		$worst = -1;
		foreach ( $r->get_findings() as $f ) {
			$sev   = $f->get_severity();
			$worst = max( $worst, isset( self::$perf_rank[ $sev ] ) ? self::$perf_rank[ $sev ] : 0 );
		}
		if ( $worst >= 3 ) {
			return $r->status( 'fail' );
		}
		if ( $worst >= 1 ) {
			return $r->status( 'warn' );
		}
		if ( 0 === $worst ) {
			return $r->status( 'info' );
		}
		return $r->status( $none );
	}

	/**
	 * Stable fingerprint parts (digits spelled out so the normaliser keeps them distinct).
	 *
	 * @param array $parts Parts.
	 * @return array
	 */
	protected function fp( array $parts ) {
		$map = array();
		foreach ( range( 0, 9 ) as $d ) {
			$map[ (string) $d ] = '~' . chr( 97 + $d );
		}
		$out = array( 'performance' );
		foreach ( $parts as $part ) {
			$out[] = strtr( strtolower( (string) $part ), $map );
		}
		return $out;
	}

	/**
	 * Human size.
	 *
	 * @param int|float $bytes Bytes.
	 * @return string
	 */
	protected function size( $bytes ) {
		return Environment::format_bytes( (int) $bytes );
	}

	/**
	 * Human milliseconds.
	 *
	 * @param float $ms Milliseconds.
	 * @return string
	 */
	protected function ms( $ms ) {
		$ms = (float) $ms;
		if ( $ms >= 1000 ) {
			/* translators: %s: seconds */
			return sprintf( __( '%s s', 'helix' ), number_format_i18n( $ms / 1000, 2 ) );
		}
		/* translators: %s: milliseconds */
		return sprintf( __( '%s ms', 'helix' ), number_format_i18n( $ms, $ms < 10 ? 2 : 0 ) );
	}

	/**
	 * URL shown in evidence: relative to the home URL for local URLs.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	protected function short_url( $url ) {
		$url  = (string) $url;
		$home = untrailingslashit( home_url() );
		if ( 0 === strpos( $url, $home ) ) {
			$rest = substr( $url, strlen( $home ) );
			return '' === $rest ? '/' : $rest;
		}
		return strlen( $url ) > 200 ? substr( $url, 0, 197 ) . '...' : $url;
	}

	/**
	 * Component (plugin, theme, core, uploads, external) a URL belongs to.
	 *
	 * @param string $url  URL.
	 * @param string $file Resolved local file ('' if none).
	 * @return array type, slug, label.
	 */
	protected function component_for_url( $url, $file = '' ) {
		$host = PageAnalyzer::host( $url );
		if ( '' !== $host && ! PageAnalyzer::is_own_host( $host ) ) {
			return array(
				'type'  => 'other',
				'slug'  => $host,
				'label' => $host,
			);
		}
		$comp = array(
			'type' => 'other',
			'slug' => '',
		);
		if ( '' !== $file ) {
			$comp = Environment::component_for_path( $file );
		} else {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			if ( preg_match( '#/plugins/([^/]+)/#', $path, $m ) ) {
				$comp = array(
					'type' => 'plugin',
					'slug' => $m[1],
				);
			} elseif ( preg_match( '#/themes/([^/]+)/#', $path, $m ) ) {
				$comp = array(
					'type' => 'theme',
					'slug' => $m[1],
				);
			} elseif ( false !== strpos( $path, '/wp-includes/' ) || false !== strpos( $path, '/wp-admin/' ) ) {
				$comp = array(
					'type' => 'core',
					'slug' => 'wordpress',
				);
			} elseif ( false !== strpos( $path, '/uploads/' ) ) {
				$comp = array(
					'type' => 'uploads',
					'slug' => '',
				);
			}
		}
		$comp['label'] = $this->component_label( $comp['type'], $comp['slug'] );
		return $comp;
	}

	/**
	 * Human label of a component.
	 *
	 * @param string $type Type.
	 * @param string $slug Slug.
	 * @return string
	 */
	protected function component_label( $type, $slug ) {
		switch ( $type ) {
			case 'plugin':
			case 'mu-plugin':
				if ( null === $this->perf_plugins ) {
					if ( ! function_exists( 'get_plugins' ) ) {
						require_once ABSPATH . 'wp-admin/includes/plugin.php';
					}
					$this->perf_plugins = (array) get_plugins();
				}
				foreach ( $this->perf_plugins as $file => $data ) {
					if ( strtok( (string) $file, '/' ) === $slug && ! empty( $data['Name'] ) ) {
						/* translators: %s: plugin name */
						return sprintf( __( 'Plugin: %s', 'helix' ), wp_strip_all_tags( $data['Name'] ) );
					}
				}
				/* translators: %s: plugin folder */
				return sprintf( __( 'Plugin: %s', 'helix' ), $slug );
			case 'theme':
				$theme = wp_get_theme( $slug );
				/* translators: %s: theme name */
				return sprintf( __( 'Theme: %s', 'helix' ), $theme->exists() ? wp_strip_all_tags( $theme->get( 'Name' ) ) : $slug );
			case 'core':
				return __( 'WordPress core', 'helix' );
			case 'uploads':
				return __( 'Media library (uploads)', 'helix' );
			case 'dropin':
				/* translators: %s: drop-in file */
				return sprintf( __( 'Drop-in: %s', 'helix' ), $slug );
			default:
				return '' !== $slug ? $slug : __( 'Other', 'helix' );
		}
	}

	/**
	 * Finding source type for a component type.
	 *
	 * @param string $type Component type.
	 * @return string
	 */
	protected function source_type( $type ) {
		$map = array(
			'plugin'    => 'plugin',
			'mu-plugin' => 'mu-plugin',
			'theme'     => 'theme',
			'core'      => 'core',
			'dropin'    => 'dropin',
		);
		return isset( $map[ $type ] ) ? $map[ $type ] : 'other';
	}

	/**
	 * Whether the developer of a component is needed to change it.
	 *
	 * @param string $type Component type.
	 * @return bool
	 */
	protected function needs_developer( $type ) {
		return in_array( $type, array( 'plugin', 'mu-plugin', 'theme', 'core', 'dropin' ), true );
	}

	/**
	 * Cache lifetime in seconds from response headers (null when none is declared).
	 *
	 * @param array $headers Lowercase headers.
	 * @return int|null
	 */
	protected function cache_lifetime( array $headers ) {
		$cc = isset( $headers['cache-control'] ) ? strtolower( (string) $headers['cache-control'] ) : '';
		if ( '' !== $cc ) {
			if ( preg_match( '/(?:^|[,\s])(no-store|no-cache)(?:[,\s=]|$)/', $cc ) ) {
				return 0;
			}
			if ( preg_match( '/(?:^|[,\s])max-age\s*=\s*"?(\d+)/', $cc, $m ) ) {
				return (int) $m[1];
			}
		}
		if ( ! empty( $headers['expires'] ) ) {
			$expires = strtotime( (string) $headers['expires'] );
			$date    = ! empty( $headers['date'] ) ? strtotime( (string) $headers['date'] ) : time();
			if ( false === $expires ) {
				return 0;
			}
			return max( 0, (int) $expires - (int) ( false === $date ? time() : $date ) );
		}
		return null;
	}

	/**
	 * Human duration in seconds.
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	protected function duration( $seconds ) {
		$seconds = (int) $seconds;
		if ( $seconds <= 0 ) {
			return __( 'none', 'helix' );
		}
		if ( $seconds >= DAY_IN_SECONDS ) {
			/* translators: %s: number of days */
			return sprintf( _n( '%s day', '%s days', (int) floor( $seconds / DAY_IN_SECONDS ), 'helix' ), number_format_i18n( floor( $seconds / DAY_IN_SECONDS ) ) );
		}
		if ( $seconds >= HOUR_IN_SECONDS ) {
			/* translators: %s: number of hours */
			return sprintf( _n( '%s hour', '%s hours', (int) floor( $seconds / HOUR_IN_SECONDS ), 'helix' ), number_format_i18n( floor( $seconds / HOUR_IN_SECONDS ) ) );
		}
		/* translators: %s: number of seconds */
		return sprintf( _n( '%s second', '%s seconds', $seconds, 'helix' ), number_format_i18n( $seconds ) );
	}

	/**
	 * Median of a list of numbers.
	 *
	 * @param float[] $values Values.
	 * @return float
	 */
	protected function median( array $values ) {
		if ( empty( $values ) ) {
			return 0.0;
		}
		sort( $values );
		$n   = count( $values );
		$mid = (int) floor( $n / 2 );
		return $n % 2 ? (float) $values[ $mid ] : ( $values[ $mid - 1 ] + $values[ $mid ] ) / 2;
	}
}
