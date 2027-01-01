<?php
/**
 * Link extraction from post content, Elementor data, menus and widgets.
 *
 * @package Helix
 */

namespace Helix\Features\Links;

defined( 'ABSPATH' ) || exit;

/**
 * Pure read-only parsing. Returns [ url, kind, field, anchor, subtype ] rows.
 */
final class Extractor {

	/**
	 * Max links taken from one object.
	 */
	const MAX_PER_OBJECT = 500;

	/**
	 * Home host (lowercase, without www.).
	 *
	 * @var string|null
	 */
	private static $home_host = null;

	/**
	 * Post types scanned.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		/**
		 * Filters the post types whose links are checked.
		 *
		 * @param string[] $types Post types.
		 */
		return array_values( (array) apply_filters( 'helix_links_post_types', array_values( $types ) ) );
	}

	/**
	 * Links in one post.
	 *
	 * @param \WP_Post $post Post.
	 * @return array
	 */
	public static function from_post( $post ) {
		$base  = (string) get_permalink( $post );
		$links = self::from_html( (string) $post->post_content, 'content', $base, $post->post_type );
		$data  = get_post_meta( $post->ID, '_elementor_data', true );
		if ( is_string( $data ) && '' !== $data && strlen( $data ) < 5 * MB_IN_BYTES ) {
			$decoded = json_decode( $data, true );
			if ( is_array( $decoded ) ) {
				$links = array_merge( $links, self::from_elementor( $decoded, $base, $post->post_type ) );
			}
		}
		return self::dedupe( $links );
	}

	/**
	 * Links in an HTML fragment (<a href>).
	 *
	 * @param string $html    HTML.
	 * @param string $field   Field label.
	 * @param string $base    Base URL for relative links.
	 * @param string $subtype Subtype label.
	 * @return array
	 */
	public static function from_html( $html, $field, $base, $subtype = '' ) {
		$out = array();
		if ( '' === $html || false === stripos( $html, 'href' ) ) {
			return $out;
		}
		if ( ! preg_match_all( '#<a\s[^>]*?href\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a\s*>#is', $html, $m, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $m as $match ) {
			if ( count( $out ) >= self::MAX_PER_OBJECT ) {
				break;
			}
			$url = self::normalize( $match[2], $base );
			if ( '' === $url ) {
				continue;
			}
			$anchor = trim( html_entity_decode( wp_strip_all_tags( $match[3] ), ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $anchor && preg_match( '#<img[^>]+alt\s*=\s*(["\'])(.*?)\1#is', $match[3], $alt ) ) {
				$anchor = trim( html_entity_decode( $alt[2], ENT_QUOTES, 'UTF-8' ) );
				$anchor = '' === $anchor ? __( '(image)', 'helix' ) : $anchor;
			}
			$out[] = array(
				'url'     => $url,
				'kind'    => self::kind( $url ),
				'field'   => $field,
				'anchor'  => $anchor,
				'subtype' => $subtype,
			);
		}
		return $out;
	}

	/**
	 * Links in Elementor element tree: link controls (url keys) and HTML in text controls.
	 *
	 * @param array  $elements Elements.
	 * @param string $base     Base URL.
	 * @param string $subtype  Post type.
	 * @return array
	 */
	public static function from_elementor( array $elements, $base, $subtype ) {
		$out   = array();
		$stack = array( $elements );
		$guard = 0;
		while ( $stack && ++$guard < 20000 && count( $out ) < self::MAX_PER_OBJECT ) {
			$node = array_pop( $stack );
			if ( ! is_array( $node ) ) {
				continue;
			}
			if ( isset( $node['settings'] ) && is_array( $node['settings'] ) ) {
				$widget = isset( $node['widgetType'] ) ? (string) $node['widgetType'] : ( isset( $node['elType'] ) ? (string) $node['elType'] : 'element' );
				$label  = self::elementor_label( $node['settings'] );
				self::walk_settings( $node['settings'], $base, $widget, $label, $out );
			}
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				foreach ( $node['elements'] as $child ) {
					$stack[] = $child;
				}
			}
			if ( ! isset( $node['settings'] ) && ! isset( $node['elements'] ) ) {
				foreach ( $node as $child ) {
					if ( is_array( $child ) ) {
						$stack[] = $child;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Walk an Elementor settings array.
	 *
	 * @param array  $settings Settings.
	 * @param string $base     Base.
	 * @param string $widget   Widget type.
	 * @param string $label    Best-guess anchor.
	 * @param array  $out      Output (by ref).
	 * @param int    $depth    Depth.
	 * @return void
	 */
	private static function walk_settings( array $settings, $base, $widget, $label, array &$out, $depth = 0 ) {
		if ( $depth > 6 ) {
			return;
		}
		foreach ( $settings as $key => $value ) {
			if ( count( $out ) >= self::MAX_PER_OBJECT ) {
				return;
			}
			if ( is_array( $value ) ) {
				if ( isset( $value['url'] ) && is_string( $value['url'] ) ) {
					$url = self::normalize( $value['url'], $base );
					if ( '' !== $url && ! self::is_media_control( $key, $value ) ) {
						$item_label = self::elementor_label( $value );
						$out[]      = array(
							'url'     => $url,
							'kind'    => self::kind( $url ),
							'field'   => 'elementor',
							'anchor'  => '' !== $item_label ? $item_label : $label,
							'subtype' => 'elementor:' . sanitize_key( $widget ),
						);
					}
					continue;
				}
				$sub_label = self::elementor_label( $value );
				self::walk_settings( $value, $base, $widget, '' !== $sub_label ? $sub_label : $label, $out, $depth + 1 );
				continue;
			}
			if ( is_string( $value ) && strlen( $value ) > 10 && false !== stripos( $value, '<a ' ) ) {
				foreach ( self::from_html( $value, 'elementor', $base, 'elementor:' . sanitize_key( $widget ) ) as $link ) {
					$out[] = $link;
				}
			}
		}
	}

	/**
	 * Image / media controls also carry "url" (the file); those are not links.
	 *
	 * @param string|int $key   Control key.
	 * @param array      $value Value.
	 * @return bool
	 */
	private static function is_media_control( $key, array $value ) {
		if ( isset( $value['is_external'] ) || isset( $value['nofollow'] ) ) {
			return false; // Elementor link control.
		}
		if ( isset( $value['id'] ) || isset( $value['source'] ) || isset( $value['alt'] ) || isset( $value['size'] ) ) {
			return true;
		}
		$key = (string) $key;
		return (bool) preg_match( '/(^|_)(image|background_image|bg_image|video|poster|icon|svg|font|file|lottie|gallery)(_|$)/', $key );
	}

	/**
	 * Best label from common Elementor text controls.
	 *
	 * @param array $settings Settings.
	 * @return string
	 */
	private static function elementor_label( array $settings ) {
		foreach ( array( 'text', 'title', 'button_text', 'link_text', 'heading', 'title_text', 'item_title', 'tab_title', 'label' ) as $k ) {
			if ( isset( $settings[ $k ] ) && is_string( $settings[ $k ] ) && '' !== trim( $settings[ $k ] ) ) {
				return trim( html_entity_decode( wp_strip_all_tags( $settings[ $k ] ), ENT_QUOTES, 'UTF-8' ) );
			}
		}
		return '';
	}

	/**
	 * Links in every nav menu, grouped per menu id.
	 *
	 * @return array menu_id => links
	 */
	public static function from_menus() {
		$out = array();
		foreach ( (array) wp_get_nav_menus() as $menu ) {
			$items = wp_get_nav_menu_items( $menu->term_id, array( 'post_status' => 'publish' ) );
			$links = array();
			foreach ( (array) $items as $item ) {
				if ( ! is_object( $item ) || empty( $item->url ) ) {
					continue;
				}
				$url = self::normalize( (string) $item->url, home_url( '/' ) );
				if ( '' === $url ) {
					continue;
				}
				$links[] = array(
					'url'     => $url,
					'kind'    => self::kind( $url ),
					'field'   => 'menu',
					'anchor'  => wp_strip_all_tags( (string) $item->title ),
					'subtype' => (string) $menu->name,
				);
			}
			$out[ (int) $menu->term_id ] = self::dedupe( $links );
		}
		return $out;
	}

	/**
	 * Links in text, custom HTML and block widgets. Returns [ key => [ id, label, links ] ].
	 *
	 * @return array
	 */
	public static function from_widgets() {
		$out = array();
		foreach ( array(
			'text' => 'text',
			'custom_html' => 'content',
			'block' => 'content',
		) as $base => $field ) {
			$instances = get_option( 'widget_' . $base );
			if ( ! is_array( $instances ) ) {
				continue;
			}
			foreach ( $instances as $number => $instance ) {
				if ( ! is_int( $number ) || ! is_array( $instance ) || empty( $instance[ $field ] ) || ! is_string( $instance[ $field ] ) ) {
					continue;
				}
				$label = $base . '-' . $number;
				if ( ! empty( $instance['title'] ) && is_string( $instance['title'] ) ) {
					$label .= ' (' . Repository::clip( wp_strip_all_tags( $instance['title'] ), 40 ) . ')';
				}
				$links = self::from_html( $instance[ $field ], 'widget', home_url( '/' ), $label );
				if ( $links ) {
					// Stable numeric object id per widget: crc of "base-number".
					$out[] = array(
						'id'    => (int) sprintf( '%u', crc32( $base . '-' . $number ) ),
						'links' => self::dedupe( $links ),
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Normalise a raw href: decode entities, resolve relative, strip fragment, http(s) only,
	 * skip admin/login/logout and nonce URLs.
	 *
	 * @param string $raw  Raw href.
	 * @param string $base Base URL.
	 * @return string '' when not checkable.
	 */
	public static function normalize( $raw, $base ) {
		$url = trim( html_entity_decode( (string) $raw, ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $url || '#' === $url[0] || strlen( $url ) > 2000 ) {
			return '';
		}
		if ( preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $url, $scheme ) && ! in_array( strtolower( $scheme[1] ), array( 'http', 'https' ), true ) ) {
			return ''; // mailto:, tel:, javascript:, data: ...
		}
		if ( false !== strpos( $url, '{{' ) || false !== strpos( $url, '[' ) && preg_match( '/\[[a-z_\-]+/i', $url ) ) {
			return ''; // Template placeholders and shortcodes.
		}
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			$url = \WP_Http::make_absolute_url( $url, $base );
		}
		$hash = strpos( $url, '#' );
		if ( false !== $hash ) {
			$url = substr( $url, 0, $hash );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return '';
		}
		$url = str_replace( ' ', '%20', $url );
		if ( 'internal' === self::kind( $url ) ) {
			$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
			if ( preg_match( '#/(wp-admin|wp-login\.php)#i', $path ) || ( isset( $parts['query'] ) && preg_match( '/(_wpnonce|action=logout|preview=true|elementor-preview)/i', (string) $parts['query'] ) ) ) {
				return '';
			}
		}
		return esc_url_raw( $url, array( 'http', 'https' ) );
	}

	/**
	 * Internal when the host matches the site host (ignoring "www.").
	 *
	 * @param string $url URL.
	 * @return string internal|external
	 */
	public static function kind( $url ) {
		if ( null === self::$home_host ) {
			self::$home_host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		}
		$host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
		if ( $host !== self::$home_host ) {
			return 'external';
		}
		// Same host on another port is not this site (and must not become a loopback to a local service).
		$port      = (int) wp_parse_url( $url, PHP_URL_PORT );
		$home_port = (int) wp_parse_url( home_url(), PHP_URL_PORT );
		return ( 0 === $port || $port === $home_port || ( 0 === $home_port && in_array( $port, array( 80, 443 ), true ) ) ) ? 'internal' : 'external';
	}

	/**
	 * Dedupe by url+field+anchor.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	private static function dedupe( array $links ) {
		$seen = array();
		$out  = array();
		foreach ( $links as $l ) {
			$k = $l['url'] . '|' . $l['field'] . '|' . $l['anchor'];
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ] = true;
			$out[]      = $l;
		}
		return array_slice( $out, 0, self::MAX_PER_OBJECT );
	}
}
