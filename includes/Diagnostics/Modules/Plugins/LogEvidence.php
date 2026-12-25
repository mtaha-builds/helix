<?php
/**
 * Error-log evidence for the plugins and themes modules.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules\Plugins;

use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Reads grouped errors from Helix\Errors\LogReader (when available) and
 * derives per-component roll-ups and conflict evidence.
 */
final class LogEvidence {

	/**
	 * LogReader class name.
	 */
	const READER = 'Helix\\Errors\\LogReader';

	/**
	 * Whether the log reader exists.
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( self::READER ) && method_exists( self::READER, 'groups' );
	}

	/**
	 * Read the log through LogReader (resumable across steps of one scan).
	 *
	 * Returns null when the reader is unavailable or failed, else
	 * [ complete (bool), groups (normalised), limitations (string[]) ].
	 * Each normalised group: type, class (fatal|warning|notice|deprecated|database|other),
	 * message, file, line, count, first_seen, last_seen, component{type,slug},
	 * related{file,line,component}|null, trace_components (list of components).
	 *
	 * @param ScanContext $ctx Context.
	 * @return array|null
	 */
	public static function read( ScanContext $ctx ) {
		if ( ! self::available() ) {
			return null;
		}
		return $ctx->cache(
			'pt_log_read',
			static function () use ( $ctx ) {
				$class    = self::READER;
				$complete = true;
				$notes    = array();
				try {
					if ( method_exists( $class, 'result' ) ) {
						$res      = call_user_func( array( $class, 'result' ), $ctx, max( 0.5, min( 2.0, $ctx->time_left() - 0.5 ) ) );
						$raw      = isset( $res['groups'] ) ? $res['groups'] : array();
						$complete = ! isset( $res['complete'] ) || ! empty( $res['complete'] );
						$notes    = isset( $res['limitations'] ) && is_array( $res['limitations'] ) ? $res['limitations'] : array();
					} else {
						$method = new \ReflectionMethod( $class, 'groups' );
						if ( $method->isStatic() ) {
							$raw = call_user_func( array( $class, 'groups' ), $ctx );
						} else {
							$reader = new $class();
							$raw    = $reader->groups( $ctx );
						}
					}
				} catch ( \Throwable $e ) {
					return null;
				}
				if ( ! is_array( $raw ) ) {
					return null;
				}
				$out = array();
				foreach ( $raw as $group ) {
					if ( is_array( $group ) ) {
						$out[] = self::normalise( $group );
					}
				}
				return array(
					'complete'    => $complete,
					'groups'      => $out,
					'limitations' => array_values( array_filter( array_map( 'strval', $notes ) ) ),
				);
			}
		);
	}

	/**
	 * Grouped errors only (null when unavailable).
	 *
	 * @param ScanContext $ctx Context.
	 * @return array|null
	 */
	public static function groups( ScanContext $ctx ) {
		$read = self::read( $ctx );
		return null === $read ? null : $read['groups'];
	}

	/**
	 * Normalise one group.
	 *
	 * @param array $group Raw group.
	 * @return array
	 */
	private static function normalise( array $group ) {
		$type    = isset( $group['type'] ) ? strtolower( (string) $group['type'] ) : '';
		$message = isset( $group['message'] ) ? (string) $group['message'] : '';
		$file    = isset( $group['file'] ) ? (string) $group['file'] : '';
		$comp    = isset( $group['component'] ) && is_array( $group['component'] ) ? $group['component'] : array();
		if ( empty( $comp['type'] ) && '' !== $file ) {
			$comp = Environment::component_for_path( $file );
		}
		$related = null;
		if ( ! empty( $group['related'] ) && is_array( $group['related'] ) && ! empty( $group['related']['file'] ) ) {
			$rc      = isset( $group['related']['component'] ) && is_array( $group['related']['component'] ) ? $group['related']['component'] : Environment::component_for_path( (string) $group['related']['file'] );
			$related = array(
				'file'      => (string) $group['related']['file'],
				'line'      => isset( $group['related']['line'] ) ? (int) $group['related']['line'] : 0,
				'component' => array(
					'type' => isset( $rc['type'] ) ? (string) $rc['type'] : 'other',
					'slug' => isset( $rc['slug'] ) ? (string) $rc['slug'] : '',
				),
			);
		}
		$trace = array();
		if ( ! empty( $group['trace_components'] ) && is_array( $group['trace_components'] ) ) {
			foreach ( $group['trace_components'] as $id ) {
				if ( is_array( $id ) && isset( $id['type'], $id['slug'] ) ) {
					$trace[] = array(
						'type' => (string) $id['type'],
						'slug' => (string) $id['slug'],
					);
				} elseif ( is_string( $id ) && false !== strpos( $id, ':' ) ) {
					list( $t, $sl ) = explode( ':', $id, 2 );
					$trace[]        = array(
						'type' => $t,
						'slug' => $sl,
					);
				}
			}
		}
		return array(
			'type'       => $type,
			'class'      => self::classify( $type, $message ),
			'message'    => $message,
			'file'       => '' === $file ? '' : Environment::relative_path( $file ),
			'line'       => isset( $group['line'] ) ? (int) $group['line'] : 0,
			'count'      => isset( $group['count'] ) ? max( 1, (int) $group['count'] ) : 1,
			'first_seen' => isset( $group['first_seen'] ) ? (string) $group['first_seen'] : '',
			'last_seen'  => isset( $group['last_seen'] ) ? (string) $group['last_seen'] : '',
			'component'  => array(
				'type' => isset( $comp['type'] ) ? (string) $comp['type'] : 'other',
				'slug' => isset( $comp['slug'] ) ? (string) $comp['slug'] : '',
			),
			'related'    => $related,
			'trace'      => $trace,
		);
	}

	/**
	 * Error class from type and message.
	 *
	 * @param string $type    Type.
	 * @param string $message Message.
	 * @return string
	 */
	public static function classify( $type, $message ) {
		$t = strtolower( $type );
		if ( false !== strpos( $t, 'javascript' ) || 'js' === $t || 'js_error' === $t ) {
			return 'javascript';
		}
		if ( false !== strpos( $t, 'fatal' ) || false !== strpos( $t, 'parse' ) || false !== strpos( $t, 'exception' ) || false !== strpos( $t, 'compile' ) || false !== strpos( $t, 'core_error' ) || false !== strpos( $t, 'recoverable' ) ) {
			return 'fatal';
		}
		if ( false !== strpos( $t, 'deprecat' ) || false !== stripos( $message, 'is deprecated' ) ) {
			return 'deprecated';
		}
		if ( false !== strpos( $t, 'database' ) || 'db' === $t ) {
			return 'database';
		}
		if ( false !== strpos( $t, 'warning' ) ) {
			return 'warning';
		}
		if ( false !== strpos( $t, 'notice' ) || false !== strpos( $t, 'strict' ) ) {
			return 'notice';
		}
		return 'other';
	}

	/**
	 * Severity for an error class.
	 *
	 * @param string $error_class Error class.
	 * @return string
	 */
	public static function severity_for( $error_class ) {
		switch ( $error_class ) {
			case 'fatal':
				return 'high';
			case 'warning':
			case 'database':
			case 'other':
				return 'medium';
			default:
				return 'low';
		}
	}

	/**
	 * Roll up groups per component slug of a component type.
	 *
	 * @param array  $groups  Normalised groups.
	 * @param string $type    plugin|theme|mu-plugin.
	 * @param array  $classes Only these classes (empty = all PHP classes).
	 * @return array slug => [ groups, occurrences, worst, by_class, first_seen, last_seen, samples ]
	 */
	public static function rollup( array $groups, $type, array $classes = array() ) {
		$out  = array();
		$rank = array(
			'deprecated' => 1,
			'notice'     => 1,
			'other'      => 2,
			'warning'    => 2,
			'database'   => 2,
			'fatal'      => 3,
		);
		foreach ( $groups as $group ) {
			if ( 'javascript' === $group['class'] || $group['component']['type'] !== $type || '' === $group['component']['slug'] ) {
				continue;
			}
			if ( $classes && ! in_array( $group['class'], $classes, true ) ) {
				continue;
			}
			$slug = $group['component']['slug'];
			if ( ! isset( $out[ $slug ] ) ) {
				$out[ $slug ] = array(
					'groups'      => 0,
					'occurrences' => 0,
					'worst'       => 'deprecated',
					'by_class'    => array(),
					'first_seen'  => '',
					'last_seen'   => '',
					'samples'     => array(),
				);
			}
			$row = &$out[ $slug ];
			++$row['groups'];
			$row['occurrences'] += $group['count'];
			if ( $rank[ $group['class'] ] > $rank[ $row['worst'] ] ) {
				$row['worst'] = $group['class'];
			}
			$row['by_class'][ $group['class'] ] = ( isset( $row['by_class'][ $group['class'] ] ) ? $row['by_class'][ $group['class'] ] : 0 ) + $group['count'];
			if ( '' !== $group['first_seen'] && ( '' === $row['first_seen'] || $group['first_seen'] < $row['first_seen'] ) ) {
				$row['first_seen'] = $group['first_seen'];
			}
			if ( '' !== $group['last_seen'] && $group['last_seen'] > $row['last_seen'] ) {
				$row['last_seen'] = $group['last_seen'];
			}
			$row['samples'][] = array(
				'class'   => $group['class'],
				'message' => self::shorten( $group['message'] ),
				'file'    => $group['file'],
				'line'    => $group['line'],
				'count'   => $group['count'],
			);
			unset( $row );
		}
		foreach ( $out as $slug => $row ) {
			usort(
				$row['samples'],
				static function ( $a, $b ) use ( $rank ) {
					$d = $rank[ $b['class'] ] - $rank[ $a['class'] ];
					return 0 !== $d ? $d : $b['count'] - $a['count'];
				}
			);
			$out[ $slug ]['samples'] = array_slice( $row['samples'], 0, 5 );
		}
		return $out;
	}

	/**
	 * Find conflict evidence in grouped errors.
	 *
	 * @param array $groups Normalised groups.
	 * @return array List of [ kind, symbol, components:[{type,slug}], confidence, group ].
	 */
	public static function conflicts( array $groups ) {
		$out = array();
		foreach ( $groups as $group ) {
			if ( 'fatal' !== $group['class'] && 'warning' !== $group['class'] ) {
				continue;
			}
			$message = $group['message'];
			$first   = $group['component'];
			$other   = null;
			$kind    = '';
			$symbol  = '';

			if ( preg_match( '/Cannot redeclare (?:function\s+)?([\w\\\\]+)\(\)(?:\s*\((?:previously )?declared in (.+?):(\d+)\))?/i', $message, $m ) ) {
				$kind   = 'redeclare_function';
				$symbol = $m[1];
				if ( ! empty( $group['related']['component']['slug'] ) ) {
					$other = $group['related']['component'];
				} elseif ( ! empty( $m[2] ) ) {
					$other = Environment::component_for_path( trim( $m[2] ) );
				} elseif ( function_exists( $symbol ) ) {
					$other = self::component_of_function( $symbol );
				}
			} elseif ( preg_match( '/Cannot (?:re)?declare (class|interface|trait|enum) ([\w\\\\]+)(?:,| because)/i', $message, $m ) ) {
				$kind   = 'redeclare_' . strtolower( $m[1] );
				$symbol = $m[2];
				$other  = ! empty( $group['related']['component']['slug'] ) ? $group['related']['component'] : self::component_of_class( $symbol );
			} elseif ( preg_match( '/Declaration of ([\w\\\\]+)::(\w+)\(.*?\) must be compatible with ([\w\\\\]+)::(\w+)\(/i', $message, $m ) ) {
				$kind   = 'incompatible_declaration';
				$symbol = $m[3] . '::' . $m[4];
				$other  = self::component_of_class( $m[3] );
			} else {
				if ( 'fatal' !== $group['class'] ) {
					continue;
				}
				// Generic: a fatal error that names files of two different extensions.
				$components = self::components_in( $message . ' ' . $group['file'] );
				foreach ( array_merge( array( $group['component'] ), $group['trace'] ) as $comp ) {
					if ( in_array( $comp['type'], array( 'plugin', 'theme', 'mu-plugin' ), true ) && '' !== $comp['slug'] ) {
						$components[ self::comp_key( $comp ) ] = $comp;
					}
				}
				if ( count( $components ) >= 2 ) {
					$out[] = array(
						'kind'       => 'multi_component_fatal',
						'symbol'     => '',
						'components' => array_values( $components ),
						'confidence' => 'possible',
						'group'      => $group,
					);
				}
				continue;
			}

			if ( ! in_array( $first['type'], array( 'plugin', 'theme', 'mu-plugin' ), true ) ) {
				// Declared in core or unknown file; only interesting if the other side is an extension.
				if ( ! $other || ! in_array( $other['type'], array( 'plugin', 'theme', 'mu-plugin' ), true ) ) {
					continue;
				}
			}
			$components = array( self::comp_key( $first ) => $first );
			if ( $other && '' !== $other['slug'] && in_array( $other['type'], array( 'plugin', 'theme', 'mu-plugin', 'core' ), true ) ) {
				$components[ self::comp_key( $other ) ] = array(
					'type' => $other['type'],
					'slug' => $other['slug'],
				);
			}
			$out[] = array(
				'kind'       => $kind,
				'symbol'     => $symbol,
				'components' => array_values( $components ),
				'confidence' => count( $components ) >= 2 ? 'likely' : 'possible',
				'group'      => $group,
			);
		}
		return $out;
	}

	/**
	 * Distinct extension components referenced by paths inside a text.
	 *
	 * @param string $text Text.
	 * @return array key => component.
	 */
	public static function components_in( $text ) {
		$out = array();
		if ( preg_match_all( '#((?:[A-Za-z]:)?[\\\\/]?[^\s:\'"()\[\]]*?(?:plugins|themes|mu-plugins)[\\\\/][^\s:\'"()\[\]]+)#', (string) $text, $m ) ) {
			foreach ( $m[1] as $path ) {
				$comp = Environment::component_for_path( $path );
				if ( in_array( $comp['type'], array( 'plugin', 'theme', 'mu-plugin' ), true ) && '' !== $comp['slug'] ) {
					$out[ self::comp_key( $comp ) ] = $comp;
				}
			}
		}
		return $out;
	}

	/**
	 * Component of an already-declared class/interface/trait (no autoloading).
	 *
	 * @param string $name Class name.
	 * @return array|null
	 */
	private static function component_of_class( $name ) {
		$name = ltrim( $name, '\\' );
		if ( ! class_exists( $name, false ) && ! interface_exists( $name, false ) && ! trait_exists( $name, false ) ) {
			return null;
		}
		try {
			$ref  = new \ReflectionClass( $name );
			$file = $ref->getFileName();
		} catch ( \Throwable $e ) {
			return null;
		}
		return $file ? Environment::component_for_path( $file ) : null;
	}

	/**
	 * Component of a declared function.
	 *
	 * @param string $name Function.
	 * @return array|null
	 */
	private static function component_of_function( $name ) {
		try {
			$ref  = new \ReflectionFunction( $name );
			$file = $ref->getFileName();
		} catch ( \Throwable $e ) {
			return null;
		}
		return $file ? Environment::component_for_path( $file ) : null;
	}

	/**
	 * Key for a component.
	 *
	 * @param array $comp Component.
	 * @return string
	 */
	public static function comp_key( array $comp ) {
		return ( isset( $comp['type'] ) ? $comp['type'] : 'other' ) . ':' . ( isset( $comp['slug'] ) ? $comp['slug'] : '' );
	}

	/**
	 * Shorten a message for evidence.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	public static function shorten( $message ) {
		$message = trim( preg_replace( '/\s+/', ' ', (string) $message ) );
		return strlen( $message ) > 300 ? substr( $message, 0, 297 ) . '...' : $message;
	}

	/**
	 * Standard limitation note for log-based checks.
	 *
	 * @return string
	 */
	public static function limitation() {
		return __( 'Based on the error log entries Helix can read (within the configured read limit). Errors that were never logged, were logged elsewhere or were rotated away are not visible, so an empty result does not prove the absence of errors.', 'helix' );
	}

	/**
	 * Limitation note when the reader is missing.
	 *
	 * @return string
	 */
	public static function unavailable() {
		return __( 'The error-log reader is not available in this installation, so log-based evidence could not be collected.', 'helix' );
	}
}
