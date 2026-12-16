<?php
/**
 * Serialization-safe search/replace for database values.
 *
 * WordPress stores arrays and objects as PHP-serialized text, where every string
 * carries its byte length (s:20:"https://old.example";). A plain text replace
 * breaks those lengths. This class walks the serialized structure itself
 * (never calling unserialize(), so no objects are created), replaces inside
 * each string and writes the corrected lengths back. Strings that are
 * themselves serialized (double-serialized values) are handled recursively.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

final class EMG_Replacer {

	private const MAX_DEPTH = 512;

	/** @var array<string, string> */
	private array $pairs;

	/** @var string[] */
	private array $needles;

	/**
	 * @param array<string, string> $pairs old => new
	 */
	public function __construct( array $pairs ) {
		$clean = array();
		foreach ( $pairs as $old => $new ) {
			$old = (string) $old;
			$new = (string) $new;
			if ( '' !== $old && $old !== $new ) {
				$clean[ $old ] = $new;
			}
		}
		$this->pairs   = $clean;
		$this->needles = array_keys( $clean );
	}

	public function is_empty(): bool {
		return empty( $this->pairs );
	}

	/** @return array<string, string> */
	public function pairs(): array {
		return $this->pairs;
	}

	public function contains_needle( string $haystack ): bool {
		foreach ( $this->needles as $needle ) {
			if ( str_contains( $haystack, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Replace inside one database value (plain text or serialized data).
	 */
	public function replace_value( string $value, int $depth = 0 ): string {
		if ( empty( $this->pairs ) || ! $this->contains_needle( $value ) ) {
			return $value;
		}
		if ( $depth < self::MAX_DEPTH && self::looks_serialized( $value ) ) {
			$pos    = 0;
			$result = $this->parse( $value, $pos, $depth + 1, true );
			if ( null !== $result && strlen( $value ) === $pos ) {
				return $result;
			}
		}
		return strtr( $value, $this->pairs );
	}

	public static function looks_serialized( string $value ): bool {
		if ( strlen( $value ) < 2 ) {
			return false;
		}
		if ( 'N;' === $value ) {
			return true;
		}
		return (bool) preg_match( '/^(?:[aOCE]:\d+:|s:\d+:"|[idb]:[^;]*;$|[idb]:)/', $value );
	}

	/**
	 * Parse one serialized value starting at $pos and return it rebuilt with
	 * replacements applied, or null if the text is not valid serialized data.
	 */
	private function parse( string $d, int &$pos, int $depth, bool $replace ): ?string {
		if ( $depth > self::MAX_DEPTH || ! isset( $d[ $pos ] ) ) {
			return null;
		}
		$type = $d[ $pos ];
		switch ( $type ) {
			case 's':
				$len = $this->read_length( $d, $pos, 's' );
				if ( null === $len || ! isset( $d[ $pos ] ) || '"' !== $d[ $pos ] ) {
					return null;
				}
				++$pos;
				if ( $pos + $len + 2 > strlen( $d ) ) {
					return null;
				}
				$str  = substr( $d, $pos, $len );
				$pos += $len;
				if ( '";' !== substr( $d, $pos, 2 ) ) {
					return null;
				}
				$pos += 2;
				if ( $replace ) {
					$str = $this->replace_value( $str, $depth );
				}
				return 's:' . strlen( $str ) . ':"' . $str . '";';

			case 'i':
			case 'd':
			case 'b':
			case 'r':
			case 'R':
				if ( ! isset( $d[ $pos + 1 ] ) || ':' !== $d[ $pos + 1 ] ) {
					return null;
				}
				$end = strpos( $d, ';', $pos + 2 );
				if ( false === $end ) {
					return null;
				}
				$out = substr( $d, $pos, $end - $pos + 1 );
				$pos = $end + 1;
				return $out;

			case 'N':
				if ( ';' !== ( $d[ $pos + 1 ] ?? '' ) ) {
					return null;
				}
				$pos += 2;
				return 'N;';

			case 'a':
				$count = $this->read_length( $d, $pos, 'a' );
				if ( null === $count || '{' !== ( $d[ $pos ] ?? '' ) ) {
					return null;
				}
				++$pos;
				$body = $this->parse_members( $d, $pos, $count, $depth );
				if ( null === $body ) {
					return null;
				}
				return 'a:' . $count . ':{' . $body . '}';

			case 'O':
				$class_len = $this->read_length( $d, $pos, 'O' );
				if ( null === $class_len || '"' !== ( $d[ $pos ] ?? '' ) ) {
					return null;
				}
				$class = substr( $d, $pos + 1, $class_len );
				$pos  += 1 + $class_len;
				if ( '":' !== substr( $d, $pos, 2 ) ) {
					return null;
				}
				++$pos; // now at ':'
				$colon = strpos( $d, ':', $pos + 1 );
				if ( false === $colon ) {
					return null;
				}
				$count_str = substr( $d, $pos + 1, $colon - $pos - 1 );
				if ( ! ctype_digit( $count_str ) ) {
					return null;
				}
				$count = (int) $count_str;
				$pos   = $colon + 1;
				if ( '{' !== ( $d[ $pos ] ?? '' ) ) {
					return null;
				}
				++$pos;
				$body = $this->parse_members( $d, $pos, $count, $depth );
				if ( null === $body ) {
					return null;
				}
				return 'O:' . strlen( $class ) . ':"' . $class . '":' . $count . ':{' . $body . '}';

			case 'C':
				// Custom-serialized object: its payload format belongs to the class, keep it untouched.
				$start     = $pos;
				$class_len = $this->read_length( $d, $pos, 'C' );
				if ( null === $class_len ) {
					return null;
				}
				$pos += 1 + $class_len; // skip "Class
				if ( '":' !== substr( $d, $pos, 2 ) ) {
					return null;
				}
				++$pos;
				$colon = strpos( $d, ':', $pos + 1 );
				if ( false === $colon ) {
					return null;
				}
				$data_len = (int) substr( $d, $pos + 1, $colon - $pos - 1 );
				$pos      = $colon + 1 + 1 + $data_len; // ":{" + data
				if ( '}' !== ( $d[ $pos ] ?? '' ) ) {
					return null;
				}
				++$pos;
				return substr( $d, $start, $pos - $start );

			case 'E':
				$start = $pos;
				$len   = $this->read_length( $d, $pos, 'E' );
				if ( null === $len ) {
					return null;
				}
				$pos += 1 + $len;
				if ( '";' !== substr( $d, $pos, 2 ) ) {
					return null;
				}
				$pos += 2;
				return substr( $d, $start, $pos - $start );
		}
		return null;
	}

	/**
	 * Array/object members: keys are kept exactly, values get replacements.
	 */
	private function parse_members( string $d, int &$pos, int $count, int $depth ): ?string {
		$body = '';
		for ( $i = 0; $i < $count; $i++ ) {
			$key = $this->parse( $d, $pos, $depth + 1, false );
			if ( null === $key ) {
				return null;
			}
			$value = $this->parse( $d, $pos, $depth + 1, true );
			if ( null === $value ) {
				return null;
			}
			$body .= $key . $value;
		}
		if ( '}' !== ( $d[ $pos ] ?? '' ) ) {
			return null;
		}
		++$pos;
		return $body;
	}

	/**
	 * Reads "<type>:<digits>:" at $pos and leaves $pos after the second colon.
	 */
	private function read_length( string $d, int &$pos, string $type ): ?int {
		if ( $type !== ( $d[ $pos ] ?? '' ) || ':' !== ( $d[ $pos + 1 ] ?? '' ) ) {
			return null;
		}
		$colon = strpos( $d, ':', $pos + 2 );
		if ( false === $colon ) {
			return null;
		}
		$digits = substr( $d, $pos + 2, $colon - $pos - 2 );
		if ( '' === $digits || ! ctype_digit( $digits ) ) {
			return null;
		}
		$pos = $colon + 1;
		return (int) $digits;
	}

	// ------------------------------------------------------------------
	// SQL helpers: values in our dump are single-quoted MySQL literals.
	// ------------------------------------------------------------------

	public static function sql_escape( string $value ): string {
		return strtr(
			$value,
			array(
				"\\"   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				'"'    => '\\"',
				"\x1a" => '\\Z',
			)
		);
	}

	public static function sql_unescape( string $value ): string {
		if ( ! str_contains( $value, '\\' ) ) {
			return $value;
		}
		return (string) preg_replace_callback(
			'/\\\\(.)/s',
			static function ( array $m ): string {
				return match ( $m[1] ) {
					'0'     => "\0",
					'n'     => "\n",
					'r'     => "\r",
					'Z'     => "\x1a",
					't'     => "\t",
					'b'     => "\x08",
					default => $m[1],
				};
			},
			$value
		);
	}

	/**
	 * Apply replacements to every quoted literal of one SQL statement.
	 */
	public function replace_in_statement( string $sql ): string {
		if ( empty( $this->pairs ) ) {
			return $sql;
		}
		// Fast exit: none of the old values (as they look inside SQL) appear.
		$found = false;
		foreach ( $this->needles as $needle ) {
			if ( str_contains( $sql, self::sql_escape( $needle ) ) ) {
				$found = true;
				break;
			}
		}
		if ( ! $found ) {
			return $sql;
		}
		$out = '';
		$len = strlen( $sql );
		$i   = 0;
		while ( $i < $len ) {
			$q = strpos( $sql, "'", $i );
			if ( false === $q ) {
				$out .= substr( $sql, $i );
				break;
			}
			$out .= substr( $sql, $i, $q - $i );
			// find the closing quote, skipping backslash escapes
			$j = $q + 1;
			while ( $j < $len ) {
				$j += strcspn( $sql, "'\\", $j );
				if ( $j >= $len ) {
					break;
				}
				if ( '\\' === $sql[ $j ] ) {
					$j += 2;
					continue;
				}
				if ( isset( $sql[ $j + 1 ] ) && "'" === $sql[ $j + 1 ] ) { // '' inside a literal
					$j += 2;
					continue;
				}
				break;
			}
			if ( $j >= $len ) { // unterminated: leave the rest as is
				$out .= substr( $sql, $q );
				break;
			}
			$literal = substr( $sql, $q + 1, $j - $q - 1 );
			$value   = self::sql_unescape( str_replace( "''", "\\'", $literal ) );
			$new     = $this->replace_value( $value );
			$out    .= "'" . ( $new === $value ? $literal : self::sql_escape( $new ) ) . "'";
			$i       = $j + 1;
		}
		return $out;
	}

	/**
	 * Build the old => new pairs for moving a site from one address/folder to another.
	 *
	 * @return array<string, string>
	 */
	public static function migration_pairs( array $from, array $to ): array {
		$pairs = array();
		$urls  = array(
			array( (string) ( $from['home_url'] ?? '' ), (string) ( $to['home_url'] ?? '' ) ),
			array( (string) ( $from['site_url'] ?? '' ), (string) ( $to['site_url'] ?? '' ) ),
			array( (string) ( $from['uploads_url'] ?? '' ), (string) ( $to['uploads_url'] ?? '' ) ),
		);
		foreach ( $urls as [ $old, $new ] ) {
			$old = untrailingslashit( $old );
			$new = untrailingslashit( $new );
			if ( '' === $old || '' === $new || $old === $new ) {
				continue;
			}
			$variants = array( $old );
			// the same old address with the other scheme
			if ( str_starts_with( $old, 'https://' ) ) {
				$variants[] = 'http://' . substr( $old, 8 );
			} elseif ( str_starts_with( $old, 'http://' ) ) {
				$variants[] = 'https://' . substr( $old, 7 );
			}
			// protocol-relative
			$variants[] = preg_replace( '#^https?:#', '', $old );
			foreach ( $variants as $variant ) {
				$target = str_starts_with( $variant, '//' ) ? (string) preg_replace( '#^https?:#', '', $new ) : $new;
				if ( $variant === $target ) {
					continue;
				}
				$pairs[ $variant ]                            = $target;
				$pairs[ str_replace( '/', '\\/', $variant ) ] = str_replace( '/', '\\/', $target ); // JSON
				$pairs[ rawurlencode( $variant ) ]            = rawurlencode( $target );          // URL-encoded
			}
		}
		$paths = array(
			array( (string) ( $from['abspath'] ?? '' ), (string) ( $to['abspath'] ?? '' ) ),
			array( (string) ( $from['content_dir'] ?? '' ), (string) ( $to['content_dir'] ?? '' ) ),
		);
		foreach ( $paths as [ $old, $new ] ) {
			$old = untrailingslashit( str_replace( '\\', '/', $old ) );
			$new = untrailingslashit( str_replace( '\\', '/', $new ) );
			if ( strlen( $old ) > 1 && '' !== $new && $old !== $new ) {
				$pairs[ $old ] = $new;
			}
		}
		unset( $pairs[''] );
		return $pairs;
	}
}
