<?php
/**
 * Records completed updates as Helix events so client reports can list them.
 *
 * @package Helix
 */

namespace Helix\Features\Agency;

use Helix\Core\Events;

defined( 'ABSPATH' ) || exit;

/**
 * Listens to upgrader_process_complete (fires only when an update actually runs).
 */
final class UpdateLog {

	/**
	 * Event type.
	 */
	const TYPE = 'agency.update_completed';

	/**
	 * Record an update.
	 *
	 * @param mixed $upgrader Upgrader.
	 * @param mixed $options  Hook extra: action, type, plugins|themes, ...
	 * @return void
	 */
	public static function on_upgrade( $upgrader, $options ) {
		if ( ! is_array( $options ) || ! isset( $options['action'], $options['type'] ) || 'update' !== $options['action'] ) {
			return;
		}
		$items = array();
		try {
			if ( 'plugin' === $options['type'] && ! empty( $options['plugins'] ) ) {
				if ( ! function_exists( 'get_plugin_data' ) ) {
					require_once ABSPATH . 'wp-admin/includes/plugin.php';
				}
				foreach ( array_slice( (array) $options['plugins'], 0, 50 ) as $file ) {
					$path    = WP_PLUGIN_DIR . '/' . $file;
					$data    = is_readable( $path ) ? get_plugin_data( $path, false, false ) : array();
					$items[] = array(
						'kind'    => 'plugin',
						'slug'    => sanitize_text_field( (string) $file ),
						'label'   => ! empty( $data['Name'] ) ? sanitize_text_field( $data['Name'] ) : sanitize_text_field( (string) $file ),
						'version' => ! empty( $data['Version'] ) ? sanitize_text_field( $data['Version'] ) : '',
					);
				}
			} elseif ( 'theme' === $options['type'] && ! empty( $options['themes'] ) ) {
				foreach ( array_slice( (array) $options['themes'], 0, 50 ) as $slug ) {
					$theme   = wp_get_theme( $slug );
					$items[] = array(
						'kind'    => 'theme',
						'slug'    => sanitize_key( (string) $slug ),
						'label'   => $theme->exists() ? sanitize_text_field( $theme->get( 'Name' ) ) : sanitize_key( (string) $slug ),
						'version' => $theme->exists() ? sanitize_text_field( $theme->get( 'Version' ) ) : '',
					);
				}
			} elseif ( 'core' === $options['type'] ) {
				$items[] = array(
					'kind'    => 'core',
					'slug'    => 'wordpress',
					'label'   => 'WordPress',
					'version' => sanitize_text_field( (string) get_bloginfo( 'version' ) ),
				);
			} elseif ( 'translation' === $options['type'] ) {
				$items[] = array(
					'kind'    => 'translation',
					'slug'    => 'translations',
					'label'   => __( 'Translations', 'helix' ),
					'version' => '',
				);
			}
		} catch ( \Throwable $e ) {
			return;
		}
		if ( ! $items ) {
			return;
		}
		/* translators: %d: number of components */
		$title = sprintf( _n( '%d component updated', '%d components updated', count( $items ), 'helix' ), count( $items ) );
		Events::emit( self::TYPE, 'info', $title, array( 'items' => $items ) );
	}

	/**
	 * Updates recorded in a window.
	 *
	 * @param string $start UTC start.
	 * @param string $end   UTC end.
	 * @return array [ { kind, label, version, at } ]
	 */
	public static function in_period( $start, $end ) {
		global $wpdb;
		$table = Events::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT type, data, created_at FROM {$table} WHERE ( type = %s OR type LIKE %s ) AND created_at >= %s AND created_at <= %s ORDER BY id DESC LIMIT 200", self::TYPE, $wpdb->esc_like( 'maintenance.update' ) . '%', $start, $end ), ARRAY_A );
		$out  = array();
		$kind = array(
			'plugin'      => __( 'Plugin', 'helix' ),
			'theme'       => __( 'Theme', 'helix' ),
			'core'        => __( 'Core', 'helix' ),
			'translation' => __( 'Translations', 'helix' ),
		);
		foreach ( (array) $rows as $row ) {
			$data  = json_decode( (string) $row['data'], true );
			$items = is_array( $data ) && isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array();
			foreach ( $items as $it ) {
				if ( ! is_array( $it ) ) {
					continue;
				}
				$k     = isset( $it['kind'] ) ? (string) $it['kind'] : '';
				$out[] = array(
					'kind'    => isset( $kind[ $k ] ) ? $kind[ $k ] : ucfirst( $k ),
					'label'   => isset( $it['label'] ) ? (string) $it['label'] : ( isset( $it['slug'] ) ? (string) $it['slug'] : '' ),
					'version' => isset( $it['version'] ) ? (string) $it['version'] : '',
					'at'      => (string) $row['created_at'],
				);
			}
		}
		return $out;
	}
}
