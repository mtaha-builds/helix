<?php
/**
 * Meta title and description per post: storage, bulk list and (opt-in) front-end output.
 *
 * @package Helix
 */

namespace Helix\Features\SeoSuite;

defined( 'ABSPATH' ) || exit;

/**
 * Empty values fall back to WordPress's own title and the excerpt, so switching output on never
 * blanks a page. Switching output off removes every tag Helix adds.
 */
final class Meta {

	const TITLE = '_helix_seo_title';
	const DESC  = '_helix_seo_description';

	/**
	 * Public post types that have front-end pages.
	 *
	 * @return string[]
	 */
	public static function post_types() {
		$types = get_post_types(
			array(
				'public'             => true,
				'publicly_queryable' => true,
			)
		);
		$types['page'] = 'page';
		unset( $types['attachment'] );
		return array_values( $types );
	}

	/**
	 * Fallback description: the excerpt or the start of the content.
	 *
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function fallback_description( $post ) {
		if ( ! empty( $post->post_password ) ) {
			return ''; // Never print protected content.
		}
		$text = has_excerpt( $post ) ? $post->post_excerpt : strip_shortcodes( $post->post_content );
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( excerpt_remove_blocks( $text ) ) ) );
		if ( function_exists( 'mb_substr' ) && mb_strlen( $text ) > 158 ) {
			$text = rtrim( mb_substr( $text, 0, 155 ) ) . '…';
		} elseif ( strlen( $text ) > 158 ) {
			$text = rtrim( substr( $text, 0, 155 ) ) . '…';
		}
		return $text;
	}

	/**
	 * Row for the bulk table.
	 *
	 * @param \WP_Post $post Post.
	 * @return array
	 */
	public static function row( $post ) {
		$title = (string) get_post_meta( $post->ID, self::TITLE, true );
		$desc  = (string) get_post_meta( $post->ID, self::DESC, true );
		return array(
			'id'            => (int) $post->ID,
			'type'          => $post->post_type,
			'status'        => $post->post_status,
			'post_title'    => get_the_title( $post ),
			'url'           => (string) get_permalink( $post ),
			'edit_url'      => (string) get_edit_post_link( $post->ID, 'raw' ),
			'title'         => $title,
			'description'   => $desc,
			'default_title' => wp_strip_all_tags( get_the_title( $post ) ) . ' – ' . get_bloginfo( 'name' ),
			'default_description' => self::fallback_description( $post ),
			'has_schema'    => '' !== (string) get_post_meta( $post->ID, Schema::META, true ),
		);
	}

	/**
	 * Bulk list.
	 *
	 * @param array $args page, per_page, type, q, missing (title|description|'').
	 * @return array
	 */
	public static function query( array $args ) {
		$types = self::post_types();
		$type  = ! empty( $args['type'] ) && in_array( $args['type'], $types, true ) ? $args['type'] : $types;
		$qargs = array(
			'post_type'      => $type,
			'post_status'    => array( 'publish', 'future', 'draft', 'private' ),
			'posts_per_page' => max( 1, min( 100, (int) $args['per_page'] ) ),
			'paged'          => max( 1, (int) $args['page'] ),
			'orderby'        => 'modified',
			'order'          => 'DESC',
			's'              => isset( $args['q'] ) ? (string) $args['q'] : '',
			'no_found_rows'  => false,
			'ignore_sticky_posts' => true,
		);
		if ( ! empty( $args['missing'] ) ) {
			$key                 = 'title' === $args['missing'] ? self::TITLE : self::DESC;
			$qargs['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
				'relation' => 'OR',
				array(
					'key'     => $key,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'   => $key,
					'value' => '',
				),
			);
		}
		$q     = new \WP_Query( $qargs );
		$items = array();
		foreach ( $q->posts as $p ) {
			$items[] = self::row( $p );
		}
		return array(
			'items'    => $items,
			'total'    => (int) $q->found_posts,
			'page'     => (int) $qargs['paged'],
			'per_page' => (int) $qargs['posts_per_page'],
			'pages'    => (int) $q->max_num_pages,
		);
	}

	/**
	 * Save one post's meta.
	 *
	 * @param int    $post_id Post.
	 * @param string $title   Title ('' = use the default).
	 * @param string $desc    Description.
	 * @return array|\WP_Error
	 */
	public static function save( $post_id, $title, $desc ) {
		$post = get_post( (int) $post_id );
		if ( ! $post || ! in_array( $post->post_type, self::post_types(), true ) ) {
			return new \WP_Error( 'helix_seo_post', __( 'That page could not be found.', 'helix' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'helix_seo_cap', __( 'You cannot edit this page.', 'helix' ), array( 'status' => 403 ) );
		}
		// mb_substr so a French or other accented title is never cut in the middle of a character.
		$cut   = function_exists( 'mb_substr' ) ? 'mb_substr' : 'substr';
		$title = $cut( sanitize_text_field( (string) $title ), 0, 200 );
		$desc  = $cut( sanitize_textarea_field( (string) $desc ), 0, 400 );
		foreach ( array(
			self::TITLE => $title,
			self::DESC => $desc,
		) as $k => $v ) {
			if ( '' === $v ) {
				delete_post_meta( $post->ID, $k );
			} else {
				update_post_meta( $post->ID, $k, wp_slash( $v ) );
			}
		}
		return self::row( $post );
	}

	/**
	 * pre_get_document_title filter.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	public static function filter_title( $title ) {
		if ( is_singular() ) {
			$custom = (string) get_post_meta( get_queried_object_id(), self::TITLE, true );
			if ( '' !== $custom ) {
				// WordPress prints a pre_get_document_title value without escaping it.
				return esc_html( $custom );
			}
		}
		return $title;
	}

	/**
	 * jetpack_open_graph_tags: put the Helix title and description into Jetpack's own tags.
	 *
	 * @param array $tags Tags.
	 * @return array
	 */
	public static function filter_jetpack_og( $tags ) {
		if ( ! is_array( $tags ) || ! is_singular() ) {
			return $tags;
		}
		$id    = get_queried_object_id();
		$title = (string) get_post_meta( $id, self::TITLE, true );
		$desc  = (string) get_post_meta( $id, self::DESC, true );
		if ( '' !== $title ) {
			$tags['og:title'] = $title;
		}
		if ( '' !== $desc ) {
			$tags['og:description'] = $desc;
		}
		return $tags;
	}

	/**
	 * wp_head: description and Open Graph basics for singular pages.
	 *
	 * @return void
	 */
	public static function output() {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$desc  = (string) get_post_meta( $post->ID, self::DESC, true );
		$title = (string) get_post_meta( $post->ID, self::TITLE, true );
		if ( '' === $desc ) {
			$desc = self::fallback_description( $post );
		}
		if ( '' !== $desc ) {
			echo '<meta name="description" content="' . esc_attr( $desc ) . '" />' . "\n";
		}
		// Jetpack (always present on WordPress.com) prints its own Open Graph tags: feed it our
		// values instead of printing a second, conflicting set.
		if ( has_action( 'wp_head', 'jetpack_og_tags' ) ) {
			return;
		}
		if ( '' !== $desc ) {
			echo '<meta property="og:description" content="' . esc_attr( $desc ) . '" />' . "\n";
		}
		echo '<meta property="og:title" content="' . esc_attr( '' !== $title ? $title : wp_strip_all_tags( get_the_title( $post ) ) ) . '" />' . "\n";
		echo '<meta property="og:url" content="' . esc_url( get_permalink( $post ) ) . '" />' . "\n";
	}

	/**
	 * Coverage counts for the overview.
	 *
	 * @return array
	 */
	public static function coverage() {
		global $wpdb;
		$types = self::post_types();
		$in    = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ($in)", $types ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$desc  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value <> '' WHERE p.post_status = 'publish' AND p.post_type IN ($in)", array_merge( array( self::DESC ), $types ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$title = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value <> '' WHERE p.post_status = 'publish' AND p.post_type IN ($in)", array_merge( array( self::TITLE ), $types ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		return array(
			'published'  => $total,
			'with_title' => $title,
			'with_desc'  => $desc,
		);
	}
}
