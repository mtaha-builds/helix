<?php
/**
 * REST: manual tools (test email).
 *
 * @package Helix
 */

namespace Helix\Rest;

use Helix\Security\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * POST /tools/test-email — sends one short plain-text test email to an address the administrator
 * typed. Never called automatically.
 */
class ToolsController extends RestController {

	/**
	 * Test emails allowed per user per window.
	 */
	const RATE_MAX = 5;

	/**
	 * Rate-limit window in seconds.
	 */
	const RATE_WINDOW = HOUR_IN_SECONDS;

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/tools/test-email',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send_test_email' ),
					'permission_callback' => array( $this, 'permission_with_nonce' ),
					'args'                => array(
						'to' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
							'description'       => __( 'Destination address typed by the administrator.', 'helix' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Capability plus an explicit wp_rest nonce (also for non-cookie authentication).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function permission_with_nonce( $request ) {
		$allowed = $this->permission();
		if ( true !== $allowed ) {
			return $allowed;
		}
		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( '' === $nonce ) {
			$nonce = (string) $request->get_param( '_wpnonce' );
		}
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_Error(
				'rest_invalid_nonce',
				__( 'Your session expired. Reload the page and try again.', 'helix' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/**
	 * Rate-limit bucket key of a user.
	 *
	 * @param int $user_id User id.
	 * @return string
	 */
	private static function rate_key( $user_id ) {
		return 'helix_testmail_u' . (int) $user_id;
	}

	/**
	 * Timestamps of recent sends by a user (inside the window).
	 *
	 * @param int $user_id User id.
	 * @return int[]
	 */
	private static function recent_sends( $user_id ) {
		$bucket = get_transient( self::rate_key( $user_id ) );
		$now    = time();
		$out    = array();
		foreach ( (array) $bucket as $ts ) {
			if ( (int) $ts > $now - self::RATE_WINDOW ) {
				$out[] = (int) $ts;
			}
		}
		return $out;
	}

	/**
	 * Send the test email.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function send_test_email( $request ) {
		$to = trim( (string) $request->get_param( 'to' ) );
		if ( '' === $to || strlen( $to ) > 254 || ! is_email( $to ) ) {
			return new \WP_Error(
				'helix_invalid_email',
				__( 'Enter one valid email address.', 'helix' ),
				array( 'status' => 400 )
			);
		}

		$user_id = get_current_user_id();
		$recent  = self::recent_sends( $user_id );
		if ( count( $recent ) >= self::RATE_MAX ) {
			$retry = max( 1, min( $recent ) + self::RATE_WINDOW - time() );
			return new \WP_Error(
				'helix_rate_limited',
				/* translators: %d: number of minutes */
				sprintf( __( 'Test email limit reached (5 per hour). Try again in %d minutes.', 'helix' ), (int) ceil( $retry / MINUTE_IN_SECONDS ) ),
				array(
					'status'      => 429,
					'retry_after' => $retry,
				)
			);
		}
		$recent[] = time();
		set_transient( self::rate_key( $user_id ), $recent, self::RATE_WINDOW );

		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name */
		$subject = sprintf( __( '[%s] Helix test email', 'helix' ), $site );
		$body    = sprintf(
			/* translators: 1: site URL, 2: date and time (UTC) */
			__( "This is a test email sent by the Helix plugin from %1\$s at %2\$s UTC.\n\nAn administrator requested it to check that the site can send email. No action is needed.", 'helix' ),
			home_url( '/' ),
			gmdate( 'Y-m-d H:i:s' )
		);

		$error    = '';
		$listener = static function ( $wp_error ) use ( &$error ) {
			if ( is_wp_error( $wp_error ) ) {
				$error = (string) $wp_error->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $listener );
		try {
			$sent = (bool) wp_mail( $to, $subject, $body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
		} catch ( \Throwable $e ) {
			$sent  = false;
			$error = $e->getMessage();
		}
		remove_action( 'wp_mail_failed', $listener );

		if ( ! $sent && '' === $error ) {
			$error = __( 'wp_mail() returned false without an error message (a plugin may have blocked the message).', 'helix' );
		}

		return $this->respond(
			array(
				'sent'      => $sent,
				'error'     => '' === $error ? '' : Redactor::redact_string( $error ),
				'to'        => Redactor::mask_email( $to ),
				'remaining' => max( 0, self::RATE_MAX - count( $recent ) ),
			)
		);
	}
}
