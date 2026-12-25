<?php
/**
 * Sensitive data redaction.
 *
 * @package Helix
 */

namespace Helix\Security;

defined( 'ABSPATH' ) || exit;

/**
 * Recursively removes secrets and absolute paths from arrays and strings.
 *
 * Options for redact():
 * - emails (bool, default false): mask e-mail addresses as a***@domain.
 * - paths  (bool, default true):  make absolute paths relative to ABSPATH.
 */
final class Redactor {

	/**
	 * Replacement text.
	 */
	const MASK = '[REDACTED]';

	/**
	 * Maximum recursion depth.
	 */
	const MAX_DEPTH = 24;

	/**
	 * Key tokens whose string values are always secret.
	 *
	 * @var string[]
	 */
	const STRONG_TOKENS = array(
		'password',
		'passwd',
		'pass',
		'pwd',
		'secret',
		'token',
		'tokens',
		'salt',
		'cookie',
		'cookies',
		'session',
		'sessions',
		'authorization',
		'private',
		'credential',
		'credentials',
		'nonce',
		'apikey',
		'passphrase',
	);

	/**
	 * Substrings of the compacted key (separators removed) that are always secret.
	 *
	 * @var string[]
	 */
	const STRONG_COMPACT = array(
		'password',
		'passwd',
		'secret',
		'apikey',
		'privatekey',
		'authkey',
		'accesskey',
		'smtppass',
		'dbpassword',
		'credential',
		'authorization',
		'sessiontoken',
		'accesstoken',
		'refreshtoken',
	);

	/**
	 * Cached value patterns.
	 *
	 * @var array|null
	 */
	private static $patterns = null;

	/**
	 * Cached literal secrets.
	 *
	 * @var string[]|null
	 */
	private static $literals = null;

	/**
	 * Redact any value.
	 *
	 * @param mixed $value Value.
	 * @param array $opts  Options.
	 * @return mixed
	 */
	public static function redact( $value, array $opts = array() ) {
		$opts = array_merge(
			array(
				'emails' => false,
				'paths'  => true,
			),
			$opts
		);
		return self::walk( $value, $opts, 0, false );
	}

	/**
	 * Redact a string.
	 *
	 * @param string $text Text.
	 * @param array  $opts Options.
	 * @return string
	 */
	public static function redact_string( $text, array $opts = array() ) {
		$opts = array_merge(
			array(
				'emails' => false,
				'paths'  => true,
			),
			$opts
		);
		return self::string( (string) $text, $opts );
	}

	/**
	 * Mask an email address (a***@domain).
	 *
	 * @param string $email Email.
	 * @return string
	 */
	public static function mask_email( $email ) {
		return (string) preg_replace_callback(
			'/([A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]*@([A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*\.[A-Za-z]{2,})/',
			static function ( $m ) {
				return $m[1] . '***@' . $m[2];
			},
			(string) $email
		);
	}

	/**
	 * Whether a key name denotes a secret, given its value.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	public static function is_sensitive_key( $key, $value = null ) {
		$key = (string) $key;
		if ( '' === $key ) {
			return false;
		}
		// Split camelCase and separators into tokens.
		$spaced  = strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1 $2', $key ) );
		$tokens  = preg_split( '/[^a-z0-9]+/', $spaced, -1, PREG_SPLIT_NO_EMPTY );
		$tokens  = is_array( $tokens ) ? $tokens : array();
		$compact = implode( '', $tokens );

		foreach ( $tokens as $token ) {
			if ( in_array( $token, self::STRONG_TOKENS, true ) ) {
				return true;
			}
		}
		foreach ( self::STRONG_COMPACT as $needle ) {
			if ( false !== strpos( $compact, $needle ) ) {
				return true;
			}
		}
		if ( in_array( 'auth', $tokens, true ) && is_string( $value ) && '' !== $value ) {
			return true;
		}
		if ( ( in_array( 'key', $tokens, true ) || in_array( 'keys', $tokens, true ) ) && is_string( $value ) && self::looks_like_key( $value ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Whether a string looks like a secret key (long, no spaces, mixed characters).
	 *
	 * @param string $value Value.
	 * @return bool
	 */
	public static function looks_like_key( $value ) {
		$value = trim( (string) $value );
		if ( strlen( $value ) < 16 || preg_match( '/\s/', $value ) ) {
			return false;
		}
		if ( preg_match( '#^(https?:)?//#i', $value ) || preg_match( '#^[\w\-]+(/[\w\-.]+)+$#', $value ) ) {
			return false; // URLs and paths.
		}
		$classes  = 0;
		$classes += preg_match( '/[a-z]/', $value ) ? 1 : 0;
		$classes += preg_match( '/[A-Z]/', $value ) ? 1 : 0;
		$classes += preg_match( '/[0-9]/', $value ) ? 1 : 0;
		$classes += preg_match( '/[^A-Za-z0-9]/', $value ) ? 1 : 0;
		return ( $classes >= 2 && preg_match( '/[0-9]/', $value ) ) || $classes >= 3;
	}

	/**
	 * Recursive walker.
	 *
	 * @param mixed $value Value.
	 * @param array $opts  Options.
	 * @param int   $depth Depth.
	 * @param bool  $force Redact every string leaf.
	 * @return mixed
	 */
	private static function walk( $value, array $opts, $depth, $force ) {
		if ( $depth > self::MAX_DEPTH ) {
			return self::MASK;
		}
		if ( is_object( $value ) ) {
			if ( $value instanceof \JsonSerializable ) {
				$value = $value->jsonSerialize();
			} else {
				$value = get_object_vars( $value );
			}
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$new_key = $k;
				if ( is_string( $k ) && ( false !== strpos( $k, '/' ) || false !== strpos( $k, '\\' ) ) ) {
					$new_key = self::string( $k, $opts );
				}
				$child_force = $force;
				if ( is_string( $k ) && self::is_sensitive_key( $k, $v ) ) {
					if ( is_string( $v ) ) {
						$out[ $new_key ] = '' === $v ? '' : self::MASK;
						continue;
					}
					if ( is_array( $v ) || is_object( $v ) ) {
						$child_force = true;
					}
				}
				$out[ $new_key ] = self::walk( $v, $opts, $depth + 1, $child_force );
			}
			return $out;
		}
		if ( is_string( $value ) ) {
			if ( $force ) {
				return '' === $value ? '' : self::MASK;
			}
			return self::string( $value, $opts );
		}
		return $value;
	}

	/**
	 * Literal secret values from wp-config constants.
	 *
	 * @return string[]
	 */
	private static function literals() {
		if ( null === self::$literals ) {
			self::$literals = array();
			$names          = array( 'DB_PASSWORD', 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT', 'WP_REDIS_PASSWORD', 'SMTP_PASS', 'SMTP_PASSWORD', 'WPMS_SMTP_PASS' );
			foreach ( $names as $name ) {
				if ( defined( $name ) ) {
					$v = constant( $name );
					if ( is_string( $v ) && strlen( $v ) >= 4 && 'put your unique phrase here' !== $v ) {
						self::$literals[] = $v;
					}
				}
			}
			// Longest first so overlapping values are fully replaced.
			usort(
				self::$literals,
				static function ( $a, $b ) {
					return strlen( $b ) - strlen( $a );
				}
			);
		}
		return self::$literals;
	}

	/**
	 * Value patterns: regex => replacement (string or callable).
	 *
	 * @return array
	 */
	private static function patterns() {
		if ( null !== self::$patterns ) {
			return self::$patterns;
		}
		$m = self::MASK;

		self::$patterns = array(
			// PEM private keys.
			'/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----.*?(?:-----END [A-Z0-9 ]*PRIVATE KEY-----|$)/s' => $m,
			// Headers.
			'/\b(Authorization|Proxy-Authorization|Cookie|Set-Cookie|X-Api-Key|X-Auth-Token|X-WP-Nonce)(\s*[:=]\s*)[^\r\n]+/i' => '$1$2' . $m,
			// Bearer / Basic tokens.
			'/\b(Bearer)\s+[A-Za-z0-9\-._~+\/]+=*/i'    => '$1 ' . $m,
			'/\b(Basic)\s+[A-Za-z0-9+\/]{8,}={0,2}/'    => '$1 ' . $m,
			// JWT.
			'/\beyJ[A-Za-z0-9_\-]{4,}\.[A-Za-z0-9_\-]{4,}\.[A-Za-z0-9_\-]{4,}/' => $m,
			// Password hashes.
			'/\$(?:P|H)\$[.\/0-9A-Za-z]{31}/'           => $m,
			'/\$wp\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}/' => $m,
			'/\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}/'     => $m,
			'/\$argon2(?:i|d|id)\$[^\s\'"]+/'           => $m,
			// Provider keys.
			'/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/'           => $m,
			'/\b(?:sk|rk)_(?:live|test)_[0-9A-Za-z]{10,}\b/' => $m,
			'/\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{20,}\b/' => $m,
			'/\bgithub_pat_[A-Za-z0-9_]{20,}\b/'        => $m,
			'/\bxox[abposr]-[A-Za-z0-9\-]{10,}/'        => $m,
			'/\bAIza[0-9A-Za-z\-_]{35}\b/'              => $m,
			'/\bSG\.[A-Za-z0-9_\-]{16,}\.[A-Za-z0-9_\-]{16,}\b/' => $m,
			// user:pass@ in URLs.
			'#\b([a-z][a-z0-9+.\-]*://)[^\s/@:\'"]+:[^\s/@\'"]+@#i' => '$1' . $m . '@',
			// Sensitive query parameters.
			'/([?&;](?:token|access_token|refresh_token|auth|auth_token|key|api_key|apikey|password|pass|pwd|passwd|secret|client_secret|signature|sig|session|sid|nonce|_wpnonce|private_token)=)[^&#\s"\'<>]+/i' => '$1' . $m,
			// define( 'X_PASSWORD', 'value' ).
			'/(define\s*\(\s*[\'"][A-Z0-9_]*(?:PASSWORD|PASS|SECRET|TOKEN|KEY|SALT|NONCE)[A-Z0-9_]*[\'"]\s*,\s*)([\'"])(.*?)\2/i' => '$1$2' . $m . '$2',
			// key = value / key: value / "key" => "value" for secret-named keys.
			'/(\b[A-Za-z0-9_\-]*(?:password|passwd|pwd|secret|token|api[_\-]?key|apikey|salt|private[_\-]?key|auth[_\-]?key|access[_\-]?key|client[_\-]?secret)[A-Za-z0-9_\-]*[\'"]?\s*(?:=>|=|:)\s*[\'"]?)([^\'"\s,;&<>)]+)/i' => '$1' . $m,
		);
		return self::$patterns;
	}

	/**
	 * Redact a string.
	 *
	 * @param string $text Text.
	 * @param array  $opts Options.
	 * @return string
	 */
	private static function string( $text, array $opts ) {
		if ( '' === $text ) {
			return $text;
		}

		foreach ( self::literals() as $literal ) {
			if ( false !== strpos( $text, $literal ) ) {
				$text = str_replace( $literal, self::MASK, $text );
			}
		}

		foreach ( self::patterns() as $regex => $replacement ) {
			$new = preg_replace( $regex, $replacement, $text );
			if ( is_string( $new ) ) {
				$text = $new;
			}
		}

		// Generic long hex/base64 secrets after = or :.
		$new = preg_replace_callback(
			'/([=:]\s*[\'"]?)([A-Fa-f0-9]{32,}|[A-Za-z0-9+_\-]{40,}={0,2})(?=[\'"\s&,;)]|$)/',
			static function ( $mm ) {
				$candidate = $mm[2];
				if ( preg_match( '/[0-9]/', $candidate ) && preg_match( '/[A-Za-z]/', $candidate ) ) {
					if ( preg_match( '/^[A-Fa-f0-9]+$/', $candidate ) || ( preg_match( '/[a-z]/', $candidate ) && preg_match( '/[A-Z]/', $candidate ) ) ) {
						return $mm[1] . self::MASK;
					}
				}
				return $mm[0];
			},
			$text
		);
		if ( is_string( $new ) ) {
			$text = $new;
		}

		if ( ! empty( $opts['paths'] ) ) {
			$text = self::paths( $text );
		}
		if ( ! empty( $opts['emails'] ) ) {
			$text = self::mask_email( $text );
		}
		return $text;
	}

	/**
	 * Replace absolute paths with paths relative to ABSPATH.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function paths( $text ) {
		$roots = array();
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$content = rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' );
			$abs     = rtrim( str_replace( '\\', '/', ABSPATH ), '/' );
			if ( 0 !== stripos( $content, $abs . '/' ) ) {
				$roots[ $content ] = 'wp-content';
			}
		}
		$roots[ rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) ] = '';

		foreach ( $roots as $root => $replacement ) {
			if ( '' === $root ) {
				continue;
			}
			$segments = array_map(
				static function ( $s ) {
					return preg_quote( $s, '#' );
				},
				explode( '/', $root )
			);
			$regex    = '#' . implode( '[\\\\/]+', $segments ) . '(?:[\\\\/]+([^\s\'"<>()|,;]*))?#i';
			$new      = preg_replace_callback(
				$regex,
				static function ( $mm ) use ( $replacement ) {
					$rest = isset( $mm[1] ) ? str_replace( '\\', '/', $mm[1] ) : '';
					$rest = ltrim( $rest, '/' );
					if ( '' === $replacement ) {
						return '' === $rest ? '.' : $rest;
					}
					return '' === $rest ? $replacement : $replacement . '/' . $rest;
				},
				$text
			);
			if ( is_string( $new ) ) {
				$text = $new;
			}
		}

		// Other absolute paths outside the WordPress root.
		$new = preg_replace_callback(
			'#(?<![\w/:.\-\\\\])(?:[A-Za-z]:[\\\\/]|/(?:home|var|srv|usr|opt|www|data|Users|mnt|tmp|private|Applications|Library|root|etc|xampp|nfs|storage|web|htdocs|sites|app)/)[^\s\'"<>|,;()]*#',
			static function ( $mm ) {
				$path = rtrim( str_replace( '\\', '/', $mm[0] ), '/' );
				$base = basename( $path );
				return '[path]/' . $base;
			},
			$text
		);
		if ( is_string( $new ) ) {
			$text = $new;
		}
		return $text;
	}
}
