<?php
/**
 * Accessibility fixes and the built-in writing helper.
 *
 * @package Helix
 */

namespace Helix\Features\A11yFixes;

use Helix\Core\Jobs;
use Helix\Features\BaseFeature;

defined( 'ABSPATH' ) || exit;

/**
 * Switchable front-end accessibility fixes (all off by default, previewable, reversible), a reviewed
 * alt text editor, a markup report and rule-based writing suggestions. No overlay toolbar, no AI service.
 */
class Feature extends BaseFeature {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'a11y-fix';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Accessibility fixes', 'helix' );
	}

	/**
	 * Tier.
	 *
	 * @return string
	 */
	public function tier() {
		return 'early-access';
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Small, switchable accessibility fixes you preview first, an alt text editor you approve, and built-in writing suggestions. No overlay, no AI service.', 'helix' );
	}

	/**
	 * Settings defaults: every front-end fix is off.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		$defaults = array();
		foreach ( Fixes::IDS as $id ) {
			$defaults[ Fixes::key( $id ) ] = false;
		}
		return $defaults;
	}

	/**
	 * Tables.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array(
			"CREATE TABLE {prefix}a11yfix_images (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  img_hash char(32) NOT NULL DEFAULT '',
  source varchar(10) NOT NULL DEFAULT 'media',
  attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  src text NOT NULL,
  file varchar(255) NOT NULL DEFAULT '',
  status varchar(12) NOT NULL DEFAULT 'missing',
  context longtext NULL,
  alt_value text NULL,
  seen_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY img_hash (img_hash),
  KEY status_source (status,source),
  KEY post_id (post_id),
  KEY seen_at (seen_at)
) {charset};",
			"CREATE TABLE {prefix}a11yfix_markup (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  kind varchar(16) NOT NULL DEFAULT '',
  detail varchar(190) NOT NULL DEFAULT '',
  count int(10) unsigned NOT NULL DEFAULT 0,
  seen_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY post_kind (post_id,kind),
  KEY seen_at (seen_at)
) {charset};",
			"CREATE TABLE {prefix}a11yfix_log (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  action varchar(20) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  image_id bigint(20) unsigned NOT NULL DEFAULT 0,
  field varchar(64) NOT NULL DEFAULT '',
  old_value longtext NULL,
  new_value longtext NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  undone_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY object_id (object_id),
  KEY created_at (created_at)
) {charset};",
		);
	}

	/**
	 * Hooks. Public pages only get the runtime when a fix is on (or a signed admin preview is open).
	 *
	 * @return void
	 */
	public function register(): void {
		Jobs::register( Scanner::JOB, array( Scanner::class, 'handle' ) );
		add_action( 'rest_api_init', array( new RestController( $this ), 'register_routes' ) );
		if ( ! is_admin() && ! Fixes::killed() ) {
			add_action(
				'wp_enqueue_scripts',
				function () {
					Fixes::enqueue( $this->settings() );
				},
				20
			);
			// A signed preview must never be stored by a page cache (headers go out before wp_head).
			add_action(
				'template_redirect',
				static function () {
					if ( isset( $_GET[ Fixes::PREVIEW_ARG ] ) && null !== Fixes::preview_request() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
						nocache_headers();
					}
				}
			);
		}
	}

	/**
	 * Modules (stored results only).
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new Module() );
	}

	/**
	 * Knowledge.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		return Knowledge::entries();
	}
}
