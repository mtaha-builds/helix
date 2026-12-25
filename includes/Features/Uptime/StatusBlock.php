<?php
/**
 * Public-safe status summary: block "helix/uptime-status" and shortcode [helix_status].
 *
 * @package Helix
 */

namespace Helix\Features\Uptime;

defined( 'ABSPATH' ) || exit;

/**
 * Off by default. When on, it shows only monitors marked "Show on status summary", by their
 * public label (never the address), with status and uptime. Server-rendered, no JavaScript on
 * the front end, cached for 2 minutes, about 1 KB of inline CSS.
 */
final class StatusBlock {

	/**
	 * Cache transient.
	 */
	const CACHE = 'helix_uptime_status_html';

	/**
	 * Feature.
	 *
	 * @var Feature
	 */
	private static $feature;

	/**
	 * Hooks.
	 *
	 * @param Feature $feature Feature.
	 * @return void
	 */
	public static function register( Feature $feature ) {
		self::$feature = $feature;
		add_shortcode( 'helix_status', array( __CLASS__, 'shortcode' ) );
		add_action( 'init', array( __CLASS__, 'block' ) );
	}

	/**
	 * Register the dynamic block (only while the setting is on).
	 *
	 * @return void
	 */
	public static function block() {
		if ( ! function_exists( 'register_block_type' ) || ! self::$feature || ! self::$feature->setting( 'status_block', false ) ) {
			return;
		}
		$rel = 'includes/Features/Uptime/assets/status-block.js';
		wp_register_script(
			'helix-uptime-status-block',
			HELIX_URL . $rel,
			array( 'wp-blocks', 'wp-element', 'wp-i18n', 'wp-block-editor', 'wp-components' ),
			file_exists( HELIX_DIR . $rel ) ? (string) filemtime( HELIX_DIR . $rel ) : HELIX_VERSION,
			true
		);
		register_block_type(
			'helix/uptime-status',
			array(
				'api_version'     => 2,
				'editor_script'   => 'helix-uptime-status-block',
				'render_callback' => array( __CLASS__, 'render_block' ),
				'attributes'      => array(
					'title'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'showBars' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
				'supports'        => array(
					'html'  => false,
					'align' => array( 'wide' ),
				),
			)
		);
	}

	/**
	 * Block render.
	 *
	 * @param array $attrs Attributes.
	 * @return string
	 */
	public static function render_block( $attrs ) {
		$attrs = is_array( $attrs ) ? $attrs : array();
		return self::render(
			isset( $attrs['title'] ) ? (string) $attrs['title'] : '',
			! isset( $attrs['showBars'] ) || (bool) $attrs['showBars']
		);
	}

	/**
	 * Shortcode.
	 *
	 * @param array $atts Atts.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'title' => '',
				'bars'  => 'yes',
			),
			$atts,
			'helix_status'
		);
		return self::render( (string) $atts['title'], 'no' !== strtolower( (string) $atts['bars'] ) );
	}

	/**
	 * Data for the summary (also used by the admin preview).
	 *
	 * @return array overall (up|down|partial|none), items [ label, status, uptime_90d, days[] ]
	 */
	public static function data() {
		$items = array();
		$down  = 0;
		foreach ( Repo::ready() ? Repo::monitors( array( 'public' => true ) ) : array() as $m ) {
			if ( ! (int) $m['enabled'] ) {
				continue;
			}
			if ( 'hub' === $m['source'] && self::$feature && ! self::$feature->setting( 'hub_monitoring', false ) ) {
				// Hub mode is off, so this status would be stale: leave it out of the public summary.
				continue;
			}
			$u    = Repo::uptime_windows( $m );
			$days = array();
			if ( 'robot' !== $m['source'] ) {
				foreach ( Repo::series( (int) $m['id'], '30d' ) as $p ) {
					$days[] = $p['checks'] > 0 ? round( 100 * $p['up'] / $p['checks'], 2 ) : null;
				}
			}
			if ( 'down' === $m['status'] ) {
				++$down;
			}
			$items[] = array(
				'label'  => '' !== (string) $m['public_label'] ? (string) $m['public_label'] : __( 'Website', 'helix' ),
				'status' => 'down' === $m['status'] ? 'down' : ( 'up' === $m['status'] ? 'up' : 'unknown' ),
				'uptime' => $u['90d']['pct'],
				'days'   => $days,
			);
		}
		$overall = ! $items ? 'none' : ( 0 === $down ? 'up' : ( count( $items ) === $down ? 'down' : 'partial' ) );
		return array(
			'overall' => $overall,
			'items'   => $items,
		);
	}

	/**
	 * Render (cached).
	 *
	 * @param string $title Title.
	 * @param bool   $bars  Show 30-day bars.
	 * @return string
	 */
	public static function render( $title, $bars ) {
		if ( ! self::$feature || ! self::$feature->setting( 'status_block', false ) ) {
			return '';
		}
		$key    = self::CACHE . '_' . md5( $title . '|' . ( $bars ? 1 : 0 ) . '|' . get_locale() . '|' . (int) get_option( 'helix_uptime_status_ver', 1 ) );
		$cached = get_transient( $key );
		if ( is_string( $cached ) ) {
			self::styles();
			return $cached;
		}
		$d       = self::data();
		$labels  = array(
			'up'      => __( 'All systems operational', 'helix' ),
			'partial' => __( 'Some services are having problems', 'helix' ),
			'down'    => __( 'Service disruption', 'helix' ),
			'none'    => __( 'Status not available yet', 'helix' ),
		);
		$s_label = array(
			'up'      => __( 'Operational', 'helix' ),
			'down'    => __( 'Down', 'helix' ),
			'unknown' => __( 'Checking', 'helix' ),
		);
		ob_start();
		?>
		<section class="hlx-uptime-status is-<?php echo esc_attr( $d['overall'] ); ?>" aria-label="<?php esc_attr_e( 'Service status', 'helix' ); ?>">
			<?php if ( '' !== $title ) : ?>
				<h2 class="hlx-uptime-status__title"><?php echo esc_html( $title ); ?></h2>
			<?php endif; ?>
			<p class="hlx-uptime-status__overall"><span class="hlx-uptime-status__dot" aria-hidden="true"></span><?php echo esc_html( $labels[ $d['overall'] ] ); ?></p>
			<?php if ( $d['items'] ) : ?>
				<ul class="hlx-uptime-status__list">
					<?php foreach ( $d['items'] as $it ) : ?>
						<li class="hlx-uptime-status__item is-<?php echo esc_attr( $it['status'] ); ?>">
							<span class="hlx-uptime-status__name"><?php echo esc_html( $it['label'] ); ?></span>
							<span class="hlx-uptime-status__state"><span class="hlx-uptime-status__dot" aria-hidden="true"></span><?php echo esc_html( $s_label[ $it['status'] ] ); ?></span>
							<?php if ( null !== $it['uptime'] ) : ?>
								<span class="hlx-uptime-status__pct">
									<?php
									/* translators: %s: uptime percentage */
									echo esc_html( sprintf( __( '%s%% uptime (90 days)', 'helix' ), number_format_i18n( (float) $it['uptime'], 2 ) ) );
									?>
								</span>
							<?php endif; ?>
							<?php if ( $bars && $it['days'] ) : ?>
								<span class="hlx-uptime-status__bars" role="img" aria-label="<?php esc_attr_e( 'Daily uptime for the last 30 days', 'helix' ); ?>">
									<?php foreach ( $it['days'] as $pct ) : ?>
										<span class="hlx-uptime-status__bar <?php echo esc_attr( null === $pct ? 'is-none' : ( $pct >= 99.9 ? 'is-good' : ( $pct >= 98 ? 'is-warn' : 'is-bad' ) ) ); ?>"></span>
									<?php endforeach; ?>
								</span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<p class="hlx-uptime-status__updated">
				<?php
				/* translators: %s: time */
				echo esc_html( sprintf( __( 'Updated %s', 'helix' ), wp_date( get_option( 'time_format' ) ) ) );
				?>
			</p>
		</section>
		<?php
		$html = (string) ob_get_clean();
		set_transient( $key, $html, 2 * MINUTE_IN_SECONDS );
		self::styles();
		return $html;
	}

	/**
	 * Inline styles (once per page, only where the summary is shown).
	 *
	 * @return void
	 */
	private static function styles() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		$css  = '.hlx-uptime-status{border:1px solid rgba(127,127,127,.3);border-radius:8px;padding:16px 20px;margin:1em 0;font-size:.95em}'
			. '.hlx-uptime-status__title{margin:0 0 8px;font-size:1.1em}'
			. '.hlx-uptime-status__overall{margin:0 0 12px;font-weight:600;display:flex;align-items:center;gap:8px}'
			. '.hlx-uptime-status__dot{display:inline-block;width:10px;height:10px;border-radius:50%;background:#8a8a8a;flex:none}'
			. '.is-up>.hlx-uptime-status__overall .hlx-uptime-status__dot,.hlx-uptime-status__item.is-up .hlx-uptime-status__dot{background:#1a7f37}'
			. '.is-partial>.hlx-uptime-status__overall .hlx-uptime-status__dot{background:#b25e00}'
			. '.is-down>.hlx-uptime-status__overall .hlx-uptime-status__dot,.hlx-uptime-status__item.is-down .hlx-uptime-status__dot{background:#c62828}'
			. '.hlx-uptime-status__list{list-style:none;margin:0;padding:0}'
			. '.hlx-uptime-status__item{display:flex;flex-wrap:wrap;align-items:center;gap:4px 16px;padding:10px 0;border-top:1px solid rgba(127,127,127,.2)}'
			. '.hlx-uptime-status__name{font-weight:600;flex:1 1 160px}'
			. '.hlx-uptime-status__state{display:flex;align-items:center;gap:6px}'
			. '.hlx-uptime-status__pct{opacity:.75;font-variant-numeric:tabular-nums}'
			. '.hlx-uptime-status__bars{display:flex;gap:2px;flex:1 1 100%;height:20px}'
			. '.hlx-uptime-status__bar{flex:1;border-radius:2px;background:#d0d0d0}'
			. '.hlx-uptime-status__bar.is-good{background:#1a7f37}.hlx-uptime-status__bar.is-warn{background:#b25e00}.hlx-uptime-status__bar.is-bad{background:#c62828}'
			. '.hlx-uptime-status__updated{margin:8px 0 0;font-size:.85em;opacity:.7}';
		wp_register_style( 'helix-uptime-status', false, array(), HELIX_VERSION );
		wp_enqueue_style( 'helix-uptime-status' );
		wp_add_inline_style( 'helix-uptime-status', $css );
	}

	/**
	 * Drop cached HTML (after settings or monitor changes).
	 *
	 * @return void
	 */
	public static function flush() {
		// Versioned cache keys work with persistent object caches too (WordPress.com).
		update_option( 'helix_uptime_status_ver', (int) get_option( 'helix_uptime_status_ver', 1 ) + 1, false );
	}
}
