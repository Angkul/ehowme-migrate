<?php
/**
 * Database dump and restore, both done a little at a time.
 *
 * Uses WordPress's own mysqli connection directly so values travel byte-for-byte
 * (no query filters, no placeholder escaping).
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

final class EMG_Database {

	public const SELECT_ROWS      = 1000;   // rows read per query
	public const INSERT_ROWS      = 100;    // rows per INSERT statement
	public const INSERT_MAX_BYTES = 524288; // bytes per INSERT statement

	/** Options never copied between sites (our own secrets, temporary caches). */
	public const SKIP_OPTIONS = array( 'emg_settings', 'emg_gdrive' );

	public static function dbh(): mysqli {
		global $wpdb;
		$dbh = $wpdb->dbh;
		if ( ! $dbh instanceof mysqli ) {
			throw new RuntimeException( __( 'eHowMe Migrate needs a MySQL or MariaDB database (the mysqli connection was not found).', 'ehowme-migrate' ) );
		}
		return $dbh;
	}

	public static function query( string $sql ): mysqli_result|bool {
		$dbh = self::dbh();
		try {
			$res = mysqli_query( $dbh, $sql );
		} catch ( mysqli_sql_exception $e ) {
			throw new RuntimeException( self::error_text( $e->getCode(), $e->getMessage(), $sql ) );
		}
		if ( false === $res ) {
			throw new RuntimeException( self::error_text( mysqli_errno( $dbh ), mysqli_error( $dbh ), $sql ) );
		}
		return $res;
	}

	private static function error_text( int $code, string $message, string $sql ): string {
		/* translators: 1: MySQL error code, 2: MySQL error message, 3: start of the statement */
		return sprintf( __( 'Database error %1$d: %2$s (in: %3$s)', 'ehowme-migrate' ), $code, $message, mb_strimwidth( $sql, 0, 160, '…' ) );
	}

	/** @return array<int, array<int, string|null>> */
	public static function rows( string $sql ): array {
		$res = self::query( $sql );
		if ( ! $res instanceof mysqli_result ) {
			return array();
		}
		$rows = $res->fetch_all( MYSQLI_NUM );
		$res->free();
		return $rows;
	}

	public static function quote_ident( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	public static function quote( string $value ): string {
		return "'" . EMG_Replacer::sql_escape( $value ) . "'";
	}

	/**
	 * Plugins that create tables without the WordPress prefix; exported too.
	 * Same list as Ai1wm_Export_Enumerate_Tables::execute (class-ai1wm-export-enumerate-tables.php:47-52).
	 */
	public const EXTRA_TABLE_PREFIXES = array( 'wbk_', 'civicrm_' );

	/** @return string[] base tables whose name starts with the site prefix (or one of the extra prefixes) */
	public static function tables( string $prefix ): array {
		$prefixes = '' === $prefix ? array() : array_merge( array( $prefix ), self::EXTRA_TABLE_PREFIXES );
		$out      = array();
		foreach ( self::rows( 'SHOW FULL TABLES' ) as $row ) {
			$name = (string) $row[0];
			$kind = strtoupper( (string) ( $row[1] ?? 'BASE TABLE' ) );
			if ( 'BASE TABLE' !== $kind ) {
				continue;
			}
			$match = empty( $prefixes );
			foreach ( $prefixes as $p ) {
				if ( str_starts_with( $name, $p ) ) {
					$match = true;
					break;
				}
			}
			if ( $match ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	public static function table_exists( string $name ): bool {
		$res = self::rows( 'SHOW TABLES LIKE ' . self::quote( addcslashes( $name, '_%\\' ) ) );
		return ! empty( $res );
	}

	// ================================================================= dump

	/**
	 * Start state for a dump.
	 */
	public static function dump_state( string $prefix, array $options ): array {
		return array(
			'prefix'  => $prefix,
			'tables'  => self::tables( $prefix ),
			'index'   => 0,
			'started' => false,
			'last'    => null,
			'offset'  => 0,
			'rows'    => 0,
			'header'  => false,
			'options' => array(
				'no_spam_comments'  => ! empty( $options['no_spam_comments'] ),
				'no_post_revisions' => ! empty( $options['no_post_revisions'] ),
			),
		);
	}

	/**
	 * Write more of the dump. Returns true when every table is written.
	 */
	public static function dump_step( EMG_Job $job, string $file ): bool {
		$st = $job->data['db'];
		$fh = fopen( $file, 'ab' );
		if ( false === $fh ) {
			throw new RuntimeException( __( 'Could not write the database file. Is the disk full?', 'ehowme-migrate' ) );
		}
		self::query( "SET SESSION sql_mode = ''" );
		try {
			if ( ! $st['header'] ) {
				global $wpdb;
				fwrite( $fh, "-- eHowMe Migrate database dump\n-- Generated: " . gmdate( 'Y-m-d H:i:s' ) . " UTC\n-- Server: " . $wpdb->db_server_info() . "\n-- Prefix: " . $st['prefix'] . "\n\n" );
				$st['header'] = true;
			}
			$tables = (array) $st['tables'];
			$total  = max( 1, count( $tables ) );
			while ( $st['index'] < count( $tables ) ) {
				$table = (string) $tables[ $st['index'] ];
				if ( ! $st['started'] ) {
					$create = self::rows( 'SHOW CREATE TABLE ' . self::quote_ident( $table ) );
					$ddl    = (string) ( $create[0][1] ?? '' );
					fwrite( $fh, "\nDROP TABLE IF EXISTS " . self::quote_ident( $table ) . ";\n" . $ddl . ";\n\n" );
					$st['started'] = true;
					$st['last']    = null;
					$st['offset']  = 0;
					$st['meta']    = self::table_meta( $table );
				}
				$meta  = $st['meta'];
				$where = self::where_for( $table, $st['prefix'], $st['options'] );
				$pk    = $meta['int_pk'];
				if ( null !== $pk ) {
					$cond = $where;
					if ( null !== $st['last'] ) {
						$cond = '(' . $where . ') AND ' . self::quote_ident( $pk ) . ' > ' . self::quote( (string) $st['last'] );
					}
					$sql = 'SELECT * FROM ' . self::quote_ident( $table ) . ' WHERE ' . $cond . ' ORDER BY ' . self::quote_ident( $pk ) . ' LIMIT ' . self::SELECT_ROWS;
				} else {
					$order = $meta['order'] ? ' ORDER BY ' . implode( ', ', array_map( array( self::class, 'quote_ident' ), $meta['order'] ) ) : '';
					$sql   = 'SELECT * FROM ' . self::quote_ident( $table ) . ' WHERE ' . $where . $order . ' LIMIT ' . (int) $st['offset'] . ', ' . self::SELECT_ROWS;
				}
				$rows = self::rows( $sql );
				if ( empty( $rows ) ) {
					++$st['index'];
					$st['started'] = false;
					unset( $st['meta'] );
					continue;
				}
				self::write_inserts( $fh, $table, $rows, $meta['types'] );
				$st['rows']   += count( $rows );
				$st['offset'] += count( $rows );
				if ( null !== $pk ) {
					$pk_index   = (int) $meta['pk_index'];
					$st['last'] = $rows[ count( $rows ) - 1 ][ $pk_index ];
				}
				$job->status(
					/* translators: 1: table name, 2: rows saved so far */
					sprintf( __( 'Exporting database: %1$s (%2$s rows saved)', 'ehowme-migrate' ), $table, number_format_i18n( $st['rows'] ) ),
					5 + (int) ( 15 * $st['index'] / $total )
				);
				if ( $job->out_of_time() ) {
					break;
				}
			}
		} finally {
			fclose( $fh );
			$job->data['db'] = $st;
		}
		return $st['index'] >= count( (array) $st['tables'] );
	}

	/**
	 * @return array{types:string[],int_pk:?string,pk_index:?int,order:string[]}
	 */
	private static function table_meta( string $table ): array {
		$types = array();
		$names = array();
		foreach ( self::rows( 'SHOW COLUMNS FROM ' . self::quote_ident( $table ) ) as $col ) {
			$names[] = (string) $col[0];
			$types[] = strtolower( (string) $col[1] );
		}
		$keys = array();
		foreach ( self::rows( 'SHOW KEYS FROM ' . self::quote_ident( $table ) . " WHERE Key_name = 'PRIMARY'" ) as $k ) {
			$keys[ (int) $k[3] ] = (string) $k[4];
		}
		ksort( $keys );
		$keys     = array_values( $keys );
		$int_pk   = null;
		$pk_index = null;
		if ( 1 === count( $keys ) ) {
			$idx = array_search( $keys[0], $names, true );
			if ( false !== $idx && preg_match( '/^(tiny|small|medium|big)?int/', $types[ $idx ] ) ) {
				$int_pk   = $keys[0];
				$pk_index = (int) $idx;
			}
		}
		return array(
			'types'    => $types,
			'int_pk'   => $int_pk,
			'pk_index' => $pk_index,
			'order'    => $keys,
		);
	}

	private static function where_for( string $table, string $prefix, array $opt ): string {
		$base = str_starts_with( $table, $prefix ) ? substr( $table, strlen( $prefix ) ) : $table;
		$p    = $prefix;
		switch ( $base ) {
			case 'comments':
				return $opt['no_spam_comments'] ? "`comment_approved` <> 'spam'" : '1=1';
			case 'commentmeta':
				return $opt['no_spam_comments'] ? '`comment_id` IN (SELECT `comment_ID` FROM ' . self::quote_ident( $p . 'comments' ) . " WHERE `comment_approved` <> 'spam')" : '1=1';
			case 'posts':
				return $opt['no_post_revisions'] ? "`post_type` <> 'revision'" : '1=1';
			case 'postmeta':
				return $opt['no_post_revisions'] ? '`post_id` IN (SELECT `ID` FROM ' . self::quote_ident( $p . 'posts' ) . " WHERE `post_type` <> 'revision')" : '1=1';
			case 'options':
				$skip = implode( ', ', array_map( array( self::class, 'quote' ), self::SKIP_OPTIONS ) );
				return "`option_name` NOT IN ($skip) AND `option_name` NOT LIKE '\\_transient\\_%' AND `option_name` NOT LIKE '\\_site\\_transient\\_%'";
		}
		return '1=1';
	}

	/**
	 * @param resource $fh
	 */
	private static function write_inserts( $fh, string $table, array $rows, array $types ): void {
		$head   = 'INSERT INTO ' . self::quote_ident( $table ) . ' VALUES ';
		$values = array();
		$bytes  = 0;
		foreach ( $rows as $row ) {
			$cells = array();
			foreach ( $row as $i => $value ) {
				$cells[] = self::sql_value( $value, $types[ $i ] ?? '' );
			}
			$tuple    = '(' . implode( ',', $cells ) . ')';
			$values[] = $tuple;
			$bytes   += strlen( $tuple );
			if ( count( $values ) >= self::INSERT_ROWS || $bytes >= self::INSERT_MAX_BYTES ) {
				fwrite( $fh, $head . implode( ',', $values ) . ";\n" );
				$values = array();
				$bytes  = 0;
			}
		}
		if ( $values ) {
			fwrite( $fh, $head . implode( ',', $values ) . ";\n" );
		}
	}

	private static function sql_value( ?string $value, string $type ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		if ( preg_match( '/^(tinyint|smallint|mediumint|int|bigint|float|double|decimal|real|numeric)/', $type ) && is_numeric( $value ) ) {
			return $value;
		}
		if ( str_starts_with( $type, 'bit' ) ) {
			return '' === $value ? "b'0'" : (string) hexdec( bin2hex( $value ) );
		}
		if ( preg_match( '/^(binary|varbinary|tinyblob|mediumblob|longblob|blob)/', $type ) ) {
			return '' === $value ? "''" : '0x' . bin2hex( $value );
		}
		return self::quote( $value );
	}

	// ============================================================== restore

	/**
	 * Run more statements from the dump into temporary tables. Returns true when finished.
	 */
	public static function restore_step( EMG_Job $job, string $file, EMG_Replacer $replacer ): bool {
		$st = $job->data['restore'];
		$fh = fopen( $file, 'rb' );
		if ( false === $fh ) {
			throw new RuntimeException( __( 'The database file from the backup is missing.', 'ehowme-migrate' ) );
		}
		$size = max( 1, (int) filesize( $file ) );
		self::query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
		self::query( 'SET FOREIGN_KEY_CHECKS = 0' );
		try {
			fseek( $fh, (int) $st['offset'] );
			$buffer = '';
			while ( true ) {
				$line = fgets( $fh );
				if ( false === $line ) {
					break;
				}
				if ( '' === $buffer && ( str_starts_with( $line, '--' ) || '' === trim( $line ) ) ) {
					$st['offset'] = ftell( $fh );
					continue;
				}
				$buffer .= $line;
				if ( ! str_ends_with( rtrim( $line ), ';' ) ) {
					continue;
				}
				$sql    = rtrim( rtrim( $buffer ), ';' );
				$buffer = '';
				$sql    = self::rewrite_statement( $sql, $st, $job );
				if ( str_starts_with( $sql, 'INSERT INTO' ) ) {
					$sql = $replacer->replace_in_statement( $sql );
				}
				self::query( $sql );
				++$st['count'];
				$st['offset'] = ftell( $fh );
				if ( $job->out_of_time() ) {
					break;
				}
			}
			$done = feof( $fh ) || false === fgets( $fh );
		} finally {
			fclose( $fh );
			self::query( 'SET FOREIGN_KEY_CHECKS = 1' );
			$job->data['restore'] = $st;
		}
		$job->status(
			/* translators: 1: percent, 2: statements run */
			sprintf( __( 'Importing database… %1$d%% (%2$s statements)', 'ehowme-migrate' ), (int) ( 100 * $st['offset'] / $size ), number_format_i18n( $st['count'] ) ),
			10 + (int) ( 50 * $st['offset'] / $size )
		);
		return $done;
	}

	/**
	 * Point table names at the temporary prefix and fix collations the server lacks.
	 */
	private static function rewrite_statement( string $sql, array &$st, EMG_Job $job ): string {
		$map_name = static function ( string $name ) use ( &$st ): string {
			if ( isset( $st['tables'][ $name ] ) ) {
				return $st['tables'][ $name ]['tmp'];
			}
			$old  = (string) $st['old_prefix'];
			$rest = ( '' !== $old && str_starts_with( $name, $old ) ) ? substr( $name, strlen( $old ) ) : $name;
			$tmp  = $st['tmp_prefix'] . $rest;
			if ( strlen( $tmp ) > 64 ) {
				/* translators: %s: table name */
				throw new RuntimeException( sprintf( __( 'Table name too long to import safely: %s', 'ehowme-migrate' ), $name ) );
			}
			$final               = ( '' !== $old && str_starts_with( $name, $old ) ) ? $st['new_prefix'] . $rest : $name;
			$st['tables'][ $name ] = array(
				'tmp'   => $tmp,
				'final' => $final,
			);
			return $tmp;
		};

		if ( preg_match( '/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO|LOCK TABLES)\s+`((?:[^`]|``)+)`/', $sql, $m ) ) {
			$name = str_replace( '``', '`', $m[2] );
			$sql  = $m[1] . ' ' . self::quote_ident( $map_name( $name ) ) . substr( $sql, strlen( $m[0] ) );
		}
		if ( str_starts_with( $sql, 'CREATE TABLE' ) ) {
			$sql = (string) preg_replace_callback(
				'/REFERENCES\s+`((?:[^`]|``)+)`/',
				static fn( $r ) => 'REFERENCES ' . self::quote_ident( $map_name( str_replace( '``', '`', $r[1] ) ) ),
				$sql
			);
			$sql = (string) preg_replace_callback(
				'/CONSTRAINT\s+`((?:[^`]|``)+)`/',
				static function ( $r ) use ( $st ) {
					$name = (string) preg_replace( '/^emg[a-f0-9]{4}_/', '', str_replace( '``', '`', $r[1] ) );
					return 'CONSTRAINT ' . self::quote_ident( substr( 'emg' . substr( (string) $st['tmp_prefix'], 4, 4 ) . '_' . $name, 0, 64 ) );
				},
				$sql
			);
			$sql = (string) preg_replace_callback(
				'/\b(utf8mb4|utf8mb3|utf8)_[a-z0-9_]+\b/i',
				static function ( $r ) use ( &$st ) {
					return self::usable_collation( $r[0], $st );
				},
				$sql
			);
		}
		return $sql;
	}

	private static function usable_collation( string $collation, array &$st ): string {
		$key = strtolower( $collation );
		if ( ! isset( $st['collations'][ $key ] ) ) {
			$ok                        = ! empty( self::rows( 'SHOW COLLATION WHERE Collation = ' . self::quote( $key ) ) );
			$st['collations'][ $key ] = $ok;
		}
		if ( $st['collations'][ $key ] ) {
			return $collation;
		}
		$charset = str_starts_with( $key, 'utf8mb4' ) ? 'utf8mb4' : 'utf8mb3';
		if ( ! str_contains( $key, '_' ) ) {
			return $collation;
		}
		foreach ( array( $charset . '_unicode_520_ci', $charset . '_unicode_ci', 'utf8_general_ci' ) as $fallback ) {
			if ( ! isset( $st['collations'][ $fallback ] ) ) {
				$st['collations'][ $fallback ] = ! empty( self::rows( 'SHOW COLLATION WHERE Collation = ' . self::quote( $fallback ) ) );
			}
			if ( $st['collations'][ $fallback ] ) {
				return $fallback;
			}
		}
		return $collation;
	}

	/**
	 * Swap the imported temporary tables in place of the live ones in one RENAME.
	 */
	public static function swap_tables( array $tables ): void {
		$renames = array();
		$drops   = array();
		foreach ( $tables as $t ) {
			if ( ! self::table_exists( $t['tmp'] ) ) {
				continue;
			}
			if ( self::table_exists( $t['final'] ) ) {
				$old       = substr( 'emgold_' . $t['final'], 0, 64 );
				self::query( 'DROP TABLE IF EXISTS ' . self::quote_ident( $old ) );
				$renames[] = self::quote_ident( $t['final'] ) . ' TO ' . self::quote_ident( $old );
				$drops[]   = self::quote_ident( $old );
			}
			$renames[] = self::quote_ident( $t['tmp'] ) . ' TO ' . self::quote_ident( $t['final'] );
		}
		if ( $renames ) {
			self::query( 'SET FOREIGN_KEY_CHECKS = 0' );
			self::query( 'RENAME TABLE ' . implode( ', ', $renames ) );
			if ( $drops ) {
				self::query( 'DROP TABLE IF EXISTS ' . implode( ', ', $drops ) );
			}
			self::query( 'SET FOREIGN_KEY_CHECKS = 1' );
		}
	}

	public static function drop_tables( array $tables ): void {
		$names = array();
		foreach ( $tables as $t ) {
			$names[] = self::quote_ident( $t['tmp'] );
		}
		if ( $names ) {
			try {
				self::query( 'DROP TABLE IF EXISTS ' . implode( ', ', $names ) );
			} catch ( RuntimeException $e ) {
				unset( $e ); // best effort clean-up
			}
		}
	}
}
