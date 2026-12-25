<?php
/**
 * Optional early loader (a tiny must-use plugin) so the firewall runs before other plugins.
 *
 * @package Helix
 */

namespace Helix\Features\Shield;

defined( 'ABSPATH' ) || exit;

/**
 * Installed only on an explicit click, never on WordPress.com, only where wp-content/mu-plugins
 * is writable. Removing it (button, or deleting the file) returns to the normal plugins_loaded run.
 * auto_prepend_file is never used.
 */
final class MuLoader {

	const FILE      = 'helix-shield-loader.php';
	const SIGNATURE = 'Helix Shield early loader';

	/**
	 * Path.
	 *
	 * @return string
	 */
	public static function path() {
		$dir = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
		return wp_normalize_path( $dir . '/' . self::FILE );
	}

	/**
	 * Status.
	 *
	 * @return array { installed, ours, can_install, reason, path, active }
	 */
	public static function status() {
		$path      = self::path();
		$installed = file_exists( $path );
		$ours      = $installed && false !== strpos( (string) file_get_contents( $path, false, null, 0, 600 ), self::SIGNATURE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$reason    = '';
		if ( Feature::is_wpcom_host() ) {
			$reason = 'wpcom';
		} elseif ( ! $installed ) {
			$dir = dirname( $path );
			if ( ! ( is_dir( $dir ) ? wp_is_writable( $dir ) : wp_is_writable( dirname( $dir ) ) ) ) {
				$reason = 'not_writable';
			}
		}
		return array(
			'installed'   => $installed,
			'ours'        => $ours,
			'can_install' => '' === $reason && ! $installed,
			'reason'      => $reason,
			'path'        => str_replace( wp_normalize_path( ABSPATH ), '', $path ),
			'active'      => defined( 'HELIX_SHIELD_EARLY' ),
		);
	}

	/**
	 * Loader source.
	 *
	 * @return string
	 */
	public static function source() {
		$plugin = wp_normalize_path( HELIX_DIR . 'helix.php' );
		$base   = plugin_basename( HELIX_FILE );
		return "<?php\n/**\n * Plugin Name: " . self::SIGNATURE . "\n * Description: Runs the Helix firewall before other plugins. Installed from Helix > Shield; delete this file to stop it.\n */\n\n"
			. "defined( 'ABSPATH' ) || exit;\n\n"
			. "if ( defined( 'HELIX_DISABLE_SHIELD' ) && HELIX_DISABLE_SHIELD ) {\n\treturn;\n}\n"
			. '$helix_shield_plugin = ' . var_export( $plugin, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			. '$helix_shield_active = (array) get_option( \'active_plugins\', array() );' . "\n"
			. 'if ( ! is_readable( $helix_shield_plugin ) || ! in_array( ' . var_export( $base, true ) . ', $helix_shield_active, true ) ) {' . "\n\treturn;\n}\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			. 'require_once dirname( $helix_shield_plugin ) . \'/includes/Autoloader.php\';' . "\n"
			. "\\Helix\\Autoloader::register();\n"
			. "if ( class_exists( '\\\\Helix\\\\Features\\\\Shield\\\\Firewall' ) ) {\n\t\\Helix\\Features\\Shield\\Firewall::early();\n}\n";
	}

	/**
	 * Install.
	 *
	 * @return true|\WP_Error
	 */
	public static function install() {
		$st = self::status();
		if ( 'wpcom' === $st['reason'] ) {
			return new \WP_Error( 'helix_wpcom', __( 'WordPress.com manages must-use plugins. The firewall runs from the plugin instead, which is the safe choice there.', 'helix' ), array( 'status' => 409 ) );
		}
		if ( $st['installed'] ) {
			return $st['ours'] ? true : new \WP_Error( 'helix_exists', __( 'A different file with the same name already exists in mu-plugins. Helix will not overwrite it.', 'helix' ), array( 'status' => 409 ) );
		}
		if ( ! $st['can_install'] ) {
			return new \WP_Error( 'helix_not_writable', __( 'The mu-plugins folder is not writable. Copy the loader code shown here into wp-content/mu-plugins/helix-shield-loader.php by hand, or keep the normal mode.', 'helix' ), array( 'status' => 409 ) );
		}
		$dir = dirname( self::path() );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'helix_not_writable', __( 'Could not create the mu-plugins folder.', 'helix' ), array( 'status' => 500 ) );
		}
		$ok = file_put_contents( self::path(), self::source(), LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return false === $ok ? new \WP_Error( 'helix_write_failed', __( 'Could not write the loader file.', 'helix' ), array( 'status' => 500 ) ) : true;
	}

	/**
	 * Remove (only our own file).
	 *
	 * @return true|\WP_Error
	 */
	public static function remove() {
		$st = self::status();
		if ( ! $st['installed'] ) {
			return true;
		}
		if ( ! $st['ours'] ) {
			return new \WP_Error( 'helix_not_ours', __( 'That file was not created by Helix, so it was left in place.', 'helix' ), array( 'status' => 409 ) );
		}
		return wp_delete_file( self::path() ) || ! file_exists( self::path() ) ? true : new \WP_Error( 'helix_delete_failed', __( 'Could not delete the loader file. Delete it by hand.', 'helix' ), array( 'status' => 500 ) );
	}
}
