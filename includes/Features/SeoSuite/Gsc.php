<?php
/**
 * Google Search Console: OAuth 2.0 with the owner's own client, read-only API calls and the sync job.
 *
 * @package Helix
 */

namespace Helix\Features\SeoSuite;

use Helix\Core\Events;
use Helix\Core\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Scope is webmasters.readonly: Helix can read reports, never change anything in Search Console.
 * Calls go straight from this server to Google; nothing passes through any Helix service.
 */
final class Gsc {

	const OPTION          = 'helix_seo_suite_gsc';
	const TOKEN_TRANSIENT = 'helix_seo_suite_gsc_token';
	const STATE_PREFIX    = 'helix_seo_suite_oauth_';
	const CALLBACK_ACTION = 'helix_seo_suite_gsc';
	const JOB             = 'seo_suite_gsc_sync';
	const SCOPE           = 'https://www.googleapis.com/auth/webmasters.readonly';
	const AUTH_URL        = 'https://accounts.google.com/o/oauth2/v2/auth';
	const TOKEN_URL       = 'https://oauth2.googleapis.com/token';
	const REVOKE_URL      = 'https://oauth2.googleapis.com/revoke';
	const API             = 'https://www.googleapis.com/webmasters/v3';
	const INSPECT_URL     = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';
	const RANGES          = array( 7, 28, 90 );
	const DIMENSIONS      = array( 'query', 'page' );
	const ROW_LIMIT       = 1000;

	/**
	 * Stored connection.
	 *
	 * @return array
	 */
	public static function stored() {
		$o = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $o ) ? $o : array(),
			array(
				'client_id'     => '',
				'client_secret' => '',
				'refresh'       => '',
				'connected_at'  => '',
				'property'      => '',
				'last_sync'     => '',
				'last_error'    => '',
			)
		);
	}

	/**
	 * Save part of the connection.
	 *
	 * @param array $values Values.
	 * @return void
	 */
	private static function store( array $values ) {
		update_option( self::OPTION, array_merge( self::stored(), $values ), false );
	}

	/**
	 * Redirect URI to paste into Google Cloud.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		return admin_url( 'admin-post.php?action=' . self::CALLBACK_ACTION );
	}

	/**
	 * Connected = has a refresh token.
	 *
	 * @return bool
	 */
	public static function connected() {
		$s = self::stored();
		return '' !== $s['refresh'];
	}

	/**
	 * Public status (no secrets).
	 *
	 * @return array
	 */
	public static function status() {
		$s = self::stored();
		return array(
			'connected'      => '' !== $s['refresh'],
			'has_client'     => '' !== $s['client_id'] && '' !== $s['client_secret'],
			'client_id_hint' => '' !== $s['client_id'] ? substr( $s['client_id'], 0, 8 ) . '…' . substr( $s['client_id'], -26 ) : '',
			'connected_at'   => $s['connected_at'],
			'property'       => $s['property'],
			'last_sync'      => $s['last_sync'],
			'last_error'     => $s['last_error'],
			'redirect_uri'   => self::redirect_uri(),
			'crypto'         => Secret::available(),
		);
	}

	/**
	 * Save the OAuth client (secret encrypted). Changing the client drops the old connection.
	 *
	 * @param string $client_id     Client id.
	 * @param string $client_secret Client secret ('' keeps the stored one).
	 * @return true|\WP_Error
	 */
	public static function save_client( $client_id, $client_secret ) {
		if ( ! Secret::available() ) {
			return new \WP_Error( 'helix_seo_crypto', __( 'This server has neither libsodium nor OpenSSL, so Helix cannot store the client secret safely.', 'helix' ), array( 'status' => 500 ) );
		}
		$client_id = trim( (string) $client_id );
		if ( ! preg_match( '/^[A-Za-z0-9\-_.]+\.apps\.googleusercontent\.com$/', $client_id ) ) {
			return new \WP_Error( 'helix_seo_client_id', __( 'The client ID should end in .apps.googleusercontent.com.', 'helix' ), array( 'status' => 400 ) );
		}
		$s      = self::stored();
		$values = array( 'client_id' => $client_id );
		if ( '' !== trim( (string) $client_secret ) ) {
			$values['client_secret'] = Secret::encrypt( trim( (string) $client_secret ) );
		} elseif ( '' === $s['client_secret'] ) {
			return new \WP_Error( 'helix_seo_client_secret', __( 'Enter the client secret.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( $s['client_id'] !== $client_id ) {
			$values['refresh']      = '';
			$values['connected_at'] = '';
			delete_transient( self::TOKEN_TRANSIENT );
		}
		self::store( $values );
		return true;
	}

	/**
	 * Google consent URL with a one-time state bound to the current user.
	 *
	 * @return string|\WP_Error
	 */
	public static function auth_url() {
		$s = self::stored();
		if ( '' === $s['client_id'] || '' === $s['client_secret'] ) {
			return new \WP_Error( 'helix_seo_no_client', __( 'Save your OAuth client ID and secret first.', 'helix' ), array( 'status' => 400 ) );
		}
		$state = wp_generate_password( 32, false );
		set_transient( self::STATE_PREFIX . $state, get_current_user_id(), 15 * MINUTE_IN_SECONDS );
		return add_query_arg(
			array(
				'client_id'              => rawurlencode( $s['client_id'] ),
				'redirect_uri'           => rawurlencode( self::redirect_uri() ),
				'response_type'          => 'code',
				'scope'                  => rawurlencode( self::SCOPE ),
				'access_type'            => 'offline',
				'prompt'                 => 'consent',
				'include_granted_scopes' => 'true',
				'state'                  => $state,
			),
			self::AUTH_URL
		);
	}

	/**
	 * admin-post callback from Google.
	 *
	 * @return void
	 */
	public static function oauth_callback() {
		if ( ! current_user_can( 'helix_manage' ) ) {
			wp_die( esc_html__( 'You are not allowed to connect Search Console.', 'helix' ), '', array( 'response' => 403 ) );
		}
		$back  = admin_url( 'admin.php?page=helix&p=/seo-suite&tab=search' );
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- the OAuth state is the nonce.
		$user  = $state ? get_transient( self::STATE_PREFIX . $state ) : false;
		if ( $state ) {
			delete_transient( self::STATE_PREFIX . $state );
		}
		if ( ! $user || (int) $user !== get_current_user_id() ) {
			wp_safe_redirect( add_query_arg( 'gsc', 'state', $back ) );
			exit;
		}
		if ( ! empty( $_GET['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( add_query_arg( 'gsc', 'denied', $back ) );
			exit;
		}
		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$res  = self::token_request(
			array(
				'grant_type'   => 'authorization_code',
				'code'         => $code,
				'redirect_uri' => self::redirect_uri(),
			)
		);
		if ( is_wp_error( $res ) || empty( $res['refresh_token'] ) ) {
			self::store( array( 'last_error' => is_wp_error( $res ) ? $res->get_error_message() : __( 'Google did not return a refresh token. Remove Helix from your Google account permissions and connect again.', 'helix' ) ) );
			wp_safe_redirect( add_query_arg( 'gsc', 'failed', $back ) );
			exit;
		}
		self::store(
			array(
				'refresh'      => Secret::encrypt( $res['refresh_token'] ),
				'connected_at' => gmdate( 'c' ),
				'last_error'   => '',
			)
		);
		self::cache_token( $res );
		Events::emit( 'seo-suite.gsc_connected', 'info', __( 'Search Console connected', 'helix' ) );
		wp_safe_redirect( add_query_arg( 'gsc', 'connected', $back ) );
		exit;
	}

	/**
	 * POST to the token endpoint with the client credentials.
	 *
	 * @param array $body Grant body.
	 * @return array|\WP_Error
	 */
	private static function token_request( array $body ) {
		$s      = self::stored();
		$secret = Secret::decrypt( $s['client_secret'] );
		if ( '' === $s['client_id'] || '' === $secret ) {
			return new \WP_Error( 'helix_seo_no_client', __( 'The OAuth client is missing or could not be decrypted. Enter it again.', 'helix' ) );
		}
		$res = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 15,
				'body'    => array_merge(
					$body,
					array(
						'client_id'     => $s['client_id'],
						'client_secret' => $secret,
					)
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'helix_seo_http', __( 'Could not reach Google. Check that this server can make outgoing HTTPS requests.', 'helix' ) );
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 400 || ! is_array( $data ) || empty( $data['access_token'] ) ) {
			$err = is_array( $data ) && ! empty( $data['error'] ) ? sanitize_text_field( (string) $data['error'] ) : 'http_' . $code;
			return new \WP_Error( 'helix_seo_token', sprintf( /* translators: %s: Google error code */ __( 'Google refused the request (%s).', 'helix' ), $err ), array( 'google' => $err ) );
		}
		return $data;
	}

	/**
	 * Cache an access token (encrypted) until shortly before it expires.
	 *
	 * @param array $res Token response.
	 * @return void
	 */
	private static function cache_token( array $res ) {
		$ttl = max( 60, (int) ( isset( $res['expires_in'] ) ? $res['expires_in'] : 3600 ) - 120 );
		set_transient( self::TOKEN_TRANSIENT, Secret::encrypt( $res['access_token'] ), $ttl );
	}

	/**
	 * Current access token (refreshes when needed).
	 *
	 * @return string|\WP_Error
	 */
	public static function access_token() {
		$cached = get_transient( self::TOKEN_TRANSIENT );
		if ( $cached ) {
			$plain = Secret::decrypt( $cached );
			if ( '' !== $plain ) {
				return $plain;
			}
		}
		$s       = self::stored();
		$refresh = Secret::decrypt( $s['refresh'] );
		if ( '' === $refresh ) {
			return new \WP_Error( 'helix_seo_not_connected', __( 'Search Console is not connected.', 'helix' ), array( 'status' => 400 ) );
		}
		$res = self::token_request(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh,
			)
		);
		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			if ( is_array( $data ) && isset( $data['google'] ) && 'invalid_grant' === $data['google'] ) {
				self::store(
					array(
						'refresh'    => '',
						'last_error' => __( 'Google revoked access. Connect Search Console again.', 'helix' ),
					)
				);
			}
			return $res;
		}
		self::cache_token( $res );
		return $res['access_token'];
	}

	/**
	 * Authorised API call.
	 *
	 * @param string     $method GET|POST.
	 * @param string     $url    URL.
	 * @param array|null $body   JSON body.
	 * @return array|\WP_Error
	 */
	public static function api( $method, $url, $body = null ) {
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		$args = array(
			'method'  => $method,
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return new \WP_Error( 'helix_seo_http', __( 'Could not reach Google.', 'helix' ), array( 'status' => 502 ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
		if ( $code >= 400 ) {
			$msg = is_array( $data ) && isset( $data['error']['message'] ) ? sanitize_text_field( (string) $data['error']['message'] ) : 'HTTP ' . $code;
			if ( 401 === $code ) {
				delete_transient( self::TOKEN_TRANSIENT );
			}
			return new \WP_Error( 'helix_seo_google', $msg, array( 'status' => 403 === $code ? 403 : 502 ) );
		}
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Properties the account can see.
	 *
	 * @return array|\WP_Error
	 */
	public static function sites() {
		$res = self::api( 'GET', self::API . '/sites' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$out = array();
		foreach ( isset( $res['siteEntry'] ) ? (array) $res['siteEntry'] : array() as $e ) {
			$out[] = array(
				'url'        => isset( $e['siteUrl'] ) ? (string) $e['siteUrl'] : '',
				'permission' => isset( $e['permissionLevel'] ) ? (string) $e['permissionLevel'] : '',
			);
		}
		return $out;
	}

	/**
	 * Property in use (setting, else the stored one).
	 *
	 * @return string
	 */
	public static function property() {
		$s = self::stored();
		return (string) $s['property'];
	}

	/**
	 * Save the property.
	 *
	 * @param string $property sc-domain:example.com or https://example.com/.
	 * @return void
	 */
	public static function set_property( $property ) {
		$property = trim( (string) $property );
		if ( ! preg_match( '#^(sc-domain:[a-z0-9.\-]+|https?://\S+)$#i', $property ) ) {
			$property = '';
		}
		self::store( array( 'property' => $property ) );
	}

	/**
	 * Search Analytics query.
	 *
	 * @param array $body Request body.
	 * @return array|\WP_Error Rows.
	 */
	public static function search_analytics( array $body ) {
		$prop = self::property();
		if ( '' === $prop ) {
			return new \WP_Error( 'helix_seo_no_property', __( 'Choose a Search Console property first.', 'helix' ), array( 'status' => 400 ) );
		}
		$res = self::api( 'POST', self::API . '/sites/' . rawurlencode( $prop ) . '/searchAnalytics/query', $body );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return isset( $res['rows'] ) ? (array) $res['rows'] : array();
	}

	/**
	 * Sitemaps status.
	 *
	 * @return array|\WP_Error
	 */
	public static function sitemaps() {
		$prop = self::property();
		if ( '' === $prop ) {
			return new \WP_Error( 'helix_seo_no_property', __( 'Choose a Search Console property first.', 'helix' ), array( 'status' => 400 ) );
		}
		$res = self::api( 'GET', self::API . '/sites/' . rawurlencode( $prop ) . '/sitemaps' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$out = array();
		foreach ( isset( $res['sitemap'] ) ? (array) $res['sitemap'] : array() as $m ) {
			$submitted = 0;
			$indexed   = 0;
			foreach ( isset( $m['contents'] ) ? (array) $m['contents'] : array() as $c ) {
				$submitted += isset( $c['submitted'] ) ? (int) $c['submitted'] : 0;
				$indexed   += isset( $c['indexed'] ) ? (int) $c['indexed'] : 0;
			}
			$out[] = array(
				'path'          => isset( $m['path'] ) ? (string) $m['path'] : '',
				'last_submitted' => isset( $m['lastSubmitted'] ) ? (string) $m['lastSubmitted'] : '',
				'last_downloaded' => isset( $m['lastDownloaded'] ) ? (string) $m['lastDownloaded'] : '',
				'pending'       => ! empty( $m['isPending'] ),
				'is_index'      => ! empty( $m['isSitemapsIndex'] ),
				'warnings'      => isset( $m['warnings'] ) ? (int) $m['warnings'] : 0,
				'errors'        => isset( $m['errors'] ) ? (int) $m['errors'] : 0,
				'submitted'     => $submitted,
				'indexed'       => $indexed,
			);
		}
		return $out;
	}

	/**
	 * URL inspection for one URL of the property.
	 *
	 * @param string $url URL.
	 * @return array|\WP_Error
	 */
	public static function inspect( $url ) {
		$prop = self::property();
		if ( '' === $prop ) {
			return new \WP_Error( 'helix_seo_no_property', __( 'Choose a Search Console property first.', 'helix' ), array( 'status' => 400 ) );
		}
		$res = self::api(
			'POST',
			self::INSPECT_URL,
			array(
				'inspectionUrl' => $url,
				'siteUrl'       => $prop,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$r   = isset( $res['inspectionResult'] ) ? $res['inspectionResult'] : array();
		$idx = isset( $r['indexStatusResult'] ) ? $r['indexStatusResult'] : array();
		$mob = isset( $r['mobileUsabilityResult'] ) ? $r['mobileUsabilityResult'] : array();
		$rr  = isset( $r['richResultsResult'] ) ? $r['richResultsResult'] : array();
		$pick = function ( $a, $k ) {
			return isset( $a[ $k ] ) ? ( is_scalar( $a[ $k ] ) ? (string) $a[ $k ] : $a[ $k ] ) : '';
		};
		return array(
			'url'             => $url,
			'verdict'         => $pick( $idx, 'verdict' ),
			'coverage'        => $pick( $idx, 'coverageState' ),
			'robots'          => $pick( $idx, 'robotsTxtState' ),
			'indexing'        => $pick( $idx, 'indexingState' ),
			'fetch'           => $pick( $idx, 'pageFetchState' ),
			'last_crawl'      => $pick( $idx, 'lastCrawlTime' ),
			'crawled_as'      => $pick( $idx, 'crawledAs' ),
			'google_canonical' => $pick( $idx, 'googleCanonical' ),
			'user_canonical'  => $pick( $idx, 'userCanonical' ),
			'mobile'          => $pick( $mob, 'verdict' ),
			'rich_results'    => $pick( $rr, 'verdict' ),
			'link'            => $pick( $r, 'inspectionResultLink' ),
		);
	}

	/**
	 * Disconnect: revoke at Google (best effort) and forget tokens. Keeps the client and data.
	 *
	 * @return void
	 */
	public static function disconnect() {
		$s       = self::stored();
		$refresh = Secret::decrypt( $s['refresh'] );
		if ( '' !== $refresh ) {
			wp_remote_post(
				self::REVOKE_URL,
				array(
					'timeout'  => 8,
					'blocking' => false,
					'body'     => array( 'token' => $refresh ),
				)
			);
		}
		delete_transient( self::TOKEN_TRANSIENT );
		self::store(
			array(
				'refresh'      => '',
				'connected_at' => '',
			)
		);
		Events::emit( 'seo-suite.gsc_disconnected', 'info', __( 'Search Console disconnected', 'helix' ) );
	}

	/**
	 * Forget the client too (secret wiped).
	 *
	 * @return void
	 */
	public static function forget_client() {
		self::disconnect();
		self::store(
			array(
				'client_id'     => '',
				'client_secret' => '',
			)
		);
	}

	/**
	 * Date window ending 3 days ago (Search Console data settles after ~2–3 days).
	 *
	 * @param int $days   Length.
	 * @param int $offset Extra days back (previous period).
	 * @return array [ start, end ] Y-m-d.
	 */
	public static function window( $days, $offset = 0 ) {
		$end   = time() - ( 3 + $offset ) * DAY_IN_SECONDS;
		$start = $end - ( $days - 1 ) * DAY_IN_SECONDS;
		return array( gmdate( 'Y-m-d', $start ), gmdate( 'Y-m-d', $end ) );
	}

	/**
	 * Steps of a sync: 6 report steps, then one step per keyword.
	 *
	 * @return array
	 */
	private static function steps() {
		$steps = array();
		foreach ( self::RANGES as $r ) {
			foreach ( self::DIMENSIONS as $d ) {
				$steps[] = array( 'report', $r, $d );
			}
		}
		foreach ( Keywords::ids() as $id ) {
			$steps[] = array( 'keyword', $id );
		}
		return $steps;
	}

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Step index.
	 * @param array $args     Args.
	 * @param float $deadline Deadline.
	 * @return array
	 */
	public static function handle_job( $cursor, array $args, $deadline ) {
		$steps = self::steps();
		$i     = (int) $cursor;
		$total = count( $steps );
		while ( $i < $total && microtime( true ) < $deadline - 3 ) {
			$step = $steps[ $i ];
			$ok   = 'report' === $step[0] ? self::sync_report( $step[1], $step[2] ) : Keywords::sync_one( (int) $step[1] );
			if ( is_wp_error( $ok ) ) {
				self::store( array( 'last_error' => $ok->get_error_message() ) );
				Events::emit( 'seo-suite.gsc_sync_failed', 'medium', __( 'Search Console sync failed', 'helix' ), array( 'error' => $ok->get_error_message() ) );
				return array(
					'cursor'   => $i,
					'done'     => true,
					'progress' => $i,
					'total'    => $total,
					'message'  => $ok->get_error_message(),
					'result'   => array( 'error' => $ok->get_error_code() ),
				);
			}
			++$i;
		}
		$done = $i >= $total;
		if ( $done ) {
			self::store(
				array(
					'last_sync'  => gmdate( 'c' ),
					'last_error' => '',
				)
			);
			Keywords::alerts( Feature::$instance ? (float) Feature::$instance->setting( 'rank_alert_delta', 3 ) : 3.0 );
			Events::emit( 'seo-suite.gsc_synced', 'info', __( 'Search Console data updated', 'helix' ), array( 'steps' => $total ) );
		}
		return array(
			'cursor'   => $i,
			'done'     => $done,
			'progress' => $i,
			'total'    => $total,
			'message'  => $done ? __( 'Search Console data updated.', 'helix' ) : sprintf( /* translators: 1: step, 2: total */ __( 'Fetching report %1$d of %2$d…', 'helix' ), $i + 1, $total ),
			'result'   => null,
		);
	}

	/**
	 * Pull one range × dimension (current and previous period) into seo_gsc_rows.
	 *
	 * @param int    $days Range.
	 * @param string $dim  query|page.
	 * @return true|\WP_Error
	 */
	private static function sync_report( $days, $dim ) {
		global $wpdb;
		list( $s, $e )   = self::window( $days );
		list( $ps, $pe ) = self::window( $days, $days );
		$cur             = self::search_analytics(
			array(
				'startDate'  => $s,
				'endDate'    => $e,
				'dimensions' => array( $dim ),
				'rowLimit'   => self::ROW_LIMIT,
			)
		);
		if ( is_wp_error( $cur ) ) {
			return $cur;
		}
		$prev = self::search_analytics(
			array(
				'startDate'  => $ps,
				'endDate'    => $pe,
				'dimensions' => array( $dim ),
				'rowLimit'   => self::ROW_LIMIT,
			)
		);
		if ( is_wp_error( $prev ) ) {
			return $prev;
		}
		$pmap = array();
		foreach ( $prev as $r ) {
			$k          = isset( $r['keys'][0] ) ? (string) $r['keys'][0] : '';
			$pmap[ $k ] = $r;
		}
		$table = $wpdb->prefix . 'hlx_seo_gsc_rows';
		$now   = current_time( 'mysql', true );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE range_days = %d AND dimension = %s", $days, $dim ) ); // phpcs:ignore WordPress.DB.PreparedSQL
		$seen = array();
		foreach ( array_merge( $cur, array_values( $pmap ) ) as $idx => $r ) {
			$k = isset( $r['keys'][0] ) ? substr( (string) $r['keys'][0], 0, 700 ) : '';
			if ( '' === $k || isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ] = true;
			$is_cur     = $idx < count( $cur );
			$p          = isset( $pmap[ $k ] ) ? $pmap[ $k ] : null;
			$wpdb->insert(
				$table,
				array(
					'range_days'       => $days,
					'dimension'        => $dim,
					'item_hash'        => md5( $k ),
					'item'             => $k,
					'clicks'           => $is_cur ? (int) $r['clicks'] : 0,
					'impressions'      => $is_cur ? (int) $r['impressions'] : 0,
					'ctr'              => $is_cur ? round( (float) $r['ctr'], 4 ) : 0,
					'position'         => $is_cur ? round( (float) $r['position'], 2 ) : 0,
					'prev_clicks'      => $p ? (int) $p['clicks'] : 0,
					'prev_impressions' => $p ? (int) $p['impressions'] : 0,
					'prev_position'    => $p ? round( (float) $p['position'], 2 ) : 0,
					'synced_at'        => $now,
				)
			);
		}
		return true;
	}

	/**
	 * Report rows from the last sync.
	 *
	 * @param int    $days  Range.
	 * @param string $dim   query|page.
	 * @param string $view  top|winners|losers|low_ctr.
	 * @param int    $limit Limit.
	 * @param string $q     Search.
	 * @return array
	 */
	public static function rows( $days, $dim, $view, $limit = 50, $q = '' ) {
		global $wpdb;
		$table = $wpdb->prefix . 'hlx_seo_gsc_rows';
		$where = $wpdb->prepare( 'range_days = %d AND dimension = %s', (int) $days, $dim );
		if ( '' !== $q ) {
			$where .= $wpdb->prepare( ' AND item LIKE %s', '%' . $wpdb->esc_like( $q ) . '%' );
		}
		switch ( $view ) {
			case 'winners':
				$sql = "SELECT *, (CAST(clicks AS SIGNED) - CAST(prev_clicks AS SIGNED)) AS delta FROM $table WHERE $where AND clicks > prev_clicks ORDER BY delta DESC LIMIT %d";
				break;
			case 'losers':
				$sql = "SELECT *, (CAST(clicks AS SIGNED) - CAST(prev_clicks AS SIGNED)) AS delta FROM $table WHERE $where AND prev_clicks > clicks ORDER BY delta ASC LIMIT %d";
				break;
			case 'low_ctr':
				// Plenty of impressions, a first-page position, and a CTR under half the typical rate.
				$sql = "SELECT *, 0 AS delta FROM $table WHERE $where AND impressions >= 100 AND position > 0 AND position <= 15 AND ctr < 0.02 ORDER BY impressions DESC LIMIT %d";
				break;
			default:
				$sql = "SELECT *, (CAST(clicks AS SIGNED) - CAST(prev_clicks AS SIGNED)) AS delta FROM $table WHERE $where AND (clicks > 0 OR impressions > 0) ORDER BY clicks DESC, impressions DESC LIMIT %d";
		}
		$wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, (int) $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->suppress_errors( false );
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'item'             => (string) $r['item'],
				'clicks'           => (int) $r['clicks'],
				'impressions'      => (int) $r['impressions'],
				'ctr'              => (float) $r['ctr'],
				'position'         => (float) $r['position'],
				'prev_clicks'      => (int) $r['prev_clicks'],
				'prev_impressions' => (int) $r['prev_impressions'],
				'prev_position'    => (float) $r['prev_position'],
				'delta'            => (int) $r['delta'],
			);
		}
		return $out;
	}

	/**
	 * Totals for a range (sum of the stored top rows: an estimate when there are more than 1,000).
	 *
	 * @param int $days Range.
	 * @return array
	 */
	public static function totals( $days ) {
		global $wpdb;
		$table = $wpdb->prefix . 'hlx_seo_gsc_rows';
		$wpdb->suppress_errors( true );
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, SUM(clicks) AS clicks, SUM(impressions) AS impressions, SUM(prev_clicks) AS prev_clicks, SUM(prev_impressions) AS prev_impressions, SUM(position * impressions) / NULLIF(SUM(impressions), 0) AS position FROM $table WHERE range_days = %d AND dimension = 'page'", (int) $days ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
		$wpdb->suppress_errors( false );
		$clicks = $r ? (int) $r['clicks'] : 0;
		$impr   = $r ? (int) $r['impressions'] : 0;
		return array(
			'rows'             => $r ? (int) $r['n'] : 0,
			'clicks'           => $clicks,
			'impressions'      => $impr,
			'ctr'              => $impr ? round( $clicks / $impr, 4 ) : 0,
			'position'         => $r && null !== $r['position'] ? round( (float) $r['position'], 1 ) : 0,
			'prev_clicks'      => $r ? (int) $r['prev_clicks'] : 0,
			'prev_impressions' => $r ? (int) $r['prev_impressions'] : 0,
			'capped'           => $r && (int) $r['n'] >= self::ROW_LIMIT,
		);
	}

	/**
	 * Pages losing clicks (28 days vs the 28 before), for findings.
	 *
	 * @param int $ratio Minimum drop in percent.
	 * @return array
	 */
	public static function losing_pages( $ratio = 30 ) {
		$out = array();
		foreach ( self::rows( 28, 'page', 'losers', 200 ) as $r ) {
			if ( $r['prev_clicks'] >= 20 && ( $r['prev_clicks'] - $r['clicks'] ) / max( 1, $r['prev_clicks'] ) * 100 >= $ratio ) {
				$out[] = $r;
			}
		}
		return array_slice( $out, 0, 20 );
	}

	/**
	 * Notify managers once per day about a sync-level event.
	 *
	 * @param string $title Title.
	 * @param string $body  Body.
	 * @param string $key   Dedupe key.
	 * @return void
	 */
	public static function notify( $title, $body, $key ) {
		Notifications::add(
			array(
				'type'     => 'seo-suite',
				'severity' => 'medium',
				'title'    => $title,
				'body'     => $body,
				'link'     => admin_url( 'admin.php?page=helix&p=/seo-suite&tab=keywords' ),
				'user_id'  => 0,
				'dedupe'   => $key,
			)
		);
	}
}
