<?php
/**
 * The plugin's private storage folder: finished backups, job state and work files.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

final class EMG_Storage {

	public const DIR_NAME = 'ehowme-migrate-storage';

	/** Free space needed for an import: archive size × factor + extra (Ai1wm import.min.js checkDiskSpace, constants.php:509/514). */
	public const DISK_SPACE_FACTOR = 2;
	public const DISK_SPACE_EXTRA  = 300 * 1024 * 1024;

	public static function base_dir(): string {
		$dir = WP_CONTENT_DIR . '/' . self::DIR_NAME;
		return (string) apply_filters( 'emg_storage_dir', $dir );
	}

	public static function backups_dir(): string {
		return self::base_dir() . '/backups';
	}

	public static function jobs_dir(): string {
		return self::base_dir() . '/jobs';
	}

	public static function work_dir( string $job_id ): string {
		return self::base_dir() . '/work/' . $job_id;
	}

	/**
	 * Create the folders and the files that stop web visitors from reading them.
	 */
	public static function ensure(): void {
		$base = self::base_dir();
		foreach ( array( $base, self::backups_dir(), self::jobs_dir(), $base . '/work' ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}
			self::protect( $dir );
		}
	}

	private static function protect( string $dir ): void {
		$files = array(
			'.htaccess'  => "# eHowMe Migrate: private files\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\nOptions -Indexes\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
			'index.html' => '',
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <authorization>\n      <deny users=\"*\" />\n    </authorization>\n  </system.webServer>\n</configuration>\n",
		);
		foreach ( $files as $name => $content ) {
			$path = $dir . '/' . $name;
			if ( ! file_exists( $path ) ) {
				@file_put_contents( $path, $content ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}

	public static function is_backup_name( string $name ): bool {
		return (bool) preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,200}\.(zip|tar)$/', $name );
	}

	/**
	 * Full path of a stored backup, or null when the name is not a stored backup.
	 */
	public static function backup_path( string $name ): ?string {
		if ( ! self::is_backup_name( $name ) ) {
			return null;
		}
		$path = self::backups_dir() . '/' . $name;
		return is_file( $path ) ? $path : null;
	}

	/**
	 * @return array<int, array{name:string,size:int,mtime:int,meta:array}>
	 */
	public static function list_backups(): array {
		$out = array();
		$dir = self::backups_dir();
		if ( ! is_dir( $dir ) ) {
			return $out;
		}
		foreach ( (array) scandir( $dir ) as $name ) {
			if ( ! is_string( $name ) || ! self::is_backup_name( $name ) ) {
				continue;
			}
			$path  = $dir . '/' . $name;
			$meta  = array();
			$side  = $path . '.json';
			if ( is_file( $side ) ) {
				$decoded = json_decode( (string) file_get_contents( $side ), true );
				$meta    = is_array( $decoded ) ? $decoded : array();
			}
			$out[] = array(
				'name'  => $name,
				'size'  => (int) filesize( $path ),
				'mtime' => (int) filemtime( $path ),
				'meta'  => $meta,
			);
		}
		usort( $out, static fn( $a, $b ) => $b['mtime'] <=> $a['mtime'] );
		return $out;
	}

	public static function write_meta( string $backup_path, array $meta ): void {
		file_put_contents( $backup_path . '.json', (string) wp_json_encode( $meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	public static function read_meta( string $backup_path ): array {
		$side = $backup_path . '.json';
		if ( ! is_file( $side ) ) {
			return array();
		}
		$decoded = json_decode( (string) file_get_contents( $side ), true );
		return is_array( $decoded ) ? $decoded : array();
	}

	public static function delete_backup( string $name ): bool {
		$path = self::backup_path( $name );
		if ( null === $path ) {
			return false;
		}
		@unlink( $path . '.json' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return @unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	public static function rrmdir( string $dir ): void {
		if ( '' === $dir || ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		$base = realpath( self::base_dir() );
		$real = realpath( $dir );
		if ( false === $base || false === $real || ! str_starts_with( $real, $base ) ) {
			return; // never delete outside our storage folder
		}
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			} else {
				@unlink( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Remove job files and work folders older than a day (runs daily via WP-Cron).
	 */
	public static function cleanup( int $max_age = DAY_IN_SECONDS ): void {
		$now = time();
		foreach ( (array) glob( self::jobs_dir() . '/*.json' ) as $file ) {
			if ( is_string( $file ) && $now - (int) filemtime( $file ) > $max_age ) {
				$id = basename( $file, '.json' );
				@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				@unlink( self::jobs_dir() . '/' . $id . '.lock' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
		foreach ( (array) glob( self::base_dir() . '/work/*', GLOB_ONLYDIR ) as $dir ) {
			if ( is_string( $dir ) && $now - (int) filemtime( $dir ) > $max_age ) {
				self::rrmdir( $dir );
			}
		}
	}

	public static function free_space( string $dir ): ?float {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return null;
		}
		$free = @disk_free_space( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return false === $free ? null : (float) $free;
	}
}
