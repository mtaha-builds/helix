<?php
/**
 * Formats and posts messages to Slack, Teams, Discord or a signed JSON webhook.
 *
 * @package Helix
 */

namespace Helix\Features\Agency;

defined( 'ABSPATH' ) || exit;

/**
 * SSRF-safe sender: http/https only, wp_safe_remote_post() (rejects private and loopback
 * addresses unless they are this site's own host), no redirects.
 */
final class Sender {

	/**
	 * Channel types.
	 */
	const TYPES = array( 'slack', 'teams', 'discord', 'webhook' );

	/**
	 * Severity colours (desaturated).
	 */
	const COLORS = array(
		'critical' => '#b4232c',
		'high'     => '#c2571a',
		'medium'   => '#a67c00',
		'low'      => '#3f6fb5',
		'info'     => '#5c5f66',
	);

	/**
	 * Validate a destination URL for a channel type.
	 *
	 * @param string $type Type.
	 * @param string $url  URL.
	 * @return true|\WP_Error
	 */
	public static function validate_url( $type, $url ) {
		$url    = trim( (string) $url );
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $url || ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return new \WP_Error( 'helix_agency_url', __( 'Enter a full http:// or https:// URL.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( strlen( $url ) > 1000 ) {
			return new \WP_Error( 'helix_agency_url', __( 'That URL is too long.', 'helix' ), array( 'status' => 400 ) );
		}
		$own = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( $host !== $own ) {
			if ( 'https' !== $scheme ) {
				return new \WP_Error( 'helix_agency_url', __( 'External webhooks must use https://.', 'helix' ), array( 'status' => 400 ) );
			}
			if ( ! wp_http_validate_url( $url ) ) {
				return new \WP_Error( 'helix_agency_url_blocked', __( 'This address points to a private or reserved network and is blocked.', 'helix' ), array( 'status' => 400 ) );
			}
		}
		$expect = array(
			'slack'   => '/(^|\.)slack\.com$/',
			'discord' => '/(^|\.)(discord|discordapp)\.com$/',
			'teams'   => '/(^|\.)(office\.com|office365\.com|microsoft\.com|logic\.azure\.com|powerplatform\.com)$/',
		);
		if ( isset( $expect[ $type ] ) && $host !== $own && ! preg_match( $expect[ $type ], $host ) ) {
			return new \WP_Error( 'helix_agency_url_host', __( 'This does not look like a webhook URL for the chosen service. Use the generic webhook type for other receivers.', 'helix' ), array( 'status' => 400 ) );
		}
		return true;
	}

	/**
	 * Build the request body for a channel type.
	 *
	 * @param string $type    Type.
	 * @param array  $message title, severity, type, text, link, data, id, created_at.
	 * @return array
	 */
	public static function payload( $type, array $message ) {
		$brand = WhiteLabel::brand();
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$sev   = isset( self::COLORS[ $message['severity'] ] ) ? $message['severity'] : 'info';
		$label = ReportData::sev( $sev );
		$title = (string) $message['title'];
		$text  = isset( $message['text'] ) ? (string) $message['text'] : '';
		$link  = isset( $message['link'] ) ? (string) $message['link'] : '';
		switch ( $type ) {
			case 'slack':
				$body = "*{$label}* · " . self::slack_escape( $title ) . "\n" . self::slack_escape( $site ) . ' · `' . $message['type'] . '`';
				if ( '' !== $text ) {
					$body .= "\n" . self::slack_escape( $text );
				}
				if ( '' !== $link ) {
					$body .= "\n<" . esc_url_raw( $link ) . '|' . esc_html__( 'Open', 'helix' ) . '>';
				}
				return array(
					'text'   => $label . ': ' . $title . ' (' . $site . ')',
					'blocks' => array(
						array(
							'type' => 'section',
							'text' => array(
								'type' => 'mrkdwn',
								'text' => $body,
							),
						),
					),
				);
			case 'discord':
				$embed = array(
					'title'       => wp_html_excerpt( $title, 250, '…' ),
					'description' => wp_html_excerpt( $site . ' · ' . $message['type'] . ( '' !== $text ? "\n" . $text : '' ), 2000, '…' ),
					'color'       => hexdec( ltrim( self::COLORS[ $sev ], '#' ) ),
					'timestamp'   => gmdate( 'c', strtotime( $message['created_at'] . ' UTC' ) ),
					'footer'      => array( 'text' => $label ),
				);
				if ( '' !== $link ) {
					$embed['url'] = esc_url_raw( $link );
				}
				return array(
					'username'         => wp_html_excerpt( $brand['name'], 80, '' ),
					'allowed_mentions' => array( 'parse' => array() ),
					'embeds'           => array( $embed ),
				);
			case 'teams':
				// Adaptive Card message: accepted by Teams Workflows webhooks and incoming webhooks.
				$card = array(
					'type'    => 'AdaptiveCard',
					'$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
					'version' => '1.4',
					'body'    => array(
						array(
							'type'   => 'TextBlock',
							'text'   => $label,
							'size'   => 'Small',
							'weight' => 'Bolder',
							'color'  => in_array( $sev, array( 'critical', 'high' ), true ) ? 'Attention' : ( 'medium' === $sev ? 'Warning' : 'Default' ),
						),
						array(
							'type'   => 'TextBlock',
							'text'   => wp_html_excerpt( $title, 250, '…' ),
							'size'   => 'Medium',
							'weight' => 'Bolder',
							'wrap'   => true,
						),
						array(
							'type'     => 'TextBlock',
							'text'     => wp_html_excerpt( $site . ' · ' . $message['type'] . ( '' !== $text ? "\n\n" . $text : '' ), 2000, '…' ),
							'isSubtle' => true,
							'wrap'     => true,
						),
					),
				);
				if ( '' !== $link ) {
					$card['actions'] = array(
						array(
							'type'  => 'Action.OpenUrl',
							'title' => __( 'Open', 'helix' ),
							'url'   => esc_url_raw( $link ),
						),
					);
				}
				return array(
					'type'        => 'message',
					'summary'     => wp_html_excerpt( $label . ': ' . $title, 250, '…' ),
					'attachments' => array(
						array(
							'contentType' => 'application/vnd.microsoft.card.adaptive',
							'contentUrl'  => null,
							'content'     => $card,
						),
					),
				);
			default:
				return array(
					'event'   => array(
						'id'         => isset( $message['id'] ) ? (int) $message['id'] : 0,
						'type'       => (string) $message['type'],
						'severity'   => $sev,
						'title'      => $title,
						'text'       => $text,
						'link'       => $link,
						'data'       => isset( $message['data'] ) && is_array( $message['data'] ) ? $message['data'] : array(),
						'created_at' => gmdate( 'c', strtotime( $message['created_at'] . ' UTC' ) ),
					),
					'site'    => array(
						'name' => $site,
						'url'  => home_url( '/' ),
					),
					'sent_at' => gmdate( 'c' ),
				);
		}
	}

	/**
	 * Escape Slack mrkdwn control characters.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	private static function slack_escape( $s ) {
		return str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), (string) $s );
	}

	/**
	 * Post a payload.
	 *
	 * @param array $channel  Raw channel row.
	 * @param array $payload  Body (array, JSON-encoded here).
	 * @param int   $delivery Delivery id (header).
	 * @return array ok, code, error, ms.
	 */
	public static function post( array $channel, array $payload, $delivery = 0 ) {
		$valid = self::validate_url( (string) $channel['type'], (string) $channel['url'] );
		if ( is_wp_error( $valid ) ) {
			return array(
				'ok'    => false,
				'code'  => 0,
				'error' => $valid->get_error_message(),
				'ms'    => 0,
			);
		}
		$body    = wp_json_encode( $payload );
		$headers = array(
			'Content-Type' => 'application/json; charset=utf-8',
			'User-Agent'   => 'Helix/' . ( defined( 'HELIX_VERSION' ) ? HELIX_VERSION : '2' ) . '; ' . home_url( '/' ),
		);
		if ( 'webhook' === $channel['type'] ) {
			$ts                           = (string) time();
			$headers['X-Helix-Event']     = isset( $payload['event']['type'] ) ? (string) $payload['event']['type'] : '';
			$headers['X-Helix-Delivery']  = (string) (int) $delivery;
			$headers['X-Helix-Timestamp'] = $ts;
			if ( '' !== (string) $channel['secret'] ) {
				$headers['X-Helix-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, (string) $channel['secret'] );
			}
		}
		$own  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( $channel['url'], PHP_URL_HOST ) );
		$args = array(
			'timeout'     => 8,
			'redirection' => 0,
			'headers'     => $headers,
			'body'        => $body,
			'blocking'    => true,
		);
		if ( $own ) {
			$args['sslverify'] = false;
		}
		$t0   = microtime( true );
		$resp = wp_safe_remote_post( (string) $channel['url'], $args );
		$ms   = (int) round( ( microtime( true ) - $t0 ) * 1000 );
		if ( is_wp_error( $resp ) ) {
			return array(
				'ok'    => false,
				'code'  => 0,
				'error' => substr( $resp->get_error_message(), 0, 250 ),
				'ms'    => $ms,
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		return array(
			'ok'    => $code >= 200 && $code < 300,
			'code'  => $code,
			'error' => $code >= 200 && $code < 300 ? '' : substr( sprintf( 'HTTP %d %s', $code, wp_strip_all_tags( wp_html_excerpt( (string) wp_remote_retrieve_body( $resp ), 160, '…' ) ) ), 0, 250 ),
			'ms'    => $ms,
		);
	}
}
