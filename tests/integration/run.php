<?php
/**
 * Helix integration harness (runs against a real WordPress install).
 *
 * Usage: php tests/integration/run.php /path/to/wordpress/wp-load.php [--user=ID] [--quick]
 *
 * It runs a FULL scan (all modules) through the REST API exactly like the admin UI does
 * (POST /scans, then POST /scans/{id}/step until finished), runs it a second time and then
 * exercises overview, issues, snapshots, compare, report downloads (all four formats, captured
 * in memory) and access control. It never sends email (wp_mail is short-circuited), never
 * changes site settings and only writes to the plugin's own hlx_* tables.
 *
 * Exit code 0 = all assertions passed.
 *
 * @package Helix
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions, WordPress.Security.EscapeOutput, WordPress.DB.DirectDatabaseQuery, WordPress.PHP.DiscouragedPHPFunctions

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$hlx_args    = array_slice( $argv, 1 );
$hlx_wp_load = '';
$hlx_user    = 0;
$hlx_quick   = false;
foreach ( $hlx_args as $hlx_arg ) {
	if ( 0 === strpos( $hlx_arg, '--user=' ) ) {
		$hlx_user = (int) substr( $hlx_arg, 7 );
	} elseif ( '--quick' === $hlx_arg ) {
		$hlx_quick = true;
	} else {
		$hlx_wp_load = $hlx_arg;
	}
}
if ( '' === $hlx_wp_load ) {
	$hlx_wp_load = getenv( 'HELIX_WP_LOAD' ) ? getenv( 'HELIX_WP_LOAD' ) : '';
}
if ( '' === $hlx_wp_load || ! is_file( $hlx_wp_load ) ) {
	fwrite( STDERR, "Pass the path to wp-load.php as the first argument (or set HELIX_WP_LOAD).\n" );
	exit( 2 );
}

$_SERVER['HTTP_HOST']   = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : 'localhost';
$_SERVER['REQUEST_URI'] = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';

require $hlx_wp_load;
require_once ABSPATH . 'wp-admin/includes/admin.php';

/**
 * Tiny assertion collector.
 */
final class Hlx_Integration {
	/** @var int */
	public static $pass = 0;
	/** @var string[] */
	public static $fail = array();
	/** @var string[] */
	public static $notes = array();

	/**
	 * Assert.
	 *
	 * @param bool   $cond  Condition.
	 * @param string $label Label.
	 * @param string $extra Extra info on failure.
	 */
	public static function ok( $cond, $label, $extra = '' ) {
		if ( $cond ) {
			++self::$pass;
			echo '  ok   ' . $label . "\n";
		} else {
			self::$fail[] = $label . ( '' !== $extra ? ' — ' . $extra : '' );
			echo '  FAIL ' . $label . ( '' !== $extra ? ' — ' . $extra : '' ) . "\n";
		}
	}

	/**
	 * Note.
	 *
	 * @param string $text Text.
	 */
	public static function note( $text ) {
		self::$notes[] = $text;
		echo '  note ' . $text . "\n";
	}
}

/**
 * REST call helper.
 *
 * @param string $method Method.
 * @param string $route  Route below /helix/v1.
 * @param array  $params Params (query for GET, body otherwise).
 * @return WP_REST_Response
 */
function hlx_rest( $method, $route, array $params = array() ) {
	$request = new WP_REST_Request( $method, '/helix/v1' . $route );
	if ( 'GET' === $method ) {
		$request->set_query_params( $params );
	} else {
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );
	}
	$response = rest_do_request( $request );
	return $response;
}

/**
 * Response data helper.
 *
 * @param WP_REST_Response $r Response.
 * @return mixed
 */
function hlx_data( $r ) {
	return rest_get_server()->response_to_data( $r, false );
}

/**
 * Run a scan through REST until it finishes.
 *
 * @param array|string $modules Modules.
 * @param string       $type    Type.
 * @param int          $limit   Seconds.
 * @return array [ progress, steps, seconds ]
 */
function hlx_run_scan( $modules, $type, $limit = 900 ) {
	$start = microtime( true );
	$r     = hlx_rest( 'POST', '/scans', array( 'modules' => $modules, 'type' => $type ) );
	$p     = hlx_data( $r );
	if ( $r->get_status() >= 300 || empty( $p['scan_id'] ) ) {
		return array( $p, 0, 0, $r->get_status() );
	}
	$steps = 0;
	$slow  = 0;
	while ( empty( $p['finished'] ) && ( microtime( true ) - $start ) < $limit ) {
		$t0 = microtime( true );
		$r  = hlx_rest( 'POST', '/scans/' . (int) $p['scan_id'] . '/step' );
		$p  = hlx_data( $r );
		++$steps;
		$dt = microtime( true ) - $t0;
		if ( $dt > 12 ) {
			++$slow;
		}
		if ( $r->get_status() >= 300 ) {
			break;
		}
		echo "\r    step {$steps}: {$p['done']}/{$p['total']} (" . round( $dt, 1 ) . 's)        ';
	}
	echo "\n";
	return array( $p, $steps, microtime( true ) - $start, $r->get_status(), $slow );
}

global $wpdb;

// Never send email from this harness.
$GLOBALS['hlx_mail_calls'] = 0;
add_filter(
	'pre_wp_mail',
	static function () {
		++$GLOBALS['hlx_mail_calls'];
		return false;
	},
	PHP_INT_MAX
);

if ( ! $hlx_user ) {
	$hlx_admins = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	$hlx_user   = $hlx_admins ? (int) $hlx_admins[0] : 1;
}
wp_set_current_user( $hlx_user );

$settings_before = get_option( 'helix_settings' );

echo "Helix integration harness — WordPress " . get_bloginfo( 'version' ) . ', PHP ' . PHP_VERSION . "\n";
echo "Plugin version: " . ( defined( 'HELIX_VERSION' ) ? HELIX_VERSION : '?' ) . "\n\n";

echo "[1] Activation and tables\n";
Hlx_Integration::ok( defined( 'HELIX_VERSION' ), 'plugin loaded' );
foreach ( array( 'snapshots', 'issues', 'snapshot_issues', 'scan_logs', 'events', 'notifications', 'sequences', 'share_tokens' ) as $t ) {
	$name = $wpdb->prefix . 'hlx_' . $t;
	Hlx_Integration::ok( $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ), "table {$name} exists" );
}

echo "\n[2] Modules\n";
$mods = hlx_data( hlx_rest( 'GET', '/modules' ) );
Hlx_Integration::ok( is_array( $mods ) && 15 === count( $mods ), '15 modules registered', is_array( $mods ) ? (string) count( $mods ) : 'not a list' );
$total_checks = 0;
foreach ( (array) $mods as $m ) {
	$total_checks += count( $m['checks'] );
}
echo "    {$total_checks} checks in total\n";

$running = Helix\Diagnostics\ScanManager::running();
if ( $running ) {
	Hlx_Integration::note( 'a scan was already running (#' . $running['id'] . '); cancelling it so the harness can start' );
	Helix\Diagnostics\ScanManager::cancel( (int) $running['id'] );
}

echo "\n[3] Full scan #1 through REST\n";
list( $p1, $steps1, $secs1, $code1, $slow1 ) = hlx_run_scan( 'all', 'full' );
Hlx_Integration::ok( ! empty( $p1['finished'] ) && 'complete' === $p1['status'], 'full scan 1 finished (complete)', 'status ' . ( isset( $p1['status'] ) ? $p1['status'] : $code1 ) );
echo '    ' . $steps1 . ' steps, ' . round( $secs1, 1 ) . " s\n";
Hlx_Integration::ok( isset( $p1['total'] ) && (int) $p1['total'] === $total_checks, 'all checks queued', isset( $p1['total'] ) ? $p1['total'] . ' vs ' . $total_checks : '' );
Hlx_Integration::ok( 0 === $slow1, 'no step took longer than 12 s', $slow1 . ' slow steps' );
$snap1 = isset( $p1['snapshot_id'] ) ? (int) $p1['snapshot_id'] : 0;

$detail1 = hlx_data( hlx_rest( 'GET', '/snapshots/' . $snap1 ) );
$errors  = array();
foreach ( (array) ( isset( $detail1['results'] ) ? $detail1['results'] : array() ) as $res ) {
	if ( 'error' === $res['status'] ) {
		$errors[] = $res['module'] . '.' . $res['check'] . ': ' . $res['message'];
	}
}
Hlx_Integration::ok( empty( $errors ), 'no check ended with status error', implode( ' | ', $errors ) );
Hlx_Integration::ok( isset( $detail1['results'] ) && count( $detail1['results'] ) === $total_checks, 'every check has a stored result', isset( $detail1['results'] ) ? (string) count( $detail1['results'] ) : '' );
Hlx_Integration::ok( ! empty( $detail1['number'] ) && preg_match( '/^HLX-SNP-\d{6}$/', $detail1['number'] ), 'snapshot number assigned', isset( $detail1['number'] ) ? (string) $detail1['number'] : '' );
Hlx_Integration::ok( isset( $detail1['score'] ) && is_numeric( $detail1['score'] ), 'health score stored', isset( $detail1['score'] ) ? (string) $detail1['score'] : '' );

$t_issues = $wpdb->prefix . 'hlx_issues';
$dup_num  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT number FROM {$t_issues} GROUP BY number HAVING COUNT(*) > 1) d" );
$dup_fp   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT fingerprint FROM {$t_issues} GROUP BY fingerprint HAVING COUNT(*) > 1) d" );
Hlx_Integration::ok( 0 === $dup_num, 'issue numbers are unique' );
Hlx_Integration::ok( 0 === $dup_fp, 'issue fingerprints are unique' );
$bad_num = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t_issues} WHERE number NOT REGEXP '^HLX-(ERR|SEC|PRF|CMP|DB|BUG|REC)-[0-9]{6}$'" );
Hlx_Integration::ok( 0 === $bad_num, 'issue numbers follow HLX-TYPE-000000' );

// Data leakage: nothing sensitive in stored results.
$raw = (string) $wpdb->get_var( $wpdb->prepare( "SELECT CONCAT(IFNULL(results,''), IFNULL(environment,''), IFNULL(summary,'')) FROM {$wpdb->prefix}hlx_snapshots WHERE id = %d", $snap1 ) );
$raw .= (string) $wpdb->get_var( "SELECT GROUP_CONCAT(CONCAT(IFNULL(description,''), IFNULL(evidence,''), IFNULL(recommendation,''), IFNULL(source,'')) SEPARATOR ' ') FROM {$t_issues}" );
$leaks = array();
if ( defined( 'DB_PASSWORD' ) && strlen( DB_PASSWORD ) >= 4 && false !== strpos( $raw, DB_PASSWORD ) ) {
	$leaks[] = 'DB_PASSWORD';
}
foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $c ) {
	if ( defined( $c ) && strlen( constant( $c ) ) > 8 && false !== strpos( $raw, constant( $c ) ) ) {
		$leaks[] = $c;
	}
}
$abs = rtrim( str_replace( '\\', '/', ABSPATH ), '/' );
if ( strlen( $abs ) > 3 && ( false !== strpos( str_replace( '\\\\', '/', str_replace( '\\/', '/', $raw ) ), $abs ) ) ) {
	$leaks[] = 'absolute ABSPATH';
}
Hlx_Integration::ok( empty( $leaks ), 'no secrets or absolute paths stored', implode( ', ', $leaks ) );

echo "\n[4] Full scan #2 (re-scan must not duplicate issues)\n";
$count_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t_issues}" );
if ( $hlx_quick ) {
	list( $p2, $steps2, $secs2 ) = hlx_run_scan( array( 'config', 'database' ), 'custom' );
} else {
	list( $p2, $steps2, $secs2 ) = hlx_run_scan( 'all', 'full' );
}
Hlx_Integration::ok( ! empty( $p2['finished'] ) && 'complete' === $p2['status'], 'scan 2 finished (complete)' );
echo '    ' . $steps2 . ' steps, ' . round( $secs2, 1 ) . " s\n";
$snap2       = isset( $p2['snapshot_id'] ) ? (int) $p2['snapshot_id'] : 0;
$count_after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t_issues}" );
$new2        = isset( $p2['sync']['new'] ) ? (int) $p2['sync']['new'] : -1;
if ( $new2 > 0 ) {
	$titles = $wpdb->get_col( $wpdb->prepare( "SELECT CONCAT(number, ' ', title) FROM {$t_issues} WHERE first_snapshot_id = %d", $snap2 ) );
	Hlx_Integration::note( 'scan 2 found new issues (timing-dependent findings can legitimately appear): ' . implode( '; ', $titles ) );
}
Hlx_Integration::ok( $count_after - $count_before === max( 0, $new2 ), 'issue count grows only by genuinely new findings', $count_before . ' -> ' . $count_after . ', new ' . $new2 );
$persist = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}hlx_snapshot_issues a JOIN {$wpdb->prefix}hlx_snapshot_issues b ON a.issue_id = b.issue_id WHERE a.snapshot_id = %d AND b.snapshot_id = %d", $snap1, $snap2 ) );
$in1     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}hlx_snapshot_issues WHERE snapshot_id = %d", $snap1 ) );
echo "    {$persist} of {$in1} issues of scan 1 were re-detected in scan 2 under the same record\n";
Hlx_Integration::ok( $in1 === 0 || $persist > 0, 'recurring issues reuse their records' );
$dup_fp = (int) $wpdb->get_var( "SELECT COUNT(*) FROM (SELECT fingerprint FROM {$t_issues} GROUP BY fingerprint HAVING COUNT(*) > 1) d" );
Hlx_Integration::ok( 0 === $dup_fp, 'fingerprints still unique after re-scan' );
$second_open = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t_issues} WHERE last_snapshot_id = %d AND detection_count >= 2 AND status = 'new'", $snap2 ) );
Hlx_Integration::ok( 0 === $second_open, 'issues detected twice moved from new to open' );

echo "\n[5] Overview, issues, snapshots, compare\n";
$r  = hlx_rest( 'GET', '/overview' );
$ov = hlx_data( $r );
Hlx_Integration::ok( 200 === $r->get_status() && isset( $ov['health']['score'], $ov['categories'], $ov['cards'], $ov['site'] ), 'GET /overview shape' );
Hlx_Integration::ok( isset( $ov['categories'] ) && 15 === count( $ov['categories'] ), 'overview lists 15 categories' );
Hlx_Integration::ok( isset( $ov['latest']['id'] ) && (int) $ov['latest']['id'] === $snap2, 'overview latest = scan 2' );

$r  = hlx_rest( 'GET', '/issues', array( 'per_page' => 100 ) );
$is = hlx_data( $r );
Hlx_Integration::ok( 200 === $r->get_status() && isset( $is['items'], $is['total'], $is['pages'] ), 'GET /issues list shape' );
if ( ! empty( $is['items'] ) ) {
	$first = $is['items'][0];
	$r     = hlx_rest( 'GET', '/issues/' . (int) $first['id'] );
	$one   = hlx_data( $r );
	Hlx_Integration::ok( 200 === $r->get_status() && ! empty( $one['snapshots'] ), 'GET /issues/{id} with snapshot history' );
	$r = hlx_rest( 'GET', '/issues', array( 'search' => $first['number'] ) );
	$s = hlx_data( $r );
	Hlx_Integration::ok( isset( $s['total'] ) && $s['total'] >= 1, 'search by issue number' );
	$r = hlx_rest( 'GET', '/issues', array( 'severity' => $first['severity'] ) );
	Hlx_Integration::ok( 200 === $r->get_status(), 'filter by severity' );
	$r = hlx_rest( 'GET', '/issues', array( 'orderby' => 'number; DROP TABLE x' ) );
	Hlx_Integration::ok( 400 === $r->get_status(), 'orderby injection rejected' );
	// Status change round trip (restored afterwards).
	$old = $one['status'];
	$r   = hlx_rest( 'PATCH', '/issues/' . (int) $first['id'], array( 'status' => 'investigating', 'note' => 'integration test' ) );
	$pp  = hlx_data( $r );
	Hlx_Integration::ok( 200 === $r->get_status() && 'investigating' === $pp['status'], 'PATCH /issues/{id} status' );
	$r = hlx_rest( 'PATCH', '/issues/' . (int) $first['id'], array( 'status' => $old, 'note' => 'integration test restore' ) );
	Hlx_Integration::ok( 200 === $r->get_status(), 'status restored' );
	$r = hlx_rest( 'PATCH', '/issues/' . (int) $first['id'], array( 'status' => "open' OR 1=1" ) );
	Hlx_Integration::ok( 400 === $r->get_status(), 'invalid status rejected' );
} else {
	Hlx_Integration::note( 'no issues on this site — issue detail checks skipped' );
}

$r  = hlx_rest( 'GET', '/snapshots', array( 'per_page' => 5 ) );
$sl = hlx_data( $r );
Hlx_Integration::ok( 200 === $r->get_status() && isset( $sl['items'] ) && count( $sl['items'] ) >= 2, 'GET /snapshots list' );
$r  = hlx_rest( 'GET', '/snapshots/compare', array( 'a' => $snap1, 'b' => $snap2 ) );
$cp = hlx_data( $r );
Hlx_Integration::ok( 200 === $r->get_status() && isset( $cp['a'], $cp['b'], $cp['new'], $cp['resolved'], $cp['software'] ), 'GET /snapshots/compare shape' );
Hlx_Integration::ok( isset( $cp['score_change'] ) && is_numeric( $cp['score_change'] ), 'compare score_change' );

echo "\n[6] Report downloads (captured, nothing written to disk)\n";
add_filter( 'helix_download_exit', '__return_false' );
add_filter( 'helix_download_clean_buffers', '__return_false' );
$expect = array(
	'pdf'  => 'application/pdf',
	'json' => 'application/json',
	'csv'  => 'text/csv',
	'txt'  => 'text/plain',
);
foreach ( $expect as $fmt => $mime ) {
	$r   = hlx_rest( 'POST', '/reports', array( 'snapshot_id' => $snap2, 'format' => $fmt ) );
	$rep = hlx_data( $r );
	Hlx_Integration::ok( 200 === $r->get_status() && ! empty( $rep['url'] ), "POST /reports {$fmt} returns a URL" );
	if ( empty( $rep['url'] ) ) {
		continue;
	}
	$q = array();
	wp_parse_str( (string) wp_parse_url( $rep['url'], PHP_URL_QUERY ), $q );
	$_GET     = $q;
	$_REQUEST = $q;
	ob_start();
	Helix\Security\SecureDownload::handle();
	$body    = ob_get_clean();
	$headers = Helix\Security\SecureDownload::last_headers();
	$ctype   = isset( $headers['Content-Type'] ) ? $headers['Content-Type'] : '';
	Hlx_Integration::ok( 0 === strpos( $ctype, $mime ), "{$fmt} content-type {$mime}", $ctype );
	Hlx_Integration::ok( strlen( $body ) > 200, "{$fmt} body not empty", (string) strlen( $body ) );
	if ( 'pdf' === $fmt ) {
		Hlx_Integration::ok( 0 === strpos( $body, '%PDF-1.' ) && false !== strpos( $body, '%%EOF' ), 'PDF header and trailer' );
	} elseif ( 'json' === $fmt ) {
		$dec = json_decode( $body, true );
		Hlx_Integration::ok( is_array( $dec ), 'JSON decodes' );
	}
	if ( defined( 'DB_PASSWORD' ) && strlen( DB_PASSWORD ) >= 4 ) {
		Hlx_Integration::ok( false === strpos( $body, DB_PASSWORD ), "{$fmt} has no DB password" );
	}
	Hlx_Integration::ok( false === strpos( str_replace( array( '\\/', '\\\\' ), '/', $body ), $abs ), "{$fmt} has no absolute ABSPATH" );
}
$_GET     = array();
$_REQUEST = array();

echo "\n[7] Access control\n";
add_filter(
	'wp_die_handler',
	static function () {
		return static function ( $message, $title = '', $args = array() ) {
			throw new RuntimeException( 'wp_die:' . ( isset( $args['response'] ) ? $args['response'] : 500 ) );
		};
	}
);
// Bad nonce for download.
$_GET = array(
	'action'   => 'helix_download',
	'snapshot' => $snap2,
	'format'   => 'pdf',
	'_wpnonce' => 'abc123',
);
$code = 0;
try {
	ob_start();
	Helix\Security\SecureDownload::handle();
	ob_end_clean();
} catch ( RuntimeException $e ) {
	ob_end_clean();
	$code = (int) substr( $e->getMessage(), 7 );
}
Hlx_Integration::ok( 403 === $code, 'download with a bad nonce is refused (403)', (string) $code );

wp_set_current_user( 0 );
foreach ( array( array( 'GET', '/overview' ), array( 'GET', '/issues' ), array( 'GET', '/snapshots' ), array( 'GET', '/settings' ), array( 'POST', '/scans' ), array( 'POST', '/reports' ), array( 'GET', '/monitoring' ) ) as $c ) {
	$params = 'POST' === $c[0] && '/reports' === $c[1] ? array( 'snapshot_id' => $snap2, 'format' => 'pdf' ) : ( '/scans' === $c[1] ? array( 'modules' => 'all' ) : array() );
	$r      = hlx_rest( $c[0], $c[1], $params );
	Hlx_Integration::ok( 401 === $r->get_status(), "logged out {$c[0]} {$c[1]} → 401", (string) $r->get_status() );
}
$_GET = array(
	'snapshot' => $snap2,
	'format'   => 'pdf',
	'_wpnonce' => wp_create_nonce( 'x' ),
);
$code = 0;
try {
	ob_start();
	Helix\Security\SecureDownload::handle();
	ob_end_clean();
} catch ( RuntimeException $e ) {
	ob_end_clean();
	$code = (int) substr( $e->getMessage(), 7 );
}
Hlx_Integration::ok( 403 === $code, 'logged-out download refused (403)', (string) $code );
$_GET = array();
wp_set_current_user( $hlx_user );

echo "\n[8] Side effects\n";
Hlx_Integration::ok( 0 === $GLOBALS['hlx_mail_calls'], 'wp_mail was never called', (string) $GLOBALS['hlx_mail_calls'] );
Hlx_Integration::ok( get_option( 'helix_settings' ) === $settings_before, 'settings unchanged' );

echo "\n" . Hlx_Integration::$pass . ' passed, ' . count( Hlx_Integration::$fail ) . " failed\n";
foreach ( Hlx_Integration::$fail as $f ) {
	echo ' - ' . $f . "\n";
}
echo 'Snapshots kept: #' . $snap1 . ', #' . $snap2 . "\n";
exit( empty( Hlx_Integration::$fail ) ? 0 : 1 );
