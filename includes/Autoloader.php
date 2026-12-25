<?php
/**
 * PSR-4 autoloader for the Helix namespace.
 *
 * @package Helix
 */

namespace Helix;

defined( 'ABSPATH' ) || exit;

/**
 * Maps Helix\Foo\Bar to includes/Foo/Bar.php.
 */
final class Autoloader {

	/**
	 * Namespace prefix.
	 */
	const PREFIX = 'Helix\\';

	/**
	 * Whether the loader is registered.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Register the autoloader once.
	 *
	 * @return void
	 */
	public static function register() {
		if ( self::$registered ) {
			return;
		}
		spl_autoload_register( array( __CLASS__, 'load' ) );
		self::$registered = true;
	}

	/**
	 * Load a class file.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public static function load( $class_name ) {
		$class = ltrim( (string) $class_name, '\\' );
		if ( 0 !== strpos( $class, self::PREFIX ) ) {
			return;
		}
		$relative = substr( $class, strlen( self::PREFIX ) );
		if ( '' === $relative || preg_match( '/[^A-Za-z0-9_\\\\]/', $relative ) ) {
			return;
		}
		$file = __DIR__ . '/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
