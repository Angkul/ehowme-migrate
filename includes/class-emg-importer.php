<?php
/**
 * Import job: receive archive (chunked upload or stored backup) → check it → ask to confirm →
 * load database into temporary tables (with safe URL replacement) → restore files →
 * swap tables in → done.
 *
 * The live tables are only replaced in the last step, so a failure on the way leaves
 * the current database as it was.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

final class EMG_Importer {

	/** Browser → server upload piece: AI1WM_MAX_CHUNK_SIZE (constants.php:465). */
	public const UPLOAD_CHUNK_MAX = 5 * 1024 * 1024;

	/** Room left for the other form fields when the server limit is the smaller one (estimated). */
	private const FORM_OVERHEAD = 64 * 1024;

	/**
	 * Largest upload piece: min(post_max_size, upload_max_filesize, 5 MB),
	 * the rule of Ai1wm_Import_Controller::max_chunk_size (class-ai1wm-import-controller.php:332).
	 */
	public static function upload_chunk_size(): int {
		$limit = (int) wp_max_upload_size(); // = min(upload_max_filesize, post_max_size)
		if ( $limit <= 0 || $limit >= self::UPLOAD_CHUNK_MAX ) {
			return self::UPLOAD_CHUNK_MAX;
		}
		return max( 128 * 1024, $limit - self::FORM_OVERHEAD );
	}

	public static function start_upload( string $file_name, int $size ): EMG_Job {
		$ext = strtolower( pathinfo( $file_name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'zip', 'tar' ), true ) ) {
			throw new RuntimeException( __( 'Please choose a .zip or .tar backup made by eHowMe Migrate.', 'ehowme-migrate' ) );
		}
		if ( $size <= 0 ) {
			throw new RuntimeException( __( 'The chosen file is empty.', 'ehowme-migrate' ) );
		}
		$free = EMG_Storage::free_space( EMG_Storage::base_dir() );
		$needed = $size * EMG_Storage::DISK_SPACE_FACTOR + EMG_Storage::DISK_SPACE_EXTRA;
		if ( null !== $free && $needed > $free ) {
			/* translators: 1: needed space, 2: free space */
			throw new RuntimeException( sprintf( __( 'Not enough disk space to import: about %1$s needed, %2$s free.', 'ehowme-migrate' ), size_format( $needed ), size_format( $free ) ) );
		}
		$job = EMG_Job::create(
			'import',
			array(
				'step'         => 'uploading',
				'source'       => 'upload',
				'upload_name'  => sanitize_file_name( $file_name ),
				'upload_size'  => $size,
				'upload_done'  => 0,
				'archive_path' => '',
			)
		);
		$job->data['archive_path'] = $job->work_dir() . '/upload.' . $ext;
		$job->status( __( 'Uploading backup…', 'ehowme-migrate' ), 0 );
		$job->save();
		return $job;
	}

	/**
	 * Append one uploaded piece.
	 */
	public static function receive_chunk( EMG_Job $job, int $offset, string $tmp_file ): void {
		if ( 'uploading' !== $job->data['step'] ) {
			throw new RuntimeException( __( 'This import is not waiting for an upload.', 'ehowme-migrate' ) );
		}
		$path = (string) $job->data['archive_path'];
		$done = (int) $job->data['upload_done'];
		if ( $offset !== $done ) {
			// The browser re-sent a piece we already have, or skipped one.
			if ( $offset < $done ) {
				return;
			}
			throw new RuntimeException( __( 'Upload pieces arrived out of order. Please try again.', 'ehowme-migrate' ) );
		}
		$in  = fopen( $tmp_file, 'rb' );
		$out = fopen( $path, 'cb' );
		if ( false === $in || false === $out ) {
			throw new RuntimeException( __( 'Could not save the uploaded piece.', 'ehowme-migrate' ) );
		}
		fseek( $out, $offset );
		$copied = stream_copy_to_stream( $in, $out );
		fclose( $in );
		fclose( $out );
		if ( false === $copied ) {
			throw new RuntimeException( __( 'Could not save the uploaded piece. Is the disk full?', 'ehowme-migrate' ) );
		}
		$job->data['upload_done'] = $offset + $copied;
		$total                    = max( 1, (int) $job->data['upload_size'] );
		/* translators: 1: uploaded size, 2: total size */
		$job->status( sprintf( __( 'Uploading backup… %1$s of %2$s', 'ehowme-migrate' ), size_format( $job->data['upload_done'], 1 ), size_format( $total, 1 ) ), (int) ( 100 * $job->data['upload_done'] / $total ) );
		if ( $job->data['upload_done'] >= $total ) {
			$job->data['step'] = 'validate';
		}
	}

	public static function start_from_backup( string $name ): EMG_Job {
		$path = EMG_Storage::backup_path( $name );
		if ( null === $path ) {
			throw new RuntimeException( __( 'That backup was not found.', 'ehowme-migrate' ) );
		}
		return EMG_Job::create(
			'import',
			array(
				'step'         => 'validate',
				'source'       => 'backup',
				'archive_path' => $path,
				'upload_name'  => $name,
			)
		);
	}

	public static function confirm( EMG_Job $job ): void {
		if ( 'await_confirm' !== $job->data['step'] ) {
			throw new RuntimeException( __( 'This import is not waiting for confirmation.', 'ehowme-migrate' ) );
		}
		$job->data['step'] = 'db_prepare';
		$job->status( __( 'Starting import…', 'ehowme-migrate' ), 5 );
	}

	public static function run( EMG_Job $job ): void {
		do {
			switch ( (string) $job->data['step'] ) {
				case 'validate':
					self::step_validate( $job );
					break;
				case 'db_prepare':
					self::step_db_prepare( $job );
					break;
				case 'db':
					$replacer = new EMG_Replacer( (array) $job->data['pairs'] );
					if ( EMG_Database::restore_step( $job, $job->work_dir() . '/' . EMG_Archive::DATABASE, $replacer ) ) {
						$job->data['step'] = 'files';
					}
					break;
				case 'files':
					self::step_files( $job );
					break;
				case 'finalize':
					self::step_finalize( $job );
					break;
				default:
					return;
			}
			$job->save();
		} while ( ! $job->out_of_time() && ! in_array( $job->data['step'], array( 'await_confirm', 'done', 'error', 'uploading' ), true ) );
	}

	// -------------------------------------------------------------- validate

	private static function step_validate( EMG_Job $job ): void {
		$path   = (string) $job->data['archive_path'];
		$format = EMG_Archive::detect_format( $path );
		if ( null === $format ) {
			throw new RuntimeException( __( 'This file is not a zip or tar archive. Please choose a backup made by eHowMe Migrate.', 'ehowme-migrate' ) );
		}
		$manifest = EMG_Archive::read_manifest( $path, $format );
		if ( null === $manifest || 'eHowMe Migrate' !== ( $manifest['generator'] ?? '' ) ) {
			throw new RuntimeException( __( 'This archive was not made by eHowMe Migrate (its manifest.json is missing).', 'ehowme-migrate' ) );
		}
		if ( is_multisite() ) {
			throw new RuntimeException( __( 'Multisite networks are not supported by this version.', 'ehowme-migrate' ) );
		}
		$job->data['format']   = $format;
		$job->data['manifest'] = $manifest;
		$job->data['confirm']  = array(
			'from'       => (string) ( $manifest['home_url'] ?? '' ),
			'to'         => (string) get_option( 'home' ),
			'created'    => isset( $manifest['created'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) strtotime( (string) $manifest['created'] ) ) : '',
			'wp_version' => (string) ( $manifest['wp_version'] ?? '' ),
			'files'      => number_format_i18n( (int) ( $manifest['files_count'] ?? 0 ) ),
			'size'       => size_format( (int) filesize( $path ), 1 ),
			'database'   => ! empty( $manifest['has_database'] ),
			'name'       => (string) $job->data['upload_name'],
		);
		$job->data['step'] = 'await_confirm';
		$job->status( __( 'Backup checked. Waiting for your confirmation…', 'ehowme-migrate' ), 5 );
	}

	// -------------------------------------------------------------- database

	private static function step_db_prepare( EMG_Job $job ): void {
		global $wpdb;
		$m       = (array) $job->data['manifest'];
		$uploads = wp_upload_dir( null, false );
		$here    = array(
			'site_url'    => (string) get_option( 'siteurl' ),
			'home_url'    => (string) get_option( 'home' ),
			'uploads_url' => (string) ( $uploads['baseurl'] ?? '' ),
			'abspath'     => ABSPATH,
			'content_dir' => WP_CONTENT_DIR,
		);
		$pairs = EMG_Replacer::migration_pairs( $m, $here );
		$job->data['pairs'] = (array) apply_filters( 'emg_import_replacements', $pairs, $m, $here );

		// What must survive the swap: this site's address and our own settings.
		$keep = array();
		foreach ( array_merge( array( 'siteurl', 'home' ), EMG_Database::SKIP_OPTIONS ) as $opt ) {
			$val = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $opt ) );
			if ( null !== $val ) {
				$keep[ $opt ] = (string) $val;
			}
		}
		$job->data['keep_options'] = $keep;

		if ( ! empty( $m['has_database'] ) ) {
			$job->status( __( 'Unpacking the database…', 'ehowme-migrate' ), 8 );
			self::extract_single( $job, EMG_Archive::DATABASE, $job->work_dir() . '/' . EMG_Archive::DATABASE );
			$job->data['restore'] = array(
				'offset'     => 0,
				'count'      => 0,
				'old_prefix' => (string) ( $m['table_prefix'] ?? $wpdb->prefix ),
				'new_prefix' => $wpdb->prefix,
				'tmp_prefix' => 'emgi' . substr( $job->id, 0, 4 ) . '_',
				'tables'     => array(),
				'collations' => array(),
			);
			$job->data['step'] = 'db';
		} else {
			$job->data['step'] = 'files';
		}
		$job->data['files'] = array(
			'index'  => 0,
			'offset' => 0,
			'cur'    => null,
			'done'   => 0,
		);
	}

	/**
	 * Copy one named entry out of the archive.
	 */
	private static function extract_single( EMG_Job $job, string $entry, string $target ): void {
		$path = (string) $job->data['archive_path'];
		if ( 'zip' === $job->data['format'] ) {
			$zip = EMG_Archive::zip_open_read( $path );
			$in  = $zip->getStream( $entry );
			if ( false === $in ) {
				$zip->close();
				throw new RuntimeException( __( 'The backup has no database file inside.', 'ehowme-migrate' ) );
			}
			$out = fopen( $target, 'wb' );
			stream_copy_to_stream( $in, $out );
			fclose( $in );
			fclose( $out );
			$zip->close();
			return;
		}
		$fh = fopen( $path, 'rb' );
		while ( null !== ( $h = EMG_Tar::read_header( $fh ) ) ) {
			if ( $entry === $h['name'] ) {
				$out  = fopen( $target, 'wb' );
				$left = $h['size'];
				while ( $left > 0 ) {
					$buf = fread( $fh, (int) min( 1048576, $left ) );
					if ( false === $buf || '' === $buf ) {
						break;
					}
					fwrite( $out, $buf );
					$left -= strlen( $buf );
				}
				fclose( $out );
				fclose( $fh );
				return;
			}
			fseek( $fh, $h['size'] + EMG_Tar::padding_for( $h['size'] ), SEEK_CUR );
		}
		fclose( $fh );
		throw new RuntimeException( __( 'The backup has no database file inside.', 'ehowme-migrate' ) );
	}

	// ----------------------------------------------------------------- files

	/**
	 * Map an archive entry to a path inside wp-content, or null to skip it.
	 */
	private static function target_for( string $entry ): ?string {
		if ( ! str_starts_with( $entry, EMG_Archive::CONTENT ) ) {
			return null;
		}
		$rel = EMG_Archive::safe_relative( substr( $entry, strlen( EMG_Archive::CONTENT ) ) );
		if ( null === $rel || '' === $rel ) {
			return null;
		}
		$own_plugin = 'plugins/' . dirname( EMG_BASENAME ) . '/';
		$skip       = array( $own_plugin, EMG_Storage::DIR_NAME . '/' );
		foreach ( $skip as $prefix ) {
			if ( str_starts_with( $rel, $prefix ) ) {
				return null;
			}
		}
		if ( in_array( $rel, array( 'object-cache.php', 'advanced-cache.php' ), true ) ) {
			return null;
		}
		return untrailingslashit( WP_CONTENT_DIR ) . '/' . $rel;
	}

	private static function step_files( EMG_Job $job ): void {
		$f     = $job->data['files'];
		$path  = (string) $job->data['archive_path'];
		$total = max( 1, (int) ( $job->data['manifest']['files_count'] ?? 1 ) );

		if ( 'zip' === $job->data['format'] ) {
			$zip   = EMG_Archive::zip_open_read( $path );
			$count = $zip->numFiles;
			while ( $f['index'] < $count ) {
				$stat = $zip->statIndex( $f['index'] );
				++$f['index'];
				if ( false === $stat ) {
					continue;
				}
				$name   = (string) $stat['name'];
				$target = self::target_for( $name );
				if ( null === $target ) {
					continue;
				}
				if ( str_ends_with( $name, '/' ) ) {
					wp_mkdir_p( $target );
					continue;
				}
				wp_mkdir_p( dirname( $target ) );
				$in  = $zip->getStream( $name );
				$out = @fopen( $target, 'wb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( false === $in || false === $out ) {
					/* translators: %s: file path */
					$job->warn( sprintf( __( 'Could not restore %s', 'ehowme-migrate' ), $name ) );
				} else {
					stream_copy_to_stream( $in, $out );
				}
				if ( is_resource( $in ) ) {
					fclose( $in );
				}
				if ( is_resource( $out ) ) {
					fclose( $out );
					if ( ! empty( $stat['mtime'] ) ) {
						@touch( $target, (int) $stat['mtime'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					}
				}
				++$f['done'];
				if ( $job->out_of_time() ) {
					break;
				}
			}
			$finished = $f['index'] >= $count;
			$zip->close();
		} else {
			$fh = fopen( $path, 'rb' );
			fseek( $fh, (int) $f['offset'] );
			$finished = false;
			while ( true ) {
				if ( null === $f['cur'] ) {
					$h = EMG_Tar::read_header( $fh );
					if ( null === $h ) {
						$finished = true;
						break;
					}
					$target   = in_array( $h['type'], array( '0', '7' ), true ) ? self::target_for( $h['name'] ) : null;
					$f['cur'] = array(
						'target' => $target,
						'size'   => $h['size'],
						'done'   => 0,
						'mtime'  => $h['mtime'],
						'name'   => $h['name'],
					);
					if ( '5' === $h['type'] && null !== ( $dir = self::target_for( $h['name'] ) ) ) {
						wp_mkdir_p( $dir );
					}
					if ( null !== $target ) {
						wp_mkdir_p( dirname( $target ) );
					}
				}
				$c   = $f['cur'];
				$out = null;
				if ( null !== $c['target'] ) {
					$out = @fopen( $c['target'], $c['done'] > 0 ? 'ab' : 'wb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					if ( false === $out ) {
						/* translators: %s: file path */
						$job->warn( sprintf( __( 'Could not restore %s', 'ehowme-migrate' ), $c['name'] ) );
						$out = null;
					}
				}
				$left = $c['size'] - $c['done'];
				while ( $left > 0 ) {
					$buf = fread( $fh, (int) min( 1048576, $left ) );
					if ( false === $buf || '' === $buf ) {
						break;
					}
					if ( $out ) {
						fwrite( $out, $buf );
					}
					$left       -= strlen( $buf );
					$c['done']  += strlen( $buf );
					if ( $left > 0 && $job->out_of_time() ) {
						break;
					}
				}
				if ( $out ) {
					fclose( $out );
				}
				if ( $left > 0 ) {
					$f['cur']    = $c;
					$f['offset'] = ftell( $fh );
					break;
				}
				// skip padding to the next 512-byte block
				fseek( $fh, EMG_Tar::padding_for( (int) $c['size'] ), SEEK_CUR );
				if ( null !== $c['target'] ) {
					if ( $c['mtime'] > 0 ) {
						@touch( $c['target'], (int) $c['mtime'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					}
					++$f['done'];
				}
				$f['cur']    = null;
				$f['offset'] = ftell( $fh );
				if ( $job->out_of_time() ) {
					break;
				}
			}
			fclose( $fh );
		}
		$job->data['files'] = $f;
		$job->status(
			/* translators: 1: files restored, 2: total files */
			sprintf( __( 'Restoring files… %1$s of %2$s', 'ehowme-migrate' ), number_format_i18n( $f['done'] ), number_format_i18n( $total ) ),
			60 + (int) min( 30, 30 * $f['done'] / $total )
		);
		if ( $finished ) {
			$job->data['step'] = 'finalize';
		}
	}

	// -------------------------------------------------------------- finalize

	private static function step_finalize( EMG_Job $job ): void {
		global $wpdb;
		$job->status( __( 'Switching to the imported database…', 'ehowme-migrate' ), 95 );
		$m = (array) $job->data['manifest'];
		if ( ! empty( $m['has_database'] ) ) {
			$st = (array) $job->data['restore'];
			EMG_Database::swap_tables( array_values( (array) $st['tables'] ) );
			$old = (string) $st['old_prefix'];
			$new = (string) $st['new_prefix'];
			if ( $old !== $new && '' !== $old ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_name = %s WHERE option_name = %s", $new . 'user_roles', $old . 'user_roles' ) );
				foreach ( array( 'capabilities', 'user_level', 'user-settings', 'user-settings-time', 'dashboard_quick_press_last_post_id' ) as $key ) {
					$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->usermeta} SET meta_key = %s WHERE meta_key = %s", $new . $key, $old . $key ) );
				}
			}
			// Keep this site's address and our own settings.
			foreach ( (array) $job->data['keep_options'] as $name => $value ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $name ) );
				$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s)", $name, $value, in_array( $name, array( 'siteurl', 'home' ), true ) ? 'yes' : 'no' ) );
			}
			// Keep this plugin switched on so the import can finish and be used again.
			$raw     = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'active_plugins'" );
			$plugins = is_string( $raw ) ? @unserialize( $raw, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			if ( ! is_array( $plugins ) ) {
				$plugins = array();
			}
			if ( ! in_array( EMG_BASENAME, $plugins, true ) ) {
				$plugins[] = EMG_BASENAME;
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'active_plugins'", serialize( array_values( $plugins ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			}
			$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name = 'rewrite_rules'" );
		}
		wp_cache_flush();
		$source = (string) ( $job->data['source'] ?? '' );
		EMG_Storage::rrmdir( $job->work_dir() );
		$job->data['result'] = array(
			'login_url'  => wp_login_url(),
			'relogin'    => ! empty( $m['has_database'] ),
			'replaced'   => count( (array) $job->data['pairs'] ),
			'from'       => (string) ( $m['home_url'] ?? '' ),
			'to'         => (string) ( $job->data['keep_options']['home'] ?? home_url() ),
			'source'     => $source,
		);
		$job->data['step'] = 'done';
		$job->status( __( 'Your site has been imported.', 'ehowme-migrate' ), 100 );
	}

	/**
	 * Clean up after a failed or cancelled import: drop half-made temporary tables.
	 */
	public static function abort( EMG_Job $job ): void {
		if ( ! empty( $job->data['restore']['tables'] ) && 'done' !== ( $job->data['step'] ?? '' ) ) {
			EMG_Database::drop_tables( array_values( (array) $job->data['restore']['tables'] ) );
		}
		EMG_Storage::rrmdir( $job->work_dir() );
	}
}
