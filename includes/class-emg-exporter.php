<?php
/**
 * Export job: list files → dump database → pack archive → (optional) upload to Google Drive.
 * Also runs "upload an existing backup to Google Drive" jobs.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

final class EMG_Exporter {

	public const OPTION_KEYS = array( 'no_database', 'no_spam_comments', 'no_post_revisions', 'no_media', 'no_themes', 'no_plugins', 'no_muplugins', 'no_cache' );

	private const ZIP_BATCH_START = 32 * 1024 * 1024;
	private const ZIP_BATCH_MIN   = 8 * 1024 * 1024;
	private const ZIP_BATCH_MAX   = 1024 * 1024 * 1024;
	private const ZIP_BATCH_FILES = 2000;

	public static function start( array $raw_options, string $destination ): EMG_Job {
		$options = array();
		foreach ( self::OPTION_KEYS as $key ) {
			$options[ $key ] = ! empty( $raw_options[ $key ] );
		}
		if ( 'gdrive' === $destination && ! EMG_GDrive::is_connected() ) {
			throw new RuntimeException( __( 'Google Drive is not connected yet. Open Settings to connect it.', 'ehowme-migrate' ) );
		}
		return EMG_Job::create(
			'export',
			array(
				'options'     => $options,
				'destination' => 'gdrive' === $destination ? 'gdrive' : 'download',
			)
		);
	}

	public static function start_drive_upload( string $backup_name ): EMG_Job {
		$path = EMG_Storage::backup_path( $backup_name );
		if ( null === $path ) {
			throw new RuntimeException( __( 'That backup was not found.', 'ehowme-migrate' ) );
		}
		if ( ! EMG_GDrive::is_connected() ) {
			throw new RuntimeException( __( 'Google Drive is not connected yet. Open Settings to connect it.', 'ehowme-migrate' ) );
		}
		$job                       = EMG_Job::create( 'upload' );
		$job->data['step']         = 'gdrive_start';
		$job->data['upload']       = self::upload_state( $path, $backup_name, false );
		$job->save();
		return $job;
	}

	private static function upload_state( string $path, string $name, bool $delete_after ): array {
		return array(
			'path'         => $path,
			'name'         => $name,
			'size'         => (int) filesize( $path ),
			'mime'         => str_ends_with( $name, '.zip' ) ? 'application/zip' : 'application/x-tar',
			'session'      => '',
			'offset'       => 0,
			'retries'      => 0,
			'query'        => false,
			'delete_after' => $delete_after,
		);
	}

	/**
	 * Do as much work as fits in one request.
	 */
	public static function run( EMG_Job $job ): void {
		do {
			$step = (string) $job->data['step'];
			switch ( $step ) {
				case 'init':
					self::step_init( $job );
					break;
				case 'scan':
					self::step_scan( $job );
					break;
				case 'db':
					if ( EMG_Database::dump_step( $job, $job->work_dir() . '/' . EMG_Archive::DATABASE ) ) {
						$job->data['step'] = 'archive';
					}
					break;
				case 'archive':
					self::step_archive( $job );
					break;
				case 'archive_db':
					self::step_archive_db( $job );
					break;
				case 'finalize':
					self::step_finalize( $job );
					break;
				case 'gdrive_start':
				case 'gdrive_upload':
					self::step_drive( $job );
					break;
				default:
					return;
			}
			$job->save();
		} while ( ! $job->out_of_time() && empty( $job->data['retry_in'] ) && ! in_array( $job->data['step'], array( 'done', 'error' ), true ) );
	}

	// ------------------------------------------------------------------ init

	private static function step_init( EMG_Job $job ): void {
		global $wpdb;
		if ( is_multisite() ) {
			throw new RuntimeException( __( 'Multisite networks are not supported by this version.', 'ehowme-migrate' ) );
		}
		EMG_Storage::ensure();
		$format  = EMG_Archive::choose_format();
		$name    = self::archive_name( home_url(), $format );
		$uploads = wp_upload_dir( null, false );
		$job->data['format']       = $format;
		$job->data['archive_name'] = $name;
		$job->data['archive_path'] = $job->work_dir() . '/' . $name;
		$job->data['manifest']     = array(
			'generator'      => 'eHowMe Migrate',
			'format_version' => 1,
			'plugin_version' => EMG_VERSION,
			'created'        => gmdate( 'c' ),
			'site_url'       => (string) get_option( 'siteurl' ),
			'home_url'       => (string) get_option( 'home' ),
			'uploads_url'    => (string) ( $uploads['baseurl'] ?? '' ),
			'abspath'        => ABSPATH,
			'content_dir'    => WP_CONTENT_DIR,
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
			'db_server'      => $wpdb->db_server_info(),
			'table_prefix'   => $wpdb->prefix,
			'charset'        => $wpdb->charset,
			'active_plugins' => array_values( (array) get_option( 'active_plugins', array() ) ),
			'template'       => (string) get_option( 'template' ),
			'stylesheet'     => (string) get_option( 'stylesheet' ),
			'options'        => $job->data['options'],
			'has_database'   => empty( $job->data['options']['no_database'] ),
			'archive_format' => $format,
		);
		$job->data['scan'] = array(
			'queue'    => array( '' ),
			'excludes' => self::excludes( $job->data['options'], $job ),
			'count'    => 0,
			'size'     => 0,
		);
		file_put_contents( $job->work_dir() . '/files.list', '' );
		$job->status( __( 'Preparing to export…', 'ehowme-migrate' ), 1 );
		$job->data['step'] = 'scan';
	}

	/**
	 * Backup file name: site address parts, date, time and 12 random characters.
	 */
	public static function archive_name( string $url, string $format ): string {
		$parts = array();
		$host  = (string) wp_parse_url( $url, PHP_URL_HOST );
		foreach ( explode( '.', strtolower( $host ) ) as $p ) {
			$p = preg_replace( '/[^a-z0-9-]/', '', $p );
			if ( '' !== $p ) {
				$parts[] = $p;
			}
		}
		foreach ( explode( '/', (string) wp_parse_url( $url, PHP_URL_PATH ) ) as $p ) {
			$p = strtolower( (string) preg_replace( '/[^A-Za-z0-9-]/', '', $p ) );
			if ( '' !== $p ) {
				$parts[] = $p;
			}
		}
		if ( ! $parts ) {
			$parts[] = 'site';
		}
		$parts[] = wp_date( 'Ymd' );
		$parts[] = wp_date( 'His' );
		$parts[] = strtolower( wp_generate_password( 12, false, false ) );
		return implode( '-', $parts ) . '.' . $format;
	}

	/**
	 * Paths (relative to wp-content) left out of the archive.
	 */
	private static function excludes( array $o, EMG_Job $job ): array {
		$rel = static function ( string $abs ): ?string {
			$content = wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) ) . '/';
			$abs     = wp_normalize_path( untrailingslashit( $abs ) );
			return str_starts_with( $abs . '/', $content ) && strlen( $abs ) + 1 > strlen( $content ) ? substr( $abs, strlen( $content ) ) : null;
		};
		$list = array(
			EMG_Storage::DIR_NAME,
			'upgrade',
			'upgrade-temp-backup',
			'ai1wm-backups',
			'updraft',
			'backups-dup-lite',
			'wpvividbackups',
			'debug.log',
			'object-cache.php',
			'advanced-cache.php',
		);
		$storage = $rel( EMG_Storage::base_dir() );
		if ( null !== $storage ) {
			$list[] = $storage;
		}
		if ( $o['no_media'] ) {
			$uploads = wp_upload_dir( null, false );
			$r       = $rel( (string) $uploads['basedir'] );
			if ( null !== $r ) {
				$list[] = $r;
			}
		} else {
			$uploads = wp_upload_dir( null, false );
			if ( null === $rel( (string) $uploads['basedir'] ) ) {
				$job->warn( __( 'The media folder is outside wp-content, so media files are not included.', 'ehowme-migrate' ) );
			}
		}
		if ( $o['no_themes'] ) {
			$r = $rel( get_theme_root() );
			$list[] = $r ?? 'themes';
		}
		if ( $o['no_plugins'] ) {
			$r = $rel( WP_PLUGIN_DIR );
			$list[] = $r ?? 'plugins';
		}
		if ( $o['no_muplugins'] ) {
			$r = $rel( WPMU_PLUGIN_DIR );
			$list[] = $r ?? 'mu-plugins';
		}
		if ( $o['no_cache'] ) {
			array_push( $list, 'cache', 'et-cache', 'litespeed', 'wpo-cache', 'w3tc-cache' );
		}
		return array_values( array_unique( (array) apply_filters( 'emg_export_excludes', $list, $o ) ) );
	}

	// ------------------------------------------------------------------ scan

	private static function step_scan( EMG_Job $job ): void {
		$scan  = $job->data['scan'];
		$list  = fopen( $job->work_dir() . '/files.list', 'ab' );
		$root  = untrailingslashit( WP_CONTENT_DIR );
		$excl  = array_flip( (array) $scan['excludes'] );
		while ( $scan['queue'] ) {
			$dir   = (string) array_pop( $scan['queue'] );
			$abs   = '' === $dir ? $root : $root . '/' . $dir;
			$items = @scandir( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $items ) {
				/* translators: %s: folder path */
				$job->warn( sprintf( __( 'Skipped unreadable folder: %s', 'ehowme-migrate' ), $dir ) );
				continue;
			}
			foreach ( $items as $item ) {
				if ( '.' === $item || '..' === $item ) {
					continue;
				}
				$rel = '' === $dir ? $item : $dir . '/' . $item;
				if ( isset( $excl[ $rel ] ) ) {
					continue;
				}
				if ( strpbrk( $rel, "\t\r\n" ) !== false ) {
					/* translators: %s: file name */
					$job->warn( sprintf( __( 'Skipped a file with an unusual name: %s', 'ehowme-migrate' ), sanitize_text_field( $rel ) ) );
					continue;
				}
				$path = $abs . '/' . $item;
				if ( is_link( $path ) && is_dir( $path ) ) {
					continue; // avoid loops through linked folders
				}
				if ( is_dir( $path ) ) {
					$scan['queue'][] = $rel;
				} elseif ( is_file( $path ) ) {
					if ( ! is_readable( $path ) ) {
						/* translators: %s: file path */
						$job->warn( sprintf( __( 'Skipped unreadable file: %s', 'ehowme-migrate' ), $rel ) );
						continue;
					}
					$size = (int) @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					fwrite( $list, $rel . "\t" . $size . "\t" . (int) @filemtime( $path ) . "\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					++$scan['count'];
					$scan['size'] += $size;
				}
			}
			if ( $job->out_of_time() ) {
				break;
			}
		}
		fclose( $list );
		$job->data['scan'] = $scan;
		/* translators: %s: number of files */
		$job->status( sprintf( __( 'Gathering files… %s found', 'ehowme-migrate' ), number_format_i18n( $scan['count'] ) ), 3 );
		if ( $scan['queue'] ) {
			return;
		}
		$free = EMG_Storage::free_space( EMG_Storage::base_dir() );
		$needed = $scan['size'] + EMG_Storage::DISK_SPACE_EXTRA;
		if ( null !== $free && $needed > $free ) {
			/* translators: 1: needed space, 2: free space */
			throw new RuntimeException( sprintf( __( 'Not enough disk space: about %1$s needed, %2$s free.', 'ehowme-migrate' ), size_format( $needed ), size_format( $free ) ) );
		}
		$job->data['manifest']['files_count'] = $scan['count'];
		$job->data['manifest']['files_size']  = $scan['size'];
		$job->data['archive'] = array(
			'list_offset'    => 0,
			'done_files'     => 0,
			'done_bytes'     => 0,
			'cur'            => null,
			'manifest_added' => false,
			'batch_bytes'    => self::ZIP_BATCH_START,
		);
		if ( empty( $job->data['options']['no_database'] ) ) {
			global $wpdb;
			$job->data['db']   = EMG_Database::dump_state( $wpdb->prefix, $job->data['options'] );
			$job->data['step'] = 'db';
		} else {
			$job->data['step'] = 'archive';
		}
	}

	// --------------------------------------------------------------- archive

	private static function manifest_json( EMG_Job $job ): string {
		return (string) wp_json_encode( $job->data['manifest'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	}

	private static function step_archive( EMG_Job $job ): void {
		$a       = $job->data['archive'];
		$archive = (string) $job->data['archive_path'];
		$total   = max( 1, (int) $job->data['scan']['size'] );
		$list    = fopen( $job->work_dir() . '/files.list', 'rb' );
		fseek( $list, (int) $a['list_offset'] );
		$root = untrailingslashit( WP_CONTENT_DIR );

		if ( 'zip' === $job->data['format'] ) {
			$entries = array();
			$bytes   = 0;
			while ( count( $entries ) < self::ZIP_BATCH_FILES && $bytes < (int) $a['batch_bytes'] ) {
				$line = fgets( $list );
				if ( false === $line ) {
					break;
				}
				[ $rel, $size ] = array_pad( explode( "\t", rtrim( $line, "\n" ) ), 3, '0' );
				$abs = $root . '/' . $rel;
				if ( is_readable( $abs ) ) {
					$entries[] = array( $abs, EMG_Archive::CONTENT . $rel );
				} else {
					/* translators: %s: file path */
					$job->warn( sprintf( __( 'Skipped a file that disappeared: %s', 'ehowme-migrate' ), $rel ) );
				}
				$bytes += (int) $size;
				++$a['done_files'];
			}
			$a['list_offset'] = ftell( $list );
			$at_end           = false === fgets( $list );
			fclose( $list );
			$strings = array();
			if ( ! $a['manifest_added'] ) {
				$strings[ EMG_Archive::MANIFEST ] = self::manifest_json( $job );
				$a['manifest_added']              = true;
			}
			if ( $entries || $strings ) {
				$t0 = microtime( true );
				EMG_Archive::zip_add_batch( $archive, $entries, $strings );
				$took = max( 0.2, microtime( true ) - $t0 );
				// Grow or shrink the next batch so one batch takes about half a step.
				$target           = EMG_Job::step_seconds() * 0.5;
				$a['batch_bytes'] = (int) max( self::ZIP_BATCH_MIN, min( self::ZIP_BATCH_MAX, $a['batch_bytes'] * $target / $took ) );
			}
			$a['done_bytes'] += $bytes;
			if ( $at_end ) {
				$a['done']        = true;
			}
		} else {
			if ( ! $a['manifest_added'] ) {
				EMG_Archive::tar_add_string( $archive, EMG_Archive::MANIFEST, self::manifest_json( $job ) );
				$a['manifest_added'] = true;
			}
			$deadline = microtime( true ) + max( 1.0, $job->time_left() );
			while ( true ) {
				if ( null === $a['cur'] ) {
					$line = fgets( $list );
					if ( false === $line ) {
						$a['done'] = true;
						break;
					}
					[ $rel, $size, $mtime ] = array_pad( explode( "\t", rtrim( $line, "\n" ) ), 3, '0' );
					$a['list_offset']       = ftell( $list );
					$abs                    = $root . '/' . $rel;
					$real_size              = is_file( $abs ) ? (int) @filesize( $abs ) : -1; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					if ( $real_size < 0 ) {
						/* translators: %s: file path */
						$job->warn( sprintf( __( 'Skipped a file that disappeared: %s', 'ehowme-migrate' ), $rel ) );
						++$a['done_files'];
						$a['done_bytes'] += (int) $size;
						continue;
					}
					$a['cur'] = array(
						'rel'    => $rel,
						'size'   => $real_size,
						'mtime'  => (int) $mtime,
						'offset' => 0,
					);
				}
				$c   = $a['cur'];
				$res = EMG_Archive::tar_append_file( $archive, $root . '/' . $c['rel'], EMG_Archive::CONTENT . $c['rel'], (int) $c['size'], (int) $c['mtime'], (int) $c['offset'], $deadline );
				$a['done_bytes'] += $res['offset'] - (int) $c['offset'];
				if ( $res['done'] ) {
					$a['cur'] = null;
					++$a['done_files'];
				} else {
					$a['cur']['offset'] = $res['offset'];
					break;
				}
				if ( microtime( true ) >= $deadline ) {
					break;
				}
			}
			fclose( $list );
		}
		$job->data['archive'] = $a;
		$job->status(
			/* translators: 1: files archived, 2: total files, 3: percent */
			sprintf( __( 'Archiving files… %1$s of %2$s (%3$d%%)', 'ehowme-migrate' ), number_format_i18n( $a['done_files'] ), number_format_i18n( (int) $job->data['scan']['count'] ), (int) min( 100, 100 * $a['done_bytes'] / $total ) ),
			20 + (int) min( 70, 70 * $a['done_bytes'] / $total )
		);
		if ( ! empty( $a['done'] ) ) {
			$job->data['archive']['cur'] = null;
			$job->data['step']           = empty( $job->data['options']['no_database'] ) ? 'archive_db' : 'finalize';
		}
	}

	private static function step_archive_db( EMG_Job $job ): void {
		$archive = (string) $job->data['archive_path'];
		$db_file = $job->work_dir() . '/' . EMG_Archive::DATABASE;
		$job->status( __( 'Adding the database to the archive…', 'ehowme-migrate' ), 92 );
		if ( 'zip' === $job->data['format'] ) {
			EMG_Archive::zip_add_batch( $archive, array( array( $db_file, EMG_Archive::DATABASE ) ) );
			$job->data['step'] = 'finalize';
			return;
		}
		$a      = $job->data['archive'];
		$offset = (int) ( $a['db_offset'] ?? 0 );
		$res    = EMG_Archive::tar_append_file( $archive, $db_file, EMG_Archive::DATABASE, (int) filesize( $db_file ), time(), $offset, microtime( true ) + max( 1.0, $job->time_left() ) );
		$job->data['archive']['db_offset'] = $res['offset'];
		if ( $res['done'] ) {
			$job->data['step'] = 'finalize';
		}
	}

	private static function step_finalize( EMG_Job $job ): void {
		$archive = (string) $job->data['archive_path'];
		if ( 'tar' === $job->data['format'] ) {
			EMG_Archive::tar_finish( $archive );
		} else {
			$zip   = EMG_Archive::zip_open_read( $archive );
			$count = $zip->numFiles;
			$zip->close();
			if ( $count < 1 ) {
				throw new RuntimeException( __( 'The archive came out empty.', 'ehowme-migrate' ) );
			}
		}
		$name   = (string) $job->data['archive_name'];
		$target = EMG_Storage::backups_dir() . '/' . $name;
		if ( ! @rename( $archive, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! @copy( $archive, $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				throw new RuntimeException( __( 'Could not move the finished backup into the backups folder.', 'ehowme-migrate' ) );
			}
			@unlink( $archive ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		$m = $job->data['manifest'];
		EMG_Storage::write_meta(
			$target,
			array(
				'site'    => $m['home_url'],
				'created' => time(),
				'format'  => $job->data['format'],
				'files'   => (int) ( $m['files_count'] ?? 0 ),
				'db'      => (bool) $m['has_database'],
			)
		);
		EMG_Storage::rrmdir( $job->work_dir() );
		$job->data['result'] = array(
			'name'         => $name,
			'size'         => size_format( (int) filesize( $target ), 1 ),
			'download_url' => EMG_Plugin::download_url( $name ),
		);
		if ( 'gdrive' === $job->data['destination'] ) {
			$job->data['upload'] = self::upload_state( $target, $name, ! EMG_Settings::get( 'keep_local' ) );
			$job->data['step']   = 'gdrive_start';
			$job->status( __( 'Backup ready. Uploading to Google Drive…', 'ehowme-migrate' ), 0 );
			return;
		}
		$job->data['step'] = 'done';
		$job->status( __( 'Your site has been exported.', 'ehowme-migrate' ), 100 );
	}

	// ----------------------------------------------------------- Google Drive

	private static function step_drive( EMG_Job $job ): void {
		$u                      = $job->data['upload'];
		$job->data['retry_in']  = 0;
		$size                   = (int) $u['size'];
		if ( ! is_file( (string) $u['path'] ) ) {
			throw new RuntimeException( __( 'The backup file to upload is missing.', 'ehowme-migrate' ) );
		}

		if ( 'gdrive_start' === $job->data['step'] || '' === (string) $u['session'] ) {
			$session = EMG_GDrive::start_upload( (string) $u['name'], $size, (string) $u['mime'] );
			if ( is_wp_error( $session ) ) {
				self::drive_retry( $job, $u, $session->get_error_message() );
				return;
			}
			$u['session']      = $session;
			$u['offset']       = 0;
			$u['query']        = false;
			$job->data['step'] = 'gdrive_upload';
		}

		while ( true ) {
			$r = $u['query']
				? EMG_GDrive::query_offset( (string) $u['session'], $size )
				: EMG_GDrive::upload_chunk( (string) $u['session'], (string) $u['path'], (int) $u['offset'], $size );
			switch ( $r['status'] ) {
				case 'more':
					$u['offset']  = (int) $r['offset'];
					$u['retries'] = 0;
					$u['query']   = false;
					break;
				case 'done':
					$file              = (array) ( $r['file'] ?? array() );
					$job->data['upload'] = $u;
					self::drive_done( $job, $file );
					return;
				case 'restart':
					$u['session']      = '';
					$u['offset']       = 0;
					$u['query']        = false;
					$job->data['step'] = 'gdrive_start';
					$job->data['upload'] = $u;
					return;
				case 'retry':
					$u['query'] = true;
					self::drive_retry( $job, $u, (string) ( $r['message'] ?? '' ) );
					return;
				default:
					throw new RuntimeException( (string) ( $r['message'] ?? __( 'Google Drive upload failed.', 'ehowme-migrate' ) ) );
			}
			$job->data['upload'] = $u;
			$job->status(
				/* translators: 1: uploaded size, 2: total size */
				sprintf( __( 'Uploading to Google Drive… %1$s of %2$s', 'ehowme-migrate' ), size_format( $u['offset'], 1 ), size_format( $size, 1 ) ),
				(int) ( 100 * $u['offset'] / max( 1, $size ) )
			);
			// stop if another 8 MB piece probably won't fit in this request
			if ( $job->time_left() < 4 ) {
				return;
			}
		}
	}

	private static function drive_retry( EMG_Job $job, array $u, string $message ): void {
		++$u['retries'];
		$job->data['upload'] = $u;
		if ( $u['retries'] > EMG_GDrive::MAX_RETRIES ) {
			/* translators: %s: last error */
			throw new RuntimeException( sprintf( __( 'Google Drive upload failed after several tries: %s', 'ehowme-migrate' ), $message ) );
		}
		$job->data['retry_in'] = (int) min( 60, 2 ** $u['retries'] );
		/* translators: 1: seconds, 2: error */
		$job->status( sprintf( __( 'Google Drive hiccup, trying again in %1$d s… (%2$s)', 'ehowme-migrate' ), $job->data['retry_in'], $message ) );
	}

	private static function drive_done( EMG_Job $job, array $file ): void {
		$u      = $job->data['upload'];
		$result = (array) ( $job->data['result'] ?? array() );
		$result['name']        = $u['name'];
		$result['drive_link']  = (string) ( $file['webViewLink'] ?? '' );
		$result['drive_id']    = (string) ( $file['id'] ?? '' );
		$result['drive_folder'] = EMG_Settings::folder_name();
		if ( ! empty( $u['delete_after'] ) ) {
			EMG_Storage::delete_backup( (string) $u['name'] );
			unset( $result['download_url'] );
		}
		$job->data['result'] = $result;
		$job->data['step']   = 'done';
		/* translators: %s: folder name */
		$job->status( sprintf( __( 'Uploaded to Google Drive (folder "%s").', 'ehowme-migrate' ), EMG_Settings::folder_name() ), 100 );
	}

	/**
	 * Clean up after a failed or cancelled export.
	 */
	public static function abort( EMG_Job $job ): void {
		EMG_Storage::rrmdir( $job->work_dir() );
	}
}
