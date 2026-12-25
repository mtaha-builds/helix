<?php
/**
 * Database diagnostics.
 *
 * @package Helix
 */

namespace Helix\Diagnostics\Modules;

defined( 'ABSPATH' ) || exit;

use Helix\Diagnostics\CheckResult;
use Helix\Diagnostics\Finding;
use Helix\Diagnostics\Module;
use Helix\Diagnostics\ScanContext;
use Helix\Helpers\Environment;

/**
 * Read-only inspection of the WordPress database. Never runs CHECK, REPAIR, OPTIMIZE or any
 * write query against site tables.
 */
class DatabaseModule extends Module {

	/**
	 * Orphan counts stop at this number ("10000+").
	 */
	const ORPHAN_CAP = 10000;

	/**
	 * Rows per id range when counting orphans.
	 */
	const ORPHAN_RANGE = 25000;

	/**
	 * Seconds one pass of a batched check may use.
	 */
	const PASS_SECONDS = 2.0;

	/**
	 * Single option values above this size are reported.
	 */
	const LARGE_OPTION_BYTES = 1048576;

	/**
	 * Single autoloaded option values above this size are listed as heavy.
	 */
	const HEAVY_AUTOLOAD_OPTION_BYTES = 102400;

	/**
	 * Core indexes expected per table short name (secondary, besides PRIMARY).
	 *
	 * @var array
	 */
	const CORE_INDEXES = array(
		'posts'              => array( 'post_name', 'type_status_date', 'post_parent', 'post_author' ),
		'postmeta'           => array( 'post_id', 'meta_key' ),
		'options'            => array( 'option_name', 'autoload' ),
		'comments'           => array( 'comment_post_ID', 'comment_approved_date_gmt', 'comment_date_gmt', 'comment_parent', 'comment_author_email' ),
		'commentmeta'        => array( 'comment_id', 'meta_key' ),
		'terms'              => array( 'slug', 'name' ),
		'term_taxonomy'      => array( 'term_id_taxonomy', 'taxonomy' ),
		'term_relationships' => array( 'term_taxonomy_id' ),
		'termmeta'           => array( 'term_id', 'meta_key' ),
		'users'              => array( 'user_login_key', 'user_nicename', 'user_email' ),
		'usermeta'           => array( 'user_id', 'meta_key' ),
		'links'              => array( 'link_visible' ),
	);

	/**
	 * {@inheritDoc}
	 */
	public function slug(): string {
		return 'database';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label(): string {
		return __( 'Database', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Tables, sizes, autoloaded options, transients and orphaned data.', 'helix' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function checks(): array {
		return array(
			'connection'           => __( 'Database connection and server', 'helix' ),
			'tables'               => __( 'Tables, sizes, engines and collations', 'helix' ),
			'core_tables'          => __( 'Expected WordPress tables', 'helix' ),
			'indexes'              => __( 'Primary keys and core indexes', 'helix' ),
			'autoload'             => __( 'Autoloaded options', 'helix' ),
			'large_options'        => __( 'Very large option values', 'helix' ),
			'transients'           => __( 'Transients', 'helix' ),
			'orphan_postmeta'      => __( 'Orphaned post metadata', 'helix' ),
			'orphan_commentmeta'   => __( 'Orphaned comment metadata', 'helix' ),
			'orphan_termmeta'      => __( 'Orphaned term metadata', 'helix' ),
			'orphan_relationships' => __( 'Orphaned term relationships', 'helix' ),
			'overhead'             => __( 'Table overhead (unused space)', 'helix' ),
			'large_tables'         => __( 'Unusually large tables', 'helix' ),
			'slow_queries'         => __( 'Slow query information', 'helix' ),
		);
	}

	/**
	 * Run one check.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Scan context.
	 * @return CheckResult
	 */
	public function run( string $check, ScanContext $ctx ): CheckResult {
		switch ( $check ) {
			case 'connection':
				return $this->check_connection( $check );
			case 'tables':
				return $this->check_tables( $check );
			case 'core_tables':
				return $this->check_core_tables( $check, $ctx );
			case 'indexes':
				return $this->check_indexes( $check );
			case 'autoload':
				return $this->check_autoload( $check );
			case 'large_options':
				return $this->check_large_options( $check );
			case 'transients':
				return $this->check_transients( $check );
			case 'orphan_postmeta':
			case 'orphan_commentmeta':
			case 'orphan_termmeta':
			case 'orphan_relationships':
				return $this->check_orphans( $check, $ctx );
			case 'overhead':
				return $this->check_overhead( $check );
			case 'large_tables':
				return $this->check_large_tables( $check );
			case 'slow_queries':
				return $this->check_slow_queries( $check );
		}
		return $this->unknown_check( $check );
	}

	// Helpers.

	/**
	 * Run a read query with errors suppressed, returning [ rows, error ].
	 *
	 * @param string $sql    Prepared SQL.
	 * @param string $method get_results|get_var|get_col|get_row.
	 * @return array
	 */
	private function query( $sql, $method = 'get_results' ) {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$show     = $wpdb->hide_errors();
		if ( 'get_results' === $method || 'get_row' === $method ) {
			$out = $wpdb->$method( $sql, ARRAY_A );
		} else {
			$out = $wpdb->$method( $sql );
		}
		$error = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );
		if ( $show ) {
			$wpdb->show_errors();
		}
		return array( $out, $error );
	}

	/**
	 * Tables of this installation from information_schema.
	 *
	 * @return array [ rows keyed by table name, error ]
	 */
	private function prefix_tables() {
		global $wpdb;
		$sql                  = $wpdb->prepare(
			'SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_ROWS AS row_estimate, DATA_LENGTH AS data_bytes, INDEX_LENGTH AS index_bytes, DATA_FREE AS free_bytes, TABLE_COLLATION AS collation
			FROM information_schema.TABLES
			WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s AND TABLE_TYPE = %s',
			$wpdb->dbname,
			$wpdb->esc_like( $wpdb->base_prefix ) . '%',
			'BASE TABLE'
		);
		list( $rows, $error ) = $this->query( $sql );
		$out                  = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$out[ (string) $row['name'] ] = array(
					'name'      => (string) $row['name'],
					'engine'    => (string) $row['engine'],
					'rows'      => (int) $row['row_estimate'],
					'data'      => (int) $row['data_bytes'],
					'index'     => (int) $row['index_bytes'],
					'size'      => (int) $row['data_bytes'] + (int) $row['index_bytes'],
					'free'      => (int) $row['free_bytes'],
					'collation' => (string) $row['collation'],
				);
			}
		}
		return array( $out, $error );
	}

	/**
	 * Core tables of the main site (short name => full name), plus global tables.
	 *
	 * @return array
	 */
	private function core_table_names() {
		global $wpdb;
		$tables = $wpdb->tables( 'all', true );
		return is_array( $tables ) ? $tables : array();
	}

	/**
	 * Whether a table name belongs to WordPress core (main site, global or any sub-site).
	 *
	 * @param string $name Table name.
	 * @return bool
	 */
	private function is_core_table( $name ) {
		global $wpdb;
		$short = $this->short_name( $name );
		$all   = array_merge( (array) $wpdb->tables, (array) $wpdb->global_tables, (array) $wpdb->ms_global_tables );
		return in_array( $short, $all, true );
	}

	/**
	 * Short (unprefixed) table name, also for multisite sub-site tables.
	 *
	 * @param string $name Full table name.
	 * @return string
	 */
	private function short_name( $name ) {
		global $wpdb;
		$name   = (string) $name;
		$prefix = (string) $wpdb->base_prefix;
		if ( '' !== $prefix && 0 === strpos( $name, $prefix ) ) {
			$name = substr( $name, strlen( $prefix ) );
		}
		if ( is_multisite() && preg_match( '/^\d+_(.+)$/', $name, $m ) ) {
			$name = $m[1];
		}
		return $name;
	}

	/**
	 * Recommendation array with defaults.
	 *
	 * @param array $r Values.
	 * @return array
	 */
	private function rec( array $r ) {
		return array_merge(
			array(
				'developer_required' => false,
				'hosting_access'     => false,
			),
			$r
		);
	}

	/**
	 * Human size.
	 *
	 * @param int $bytes Bytes.
	 * @return string
	 */
	private function size( $bytes ) {
		return Environment::format_bytes( (int) $bytes );
	}

	// Checks.

	/**
	 * Connection, server version, charset, collation and prefix.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	private function check_connection( $check ) {
		global $wpdb;
		$result = $this->result( $check );

		$t0                  = microtime( true );
		$connected           = $wpdb->check_connection( false );
		list( $one, $error ) = $this->query( 'SELECT 1', 'get_var' );
		$latency             = round( ( microtime( true ) - $t0 ) * 1000, 2 );

		if ( ! $connected || '1' !== (string) $one ) {
			return $result->status( 'fail' )
				->message( __( 'The database connection could not be verified.', 'helix' ) )
				->data( array( 'error' => $error ) )
				->finding(
					$this->finding( $check, 'critical', __( 'Database connection problem', 'helix' ) )
						->confidence( 'confirmed' )
						->description( __( 'A simple test query against the WordPress database failed.', 'helix' ) )
						->evidence( array( 'error' => $error ) )
						->source( 'database' )
						->fingerprint_parts( array( 'database', 'connection', 'failed' ) )
						->recommendation(
							$this->rec(
								array(
									'what'           => __( 'The database did not answer a test query.', 'helix' ),
									'why'            => __( 'WordPress stores all content and settings in the database.', 'helix' ),
									'impact'         => __( 'Pages, the admin area and scheduled tasks can fail intermittently.', 'helix' ),
									'how'            => __( 'Check the database server status and the connection settings with your host.', 'helix' ),
									'where'          => __( 'wp-config.php (DB_HOST, DB_NAME, DB_USER) and the database server', 'helix' ),
									'priority'       => 'critical',
									'hosting_access' => true,
								)
							)
						)
				);
		}

		$server_info = method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : '';
		$version     = (string) $wpdb->db_version();
		$is_mariadb  = false !== stripos( $server_info, 'mariadb' );
		if ( $is_mariadb && preg_match( '/(\d+\.\d+\.\d+)-MariaDB/i', $server_info, $m ) ) {
			$version = $m[1];
		}
		list( $db_charset )   = $this->query( 'SELECT @@character_set_database', 'get_var' );
		list( $db_collation ) = $this->query( 'SELECT @@collation_database', 'get_var' );

		$charset   = (string) $wpdb->charset;
		$collation = (string) $wpdb->collate;
		$data      = array(
			'connected'          => true,
			'server'             => $is_mariadb ? 'MariaDB' : 'MySQL',
			'version'            => $version,
			'connection_charset' => $charset,
			'connection_collate' => $collation,
			'database_charset'   => (string) $db_charset,
			'database_collation' => (string) $db_collation,
			'utf8mb4_supported'  => (bool) $wpdb->has_cap( 'utf8mb4' ),
			'table_prefix'       => (string) $wpdb->base_prefix,
			'latency_ms'         => $latency,
			'extension'          => $wpdb->dbh instanceof \mysqli ? 'mysqli' : 'other',
		);
		$result->data( $data );

		if ( 'utf8mb4' !== $charset && 'utf8' === substr( $charset, 0, 4 ) ) {
			$result->status( 'warn' )->finding(
				$this->finding( $check, 'low', __( 'Database connection does not use utf8mb4', 'helix' ) )
					->confidence( 'confirmed' )
					/* translators: %s: character set */
					->description( sprintf( __( 'WordPress connects to the database with the "%s" character set instead of utf8mb4.', 'helix' ), $charset ) )
					->evidence(
						array(
							'charset'           => $charset,
							'collation'         => $collation,
							'utf8mb4_supported' => $data['utf8mb4_supported'],
						)
					)
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'connection', 'charset' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'The connection character set is not utf8mb4.', 'helix' ),
								'why'                => __( 'Only utf8mb4 stores every Unicode character, including emoji and some symbols.', 'helix' ),
								'impact'             => __( 'Content containing four-byte characters can be truncated or rejected.', 'helix' ),
								'how'                => __( 'Back up the database, then convert the tables to utf8mb4 (WordPress does this during core database upgrades when the server supports it) and set DB_CHARSET to utf8mb4.', 'helix' ),
								'current'            => $charset,
								'suggested'          => 'utf8mb4',
								'where'              => __( 'wp-config.php (DB_CHARSET) and the database tables', 'helix' ),
								'priority'           => 'low',
								'developer_required' => true,
							)
						)
					)
			);
		} else {
			$result->status( 'pass' );
		}

		return $result->message(
			sprintf(
				/* translators: 1: server type, 2: version, 3: charset, 4: latency in ms */
				__( 'Connected to %1$s %2$s using %3$s (round trip %4$s ms).', 'helix' ),
				$data['server'],
				$version,
				'' !== $charset ? $charset : __( 'the server default charset', 'helix' ),
				number_format_i18n( $latency, 2 )
			)
		);
	}

	/**
	 * Table inventory, sizes, engines and collations.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	private function check_tables( $check ) {
		global $wpdb;
		$result                 = $this->result( $check );
		list( $tables, $error ) = $this->prefix_tables();
		if ( '' !== $error || empty( $tables ) ) {
			return $result->status( 'skip' )
				->message( __( 'Table information could not be read from information_schema.', 'helix' ) )
				->data( array( 'error' => $error ) )
				->limitation( __( 'The database user may not be allowed to read information_schema, so table sizes are unknown.', 'helix' ) );
		}

		list( $all_count ) = $this->query( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s', $wpdb->dbname ), 'get_var' );

		$total   = 0;
		$engines = array();
		$colls   = array();
		$myisam  = array();
		$foreign = array();
		foreach ( $tables as $t ) {
			$total             += $t['size'];
			$engine             = '' !== $t['engine'] ? $t['engine'] : __( 'unknown', 'helix' );
			$engines[ $engine ] = isset( $engines[ $engine ] ) ? $engines[ $engine ] + 1 : 1;
			if ( '' !== $t['collation'] ) {
				$colls[ $t['collation'] ][] = $t['name'];
			}
			if ( 'myisam' === strtolower( $t['engine'] ) && $this->is_core_table( $t['name'] ) ) {
				$myisam[] = $t['name'];
			}
			if ( 'utf8mb4' !== substr( $t['collation'], 0, 7 ) && '' !== $t['collation'] && 'utf8mb4' === $wpdb->charset ) {
				$foreign[] = array(
					'table'     => $t['name'],
					'collation' => $t['collation'],
				);
			}
		}
		uasort(
			$tables,
			static function ( $a, $b ) {
				return $b['size'] - $a['size'];
			}
		);
		$largest = array();
		foreach ( array_slice( $tables, 0, 15 ) as $t ) {
			$largest[] = array(
				'table'     => $t['name'],
				'engine'    => $t['engine'],
				'rows'      => $t['rows'],
				'size'      => $t['size'],
				'size_h'    => $this->size( $t['size'] ),
				'data'      => $t['data'],
				'index'     => $t['index'],
				'collation' => $t['collation'],
				'core'      => $this->is_core_table( $t['name'] ),
			);
		}
		arsort( $engines );
		$coll_counts = array();
		foreach ( $colls as $c => $names ) {
			$coll_counts[ $c ] = count( $names );
		}
		arsort( $coll_counts );

		$result->data(
			array(
				'table_count'          => count( $tables ),
				'database_table_count' => (int) $all_count,
				'total_size'           => $total,
				'total_size_h'         => $this->size( $total ),
				'engines'              => $engines,
				'collations'           => $coll_counts,
				'largest'              => $largest,
				'prefix'               => (string) $wpdb->base_prefix,
			)
		);
		$result->limitation( __( 'Sizes and row counts come from information_schema and are estimates (InnoDB statistics can lag behind the real values).', 'helix' ) );

		$status = 'pass';
		if ( ! empty( $myisam ) ) {
			$status = 'warn';
			$result->finding(
				$this->finding( $check, 'low', __( 'WordPress core tables use the MyISAM engine', 'helix' ) )
					->confidence( 'confirmed' )
					/* translators: %d: number of tables */
					->description( sprintf( _n( '%d core table uses MyISAM instead of InnoDB.', '%d core tables use MyISAM instead of InnoDB.', count( $myisam ), 'helix' ), count( $myisam ) ) )
					->evidence( array( 'tables' => array_slice( $myisam, 0, 30 ) ) )
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'tables', 'myisam' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Core tables use the older MyISAM storage engine.', 'helix' ),
								'why'                => __( 'MyISAM locks whole tables on write and is not crash-safe; InnoDB is the WordPress default.', 'helix' ),
								'impact'             => __( 'Slow writes under load and a higher risk of table corruption after crashes.', 'helix' ),
								'how'                => __( 'After a full backup, convert the tables with ALTER TABLE … ENGINE=InnoDB during a maintenance window (or ask your host).', 'helix' ),
								'current'            => 'MyISAM',
								'suggested'          => 'InnoDB',
								'where'              => __( 'Database server (phpMyAdmin, WP-CLI or the hosting panel)', 'helix' ),
								'priority'           => 'low',
								'developer_required' => true,
								'hosting_access'     => true,
							)
						)
					)
			);
		}
		if ( ! empty( $foreign ) ) {
			$status = 'warn';
			$result->finding(
				$this->finding( $check, 'low', __( 'Tables with a non-utf8mb4 collation', 'helix' ) )
					->confidence( 'likely' )
					/* translators: %d: number of tables */
					->description( sprintf( _n( '%d table does not use a utf8mb4 collation although the connection uses utf8mb4.', '%d tables do not use a utf8mb4 collation although the connection uses utf8mb4.', count( $foreign ), 'helix' ), count( $foreign ) ) )
					->evidence( array( 'tables' => array_slice( $foreign, 0, 30 ) ) )
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'tables', 'collation' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Some tables use an older character set or collation.', 'helix' ),
								'why'                => __( 'Mixed collations cause "Illegal mix of collations" errors in joins and can lose emoji or other four-byte characters.', 'helix' ),
								'impact'             => __( 'Failed queries in plugins that join these tables, and possible data truncation.', 'helix' ),
								'how'                => __( 'Back up the database and convert the listed tables to utf8mb4 with a matching collation.', 'helix' ),
								'suggested'          => (string) $wpdb->collate,
								'where'              => __( 'Database server', 'helix' ),
								'priority'           => 'low',
								'developer_required' => true,
							)
						)
					)
			);
		}

		return $result->status( $status )->message(
			sprintf(
				/* translators: 1: number of tables, 2: total size, 3: engine list */
				__( '%1$d tables using %2$s (%3$s).', 'helix' ),
				count( $tables ),
				$this->size( $total ),
				implode(
					', ',
					array_map(
						static function ( $engine, $n ) {
							return $engine . ' ' . $n;
						},
						array_keys( $engines ),
						$engines
					)
				)
			)
		);
	}

	/**
	 * Expected core tables, including multisite blog tables.
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_core_tables( $check, ScanContext $ctx ) {
		global $wpdb;
		$result                 = $this->result( $check );
		list( $tables, $error ) = $this->prefix_tables();
		if ( '' !== $error || empty( $tables ) ) {
			// Fall back to SHOW TABLES, which needs no information_schema access.
			list( $names ) = $this->query( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ), 'get_col' );
			if ( empty( $names ) ) {
				return $result->status( 'skip' )
					->message( __( 'The list of database tables could not be read.', 'helix' ) )
					->limitation( __( 'Neither information_schema nor SHOW TABLES returned results for this database user.', 'helix' ) );
			}
			$tables = array_flip( $names );
		}

		$missing  = array();
		$expected = $this->core_table_names();
		foreach ( $expected as $short => $full ) {
			if ( ! isset( $tables[ $full ] ) ) {
				$missing[] = $full;
			}
		}
		$sites_checked = 1;
		$limited       = false;
		if ( is_multisite() ) {
			$ids     = get_sites(
				array(
					'fields'   => 'ids',
					'number'   => 500,
					'orderby'  => 'id',
					'order'    => 'ASC',
					'archived' => 0,
					'deleted'  => 0,
				)
			);
			$main_id = get_main_site_id();
			foreach ( (array) $ids as $blog_id ) {
				$blog_id = (int) $blog_id;
				if ( $blog_id === (int) $main_id ) {
					continue;
				}
				++$sites_checked;
				foreach ( $wpdb->tables( 'blog', true, $blog_id ) as $full ) {
					if ( ! isset( $tables[ $full ] ) ) {
						$missing[] = $full;
					}
				}
			}
			$limited = (int) get_sites(
				array(
					'count'    => true,
					'archived' => 0,
					'deleted'  => 0,
				)
			) > 500;
			if ( $limited ) {
				$result->limitation( __( 'Only the first 500 sites of the network were checked.', 'helix' ) );
			}
		}

		$result->data(
			array(
				'expected'      => count( $expected ),
				'missing'       => array_slice( $missing, 0, 100 ),
				'missing_count' => count( $missing ),
				'sites_checked' => $sites_checked,
			)
		);

		if ( empty( $missing ) ) {
			return $result->status( 'pass' )->message(
				/* translators: %d: number of tables */
				sprintf( __( 'All %d expected WordPress tables exist.', 'helix' ), count( $expected ) )
			);
		}

		return $result->status( 'fail' )
			->message(
				/* translators: %d: number of tables */
				sprintf( _n( '%d expected WordPress table is missing.', '%d expected WordPress tables are missing.', count( $missing ), 'helix' ), count( $missing ) )
			)
			->finding(
				$this->finding( $check, 'critical', __( 'WordPress database tables are missing', 'helix' ) )
					->confidence( 'confirmed' )
					->description( __( 'Tables that WordPress core always creates were not found in the database.', 'helix' ) )
					->evidence(
						array(
							'missing' => array_slice( $missing, 0, 50 ),
							'count'   => count( $missing ),
						)
					)
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'core_tables', 'missing' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Core tables are missing.', 'helix' ),
								'why'                => __( 'WordPress reads and writes these tables on every request.', 'helix' ),
								'impact'             => __( 'Database errors, lost content or features that silently stop working.', 'helix' ),
								'how'                => __( 'Restore the tables from a backup. If the site was migrated, check that the import completed and that $table_prefix in wp-config.php matches the tables.', 'helix' ),
								'where'              => __( 'Database server and wp-config.php ($table_prefix)', 'helix' ),
								'priority'           => 'critical',
								'developer_required' => true,
								'hosting_access'     => true,
							)
						)
					)
			);
	}

	/**
	 * Tables without primary key and missing core indexes.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	private function check_indexes( $check ) {
		global $wpdb;
		$result                 = $this->result( $check );
		list( $tables, $error ) = $this->prefix_tables();
		$sql                    = $wpdb->prepare(
			'SELECT DISTINCT TABLE_NAME AS tbl, INDEX_NAME AS idx FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s',
			$wpdb->dbname,
			$wpdb->esc_like( $wpdb->base_prefix ) . '%'
		);
		list( $rows, $error2 )  = $this->query( $sql );
		if ( '' !== $error || '' !== $error2 || empty( $tables ) || ! is_array( $rows ) ) {
			return $result->status( 'skip' )
				->message( __( 'Index information could not be read from information_schema.', 'helix' ) )
				->limitation( __( 'The database user may not be allowed to read information_schema.', 'helix' ) );
		}
		$indexes = array();
		foreach ( $rows as $row ) {
			$indexes[ (string) $row['tbl'] ][ strtolower( (string) $row['idx'] ) ] = true;
		}

		$no_pk_core  = array();
		$no_pk_other = array();
		foreach ( $tables as $name => $t ) {
			if ( empty( $indexes[ $name ]['primary'] ) ) {
				if ( $this->is_core_table( $name ) ) {
					$no_pk_core[] = $name;
				} else {
					$no_pk_other[] = $name;
				}
			}
		}

		$missing_idx = array();
		foreach ( $this->core_table_names() as $short => $full ) {
			if ( ! isset( self::CORE_INDEXES[ $short ] ) || ! isset( $tables[ $full ] ) ) {
				continue;
			}
			foreach ( self::CORE_INDEXES[ $short ] as $idx ) {
				if ( empty( $indexes[ $full ][ strtolower( $idx ) ] ) ) {
					$missing_idx[] = array(
						'table' => $full,
						'index' => $idx,
					);
				}
			}
		}

		$result->data(
			array(
				'tables_checked'        => count( $tables ),
				'core_without_primary'  => $no_pk_core,
				'other_without_primary' => array_slice( $no_pk_other, 0, 50 ),
				'missing_core_indexes'  => $missing_idx,
			)
		);
		$result->limitation( __( 'Index checks cover the main site tables; secondary indexes of plugin tables cannot be judged without knowing how the plugin queries them.', 'helix' ) );

		$status = 'pass';
		if ( ! empty( $no_pk_core ) ) {
			$status = 'fail';
			$result->finding(
				$this->finding( $check, 'high', __( 'Core tables without a primary key', 'helix' ) )
					->confidence( 'confirmed' )
					->description( __( 'WordPress core tables are missing their PRIMARY KEY, usually after a broken migration or import.', 'helix' ) )
					->evidence( array( 'tables' => $no_pk_core ) )
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'indexes', 'core_primary' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Core tables have no primary key.', 'helix' ),
								'why'                => __( 'Without the primary key and its AUTO_INCREMENT, new rows can get ID 0 and lookups become full table scans.', 'helix' ),
								'impact'             => __( 'New posts, options or users may fail to save or overwrite each other; queries slow down.', 'helix' ),
								'how'                => __( 'After a backup, restore the primary key and AUTO_INCREMENT definition from wp-admin/includes/schema.php, or re-import the table structure from a clean installation.', 'helix' ),
								'where'              => __( 'Database server', 'helix' ),
								'priority'           => 'high',
								'developer_required' => true,
								'hosting_access'     => true,
							)
						)
					)
			);
		}
		if ( ! empty( $missing_idx ) ) {
			$status = 'fail' === $status ? 'fail' : 'warn';
			$result->finding(
				$this->finding( $check, 'medium', __( 'Core database indexes are missing', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'likely' )
					/* translators: %d: number of indexes */
					->description( sprintf( _n( '%d index that WordPress core defines was not found.', '%d indexes that WordPress core defines were not found.', count( $missing_idx ), 'helix' ), count( $missing_idx ) ) )
					->evidence( array( 'missing' => $missing_idx ) )
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'indexes', 'core_secondary' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Standard WordPress indexes are missing.', 'helix' ),
								'why'                => __( 'These indexes make common lookups (posts by type, metadata by key, options by name) fast.', 'helix' ),
								'impact'             => __( 'Slow pages and admin screens, growing with the amount of content.', 'helix' ),
								'how'                => __( 'Visit wp-admin/upgrade.php or run "wp core update-db"; WordPress re-creates missing core indexes with dbDelta. Recreate any that remain manually after a backup.', 'helix' ),
								'where'              => __( 'WordPress database upgrade or the database server', 'helix' ),
								'priority'           => 'medium',
								'developer_required' => true,
							)
						)
					)
			);
		}
		if ( ! empty( $no_pk_other ) ) {
			$status = 'pass' === $status ? 'warn' : $status;
			$result->finding(
				$this->finding( $check, 'low', __( 'Plugin tables without a primary key', 'helix' ) )
					->confidence( 'confirmed' )
					/* translators: %d: number of tables */
					->description( sprintf( _n( '%d non-core table has no primary key.', '%d non-core tables have no primary key.', count( $no_pk_other ), 'helix' ), count( $no_pk_other ) ) )
					->evidence( array( 'tables' => array_slice( $no_pk_other, 0, 50 ) ) )
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'indexes', 'other_primary' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Some plugin or custom tables have no primary key.', 'helix' ),
								'why'                => __( 'Tables without a primary key are slow to update and are rejected by some replicated or managed database services.', 'helix' ),
								'impact'             => __( 'Slow queries in the plugin that owns the table; possible problems when migrating to managed database hosting.', 'helix' ),
								'how'                => __( 'Identify the plugin that owns each table (usually from the table name) and ask its developer; remove tables left behind by uninstalled plugins only after a backup.', 'helix' ),
								'where'              => __( 'The plugin that created the table', 'helix' ),
								'priority'           => 'low',
								'developer_required' => true,
							)
						)
					)
			);
		}

		$message = 'pass' === $status
			? __( 'All tables have a primary key and the core indexes exist.', 'helix' )
			: sprintf(
				/* translators: 1: core tables without primary key, 2: missing core indexes, 3: other tables without primary key */
				__( 'Core tables without primary key: %1$d; missing core indexes: %2$d; other tables without primary key: %3$d.', 'helix' ),
				count( $no_pk_core ),
				count( $missing_idx ),
				count( $no_pk_other )
			);
		return $result->status( $status )->message( $message );
	}

	/**
	 * Autoloaded options total and largest.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	private function check_autoload( $check ) {
		global $wpdb;
		$result = $this->result( $check );
		$values = function_exists( 'wp_autoload_values_to_autoload' ) ? (array) wp_autoload_values_to_autoload() : array( 'yes' );
		$values = array_values( array_filter( array_map( 'strval', $values ) ) );
		if ( empty( $values ) ) {
			$values = array( 'yes' );
		}
		$in = implode( ', ', array_fill( 0, count( $values ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		list( $row, $error ) = $this->query(
			$wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)), 0) AS bytes FROM {$wpdb->options} WHERE autoload IN ( {$in} )", $values ),
			'get_row'
		);
		list( $top )         = $this->query(
			$wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE autoload IN ( {$in} ) ORDER BY bytes DESC LIMIT 10", $values )
		);
		// phpcs:enable

		if ( '' !== $error || ! is_array( $row ) ) {
			return $result->status( 'error' )
				->message( __( 'The options table could not be read.', 'helix' ) )
				->data( array( 'error' => $error ) );
		}

		$bytes   = (int) $row['bytes'];
		$count   = (int) $row['n'];
		$limit   = (int) apply_filters( 'site_status_autoloaded_options_size_limit', 800000 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		$limit   = $limit > 0 ? $limit : 800000;
		$largest = array();
		$heavy   = array();
		foreach ( (array) $top as $opt ) {
			$item      = array(
				'name'   => (string) $opt['option_name'],
				'bytes'  => (int) $opt['bytes'],
				'size_h' => $this->size( (int) $opt['bytes'] ),
			);
			$largest[] = $item;
			if ( $item['bytes'] >= self::HEAVY_AUTOLOAD_OPTION_BYTES ) {
				$heavy[] = $item;
			}
		}

		$result->data(
			array(
				'count'        => $count,
				'bytes'        => $bytes,
				'size_h'       => $this->size( $bytes ),
				'limit'        => $limit,
				'limit_h'      => $this->size( $limit ),
				'largest'      => $largest,
				'object_cache' => (bool) wp_using_ext_object_cache(),
			)
		);

		$status = 'pass';
		if ( $bytes > $limit ) {
			$status   = 'warn';
			$severity = $bytes > 3 * $limit ? 'high' : 'medium';
			$result->finding(
				$this->finding( $check, $severity, __( 'Autoloaded options are too large', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'confirmed' )
					/* translators: 1: size, 2: number of options, 3: limit */
					->description( sprintf( __( '%2$d autoloaded options total %1$s, above the %3$s that WordPress Site Health recommends.', 'helix' ), $this->size( $bytes ), $count, $this->size( $limit ) ) )
					->evidence(
						array(
							'bytes'   => $bytes,
							'count'   => $count,
							'largest' => array_slice( $largest, 0, 10 ),
						)
					)
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'autoload', 'total' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Too much data is loaded from the options table on every request.', 'helix' ),
								'why'                => __( 'WordPress reads all autoloaded options into memory on every page view, admin request and AJAX call.', 'helix' ),
								'impact'             => __( 'Slower responses for every visitor and higher memory use; with a persistent object cache, large alloptions entries can fail to cache.', 'helix' ),
								'how'                => __( 'Review the largest autoloaded options listed in the evidence. Options left by removed plugins can be deleted after a backup; options of active plugins can often be set to not autoload by the plugin developer.', 'helix' ),
								'current'            => $this->size( $bytes ),
								'suggested'          => sprintf( /* translators: %s: size */ __( 'below %s', 'helix' ), $this->size( $limit ) ),
								'where'              => sprintf( /* translators: %s: table name */ __( '%s table (autoload column)', 'helix' ), $wpdb->options ),
								'priority'           => $severity,
								'developer_required' => true,
							)
						)
					)
			);
		}
		if ( ! empty( $heavy ) ) {
			$status = 'warn';
			$result->finding(
				$this->finding( $check, 'low', __( 'Individual autoloaded options are very large', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'confirmed' )
					/* translators: 1: number of options, 2: size threshold */
					->description( sprintf( _n( '%1$d autoloaded option is larger than %2$s.', '%1$d autoloaded options are larger than %2$s.', count( $heavy ), 'helix' ), count( $heavy ), $this->size( self::HEAVY_AUTOLOAD_OPTION_BYTES ) ) )
					->evidence( array( 'options' => $heavy ) )
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'autoload', 'heavy' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Single options carry a lot of autoloaded data.', 'helix' ),
								'why'                => __( 'Each one is loaded on every request even where it is not needed.', 'helix' ),
								'impact'             => __( 'Higher memory use and slower requests.', 'helix' ),
								'how'                => __( 'Find the plugin or theme that owns each option (usually from its name prefix) and ask whether it can be stored without autoload, or remove it if the owner is no longer installed (after a backup).', 'helix' ),
								'where'              => sprintf( /* translators: %s: table name */ __( '%s table', 'helix' ), $wpdb->options ),
								'priority'           => 'low',
								'developer_required' => true,
							)
						)
					)
			);
		}

		return $result->status( $status )->message(
			sprintf(
				/* translators: 1: number of options, 2: size, 3: limit */
				__( '%1$d autoloaded options use %2$s (recommended limit %3$s).', 'helix' ),
				$count,
				$this->size( $bytes ),
				$this->size( $limit )
			)
		);
	}

	/**
	 * Very large single option values (autoloaded or not).
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	private function check_large_options( $check ) {
		global $wpdb;
		$result = $this->result( $check );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		list( $rows, $error ) = $this->query( $wpdb->prepare( "SELECT option_name, autoload, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE LENGTH(option_value) > %d ORDER BY bytes DESC LIMIT 20", self::LARGE_OPTION_BYTES ) );
		if ( '' !== $error ) {
			return $result->status( 'error' )->message( __( 'The options table could not be read.', 'helix' ) )->data( array( 'error' => $error ) );
		}
		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = array(
				'name'     => (string) $row['option_name'],
				'autoload' => (string) $row['autoload'],
				'bytes'    => (int) $row['bytes'],
				'size_h'   => $this->size( (int) $row['bytes'] ),
			);
		}
		$result->data(
			array(
				'threshold' => self::LARGE_OPTION_BYTES,
				'options'   => $items,
			)
		);
		if ( empty( $items ) ) {
			return $result->status( 'pass' )->message(
				/* translators: %s: size */
				sprintf( __( 'No single option is larger than %s.', 'helix' ), $this->size( self::LARGE_OPTION_BYTES ) )
			);
		}
		return $result->status( 'warn' )
			->message(
				/* translators: 1: number, 2: size */
				sprintf( _n( '%1$d option is larger than %2$s.', '%1$d options are larger than %2$s.', count( $items ), 'helix' ), count( $items ), $this->size( self::LARGE_OPTION_BYTES ) )
			)
			->finding(
				$this->finding( $check, 'low', __( 'Excessively large option values', 'helix' ) )
					->confidence( 'confirmed' )
					/* translators: %s: size */
					->description( sprintf( __( 'Some options store more than %s each.', 'helix' ), $this->size( self::LARGE_OPTION_BYTES ) ) )
					->evidence( array( 'options' => $items ) )
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'large_options' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Options hold unusually large values.', 'helix' ),
								'why'                => __( 'The options table is meant for small settings; large blobs (logs, caches, serialized arrays) are read and rewritten as a whole.', 'helix' ),
								'impact'             => __( 'Slow saves, memory spikes and "MySQL server has gone away" errors when the value exceeds max_allowed_packet.', 'helix' ),
								'how'                => __( 'Identify the owner of each option from its name and check the plugin settings for log or cache cleanup; ask the developer to move large data to a custom table.', 'helix' ),
								'where'              => sprintf( /* translators: %s: table name */ __( '%s table', 'helix' ), $wpdb->options ),
								'priority'           => 'low',
								'developer_required' => true,
							)
						)
					)
			);
	}

	/**
	 * Expired and total transients.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	private function check_transients( $check ) {
		global $wpdb;
		$result = $this->result( $check );
		$now    = time();
		$t_like = $wpdb->esc_like( '_transient_timeout_' ) . '%';
		$s_like = $wpdb->esc_like( '_site_transient_timeout_' ) . '%';
		$a_like = $wpdb->esc_like( '_transient_' ) . '%';
		$b_like = $wpdb->esc_like( '_site_transient_' ) . '%';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		list( $expired, $e1 ) = $this->query(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE ( option_name LIKE %s OR option_name LIKE %s ) AND CAST( option_value AS UNSIGNED ) < %d", $t_like, $s_like, $now ),
			'get_var'
		);
		list( $total, $e2 )   = $this->query(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE ( option_name LIKE %s OR option_name LIKE %s ) AND option_name NOT LIKE %s AND option_name NOT LIKE %s", $a_like, $b_like, $t_like, $s_like ),
			'get_var'
		);
		list( $bytes )        = $this->query(
			$wpdb->prepare( "SELECT COALESCE(SUM(LENGTH(option_value)), 0) FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $a_like, $b_like ),
			'get_var'
		);
		$network_expired      = 0;
		if ( is_multisite() ) {
			list( $network_expired ) = $this->query(
				$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s AND CAST( meta_value AS UNSIGNED ) < %d", $s_like, $now ),
				'get_var'
			);
		}
		// phpcs:enable
		if ( '' !== $e1 || '' !== $e2 ) {
			return $result->status( 'error' )->message( __( 'The options table could not be read.', 'helix' ) );
		}

		$expired         = (int) $expired;
		$total           = (int) $total;
		$network_expired = (int) $network_expired;
		$ext_cache       = (bool) wp_using_ext_object_cache();
		$next_cleanup    = wp_next_scheduled( 'delete_expired_transients' );
		$result->data(
			array(
				'total'                   => $total,
				'expired'                 => $expired,
				'network_expired'         => $network_expired,
				'bytes'                   => (int) $bytes,
				'size_h'                  => $this->size( (int) $bytes ),
				'persistent_object_cache' => $ext_cache,
				'cleanup_scheduled'       => false !== $next_cleanup,
				'cleanup_next'            => $next_cleanup ? gmdate( 'c', (int) $next_cleanup ) : null,
			)
		);
		if ( $ext_cache ) {
			$result->limitation( __( 'A persistent object cache is active, so most transients live in the cache and not in the database; only database rows were counted.', 'helix' ) );
		}

		$all_expired = $expired + $network_expired;
		$status      = 'pass';
		if ( $all_expired >= 500 ) {
			$status = 'warn';
			$result->finding(
				$this->finding( $check, 'low', __( 'Many expired transients remain in the database', 'helix' ) )
					->confidence( 'confirmed' )
					/* translators: %d: number of expired transients */
					->description( sprintf( __( '%d expired transients have not been cleaned up. WordPress normally removes them once a day.', 'helix' ), $all_expired ) )
					->evidence(
						array(
							'expired'           => $expired,
							'network_expired'   => $network_expired,
							'cleanup_scheduled' => false !== $next_cleanup,
						)
					)
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'transients', 'expired' ) )
					->recommendation(
						$this->rec(
							array(
								'what'      => __( 'Expired transients are piling up.', 'helix' ),
								'why'       => __( 'They waste space in the options table; a large backlog usually means the daily "delete_expired_transients" cron event does not run.', 'helix' ),
								'impact'    => __( 'A bigger, slower options table and a hint that other scheduled tasks may also be missed.', 'helix' ),
								'how'       => __( 'Check that WP-Cron runs (see the Cron category). Expired transients can be removed safely with "wp transient delete --expired".', 'helix' ),
								'current'   => (string) $all_expired,
								'suggested' => __( 'close to 0', 'helix' ),
								'where'     => __( 'WP-Cron / options table', 'helix' ),
								'priority'  => 'low',
							)
						)
					)
			);
		}
		if ( $total >= 5000 ) {
			$status = 'warn';
			$result->finding(
				$this->finding( $check, 'low', __( 'Very large number of transients', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'likely' )
					/* translators: %d: number */
					->description( sprintf( __( 'The options table holds %d transients.', 'helix' ), $total ) )
					->evidence(
						array(
							'total' => $total,
							'bytes' => (int) $bytes,
						)
					)
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'transients', 'count' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Thousands of transients are stored in the options table.', 'helix' ),
								'why'                => __( 'Plugins that create a transient per visitor, URL or query can grow the options table without limit.', 'helix' ),
								'impact'             => __( 'Slower option queries and larger backups.', 'helix' ),
								'how'                => __( 'Look at the transient name prefixes to find the responsible plugin; a persistent object cache (Redis, Memcached) keeps transients out of the database.', 'helix' ),
								'where'              => sprintf( /* translators: %s: table name */ __( '%s table', 'helix' ), $wpdb->options ),
								'priority'           => 'low',
								'developer_required' => true,
							)
						)
					)
			);
		}
		return $result->status( $status )->message(
			sprintf(
				/* translators: 1: total transients, 2: expired */
				__( '%1$d transients in the database, %2$d of them expired.', 'helix' ),
				$total,
				$all_expired
			)
		);
	}

	/**
	 * Orphan definitions.
	 *
	 * @param string $check Check slug.
	 * @return array
	 */
	private function orphan_def( $check ) {
		global $wpdb;
		switch ( $check ) {
			case 'orphan_postmeta':
				return array(
					'table'  => $wpdb->postmeta,
					'id'     => 'meta_id',
					'fk'     => 'post_id',
					'parent' => $wpdb->posts,
					'pk'     => 'ID',
					'label'  => __( 'post metadata rows', 'helix' ),
					'owner'  => __( 'posts', 'helix' ),
				);
			case 'orphan_commentmeta':
				return array(
					'table'  => $wpdb->commentmeta,
					'id'     => 'meta_id',
					'fk'     => 'comment_id',
					'parent' => $wpdb->comments,
					'pk'     => 'comment_ID',
					'label'  => __( 'comment metadata rows', 'helix' ),
					'owner'  => __( 'comments', 'helix' ),
				);
			case 'orphan_termmeta':
				return array(
					'table'  => $wpdb->termmeta,
					'id'     => 'meta_id',
					'fk'     => 'term_id',
					'parent' => $wpdb->terms,
					'pk'     => 'term_id',
					'label'  => __( 'term metadata rows', 'helix' ),
					'owner'  => __( 'terms', 'helix' ),
				);
			default:
				return array(
					'table'  => $wpdb->term_relationships,
					'id'     => 'object_id',
					'fk'     => 'object_id',
					'parent' => $wpdb->posts,
					'pk'     => 'ID',
					'label'  => __( 'term relationships', 'helix' ),
					'owner'  => __( 'posts or taxonomy terms', 'helix' ),
				);
		}
	}

	/**
	 * Taxonomies whose relationships do not point at posts (excluded from the object check).
	 *
	 * @return string[]
	 */
	private function non_post_taxonomies() {
		$out        = array( 'link_category' );
		$post_types = get_post_types();
		foreach ( get_taxonomies( array(), 'objects' ) as $name => $tax ) {
			foreach ( (array) $tax->object_type as $type ) {
				if ( ! isset( $post_types[ $type ] ) ) {
					$out[] = (string) $name;
					break;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Count orphan rows in id ranges with a cap; resumable with again().
	 *
	 * @param string      $check Check slug.
	 * @param ScanContext $ctx   Context.
	 * @return CheckResult
	 */
	private function check_orphans( $check, ScanContext $ctx ) {
		global $wpdb;
		$result = $this->result( $check );
		$def    = $this->orphan_def( $check );
		$key    = 'db_' . $check;
		$acc    = $ctx->state( $key );
		$table  = $def['table'];
		$id     = $def['id'];

		if ( ! is_array( $acc ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			list( $max, $err ) = $this->query( "SELECT COALESCE(MAX({$id}), 0) FROM {$table}", 'get_var' );
			if ( '' !== $err ) {
				return $result->status( 'skip' )
					->message( __( 'The table could not be read.', 'helix' ) )
					->data( array( 'error' => $err ) )
					->limitation( __( 'The metadata table is missing or not readable.', 'helix' ) );
			}
			$acc = array(
				'max'    => (int) $max,
				'count'  => 0,
				'sample' => array(),
				'passes' => 0,
			);
			$ctx->set_cursor( $check, 0 );
		}

		$exclude = 'orphan_relationships' === $check ? $this->non_post_taxonomies() : array();
		$start   = microtime( true );
		$cursor  = $ctx->cursor( $check );
		$budget  = min( self::PASS_SECONDS, max( 0.5, $ctx->time_left() - 0.3 ) );

		while ( $cursor < $acc['max'] && $acc['count'] < self::ORPHAN_CAP ) {
			$to     = $cursor + self::ORPHAN_RANGE;
			$sample = array();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders
			if ( 'orphan_relationships' === $check ) {
				$in              = implode( ', ', array_fill( 0, count( $exclude ), '%s' ) );
				$args            = array_merge( array( $cursor, $to ), $exclude );
				$from            = "FROM {$wpdb->term_relationships} tr
					LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
					LEFT JOIN {$wpdb->posts} p ON p.ID = tr.object_id
					WHERE tr.object_id > %d AND tr.object_id <= %d
					AND ( tt.term_taxonomy_id IS NULL OR ( p.ID IS NULL AND tt.taxonomy NOT IN ( {$in} ) ) )";
				list( $n, $err ) = $this->query( $wpdb->prepare( "SELECT COUNT(*) {$from}", $args ), 'get_var' );
				if ( (int) $n > 0 && count( $acc['sample'] ) < 10 ) {
					list( $sample ) = $this->query( $wpdb->prepare( "SELECT DISTINCT tr.object_id {$from} LIMIT 10", $args ), 'get_col' );
				}
			} else {
				$from            = "FROM {$table} c LEFT JOIN {$def['parent']} p ON p.{$def['pk']} = c.{$def['fk']} WHERE c.{$id} > %d AND c.{$id} <= %d AND p.{$def['pk']} IS NULL";
				list( $n, $err ) = $this->query( $wpdb->prepare( "SELECT COUNT(*) {$from}", $cursor, $to ), 'get_var' );
				if ( (int) $n > 0 && count( $acc['sample'] ) < 10 ) {
					list( $sample ) = $this->query( $wpdb->prepare( "SELECT DISTINCT c.{$def['fk']} {$from} LIMIT 10", $cursor, $to ), 'get_col' );
				}
			}
			// phpcs:enable
			if ( '' !== $err ) {
				$ctx->set_state( $key, null );
				return $result->status( 'error' )
					->message( __( 'Counting orphaned rows failed.', 'helix' ) )
					->data( array( 'error' => $err ) );
			}
			$acc['count'] += (int) $n;
			if ( ! empty( $sample ) ) {
				$acc['sample'] = array_slice( array_values( array_unique( array_merge( $acc['sample'], array_map( 'intval', (array) $sample ) ) ) ), 0, 10 );
			}
			$cursor = $to;
			if ( microtime( true ) - $start > $budget ) {
				break;
			}
		}
		$ctx->set_cursor( $check, $cursor );
		++$acc['passes'];

		if ( $cursor < $acc['max'] && $acc['count'] < self::ORPHAN_CAP ) {
			$ctx->set_state( $key, $acc );
			$ctx->again( $check );
			return $result->status( 'info' )->message(
				/* translators: 1: rows checked up to id, 2: max id */
				sprintf( __( 'Checked rows up to ID %1$d of %2$d…', 'helix' ), $cursor, $acc['max'] )
			);
		}
		$ctx->set_state( $key, null );

		$capped  = $acc['count'] >= self::ORPHAN_CAP;
		$count   = min( $acc['count'], self::ORPHAN_CAP );
		$display = $capped ? number_format_i18n( self::ORPHAN_CAP ) . '+' : number_format_i18n( $count );
		$result->data(
			array(
				'table'   => $table,
				'count'   => $count,
				'capped'  => $capped,
				'display' => $display,
				'sample'  => $acc['sample'],
				'max_id'  => $acc['max'],
			)
		);
		if ( $capped ) {
			/* translators: %s: cap */
			$result->limitation( sprintf( __( 'Counting stopped at %s rows.', 'helix' ), number_format_i18n( self::ORPHAN_CAP ) ) );
		}
		if ( is_multisite() ) {
			$result->limitation( __( 'Only the tables of the current site were checked.', 'helix' ) );
		}
		if ( 'orphan_relationships' === $check ) {
			$result->limitation( __( 'Relationships of taxonomies attached to non-post objects (such as link categories or users) are not counted as orphaned.', 'helix' ) );
		}

		if ( $count < 100 ) {
			return $result->status( 'pass' )->message(
				0 === $count
					/* translators: %s: label */
					? sprintf( __( 'No orphaned %s found.', 'helix' ), $def['label'] )
					/* translators: 1: count, 2: label */
					: sprintf( __( '%1$s orphaned %2$s found (below the reporting threshold of 100).', 'helix' ), $display, $def['label'] )
			);
		}

		$severity = $count >= 1000 ? 'low' : 'info';
		$titles   = array(
			'orphan_postmeta'      => __( 'Orphaned post metadata', 'helix' ),
			'orphan_commentmeta'   => __( 'Orphaned comment metadata', 'helix' ),
			'orphan_termmeta'      => __( 'Orphaned term metadata', 'helix' ),
			'orphan_relationships' => __( 'Orphaned term relationships', 'helix' ),
		);
		return $result->status( 'warn' )
			->message(
				/* translators: 1: count, 2: label */
				sprintf( __( '%1$s orphaned %2$s found.', 'helix' ), $display, $def['label'] )
			)
			->finding(
				$this->finding( $check, $severity, $titles[ $check ] )
					->confidence( 'likely' )
					/* translators: 1: count, 2: label, 3: owner objects */
					->description( sprintf( __( '%1$s %2$s refer to %3$s that no longer exist. They are cleanup candidates.', 'helix' ), $display, $def['label'], $def['owner'] ) )
					->evidence(
						array(
							'table'      => $table,
							'count'      => $display,
							'sample_ids' => $acc['sample'],
						)
					)
					->source( 'database' )
					->fingerprint_parts( array( 'database', $check ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Rows point at objects that were deleted.', 'helix' ),
								'why'                => __( 'They are usually left behind when content is deleted directly in the database or by plugins that skip WordPress delete functions.', 'helix' ),
								'impact'             => __( 'Wasted space and slightly slower metadata queries; normally no visible effect.', 'helix' ),
								'how'                => __( 'Review a sample of the rows first: a few plugins deliberately use IDs that are not posts or terms. After a full backup, remove confirmed orphans with WP-CLI or a trusted cleanup plugin. Helix does not delete data.', 'helix' ),
								'current'            => $display,
								'where'              => $table,
								'priority'           => $severity,
								'developer_required' => true,
							)
						)
					)
			);
	}

	/**
	 * Unused space reported by the server (data_free).
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	private function check_overhead( $check ) {
		$result                 = $this->result( $check );
		list( $tables, $error ) = $this->prefix_tables();
		if ( '' !== $error || empty( $tables ) ) {
			return $result->status( 'skip' )
				->message( __( 'Table information could not be read from information_schema.', 'helix' ) )
				->limitation( __( 'The database user may not be allowed to read information_schema.', 'helix' ) );
		}
		list( $per_table ) = $this->query( 'SELECT @@innodb_file_per_table', 'get_var' );

		$total    = 0;
		$innodb   = array();
		$flagged  = array();
		$free_set = array();
		foreach ( $tables as $t ) {
			$total += $t['free'];
			if ( 'innodb' === strtolower( $t['engine'] ) ) {
				$innodb[]                        = $t;
				$free_set[ (string) $t['free'] ] = true;
			}
		}
		// In a shared tablespace every InnoDB table reports the same data_free.
		$shared = ( '0' === (string) $per_table || 'OFF' === strtoupper( (string) $per_table ) ) || ( count( $innodb ) > 5 && 1 === count( $free_set ) && 0 < (int) key( $free_set ) && (int) key( $free_set ) > 64 * 1048576 );

		foreach ( $tables as $t ) {
			$is_innodb = 'innodb' === strtolower( $t['engine'] );
			if ( $is_innodb && $shared ) {
				continue;
			}
			// InnoDB normally reserves a few MB per table; only flag large, proportionally significant free space.
			$min = $is_innodb ? 64 * 1048576 : 10 * 1048576;
			if ( $t['free'] >= $min && $t['free'] > 0.25 * max( 1, $t['size'] ) ) {
				$flagged[] = array(
					'table'  => $t['name'],
					'engine' => $t['engine'],
					'free'   => $t['free'],
					'free_h' => $this->size( $t['free'] ),
					'size_h' => $this->size( $t['size'] ),
				);
			}
		}
		usort(
			$flagged,
			static function ( $a, $b ) {
				return $b['free'] - $a['free'];
			}
		);
		$result->data(
			array(
				'total_free'            => $total,
				'total_free_h'          => $this->size( $total ),
				'innodb_file_per_table' => (string) $per_table,
				'shared_tablespace'     => $shared,
				'tables'                => array_slice( $flagged, 0, 20 ),
			)
		);
		$result->limitation( __( 'data_free is reported by the database server; InnoDB pre-allocates space, so small values are normal and not reclaimable overhead.', 'helix' ) );
		if ( $shared ) {
			$result->limitation( __( 'InnoDB uses a shared tablespace, so per-table free space cannot be determined.', 'helix' ) );
		}

		if ( empty( $flagged ) ) {
			return $result->status( 'pass' )->message( __( 'No table has significant reclaimable space.', 'helix' ) );
		}
		$sum = 0;
		foreach ( $flagged as $f ) {
			$sum += $f['free'];
		}
		return $result->status( 'warn' )
			->message(
				/* translators: 1: number of tables, 2: size */
				sprintf( _n( '%1$d table has %2$s of unused space.', '%1$d tables have %2$s of unused space.', count( $flagged ), 'helix' ), count( $flagged ), $this->size( $sum ) )
			)
			->finding(
				$this->finding( $check, 'low', __( 'Tables with significant unused space', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'possible' )
					/* translators: %s: size */
					->description( sprintf( __( 'About %s is allocated to tables but not used, typically after many rows were deleted.', 'helix' ), $this->size( $sum ) ) )
					->evidence( array( 'tables' => array_slice( $flagged, 0, 20 ) ) )
					->source( 'database' )
					->fingerprint_parts( array( 'database', 'overhead' ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'Tables hold reclaimable free space.', 'helix' ),
								'why'                => __( 'Deleted rows leave gaps that the server keeps allocated.', 'helix' ),
								'impact'             => __( 'Larger backups and disk use; usually little effect on speed.', 'helix' ),
								'how'                => __( 'If disk space matters, run OPTIMIZE TABLE on the listed tables during a quiet period after a backup (it locks or rebuilds the table). Helix never runs it automatically.', 'helix' ),
								'where'              => __( 'Database server (phpMyAdmin, WP-CLI "wp db optimize")', 'helix' ),
								'priority'           => 'low',
								'developer_required' => true,
							)
						)
					)
			);
	}

	/**
	 * Unusually large tables (options, postmeta and others).
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	private function check_large_tables( $check ) {
		global $wpdb;
		$result                 = $this->result( $check );
		list( $tables, $error ) = $this->prefix_tables();
		if ( '' !== $error || empty( $tables ) ) {
			return $result->status( 'skip' )
				->message( __( 'Table information could not be read from information_schema.', 'helix' ) )
				->limitation( __( 'The database user may not be allowed to read information_schema.', 'helix' ) );
		}
		$mb      = 1048576;
		$options = isset( $tables[ $wpdb->options ] ) ? $tables[ $wpdb->options ] : null;
		$meta    = isset( $tables[ $wpdb->postmeta ] ) ? $tables[ $wpdb->postmeta ] : null;
		$posts   = isset( $tables[ $wpdb->posts ] ) ? $tables[ $wpdb->posts ] : null;
		$items   = array();

		if ( $options && $options['size'] >= 50 * $mb ) {
			$items[] = array(
				'table'    => $options['name'],
				'size'     => $options['size'],
				'size_h'   => $this->size( $options['size'] ),
				'reason'   => 'options',
				'severity' => 'medium',
			);
		} elseif ( $options && $options['size'] >= 10 * $mb ) {
			$items[] = array(
				'table'    => $options['name'],
				'size'     => $options['size'],
				'size_h'   => $this->size( $options['size'] ),
				'reason'   => 'options',
				'severity' => 'low',
			);
		}
		$ratio = ( $meta && $posts && $posts['rows'] > 0 ) ? round( $meta['rows'] / $posts['rows'], 1 ) : 0;
		if ( $meta && ( $meta['size'] >= 1024 * $mb || ( $meta['size'] >= 100 * $mb && $ratio >= 100 ) ) ) {
			$items[] = array(
				'table'    => $meta['name'],
				'size'     => $meta['size'],
				'size_h'   => $this->size( $meta['size'] ),
				'reason'   => 'postmeta',
				'ratio'    => $ratio,
				'severity' => 'low',
			);
		}
		foreach ( $tables as $t ) {
			if ( in_array( $t['name'], array( $wpdb->options, $wpdb->postmeta ), true ) ) {
				continue;
			}
			if ( $t['size'] >= 2048 * $mb ) {
				$items[] = array(
					'table'    => $t['name'],
					'size'     => $t['size'],
					'size_h'   => $this->size( $t['size'] ),
					'reason'   => 'size',
					'severity' => 'low',
				);
			}
		}

		$result->data(
			array(
				'options_size'      => $options ? $options['size'] : null,
				'postmeta_size'     => $meta ? $meta['size'] : null,
				'postmeta_per_post' => $ratio,
				'flagged'           => $items,
			)
		);
		$result->limitation( __( 'Sizes come from information_schema estimates.', 'helix' ) );

		if ( empty( $items ) ) {
			return $result->status( 'pass' )->message(
				sprintf(
					/* translators: 1: options table size, 2: postmeta size */
					__( 'No unusually large tables (options %1$s, postmeta %2$s).', 'helix' ),
					$this->size( $options ? $options['size'] : 0 ),
					$this->size( $meta ? $meta['size'] : 0 )
				)
			);
		}

		$reason_text = array(
			'options'  => __( 'The options table should normally stay well below 10 MB; a large one is read on many requests.', 'helix' ),
			'postmeta' => __( 'The postmeta table is very large or holds an unusual number of rows per post.', 'helix' ),
			'size'     => __( 'The table is larger than 2 GB.', 'helix' ),
		);
		foreach ( $items as $item ) {
			$result->finding(
				$this->finding( $check, $item['severity'], __( 'Unusually large database table', 'helix' ) )
					->type( 'PRF' )
					->confidence( 'likely' )
					/* translators: 1: table, 2: size */
					->description( sprintf( __( '%1$s uses %2$s.', 'helix' ), $item['table'], $item['size_h'] ) . ' ' . $reason_text[ $item['reason'] ] )
					->evidence( $item )
					->source( 'database', $this->short_name( $item['table'] ) )
					->fingerprint_parts( array( 'database', 'large_tables', $this->short_name( $item['table'] ) ) )
					->recommendation(
						$this->rec(
							array(
								'what'               => __( 'A table is much larger than usual.', 'helix' ),
								'why'                => __( 'Large tables slow down queries that are not fully indexed, backups and migrations.', 'helix' ),
								'impact'             => __( 'Slower pages and admin screens, longer backups.', 'helix' ),
								'how'                => __( 'Find which plugin writes most rows (for options and postmeta, group by key prefix) and use its cleanup settings; remove data of plugins that are no longer used after a backup.', 'helix' ),
								'current'            => $item['size_h'],
								'where'              => $item['table'],
								'priority'           => $item['severity'],
								'developer_required' => true,
							)
						)
					)
			);
		}
		return $result->status( 'warn' )->message(
			/* translators: %d: number of tables */
			sprintf( _n( '%d unusually large table.', '%d unusually large tables.', count( $items ), 'helix' ), count( $items ) )
		);
	}

	/**
	 * Slow query information, only when a query monitoring source exists.
	 *
	 * @param string $check Check slug.
	 * @return CheckResult
	 */
	private function check_slow_queries( $check ) {
		global $wpdb;
		$result  = $this->result( $check );
		$qm      = class_exists( 'QM_Plugin' ) || defined( 'QM_VERSION' );
		$saving  = defined( 'SAVEQUERIES' ) && SAVEQUERIES;
		$queries = ( $saving && is_array( $wpdb->queries ) ) ? $wpdb->queries : array();

		if ( ! $saving && ! $qm ) {
			return $result->status( 'na' )
				->message( __( 'No query monitoring source is available.', 'helix' ) )
				->data(
					array(
						'savequeries'   => false,
						'query_monitor' => false,
					)
				)
				->limitation( __( 'Slow queries can only be measured when SAVEQUERIES is enabled or a query monitoring plugin such as Query Monitor is active. The server slow query log is not readable from WordPress.', 'helix' ) );
		}

		$slow = array();
		$time = 0.0;
		foreach ( $queries as $q ) {
			if ( ! is_array( $q ) || ! isset( $q[0], $q[1] ) ) {
				continue;
			}
			$time += (float) $q[1];
			if ( (float) $q[1] >= 0.05 ) {
				$sql    = preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/", "'…'", (string) $q[0] );
				$sql    = preg_replace( '/\b\d+\b/', '#', (string) $sql );
				$slow[] = array(
					'sql'    => substr( (string) $sql, 0, 300 ),
					'ms'     => round( (float) $q[1] * 1000, 1 ),
					'caller' => isset( $q[2] ) ? substr( (string) $q[2], -200 ) : '',
				);
			}
		}
		usort(
			$slow,
			static function ( $a, $b ) {
				return $b['ms'] <=> $a['ms'];
			}
		);
		$result->data(
			array(
				'savequeries'   => $saving,
				'query_monitor' => $qm,
				'queries'       => count( $queries ),
				'total_ms'      => round( $time * 1000, 1 ),
				'slow'          => array_slice( $slow, 0, 10 ),
			)
		);
		$result->limitation( __( 'Only the queries of the scan request itself are visible here; use Query Monitor on real pages for a complete picture.', 'helix' ) );
		if ( $saving && Environment::is_production() ) {
			$result->limitation( __( 'SAVEQUERIES adds overhead to every request; keep it off on production when not debugging.', 'helix' ) );
		}

		if ( empty( $slow ) ) {
			return $result->status( 'info' )->message(
				$saving
					/* translators: %d: number of queries */
					? sprintf( __( '%d queries recorded in this request; none took 50 ms or more.', 'helix' ), count( $queries ) )
					: __( 'Query Monitor is active; open it on a slow page to see its queries.', 'helix' )
			);
		}
		return $result->status( 'info' )->message(
			/* translators: %d: number of slow queries */
			sprintf( _n( '%d query took 50 ms or more in this request.', '%d queries took 50 ms or more in this request.', count( $slow ), 'helix' ), count( $slow ) )
		);
	}
}
