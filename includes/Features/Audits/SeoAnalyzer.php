<?php
/**
 * Analyses one fetched page for on-page SEO signals.
 *
 * @package Helix
 */

namespace Helix\Features\Audits;

defined( 'ABSPATH' ) || exit;

/**
 * Pure analysis: HTML + response metadata in, page record + issue codes out.
 */
final class SeoAnalyzer {

	const TITLE_MIN  = 20;
	const TITLE_MAX  = 60;
	const DESC_MIN   = 70;
	const DESC_MAX   = 160;
	const THIN_WORDS = 150;
	const SLOW_TTFB  = 800;

	/**
	 * Analyse a page.
	 *
	 * @param string $url      Final URL.
	 * @param string $html     Body.
	 * @param array  $response code, headers, ttfb_ms, time_ms, hops.
	 * @return array Record with 'issues' (list of code strings) and 'data'.
	 */
	public static function analyze( $url, $html, array $response ) {
		$code    = isset( $response['code'] ) ? (int) $response['code'] : 0;
		$headers = isset( $response['headers'] ) && is_array( $response['headers'] ) ? $response['headers'] : array();
		$ttfb    = isset( $response['ttfb_ms'] ) && null !== $response['ttfb_ms'] ? (float) $response['ttfb_ms'] : ( isset( $response['time_ms'] ) ? (float) $response['time_ms'] : 0.0 );
		$hops    = isset( $response['hops'] ) ? (int) $response['hops'] : 0;

		$record = array(
			'status_code' => $code,
			'ttfb_ms'     => (int) round( $ttfb ),
			'title'       => '',
			'title_len'   => 0,
			'desc'        => '',
			'desc_len'    => 0,
			'h1_count'    => 0,
			'words'       => 0,
			'canonical'   => '',
			'noindex'     => 0,
			'img_total'   => 0,
			'img_no_alt'  => 0,
			'redirects'   => $hops,
			'issues'      => array(),
			'data'        => array(),
		);
		$issues = array();

		if ( $hops > 1 ) {
			$issues[] = 'redirect_chain';
		}
		if ( ! empty( $response['loop'] ) ) {
			$issues[] = 'redirect_loop';
		}
		if ( $code >= 500 ) {
			$issues[] = 'http_5xx';
		} elseif ( $code >= 400 ) {
			$issues[] = ( 401 === $code || 403 === $code ) ? 'http_blocked' : 'http_4xx';
		} elseif ( 0 === $code ) {
			$issues[] = 'fetch_failed';
		}
		if ( $code >= 200 && $code < 300 && $ttfb > self::SLOW_TTFB ) {
			$issues[] = 'slow_ttfb';
		}

		$xrobots = isset( $headers['x-robots-tag'] ) ? strtolower( (string) $headers['x-robots-tag'] ) : '';
		if ( false !== strpos( $xrobots, 'noindex' ) ) {
			$record['noindex'] = 1;
		}

		$ctype = isset( $headers['content-type'] ) ? strtolower( (string) $headers['content-type'] ) : 'text/html';
		if ( $code < 200 || $code >= 300 || '' === trim( (string) $html ) || false === strpos( $ctype, 'html' ) ) {
			$record['issues'] = array_values( array_unique( $issues ) );
			return $record;
		}

		$doc = self::dom( $html );
		if ( ! $doc ) {
			$issues[]         = 'parse_failed';
			$record['issues'] = $issues;
			return $record;
		}
		$xp = new \DOMXPath( $doc );

		// Title.
		$t = $xp->query( '//head/title|//title' );
		if ( $t && $t->length ) {
			$record['title'] = self::clean( $t->item( 0 )->textContent );
		}
		$record['title_len'] = self::len( $record['title'] );
		if ( '' === $record['title'] ) {
			$issues[] = 'title_missing';
		} elseif ( $record['title_len'] < self::TITLE_MIN ) {
			$issues[] = 'title_short';
		} elseif ( $record['title_len'] > self::TITLE_MAX ) {
			$issues[] = 'title_long';
		}

		// Meta description + robots.
		$og      = array();
		$twitter = array();
		foreach ( $xp->query( '//meta' ) as $meta ) {
			$name    = strtolower( trim( $meta->getAttribute( 'name' ) ) );
			$prop    = strtolower( trim( $meta->getAttribute( 'property' ) ) );
			$content = self::clean( $meta->getAttribute( 'content' ) );
			if ( 'description' === $name && '' === $record['desc'] ) {
				$record['desc'] = $content;
			} elseif ( 'robots' === $name || 'googlebot' === $name ) {
				if ( false !== strpos( strtolower( $content ), 'noindex' ) ) {
					$record['noindex'] = 1;
				}
			}
			if ( 0 === strpos( $prop, 'og:' ) ) {
				$og[ $prop ] = $content;
			}
			if ( 0 === strpos( $name, 'twitter:' ) ) {
				$twitter[ $name ] = $content;
			}
		}
		$record['desc_len'] = self::len( $record['desc'] );
		if ( '' === $record['desc'] ) {
			$issues[] = 'desc_missing';
		} elseif ( $record['desc_len'] < self::DESC_MIN ) {
			$issues[] = 'desc_short';
		} elseif ( $record['desc_len'] > self::DESC_MAX ) {
			$issues[] = 'desc_long';
		}
		if ( empty( $og['og:title'] ) || empty( $og['og:image'] ) ) {
			$issues[] = 'og_missing';
		}
		if ( empty( $twitter['twitter:card'] ) ) {
			$issues[] = 'twitter_missing';
		}

		// Headings.
		$h1                 = $xp->query( '//h1' );
		$record['h1_count'] = $h1 ? $h1->length : 0;
		if ( 0 === $record['h1_count'] ) {
			$issues[] = 'h1_missing';
		} elseif ( $record['h1_count'] > 1 ) {
			$issues[] = 'h1_multiple';
		}

		// Canonical + hreflang.
		$hreflang = array();
		foreach ( $xp->query( '//link[@rel]' ) as $link ) {
			$rel  = strtolower( trim( $link->getAttribute( 'rel' ) ) );
			$href = trim( $link->getAttribute( 'href' ) );
			if ( 'canonical' === $rel && '' === $record['canonical'] ) {
				$record['canonical'] = self::absolute( $href, $url );
			} elseif ( 'alternate' === $rel && $link->hasAttribute( 'hreflang' ) ) {
				$lang              = strtolower( trim( $link->getAttribute( 'hreflang' ) ) );
				$hreflang[ $lang ] = self::absolute( $href, $url );
				if ( 'x-default' !== $lang && ! preg_match( '/^[a-z]{2,3}(-[a-z0-9]{2,4})?$/', $lang ) ) {
					$issues[] = 'hreflang_invalid';
				}
			}
		}
		if ( '' === $record['canonical'] ) {
			$issues[] = 'canonical_missing';
		} elseif ( self::norm( $record['canonical'] ) !== self::norm( $url ) ) {
			$record['data']['canonical_other'] = 1;
		}
		if ( $hreflang ) {
			$self = false;
			foreach ( $hreflang as $href ) {
				if ( self::norm( $href ) === self::norm( $url ) ) {
					$self = true;
				}
			}
			if ( ! $self ) {
				$issues[] = 'hreflang_no_self';
			}
		}
		$record['data']['hreflang'] = $hreflang;

		// Images.
		foreach ( $xp->query( '//body//img' ) as $img ) {
			++$record['img_total'];
			if ( ! $img->hasAttribute( 'alt' ) ) {
				++$record['img_no_alt'];
			}
		}
		if ( $record['img_total'] > 0 && $record['img_no_alt'] > 0 ) {
			$issues[] = 'img_alt_missing';
		}

		// JSON-LD.
		$ld_total   = 0;
		$ld_invalid = 0;
		$ld_types   = array();
		foreach ( $xp->query( '//script[@type="application/ld+json"]' ) as $script ) {
			++$ld_total;
			$json = json_decode( trim( $script->textContent ), true );
			if ( ! is_array( $json ) ) {
				++$ld_invalid;
				continue;
			}
			$nodes = isset( $json['@graph'] ) && is_array( $json['@graph'] ) ? $json['@graph'] : ( isset( $json[0] ) ? $json : array( $json ) );
			foreach ( $nodes as $node ) {
				if ( is_array( $node ) && isset( $node['@type'] ) ) {
					foreach ( (array) $node['@type'] as $type ) {
						if ( is_string( $type ) ) {
							$ld_types[ $type ] = true;
						}
					}
				}
			}
			if ( ! isset( $json['@context'] ) && ! isset( $json[0]['@context'] ) ) {
				++$ld_invalid;
			}
		}
		if ( $ld_invalid > 0 ) {
			$issues[] = 'jsonld_invalid';
		}
		$record['data']['jsonld'] = array(
			'blocks'  => $ld_total,
			'invalid' => $ld_invalid,
			'types'   => array_slice( array_keys( $ld_types ), 0, 12 ),
		);

		// Mixed content (only meaningful on https pages).
		if ( 0 === stripos( $url, 'https://' ) ) {
			$mixed = 0;
			foreach ( $xp->query( '//img[@src]|//script[@src]|//iframe[@src]|//source[@src]|//video[@src]|//audio[@src]|//link[@rel="stylesheet"][@href]' ) as $el ) {
				$src = $el->hasAttribute( 'src' ) ? $el->getAttribute( 'src' ) : $el->getAttribute( 'href' );
				if ( 0 === stripos( trim( $src ), 'http://' ) ) {
					++$mixed;
				}
			}
			if ( $mixed > 0 ) {
				$issues[]                = 'mixed_content';
				$record['data']['mixed'] = $mixed;
			}
		}

		// Word count of the main content.
		$record['words'] = self::word_count( $xp );
		if ( $record['words'] < self::THIN_WORDS && ! $record['noindex'] ) {
			$issues[] = 'thin_content';
		}

		$record['issues'] = array_values( array_unique( $issues ) );
		return $record;
	}

	/**
	 * Build a DOMDocument quietly.
	 *
	 * @param string $html HTML.
	 * @return \DOMDocument|null
	 */
	private static function dom( $html ) {
		if ( ! class_exists( '\DOMDocument' ) ) {
			return null;
		}
		$prev = libxml_use_internal_errors( true );
		$doc  = new \DOMDocument();
		$ok   = $doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		return $ok ? $doc : null;
	}

	/**
	 * Words inside main/article, else body minus chrome.
	 *
	 * @param \DOMXPath $xp XPath.
	 * @return int
	 */
	private static function word_count( \DOMXPath $xp ) {
		foreach ( $xp->query( '//script|//style|//noscript|//template|//svg' ) as $node ) {
			if ( $node->parentNode ) {
				$node->parentNode->removeChild( $node );
			}
		}
		$scope = $xp->query( '//main' );
		if ( ! $scope || ! $scope->length ) {
			$scope = $xp->query( '//article' );
		}
		if ( ! $scope || ! $scope->length ) {
			foreach ( $xp->query( '//body//header|//body//nav|//body//footer|//*[@id="wpadminbar"]' ) as $node ) {
				if ( $node->parentNode ) {
					$node->parentNode->removeChild( $node );
				}
			}
			$scope = $xp->query( '//body' );
		}
		if ( ! $scope || ! $scope->length ) {
			return 0;
		}
		$text = '';
		foreach ( $scope as $node ) {
			$text .= ' ' . $node->textContent;
		}
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		preg_match_all( '/[\p{L}\p{N}][\p{L}\p{N}\'’-]*/u', $text, $m );
		return isset( $m[0] ) ? count( $m[0] ) : 0;
	}

	/**
	 * Collapse whitespace.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function clean( $s ) {
		$s = html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}

	/**
	 * Character length.
	 *
	 * @param string $s Text.
	 * @return int
	 */
	private static function len( $s ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $s, 'UTF-8' ) : strlen( $s );
	}

	/**
	 * Resolve a possibly relative href.
	 *
	 * @param string $href Href.
	 * @param string $base Base URL.
	 * @return string
	 */
	public static function absolute( $href, $base ) {
		$href = trim( (string) $href );
		if ( '' === $href ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $href ) ) {
			return $href;
		}
		$parts = wp_parse_url( $base );
		if ( empty( $parts['host'] ) ) {
			return $href;
		}
		$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] : 'http';
		$origin = $scheme . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		if ( 0 === strpos( $href, '//' ) ) {
			return $scheme . ':' . $href;
		}
		if ( 0 === strpos( $href, '/' ) ) {
			return $origin . $href;
		}
		$path = isset( $parts['path'] ) ? preg_replace( '#/[^/]*$#', '/', $parts['path'] ) : '/';
		return $origin . $path . $href;
	}

	/**
	 * Normalise a URL for comparison (scheme-less, no trailing slash, no fragment).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function norm( $url ) {
		$url = strtolower( (string) $url );
		$url = preg_replace( '/#.*$/', '', $url );
		$url = preg_replace( '#^https?://#', '', $url );
		return rtrim( $url, '/' );
	}
}
