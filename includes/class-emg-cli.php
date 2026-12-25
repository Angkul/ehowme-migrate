<?php
/**
 * WP-CLI commands, for servers you manage over SSH:
 *
 *   wp ehowme export [--drive] [--no-database] [--no-media] [--no-themes] [--no-plugins] [--no-muplugins] [--keep-cache] [--no-spam-comments] [--no-post-revisions]
 *   wp ehowme import <file> [--yes]
 *   wp ehowme backups
 *   wp ehowme drive-upload <backup-name>
 *   wp ehowme status
 *
 * Same job engine as the admin pages, just run in a loop without time limits per request.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_CLI' ) ) {
	return;
}

final class EMG_CLI {

	/**
	 * Run a job to the end (or to the confirm step), printing progress lines.
	 */
	private function drive( EMG_Job $job, string $runner ): EMG_Job {
		$last = '';
		while ( true ) {
			$job = EMG_Job::load( $job->id );
			if ( null === $job ) {
				WP_CLI::error( 'The job disappeared.' );
			}
			try {
				$runner::run( $job );
			} catch ( Throwable $e ) {
				$job->data['error'] = $e->getMessage();
				$job->data['step']  = 'error';
				$runner::abort( $job );
			}
			$job->save();
			$msg = sprintf( '%3d%%  %s', (int) $job->data['progress'], (string) $job->data['message'] );
			if ( $msg !== $last ) {
				WP_CLI::log( $msg );
				$last = $msg;
			}
			if ( ! empty( $job->data['error'] ) ) {
				WP_CLI::error( (string) $job->data['error'] );
			}
			$retry = (int) ( $job->data['retry_in'] ?? 0 );
			if ( $retry > 0 ) {
				$job->data['retry_in'] = 0;
				$job->save();
				sleep( $retry );
			}
			if ( in_array( $job->data['step'], array( 'done', 'await_confirm' ), true ) ) {
				return $job;
			}
		}
	}

	private function print_warnings( EMG_Job $job ): void {
		foreach ( (array) ( $job->data['warnings'] ?? array() ) as $w ) {
			WP_CLI::warning( (string) $w );
		}
	}

	/**
	 * Export the site to one archive (and optionally upload it to Google Drive).
	 *
	 * ## OPTIONS
	 *
	 * [--drive]
	 * : Upload the archive to Google Drive (connect Drive in wp-admin → EHM WP Migrate → Settings first).
	 *
	 * [--no-database]
	 * [--no-media]
	 * [--no-themes]
	 * [--no-plugins]
	 * [--no-muplugins]
	 * [--no-spam-comments]
	 * [--no-post-revisions]
	 *
	 * [--keep-cache]
	 * : Include cache folders (left out by default).
	 *
	 * [--keep=<n>]
	 * : After exporting, keep only the newest n backups on this server (handy for nightly cron jobs).
	 *
	 * ## EXAMPLES
	 *
	 *     wp ehowme export
	 *     wp ehowme export --drive --no-spam-comments
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Flags.
	 */
	public function export( $args, $assoc ): void {
		$opts = array(
			'no_database'       => ! empty( $assoc['no-database'] ),
			'no_media'          => ! empty( $assoc['no-media'] ),
			'no_themes'         => ! empty( $assoc['no-themes'] ),
			'no_plugins'        => ! empty( $assoc['no-plugins'] ),
			'no_muplugins'      => ! empty( $assoc['no-muplugins'] ),
			'no_spam_comments'  => ! empty( $assoc['no-spam-comments'] ),
			'no_post_revisions' => ! empty( $assoc['no-post-revisions'] ),
			'no_cache'          => empty( $assoc['keep-cache'] ),
		);
		try {
			$job = EMG_Exporter::start( $opts, ! empty( $assoc['drive'] ) ? 'gdrive' : 'download' );
		} catch ( Throwable $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$job = $this->drive( $job, 'EMG_Exporter' );
		$this->print_warnings( $job );
		$r    = (array) ( $job->data['result'] ?? array() );
		$path = EMG_Storage::backup_path( (string) ( $r['name'] ?? '' ) );
		if ( $path ) {
			WP_CLI::log( 'File: ' . $path );
		}
		if ( ! empty( $r['drive_link'] ) ) {
			WP_CLI::log( 'Google Drive: ' . $r['drive_link'] );
		}
		if ( isset( $assoc['keep'] ) ) {
			$keep = max( 1, (int) $assoc['keep'] );
			foreach ( array_slice( EMG_Storage::list_backups(), $keep ) as $old ) {
				if ( EMG_Storage::delete_backup( $old['name'] ) ) {
					WP_CLI::log( 'Removed old backup: ' . $old['name'] );
				}
			}
		}
		WP_CLI::success( (string) $job->data['message'] );
	}

	/**
	 * Import an archive into this site (replaces the database and wp-content files).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to a .zip or .tar made by EHM WP Migrate, or the name of a stored backup.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp ehowme import ~/example-com-20261105-120000-abc123def456.zip
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Flags.
	 */
	public function import( $args, $assoc ): void {
		$source = (string) $args[0];
		$name   = basename( $source );
		EMG_Storage::ensure();
		if ( null === EMG_Storage::backup_path( $name ) ) {
			if ( ! is_file( $source ) ) {
				WP_CLI::error( "File not found: $source" );
			}
			if ( ! EMG_Storage::is_backup_name( $name ) ) {
				WP_CLI::error( 'The file must end in .zip or .tar and use only letters, digits, dots, dashes and underscores.' );
			}
			WP_CLI::log( 'Copying the archive into the backups folder…' );
			if ( ! copy( $source, EMG_Storage::backups_dir() . '/' . $name ) ) {
				WP_CLI::error( 'Could not copy the archive (disk full or no permission?).' );
			}
		}
		try {
			$job = EMG_Importer::start_from_backup( $name );
		} catch ( Throwable $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$job = $this->drive( $job, 'EMG_Importer' );
		$c   = (array) ( $job->data['confirm'] ?? array() );
		WP_CLI::log( '' );
		WP_CLI::log( 'Backup of:   ' . ( $c['from'] ?? '' ) );
		WP_CLI::log( 'Will become: ' . ( $c['to'] ?? '' ) );
		WP_CLI::log( 'Made on:     ' . ( $c['created'] ?? '' ) );
		WP_CLI::log( 'Files:       ' . ( $c['files'] ?? '' ) . '   Size: ' . ( $c['size'] ?? '' ) . '   Database: ' . ( ! empty( $c['database'] ) ? 'yes' : 'no' ) );
		WP_CLI::confirm( 'This replaces this site\'s database and wp-content files. Continue?', $assoc );
		EMG_Importer::confirm( $job );
		$job->save();
		$job = $this->drive( $job, 'EMG_Importer' );
		$this->print_warnings( $job );
		WP_CLI::success( (string) $job->data['message'] . ' Log in with a user from the imported site, then re-save Settings → Permalinks (or run: wp rewrite flush).' );
	}

	/**
	 * List backups stored on this server.
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Flags.
	 */
	public function backups( $args, $assoc ): void {
		$rows = array();
		foreach ( EMG_Storage::list_backups() as $b ) {
			$rows[] = array(
				'name' => $b['name'],
				'size' => size_format( $b['size'], 1 ),
				'made' => wp_date( 'Y-m-d H:i', $b['mtime'] ),
				'site' => (string) ( $b['meta']['site'] ?? '' ),
			);
		}
		if ( ! $rows ) {
			WP_CLI::log( 'No backups yet. Run: wp ehowme export' );
			return;
		}
		WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'name', 'size', 'made', 'site' ) );
		WP_CLI::log( 'Folder: ' . EMG_Storage::backups_dir() );
	}

	/**
	 * Upload a stored backup to Google Drive.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Backup file name (see: wp ehowme backups).
	 *
	 * @subcommand drive-upload
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Flags.
	 */
	public function drive_upload( $args, $assoc ): void {
		try {
			$job = EMG_Exporter::start_drive_upload( basename( (string) $args[0] ) );
		} catch ( Throwable $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$job = $this->drive( $job, 'EMG_Exporter' );
		$r   = (array) ( $job->data['result'] ?? array() );
		if ( ! empty( $r['drive_link'] ) ) {
			WP_CLI::log( 'Google Drive: ' . $r['drive_link'] );
		}
		WP_CLI::success( (string) $job->data['message'] );
	}

	/**
	 * Show the system check (HTTPS behind the tunnel, redirect URI, limits, Drive connection).
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Flags.
	 */
	public function status( $args, $assoc ): void {
		$rows = array();
		foreach ( EMG_Env::report() as $r ) {
			$rows[] = array(
				'check' => $r['label'],
				'value' => $r['value'],
				'ok'    => $r['ok'] ? 'ok' : 'CHECK',
			);
		}
		$rows[] = array(
			'check' => 'Google Drive',
			'value' => EMG_GDrive::is_connected() ? 'connected ' . EMG_GDrive::account_label() . ' → "' . EMG_Settings::folder_name() . '"' : 'not connected (wp-admin → EHM WP Migrate → Settings)',
			'ok'    => EMG_GDrive::is_connected() ? 'ok' : 'CHECK',
		);
		WP_CLI\Utils\format_items( 'table', $rows, array( 'check', 'value', 'ok' ) );
		WP_CLI::log( 'Note: over SSH there is no browser request, so "HTTPS / Cloudflare" rows reflect the site address only.' );
	}
}

WP_CLI::add_command( 'ehowme', 'EMG_CLI' );
