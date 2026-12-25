<?php
/**
 * Authenticated report downloads.
 *
 * @package Helix
 */

namespace Helix\Security;

use Helix\Reports\ReportManager;

defined( 'ABSPATH' ) || exit;

/**
 * Handles admin-post.php?action=helix_download&snapshot=ID&format=…&_wpnonce=…
 *
 * Reports are generated on the fly and streamed; no file is written to disk.
 */
final class SecureDownload {

	/**
	 * The admin-post action.
	 */
	const ACTION = 'helix_download';

	/**
	 * Headers of the last response (for tests and logging).
	 *
	 * @var array
	 */
	private static $last_headers = array();

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'deny' ) );
	}

	/**
	 * Nonce action for one snapshot + format.
	 *
	 * @param int    $snapshot_id Snapshot id.
	 * @param string $format      Format.
	 * @return string
	 */
	public static function nonce_action( $snapshot_id, $format ) {
		return 'helix_download_' . (int) $snapshot_id . '_' . sanitize_key( (string) $format );
	}

	/**
	 * Download URL for the current user.
	 *
	 * @param int    $snapshot_id Snapshot id.
	 * @param string $format      Format.
	 * @return string
	 */
	public static function url( $snapshot_id, $format ) {
		$format = sanitize_key( (string) $format );
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'snapshot' => (int) $snapshot_id,
				'format'   => $format,
				'_wpnonce' => wp_create_nonce( self::nonce_action( $snapshot_id, $format ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Logged-out requests.
	 *
	 * @return void
	 */
	public static function deny() {
		self::fail( __( 'You must be logged in to download Helix reports.', 'helix' ), 403 );
	}

	/**
	 * Handle the admin-post download request.
	 *
	 * @return void
	 */
	public static function handle() {
		if ( ! Capabilities::can() ) {
			self::fail( __( 'Sorry, you are not allowed to download Helix reports.', 'helix' ), 403 );
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below.
		$snapshot_id = isset( $_GET['snapshot'] ) ? absint( wp_unslash( $_GET['snapshot'] ) ) : 0;
		$format      = isset( $_GET['format'] ) ? sanitize_key( wp_unslash( $_GET['format'] ) ) : '';
		$nonce       = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		// phpcs:enable

		if ( ! $snapshot_id || '' === $nonce || ! wp_verify_nonce( $nonce, self::nonce_action( $snapshot_id, $format ) ) ) {
			self::fail( __( 'This download link has expired or is invalid. Create the report again from Reports & Exports.', 'helix' ), 403 );
			return;
		}
		if ( ! ReportManager::is_format( $format ) ) {
			self::fail( __( 'Unsupported report format.', 'helix' ), 400 );
			return;
		}
		$file = ReportManager::render( $snapshot_id, $format );
		if ( is_wp_error( $file ) ) {
			$data = $file->get_error_data();
			self::fail( $file->get_error_message(), is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 400 );
			return;
		}

		/**
		 * Fires before a report is streamed to an authorised user.
		 *
		 * @param int    $snapshot_id Snapshot id.
		 * @param string $format      Format.
		 * @param int    $user_id     User id.
		 */
		do_action( 'helix_report_downloaded', $snapshot_id, $format, get_current_user_id() );

		self::send( $file );
	}

	/**
	 * Stream a rendered file and end the request.
	 *
	 * @param array $file  { body, mime, filename }.
	 * @param array $extra Extra headers.
	 * @return void
	 */
	public static function send( array $file, array $extra = array() ) {
		/**
		 * Whether to discard open output buffers before streaming (default true).
		 *
		 * @param bool $clean Clean.
		 */
		if ( apply_filters( 'helix_download_clean_buffers', true ) ) {
			while ( ob_get_level() > 0 ) {
				ob_end_clean();
			}
		}

		$filename = sanitize_file_name( (string) $file['filename'] );
		$headers  = array_merge(
			function_exists( 'wp_get_nocache_headers' ) ? wp_get_nocache_headers() : array( 'Cache-Control' => 'no-cache, must-revalidate, max-age=0' ),
			array(
				'Cache-Control'           => 'no-store, no-cache, must-revalidate, max-age=0, private',
				'Pragma'                  => 'no-cache',
				'Content-Type'            => (string) $file['mime'],
				'Content-Disposition'     => 'attachment; filename="' . $filename . '"',
				'Content-Length'          => (string) strlen( (string) $file['body'] ),
				'X-Content-Type-Options'  => 'nosniff',
				'X-Robots-Tag'            => 'noindex, nofollow',
				'Referrer-Policy'         => 'no-referrer',
				'Content-Security-Policy' => "default-src 'none'; sandbox",
				'X-Frame-Options'         => 'DENY',
			),
			$extra
		);
		unset( $headers['Last-Modified'] );
		self::$last_headers = $headers;

		if ( ! headers_sent() ) {
			if ( function_exists( 'header_remove' ) ) {
				header_remove( 'Last-Modified' );
			}
			status_header( 200 );
			foreach ( $headers as $name => $value ) {
				header( $name . ': ' . str_replace( array( "\r", "\n" ), '', (string) $value ) );
			}
		}

		echo $file['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary/plain file body with nosniff and attachment disposition.

		/**
		 * Whether to end the request after streaming (tests return false).
		 *
		 * @param bool $exit Exit.
		 */
		if ( apply_filters( 'helix_download_exit', true ) ) {
			exit;
		}
	}

	/**
	 * Headers of the last streamed response.
	 *
	 * @return array
	 */
	public static function last_headers() {
		return self::$last_headers;
	}

	/**
	 * End with an error page.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return void
	 */
	public static function fail( $message, $status ) {
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow' );
			header( 'X-Content-Type-Options: nosniff' );
		}
		wp_die(
			esc_html( $message ),
			esc_html__( 'Helix download', 'helix' ),
			array(
				'response'  => (int) $status,
				'back_link' => (bool) is_user_logged_in(),
			)
		);
	}
}
