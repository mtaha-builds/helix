<?php
/**
 * Structured data (JSON-LD): site-wide templates, per-post graphs, validation and wp_head output.
 *
 * @package Helix
 */

namespace Helix\Features\SeoSuite;

defined( 'ABSPATH' ) || exit;

/**
 * Nodes are stored as schema.org objects (the editor builds them from a form). Template values may
 * use {{placeholders}} that are filled per page at output time.
 */
final class Schema {

	const META     = '_helix_seo_schema';
	const OPTION   = 'helix_seo_suite_schema_templates';
	const TYPES    = array( 'Organization', 'LocalBusiness', 'WebSite', 'Article', 'BlogPosting', 'FAQPage', 'Product', 'BreadcrumbList', 'Person', 'Event', 'Service' );
	const MAX_SIZE = 32768;

	/**
	 * Required (errors) and recommended (warnings) properties per type, following Google's
	 * rich-result documentation where one exists.
	 *
	 * @return array
	 */
	public static function rules() {
		return array(
			'Organization'   => array( array( 'name', 'url' ), array( 'logo', 'sameAs' ) ),
			'LocalBusiness'  => array( array( 'name', 'address' ), array( 'telephone', 'openingHours', 'geo', 'image', 'url' ) ),
			'WebSite'        => array( array( 'name', 'url' ), array( 'potentialAction' ) ),
			'Article'        => array( array( 'headline' ), array( 'image', 'datePublished', 'author' ) ),
			'BlogPosting'    => array( array( 'headline' ), array( 'image', 'datePublished', 'author' ) ),
			'FAQPage'        => array( array( 'mainEntity' ), array() ),
			'Product'        => array( array( 'name' ), array( 'image', 'description', 'offers', 'brand' ) ),
			'BreadcrumbList' => array( array( 'itemListElement' ), array() ),
			'Person'         => array( array( 'name' ), array( 'url', 'jobTitle', 'sameAs' ) ),
			'Event'          => array( array( 'name', 'startDate', 'location' ), array( 'endDate', 'image', 'description', 'eventStatus', 'offers' ) ),
			'Service'        => array( array( 'name' ), array( 'provider', 'areaServed', 'description', 'serviceType' ) ),
		);
	}

	/**
	 * Recursively sanitise a node: keys limited to schema-like names, strings stripped of tags.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Depth.
	 * @return mixed
	 */
	public static function clean( $value, $depth = 0 ) {
		if ( $depth > 8 ) {
			return null;
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				if ( is_string( $k ) && ! preg_match( '/^@?[A-Za-z][A-Za-z0-9_]{0,60}$/', $k ) ) {
					continue;
				}
				$c = self::clean( $v, $depth + 1 );
				if ( null === $c || '' === $c || array() === $c ) {
					continue;
				}
				$out[ $k ] = $c;
			}
			return $out;
		}
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return trim( wp_strip_all_tags( $value ) );
		}
		return null;
	}

	/**
	 * Validate one node.
	 *
	 * @param array $node Node.
	 * @return array [ errors[], warnings[] ]
	 */
	public static function validate( $node ) {
		$errors   = array();
		$warnings = array();
		if ( ! is_array( $node ) || empty( $node['@type'] ) || ! is_string( $node['@type'] ) ) {
			return array( array( __( 'Missing @type.', 'helix' ) ), array() );
		}
		$type  = $node['@type'];
		$rules = self::rules();
		if ( ! isset( $rules[ $type ] ) ) {
			return array( array( sprintf( /* translators: %s: type */ __( '%s is not a type this editor supports.', 'helix' ), $type ) ), array() );
		}
		foreach ( $rules[ $type ][0] as $prop ) {
			if ( empty( $node[ $prop ] ) ) {
				/* translators: 1: property, 2: type */
				$errors[] = sprintf( __( '“%1$s” is required for %2$s.', 'helix' ), $prop, $type );
			}
		}
		foreach ( $rules[ $type ][1] as $prop ) {
			if ( empty( $node[ $prop ] ) ) {
				/* translators: 1: property, 2: type */
				$warnings[] = sprintf( __( '“%1$s” is recommended for %2$s.', 'helix' ), $prop, $type );
			}
		}
		foreach ( array( 'url', 'logo', 'image' ) as $prop ) {
			if ( ! empty( $node[ $prop ] ) && is_string( $node[ $prop ] ) && false === strpos( $node[ $prop ], '{{' ) && ! wp_http_validate_url( $node[ $prop ] ) ) {
				/* translators: %s: property */
				$errors[] = sprintf( __( '“%s” must be a full URL starting with https://.', 'helix' ), $prop );
			}
		}
		foreach ( array( 'datePublished', 'dateModified', 'startDate', 'endDate' ) as $prop ) {
			if ( ! empty( $node[ $prop ] ) && is_string( $node[ $prop ] ) && false === strpos( $node[ $prop ], '{{' ) && ! preg_match( '/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?([+-]\d{2}:?\d{2}|Z)?)?$/', $node[ $prop ] ) ) {
				/* translators: %s: property */
				$errors[] = sprintf( __( '“%s” must be an ISO 8601 date, for example 2026-05-31 or 2026-05-31T19:00+02:00.', 'helix' ), $prop );
			}
		}
		if ( 'FAQPage' === $type && ! empty( $node['mainEntity'] ) && is_array( $node['mainEntity'] ) ) {
			foreach ( array_values( $node['mainEntity'] ) as $i => $q ) {
				if ( empty( $q['name'] ) || empty( $q['acceptedAnswer']['text'] ) ) {
					/* translators: %d: question number */
					$errors[] = sprintf( __( 'Question %d needs both a question and an answer.', 'helix' ), $i + 1 );
				}
			}
		}
		if ( 'Product' === $type && empty( $node['offers'] ) && empty( $node['review'] ) && empty( $node['aggregateRating'] ) ) {
			$warnings[] = __( 'Google shows product rich results only with offers, a review or an aggregate rating.', 'helix' );
		}
		if ( 'Event' === $type && ! empty( $node['location'] ) && is_array( $node['location'] ) && empty( $node['location']['name'] ) && empty( $node['location']['url'] ) ) {
			$errors[] = __( 'The event location needs a name (or a URL for online events).', 'helix' );
		}
		return array( $errors, $warnings );
	}

	/**
	 * Site-wide templates.
	 *
	 * @return array
	 */
	public static function templates() {
		$t = get_option( self::OPTION, array() );
		return is_array( $t ) ? array_values( $t ) : array();
	}

	/**
	 * Save templates (each: id, label, scope, enabled, node).
	 *
	 * @param array $items Items.
	 * @return array|\WP_Error
	 */
	public static function save_templates( array $items ) {
		$out = array();
		foreach ( array_slice( $items, 0, 30 ) as $it ) {
			if ( ! is_array( $it ) || empty( $it['node'] ) || ! is_array( $it['node'] ) ) {
				continue;
			}
			$node = self::clean( $it['node'] );
			if ( empty( $node['@type'] ) || ! in_array( $node['@type'], self::TYPES, true ) ) {
				continue;
			}
			$scope = isset( $it['scope'] ) ? sanitize_text_field( (string) $it['scope'] ) : 'site';
			if ( ! preg_match( '/^(site|front|post_type:[a-z0-9_\-]{1,20})$/', $scope ) ) {
				$scope = 'site';
			}
			$out[] = array(
				'id'      => isset( $it['id'] ) && preg_match( '/^[a-z0-9]{4,20}$/', (string) $it['id'] ) ? (string) $it['id'] : strtolower( wp_generate_password( 10, false ) ),
				'label'   => isset( $it['label'] ) ? substr( sanitize_text_field( (string) $it['label'] ), 0, 80 ) : $node['@type'],
				'scope'   => $scope,
				'enabled' => ! empty( $it['enabled'] ),
				'node'    => $node,
			);
		}
		if ( strlen( (string) wp_json_encode( $out ) ) > self::MAX_SIZE * 4 ) {
			return new \WP_Error( 'helix_seo_schema_size', __( 'The templates are too large.', 'helix' ), array( 'status' => 400 ) );
		}
		update_option( self::OPTION, $out, false );
		return $out;
	}

	/**
	 * Per-post nodes.
	 *
	 * @param int $post_id Post.
	 * @return array
	 */
	public static function for_post( $post_id ) {
		$raw = get_post_meta( (int) $post_id, self::META, true );
		$val = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : array();
		return is_array( $val ) ? $val : array();
	}

	/**
	 * Save per-post nodes.
	 *
	 * @param int   $post_id Post.
	 * @param array $nodes   Nodes.
	 * @return array|\WP_Error
	 */
	public static function save_post_nodes( $post_id, array $nodes ) {
		$clean = array();
		foreach ( array_slice( $nodes, 0, 10 ) as $n ) {
			$n = self::clean( $n );
			if ( ! empty( $n['@type'] ) && in_array( $n['@type'], self::TYPES, true ) ) {
				$clean[] = $n;
			}
		}
		$json = (string) wp_json_encode( $clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( strlen( $json ) > self::MAX_SIZE ) {
			return new \WP_Error( 'helix_seo_schema_size', __( 'Structured data for one page is limited to 32 KB.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( $clean ) {
			update_post_meta( (int) $post_id, self::META, wp_slash( $json ) );
		} else {
			delete_post_meta( (int) $post_id, self::META );
		}
		return $clean;
	}

	/**
	 * Placeholder values for the current request.
	 *
	 * @param \WP_Post|null $post Post.
	 * @return array
	 */
	public static function vars( $post = null ) {
		$logo_id = (int) get_theme_mod( 'custom_logo' );
		$vars    = array(
			'site_name'   => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
			'site_url'    => home_url( '/' ),
			'site_description' => html_entity_decode( get_bloginfo( 'description' ), ENT_QUOTES, 'UTF-8' ),
			'logo'        => $logo_id ? (string) wp_get_attachment_image_url( $logo_id, 'full' ) : get_site_icon_url( 512 ),
			'search_url'  => home_url( '/?s={search_term_string}' ),
			'page_url'    => '',
			'title'       => '',
			'excerpt'     => '',
			'image'       => '',
			'date_published' => '',
			'date_modified'  => '',
			'author'      => '',
		);
		if ( $post instanceof \WP_Post ) {
			$vars['page_url']       = (string) get_permalink( $post );
			$vars['title']          = html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' );
			$vars['excerpt']        = post_password_required( $post ) ? '' : html_entity_decode( wp_strip_all_tags( get_the_excerpt( $post ) ), ENT_QUOTES, 'UTF-8' );
			$vars['image']          = (string) get_the_post_thumbnail_url( $post, 'full' );
			$vars['date_published'] = get_post_time( 'c', true, $post );
			$vars['date_modified']  = get_post_modified_time( 'c', true, $post );
			$vars['author']         = get_the_author_meta( 'display_name', (int) $post->post_author );
		}
		return $vars;
	}

	/**
	 * Replace {{placeholders}} recursively; drop values that end up empty.
	 *
	 * @param mixed $value Value.
	 * @param array $vars  Vars.
	 * @return mixed
	 */
	public static function fill( $value, array $vars ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$f = self::fill( $v, $vars );
				if ( '' !== $f && null !== $f && array() !== $f ) {
					$out[ $k ] = $f;
				}
			}
			return $out;
		}
		if ( ! is_string( $value ) || false === strpos( $value, '{{' ) ) {
			return $value;
		}
		return trim(
			preg_replace_callback(
				'/\{\{\s*([a-z_]+)\s*\}\}/',
				function ( $m ) use ( $vars ) {
					return isset( $vars[ $m[1] ] ) ? (string) $vars[ $m[1] ] : '';
				},
				$value
			)
		);
	}

	/**
	 * Breadcrumbs for the current singular page (Home › ancestors/category › page).
	 *
	 * @param \WP_Post $post Post.
	 * @return array
	 */
	public static function breadcrumbs( $post ) {
		$items = array(
			array(
				'name' => get_bloginfo( 'name' ),
				'url'  => home_url( '/' ),
			),
		);
		if ( 'page' === $post->post_type ) {
			foreach ( array_reverse( get_post_ancestors( $post ) ) as $aid ) {
				$items[] = array(
					'name' => get_the_title( $aid ),
					'url'  => get_permalink( $aid ),
				);
			}
		} elseif ( 'post' === $post->post_type ) {
			$cats = get_the_category( $post->ID );
			if ( $cats ) {
				$items[] = array(
					'name' => $cats[0]->name,
					'url'  => get_category_link( $cats[0] ),
				);
			}
		}
		$items[] = array(
			'name' => get_the_title( $post ),
			'url'  => get_permalink( $post ),
		);
		$list = array();
		foreach ( $items as $i => $it ) {
			$list[] = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => wp_strip_all_tags( (string) $it['name'] ),
				'item'     => (string) $it['url'],
			);
		}
		return $list;
	}

	/**
	 * The graph for the current request.
	 *
	 * @param \WP_Post|null $post      Post (singular) or null.
	 * @param bool          $is_front  Front page.
	 * @return array
	 */
	public static function graph( $post, $is_front ) {
		$vars  = self::vars( $post );
		$nodes = array();
		foreach ( self::templates() as $t ) {
			if ( empty( $t['enabled'] ) ) {
				continue;
			}
			$scope = $t['scope'];
			$ok    = 'site' === $scope || ( 'front' === $scope && $is_front ) || ( 0 === strpos( $scope, 'post_type:' ) && $post && $post->post_type === substr( $scope, 10 ) && ! $is_front );
			if ( $ok ) {
				$nodes[] = $t['node'];
			}
		}
		if ( $post ) {
			foreach ( self::for_post( $post->ID ) as $n ) {
				$nodes[] = $n;
			}
		}
		$out = array();
		foreach ( $nodes as $n ) {
			if ( 'BreadcrumbList' === ( isset( $n['@type'] ) ? $n['@type'] : '' ) && ( empty( $n['itemListElement'] ) || 'auto' === $n['itemListElement'] ) ) {
				if ( ! $post || $is_front ) {
					continue;
				}
				$n['itemListElement'] = self::breadcrumbs( $post );
			}
			$n = self::fill( $n, $vars );
			list( $errors ) = self::validate( $n );
			if ( ! $errors ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	/**
	 * wp_head output (only when the opt-in setting is on and no SEO plugin conflicts).
	 *
	 * @return void
	 */
	public static function output() {
		if ( is_admin() || is_feed() || is_404() || is_search() ) {
			return;
		}
		$post  = is_singular() ? get_queried_object() : null;
		$graph = self::graph( $post instanceof \WP_Post ? $post : null, is_front_page() );
		if ( ! $graph ) {
			return;
		}
		$doc  = array(
			'@context' => 'https://schema.org',
			'@graph'   => $graph,
		);
		$json = wp_json_encode( $doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );
		if ( $json ) {
			echo "\n<script type=\"application/ld+json\" class=\"helix-schema\">" . $json . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- JSON with HEX_TAG.
		}
	}

	/**
	 * Every stored per-post node with errors (for findings).
	 *
	 * @param int $limit Limit.
	 * @return array [ [ post_id, title, type, errors ] ]
	 */
	public static function errors( $limit = 50 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 500", self::META ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$post = get_post( (int) $r['post_id'] );
			if ( ! $post || 'publish' !== $post->post_status ) {
				continue;
			}
			$nodes = json_decode( (string) $r['meta_value'], true );
			$vars  = self::vars( $post );
			foreach ( is_array( $nodes ) ? $nodes : array() as $n ) {
				if ( 'BreadcrumbList' === ( isset( $n['@type'] ) ? $n['@type'] : '' ) && ( empty( $n['itemListElement'] ) || 'auto' === $n['itemListElement'] ) ) {
					continue;
				}
				list( $errors ) = self::validate( self::fill( $n, $vars ) );
				if ( $errors ) {
					$out[] = array(
						'post_id' => (int) $post->ID,
						'title'   => get_the_title( $post ),
						'type'    => isset( $n['@type'] ) ? (string) $n['@type'] : '?',
						'errors'  => $errors,
					);
				}
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		foreach ( self::templates() as $t ) {
			if ( empty( $t['enabled'] ) ) {
				continue;
			}
			$n = $t['node'];
			if ( 'BreadcrumbList' === $n['@type'] ) {
				continue;
			}
			list( $errors ) = self::validate( self::fill( $n, self::vars( null ) ) );
			$post_scoped    = 0 === strpos( $t['scope'], 'post_type:' );
			if ( $errors && ! $post_scoped ) {
				$out[] = array(
					'post_id' => 0,
					'title'   => $t['label'],
					'type'    => $n['@type'],
					'errors'  => $errors,
				);
			}
		}
		return $out;
	}
}
