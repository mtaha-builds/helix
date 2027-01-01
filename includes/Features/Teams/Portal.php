<?php
/**
 * Read-only client portal served by a tokenized URL.
 *
 * @package Helix
 */

namespace Helix\Features\Teams;

use Helix\Features\FeatureRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Off by default (setting portal_enabled). One link per client carries a random 32-byte token;
 * only its SHA-256 hash is stored, so the link is shown once. Links can expire and be revoked.
 * The page is standalone (no theme), noindex, no-store, no-referrer, frame-denied and rate limited
 * per visitor address. It never shows secrets, admin users, findings detail or settings.
 */
final class Portal {

	/**
	 * Query variable.
	 */
	const QUERY_VAR = 'helix_portal';

	/**
	 * Rate window (seconds).
	 */
	const WINDOW = 600;

	/**
	 * Max lifetime in days.
	 */
	const MAX_DAYS = 730;

	/**
	 * Hash a token.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function hash( $token ) {
		return hash( 'sha256', (string) $token );
	}

	/**
	 * Public URL for a token.
	 *
	 * @param string $token Token.
	 * @return string
	 */
	public static function url( $token ) {
		return add_query_arg( self::QUERY_VAR, rawurlencode( (string) $token ), home_url( '/' ) );
	}

	/**
	 * REST shape of a token row (never the hash).
	 *
	 * @param array $r Row.
	 * @return array
	 */
	public static function to_api( array $r ) {
		$expired = ! empty( $r['expires_at'] ) && strtotime( $r['expires_at'] . ' UTC' ) <= time();
		$revoked = ! empty( $r['revoked'] );
		return array(
			'id'           => (int) $r['id'],
			'client_id'    => (int) $r['client_id'],
			'client_name'  => isset( $r['client_name'] ) ? (string) $r['client_name'] : '',
			'label'        => (string) $r['label'],
			'created_by'   => Repo::user_name( $r['created_by'] ),
			'created_at'   => Repo::iso( $r['created_at'] ),
			'expires_at'   => Repo::iso( $r['expires_at'] ),
			'last_used_at' => Repo::iso( $r['last_used_at'] ),
			'uses'         => (int) $r['uses'],
			'status'       => $revoked ? 'revoked' : ( $expired ? 'expired' : 'active' ),
		);
	}

	/**
	 * Links (newest first).
	 *
	 * @param int $client_id Client (0 = all).
	 * @return array
	 */
	public static function query( $client_id = 0 ) {
		global $wpdb;
		$t     = Repo::t( 'portal' );
		$c     = Repo::t( 'clients' );
		$where = $client_id ? $wpdb->prepare( 'p.client_id = %d', (int) $client_id ) : '1=1';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$rows  = $wpdb->get_results( "SELECT p.*, c.name AS client_name FROM {$t} p LEFT JOIN {$c} c ON c.id = p.client_id WHERE {$where} ORDER BY p.id DESC LIMIT 200", ARRAY_A );
		$items = array();
		foreach ( (array) $rows as $r ) {
			$items[] = self::to_api( $r );
		}
		return array(
			'items' => $items,
			'total' => count( $items ),
		);
	}

	/**
	 * Create a portal link.
	 *
	 * @param int    $client_id Client.
	 * @param string $label     Label.
	 * @param int    $days      Lifetime in days (0 = no expiry).
	 * @return array|\WP_Error { link (REST shape), url (shown once) }
	 */
	public static function create( $client_id, $label, $days ) {
		global $wpdb;
		$client = Clients::row( $client_id );
		if ( ! $client || ! empty( $client['archived'] ) ) {
			return new \WP_Error( 'helix_portal_client', __( 'Choose an active client.', 'helix' ), array( 'status' => 400 ) );
		}
		try {
			$token = bin2hex( random_bytes( 32 ) );
		} catch ( \Exception $e ) {
			return new \WP_Error( 'helix_no_random', __( 'A secure random token could not be generated.', 'helix' ), array( 'status' => 500 ) );
		}
		$days = max( 0, min( self::MAX_DAYS, (int) $days ) );
		$wpdb->insert(
			Repo::t( 'portal' ),
			array(
				'client_id'  => (int) $client_id,
				'token_hash' => self::hash( $token ),
				'label'      => substr( sanitize_text_field( (string) $label ), 0, 120 ),
				'created_by' => get_current_user_id(),
				'created_at' => Repo::now(),
				'expires_at' => $days ? gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ) : null,
				'uses'       => 0,
				'revoked'    => 0,
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			return new \WP_Error( 'helix_db_error', __( 'The portal link could not be saved.', 'helix' ), array( 'status' => 500 ) );
		}
		Repo::audit(
			'portal.created',
			0,
			/* translators: %s: client name */
			sprintf( __( 'Portal link created for %s', 'helix' ), $client['name'] ),
			null,
			array(
				'link_id'   => $id,
				'client_id' => (int) $client_id,
				'days'      => $days,
			)
		);
		$t   = Repo::t( 'portal' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row['client_name'] = $client['name'];
		return array(
			'link' => self::to_api( $row ),
			'url'  => self::url( $token ),
		);
	}

	/**
	 * Revoke a link (row kept for the audit trail).
	 *
	 * @param int $id Link.
	 * @return true|\WP_Error
	 */
	public static function revoke( $id ) {
		global $wpdb;
		$ok = $wpdb->update( Repo::t( 'portal' ), array( 'revoked' => 1 ), array( 'id' => (int) $id ), array( '%d' ), array( '%d' ) );
		if ( false === $ok ) {
			return new \WP_Error( 'helix_db_error', __( 'The link could not be revoked.', 'helix' ), array( 'status' => 500 ) );
		}
		Repo::audit( 'portal.revoked', 0, sprintf( /* translators: %d: link id */ __( 'Portal link #%d revoked', 'helix' ), (int) $id ) );
		return true;
	}

	/**
	 * Revoke every link of a client (on archive).
	 *
	 * @param int $client_id Client.
	 * @return void
	 */
	public static function revoke_client( $client_id ) {
		global $wpdb;
		$wpdb->update( Repo::t( 'portal' ), array( 'revoked' => 1 ), array( 'client_id' => (int) $client_id ), array( '%d' ), array( '%d' ) );
	}

	/**
	 * Visitor key for rate limiting (hashed REMOTE_ADDR, never stored raw).
	 *
	 * @return string
	 */
	private static function visitor() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 24 );
	}

	/**
	 * Count a hit; false when over the limit.
	 *
	 * @return bool
	 */
	private static function allow() {
		$key   = 'helix_teams_portal_rl_' . self::visitor();
		$limit = max( 5, min( 300, (int) Repo::setting( 'portal_rate_limit', 30 ) ) );
		$n     = (int) get_transient( $key );
		if ( $n >= $limit ) {
			return false;
		}
		set_transient( $key, $n + 1, self::WINDOW );
		return true;
	}

	/**
	 * Common security headers.
	 *
	 * @return void
	 */
	private static function headers() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- cache plugin convention.
		}
		if ( function_exists( 'batcache_cancel' ) ) {
			batcache_cancel();
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0' );
		header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Frame-Options: DENY' );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' https: data:; script-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'" );
	}

	/**
	 * Generic refusal page (same for unknown, expired and revoked tokens).
	 *
	 * @param int    $status  HTTP status.
	 * @param string $message Message.
	 * @return void
	 */
	private static function refuse( $status, $message ) {
		// Standalone HTML exception: the client portal refusal page is a
		// complete document served on its own endpoint, outside the
		// WordPress template chain, so there is no wp_head() to enqueue a
		// stylesheet into. Inline <style> is required for the page to
		// render at all.
		status_header( $status );
		echo '<!DOCTYPE html><html><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width, initial-scale=1" /><meta name="robots" content="noindex, nofollow" /><title>' . esc_html__( 'Client portal', 'helix' ) . '</title><style>' . Printer::css() . '.hlx-msg{max-width:480px;margin:15vh auto;padding:32px;background:var(--surface);border:1px solid var(--border);border-radius:12px;text-align:center}</style></head><body><main class="hlx-msg"><h1 style="font-size:20px;margin:0 0 8px">' . esc_html__( 'This link is not available', 'helix' ) . '</h1><p style="color:var(--text2);margin:0">' . esc_html( $message ) . '</p></main></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS.
		exit;
	}

	/**
	 * template_redirect: serve the portal when the query var is present (portal enabled only).
	 *
	 * @return void
	 */
	public static function maybe_serve() {
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		self::headers();
		if ( ! Repo::setting( 'portal_enabled', false ) || ! Repo::ready() ) {
			self::refuse( 404, __( 'The client portal is turned off.', 'helix' ) );
		}
		if ( ! self::allow() ) {
			header( 'Retry-After: ' . self::WINDOW );
			self::refuse( 429, __( 'Too many requests. Please wait a few minutes and try again.', 'helix' ) );
		}
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			self::refuse( 404, __( 'Ask your contact for a new link.', 'helix' ) );
		}
		global $wpdb;
		$t   = Repo::t( 'portal' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE token_hash = %s", self::hash( $token ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row || ! empty( $row['revoked'] ) || ( ! empty( $row['expires_at'] ) && strtotime( $row['expires_at'] . ' UTC' ) <= time() ) ) {
			self::refuse( 404, __( 'This link has expired or was turned off. Ask your contact for a new link.', 'helix' ) );
		}
		$client = Clients::row( (int) $row['client_id'] );
		if ( ! $client || ! empty( $client['archived'] ) ) {
			self::refuse( 404, __( 'Ask your contact for a new link.', 'helix' ) );
		}
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET uses = uses + 1, last_used_at = %s WHERE id = %d", Repo::now(), (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$invoice_id = isset( $_GET['invoice'] ) ? absint( wp_unslash( $_GET['invoice'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $invoice_id && Repo::setting( 'portal_show_invoices', true ) ) {
			$inv = Invoices::get( $invoice_id );
			if ( ! $inv || (int) $inv['client_id'] !== (int) $client['id'] || 'draft' === $inv['status'] ) {
				self::refuse( 404, __( 'That invoice is not part of this portal.', 'helix' ) );
			}
			status_header( 200 );
			echo Printer::document( $inv, array( 'back' => self::url( $token ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
			exit;
		}
		status_header( 200 );
		echo self::render( $client, $token ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
		exit;
	}

	/**
	 * Data shown in the portal (also used by the admin preview). Only safe, client-facing fields.
	 *
	 * @param array $client Client row.
	 * @return array
	 */
	public static function data( array $client ) {
		$s   = Repo::settings();
		$out = array(
			'score'    => null,
			'report'   => null,
			'uptime'   => null,
			'invoices' => array(),
			'tickets'  => null,
		);
		if ( ! empty( $s['portal_show_score'] ) && class_exists( '\Helix\Features\SiteRating\Rating' ) && FeatureRegistry::is_enabled( 'site-rating' ) ) {
			$r = \Helix\Features\SiteRating\Rating::current();
			if ( is_array( $r ) && null !== $r['score'] ) {
				$pillars = array();
				foreach ( (array) $r['pillars'] as $p ) {
					$pillars[] = array(
						'label' => (string) $p['label'],
						'grade' => (string) $p['grade'],
						'score' => null === $p['score'] ? null : (int) $p['score'],
					);
				}
				$out['score'] = array(
					'score'     => (int) $r['score'],
					'grade'     => (string) $r['grade'],
					'label'     => (string) $r['label'],
					'pillars'   => $pillars,
					'last_scan' => isset( $r['last_scan']['completed_at'] ) ? $r['last_scan']['completed_at'] : null,
				);
			}
		}
		if ( ! empty( $s['portal_show_report'] ) && class_exists( '\Helix\Features\Agency\Repo' ) && FeatureRegistry::is_enabled( 'agency' ) && \Helix\Features\Agency\Repo::ready() ) {
			$rep = \Helix\Features\Agency\Repo::reports( 1, 1 );
			if ( ! empty( $rep['items'][0] ) ) {
				$i             = $rep['items'][0];
				$out['report'] = array(
					'title'        => (string) $i['title'],
					'period_start' => $i['period_start'],
					'period_end'   => $i['period_end'],
					'score'        => $i['score'],
					'created_at'   => $i['created_at'],
				);
			}
		}
		if ( ! empty( $s['portal_show_uptime'] ) ) {
			/**
			 * Filters the uptime summary shown in the client portal (null = none available).
			 * Expected shape: { uptime_percent: float, period_days: int, incidents: int, last_incident_at: ISO|null }.
			 *
			 * @param array|null $uptime Uptime.
			 * @param array      $client Client row.
			 */
			$u = apply_filters( 'helix_teams_portal_uptime', null, $client );
			if ( is_array( $u ) && isset( $u['uptime_percent'] ) ) {
				$out['uptime'] = array(
					'uptime_percent'   => round( (float) $u['uptime_percent'], 3 ),
					'period_days'      => isset( $u['period_days'] ) ? (int) $u['period_days'] : 30,
					'incidents'        => isset( $u['incidents'] ) ? (int) $u['incidents'] : 0,
					'last_incident_at' => isset( $u['last_incident_at'] ) ? (string) $u['last_incident_at'] : null,
				);
			}
		}
		if ( ! empty( $s['portal_show_invoices'] ) ) {
			$out['invoices'] = Invoices::for_client( (int) $client['id'] );
		}
		if ( ! empty( $s['portal_show_tickets'] ) ) {
			/**
			 * Filters the support tickets shown in the client portal (null = no support desk).
			 * Items: { subject, status, status_label, updated_at (ISO) }. Only client-safe fields.
			 *
			 * @param array|null $tickets Tickets.
			 * @param array      $client  Client row (id, name, company, email).
			 */
			$tk = apply_filters( 'helix_teams_portal_tickets', null, $client );
			if ( is_array( $tk ) ) {
				$out['tickets'] = array();
				foreach ( array_slice( $tk, 0, 25 ) as $t ) {
					if ( is_array( $t ) && isset( $t['subject'] ) ) {
						$out['tickets'][] = array(
							'subject'      => (string) $t['subject'],
							'status'       => isset( $t['status'] ) ? sanitize_key( (string) $t['status'] ) : '',
							'status_label' => isset( $t['status_label'] ) ? (string) $t['status_label'] : ( isset( $t['status'] ) ? (string) $t['status'] : '' ),
							'updated_at'   => isset( $t['updated_at'] ) ? (string) $t['updated_at'] : null,
						);
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Date from ISO / Y-m-d (escaped).
	 *
	 * @param string|null $v Value.
	 * @return string
	 */
	private static function when( $v ) {
		if ( ! $v ) {
			return '—';
		}
		$ts = strtotime( (string) $v );
		return $ts ? esc_html( wp_date( get_option( 'date_format' ), $ts ) ) : '—';
	}

	/**
	 * Render the portal page.
	 *
	 * @param array  $client Client row.
	 * @param string $token  Token (for invoice links).
	 * @return string
	 */
	public static function render( array $client, $token ) {
		// Standalone HTML exception: the portal page is a full HTML document
		// served from a custom endpoint, not a WordPress theme template, so
		// wp_enqueue_style() / wp_add_inline_style() are not available here.
		// Inline <style> is required for the portal to render at all for
		// client users who are never logged in to wp-admin.
		$b      = Printer::business();
		$d      = self::data( $client );
		$labels = Printer::status_labels();
		$site   = (string) get_bloginfo( 'name' );
		ob_start();
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<meta name="robots" content="noindex, nofollow, noarchive" />
<meta name="referrer" content="no-referrer" />
<title><?php echo esc_html( sprintf( /* translators: %s: site name */ __( '%s – client portal', 'helix' ), $site ) ); ?></title>
<style><?php echo Printer::css( $b['accent'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
.hlx-p{max-width:960px;margin:0 auto;padding:24px 16px 48px}.hlx-p__top{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:24px}
.hlx-p__brand{display:flex;align-items:center;gap:12px;font-weight:600}.hlx-p__brand img{max-height:40px;max-width:180px}
.hlx-p h1{font-size:24px;margin:0 0 4px;letter-spacing:-.01em}.hlx-p h2{font-size:16px;margin:0 0 12px}.hlx-p__sub{color:var(--text2);margin:0}
.hlx-p__grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;margin-bottom:16px}
.hlx-p__card{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:20px;min-width:0}
.hlx-p__score{display:flex;align-items:center;gap:16px}.hlx-p__grade{font-size:40px;font-weight:700;line-height:1;min-width:72px;height:72px;border-radius:12px;display:grid;place-items:center;background:var(--infobg);color:var(--info)}
.hlx-p__grade.is-a{background:var(--okbg);color:var(--ok)}.hlx-p__grade.is-d,.hlx-p__grade.is-f{background:var(--badbg);color:var(--bad)}.hlx-p__grade.is-c{background:var(--warnbg);color:var(--warn)}
.hlx-p__pillars{list-style:none;margin:16px 0 0;padding:0;display:grid;grid-template-columns:1fr 1fr;gap:6px 16px}.hlx-p__pillars li{display:flex;justify-content:space-between;color:var(--text2);font-size:14px}.hlx-p__pillars b{color:var(--text)}
.hlx-p__big{font-size:28px;font-weight:600;margin:0}.hlx-p__muted{color:var(--muted);font-size:14px;margin:4px 0 0}
.hlx-p table{width:100%;border-collapse:collapse}.hlx-p th{text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.06em;color:var(--muted);border-bottom:1px solid var(--border);padding:8px 8px 8px 0}
.hlx-p td{padding:10px 8px 10px 0;border-bottom:1px solid var(--border)}.hlx-p .is-num{text-align:right;white-space:nowrap}
.hlx-p__pill{display:inline-block;padding:1px 8px;border-radius:999px;font-size:12px;font-weight:600;background:var(--infobg);color:var(--info)}.hlx-p__pill.is-paid{background:var(--okbg);color:var(--ok)}.hlx-p__pill.is-overdue{background:var(--badbg);color:var(--bad)}.hlx-p__pill.is-void{background:var(--bg);color:var(--muted)}
.hlx-p__empty{color:var(--muted);margin:0}.hlx-p__foot{margin-top:32px;color:var(--muted);font-size:13px;text-align:center}
@media (max-width:640px){.hlx-p td:nth-child(2),.hlx-p th:nth-child(2){display:none}}
</style>
</head>
<body>
<div class="hlx-p">
	<header class="hlx-p__top">
		<div class="hlx-p__brand">
			<?php if ( $b['logo'] ) : ?>
				<img src="<?php echo esc_url( $b['logo'] ); ?>" alt="<?php echo esc_attr( $b['name'] ); ?>" />
			<?php else : ?>
				<span><?php echo esc_html( $b['name'] ); ?></span>
			<?php endif; ?>
		</div>
		<button type="button" class="hlx-noprint" onclick="window.print()" style="font:inherit;border:1px solid var(--border);background:var(--surface);color:var(--text);padding:8px 14px;border-radius:8px;cursor:pointer"><?php esc_html_e( 'Print', 'helix' ); ?></button>
	</header>
	<main>
		<h1><?php echo esc_html( sprintf( /* translators: %s: site name */ __( '%s – site care', 'helix' ), $site ) ); ?></h1>
		<p class="hlx-p__sub" style="margin-bottom:24px"><?php echo esc_html( sprintf( /* translators: %s: client name */ __( 'Prepared for %s. This page is private and read-only.', 'helix' ), $client['company'] ? $client['company'] : $client['name'] ) ); ?></p>

		<div class="hlx-p__grid">
			<section class="hlx-p__card" aria-labelledby="hlx-p-score">
				<h2 id="hlx-p-score"><?php esc_html_e( 'Site health', 'helix' ); ?></h2>
				<?php if ( $d['score'] ) : ?>
					<?php $g = strtolower( substr( $d['score']['grade'], 0, 1 ) ); ?>
					<div class="hlx-p__score">
						<span class="hlx-p__grade is-<?php echo esc_attr( $g ); ?>" aria-hidden="true"><?php echo esc_html( $d['score']['grade'] ); ?></span>
						<div>
							<p class="hlx-p__big"><?php echo esc_html( sprintf( /* translators: 1: score, 2: grade */ __( '%1$d / 100 (grade %2$s)', 'helix' ), $d['score']['score'], $d['score']['grade'] ) ); ?></p>
							<p class="hlx-p__muted"><?php echo esc_html( $d['score']['label'] ); ?> · <?php echo esc_html( sprintf( /* translators: %s: date */ __( 'last checked %s', 'helix' ), wp_strip_all_tags( self::when( $d['score']['last_scan'] ) ) ) ); ?></p>
						</div>
					</div>
					<ul class="hlx-p__pillars">
						<?php foreach ( $d['score']['pillars'] as $p ) : ?>
							<li><span><?php echo esc_html( $p['label'] ); ?></span><b><?php echo esc_html( '' !== $p['grade'] ? $p['grade'] : '—' ); ?></b></li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p class="hlx-p__empty"><?php esc_html_e( 'The first health check has not finished yet.', 'helix' ); ?></p>
				<?php endif; ?>
			</section>

			<?php if ( $d['uptime'] ) : ?>
			<section class="hlx-p__card" aria-labelledby="hlx-p-uptime">
				<h2 id="hlx-p-uptime"><?php esc_html_e( 'Uptime', 'helix' ); ?></h2>
				<p class="hlx-p__big"><?php echo esc_html( number_format_i18n( $d['uptime']['uptime_percent'], 2 ) . '%' ); ?></p>
				<p class="hlx-p__muted"><?php echo esc_html( sprintf( /* translators: 1: days, 2: incidents */ _n( 'Last %1$d days · %2$d incident', 'Last %1$d days · %2$d incidents', (int) $d['uptime']['incidents'], 'helix' ), $d['uptime']['period_days'], $d['uptime']['incidents'] ) ); ?></p>
			</section>
			<?php endif; ?>

			<?php if ( $d['report'] ) : ?>
			<section class="hlx-p__card" aria-labelledby="hlx-p-report">
				<h2 id="hlx-p-report"><?php esc_html_e( 'Latest report', 'helix' ); ?></h2>
				<p style="font-weight:600;margin:0"><?php echo esc_html( $d['report']['title'] ); ?></p>
				<p class="hlx-p__muted"><?php echo esc_html( wp_strip_all_tags( self::when( $d['report']['period_start'] ) ) . ' – ' . wp_strip_all_tags( self::when( $d['report']['period_end'] ) ) ); ?></p>
				<?php if ( null !== $d['report']['score'] ) : ?>
					<p class="hlx-p__muted"><?php echo esc_html( sprintf( /* translators: %s: score */ __( 'Score at the time: %s / 100', 'helix' ), $d['report']['score'] ) ); ?></p>
				<?php endif; ?>
			</section>
			<?php endif; ?>
		</div>

		<?php if ( Repo::setting( 'portal_show_invoices', true ) ) : ?>
		<section class="hlx-p__card" aria-labelledby="hlx-p-inv" style="margin-bottom:16px">
			<h2 id="hlx-p-inv"><?php esc_html_e( 'Invoices', 'helix' ); ?></h2>
			<?php if ( $d['invoices'] ) : ?>
				<table>
					<caption class="hlx-inv__sr"><?php esc_html_e( 'Your invoices', 'helix' ); ?></caption>
					<thead><tr><th scope="col"><?php esc_html_e( 'Invoice', 'helix' ); ?></th><th scope="col"><?php esc_html_e( 'Due', 'helix' ); ?></th><th scope="col"><?php esc_html_e( 'Status', 'helix' ); ?></th><th scope="col" class="is-num"><?php esc_html_e( 'Amount', 'helix' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $d['invoices'] as $inv ) : ?>
						<tr>
							<td><a href="<?php echo esc_url( add_query_arg( 'invoice', (int) $inv['id'], self::url( $token ) ) ); ?>"><?php echo esc_html( $inv['number'] ); ?></a></td>
							<td><?php echo esc_html( wp_strip_all_tags( self::when( $inv['due_date'] ) ) ); ?></td>
							<td><span class="hlx-p__pill is-<?php echo esc_attr( $inv['status'] ); ?>"><?php echo esc_html( isset( $labels[ $inv['status'] ] ) ? $labels[ $inv['status'] ] : $inv['status'] ); ?></span></td>
							<td class="is-num"><?php echo esc_html( Calc::format( $inv['total'], $inv['currency'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<p class="hlx-p__empty"><?php esc_html_e( 'No invoices yet.', 'helix' ); ?></p>
			<?php endif; ?>
		</section>
		<?php endif; ?>

		<?php if ( is_array( $d['tickets'] ) ) : ?>
		<section class="hlx-p__card" aria-labelledby="hlx-p-tk">
			<h2 id="hlx-p-tk"><?php esc_html_e( 'Support requests', 'helix' ); ?></h2>
			<?php if ( $d['tickets'] ) : ?>
				<table>
					<caption class="hlx-inv__sr"><?php esc_html_e( 'Your support requests', 'helix' ); ?></caption>
					<thead><tr><th scope="col"><?php esc_html_e( 'Subject', 'helix' ); ?></th><th scope="col"><?php esc_html_e( 'Updated', 'helix' ); ?></th><th scope="col"><?php esc_html_e( 'Status', 'helix' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $d['tickets'] as $tk ) : ?>
						<tr><td><?php echo esc_html( $tk['subject'] ); ?></td><td><?php echo esc_html( wp_strip_all_tags( self::when( $tk['updated_at'] ) ) ); ?></td><td><span class="hlx-p__pill"><?php echo esc_html( $tk['status_label'] ); ?></span></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<p class="hlx-p__empty"><?php esc_html_e( 'No support requests.', 'helix' ); ?></p>
			<?php endif; ?>
		</section>
		<?php endif; ?>
	</main>
	<footer class="hlx-p__foot">
		<?php echo esc_html( $b['footer'] ? $b['footer'] : sprintf( /* translators: %s: business name */ __( 'Site care by %s', 'helix' ), $b['name'] ) ); ?>
	</footer>
</div>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}
}
