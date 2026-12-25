<?php
/**
 * Placeholder and dummy-content detection.
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

defined( 'ABSPATH' ) || exit;

/**
 * Pattern-based. Each hit carries a kind, the matched text and a confidence.
 */
final class Placeholders {

	/**
	 * Text patterns: kind => [ regex, confidence ].
	 *
	 * @return array<string,array{0:string,1:string,2:string}>
	 */
	public static function patterns(): array {
		return array(
			'lorem'      => array( '/\b(lorem ipsum|dolor sit amet|consectetur adipiscing|sed do eiusmod)\b/iu', 'confirmed', __( 'Lorem ipsum filler', 'helix' ) ),
			'wp_default' => array( '/(Welcome to WordPress\. This is your first post|This is an example page\. It|Hi there! I\'m a bike messenger|The XYZ Doohickey Company|Bienvenue sur WordPress\. Ceci est votre premier article|Ceci est une page d’exemple|Ceci est une page d\'exemple)/iu', 'confirmed', __( 'WordPress default text', 'helix' ) ),
			'elementor'  => array( '/(Add Your Heading Text Here|Click edit button to change this text|I am text block\. Click edit button|Ajoutez votre texte de titre ici|Cliquez sur le bouton Modifier pour changer ce texte|Je suis un bloc de texte)/iu', 'confirmed', __( 'Elementor placeholder text', 'helix' ) ),
			'marker'     => array( '/(?<![\p{L}\-])(TBD|TODO|TBA|FIXME|XXX+|\[placeholder\]|\[insert [^\]]{1,40}\])(?![\p{L}\-])/u', 'likely', __( 'Editing marker', 'helix' ) ),
			'soon'       => array( '/\b(coming soon|content coming|bientôt disponible|contenu à venir|page en construction|under construction)\b/iu', 'possible', __( '"Coming soon" text', 'helix' ) ),
			'example'    => array( '/\b[\w.+-]*@?example\.(com|org|net)\b|\b(your@email|email@domain\.com|you@yourdomain)\b/iu', 'likely', __( 'Example address', 'helix' ) ),
			'phone'      => array( '/(\(\d{3}\)\s?555[-.\s]\d{4}|\b\d{3}[-.\s]555[-.\s]\d{4}\b|\b555[-.]\d{4}\b|\b(123[-.\s]?456[-.\s]?7890)\b)/u', 'likely', __( 'Fictional phone number', 'helix' ) ),
			'address'    => array( '/\b(123 Main St(reet)?|1234 Street Name|Your Address Here|Votre adresse ici)\b/iu', 'likely', __( 'Placeholder address', 'helix' ) ),
		);
	}

	/**
	 * Default-looking image filenames.
	 *
	 * @var string
	 */
	const IMAGE_RE = '#(?:^|/)(?:placeholder|image|img|dsc|dscn|dcim|untitled|sample|default|photo|screenshot|screen-shot|capture|unnamed|pexels-photo|stock)[-_ ]?(?:\d+|\(\d+\)|[-_]\d+x\d+)*(?:-scaled)?\.(?:jpe?g|png|gif|webp|avif)$#i';

	/**
	 * Detect placeholders in one post.
	 *
	 * @param \WP_Post $post  Post.
	 * @param string   $text  Plain text (headings + body).
	 * @param array    $images Images from the extractor.
	 * @param int      $words Word count.
	 * @return array<int,array{kind:string,match:string,confidence:string,label:string}>
	 */
	public static function detect( \WP_Post $post, string $text, array $images, int $words ): array {
		$hits  = array();
		$title = (string) $post->post_title;

		if ( 1 === (int) $post->ID && preg_match( '/^(Hello world!?|Bonjour tout le monde\s?!?)$/iu', trim( $title ) ) ) {
			$hits[] = self::hit( 'wp_default', $title, 'confirmed', __( 'Default "Hello world!" post', 'helix' ) );
		} elseif ( 'page' === $post->post_type && preg_match( '/^(Sample Page|Page d’exemple|Page d\'exemple)$/iu', trim( $title ) ) ) {
			$hits[] = self::hit( 'wp_default', $title, 'confirmed', __( 'Default "Sample Page"', 'helix' ) );
		}
		if ( preg_match( '/^(\(no title\)|untitled|draft|test|test page|new page|page|copy of .*|.* - copy)$/iu', trim( $title ) ) || '' === trim( $title ) ) {
			$hits[] = self::hit( 'title', '' === trim( $title ) ? __( '(no title)', 'helix' ) : $title, 'possible', __( 'Placeholder or missing title', 'helix' ) );
		}

		foreach ( self::patterns() as $kind => $def ) {
			if ( preg_match_all( $def[0], $text, $m ) ) {
				$seen = array();
				foreach ( $m[0] as $match ) {
					$k = Text::lower( $match );
					if ( isset( $seen[ $k ] ) ) {
						continue;
					}
					$seen[ $k ] = true;
					$hits[]     = self::hit( $kind, $match, $def[1], $def[2] );
					if ( count( $seen ) >= 3 ) {
						break;
					}
				}
			}
		}

		foreach ( $images as $img ) {
			$src  = isset( $img['src'] ) ? (string) $img['src'] : '';
			$path = (string) wp_parse_url( $src, PHP_URL_PATH );
			if ( false !== strpos( $path, 'elementor/assets/images/placeholder' ) ) {
				$hits[] = self::hit( 'elementor', basename( $path ), 'confirmed', __( 'Elementor placeholder image', 'helix' ) );
			} elseif ( '' !== $path && preg_match( self::IMAGE_RE, $path ) ) {
				$hits[] = self::hit( 'image_name', basename( $path ), 'possible', __( 'Default-looking image filename', 'helix' ) );
			}
		}

		if ( 0 === $words && empty( $images ) ) {
			$hits[] = self::hit( 'empty', '', 'likely', __( 'Published with no content', 'helix' ) );
		}
		return $hits;
	}

	/**
	 * Build a hit.
	 *
	 * @param string $kind       Kind.
	 * @param string $match      Matched text.
	 * @param string $confidence Confidence.
	 * @param string $label      Label.
	 * @return array
	 */
	private static function hit( string $kind, string $match, string $confidence, string $label ): array {
		return array(
			'kind'       => $kind,
			'match'      => function_exists( 'mb_substr' ) ? mb_substr( $match, 0, 120 ) : substr( $match, 0, 120 ),
			'confidence' => $confidence,
			'label'      => $label,
		);
	}

	/**
	 * Strong hits count toward the "placeholder" flag; weak ones are shown only.
	 *
	 * @param array $hits Hits.
	 * @return bool
	 */
	public static function has_strong( array $hits ): bool {
		foreach ( $hits as $h ) {
			if ( 'possible' !== $h['confidence'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Regex used for highlighting.
	 *
	 * @return string[]
	 */
	public static function highlight_patterns(): array {
		$out = array();
		foreach ( self::patterns() as $def ) {
			$out[] = $def[0];
		}
		return $out;
	}
}
