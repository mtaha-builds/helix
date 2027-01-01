<?php
/**
 * Create a staging copy: measure, check space, copy tables, write config, copy files.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

use Helix\Core\Events;
use Helix\Core\Notifications;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- files written inside the staging folder Helix creates.

/**
 * Job handler for staging_build.
 *
 * Order matters for safety: the tables are copied before wp-config.php is written, and
 * wp-config.php is written before WordPress files arrive, so a half-built copy can never show
 * the WordPress installer to a visitor.
 */
final class Builder {

	/**
	 * Marker file in the staging root (PHP so it is never served as text).
	 */
	const MARKER = '.helix-staging.php';

	/**
	 * Validate and start a build.
	 *
	 * @param string $name            Name.
	 * @param bool   $include_uploads Copy the media library.
	 * @return array|\WP_Error { job, site }
	 */
	public static function start( $name, $include_uploads ) {
		$blockers = Preflight::blockers();
		if ( $blockers ) {
			return new \WP_Error( 'helix_staging_unavailable', $blockers[0]['body'], array( 'status' => 409 ) );
		}
		$cfg = Ops::settings();
		if ( empty( $cfg['opt_in'] ) ) {
			return new \WP_Error( 'helix_staging_opt_in', __( 'Turn on "Allow Helix to create staging copies" first.', 'helix' ), array( 'status' => 403 ) );
		}
		$name = Registry::clean_name( $name );
		if ( ! Registry::valid_name( $name ) ) {
			return new \WP_Error( 'helix_staging_name', __( 'Use 2 to 20 lower-case letters, numbers or dashes, starting with a letter.', 'helix' ), array( 'status' => 400 ) );
		}
		if ( Registry::site( $name ) ) {
			return new \WP_Error( 'helix_staging_exists', __( 'A staging copy with this name already exists.', 'helix' ), array( 'status' => 409 ) );
		}
		// No artificial cap on the number of staging copies: we rely entirely on
		// free_prefix() finding an available DB prefix below. The MAX_SITES
		// constant is only a runaway-loop guard; it is not a feature limit.
		$dir = Ops::site_dir( $name );
		if ( file_exists( $dir ) ) {
			return new \WP_Error( 'helix_staging_folder', __( 'A folder with this name already exists in helix-staging. Pick another name.', 'helix' ), array( 'status' => 409 ) );
		}
		$prefix = Registry::free_prefix();
		if ( '' === $prefix ) {
			return new \WP_Error( 'helix_staging_prefix', __( 'No free table prefix is left for a new copy.', 'helix' ), array( 'status' => 409 ) );
		}
		$site = Registry::put_site(
			$name,
			array(
				'prefix'          => $prefix,
				'token'           => strtolower( wp_generate_password( 24, false, false ) ),
				'dir'             => $dir,
				'url'             => Ops::staging_url( $name ),
				'status'          => 'building',
				'include_uploads' => (bool) $include_uploads,
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
				'created_by'      => get_current_user_id(),
				'live_url'        => Ops::live_url(),
				'files_bytes'     => 0,
				'db_bytes'        => 0,
				'rows'            => array(),
				'error'           => '',
				'warnings'        => array(),
			)
		);
		$job = Ops::start( Ops::JOB_BUILD, array( 'site' => $name ), array( 'site' => $name ) );
		if ( is_wp_error( $job ) ) {
			Registry::forget_site( $name );
			return $job;
		}
		Registry::put_site( $name, array( 'job' => $job ) );
		Events::emit( 'staging.build_started', 'info', sprintf( /* translators: %s: name */ __( 'Staging copy "%s" is being created', 'helix' ), $name ), array( 'site' => $name ) );
		return array(
			'job'  => $job,
			'site' => $site,
		);
	}

	/**
	 * Job handler.
	 *
	 * @param mixed $cursor   Cursor.
	 * @param array $args     Args.
	 * @param float $deadline Deadline.
	 * @return array
	 * @throws \RuntimeException On a fatal problem (the job fails with the message).
	 */
	public static function handle( $cursor, array $args, $deadline ) {
		$site = Registry::site( isset( $args['site'] ) ? $args['site'] : '' );
		if ( ! $site ) {
			throw new \RuntimeException( __( 'The staging record is gone.', 'helix' ) );
		}
		$c = is_array( $cursor ) ? $cursor : array( 'phase' => 'init' );

		try {
			if ( 'init' === $c['phase'] ) {
				$c = self::init( $site, $c );
			}
			if ( 'scan' === $c['phase'] && microtime( true ) < $deadline ) {
				$c = self::scan( $site, $c, $deadline );
			}
			if ( 'space' === $c['phase'] ) {
				$c = self::space( $site, $c );
			}
			if ( 'db' === $c['phase'] && microtime( true ) < $deadline ) {
				$c = self::tables( $site, $c, $deadline );
			}
			if ( 'config' === $c['phase'] ) {
				$c = self::config( $site, $c );
			}
			if ( 'files' === $c['phase'] && microtime( true ) < $deadline ) {
				$c = self::files( $site, $c, $deadline );
			}
			if ( 'finish' === $c['phase'] ) {
				return self::finish( $site, $c );
			}
		} catch ( \Throwable $e ) {
			Registry::put_site(
				$site['name'],
				array(
					'status' => 'failed',
					'error'  => $e->getMessage(),
				)
			);
			Events::emit( 'staging.build_failed', 'medium', sprintf( /* translators: %s: name */ __( 'Staging copy "%s" could not be created', 'helix' ), $site['name'] ), array( 'error' => $e->getMessage() ) );
			throw $e;
		}
		return array(
			'cursor'   => $c,
			'done'     => false,
			'progress' => self::progress( $c ),
			'total'    => 100,
			'message'  => self::message( $c ),
		);
	}

	/**
	 * Progress 0–100 across phases.
	 *
	 * @param array $c Cursor.
	 * @return int
	 */
	private static function progress( array $c ) {
		switch ( $c['phase'] ) {
			case 'scan':
				return 2;
			case 'space':
			case 'db':
				$n = max( 1, count( isset( $c['tables'] ) ? $c['tables'] : array() ) );
				return 8 + (int) floor( 32 * ( isset( $c['ti'] ) ? $c['ti'] : 0 ) / $n );
			case 'config':
				return 40;
			case 'files':
				$total = max( 1, isset( $c['scan']['bytes'] ) ? (int) $c['scan']['bytes'] : 1 );
				$done  = isset( $c['copy']['bytes'] ) ? (int) $c['copy']['bytes'] : 0;
				return 41 + (int) floor( 57 * min( 1, $done / $total ) );
		}
		return 99;
	}

	/**
	 * Status line.
	 *
	 * @param array $c Cursor.
	 * @return string
	 */
	private static function message( array $c ) {
		switch ( $c['phase'] ) {
			case 'scan':
				/* translators: %s: number of files */
				return sprintf( __( 'Measuring files: %s found so far', 'helix' ), number_format_i18n( isset( $c['scan']['files'] ) ? $c['scan']['files'] : 0 ) );
			case 'space':
			case 'db':
				$t = isset( $c['tables'][ $c['ti'] ] ) ? $c['tables'][ $c['ti'] ] : '';
				/* translators: 1: table, 2: done, 3: total */
				return sprintf( __( 'Copying table %1$s (%2$d of %3$d)', 'helix' ), $t, (int) $c['ti'] + 1, count( $c['tables'] ) );
			case 'files':
				/* translators: 1: copied, 2: total */
				return sprintf( __( 'Copying files: %1$s of %2$s', 'helix' ), Ops::size( isset( $c['copy']['bytes'] ) ? $c['copy']['bytes'] : 0 ), Ops::size( $c['scan']['bytes'] ) );
		}
		return __( 'Preparing the staging copy', 'helix' );
	}

	/**
	 * Create the folders and the marker.
	 *
	 * @param array $site Site.
	 * @param array $c    Cursor.
	 * @return array
	 * @throws \RuntimeException On failure.
	 */
	private static function init( array $site, array $c ) {
		$root = Preflight::root();
		if ( ! wp_mkdir_p( $site['dir'] ) ) {
			throw new \RuntimeException( __( 'Could not create the staging folder. Check that PHP can write to the WordPress folder.', 'helix' ) );
		}
		if ( ! file_exists( $root . '/index.php' ) ) {
			file_put_contents( $root . '/index.php', "<?php\n// Helix staging copies live in sub-folders here.\n" );
		}
		$marker = "<?php exit; ?>\n" . SiteWriter::marker( $site ) . "\n";
		if ( false === file_put_contents( $site['dir'] . '/' . self::MARKER, $marker ) ) {
			throw new \RuntimeException( __( 'Could not write inside the staging folder.', 'helix' ) );
		}
		$data = Registry::data_dir( $site['token'] );
		if ( is_wp_error( $data ) ) {
			throw new \RuntimeException( $data->get_error_message() );
		}
		file_put_contents( $data . '/files.txt', '' );
		$c['phase']    = 'scan';
		$c['manifest'] = $data . '/files.txt';
		$c['scan']     = array( 'stack' => array( '' ) );
		return $c;
	}

	/**
	 * Measure the files and write the manifest.
	 *
	 * @param array $site     Site.
	 * @param array $c        Cursor.
	 * @param float $deadline Deadline.
	 * @return array
	 */
	private static function scan( array $site, array $c, $deadline ) {
		$buffer  = '';
		$uploads = ! empty( $site['include_uploads'] );
		$c['scan'] = Files::walk(
			Ops::live_root(),
			$c['scan'],
			$deadline,
			function ( $rel, $size, $mtime ) use ( &$buffer ) {
				$buffer .= $rel . "\t" . $size . "\t" . $mtime . "\n";
			},
			function ( $rel, $is_dir ) use ( $uploads ) {
				return Files::skip_for_copy( $rel, $is_dir, $uploads );
			}
		);
		if ( '' !== $buffer ) {
			file_put_contents( $c['manifest'], $buffer, FILE_APPEND );
		}
		if ( ! empty( $c['scan']['done'] ) ) {
			$c['phase'] = 'space';
			unset( $c['scan']['stack'] );
		}
		return $c;
	}

	/**
	 * Disk-space check, then list the tables.
	 *
	 * @param array $site Site.
	 * @param array $c    Cursor.
	 * @return array
	 * @throws \RuntimeException When there is not enough room.
	 */
	private static function space( array $site, array $c ) {
		$db     = Database::live_size();
		$need   = (int) ceil( ( (int) $c['scan']['bytes'] + $db['bytes'] ) * 1.1 );
		$free   = Preflight::free_bytes();
		if ( null !== $free && $need > $free ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: 1: needed, 2: free */
					__( 'Not enough disk space: the copy needs about %1$s and %2$s is free. Nothing was copied; delete this staging entry to clean up.', 'helix' ),
					Ops::size( $need ),
					Ops::size( $free )
				)
			);
		}
		Registry::put_site(
			$site['name'],
			array(
				'files_bytes' => (int) $c['scan']['bytes'],
				'files_count' => (int) $c['scan']['files'],
				'space_note'  => null === $free ? __( 'Free disk space could not be checked on this server.', 'helix' ) : '',
			)
		);
		$c['tables'] = Database::live_tables( true );
		$c['ti']     = 0;
		$c['tc']     = array();
		$c['rows']   = array();
		$c['phase']  = 'db';
		return $c;
	}

	/**
	 * Copy tables (rewriting URLs and prefix-bound keys on the way).
	 *
	 * @param array $site     Site.
	 * @param array $c        Cursor.
	 * @param float $deadline Deadline.
	 * @return array
	 */
	private static function tables( array $site, array $c, $deadline ) {
		global $wpdb;
		$live     = $wpdb->prefix;
		$stg      = $site['prefix'];
		$replacer = Ops::forward( $site );
		while ( $c['ti'] < count( $c['tables'] ) && microtime( true ) < $deadline ) {
			$src = $c['tables'][ $c['ti'] ];
			$dst = Database::swap_prefix( $src, $live, $stg );
			if ( empty( $c['tc']['created'] ) ) {
				Database::create_like( $src, $dst );
				$c['tc'] = array( 'created' => true );
			}
			// Helix's own tables start empty in the copy (no logs, jobs or history).
			if ( 0 === strpos( $src, $live . 'hlx_' ) ) {
				$c['tc']['done'] = true;
			} else {
				$filter  = self::row_filter( $src, $live, $stg );
				$c['tc'] = Database::copy_batch( $src, $dst, $c['tc'], $deadline, $replacer, $filter );
			}
			if ( ! empty( $c['tc']['done'] ) ) {
				$c['rows'][ $src ] = isset( $c['tc']['rows'] ) ? (int) $c['tc']['rows'] : 0;
				++$c['ti'];
				$c['tc'] = array();
			}
		}
		if ( $c['ti'] >= count( $c['tables'] ) ) {
			$c['phase']   = 'config';
			$c['skipped'] = $replacer->skipped;
		}
		return $c;
	}

	/**
	 * Row filter for live → staging.
	 *
	 * @param string $table Live table.
	 * @param string $live  Live prefix.
	 * @param string $stg   Staging prefix.
	 * @return callable|null
	 */
	private static function row_filter( $table, $live, $stg ) {
		if ( $table === $live . 'options' ) {
			return function ( $row ) use ( $live, $stg ) {
				$n = (string) $row['option_name'];
				// Hub connection keys stay with the live site only.
				if ( 0 === strpos( $n, '_transient_' ) || 0 === strpos( $n, '_site_transient_' ) || 0 === strpos( $n, 'helix_hub_' ) || in_array( $n, array( Registry::SITES, Registry::PUSHES, Registry::PLAN, Ops::ACTIVE ), true ) ) {
					return null;
				}
				if ( $live . 'user_roles' === $n ) {
					$row['option_name'] = $stg . 'user_roles';
				}
				if ( 'blog_public' === $n ) {
					$row['option_value'] = '0';
				}
				return $row;
			};
		}
		if ( $table === $live . 'usermeta' ) {
			return function ( $row ) use ( $live, $stg ) {
				if ( 0 === strpos( (string) $row['meta_key'], $live ) ) {
					$row['meta_key'] = $stg . substr( $row['meta_key'], strlen( $live ) );
				}
				return $row;
			};
		}
		return null;
	}

	/**
	 * Write wp-config.php, .htaccess and the guard plugin into the copy.
	 *
	 * @param array $site Site.
	 * @param array $c    Cursor.
	 * @return array
	 * @throws \RuntimeException On failure.
	 */
	private static function config( array $site, array $c ) {
		$path   = Preflight::config_path();
		$source = '' !== $path ? file_get_contents( $path ) : false;
		if ( false === $source ) {
			throw new \RuntimeException( __( 'wp-config.php could not be read.', 'helix' ) );
		}
		$config = SiteWriter::wp_config( $source, $site['prefix'], $site['url'], $site['name'] );
		if ( is_wp_error( $config ) ) {
			throw new \RuntimeException( $config->get_error_message() );
		}
		$dir = $site['dir'];
		if ( false === file_put_contents( $dir . '/wp-config.php', $config ) ) {
			throw new \RuntimeException( __( 'Could not write the staging wp-config.php.', 'helix' ) );
		}
		file_put_contents( $dir . '/.htaccess', SiteWriter::htaccess( $site['url'] ) );
		wp_mkdir_p( $dir . '/wp-content/mu-plugins' );
		wp_mkdir_p( $dir . '/wp-content/uploads' );
		// Copy the packaged static mu-plugin (never generate PHP at runtime).
		// The per-copy values it reads (HELIX_STAGING, HELIX_STAGING_LIVE) were
		// already written into the staging copy's wp-config.php above.
		$mu_src = SiteWriter::mu_plugin_source_file();
		if ( is_readable( $mu_src ) ) {
			copy( $mu_src, $dir . '/wp-content/mu-plugins/helix-staging.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
		}
		$c['phase'] = 'files';
		$c['copy']  = array( 'offset' => 0 );
		return $c;
	}

	/**
	 * Copy the files listed in the manifest.
	 *
	 * @param array $site     Site.
	 * @param array $c        Cursor.
	 * @param float $deadline Deadline.
	 * @return array
	 */
	private static function files( array $site, array $c, $deadline ) {
		$cfg       = Ops::settings();
		$c['copy'] = Files::copy_manifest( $c['manifest'], Ops::live_root(), $site['dir'], $c['copy'], $deadline, max( 1, (int) $cfg['max_file_mb'] ) * MB_IN_BYTES );
		if ( ! empty( $c['copy']['done'] ) ) {
			$c['phase'] = 'finish';
		}
		return $c;
	}

	/**
	 * Last step: front controller, record, notify.
	 *
	 * @param array $site Site.
	 * @param array $c    Cursor.
	 * @return array
	 */
	private static function finish( array $site, array $c ) {
		Files::copy_one( Ops::live_root() . '/index.php', $site['dir'] . '/index.php' );
		$warnings = array();
		if ( ! empty( $c['copy']['nfailed'] ) ) {
			/* translators: %d: count */
			$warnings[] = sprintf( _n( '%d file could not be copied.', '%d files could not be copied.', (int) $c['copy']['nfailed'], 'helix' ), (int) $c['copy']['nfailed'] );
		}
		if ( ! empty( $c['copy']['skipped'] ) ) {
			$warnings[] = __( 'Some very large files were left out (see the size limit in settings).', 'helix' );
		}
		if ( ! empty( $c['skipped'] ) ) {
			/* translators: %d: count */
			$warnings[] = sprintf( _n( '%d stored value looked damaged and was copied without address changes.', '%d stored values looked damaged and were copied without address changes.', (int) $c['skipped'], 'helix' ), (int) $c['skipped'] );
		}
		Registry::put_site(
			$site['name'],
			array(
				'status'       => 'ready',
				'ready_at'     => gmdate( 'Y-m-d H:i:s' ),
				'rows'         => $c['rows'],
				'db_bytes'     => Database::prefix_size( $site['prefix'] ),
				'files_bytes'  => isset( $c['copy']['bytes'] ) ? (int) $c['copy']['bytes'] : 0,
				'files_count'  => isset( $c['copy']['files'] ) ? (int) $c['copy']['files'] : 0,
				'failed_files' => isset( $c['copy']['failed'] ) ? $c['copy']['failed'] : array(),
				'large_files'  => isset( $c['copy']['skipped'] ) ? $c['copy']['skipped'] : array(),
				'nfailed'      => isset( $c['copy']['nfailed'] ) ? (int) $c['copy']['nfailed'] : 0,
				'nskipped'     => isset( $c['copy']['nskipped'] ) ? (int) $c['copy']['nskipped'] : 0,
				'warnings'     => $warnings,
				'error'        => '',
			)
		);
		/* translators: %s: name */
		$title = sprintf( __( 'Staging copy "%s" is ready', 'helix' ), $site['name'] );
		Events::emit( 'staging.created', 'info', $title, array( 'site' => $site['name'] ) );
		Notifications::add(
			array(
				'type'     => 'staging.created',
				'severity' => 'info',
				'title'    => $title,
				'body'     => __( 'Log in with your usual account. Search engines are blocked and no email is sent from the copy.', 'helix' ),
				'link'     => 'admin.php?page=helix&p=/staging',
				'dedupe'   => 'staging.created.' . $site['name'] . '.' . $site['token'],
			)
		);
		return array(
			'cursor'   => null,
			'done'     => true,
			'progress' => 100,
			'total'    => 100,
			'message'  => $title,
			'result'   => array( 'site' => $site['name'] ),
		);
	}
}
