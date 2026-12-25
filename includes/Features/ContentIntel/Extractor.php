<?php
/**
 * Extracts structured text (blocks, headings, images) from a post, including Elementor data.
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only: never renders shortcodes or runs the_content (no side effects, low cost).
 */
final class Extractor {

	/**
	 * Elementor setting keys that hold visible text.
	 *
	 * @var string[]
	 */
	const ELEMENTOR_TEXT_KEYS = array( 'title', 'editor', 'text', 'description_text', 'title_text', 'tab_title', 'tab_content', 'testimonial_content', 'testimonial_name', 'inner_text', 'content', 'description', 'caption', 'alert_title', 'alert_description', 'heading', 'subtitle', 'sub_title', 'item_description', 'blockquote_content', 'prefix', 'suffix', 'before_text', 'after_text', 'highlighted_text', 'rotating_text', 'excerpt', 'label', 'button_text', 'link_text', 'question', 'answer', 'body', 'intro', 'lead', 'paragraph' );

	/**
	 * Hard cap of characters analysed per post (keeps 1000+ post scans bounded).
	 *
	 * @var int
	 */
	const MAX_CHARS = 120000;

	/**
	 * Extract a post.
	 *
	 * @param \WP_Post $post Post.
	 * @return array {
	 *   blocks: array<int,array{type:string,text:string,level?:int}>,
	 *   images: array<int,array{src:string,alt:?string,id:int}>,
	 *   source: string 'content'|'elementor',
	 * }
	 */
	public static function extract( \WP_Post $post ): array {
		$out = array(
			'blocks'  => array(),
			'images'  => array(),
			'source'  => 'content',
			'widgets' => 0,
		);

		$el = self::elementor_data( $post->ID );
		if ( is_array( $el ) ) {
			$out['source'] = 'elementor';
			self::walk_elementor( $el, $out );
			if ( ! empty( $out['blocks'] ) || ! empty( $out['images'] ) ) {
				return $out;
			}
			// Widgets without text (rendered from code): fall back to the post_content copy, if any.
			$out['source'] = $out['widgets'] > 0 && '' === trim( (string) $post->post_content ) ? 'elementor' : 'content';
		}

		self::parse_html( (string) $post->post_content, $out );
		return $out;
	}

	/**
	 * Decoded Elementor data when the post is built with Elementor.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	public static function elementor_data( int $post_id ) {
		if ( 'builder' !== get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			return null;
		}
		$raw = get_post_meta( $post_id, '_elementor_data', true );
		if ( is_array( $raw ) ) {
			return $raw;
		}
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > 4 * 1024 * 1024 ) {
			return null;
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Walk Elementor elements.
	 *
	 * @param array $elements Elements.
	 * @param array $out      Output (by reference).
	 * @param int   $depth    Recursion depth.
	 * @return void
	 */
	private static function walk_elementor( array $elements, array &$out, int $depth = 0 ) {
		if ( $depth > 40 ) {
			return;
		}
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$settings = isset( $el['settings'] ) && is_array( $el['settings'] ) ? $el['settings'] : array();
			$widget   = isset( $el['widgetType'] ) ? (string) $el['widgetType'] : '';
			if ( 'widget' === ( isset( $el['elType'] ) ? $el['elType'] : '' ) ) {
				++$out['widgets'];
				self::elementor_widget( $widget, $settings, $out );
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
				self::walk_elementor( $el['elements'], $out, $depth + 1 );
			}
		}
	}

	/**
	 * One Elementor widget.
	 *
	 * @param string $widget   Widget type.
	 * @param array  $settings Settings.
	 * @param array  $out      Output (by reference).
	 * @return void
	 */
	private static function elementor_widget( string $widget, array $settings, array &$out ) {
		if ( 'html' === $widget || 'shortcode' === $widget || 'menu-anchor' === $widget ) {
			return;
		}
		if ( 'heading' === $widget && isset( $settings['title'] ) && is_string( $settings['title'] ) ) {
			$size  = isset( $settings['header_size'] ) ? (string) $settings['header_size'] : 'h2';
			$level = preg_match( '/^h([1-6])$/', $size, $m ) ? (int) $m[1] : 0;
			$text  = Text::squish( wp_strip_all_tags( $settings['title'] ) );
			if ( '' !== $text ) {
				$out['blocks'][] = $level ? array(
					'type'  => 'h',
					'level' => $level,
					'text'  => $text,
				) : array(
					'type' => 'p',
					'text' => $text,
				);
			}
			return;
		}
		if ( isset( $settings['image'] ) && is_array( $settings['image'] ) && ! empty( $settings['image']['url'] ) ) {
			$id              = isset( $settings['image']['id'] ) ? (int) $settings['image']['id'] : 0;
			$alt             = isset( $settings['image']['alt'] ) && '' !== $settings['image']['alt'] ? (string) $settings['image']['alt'] : ( $id ? (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) : '' );
			$alt             = '' === trim( $alt ) ? null : $alt;
			$out['images'][] = array(
				'src' => (string) $settings['image']['url'],
				'alt' => $alt,
				'id'  => $id,
			);
		}
		self::elementor_strings( $settings, $out, 0 );
	}

	/**
	 * Collect visible strings from widget settings (including repeaters).
	 *
	 * @param array $settings Settings.
	 * @param array $out      Output.
	 * @param int   $depth    Depth.
	 * @return void
	 */
	private static function elementor_strings( array $settings, array &$out, int $depth ) {
		if ( $depth > 4 ) {
			return;
		}
		foreach ( $settings as $key => $value ) {
			if ( is_array( $value ) ) {
				if ( isset( $value[0] ) && is_array( $value[0] ) ) {
					foreach ( $value as $item ) {
						if ( is_array( $item ) ) {
							self::elementor_strings( $item, $out, $depth + 1 );
						}
					}
				}
				continue;
			}
			if ( ! is_string( $value ) || '' === $value || ! is_string( $key ) || '_' === $key[0] ) {
				continue;
			}
			if ( preg_match( '/(_id|url|link|css|class|color|colour|size|width|height|icon|font|align|position|animation|type|style|layout|_tag|view|skin|selector)$/', $key ) ) {
				continue;
			}
			$known = in_array( $key, self::ELEMENTOR_TEXT_KEYS, true );
			if ( ! $known && ( Text::word_count( $value ) < 3 || preg_match( '#^(https?:|/|\#|\{|\[)#', ltrim( $value ) ) ) ) {
				continue;
			}
			if ( false !== strpos( $value, '<' ) ) {
				self::parse_html( $value, $out );
			} else {
				$text = Text::squish( $value );
				if ( '' !== $text ) {
					$out['blocks'][] = array(
						'type' => 'p',
						'text' => $text,
					);
				}
			}
		}
	}

	/**
	 * Parse HTML into blocks and images.
	 *
	 * @param string $html HTML.
	 * @param array  $out  Output (by reference).
	 * @return void
	 */
	public static function parse_html( string $html, array &$out ) {
		if ( strlen( $html ) > self::MAX_CHARS ) {
			$html = substr( $html, 0, self::MAX_CHARS );
		}
		// Drop scripts, styles, code samples and block comments.
		$html = preg_replace( '#<(script|style|noscript|svg|code|pre)\b[^>]*>.*?</\1>#is', ' ', $html );
		$html = preg_replace( '/<!--.*?-->/s', ' ', (string) $html );
		$html = strip_shortcodes( (string) $html );

		if ( preg_match_all( '#<img\b[^>]*>#i', $html, $imgs ) ) {
			foreach ( $imgs[0] as $tag ) {
				$src = preg_match( '/\ssrc\s*=\s*(["\'])(.*?)\1/i', $tag, $m ) ? html_entity_decode( $m[2] ) : '';
				$alt = preg_match( '/\salt\s*=\s*(["\'])(.*?)\1/is', $tag, $m ) ? html_entity_decode( $m[2] ) : null;
				$id  = preg_match( '/wp-image-(\d+)/', $tag, $m ) ? (int) $m[1] : 0;
				if ( null === $alt && preg_match( '/\salt(\s|>|\/)/i', $tag ) ) {
					$alt = '';
				}
				$out['images'][] = array(
					'src' => $src,
					'alt' => $alt,
					'id'  => $id,
				);
			}
		}

		// Mark block boundaries, keeping headings distinguishable.
		$html = preg_replace_callback(
			'#<h([1-6])\b[^>]*>(.*?)</h\1>#is',
			function ( $m ) {
				return "\n\x01" . $m[1] . Text::squish( wp_strip_all_tags( $m[2] ) ) . "\n";
			},
			(string) $html
		);
		$html = preg_replace( '#<(br|hr)\b[^>]*>#i', "\n", (string) $html );
		$html = preg_replace( '#</?(p|div|li|ul|ol|section|article|blockquote|tr|td|th|table|figure|figcaption|dd|dt|header|footer)\b[^>]*>#i', "\n", (string) $html );
		$text = html_entity_decode( wp_strip_all_tags( (string) $html, false ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		foreach ( preg_split( '/\n+/', $text ) as $line ) {
			if ( isset( $line[0] ) && "\x01" === $line[0] ) {
				$t = Text::squish( substr( $line, 2 ) );
				if ( '' !== $t ) {
					$out['blocks'][] = array(
						'type'  => 'h',
						'level' => (int) $line[1],
						'text'  => $t,
					);
				}
				continue;
			}
			$t = Text::squish( $line );
			if ( '' !== $t ) {
				$out['blocks'][] = array(
					'type' => 'p',
					'text' => $t,
				);
			}
		}
	}

	/**
	 * Plain text of all blocks.
	 *
	 * @param array $doc  Extracted document.
	 * @param bool  $body Only paragraphs (no headings).
	 * @return string
	 */
	public static function plain( array $doc, bool $body = false ): string {
		$parts = array();
		foreach ( $doc['blocks'] as $b ) {
			if ( $body && 'h' === $b['type'] ) {
				continue;
			}
			$parts[] = $b['text'];
		}
		return implode( "\n", $parts );
	}
}
