<?php
/**
 * Content intelligence: placeholders, near-duplicates, freshness, readability, thin content,
 * missing images/alt text and an on-site estimate of machine-written prose.
 *
 * @package Helix
 */

namespace Helix\Features\ContentIntel;

use Helix\Core\Jobs;
use Helix\Features\BaseFeature;
use Helix\Features\FeatureRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Feature entry point. Zero cost on public pages: only REST, cron and post-save hooks.
 */
class Feature extends BaseFeature {

	/**
	 * Cron hook: re-analyse one post after it was edited.
	 */
	const POST_HOOK = 'helix_content_intel_post';

	/**
	 * Cron hook: scheduled full scan.
	 */
	const WEEKLY_HOOK = 'helix_content_intel_weekly';

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id() {
		return 'content-intel';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function title() {
		return __( 'Content', 'helix' );
	}

	/**
	 * Tier.
	 *
	 * @return string
	 */
	public function tier() {
		return 'core';
	}

	/**
	 * Description.
	 *
	 * @return string
	 */
	public function description() {
		return __( 'Finds placeholder text, near-duplicates, stale and thin pages, readability problems and missing alt text across published content.', 'helix' );
	}

	/**
	 * Settings defaults.
	 *
	 * @return array
	 */
	public function settings_defaults(): array {
		return self::defaults();
	}

	/**
	 * Static defaults (also used by the scanner).
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'post_types'      => array(),
			'thin_words_post' => 300,
			'thin_words_page' => 100,
			'readability_min' => 30,
			'stale_months'    => 18,
			'featured_types'  => array( 'post' ),
			'auto_scan'       => 'off',
		);
	}

	/**
	 * Current settings without needing an instance.
	 *
	 * @return array
	 */
	public static function current_settings() {
		$f = FeatureRegistry::get( 'content-intel' );
		$s = $f instanceof BaseFeature ? $f->settings() : array();
		$s = array_merge( self::defaults(), is_array( $s ) ? $s : array() );
		foreach ( array( 'thin_words_post', 'thin_words_page', 'readability_min', 'stale_months' ) as $k ) {
			$s[ $k ] = max( 0, min( 5000, (int) $s[ $k ] ) );
		}
		$s['stale_months']   = max( 1, $s['stale_months'] );
		$s['auto_scan']      = 'weekly' === $s['auto_scan'] ? 'weekly' : 'off';
		$s['post_types']     = array_values( array_filter( array_map( 'sanitize_key', (array) $s['post_types'] ) ) );
		$s['featured_types'] = array_values( array_filter( array_map( 'sanitize_key', (array) $s['featured_types'] ) ) );
		return $s;
	}

	/**
	 * Schema.
	 *
	 * @return string[]
	 */
	public function schema(): array {
		return array( Repository::schema() );
	}

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		Jobs::register( Scanner::JOB, array( Scanner::class, 'handle' ) );
		add_action( 'rest_api_init', array( new RestController(), 'register_routes' ) );
		add_action( self::POST_HOOK, array( __CLASS__, 'reanalyse' ) );
		add_action( self::WEEKLY_HOOK, array( __CLASS__, 'scheduled_scan' ) );
		add_action( 'save_post', array( __CLASS__, 'on_save' ), 20, 2 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		add_action( 'deleted_post', array( __CLASS__, 'on_delete' ) );
		add_action( 'helix_feature_settings_updated', array( __CLASS__, 'on_settings' ), 10, 2 );
		add_filter( 'helix_pillar_metrics', array( Integrations::class, 'pillar_metrics' ) );
		add_filter( 'helix_report_sections', array( Integrations::class, 'report_sections' ), 10, 2 );
	}

	/**
	 * Modules joining the main scan.
	 *
	 * @return array
	 */
	public function modules(): array {
		return array( new Module() );
	}

	/**
	 * Knowledge entries.
	 *
	 * @return array
	 */
	public function knowledge(): array {
		return Knowledge::entries();
	}

	/**
	 * Whether a first scan has run (incremental hooks are idle until then).
	 *
	 * @return bool
	 */
	private static function has_scanned() {
		return (bool) get_option( Scanner::LAST_OPTION );
	}

	/**
	 * Queue a re-analysis after an edit (deferred to cron, so saving stays fast).
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 * @return void
	 */
	public static function on_save( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return;
		}
		if ( ! self::has_scanned() || ! in_array( $post->post_type, Scanner::post_types( self::current_settings() ), true ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::POST_HOOK, array( (int) $post_id ) ) ) {
			wp_schedule_single_event( time() + 60, self::POST_HOOK, array( (int) $post_id ) );
		}
	}

	/**
	 * Drop results when a post leaves "publish".
	 *
	 * @param string   $new  New status.
	 * @param string   $old  Old status.
	 * @param \WP_Post $post Post.
	 * @return void
	 */
	public static function on_status( $new, $old, $post ) {
		if ( 'publish' === $old && 'publish' !== $new && $post instanceof \WP_Post && self::has_scanned() ) {
			Repository::delete( (int) $post->ID );
		}
	}

	/**
	 * Drop results of a deleted post.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function on_delete( $post_id ) {
		if ( self::has_scanned() ) {
			Repository::delete( (int) $post_id );
		}
	}

	/**
	 * Cron: re-analyse one post.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function reanalyse( $post_id ) {
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && 'publish' === $post->post_status && Repository::exists() ) {
			Repository::save( Analyzer::analyse( $post, self::current_settings() ) );
		}
	}

	/**
	 * Cron: weekly full scan.
	 *
	 * @return void
	 */
	public static function scheduled_scan() {
		if ( 'weekly' === self::current_settings()['auto_scan'] ) {
			Jobs::start( Scanner::JOB, array( 'trigger' => 'schedule' ) );
		} else {
			wp_clear_scheduled_hook( self::WEEKLY_HOOK );
		}
	}

	/**
	 * Keep the weekly schedule in sync with the setting.
	 *
	 * @param string $id       Feature id.
	 * @param array  $settings New settings.
	 * @return void
	 */
	public static function on_settings( $id, $settings ) {
		if ( 'content-intel' !== $id ) {
			return;
		}
		$weekly = is_array( $settings ) && isset( $settings['auto_scan'] ) && 'weekly' === $settings['auto_scan'] && ! empty( $settings['enabled'] );
		if ( $weekly && ! wp_next_scheduled( self::WEEKLY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::WEEKLY_HOOK );
		} elseif ( ! $weekly ) {
			wp_clear_scheduled_hook( self::WEEKLY_HOOK );
		}
	}
}
