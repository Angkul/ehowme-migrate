<?php
/**
 * Minimal tar (ustar + GNU long names) reader/writer used for uncompressed archives.
 * Tar is append-only, so a big file can be written or read across many short requests.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

final class EMG_Tar {

	public const BLOCK = 512;

	/**
	 * Header block(s) for one regular file. Long paths get a GNU "././@LongLink" entry first.
	 */
	public static function header( string $name, int $size, int $mtime, string $type = '0' ): string {
		$out = '';
		if ( strlen( $name ) > 100 ) {
			[ $prefix, $short ] = self::split_name( $name );
			if ( null === $prefix ) {
				$long  = $name . "\0";
				$out  .= self::raw_header( '././@LongLink', strlen( $long ), 0, 'L', '' );
				$out  .= self::pad( $long );
				$out  .= self::raw_header( substr( $name, 0, 100 ), $size, $mtime, $type, '' );
				return $out;
			}
			return self::raw_header( $short, $size, $mtime, $type, $prefix );
		}
		return self::raw_header( $name, $size, $mtime, $type, '' );
	}

	/** @return array{0:?string,1:string} */
	private static function split_name( string $name ): array {
		$len = strlen( $name );
		for ( $i = $len - 1; $i > 0; $i-- ) {
			if ( '/' === $name[ $i ] && $i <= 155 && ( $len - $i - 1 ) <= 100 && ( $len - $i - 1 ) > 0 ) {
				return array( substr( $name, 0, $i ), substr( $name, $i + 1 ) );
			}
		}
		return array( null, $name );
	}

	private static function octal( int $value, int $width ): string {
		return str_pad( decoct( $value ), $width - 1, '0', STR_PAD_LEFT ) . "\0";
	}

	private static function size_field( int $size ): string {
		if ( $size < 8589934592 ) { // 8^11
			return self::octal( $size, 12 );
		}
		// GNU base-256 for files of 8 GB and more
		$bytes = '';
		for ( $i = 0; $i < 11; $i++ ) {
			$bytes = chr( $size & 0xff ) . $bytes;
			$size  = intdiv( $size, 256 );
		}
		return chr( 0x80 ) . $bytes;
	}

	private static function raw_header( string $name, int $size, int $mtime, string $type, string $prefix ): string {
		$h  = str_pad( substr( $name, 0, 100 ), 100, "\0" );
		$h .= self::octal( '5' === $type ? 0755 : 0644, 8 );
		$h .= self::octal( 0, 8 );
		$h .= self::octal( 0, 8 );
		$h .= self::size_field( $size );
		$h .= self::octal( max( 0, $mtime ), 12 );
		$h .= '        '; // checksum placeholder
		$h .= $type;
		$h .= str_repeat( "\0", 100 );
		$h .= "ustar\0" . '00';
		$h .= str_pad( 'www', 32, "\0" );
		$h .= str_pad( 'www', 32, "\0" );
		$h .= self::octal( 0, 8 );
		$h .= self::octal( 0, 8 );
		$h .= str_pad( substr( $prefix, 0, 155 ), 155, "\0" );
		$h  = str_pad( $h, self::BLOCK, "\0" );
		$sum = 0;
		for ( $i = 0; $i < self::BLOCK; $i++ ) {
			$sum += ord( $h[ $i ] );
		}
		$chk = str_pad( decoct( $sum ), 6, '0', STR_PAD_LEFT ) . "\0 ";
		return substr_replace( $h, $chk, 148, 8 );
	}

	public static function pad( string $data ): string {
		$rem = strlen( $data ) % self::BLOCK;
		return 0 === $rem ? $data : $data . str_repeat( "\0", self::BLOCK - $rem );
	}

	public static function padding_for( int $size ): int {
		$rem = $size % self::BLOCK;
		return 0 === $rem ? 0 : self::BLOCK - $rem;
	}

	public static function end_blocks(): string {
		return str_repeat( "\0", self::BLOCK * 2 );
	}

	/**
	 * Read the next entry header at the current position.
	 *
	 * @param resource $fh
	 * @return array{name:string,size:int,type:string,mtime:int}|null  null at the end of the archive
	 */
	public static function read_header( $fh ): ?array {
		$long_name = null;
		$pax       = array();
		while ( true ) {
			$block = fread( $fh, self::BLOCK );
			if ( false === $block || strlen( $block ) < self::BLOCK ) {
				return null;
			}
			if ( trim( $block, "\0" ) === '' ) {
				return null;
			}
			$name   = rtrim( substr( $block, 0, 100 ), "\0" );
			$size   = self::parse_size( substr( $block, 124, 12 ) );
			$mtime  = (int) octdec( trim( substr( $block, 136, 12 ), "\0 " ) );
			$type   = $block[156];
			$magic  = substr( $block, 257, 5 );
			$prefix = 'ustar' === $magic ? rtrim( substr( $block, 345, 155 ), "\0" ) : '';
			if ( 'L' === $type ) {
				$data      = self::read_exact( $fh, $size + self::padding_for( $size ) );
				$long_name = rtrim( substr( $data, 0, $size ), "\0" );
				continue;
			}
			if ( 'x' === $type || 'g' === $type ) {
				$data = substr( self::read_exact( $fh, $size + self::padding_for( $size ) ), 0, $size );
				if ( 'x' === $type ) {
					$pax = self::parse_pax( $data );
				}
				continue;
			}
			$full = '' !== $prefix ? $prefix . '/' . $name : $name;
			if ( null !== $long_name ) {
				$full = $long_name;
			}
			if ( isset( $pax['path'] ) ) {
				$full = $pax['path'];
			}
			if ( isset( $pax['size'] ) ) {
				$size = (int) $pax['size'];
			}
			return array(
				'name'  => $full,
				'size'  => $size,
				'type'  => "\0" === $type ? '0' : $type,
				'mtime' => $mtime,
			);
		}
	}

	private static function parse_size( string $field ): int {
		if ( ( ord( $field[0] ) & 0x80 ) !== 0 ) {
			$size = 0;
			for ( $i = 1; $i < 12; $i++ ) {
				$size = $size * 256 + ord( $field[ $i ] );
			}
			return $size;
		}
		return (int) octdec( trim( $field, "\0 " ) );
	}

	/** @return array<string,string> */
	private static function parse_pax( string $data ): array {
		$out = array();
		$pos = 0;
		$len = strlen( $data );
		while ( $pos < $len ) {
			$space = strpos( $data, ' ', $pos );
			if ( false === $space ) {
				break;
			}
			$rec_len = (int) substr( $data, $pos, $space - $pos );
			if ( $rec_len <= 0 ) {
				break;
			}
			$record = substr( $data, $space + 1, $rec_len - ( $space - $pos ) - 2 );
			$eq     = strpos( $record, '=' );
			if ( false !== $eq ) {
				$out[ substr( $record, 0, $eq ) ] = substr( $record, $eq + 1 );
			}
			$pos += $rec_len;
		}
		return $out;
	}

	/** @param resource $fh */
	private static function read_exact( $fh, int $len ): string {
		$out = '';
		while ( strlen( $out ) < $len ) {
			$chunk = fread( $fh, $len - strlen( $out ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$out .= $chunk;
		}
		return $out;
	}
}
