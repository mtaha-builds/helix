<?php
/**
 * Authenticated, streamed downloads of backup files.
 *
 * @package Helix
 */

namespace Helix\Features\Backups;

defined( 'ABSPATH' ) || exit;

/**
 * admin-post.php?action=helix_backups_download&archive=<uid>&file=<name>&_wpnonce=…
 * Requires helix_manage and a per-file nonce. The storage folder is never linked publicly.
 */
final class Download {

	const ACTION = 'helix_backups_download';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( __CLASS__, 'deny' ) );
	}

	/**
	 * Nonce action.
	 *
	 * @param string $uid  Uid.
	 * @param string $name File.
	 * @return string
	 */
	private static function nonce_action( $uid, $name ) {
		return 'helix_backups_dl_' . $uid . '_' . $name;
	}

	/**
	 * URL for the current user.
	 *
	 * @param string $uid  Uid.
	 * @param string $name File.
	 * @return string
	 */
	public static function url( $uid, $name ) {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'archive'  => rawurlencode( $uid ),
				'file'     => rawurlencode( $name ),
				'_wpnonce' => wp_create_nonce( self::nonce_action( $uid, $name ) ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Logged out.
	 *
	 * @return void
	 */
	public static function deny() {
		wp_die( esc_html__( 'You must be logged in to download Helix backups.', 'helix' ), '', array( 'response' => 403 ) );
	}

	/**
	 * Stream the file.
	 *
	 * @return void
	 */
	public static function handle() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below.
		$uid  = isset( $_GET['archive'] ) ? preg_replace( '/[^a-z0-9]/', '', strtolower( sanitize_text_field( wp_unslash( $_GET['archive'] ) ) ) ) : '';
		$name = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
		// phpcs:enable
		if ( ! current_user_can( 'helix_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to download Helix backups.', 'helix' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::nonce_action( $uid, $name ) );
		$archive = Archives::by_uid( $uid );
		$path    = $archive ? Storage::file( $uid, $name ) : '';
		if ( '' === $path || ! is_file( $path ) ) {
			wp_die( esc_html__( 'This backup file is not on this server any more. If it was uploaded to a destination, download it from there.', 'helix' ), '', array( 'response' => 404 ) );
		}
		$host     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$filename = sanitize_file_name( $host . '-' . Archives::number( $archive['id'] ) . '-' . $name );
		\Helix\Core\Events::emit( 'backups.downloaded', 'medium', sprintf( /* translators: 1: file, 2: number */ __( 'Backup file %1$s of %2$s downloaded', 'helix' ), $name, Archives::number( $archive['id'] ) ), array() );
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: ' . ( 'manifest.json' === $name ? 'application/json' : 'application/octet-stream' ) );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: no-store, private' );
		header( 'X-Robots-Tag: noindex' );
		$fh = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( $fh ) {
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			while ( ! feof( $fh ) ) {
				echo fread( $fh, 1048576 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- binary file stream.
				flush();
			}
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		exit;
	}
}
