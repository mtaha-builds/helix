<?php
/**
 * WordPress glue: applying reviewed alt text, writer changes, undo, Audits integration, fix guides.
 * Every write here starts from an explicit, confirmed click in the admin and is logged for undo.
 *
 * @package Helix
 */

namespace Helix\Features\A11yFixes;

use Helix\Core\Events;
use Helix\Knowledge\Registry as Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * Service layer.
 */
final class Service {

	/**
	 * Singular label of a post type ('' for unregistered types).
	 *
	 * @param string $type Post type.
	 * @return string
	 */
	public static function type_label( $type ) {
		$obj = get_post_type_object( (string) $type );
		return $obj && isset( $obj->labels->singular_name ) ? (string) $obj->labels->singular_name : (string) $type;
	}

	/**
	 * Image row for the API, with ranked suggestions.
	 *
	 * @param array $row DB row.
	 * @return array
	 */
	public static function image_to_api( array $row ) {
		$ctx  = json_decode( (string) $row['context'], true );
		$ctx  = is_array( $ctx ) ? $ctx : array();
		$cand = AltSuggest::candidates( array_merge( $ctx, array( 'file' => $row['file'] ? $row['file'] : $row['src'] ) ) );
		if ( ! empty( $ctx['library_alt'] ) ) {
			array_unshift(
				$cand,
				array(
					'text'   => AltSuggest::clean( $ctx['library_alt'] ),
					'source' => 'library',
				)
			);
		}
		$post      = (int) $row['post_id'] ? get_post( (int) $row['post_id'] ) : null;
		$att       = (int) $row['attachment_id'];
		$thumb     = $att ? wp_get_attachment_image_url( $att, 'thumbnail' ) : '';
		$builder   = isset( $ctx['builder'] ) ? (string) $ctx['builder'] : '';
		$can_apply = 'media' === $row['source'] ? ( $att && current_user_can( 'edit_post', $att ) ) : ( $post && '' === $builder && current_user_can( 'edit_post', $post->ID ) );
		return array(
			'id'            => (int) $row['id'],
			'source'        => (string) $row['source'],
			'status'        => (string) $row['status'],
			'attachment_id' => $att,
			'post_id'       => $post ? (int) $post->ID : 0,
			'post_title'    => $post ? get_the_title( $post ) : '',
			'post_type'     => $post ? self::type_label( $post->post_type ) : '',
			'src'           => esc_url_raw( (string) $row['src'] ),
			'thumb'         => $thumb ? esc_url_raw( $thumb ) : esc_url_raw( (string) $row['src'] ),
			'file'          => (string) $row['file'],
			'alt_value'     => isset( $row['alt_value'] ) ? (string) $row['alt_value'] : '',
			'suggestions'   => array_slice( $cand, 0, 4 ),
			'context'       => array(
				'caption'    => isset( $ctx['caption'] ) ? (string) $ctx['caption'] : '',
				'figcaption' => isset( $ctx['figcaption'] ) ? (string) $ctx['figcaption'] : '',
				'heading'    => isset( $ctx['heading'] ) ? (string) $ctx['heading'] : '',
				'title'      => isset( $ctx['title'] ) ? (string) $ctx['title'] : '',
			),
			'builder'       => $builder,
			'can_apply'     => (bool) $can_apply,
			'edit_url'      => 'media' === $row['source'] ? ( $att ? get_edit_post_link( $att, 'raw' ) : '' ) : ( $post ? ( 'elementor' === $builder ? admin_url( 'post.php?post=' . $post->ID . '&action=elementor' ) : get_edit_post_link( $post->ID, 'raw' ) ) : '' ),
			'view_url'      => $post ? get_permalink( $post ) : '',
			'updated_at'    => Repository::iso( isset( $row['updated_at'] ) ? $row['updated_at'] : '' ),
		);
	}

	/**
	 * Save reviewed alt text (or mark decorative) for one image row.
	 *
	 * @param array  $row        Image row.
	 * @param string $alt        Alt text approved by the person.
	 * @param bool   $decorative Mark decorative (alt="").
	 * @return array|\WP_Error [ image, log_id ]
	 */
	public static function apply_alt( array $row, $alt, $decorative ) {
		$alt = $decorative ? '' : trim( sanitize_text_field( $alt ) );
		if ( ! $decorative && '' === $alt ) {
			return new \WP_Error( 'helix_a11y_fix_empty', __( 'Type the alt text first, or mark the image as decorative.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( Writer::len( $alt ) > 250 ) {
			return new \WP_Error( 'helix_a11y_fix_long', __( 'Alt text should be short: one sentence, under 250 characters. Put longer descriptions in the caption or the page.', 'helix' ), array( 'status' => 400 ) );
		}

		if ( 'media' === $row['source'] ) {
			$att = (int) $row['attachment_id'];
			if ( ! $att || 'attachment' !== get_post_type( $att ) || ! current_user_can( 'edit_post', $att ) ) {
				return new \WP_Error( 'helix_a11y_fix_forbidden', __( 'You cannot edit this media item.', 'helix' ), array( 'status' => 403 ) );
			}
			$old = (string) get_post_meta( $att, '_wp_attachment_image_alt', true );
			if ( $decorative ) {
				// The library has no "decorative" flag: keep the value empty and remember the decision.
				$log = Repository::log( 'alt_media', $att, '_wp_attachment_image_alt', $old, '', (int) $row['id'] );
			} else {
				update_post_meta( $att, '_wp_attachment_image_alt', wp_slash( $alt ) );
				$log = Repository::log( 'alt_media', $att, '_wp_attachment_image_alt', $old, $alt, (int) $row['id'] );
			}
		} else {
			$res = self::apply_content_alt( $row, $alt );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$log = $res;
		}

		Repository::update_image(
			(int) $row['id'],
			array(
				'status'    => $decorative ? 'decorative' : 'fixed',
				'alt_value' => $alt,
			)
		);
		Events::emit(
			'a11y_fix.alt_saved',
			'info',
			$decorative ? __( 'Image marked as decorative', 'helix' ) : __( 'Alt text saved', 'helix' ),
			array(
				'image'  => (int) $row['id'],
				'source' => $row['source'],
				'object' => 'media' === $row['source'] ? (int) $row['attachment_id'] : (int) $row['post_id'],
			)
		);
		return array(
			'image'  => self::image_to_api( Repository::image( (int) $row['id'] ) ),
			'log_id' => $log,
		);
	}

	/**
	 * Write alt into the exact <img> tag inside a post's content. A revision is stored by WordPress.
	 *
	 * @param array  $row Image row.
	 * @param string $alt Alt.
	 * @return int|\WP_Error Log id.
	 */
	private static function apply_content_alt( array $row, $alt ) {
		$post = get_post( (int) $row['post_id'] );
		$ctx  = json_decode( (string) $row['context'], true );
		$ctx  = is_array( $ctx ) ? $ctx : array();
		if ( ! $post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'helix_a11y_fix_forbidden', __( 'You cannot edit this content.', 'helix' ), array( 'status' => 403 ) );
		}
		if ( ! empty( $ctx['builder'] ) ) {
			return new \WP_Error( 'helix_a11y_fix_builder', __( 'This page is built with a page builder. Set the alt text in the builder or in the media library; editing the stored content would not change what visitors see.', 'helix' ), array( 'status' => 409 ) );
		}
		$html = (string) $post->post_content;
		$nth  = isset( $ctx['nth'] ) ? (int) $ctx['nth'] : 0;
		$hit  = null;
		$seen = -1;
		foreach ( AltSuggest::images_in_html( $html ) as $img ) {
			if ( $img['src'] === $row['src'] && ( null === $img['alt'] || '' === trim( $img['alt'] ) ) && ! $img['decorative'] ) {
				++$seen;
				if ( $seen === $nth ) {
					$hit = $img;
					break;
				}
			}
		}
		if ( ! $hit || ( ! empty( $ctx['tag_hash'] ) && md5( $hit['tag'] ) !== $ctx['tag_hash'] ) ) {
			return new \WP_Error( 'helix_a11y_fix_stale', __( 'The content changed since the last check, so Helix will not touch it. Run the alt text check again.', 'helix' ), array( 'status' => 409 ) );
		}
		$new_tag = AltSuggest::set_alt( $hit['tag'], $alt );
		$new     = substr_replace( $html, $new_tag, $hit['offset'], strlen( $hit['tag'] ) );
		// Block markup keeps image attributes in the block comment too; keep them in step when present.
		$new = self::sync_block_alt( $new, $hit['offset'], $alt );
		if ( self::kses_would_strip( $new ) ) {
			return self::kses_error();
		}

		$res = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post->ID,
					'post_content' => $new,
				)
			),
			true
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$saved = (string) get_post_field( 'post_content', $post->ID, 'raw' );
		return Repository::log( 'alt_content', $post->ID, md5( $saved ), $html, $alt, (int) $row['id'] );
	}

	/**
	 * For a user without unfiltered_html (for example a site admin on multisite), WordPress runs the
	 * whole post through KSES on save. If that would change anything else in the post (embeds, iframes,
	 * scripts, custom attributes), Helix refuses instead of silently stripping someone's markup.
	 *
	 * @param string $content Content about to be saved.
	 * @return bool
	 */
	private static function kses_would_strip( $content ) {
		if ( current_user_can( 'unfiltered_html' ) || ! has_filter( 'content_save_pre', 'wp_filter_post_kses' ) ) {
			return false;
		}
		return wp_kses_post( $content ) !== $content;
	}

	/**
	 * Error for kses_would_strip().
	 *
	 * @return \WP_Error
	 */
	private static function kses_error() {
		return new \WP_Error( 'helix_a11y_fix_kses', __( 'Saving here would make WordPress remove other code from this post (for example an embed), because your account cannot save unfiltered HTML. Helix did not change it. Add the alt text in the block editor instead, or ask an administrator who can.', 'helix' ), array( 'status' => 409 ) );
	}

	/**
	 * When the <img> sits in a core/image block whose comment carries an "alt" attribute, update it.
	 * (Core stores alt in the HTML, so usually nothing to do.)
	 *
	 * @param string $html   Content.
	 * @param int    $offset Offset of the img tag.
	 * @param string $alt    Alt.
	 * @return string
	 */
	private static function sync_block_alt( $html, $offset, $alt ) {
		$before = substr( $html, 0, $offset );
		$pos    = strrpos( $before, '<!-- wp:image' );
		if ( false === $pos || false !== strpos( substr( $before, $pos ), '<!-- /wp:image' ) ) {
			return $html;
		}
		$end = strpos( $html, '-->', $pos );
		if ( false === $end ) {
			return $html;
		}
		$comment = substr( $html, $pos, $end - $pos );
		if ( false === strpos( $comment, '"alt":' ) ) {
			return $html;
		}
		$json    = wp_json_encode( $alt, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
		$updated = preg_replace_callback(
			'/"alt":"(?:[^"\\\\]|\\\\.)*"/',
			static function () use ( $json ) {
				return '"alt":' . $json;
			},
			$comment,
			1
		);
		return substr( $html, 0, $pos ) . $updated . substr( $html, $end );
	}

	/**
	 * Undo one logged change, if what is stored now is still what Helix wrote.
	 *
	 * @param int $log_id Log id.
	 * @return array|\WP_Error
	 */
	public static function undo( $log_id ) {
		$log = Repository::log_row( $log_id );
		if ( ! $log ) {
			return new \WP_Error( 'helix_a11y_fix_no_log', __( 'Nothing to undo.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( $log['undone_at'] ) {
			return new \WP_Error( 'helix_a11y_fix_undone', __( 'This change was already undone.', 'helix' ), array( 'status' => 409 ) );
		}
		$id = (int) $log['object_id'];
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error( 'helix_a11y_fix_forbidden', __( 'You cannot edit this item.', 'helix' ), array( 'status' => 403 ) );
		}
		$conflict = new \WP_Error( 'helix_a11y_fix_conflict', __( 'This was changed again after Helix saved it, so undo would overwrite someone’s work. Edit it directly instead.', 'helix' ), array( 'status' => 409 ) );

		switch ( $log['action'] ) {
			case 'alt_media':
				if ( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) !== (string) $log['new_value'] ) {
					return $conflict;
				}
				update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( (string) $log['old_value'] ) );
				break;
			case 'alt_content':
				if ( md5( (string) get_post_field( 'post_content', $id, 'raw' ) ) !== $log['field'] ) {
					return $conflict;
				}
				if ( self::kses_would_strip( (string) $log['old_value'] ) ) {
					return self::kses_error();
				}
				$res = wp_update_post(
					wp_slash(
						array(
							'ID'           => $id,
							'post_content' => (string) $log['old_value'],
						)
					),
					true
				);
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				break;
			case 'title':
			case 'excerpt':
				$field = 'title' === $log['action'] ? 'post_title' : 'post_excerpt';
				if ( (string) get_post_field( $field, $id, 'raw' ) !== (string) $log['new_value'] ) {
					return $conflict;
				}
				if ( self::kses_would_strip( (string) get_post_field( 'post_content', $id, 'raw' ) ) ) {
					return self::kses_error();
				}
				$res = wp_update_post(
					wp_slash(
						array(
							'ID'   => $id,
							$field => (string) $log['old_value'],
						)
					),
					true
				);
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				break;
			case 'meta':
				if ( (string) get_post_meta( $id, $log['field'], true ) !== (string) $log['new_value'] ) {
					return $conflict;
				}
				if ( '' === (string) $log['old_value'] ) {
					delete_post_meta( $id, $log['field'] );
				} else {
					update_post_meta( $id, $log['field'], wp_slash( (string) $log['old_value'] ) );
				}
				break;
			default:
				return new \WP_Error( 'helix_a11y_fix_no_log', __( 'Nothing to undo.', 'helix' ), array( 'status' => 404 ) );
		}
		Repository::mark_undone( (int) $log['id'] );
		if ( (int) $log['image_id'] ) {
			$img = Repository::image( (int) $log['image_id'] );
			if ( $img ) {
				$ctx = json_decode( (string) $img['context'], true );
				if ( 'alt_content' === $log['action'] && is_array( $ctx ) ) {
					// The original tag is back; let the next apply find it again.
					$ctx['tag_hash'] = '';
				}
				Repository::update_image(
					(int) $img['id'],
					array(
						'status'    => 'missing',
						'alt_value' => '',
						'context'   => wp_json_encode( is_array( $ctx ) ? $ctx : array() ),
					)
				);
			}
		}
		Events::emit(
			'a11y_fix.undone',
			'info',
			__( 'A Helix change was undone', 'helix' ),
			array(
				'log' => (int) $log['id'],
				'action' => $log['action'],
			)
		);
		return array(
			'undone' => (int) $log['id'],
			'image'  => (int) $log['image_id'] && Repository::image( (int) $log['image_id'] ) ? self::image_to_api( Repository::image( (int) $log['image_id'] ) ) : null,
		);
	}

	/* -------------------------------------------------------------- writer */

	/**
	 * Where a meta description can be saved for a post: SEO plugin field, else the excerpt.
	 *
	 * @param \WP_Post $post Post.
	 * @return array [ kind meta|excerpt|none, key, label, current ]
	 */
	public static function meta_target( $post ) {
		$targets = array(
			array( defined( 'WPSEO_VERSION' ), '_yoast_wpseo_metadesc', 'Yoast SEO' ),
			array( defined( 'RANK_MATH_VERSION' ), 'rank_math_description', 'Rank Math' ),
			array( defined( 'SEOPRESS_VERSION' ), '_seopress_titles_desc', 'SEOPress' ),
			array( defined( 'THE_SEO_FRAMEWORK_VERSION' ), '_genesis_description', 'The SEO Framework' ),
		);
		foreach ( $targets as $t ) {
			if ( $t[0] ) {
				return array(
					'kind'    => 'meta',
					'key'     => $t[1],
					'label'   => $t[2],
					'current' => (string) get_post_meta( $post->ID, $t[1], true ),
				);
			}
		}
		if ( defined( 'AIOSEO_VERSION' ) ) {
			return array(
				'kind'    => 'none',
				'key'     => '',
				'label'   => 'All in One SEO',
				'current' => '',
			);
		}
		if ( post_type_supports( $post->post_type, 'excerpt' ) ) {
			return array(
				'kind'    => 'excerpt',
				'key'     => 'post_excerpt',
				'label'   => __( 'Excerpt', 'helix' ),
				'current' => (string) $post->post_excerpt,
			);
		}
		return array(
			'kind'    => 'none',
			'key'     => '',
			'label'   => '',
			'current' => '',
		);
	}

	/**
	 * Text of a post for analysis: post_content, or the page-builder copy when post_content is empty.
	 *
	 * @param \WP_Post $post Post.
	 * @return array [ html, source ]
	 */
	public static function post_html( $post ) {
		$html = (string) $post->post_content;
		if ( 'builder' === get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			$data = json_decode( (string) get_post_meta( $post->ID, '_elementor_data', true ), true );
			if ( is_array( $data ) ) {
				$parts = array();
				array_walk_recursive(
					$data,
					static function ( $v, $k ) use ( &$parts ) {
						if ( is_string( $v ) && in_array( $k, array( 'title', 'editor', 'description', 'text', 'content', 'heading', 'tab_content', 'description_text', 'title_text' ), true ) ) {
							$parts[] = '<p>' . $v . '</p>';
						}
					}
				);
				if ( $parts ) {
					return array( implode( "\n", $parts ), 'elementor' );
				}
			}
		}
		return array( $html, 'content' );
	}

	/**
	 * Full writer analysis for one post.
	 *
	 * @param \WP_Post $post Post.
	 * @return array
	 */
	public static function analyze_post( $post ) {
		list( $html, $source ) = self::post_html( $post );
		$text                  = Writer::plain_text( $html );
		$headings              = array();
		if ( preg_match_all( '#<h[1-6][^>]*>(.*?)</h[1-6]>#is', $html, $m ) ) {
			$headings = array_map( array( Writer::class, 'strip' ), $m[1] );
		}
		$term  = '';
		$terms = get_the_terms( $post, 'category' );
		if ( is_array( $terms ) && $terms && 'uncategorized' !== $terms[0]->slug ) {
			$term = $terms[0]->name;
		}
		$lang   = Writer::lang( function_exists( 'pll_get_post_language' ) ? (string) pll_get_post_language( $post->ID, 'locale' ) : get_locale() );
		$target = self::meta_target( $post );
		return array(
			'post'        => array(
				'id'        => (int) $post->ID,
				'title'     => (string) $post->post_title,
				'type'      => self::type_label( $post->post_type ),
				'edit_url'  => get_edit_post_link( $post->ID, 'raw' ),
				'view_url'  => get_permalink( $post ),
				'can_edit'  => current_user_can( 'edit_post', $post->ID ),
				'source'    => $source,
				'title_len' => Writer::len( $post->post_title ),
			),
			'meta_target' => $target,
			'meta'        => Writer::meta_suggestions( $text, $post->post_title ),
			'titles'      => Writer::title_suggestions( $post->post_title, get_bloginfo( 'name' ), $headings, $term ),
			'readability' => Writer::readability( $text, $lang ),
			'limits'      => array(
				'meta_min'  => Writer::META_MIN,
				'meta_max'  => Writer::META_MAX,
				'title_min' => Writer::TITLE_MIN,
				'title_max' => Writer::TITLE_MAX,
			),
		);
	}

	/**
	 * Apply a reviewed title or meta description to a post.
	 *
	 * @param \WP_Post $post  Post.
	 * @param string   $field title|meta.
	 * @param string   $value Value.
	 * @return array|\WP_Error
	 */
	public static function apply_writer( $post, $field, $value ) {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'helix_a11y_fix_forbidden', __( 'You cannot edit this content.', 'helix' ), array( 'status' => 403 ) );
		}
		$value = trim( sanitize_text_field( $value ) );
		if ( '' === $value ) {
			return new \WP_Error( 'helix_a11y_fix_empty', __( 'The text is empty.', 'helix' ), array( 'status' => 400 ) );
		}
		// wp_update_post() re-saves the whole post, content included, so the same KSES guard applies.
		$target = 'title' === $field ? null : self::meta_target( $post );
		if ( ( null === $target || 'excerpt' === $target['kind'] ) && self::kses_would_strip( (string) $post->post_content ) ) {
			return self::kses_error();
		}
		if ( 'title' === $field ) {
			$old = (string) $post->post_title;
			$res = wp_update_post(
				wp_slash(
					array(
						'ID'         => $post->ID,
						'post_title' => $value,
					)
				),
				true
			);
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$log = Repository::log( 'title', $post->ID, 'post_title', $old, (string) get_post_field( 'post_title', $post->ID, 'raw' ) );
		} else {
			// $target was resolved above.
			if ( 'none' === $target['kind'] ) {
				return new \WP_Error( 'helix_a11y_fix_no_target', __( 'Helix cannot save a description for this page. Copy it into your SEO plugin instead.', 'helix' ), array( 'status' => 409 ) );
			}
			if ( 'excerpt' === $target['kind'] ) {
				$old = (string) $post->post_excerpt;
				$res = wp_update_post(
					wp_slash(
						array(
							'ID'           => $post->ID,
							'post_excerpt' => $value,
						)
					),
					true
				);
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				$log = Repository::log( 'excerpt', $post->ID, 'post_excerpt', $old, (string) get_post_field( 'post_excerpt', $post->ID, 'raw' ) );
			} else {
				$old = (string) get_post_meta( $post->ID, $target['key'], true );
				update_post_meta( $post->ID, $target['key'], wp_slash( $value ) );
				$log = Repository::log( 'meta', $post->ID, $target['key'], $old, (string) get_post_meta( $post->ID, $target['key'], true ) );
			}
		}
		Events::emit( 'a11y_fix.writer_applied', 'info', 'title' === $field ? __( 'Title updated from a built-in suggestion', 'helix' ) : __( 'Meta description saved from a built-in suggestion', 'helix' ), array( 'post' => (int) $post->ID ) );
		return array(
			'log_id'   => $log,
			'analysis' => self::analyze_post( get_post( $post->ID ) ),
		);
	}

	/* ---------------------------------------------------- audits + guides */

	/**
	 * Latest finished accessibility audit, with each rule mapped to the Helix fix that addresses it.
	 *
	 * @param array $enabled Enabled fix ids.
	 * @return array
	 */
	public static function audit_link( array $enabled ) {
		$out = array(
			'available' => false,
			'run_at'    => null,
			'pages'     => 0,
			'rules'     => array(),
		);
		if ( ! class_exists( '\Helix\Features\Audits\Repository' ) || ! \Helix\Features\FeatureRegistry::is_enabled( 'audits' ) || ! \Helix\Features\Audits\Repository::ready() ) {
			return $out;
		}
		$run = \Helix\Features\Audits\Repository::latest_run( 'a11y', true );
		if ( ! $run ) {
			$out['available'] = true;
			return $out;
		}
		$map     = Fixes::rule_map();
		$summary = isset( $run['summary'] ) && is_array( $run['summary'] ) ? $run['summary'] : array();
		$rules   = isset( $summary['rules'] ) && is_array( $summary['rules'] ) ? $summary['rules'] : array();
		foreach ( $rules as $r ) {
			$id    = isset( $r['id'] ) ? (string) $r['id'] : '';
			$entry = isset( $map[ $id ] ) ? $map[ $id ] : array(
				'fixes' => array(),
				'tool'  => '',
			);
			$out['rules'][] = array(
				'id'         => $id,
				'help'       => isset( $r['help'] ) ? (string) $r['help'] : $id,
				'impact'     => isset( $r['impact'] ) ? (string) $r['impact'] : '',
				'pages'      => isset( $r['pages'] ) ? (int) $r['pages'] : 0,
				'nodes'      => isset( $r['nodes'] ) ? (int) $r['nodes'] : 0,
				'fixes'      => $entry['fixes'],
				'fixes_on'   => array_values( array_intersect( $entry['fixes'], $enabled ) ),
				'tool'       => $entry['tool'],
				'guide'      => 'audits.a11y.' . $id,
			);
		}
		$out['available'] = true;
		$out['run_at']    = Repository::iso( isset( $run['finished_at'] ) ? $run['finished_at'] : '' );
		$out['pages']     = isset( $run['total'] ) ? (int) $run['total'] : 0;
		return $out;
	}

	/**
	 * Knowledge code for an issue row (category.check, then module.check).
	 *
	 * @param array $issue Issue (API shape or DB row).
	 * @return string
	 */
	public static function code_for_issue( array $issue ) {
		$check = isset( $issue['check_slug'] ) ? (string) $issue['check_slug'] : ( isset( $issue['check'] ) ? (string) $issue['check'] : '' );
		foreach ( array( 'category', 'module' ) as $key ) {
			if ( ! empty( $issue[ $key ] ) && null !== Knowledge::get( strtolower( $issue[ $key ] . '.' . $check ) ) ) {
				return strtolower( $issue[ $key ] . '.' . $check );
			}
		}
		// Accessibility audit issues carry the axe rule id in evidence.
		$ev = isset( $issue['evidence'] ) && is_array( $issue['evidence'] ) ? $issue['evidence'] : array();
		foreach ( array( 'rule', 'rule_id' ) as $k ) {
			if ( ! empty( $ev[ $k ] ) && null !== Knowledge::get( 'audits.a11y.' . sanitize_key( $ev[ $k ] ) ) ) {
				return 'audits.a11y.' . sanitize_key( $ev[ $k ] );
			}
		}
		return '';
	}

	/**
	 * Step-by-step "how to fix" list built from a Knowledge entry (plus the issue's own recommendation).
	 *
	 * @param string $code  Knowledge code.
	 * @param array  $issue Optional issue.
	 * @return array|null
	 */
	public static function howto( $code, array $issue = array() ) {
		$entry = '' !== $code ? Knowledge::get( $code ) : null;
		$rec   = isset( $issue['recommendation'] ) && is_array( $issue['recommendation'] ) ? $issue['recommendation'] : array();
		if ( ! $entry && ! $rec ) {
			return null;
		}
		$steps = $entry && ! empty( $entry['steps'] ) ? array_values( array_map( 'strval', (array) $entry['steps'] ) ) : array();
		if ( ! $steps && ! empty( $rec['how'] ) ) {
			$steps = array_values( array_filter( array_map( 'trim', preg_split( '/(?<=\.)\s+(?=[A-Z])/', (string) $rec['how'] ) ) ) );
		}
		$where = ! empty( $rec['where'] ) ? (string) $rec['where'] : '';
		$title = $entry ? (string) $entry['title'] : ( ! empty( $rec['what'] ) ? (string) $rec['what'] : '' );
		$lines = array( $title, '' );
		foreach ( $steps as $i => $s ) {
			$lines[] = ( $i + 1 ) . '. ' . $s;
		}
		if ( $where ) {
			$lines[] = '';
			$lines[] = __( 'Where:', 'helix' ) . ' ' . $where;
		}
		if ( $entry && ! empty( $entry['snippet'] ) ) {
			$lines[] = '';
			$lines[] = (string) $entry['snippet'];
		}
		$fixes = array();
		if ( 0 === strpos( $code, 'audits.a11y.' ) ) {
			$map   = Fixes::rule_map();
			$rule  = substr( $code, strlen( 'audits.a11y.' ) );
			$fixes = isset( $map[ $rule ] ) ? $map[ $rule ] : array();
		}
		return array(
			'code'      => $code,
			'title'     => $title,
			'summary'   => $entry ? (string) $entry['summary'] : '',
			'why'       => $entry ? (string) $entry['why'] : ( ! empty( $rec['why'] ) ? (string) $rec['why'] : '' ),
			'steps'     => $steps,
			'where'     => $where,
			'snippet'   => $entry && ! empty( $entry['snippet'] ) ? (string) $entry['snippet'] : '',
			'lang'      => $entry && ! empty( $entry['snippet_lang'] ) ? (string) $entry['snippet_lang'] : '',
			'docs'      => $entry && ! empty( $entry['docs'] ) ? $entry['docs'] : array(),
			'effort'    => $entry ? (string) $entry['effort'] : '',
			'impact'    => $entry ? (string) $entry['impact'] : '',
			'plain'     => trim( implode( "\n", $lines ) ),
			'a11y_fix'  => $fixes,
			'developer' => ! empty( $rec['developer_required'] ),
		);
	}
}
