<?php
/**
 * Security guard checks (runs against a real WordPress install with Helix active).
 *
 * Usage: php tests/integration/security-guards.php /path/to/wordpress/wp-load.php [--user=ID]
 *
 * Checks: every helix/v1 route refuses logged-out callers (except the public RUM ingest),
 * loopback cookies never leave this site's host, same-host-other-port URLs are refused by the
 * profiler, SEO crawler and Hub client, and background jobs respect cancellation and are
 * resumable. No email is sent, outbound HTTP is blocked except loopbacks, and every job row and
 * event this script creates is removed again.
 *
 * Exit code 0 = all assertions passed.
 *
 * @package Helix
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions, WordPress.Security.EscapeOutput, WordPress.DB.DirectDatabaseQuery

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$hlx_wp_load = '';
$hlx_user    = 0;
foreach ( array_slice( $argv, 1 ) as $hlx_arg ) {
	if ( 0 === strpos( $hlx_arg, '--user=' ) ) {
		$hlx_user = (int) substr( $hlx_arg, 7 );
	} else {
		$hlx_wp_load = $hlx_arg;
	}
}
if ( '' === $hlx_wp_load || ! is_file( $hlx_wp_load ) ) {
	fwrite( STDERR, "Pass the path to wp-load.php.\n" );
	exit( 2 );
}
require $hlx_wp_load;

add_filter( 'pre_wp_mail', '__return_false' );

$hlx_fail = 0;
$hlx_pass = 0;

/**
 * Assert.
 *
 * @param bool   $cond  Condition.
 * @param string $label Label.
 * @return void
 */
function hlx_sg_assert( $cond, $label ) {
	global $hlx_fail, $hlx_pass;
	if ( $cond ) {
		++$hlx_pass;
		echo "  ok    {$label}\n";
	} else {
		++$hlx_fail;
		echo "  FAIL  {$label}\n";
	}
}

use Helix\Helpers\Http;
use Helix\Core\Jobs;

echo "Permission callbacks (logged out)\n";
wp_set_current_user( 0 );
$hlx_public = array();
foreach ( rest_get_server()->get_routes( 'helix/v1' ) as $hlx_route => $hlx_handlers ) {
	if ( '/helix/v1' === $hlx_route ) {
		continue;
	}
	foreach ( $hlx_handlers as $hlx_h ) {
		$hlx_pc = isset( $hlx_h['permission_callback'] ) ? $hlx_h['permission_callback'] : null;
		if ( null === $hlx_pc ) {
			$hlx_public[] = $hlx_route;
			continue;
		}
		if ( is_string( $hlx_pc ) ) {
			if ( '/helix/v1/performance-lab/rum' !== $hlx_route ) {
				$hlx_public[] = $hlx_route;
			}
			continue;
		}
		if ( false !== strpos( $hlx_route, '/hub/child/' ) ) {
			continue; // Signed routes: covered by the hub smoke test (and would count rate-limit failures).
		}
		$hlx_methods = array_keys( $hlx_h['methods'] );
		if ( true === call_user_func( $hlx_pc, new WP_REST_Request( $hlx_methods[0], $hlx_route ) ) ) {
			$hlx_public[] = $hlx_route;
		}
	}
}
hlx_sg_assert( empty( $hlx_public ), 'no route is open to logged-out callers' . ( $hlx_public ? ': ' . implode( ', ', $hlx_public ) : '' ) );

echo "Host guards\n";
$hlx_home = wp_parse_url( home_url( '/' ) );
$hlx_host = $hlx_home['host'];
$hlx_port = isset( $hlx_home['port'] ) ? (int) $hlx_home['port'] : 0;
$hlx_other = 'http://' . $hlx_host . ':' . ( 3306 === $hlx_port ? 3307 : 3306 ) . '/';
hlx_sg_assert( Http::is_own_host( home_url( '/x' ) ), 'home URL is this site' );
hlx_sg_assert( ! Http::is_own_host( $hlx_other ), 'same host on another port is not this site' );
hlx_sg_assert( ! Http::is_own_host( 'https://example.com/' ), 'other host is not this site' );
$hlx_v = \Helix\Features\PerformanceLab\Runner::same_site_url( $hlx_other );
hlx_sg_assert( is_wp_error( $hlx_v ), 'profiler refuses another port' );
hlx_sg_assert( ! \Helix\Features\Audits\SeoCrawler::same_host( $hlx_other ), 'SEO crawler refuses another port' );
hlx_sg_assert( is_wp_error( \Helix\Features\Hub\Client::validate_url( $hlx_other ) ), 'Hub client refuses another port' );

// Cookies must never be sent to another host, even when a caller asks for an authenticated loopback.
$hlx_seen = array();
$hlx_spy  = static function ( $pre, $args, $url ) use ( &$hlx_seen ) {
	$hlx_seen[] = array(
		'url'     => $url,
		'cookies' => ! empty( $args['cookies'] ),
		'unsafe'  => ! empty( $args['reject_unsafe_urls'] ),
	);
	return array(
		'headers'  => array(),
		'body'     => '',
		'response' => array(
			'code'    => 204,
			'message' => 'No Content',
		),
		'cookies'  => array(),
	);
};
add_filter( 'pre_http_request', $hlx_spy, 10, 3 );
$_COOKIE['hlx_sg_probe'] = 'x';
Http::loopback( 'https://example.com/', array( 'authenticated' => true ) );
Http::loopback( home_url( '/' ), array( 'authenticated' => true ) );
Http::loopback( 'gopher://' . $hlx_host . '/' );
unset( $_COOKIE['hlx_sg_probe'] );
remove_filter( 'pre_http_request', $hlx_spy, 10 );
hlx_sg_assert( 3 === count( $hlx_seen ) && ! $hlx_seen[0]['cookies'], 'no cookies sent to another host' );
hlx_sg_assert( 3 === count( $hlx_seen ) && $hlx_seen[1]['cookies'], 'cookies still sent to this site' );
hlx_sg_assert( 3 === count( $hlx_seen ) && 0 === strpos( $hlx_seen[2]['url'], home_url( '/' ) ), 'a non-http loopback target stays a path on this site' );

echo "Jobs\n";
wp_set_current_user( $hlx_user ? $hlx_user : 1 );
Jobs::register(
	'sgtest',
	static function ( $cursor ) {
		$n = (int) $cursor + 1;
		return array(
			'cursor'   => $n,
			'done'     => $n >= 2,
			'progress' => $n,
			'total'    => 2,
		);
	}
);
$hlx_j1 = Jobs::start( 'sgtest' );
hlx_sg_assert( Jobs::start( 'sgtest' ) === $hlx_j1, 'single job is reused' );
hlx_sg_assert( (bool) wp_next_scheduled( Jobs::CRON_HOOK, array( $hlx_j1 ) ), 'job is scheduled' );
$hlx_s = Jobs::tick( $hlx_j1, 2 );
hlx_sg_assert( 'running' === $hlx_s['status'] && 1 === $hlx_s['progress'], 'first pass saves the cursor' );
$hlx_s = Jobs::tick( $hlx_j1, 2 );
hlx_sg_assert( 'done' === $hlx_s['status'] && ! wp_next_scheduled( Jobs::CRON_HOOK, array( $hlx_j1 ) ), 'second pass finishes and clears cron' );
$hlx_j2 = Jobs::start( 'sgtest' );
Jobs::cancel( $hlx_j2 );
$hlx_s = Jobs::tick( $hlx_j2, 2 );
hlx_sg_assert( 'cancelled' === $hlx_s['status'], 'a cancelled job stays cancelled' );

global $wpdb;
foreach ( array( $hlx_j1, $hlx_j2 ) as $hlx_j ) {
	wp_clear_scheduled_hook( Jobs::CRON_HOOK, array( $hlx_j ) );
	delete_transient( 'helix_job_lock_' . md5( $hlx_j ) );
	$wpdb->delete( Jobs::table(), array( 'id' => $hlx_j ) );
}
$hlx_events = \Helix\Core\Events::table();
$wpdb->query( $wpdb->prepare( "DELETE FROM {$hlx_events} WHERE type LIKE %s AND data LIKE %s", 'job.%', '%' . $wpdb->esc_like( 'sgtest-' ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

echo "\n{$hlx_pass} passed, {$hlx_fail} failed\n";
exit( $hlx_fail ? 1 : 0 );
