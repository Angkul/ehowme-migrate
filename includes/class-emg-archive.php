<?php
/**
 * The single backup archive: zip through ZipArchive (default) or plain tar (fallback).
 *
 * Layout inside the archive:
 *   manifest.json        what was exported and from where
 *   wp-content/...       the site's wp-content files
 *   database.sql         the database dump (last, so a cut-off archive is easy to spot)
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

final class EMG_Archive {

	public const MANIFEST = 'manifest.json';
	public const DATABASE = 'database.sql';
	public const CONTENT  = 'wp-content/';

	/** File types that are already compressed: stored as-is in zips to save time. */
	private const STORE_EXT = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp4', 'm4v', 'mov', 'webm', 'mp3', 'm4a', 'ogg', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'woff', 'woff2', 'pdf', 'wpress', 'jar' );

	public static function zip_available(): bool {
		return class_exists( 'ZipArchive' );
	}

	/**
	 * Which format to write: the setting (zip by default), falling back to tar without ZipArchive.
	 */
	public static function choose_format(): string {
		$wanted = EMG_Settings::get( 'archive_format' );
		if ( 'tar' === $wanted ) {
			return 'tar';
		}
		return self::zip_available() ? 'zip' : 'tar';
	}

	public static function detect_format( string $path ): ?string {
		$fh = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $fh ) {
			return null;
		}
		$head = (string) fread( $fh, 512 );
		fclose( $fh );
		if ( str_starts_with( $head, "PK\x03\x04" ) || str_starts_with( $head, "PK\x05\x06" ) ) {
			return 'zip';
		}
		if ( strlen( $head ) >= 262 && 'ustar' === substr( $head, 257, 5 ) ) {
			return 'tar';
		}
		return null;
	}

	// ----------------------------------------------------------------- zip

	private static function open_zip( string $archive, int $flags ): ZipArchive {
		$zip = new ZipArchive();
		$res = $zip->open( $archive, $flags );
		if ( true !== $res ) {
			/* translators: %d: ZipArchive error code */
			throw new RuntimeException( sprintf( __( 'Could not open the zip archive (error %d).', 'ehowme-migrate' ), (int) $res ) );
		}
		return $zip;
	}

	/**
	 * Add a batch of files to the zip in one open/close cycle.
	 *
	 * @param array<int, array{0:string,1:string}> $entries [absolute path, name inside archive]
	 */
	public static function zip_add_batch( string $archive, array $entries, array $strings = array() ): void {
		$zip = self::open_zip( $archive, ZipArchive::CREATE );
		foreach ( $strings as $name => $content ) {
			$zip->addFromString( $name, $content );
		}
		foreach ( $entries as [ $abs, $name ] ) {
			if ( ! $zip->addFile( $abs, $name ) ) {
				continue;
			}
			$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			$zip->setCompressionName( $name, in_array( $ext, self::STORE_EXT, true ) ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE );
		}
		if ( ! $zip->close() ) {
			/* translators: %s: error text from ZipArchive */
			throw new RuntimeException( sprintf( __( 'Could not write the zip archive: %s', 'ehowme-migrate' ), $zip->getStatusString() ) );
		}
	}

	public static function zip_open_read( string $archive ): ZipArchive {
		return self::open_zip( $archive, ZipArchive::RDONLY );
	}

	// ----------------------------------------------------------------- tar

	public static function tar_add_string( string $archive, string $name, string $content ): void {
		$data = EMG_Tar::header( $name, strlen( $content ), time() ) . EMG_Tar::pad( $content );
		if ( false === file_put_contents( $archive, $data, FILE_APPEND ) ) {
			throw new RuntimeException( __( 'Could not write to the archive. Is the disk full?', 'ehowme-migrate' ) );
		}
	}

	/**
	 * Append (part of) one file. Call again with the returned offset until it reports done.
	 *
	 * @return array{offset:int,done:bool}
	 */
	public static function tar_append_file( string $archive, string $abs, string $name, int $size, int $mtime, int $offset, float $deadline ): array {
		$out = fopen( $archive, 'ab' );
		if ( false === $out ) {
			throw new RuntimeException( __( 'Could not write to the archive. Is the disk full?', 'ehowme-migrate' ) );
		}
		try {
			if ( 0 === $offset ) {
				fwrite( $out, EMG_Tar::header( $name, $size, $mtime ) );
			}
			$in = @fopen( $abs, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $in && $offset > 0 ) {
				fseek( $in, $offset );
			}
			while ( $offset < $size ) {
				$want  = (int) min( 1048576, $size - $offset );
				$chunk = false !== $in ? fread( $in, $want ) : '';
				if ( false === $chunk || '' === $chunk ) {
					// File shrank since it was listed: fill the declared size with zeros.
					$chunk = str_repeat( "\0", $want );
				}
				if ( false === fwrite( $out, $chunk ) ) {
					throw new RuntimeException( __( 'Could not write to the archive. Is the disk full?', 'ehowme-migrate' ) );
				}
				$offset += strlen( $chunk );
				if ( microtime( true ) >= $deadline && $offset < $size ) {
					if ( false !== $in ) {
						fclose( $in );
					}
					return array( 'offset' => $offset, 'done' => false );
				}
			}
			if ( false !== $in ) {
				fclose( $in );
			}
			$pad = EMG_Tar::padding_for( $size );
			if ( $pad > 0 ) {
				fwrite( $out, str_repeat( "\0", $pad ) );
			}
			return array( 'offset' => $offset, 'done' => true );
		} finally {
			fclose( $out );
		}
	}

	public static function tar_finish( string $archive ): void {
		file_put_contents( $archive, EMG_Tar::end_blocks(), FILE_APPEND );
	}

	// ------------------------------------------------------------ manifest

	public static function read_manifest( string $archive, string $format ): ?array {
		$json = null;
		if ( 'zip' === $format ) {
			if ( ! self::zip_available() ) {
				throw new RuntimeException( __( 'This backup is a zip file, but the ZipArchive extension is not installed on this server. Ask your host to enable it, or export the source site again with the "Uncompressed (.tar)" format.', 'ehowme-migrate' ) );
			}
			$zip  = self::zip_open_read( $archive );
			$json = $zip->getFromName( self::MANIFEST );
			$zip->close();
		} else {
			$fh = fopen( $archive, 'rb' );
			if ( false !== $fh ) {
				for ( $i = 0; $i < 5; $i++ ) {
					$h = EMG_Tar::read_header( $fh );
					if ( null === $h ) {
						break;
					}
					if ( self::MANIFEST === $h['name'] ) {
						$json = $h['size'] > 0 ? fread( $fh, $h['size'] ) : '';
						break;
					}
					fseek( $fh, $h['size'] + EMG_Tar::padding_for( $h['size'] ), SEEK_CUR );
				}
				fclose( $fh );
			}
		}
		if ( ! is_string( $json ) || '' === $json ) {
			return null;
		}
		$data = json_decode( $json, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Is this a safe relative path inside wp-content? Returns the cleaned path or null.
	 */
	public static function safe_relative( string $name ): ?string {
		$name = str_replace( '\\', '/', $name );
		if ( '' === $name || str_starts_with( $name, '/' ) || str_contains( $name, "\0" ) || preg_match( '#^[A-Za-z]:#', $name ) ) {
			return null;
		}
		foreach ( explode( '/', $name ) as $part ) {
			if ( '..' === $part ) {
				return null;
			}
		}
		return $name;
	}
}
