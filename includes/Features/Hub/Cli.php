<?php
/**
 * WP-CLI: wp helix hub list|add|remove|refresh|code.
 *
 * @package Helix
 */

namespace Helix\Features\Hub;

defined( 'ABSPATH' ) || exit;

/**
 * Manage Helix Hub sites from the command line.
 */
class Cli {

	/**
	 * List connected sites.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * [--status=<status>]
	 * : ok, error, revoked or pending.
	 *
	 * @subcommand list
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function list_( $args, $assoc ) {
		$page  = 1;
		$items = array();
		do {
			$res = Sites::query(
				array(
					'page'     => $page,
					'per_page' => 100,
					'status'   => isset( $assoc['status'] ) ? $assoc['status'] : '',
				)
			);
			foreach ( $res['items'] as $s ) {
				$items[] = array(
					'id'           => $s['id'],
					'name'         => $s['name'],
					'url'          => $s['url'],
					'status'       => $s['status'],
					'grade'        => $s['grade'] ? $s['grade'] : '-',
					'score'        => null === $s['score'] ? '-' : $s['score'],
					'critical'     => $s['issues']['critical'],
					'issues'       => $s['issues']['total'],
					'updates'      => $s['updates'],
					'vulns'        => $s['vulns'],
					'last_checked' => $s['last_checked'] ? $s['last_checked'] : 'never',
				);
			}
			++$page;
			$have = count( $items );
		} while ( $have < $res['total'] && $page < 1000 );

		$format = isset( $assoc['format'] ) ? $assoc['format'] : 'table';
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', wp_list_pluck( $items, 'id' ) ) );
			return;
		}
		if ( 'count' === $format ) {
			\WP_CLI::line( (string) count( $items ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $items, array( 'id', 'name', 'url', 'status', 'grade', 'score', 'critical', 'issues', 'updates', 'vulns', 'last_checked' ) );
	}

	/**
	 * Add a site from a pairing code.
	 *
	 * ## OPTIONS
	 *
	 * <code>
	 * : Pairing code from the child site (starts with HLX1.).
	 *
	 * [--name=<name>]
	 * : Display name (defaults to the child's site title).
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function add( $args, $assoc ) {
		$res = Service::add( $args[0], isset( $assoc['name'] ) ? $assoc['name'] : '' );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( $res->get_error_message() );
		}
		if ( ! empty( $res['warning'] ) ) {
			\WP_CLI::warning( $res['warning'] );
		}
		\WP_CLI::success( sprintf( 'Connected %s (id %d).', $res['name'], $res['id'] ) );
	}

	/**
	 * Remove a site.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Site id(s).
	 *
	 * @param array $args Args.
	 * @return void
	 */
	public function remove( $args ) {
		foreach ( $args as $id ) {
			$res = Service::remove( (int) $id );
			if ( is_wp_error( $res ) ) {
				\WP_CLI::warning( sprintf( '%d: %s', $id, $res->get_error_message() ) );
				continue;
			}
			\WP_CLI::success( sprintf( 'Removed site %d%s.', $id, $res['child_notified'] ? '' : ' (child was not notified)' ) );
		}
	}

	/**
	 * Refresh site summaries.
	 *
	 * ## OPTIONS
	 *
	 * [<id>...]
	 * : Site id(s).
	 *
	 * [--all]
	 * : Refresh every connected site.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function refresh( $args, $assoc ) {
		$ids = array_map( 'intval', $args );
		if ( ! empty( $assoc['all'] ) ) {
			$ids = Sites::due( 100000, -1 );
		}
		if ( ! $ids ) {
			\WP_CLI::error( 'Give one or more site ids, or --all.' );
		}
		$failed = 0;
		foreach ( $ids as $id ) {
			$res = Service::refresh( $id );
			if ( is_wp_error( $res ) ) {
				++$failed;
				\WP_CLI::warning( sprintf( '%d: %s', $id, $res->get_error_message() ) );
			} else {
				\WP_CLI::log( sprintf( '%d %s: grade %s, score %s', $id, $res['name'], $res['grade'] ? $res['grade'] : '-', null === $res['score'] ? '-' : $res['score'] ) );
			}
		}
		if ( $failed ) {
			\WP_CLI::warning( sprintf( '%d of %d failed.', $failed, count( $ids ) ) );
		} else {
			\WP_CLI::success( sprintf( 'Refreshed %d site(s).', count( $ids ) ) );
		}
	}

	/**
	 * Generate a pairing code for this site (child role).
	 *
	 * ## OPTIONS
	 *
	 * [--label=<label>]
	 * : Label for the connected hubs list.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 * @return void
	 */
	public function code( $args, $assoc ) {
		$res = ChildKeys::issue( isset( $assoc['label'] ) ? $assoc['label'] : 'WP-CLI' );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( $res->get_error_message() );
		}
		\WP_CLI::line( $res['code'] );
		\WP_CLI::log( sprintf( 'Valid until %s UTC.', gmdate( 'Y-m-d H:i', $res['expires'] ) ) );
	}
}
