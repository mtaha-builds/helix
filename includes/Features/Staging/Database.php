<?php
/**
 * Table copies in batches, with URL rewriting on the way through.
 *
 * @package Helix
 */

namespace Helix\Features\Staging;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table names are validated by name() and quoted; values are escaped with esc_sql().

/**
 * All table names pass through name(), which only allows [A-Za-z0-9_$] and quotes them.
 */
final class Database {

	/**
	 * Prefixes Helix creates and may drop: staging copies, push temp tables, push backups and
	 * tables set aside by an undo.
	 */
	const OWN_PREFIX_RE = '/^hlx(stg|tmp|bak|old)\d{1,2}_$/';

	/**
	 * Most bytes of SQL per INSERT statement.
	 */
	const MAX_SQL = 1000000;

	/**
	 * Column info cache.
	 *
	 * @var array
	 */
	private static $info = array();

	/**
	 * Quote a table or column name.
	 *
	 * @param string $name Name.
	 * @return string
	 * @throws \InvalidArgumentException On a bad name.
	 */
	public static function name( $name ) {
		$name = (string) $name;
		if ( '' === $name || strlen( $name ) > 64 || ! preg_match( '/^[A-Za-z0-9_$\-]+$/', $name ) ) {
			throw new \InvalidArgumentException( 'Invalid table name.' );
		}
		return '`' . $name . '`';
	}

	/**
	 * Throw on the last database error.
	 *
	 * @param string $what What was being done.
	 * @return void
	 * @throws \RuntimeException On an error.
	 */
	private static function check( $what ) {
		global $wpdb;
		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( $what . ': ' . substr( (string) $wpdb->last_error, 0, 200 ) );
		}
	}

	/**
	 * Tables that belong to this site: start with $wpdb->prefix, Helix's own hlx_ tables excluded.
	 *
	 * @param bool $with_helix Include {prefix}hlx_* tables.
	 * @return string[]
	 */
	public static function live_tables( $with_helix = false ) {
		global $wpdb;
		$rows = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
		$out  = array();
		foreach ( (array) $rows as $t ) {
			if ( ! $with_helix && 0 === strpos( $t, $wpdb->prefix . 'hlx_' ) ) {
				continue;
			}
			if ( preg_match( '/^[A-Za-z0-9_$\-]+$/', $t ) ) {
				$out[] = $t;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Tables with a given (Helix-owned) prefix.
	 *
	 * @param string $prefix Prefix (hlxstg1_ ...).
	 * @return string[]
	 */
	public static function prefixed( $prefix ) {
		global $wpdb;
		if ( ! preg_match( self::OWN_PREFIX_RE, (string) $prefix ) ) {
			return array();
		}
		$rows = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
		return array_values(
			array_filter(
				(array) $rows,
				function ( $t ) {
					return (bool) preg_match( '/^[A-Za-z0-9_$\-]+$/', $t );
				}
			)
		);
	}

	/**
	 * Size of the live site's tables.
	 *
	 * @return array { bytes, tables }
	 */
	public static function live_size() {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS n, COALESCE(SUM(data_length + index_length),0) AS bytes FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s',
				DB_NAME,
				$wpdb->esc_like( $wpdb->prefix ) . '%'
			),
			ARRAY_A
		);
		return array(
			'bytes'  => $row ? (int) $row['bytes'] : 0,
			'tables' => $row ? (int) $row['n'] : 0,
		);
	}

	/**
	 * Sizes of tables with a Helix prefix.
	 *
	 * @param string $prefix Prefix.
	 * @return int Bytes.
	 */
	public static function prefix_size( $prefix ) {
		global $wpdb;
		if ( ! preg_match( self::OWN_PREFIX_RE, (string) $prefix ) ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(data_length + index_length),0) FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s',
				DB_NAME,
				$wpdb->esc_like( $prefix ) . '%'
			)
		);
	}

	/**
	 * Map a live table name to a new prefix.
	 *
	 * @param string $table      Table.
	 * @param string $from       From prefix.
	 * @param string $to         To prefix.
	 * @return string
	 */
	public static function swap_prefix( $table, $from, $to ) {
		return 0 === strpos( $table, $from ) ? $to . substr( $table, strlen( $from ) ) : $table;
	}

	/**
	 * Column info: text columns (rewritten), single numeric primary key, batch size.
	 *
	 * @param string $table Table.
	 * @return array
	 */
	public static function info( $table ) {
		global $wpdb;
		if ( isset( self::$info[ $table ] ) ) {
			return self::$info[ $table ];
		}
		$cols = $wpdb->get_results( 'SHOW COLUMNS FROM ' . self::name( $table ), ARRAY_A );
		self::check( 'Reading columns of ' . $table );
		$text = array();
		$hex  = array();
		$pk   = array();
		foreach ( (array) $cols as $c ) {
			$type = strtolower( (string) $c['Type'] );
			if ( preg_match( '/char|text|json/', $type ) && false === strpos( $type, 'binary' ) ) {
				$text[] = $c['Field'];
			}
			if ( preg_match( '/char|text|blob|binary/', $type ) ) {
				$hex[ $c['Field'] ] = true;
			}
			if ( 'PRI' === $c['Key'] ) {
				$pk[] = array( $c['Field'], $type );
			}
		}
		$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $table ), ARRAY_A );
		$avg    = $status && ! empty( $status['Avg_row_length'] ) ? (int) $status['Avg_row_length'] : 1024;
		$keyset = 1 === count( $pk ) && preg_match( '/int/', $pk[0][1] ) ? $pk[0][0] : '';
		self::$info[ $table ] = array(
			'text'   => $text,
			'hex'    => $hex,
			'pri'    => wp_list_pluck( $pk, 0 ),
			'pk'     => $keyset,
			'batch'  => max( 20, min( 1000, (int) floor( 3000000 / max( 1, $avg ) ) ) ),
			'rows'   => $status ? (int) $status['Rows'] : 0,
		);
		return self::$info[ $table ];
	}

	/**
	 * Drop (if present) and create $dst with the structure of $src.
	 *
	 * @param string $src Source.
	 * @param string $dst Destination (must start with a Helix-owned prefix).
	 * @return void
	 * @throws \RuntimeException On an error.
	 */
	public static function create_like( $src, $dst ) {
		global $wpdb;
		self::assert_own( $dst );
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::name( $dst ) );
		$wpdb->query( 'CREATE TABLE ' . self::name( $dst ) . ' LIKE ' . self::name( $src ) );
		self::check( 'Creating ' . $dst );
	}

	/**
	 * Refuse to write to or drop tables that Helix did not create.
	 *
	 * @param string $table Table.
	 * @return void
	 * @throws \RuntimeException When the table is not Helix-owned.
	 */
	public static function assert_own( $table ) {
		if ( ! preg_match( '/^(hlx(?:stg|tmp|bak|old)\d{1,2}_)/', (string) $table, $m ) || ! preg_match( self::OWN_PREFIX_RE, $m[1] ) ) {
			throw new \RuntimeException( 'Refusing to change a table Helix did not create: ' . $table );
		}
	}

	/**
	 * Copy rows from $src to $dst until the deadline, rewriting text columns.
	 *
	 * @param string        $src      Source table.
	 * @param string        $dst      Destination table (Helix-owned).
	 * @param array         $c        Cursor { last?, offset?, rows }.
	 * @param float         $deadline microtime deadline.
	 * @param Replacer|null $replacer Replacer.
	 * @param callable|null $filter   function( array $row ): array|null (null skips the row).
	 * @return array Cursor with done=true when finished.
	 * @throws \RuntimeException On an error.
	 */
	public static function copy_batch( $src, $dst, array $c, $deadline, $replacer = null, $filter = null ) {
		global $wpdb;
		self::assert_own( $dst );
		$info  = self::info( $src );
		$batch = $info['batch'];
		$c    += array(
			'rows'   => 0,
			'offset' => 0,
			'done'   => false,
		);
		$s     = self::name( $src );
		while ( microtime( true ) < $deadline ) {
			if ( '' !== $info['pk'] ) {
				$pk    = self::name( $info['pk'] );
				$where = isset( $c['last'] ) ? $wpdb->prepare( " WHERE {$pk} > %d", (int) $c['last'] ) : '';
				$rows  = $wpdb->get_results( "SELECT * FROM {$s}{$where} ORDER BY {$pk} ASC LIMIT " . (int) $batch, ARRAY_A );
			} else {
				$rows = $wpdb->get_results( "SELECT * FROM {$s} LIMIT " . (int) $c['offset'] . ', ' . (int) $batch, ARRAY_A );
			}
			self::check( 'Reading ' . $src );
			$n = is_array( $rows ) ? count( $rows ) : 0;
			if ( ! $n ) {
				$c['done'] = true;
				break;
			}
			$out = array();
			foreach ( $rows as $row ) {
				if ( $filter ) {
					$row = call_user_func( $filter, $row );
					if ( null === $row ) {
						continue;
					}
				}
				if ( $replacer ) {
					foreach ( $info['text'] as $col ) {
						if ( isset( $row[ $col ] ) ) {
							$row[ $col ] = $replacer->value( $row[ $col ] );
						}
					}
				}
				$out[] = $row;
			}
			self::insert_rows( $dst, $out, $info['hex'], $info['pri'] );
			$c['rows'] += $n;
			if ( '' !== $info['pk'] ) {
				$last      = end( $rows );
				$c['last'] = (int) $last[ $info['pk'] ];
			} else {
				$c['offset'] += $n;
			}
			if ( $n < $batch ) {
				$c['done'] = true;
				break;
			}
		}
		return $c;
	}

	/**
	 * Multi-row INSERT IGNORE, split into statements under MAX_SQL bytes.
	 *
	 * Text and binary values go as hex literals: the bytes arrive exactly as stored (no charset
	 * or invalid-UTF-8 surprises) and the statement stays plain ASCII.
	 *
	 * @param string $table Table (Helix-owned).
	 * @param array  $rows  Rows (same keys).
	 * @param array  $hex   Column => true for text and binary columns.
	 * @param array  $pri   Primary key columns (needed only for rows too big for one statement).
	 * @return void
	 * @throws \RuntimeException On an error.
	 */
	public static function insert_rows( $table, array $rows, array $hex = array(), array $pri = array() ) {
		global $wpdb;
		if ( ! $rows ) {
			return;
		}
		self::assert_own( $table );
		$limit = self::statement_limit();
		$cols  = array();
		foreach ( array_keys( reset( $rows ) ) as $col ) {
			$cols[] = self::name( $col );
		}
		$head  = 'INSERT IGNORE INTO ' . self::name( $table ) . ' (' . implode( ',', $cols ) . ') VALUES ';
		$parts = array();
		$size  = strlen( $head );
		foreach ( $rows as $row ) {
			$sql = '(' . implode( ',', self::values( $row, $hex ) ) . ')';
			if ( strlen( $head ) + strlen( $sql ) > $limit ) {
				// One row bigger than the server accepts in a statement: send it in pieces.
				if ( $parts ) {
					$wpdb->query( $head . implode( ',', $parts ) );
					self::check( 'Writing ' . $table );
					$parts = array();
					$size  = strlen( $head );
				}
				self::insert_big_row( $table, $row, $hex, $pri, $limit );
				continue;
			}
			if ( $parts && $size + strlen( $sql ) + 1 > $limit ) {
				$wpdb->query( $head . implode( ',', $parts ) );
				self::check( 'Writing ' . $table );
				$parts = array();
				$size  = strlen( $head );
			}
			$parts[] = $sql;
			$size   += strlen( $sql ) + 1;
		}
		if ( $parts ) {
			$wpdb->query( $head . implode( ',', $parts ) );
			self::check( 'Writing ' . $table );
		}
	}

	/**
	 * SQL literals for one row.
	 *
	 * @param array $row Row.
	 * @param array $hex Hex columns.
	 * @return string[]
	 */
	private static function values( array $row, array $hex ) {
		$vals = array();
		foreach ( $row as $col => $v ) {
			if ( null === $v ) {
				$vals[] = 'NULL';
			} elseif ( isset( $hex[ $col ] ) ) {
				$vals[] = '' === (string) $v ? "''" : '0x' . bin2hex( (string) $v );
			} else {
				$vals[] = "'" . esc_sql( (string) $v ) . "'";
			}
		}
		return $vals;
	}

	/**
	 * Largest statement to send: the server's max_allowed_packet (minus room), capped at MAX_SQL.
	 *
	 * @return int
	 */
	public static function statement_limit() {
		global $wpdb;
		static $limit = null;
		if ( null === $limit ) {
			$packet = (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' );
			$limit  = $packet > 65536 ? min( self::MAX_SQL, $packet - 16384 ) : self::MAX_SQL;
		}
		return $limit;
	}

	/**
	 * Insert one large row: the row first with its large text values empty, then each large
	 * value appended in pieces (UPDATE ... CONCAT) by primary key.
	 *
	 * @param string $table Table.
	 * @param array  $row   Row.
	 * @param array  $hex   Hex columns.
	 * @param array  $pri   Primary key columns.
	 * @param int    $limit Statement limit.
	 * @return void
	 * @throws \RuntimeException When the row cannot be written.
	 */
	private static function insert_big_row( $table, array $row, array $hex, array $pri, $limit ) {
		global $wpdb;
		if ( ! $pri ) {
			throw new \RuntimeException( sprintf( 'A row in %s is larger than the database accepts in one statement and the table has no primary key.', $table ) );
		}
		$chunk = max( 1024, (int) floor( ( $limit - 1024 ) / 2 ) );
		$big   = array();
		$first = $row;
		foreach ( $row as $col => $v ) {
			if ( null !== $v && isset( $hex[ $col ] ) && strlen( (string) $v ) > $chunk && ! in_array( $col, $pri, true ) ) {
				$big[ $col ]   = (string) $v;
				$first[ $col ] = '';
			}
		}
		$cols = array();
		foreach ( array_keys( $first ) as $col ) {
			$cols[] = self::name( $col );
		}
		$wpdb->query( 'INSERT IGNORE INTO ' . self::name( $table ) . ' (' . implode( ',', $cols ) . ') VALUES (' . implode( ',', self::values( $first, $hex ) ) . ')' );
		self::check( 'Writing ' . $table );
		if ( 1 > (int) $wpdb->rows_affected ) {
			return; // Already there from an earlier, interrupted pass: never append twice.
		}
		$where = array();
		foreach ( $pri as $p ) {
			$where[] = self::name( $p ) . ' = ' . ( null === $row[ $p ] ? 'NULL' : "'" . esc_sql( (string) $row[ $p ] ) . "'" );
		}
		$where = implode( ' AND ', $where );
		foreach ( $big as $col => $value ) {
			$c   = self::name( $col );
			$len = strlen( $value );
			for ( $off = 0; $off < $len; $off += $chunk ) {
				$wpdb->query( 'UPDATE ' . self::name( $table ) . " SET {$c} = CONCAT({$c}, 0x" . bin2hex( substr( $value, $off, $chunk ) ) . ") WHERE {$where}" );
				self::check( 'Writing ' . $table );
			}
		}
	}

	/**
	 * Exact row count.
	 *
	 * @param string $table Table.
	 * @return int
	 */
	public static function count( $table ) {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::name( $table ) );
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Table.
	 * @return bool
	 */
	public static function exists( $table ) {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === (string) $table;
	}

	/**
	 * Drop every table with a Helix-owned prefix.
	 *
	 * @param string $prefix Prefix.
	 * @param int    $limit  Most tables per call (0 = all).
	 * @return int Dropped.
	 */
	public static function drop_prefix( $prefix, $limit = 0 ) {
		global $wpdb;
		$n = 0;
		foreach ( self::prefixed( $prefix ) as $t ) {
			self::assert_own( $t );
			$wpdb->query( 'DROP TABLE IF EXISTS ' . self::name( $t ) );
			++$n;
			if ( $limit && $n >= $limit ) {
				break;
			}
		}
		return $n;
	}

	/**
	 * Rename tables in one atomic statement.
	 *
	 * @param array $pairs List of [ from, to ].
	 * @return void
	 * @throws \RuntimeException On an error.
	 */
	public static function rename( array $pairs ) {
		global $wpdb;
		if ( ! $pairs ) {
			return;
		}
		$sql = array();
		foreach ( $pairs as $p ) {
			$sql[] = self::name( $p[0] ) . ' TO ' . self::name( $p[1] );
		}
		$wpdb->query( 'RENAME TABLE ' . implode( ', ', $sql ) );
		self::check( 'Swapping tables' );
	}

	/**
	 * Run a statement on a Helix-owned table (used for small fix-ups).
	 *
	 * @param string $table Table.
	 * @param string $sql   SQL with {t} for the quoted table name (values already prepared).
	 * @return void
	 * @throws \RuntimeException On an error.
	 */
	public static function on_own( $table, $sql ) {
		global $wpdb;
		self::assert_own( $table );
		$wpdb->query( str_replace( '{t}', self::name( $table ), $sql ) );
		self::check( 'Updating ' . $table );
	}
}
