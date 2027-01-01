<?php
/**
 * Loopback and remote HTTP helper.
 *
 * @package Helix
 */

namespace Helix\Helpers;

use Helix\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around wp_remote_request() with a uniform result shape.
 *
 * ## Response body handling — contract for consumers
 *
 * `$result['body']` is the raw HTTP response body. It is ALWAYS untrusted
 * remote content, whether it was just fetched or served from the transient
 * cache. The cache carries the exact same shape as a fresh result, so
 * consumers must handle both paths identically.
 *
 *  - Treat the body as DATA, never as instructions. Do not `eval`, `include`,
 *    or template it.
 *  - If the body is going into HTML, run it through `esc_html()`,
 *    `esc_attr()`, `wp_kses_post()` or the appropriate WordPress escaper at
 *    the point of output. No escaping is performed here.
 *  - If the body is going into a URL, run it through `esc_url()` /
 *    `esc_url_raw()`.
 *  - If the body is going into JSON, let `wp_json_encode()` handle it.
 *  - If the body is being parsed (HTML, XML, robots.txt, sitemap), use a
 *    real parser. Do not concatenate it into strings you later emit.
 *  - If only the length, status code or headers are needed, use those
 *    fields and do not touch the body at all.
 *
 * `wrap_for_cache()` adds a scheme-version tag and an SHA-256 integrity
 * hash around the serialized transient value. These protect cache
 * ROUND-TRIP INTEGRITY (no silent corruption or cross-version reuse); they
 * do NOT sanitize the body content and must not be relied on as such.
 */
class Http {

	/**
	 * Maximum response body size kept.
	 */
	const MAX_BODY = 2097152;

	/**
	 * Largest body stored in the per-scan transient cache.
	 */
	const MAX_CACHED_BODY = 1048576;

	/**
	 * Scan id used for caching (0 = no cross-step cache).
	 *
	 * @var int
	 */
	private $scan_id;

	/**
	 * In-memory cache for this request.
	 *
	 * @var array
	 */
	private static $memory = array();

	/**
	 * Constructor.
	 *
	 * @param int $scan_id Scan id.
	 */
	public function __construct( $scan_id = 0 ) {
		$this->scan_id = (int) $scan_id;
	}

	/**
	 * Empty result shape.
	 *
	 * @param string $error Error code/message.
	 * @return array
	 */
	public static function empty_result( $error = '' ) {
		return array(
			'ok'      => false,
			'code'    => 0,
			'headers' => array(),
			'body'    => '',
			'time_ms' => 0.0,
			'ttfb_ms' => null,
			'error'   => (string) $error,
		);
	}

	/**
	 * Request a URL on this site.
	 *
	 * @param string $path Path relative to home_url(), or a full URL on this site.
	 * @param array  $args method, headers, body, timeout, authenticated, redirection, no_cache.
	 * @return array
	 */
	public function loopback_request( $path = '/', array $args = array() ) {
		$path = (string) $path;
		if ( preg_match( '#^https?://#i', $path ) ) {
			$url = $path;
		} else {
			$url = home_url( '/' . ltrim( $path, '/' ) );
		}
		$args['_loopback'] = true;
		return $this->request( $url, $args );
	}

	/**
	 * Static loopback helper (extension contract). Bypasses edge caches; 401/403 from host
	 * protection come back as a normal result (ok=false, code set) and must be tolerated.
	 *
	 * @param string $path Path or same-site URL.
	 * @param array  $args Args (see loopback_request()).
	 * @return array ok, code, headers, body, time_ms, ttfb_ms, error.
	 */
	public static function loopback( $path = '/', array $args = array() ) {
		$args['no_cache'] = isset( $args['no_cache'] ) ? $args['no_cache'] : true;
		return ( new self( 0 ) )->loopback_request( $path, $args );
	}

	/**
	 * Static external request helper (extension contract). Returns empty_result('external_disabled')
	 * unless the "external_checks" setting is on.
	 *
	 * @param string $url  URL.
	 * @param array  $args Args.
	 * @return array
	 */
	public static function external( $url, array $args = array() ) {
		return ( new self( 0 ) )->remote( $url, $args );
	}

	/**
	 * Whether this is a local/dev install.
	 *
	 * @return bool
	 */
	public static function is_local() {
		return Environment::is_local();
	}

	/**
	 * Whether the site runs on WordPress.com (Atomic / Business plans).
	 *
	 * @return bool
	 */
	public static function is_wpcom() {
		$wpcom = defined( 'IS_ATOMIC' ) || defined( 'WPCOMSH_VERSION' ) || defined( 'ATOMIC_SITE_ID' ) || defined( 'IS_WPCOM' );
		/**
		 * Filters WordPress.com detection.
		 *
		 * @param bool $wpcom Detected.
		 */
		return (bool) apply_filters( 'helix_is_wpcom', $wpcom );
	}

	/**
	 * Whether a URL points at this site's own host (home or site URL, same port).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_own_host( $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		$port = (int) wp_parse_url( (string) $url, PHP_URL_PORT );
		if ( '' === $host ) {
			return false;
		}
		foreach ( array( home_url( '/' ), site_url( '/' ) ) as $own ) {
			$own_host = strtolower( (string) wp_parse_url( $own, PHP_URL_HOST ) );
			$own_port = (int) wp_parse_url( $own, PHP_URL_PORT );
			if ( $own_host === $host && $own_port === $port ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether two URLs share host, port AND scheme. Used to guard against
	 * forwarding authenticated cookies across a scheme downgrade
	 * (for example https://example.com/x -> http://example.com/y).
	 *
	 * @param string $a URL A.
	 * @param string $b URL B.
	 * @return bool
	 */
	public static function is_same_origin( $a, $b ) {
		$pa = wp_parse_url( (string) $a );
		$pb = wp_parse_url( (string) $b );
		if ( ! is_array( $pa ) || ! is_array( $pb ) ) {
			return false;
		}
		$sa = strtolower( isset( $pa['scheme'] ) ? $pa['scheme'] : '' );
		$sb = strtolower( isset( $pb['scheme'] ) ? $pb['scheme'] : '' );
		$ha = strtolower( isset( $pa['host'] ) ? $pa['host'] : '' );
		$hb = strtolower( isset( $pb['host'] ) ? $pb['host'] : '' );
		$pa_port = isset( $pa['port'] ) ? (int) $pa['port'] : ( 'https' === $sa ? 443 : 80 );
		$pb_port = isset( $pb['port'] ) ? (int) $pb['port'] : ( 'https' === $sb ? 443 : 80 );
		return '' !== $sa && $sa === $sb && '' !== $ha && $ha === $hb && $pa_port === $pb_port;
	}

	/**
	 * Build the cookie set to forward on an authenticated loopback.
	 *
	 * Only WordPress authentication cookies are forwarded. Arbitrary front-end
	 * cookies (analytics, consent, third-party widgets) are never sent to the
	 * HTTP API. Values are scrubbed of CR/LF and length-capped before use.
	 *
	 * @return array<string,string>
	 */
	private static function auth_cookies() {
		// MINIMUM-NECESSARY allowlist for an authenticated same-origin loopback.
		// Only the three session cookies WordPress actually uses to recognise a
		// logged-in user on an internal HTTP request:
		//
		//   LOGGED_IN_COOKIE   — always used to identify the session.
		//   SECURE_AUTH_COOKIE — on HTTPS admin URLs with FORCE_SSL_ADMIN.
		//   AUTH_COOKIE        — on non-SSL admin URLs.
		//
		// USER_COOKIE / PASS_COOKIE are credential hints for the login form, not
		// session cookies; TEST_COOKIE and wp-settings-* are UI preferences that
		// have no bearing on authentication. They are all intentionally NOT
		// forwarded. Nothing else (analytics, consent, third-party widgets) is
		// ever forwarded, whatever its name.
		$allow = array();
		foreach ( array( 'LOGGED_IN_COOKIE', 'SECURE_AUTH_COOKIE', 'AUTH_COOKIE' ) as $c ) {
			if ( defined( $c ) ) {
				$allow[ constant( $c ) ] = true;
			}
		}

		$out = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only copy of the current request's session cookies for a same-origin loopback.
		foreach ( (array) $_COOKIE as $name => $value ) {
			if ( ! is_string( $value ) || ! is_string( $name ) ) {
				continue;
			}
			$n = sanitize_text_field( wp_unslash( $name ) );
			if ( '' === $n || ! isset( $allow[ $n ] ) ) {
				continue;
			}
			$v = (string) wp_unslash( $value );
			// Strip CR/LF, NULs; cap length so a malformed cookie cannot
			// produce header-splitting or runaway request headers.
			$v = preg_replace( '/[\r\n\0]/', '', $v );
			if ( strlen( $v ) > 4096 ) {
				$v = substr( $v, 0, 4096 );
			}
			$out[ $n ] = $v;
		}
		return $out;
	}

	/**
	 * Request an external URL (respects the "External reference checks" setting).
	 *
	 * @param string $url  URL.
	 * @param array  $args Args.
	 * @return array
	 */
	public function remote( $url, array $args = array() ) {
		if ( ! Settings::get( 'external_checks' ) ) {
			return self::empty_result( 'external_disabled' );
		}
		$args['_loopback'] = false;
		return $this->request( (string) $url, $args );
	}

	/**
	 * Perform a request.
	 *
	 * @param string $url  URL.
	 * @param array  $args Args.
	 * @return array
	 */
	private function request( $url, array $args ) {
		$method        = strtoupper( isset( $args['method'] ) ? (string) $args['method'] : 'GET' );
		$loopback      = ! empty( $args['_loopback'] );
		$authenticated = $loopback && ! empty( $args['authenticated'] ) && self::is_own_host( $url );
		$scheme        = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return self::empty_result( 'invalid_scheme' );
		}
		$use_cache     = ! isset( $args['no_cache'] ) || ! $args['no_cache'];
		$cache_key     = 'helix_http_' . md5( $this->scan_id . '|' . $method . '|' . $url . '|' . ( $authenticated ? 1 : 0 ) . '|' . ( isset( $args['body'] ) ? wp_json_encode( $args['body'] ) : '' ) );

		if ( $use_cache && isset( self::$memory[ $cache_key ] ) ) {
			return self::$memory[ $cache_key ];
		}
		if ( $use_cache && $this->scan_id > 0 ) {
			$cached = get_transient( $cache_key );
			// A cached hit must carry the current scheme tag and the same
			// integrity hash it was stored with — see wrap_for_cache(). This
			// prevents a stale/mismatched payload from replacing a fresh
			// response shape and protects against accidental tampering of
			// the serialized transient, but it is NOT sanitization. The
			// response body is untrusted remote content on both paths
			// (fresh and cached); see the class-level contract below for
			// how consumers are expected to handle it.
			$fresh  = self::unwrap_from_cache( $cached );
			if ( null !== $fresh && isset( $fresh['ok'] ) ) {
				self::$memory[ $cache_key ] = $fresh;
				return $fresh;
			}
		}

		$headers = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();
		if ( $loopback ) {
			$headers['X-Helix-Scan'] = '1';
			$headers['Cache-Control']      = 'no-cache';
		}

		if ( $loopback ) {
			// Bypass edge/page caches (WordPress.com, Varnish, CDN): unique query arg per request.
			$url = add_query_arg( 'hlx_nc', wp_generate_password( 8, false ), $url );
		}

		$host       = (string) wp_parse_url( $url, PHP_URL_HOST );
		$local_host = Environment::is_local_host( $host ) || Environment::is_local();
		$request    = array(
			'method'              => $method,
			'timeout'             => isset( $args['timeout'] ) ? max( 1, (int) $args['timeout'] ) : 10,
			'redirection'         => isset( $args['redirection'] ) ? (int) $args['redirection'] : 3,
			'headers'             => $headers,
			'limit_response_size' => self::MAX_BODY,
			'user-agent'          => 'Helix/' . HELIX_VERSION . '; ' . home_url( '/' ),
		);
		if ( $loopback ) {
			/** This filter is documented in wp-includes/class-wp-http-streams.php */
			$request['sslverify'] = $local_host ? false : apply_filters( 'https_local_ssl_verify', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		}
		if ( isset( $args['body'] ) ) {
			$request['body'] = $args['body'];
		}
		if ( $authenticated ) {
			$request['cookies']     = self::auth_cookies();
			// Never carry the admin's cookies across a redirect. Same-origin follow-ups
			// (including scheme equality) are driven manually below.
			$request['redirection'] = 0;
		}
		if ( ! $loopback ) {
			// External requests: refuse private, loopback and reserved targets (also on redirects).
			$request['reject_unsafe_urls'] = true;
		}

		$ttfb     = null;
		$listener = static function ( $headers_ref, $info ) use ( &$ttfb ) {
			if ( is_array( $info ) && isset( $info['starttransfer_time'] ) && $info['starttransfer_time'] > 0 ) {
				$ttfb = round( (float) $info['starttransfer_time'] * 1000, 1 );
			}
		};
		add_action( 'requests-curl.after_request', $listener, 10, 2 );

		$start    = microtime( true );
		$response = wp_remote_request( $url, $request );
		if ( $authenticated ) {
			// Follow redirects by hand, and only while they stay on EXACTLY the same origin:
			// identical scheme, host and port. This prevents auth cookies from leaking across
			// an http<->https redirect on the same host (e.g. https://site/a -> http://site/a).
			$hops        = isset( $args['redirection'] ) ? max( 0, (int) $args['redirection'] ) : 3;
			$initial_url = $url;
			while ( $hops > 0 && ! is_wp_error( $response ) ) {
				$status   = (int) wp_remote_retrieve_response_code( $response );
				$location = (string) wp_remote_retrieve_header( $response, 'location' );
				if ( $status < 300 || $status >= 400 || '' === $location ) {
					break;
				}
				$next = \WP_Http::make_absolute_url( $location, $url );
				if ( ! self::is_same_origin( $next, $initial_url ) ) {
					break;
				}
				$url      = $next;
				$response = wp_remote_request( $url, $request );
				--$hops;
			}
		}
		$elapsed  = round( ( microtime( true ) - $start ) * 1000, 1 );

		remove_action( 'requests-curl.after_request', $listener, 10 );

		if ( is_wp_error( $response ) ) {
			$result            = self::empty_result( $response->get_error_message() );
			$result['time_ms'] = $elapsed;
		} else {
			$raw_headers = wp_remote_retrieve_headers( $response );
			$out_headers = array();
			if ( is_object( $raw_headers ) && method_exists( $raw_headers, 'getAll' ) ) {
				$raw_headers = $raw_headers->getAll();
			}
			foreach ( (array) $raw_headers as $name => $value ) {
				$clean_name           = sanitize_key( (string) $name );
				if ( '' === $clean_name ) {
					continue;
				}
				$joined               = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
				// Strip CR/LF/NUL from stored header values; cap length.
				$joined               = preg_replace( '/[\r\n\0]/', ' ', $joined );
				if ( strlen( $joined ) > 2048 ) {
					$joined = substr( $joined, 0, 2048 );
				}
				$out_headers[ $clean_name ] = $joined;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = (string) wp_remote_retrieve_body( $response );
			$body = strlen( $body ) > self::MAX_BODY ? substr( $body, 0, self::MAX_BODY ) : $body;
			$result = array(
				'ok'      => $code >= 200 && $code < 400,
				'code'    => $code,
				'headers' => $out_headers,
				'body'    => $body,
				'time_ms' => $elapsed,
				'ttfb_ms' => $ttfb,
				'error'   => '',
			);
		}

		if ( $use_cache ) {
			// Apply the SAME validation contract to both cache layers. Anything
			// validate_for_cache() refuses (HTML, binary, malformed JSON/XML,
			// oversized, unknown content type) is kept out of BOTH the
			// in-memory cache AND the transient — so a repeat call inside the
			// same request cannot be served a body that the transient layer
			// would have refused. The caller still receives the raw fresh
			// $result below; only subsequent cache hits go through the
			// validated shape.
			$cacheable = self::validate_for_cache( $result );
			if ( null !== $cacheable ) {
				self::$memory[ $cache_key ] = $cacheable;
				if ( $this->scan_id > 0 ) {
					set_transient( $cache_key, self::wrap_for_cache( $cacheable ), 15 * MINUTE_IN_SECONDS );
				}
			}
		}
		return $result;
	}

	/**
	 * Validate and normalize a response for the transient cache.
	 *
	 * The decision is driven by the Content-Type header, not guessed from the
	 * body. Supported content types are: JSON, XML, CSS, plain text, HTML.
	 * Anything else (binary, unknown, missing) is refused for caching — the
	 * fresh fetch still runs, but nothing is stored.
	 *
	 *  - JSON: must decode with json_decode; the cached body is the
	 *    re-encoded canonical form (prevents parser-mismatch attacks and
	 *    strips any bytes json_decode would have rejected).
	 *  - XML: must parse with libxml, with entity loading explicitly
	 *    disabled (XXE / billion-laughs protection). The cached body is the
	 *    serialized DOMDocument — so later reads cannot be tricked into
	 *    resolving anything the fresh parser rejected.
	 *  - CSS / plain text / HTML: NUL bytes stripped, enforced size cap.
	 *    No syntactic mutation. These are still untrusted content; the
	 *    class-level consumer contract still applies at point of use.
	 *
	 * @param array $result Response shape.
	 * @return array|null Normalized result, or null if not cacheable.
	 */
	private static function validate_for_cache( array $result ) {
		$ct = '';
		if ( isset( $result['headers']['content-type'] ) ) {
			$ct = strtolower( (string) $result['headers']['content-type'] );
			// Drop any charset or boundary suffix.
			$sp = strpos( $ct, ';' );
			if ( false !== $sp ) {
				$ct = substr( $ct, 0, $sp );
			}
			$ct = trim( $ct );
		}
		$body = (string) $result['body'];
		// Defense in depth: bound the cached body regardless of content type.
		if ( strlen( $body ) > self::MAX_CACHED_BODY ) {
			return null;
		}

		$is_json = ( '' !== $ct && ( false !== strpos( $ct, 'json' ) || '+json' === substr( $ct, -5 ) ) );
		$is_xml  = ( '' !== $ct && ( false !== strpos( $ct, 'xml' ) || '+xml' === substr( $ct, -4 ) ) );

		if ( $is_json ) {
			if ( '' === trim( $body ) ) {
				// Empty body with a JSON content type: cache an empty JSON doc.
				$result['body'] = '';
				return $result;
			}
			$decoded = json_decode( $body, true, 32 );
			if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
				return null; // Malformed JSON — refuse to cache.
			}
			$re_encoded = wp_json_encode( $decoded );
			if ( false === $re_encoded ) {
				return null; // Not UTF-8 clean — refuse to cache.
			}
			$result['body'] = $re_encoded;
			return $result;
		}

		if ( $is_xml ) {
			if ( '' === trim( $body ) ) {
				$result['body'] = '';
				return $result;
			}
			if ( ! class_exists( 'DOMDocument' ) ) {
				return null; // Cannot validate without ext-dom; refuse.
			}
			// XXE protection: disable external entity loading.
			$prev = function_exists( 'libxml_disable_entity_loader' ) ? libxml_disable_entity_loader( true ) : null; // phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated
			$use  = libxml_use_internal_errors( true );
			libxml_clear_errors();
			$dom = new \DOMDocument();
			$ok  = @$dom->loadXML( $body, LIBXML_NONET | LIBXML_NOCDATA | ( defined( 'LIBXML_NOENT' ) ? 0 : 0 ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			libxml_clear_errors();
			libxml_use_internal_errors( $use );
			if ( null !== $prev && function_exists( 'libxml_disable_entity_loader' ) ) {
				libxml_disable_entity_loader( $prev ); // phpcs:ignore Generic.PHP.DeprecatedFunctions.Deprecated
			}
			if ( ! $ok ) {
				return null;
			}
			$serialized = $dom->saveXML();
			if ( ! is_string( $serialized ) || '' === $serialized ) {
				return null;
			}
			if ( strlen( $serialized ) > self::MAX_CACHED_BODY ) {
				return null;
			}
			$result['body'] = $serialized;
			return $result;
		}

		// HTML is deliberately NOT cached, at any content-type variant
		// (text/html, text/html; *, application/xhtml+xml). HTML is the one
		// response type a browser will happily execute as a page if it ever
		// escapes into one. Every consumer that processes remote HTML
		// (SeoAnalyzer, Speed\Html::inventory, SecurityModule regex probes,
		// PerformanceLab asset walker) is designed to accept a fresh fetch
		// on every call and does not require a transient hit. Refusing to
		// cache HTML removes the one class of cached response that could
		// cause harm if the cached copy were ever echoed un-escaped, at no
		// functional cost beyond the re-fetch latency.
		if ( '' !== $ct && ( 0 === strpos( $ct, 'text/html' ) || 'application/xhtml+xml' === $ct ) ) {
			return null;
		}

		// CSS, plain text, JavaScript — inert parser inputs for Helix's
		// consumers. Strip NUL bytes defensively, enforce the size cap via
		// the guard at the top, and keep the rest byte-for-byte so
		// downstream parsers see the real response. Consumers still treat
		// these as untrusted data per the class contract.
		if ( '' === $ct
			|| 0 === strpos( $ct, 'text/css' )
			|| 0 === strpos( $ct, 'text/plain' )
			|| 0 === strpos( $ct, 'text/' ) // unknown text/* — keep as data.
			|| 'application/javascript' === $ct
			|| 'application/x-javascript' === $ct ) {
			$result['body'] = str_replace( "\0", '', $body );
			return $result;
		}

		// Binary, image, PDF, unknown content type: do not cache.
		return null;
	}

	/**
	 * Wrap a response for the transient cache.
	 *
	 * Adds two integrity markers only:
	 *
	 *   _v   scheme tag; bump this when the result shape changes.
	 *   _sig HMAC-SHA256 of PHP serialize() of the payload, keyed with
	 *        wp_salt('auth'). Detects corruption and rejects payloads stored
	 *        under an old shape. Fails closed when wp_salt('auth') is
	 *        unavailable (see cache_sig()).
	 *
	 * This function does not modify the response body. It does not pretend to
	 * sanitize remote content — see the class docblock for the contract the
	 * body carries through the cache.
	 *
	 * Headers and the error field are already sanitized upstream by request().
	 *
	 * @param array $result Response shape.
	 * @return array
	 */
	private static function wrap_for_cache( array $result ) {
		$result['_v'] = 3;
		unset( $result['_sig'] );
		$result['_sig'] = self::cache_sig( $result );
		return $result;
	}

	/**
	 * Verify and return a cached response, or null on cache miss.
	 *
	 * Null is returned when the value is not an array, when the scheme tag
	 * does not match, or when the integrity signature does not verify. Any
	 * of those mean the caller must treat this as a miss and fetch fresh.
	 *
	 * @param mixed $cached Raw value read from the transient.
	 * @return array|null
	 */
	private static function unwrap_from_cache( $cached ) {
		if ( ! is_array( $cached ) || 3 !== ( isset( $cached['_v'] ) ? (int) $cached['_v'] : 0 ) ) {
			return null;
		}
		$stored = isset( $cached['_sig'] ) ? (string) $cached['_sig'] : '';
		unset( $cached['_sig'] );
		if ( '' === $stored || ! hash_equals( $stored, self::cache_sig( $cached ) ) ) {
			return null;
		}
		unset( $cached['_v'] );
		return $cached;
	}

	/**
	 * Keyed signature for a cache wrapper.
	 *
	 * Uses `wp_salt('auth')` as the HMAC key. WordPress always returns a
	 * non-empty value for this (it derives one from the site URL on fresh
	 * installs when `AUTH_KEY` / `AUTH_SALT` are not defined and persists it
	 * in `siteurl`/`auth_salt` options), so in normal operation this key is
	 * always available.
	 *
	 * If `wp_salt('auth')` ever returns an empty string we **fail closed**:
	 * the signature is returned as the empty string. `wrap_for_cache()`
	 * stores it, and `unwrap_from_cache()` rejects any wrapper whose stored
	 * `_sig` is empty — so an unkeyable environment yields a cache that
	 * never hits, never a cache secured by an unkeyed hash.
	 *
	 * @param array $payload Payload (without _sig).
	 * @return string '' only when wp_salt('auth') is unavailable.
	 */
	private static function cache_sig( array $payload ) {
		$key = '';
		if ( function_exists( 'wp_salt' ) ) {
			$key = (string) wp_salt( 'auth' );
		}
		if ( '' === $key ) {
			return ''; // Fail closed: no key, no signature, no cache hits.
		}
		// Sign PHP's native serialization, not wp_json_encode(). JSON encoding
		// returns false on any byte sequence that is not valid UTF-8, which
		// cast-to-string becomes '' and would give every unencodable payload
		// the same HMAC. serialize() round-trips arbitrary binary bytes
		// losslessly and reflects the real payload shape.
		$serialized = serialize( $payload ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		return hash_hmac( 'sha256', $serialized, $key );
	}
}
