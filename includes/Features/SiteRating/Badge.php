<?php
/**
 * Shareable SVG grade badge. Off until a manager creates a link; the token is stored hashed only.
 *
 * @package Helix
 */

namespace Helix\Features\SiteRating;

defined( 'ABSPATH' ) || exit;

/**
 * Token management and SVG rendering.
 */
final class Badge {

	/**
	 * Option holding { hash, created_at, created_by, hint }.
	 */
	const OPTION = 'helix_rating_badge';

	/**
	 * Requests allowed per minute (whole site, no IPs stored).
	 */
	const RATE_LIMIT = 240;

	/**
	 * Stored state.
	 *
	 * @return array|null
	 */
	public static function state() {
		$s = get_option( self::OPTION );
		return is_array( $s ) && ! empty( $s['hash'] ) ? $s : null;
	}

	/**
	 * Public description (never the token).
	 *
	 * @return array
	 */
	public static function describe() {
		$s = self::state();
		return array(
			'enabled'    => (bool) $s,
			'created_at' => $s ? (string) $s['created_at'] : null,
			'created_by' => $s ? (int) $s['created_by'] : 0,
			'hint'       => $s ? (string) $s['hint'] : '',
			'preview'    => self::svg( Rating::current() ),
		);
	}

	/**
	 * Create (or replace) the badge link. Returns the plain token once.
	 *
	 * @return array { token, url, embed, ...describe }
	 */
	public static function create() {
		$token = wp_generate_password( 32, false, false );
		update_option(
			self::OPTION,
			array(
				'hash'       => hash( 'sha256', $token ),
				'created_at' => gmdate( 'c' ),
				'created_by' => get_current_user_id(),
				'hint'       => substr( $token, -4 ),
			),
			false
		);
		$url = self::url( $token );
		return array_merge(
			self::describe(),
			array(
				'token' => $token,
				'url'   => $url,
				'embed' => '<img src="' . esc_url( $url ) . '" alt="' . esc_attr__( 'Helix site grade', 'helix' ) . '">',
			)
		);
	}

	/**
	 * Revoke the link.
	 *
	 * @return void
	 */
	public static function revoke() {
		delete_option( self::OPTION );
		delete_transient( 'helix_rating_badge_svg' );
	}

	/**
	 * Public URL for a token.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function url( $token ) {
		return add_query_arg( 't', rawurlencode( $token ), rest_url( 'helix/v1/rating/badge.svg' ) );
	}

	/**
	 * Constant-time token check.
	 *
	 * @param string $token Token.
	 * @return bool
	 */
	public static function verify( $token ) {
		$s = self::state();
		if ( ! $s || ! is_string( $token ) || ! preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
			return false;
		}
		return hash_equals( (string) $s['hash'], hash( 'sha256', $token ) );
	}

	/**
	 * Site-wide rate limit (per minute). True when allowed.
	 *
	 * @return bool
	 */
	public static function allow() {
		$key = 'helix_rating_badge_rl_' . gmdate( 'YmdHi' );
		$n   = (int) get_transient( $key );
		if ( $n >= self::RATE_LIMIT ) {
			return false;
		}
		set_transient( $key, $n + 1, 2 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * SVG for the public endpoint (cached 15 minutes).
	 *
	 * @return string
	 */
	public static function cached_svg() {
		$svg = get_transient( 'helix_rating_badge_svg' );
		if ( is_string( $svg ) && '' !== $svg ) {
			return $svg;
		}
		$svg = self::svg( Rating::current() );
		set_transient( 'helix_rating_badge_svg', $svg, 15 * MINUTE_IN_SECONDS );
		return $svg;
	}

	/**
	 * Render the badge. Only the grade and score are shown; no site data.
	 *
	 * @param array $rating Rating::current().
	 * @return string
	 */
	public static function svg( array $rating ) {
		$grade = isset( $rating['grade'] ) && '' !== $rating['grade'] ? (string) $rating['grade'] : '';
		$score = isset( $rating['score'] ) && null !== $rating['score'] ? (int) $rating['score'] : null;
		$value = '' === $grade ? __( 'not rated', 'helix' ) : $grade . ' · ' . $score;
		$fills = array(
			'A+' => '#1F7A4D',
			'A'  => '#1F7A4D',
			'B'  => '#0E7C86',
			'C'  => '#8A6100',
			'D'  => '#A4501C',
			'F'  => '#B42318',
		);
		$fill  = isset( $fills[ $grade ] ) ? $fills[ $grade ] : '#5B6470';
		$label = 'Helix';
		$lw    = 44;
		$vw    = max( 52, 12 + (int) ceil( strlen( $value ) * 6.6 ) );
		$w     = $lw + $vw;
		$title = '' === $grade
			? __( 'Helix site grade: not rated yet', 'helix' )
			/* translators: 1: grade, 2: score */
			: sprintf( __( 'Helix site grade %1$s, score %2$d of 100', 'helix' ), $grade, $score );
		$svg  = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="20" viewBox="0 0 ' . $w . ' 20" role="img" aria-label="' . esc_attr( $title ) . '">';
		$svg .= '<title>' . esc_html( $title ) . '</title>';
		$svg .= '<clipPath id="r"><rect width="' . $w . '" height="20" rx="4"/></clipPath>';
		$svg .= '<g clip-path="url(#r)"><rect width="' . $lw . '" height="20" fill="#2B3036"/><rect x="' . $lw . '" width="' . $vw . '" height="20" fill="' . $fill . '"/></g>';
		$svg .= '<g fill="#fff" font-family="-apple-system,BlinkMacSystemFont,Segoe UI,Helvetica,Arial,sans-serif" font-size="11" text-anchor="middle">';
		$svg .= '<text x="' . ( $lw / 2 ) . '" y="14">' . esc_html( $label ) . '</text>';
		$svg .= '<text x="' . ( $lw + $vw / 2 ) . '" y="14" font-weight="600">' . esc_html( $value ) . '</text>';
		$svg .= '</g></svg>';
		return $svg;
	}
}
