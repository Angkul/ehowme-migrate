<?php
/**
 * Admin menu, pages, AJAX endpoints and admin-post handlers.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

final class EMG_Plugin {

	public const CAP   = 'manage_options';
	public const NONCE = 'emg_ajax';
	public const CRON  = 'emg_daily_cleanup';

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( self::CRON, array( 'EMG_Storage', 'cleanup' ) );
		add_filter( 'plugin_action_links_' . EMG_BASENAME, array( $this, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );

		foreach ( array( 'export_start', 'step', 'import_start', 'upload_chunk', 'import_backup', 'import_confirm', 'drive_upload', 'cancel', 'delete_backup' ) as $action ) {
			add_action( 'wp_ajax_emg_' . $action, array( $this, 'ajax_' . $action ) );
		}
		add_action( 'admin_post_emg_download', array( $this, 'post_download' ) );
		add_action( 'admin_post_emg_save_settings', array( $this, 'post_save_settings' ) );
		add_action( 'admin_post_emg_gdrive_connect', array( $this, 'post_gdrive_connect' ) );
		add_action( 'admin_post_emg_gdrive_callback', array( $this, 'post_gdrive_callback' ) );
		add_action( 'admin_post_emg_gdrive_disconnect', array( $this, 'post_gdrive_disconnect' ) );
	}

	public static function activate(): void {
		EMG_Storage::ensure();
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON );
	}

	// ---------------------------------------------------------------- menu

	public function menu(): void {
		$icon = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M10 2 3 6v8l7 4 7-4V6l-7-4zm0 2.2 4.6 2.6L10 9.4 5.4 6.8 10 4.2zM5 8.5l4 2.3v4.6l-4-2.3V8.5zm6 6.9v-4.6l4-2.3v4.6l-4 2.3z"/></svg>' );
		add_menu_page( __( 'EHM WP Migrate', 'ehowme-migrate' ), __( 'EHM WP Migrate', 'ehowme-migrate' ), self::CAP, 'emg-export', array( $this, 'page_export' ), $icon, 76 );
		add_submenu_page( 'emg-export', __( 'Export', 'ehowme-migrate' ), __( 'Export', 'ehowme-migrate' ), self::CAP, 'emg-export', array( $this, 'page_export' ) );
		add_submenu_page( 'emg-export', __( 'Import', 'ehowme-migrate' ), __( 'Import', 'ehowme-migrate' ), self::CAP, 'emg-import', array( $this, 'page_import' ) );
		add_submenu_page( 'emg-export', __( 'Backups', 'ehowme-migrate' ), __( 'Backups', 'ehowme-migrate' ), self::CAP, 'emg-backups', array( $this, 'page_backups' ) );
		add_submenu_page( 'emg-export', __( 'Settings', 'ehowme-migrate' ), __( 'Settings', 'ehowme-migrate' ), self::CAP, 'emg-settings', array( $this, 'page_settings' ) );
		add_submenu_page( 'emg-export', __( 'How to use', 'ehowme-migrate' ), 'วิธีใช้ / Help', self::CAP, 'emg-help', array( $this, 'page_help' ) );
	}

	public function page_help(): void {
		$this->view( 'page-help', array( 'emg_tab' => 'help' ) );
	}

	public function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=emg-export' ) ) . '">' . esc_html__( 'Export', 'ehowme-migrate' ) . '</a>' );
		return $links;
	}

	public function row_meta( array $links, string $file ): array {
		if ( EMG_BASENAME === $file ) {
			$links[] = '<a href="' . esc_url( EMG_DOCS_URL ) . '" target="_blank" rel="noopener">คู่มือ</a>';
		}
		return $links;
	}

	public function assets( string $hook ): void {
		if ( ! str_contains( $hook, 'emg-' ) ) {
			return;
		}
		wp_enqueue_style( 'emg-admin', EMG_URL . 'assets/admin.css', array(), EMG_VERSION );
		wp_enqueue_script( 'emg-admin', EMG_URL . 'assets/admin.js', array(), EMG_VERSION, true );
		wp_localize_script(
			'emg-admin',
			'EMG',
			array(
				'ajax'      => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( self::NONCE ),
				'chunk'     => EMG_Importer::upload_chunk_size(),
				'backups'   => admin_url( 'admin.php?page=emg-backups' ),
				'i18n'      => array(
					'working'      => __( 'Working…', 'ehowme-migrate' ),
					'exportTitle'  => __( 'Exporting your site', 'ehowme-migrate' ),
					'importTitle'  => __( 'Importing a backup', 'ehowme-migrate' ),
					'uploadTitle'  => __( 'Uploading to Google Drive', 'ehowme-migrate' ),
					'done'         => __( 'Done', 'ehowme-migrate' ),
					'failed'       => __( 'Something went wrong', 'ehowme-migrate' ),
					'cancel'       => __( 'Cancel', 'ehowme-migrate' ),
					'close'        => __( 'Close', 'ehowme-migrate' ),
					'download'     => __( 'Download backup', 'ehowme-migrate' ),
					'openDrive'    => __( 'Open in Google Drive', 'ehowme-migrate' ),
					'allBackups'   => __( 'See all backups', 'ehowme-migrate' ),
					'login'        => __( 'Log in again', 'ehowme-migrate' ),
					'confirmTitle' => __( 'Replace this site?', 'ehowme-migrate' ),
					'confirmText'  => __( 'Importing replaces this site\'s database, media, plugins and themes with the ones in the backup. This cannot be undone. Make sure you have a backup of this site first.', 'ehowme-migrate' ),
					'confirmCheck' => __( 'I understand this site will be replaced.', 'ehowme-migrate' ),
					'importNow'    => __( 'Import now', 'ehowme-migrate' ),
					'from'         => __( 'Backup of', 'ehowme-migrate' ),
					'to'           => __( 'Will become', 'ehowme-migrate' ),
					'created'      => __( 'Made on', 'ehowme-migrate' ),
					'files'        => __( 'Files', 'ehowme-migrate' ),
					'size'         => __( 'Size', 'ehowme-migrate' ),
					'database'     => __( 'Database included', 'ehowme-migrate' ),
					'yes'          => __( 'Yes', 'ehowme-migrate' ),
					'no'           => __( 'No', 'ehowme-migrate' ),
					'relogin'      => __( 'The imported site has its own users, so you have been signed out. Log in with a username and password from the imported site. Then visit Settings → Permalinks and click Save once.', 'ehowme-migrate' ),
					'replaced'     => __( 'Site address updated from %1$s to %2$s.', 'ehowme-migrate' ),
					'deleteAsk'    => __( 'Delete this backup from the server?', 'ehowme-migrate' ),
					'restoreAsk'   => __( 'Restore this backup over the current site?', 'ehowme-migrate' ),
					'cancelAsk'    => __( 'Stop now? Work done so far will be thrown away.', 'ehowme-migrate' ),
					'warnings'     => __( 'Notes', 'ehowme-migrate' ),
					'notBackup'    => __( 'Please choose a .zip or .tar backup file.', 'ehowme-migrate' ),
					'uploadRetry'  => __( 'Connection hiccup, trying again…', 'ehowme-migrate' ),
				),
			)
		);
	}

	// --------------------------------------------------------------- pages

	private function view( string $name, array $vars = array() ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'ehowme-migrate' ) );
		}
		EMG_Storage::ensure();
		extract( $vars, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
		echo '<div class="wrap emg-wrap">';
		include EMG_DIR . 'admin/views/header.php';
		include EMG_DIR . 'admin/views/' . $name . '.php';
		include EMG_DIR . 'admin/views/modal.php';
		echo '</div>';
	}

	public function page_export(): void {
		$this->view( 'page-export', array( 'emg_tab' => 'export' ) );
	}

	public function page_import(): void {
		$this->view( 'page-import', array( 'emg_tab' => 'import' ) );
	}

	public function page_backups(): void {
		$this->view(
			'page-backups',
			array(
				'emg_tab'     => 'backups',
				'emg_backups' => EMG_Storage::list_backups(),
			)
		);
	}

	public function page_settings(): void {
		$this->view( 'page-settings', array( 'emg_tab' => 'settings' ) );
	}

	/**
	 * Raw (not HTML-escaped) download link. wp_nonce_url() returns "&amp;" separators, which only
	 * work inside HTML; this link is also used from JavaScript after an export, so it is built
	 * with plain "&" and escaped with esc_url() only where it is printed into a page.
	 */
	public static function download_url( string $name ): string {
		return add_query_arg(
			array(
				'action'   => 'emg_download',
				'name'     => rawurlencode( $name ),
				'_wpnonce' => wp_create_nonce( 'emg_download_' . $name ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	// ---------------------------------------------------------------- AJAX

	private function check_ajax(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this.', 'ehowme-migrate' ) ), 403 );
		}
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired. Reload the page and try again.', 'ehowme-migrate' ) ), 403 );
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		if ( function_exists( 'set_time_limit' ) && ! in_array( 'set_time_limit', array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) ), true ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		ignore_user_abort( true );
	}

	private function post_str( string $key ): string {
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	private function job_from_request(): EMG_Job {
		$job = EMG_Job::load( $this->post_str( 'job' ) );
		if ( null === $job ) {
			throw new RuntimeException( __( 'This task was not found. It may have expired; please start again.', 'ehowme-migrate' ) );
		}
		return $job;
	}

	/**
	 * Wrap a handler: turn exceptions into JSON errors and mark the job failed.
	 */
	private function respond( callable $fn ): void {
		$this->check_ajax();
		try {
			$data = $fn();
			wp_send_json_success( $data );
		} catch ( Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	public function ajax_export_start(): void {
		$this->respond(
			function () {
				$opts = isset( $_POST['options'] ) && is_array( $_POST['options'] ) ? map_deep( wp_unslash( $_POST['options'] ), 'sanitize_text_field' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$job  = EMG_Exporter::start( $opts, $this->post_str( 'destination' ) );
				return $job->public_state();
			}
		);
	}

	public function ajax_drive_upload(): void {
		$this->respond(
			function () {
				return EMG_Exporter::start_drive_upload( $this->post_str( 'name' ) )->public_state();
			}
		);
	}

	public function ajax_import_start(): void {
		$this->respond(
			function () {
				$job = EMG_Importer::start_upload( $this->post_str( 'filename' ), (int) $this->post_str( 'size' ) );
				return $job->public_state() + array( 'chunk' => EMG_Importer::upload_chunk_size() );
			}
		);
	}

	public function ajax_upload_chunk(): void {
		$this->respond(
			function () {
				$job = $this->job_from_request();
				if ( empty( $_FILES['chunk']['tmp_name'] ) || ! is_uploaded_file( $_FILES['chunk']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput
					throw new RuntimeException( __( 'The upload piece did not arrive. Your host may limit upload size.', 'ehowme-migrate' ) );
				}
				if ( ! $job->lock() ) {
					return array( 'busy' => true );
				}
				try {
					EMG_Importer::receive_chunk( $job, (int) $this->post_str( 'offset' ), (string) $_FILES['chunk']['tmp_name'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput
					$job->save();
				} finally {
					$job->unlock();
				}
				return $job->public_state() + array( 'received' => (int) $job->data['upload_done'] );
			}
		);
	}

	public function ajax_import_backup(): void {
		$this->respond(
			function () {
				return EMG_Importer::start_from_backup( $this->post_str( 'name' ) )->public_state();
			}
		);
	}

	public function ajax_import_confirm(): void {
		$this->respond(
			function () {
				$job = $this->job_from_request();
				EMG_Importer::confirm( $job );
				$job->save();
				return $job->public_state();
			}
		);
	}

	public function ajax_step(): void {
		$this->respond(
			function () {
				$job = $this->job_from_request();
				if ( in_array( $job->data['step'], array( 'done', 'error' ), true ) ) {
					return $job->public_state();
				}
				if ( ! $job->lock() ) {
					return array( 'busy' => true ) + $job->public_state();
				}
				try {
					if ( 'import' === $job->data['type'] ) {
						EMG_Importer::run( $job );
					} else {
						EMG_Exporter::run( $job );
					}
				} catch ( Throwable $e ) {
					$job->data['error'] = $e->getMessage();
					$job->data['step']  = 'error';
					if ( 'import' === $job->data['type'] ) {
						EMG_Importer::abort( $job );
					} else {
						EMG_Exporter::abort( $job );
					}
				} finally {
					$job->save();
					$job->unlock();
				}
				$state = $job->public_state();
				$job->data['retry_in'] = 0;
				$job->save();
				return $state;
			}
		);
	}

	public function ajax_cancel(): void {
		$this->respond(
			function () {
				$job = $this->job_from_request();
				if ( 'import' === $job->data['type'] ) {
					EMG_Importer::abort( $job );
				} else {
					EMG_Exporter::abort( $job );
				}
				$job->delete();
				return array( 'cancelled' => true );
			}
		);
	}

	public function ajax_delete_backup(): void {
		$this->respond(
			function () {
				if ( ! EMG_Storage::delete_backup( $this->post_str( 'name' ) ) ) {
					throw new RuntimeException( __( 'Could not delete that backup.', 'ehowme-migrate' ) );
				}
				return array( 'deleted' => true );
			}
		);
	}

	// ---------------------------------------------------------- admin-post

	private function require_cap(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'ehowme-migrate' ), '', array( 'response' => 403 ) );
		}
	}

	public function post_download(): void {
		$this->require_cap();
		$name  = isset( $_GET['name'] ) ? sanitize_file_name( wp_unslash( (string) $_GET['name'] ) ) : '';
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'emg_download_' . $name ) ) {
			// Old link (e.g. opened from history or a bookmark): explain and offer a fresh one.
			$backups = admin_url( 'admin.php?page=emg-backups' );
			wp_die(
				'<p>' . esc_html__( 'This download link is out of date. Open Backups and click Download again.', 'ehowme-migrate' ) . '</p>'
				. '<p>ลิงก์ดาวน์โหลดนี้หมดอายุแล้ว กรุณาเปิดหน้า Backups แล้วกด Download ใหม่</p>'
				. '<p><a class="button button-primary" href="' . esc_url( $backups ) . '">' . esc_html__( 'Open Backups', 'ehowme-migrate' ) . '</a></p>',
				esc_html__( 'Download link expired', 'ehowme-migrate' ),
				array( 'response' => 403 )
			);
		}
		$path = EMG_Storage::backup_path( $name );
		if ( null === $path ) {
			wp_die( esc_html__( 'That backup was not found.', 'ehowme-migrate' ), '', array( 'response' => 404 ) );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		nocache_headers();
		header( 'Content-Type: ' . ( str_ends_with( $name, '.zip' ) ? 'application/zip' : 'application/x-tar' ) );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		$fh = fopen( $path, 'rb' );
		while ( $fh && ! feof( $fh ) ) {
			echo fread( $fh, 1048576 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			flush();
		}
		if ( $fh ) {
			fclose( $fh );
		}
		exit;
	}

	private function back_to_settings( array $args = array() ): void {
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=emg-settings' ) ) );
		exit;
	}

	public function post_save_settings(): void {
		$this->require_cap();
		check_admin_referer( 'emg_save_settings' );
		$input = isset( $_POST['emg'] ) && is_array( $_POST['emg'] ) ? wp_unslash( $_POST['emg'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		EMG_Settings::save( $input );
		$this->back_to_settings( array( 'emg_msg' => 'saved' ) );
	}

	public function post_gdrive_connect(): void {
		$this->require_cap();
		check_admin_referer( 'emg_gdrive_connect' );
		if ( ! EMG_GDrive::has_client() ) {
			$this->back_to_settings( array( 'emg_err' => rawurlencode( __( 'Enter and save your Google Client ID and Client secret first.', 'ehowme-migrate' ) ) ) );
		}
		wp_redirect( EMG_GDrive::auth_url() ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	public function post_gdrive_callback(): void {
		$this->require_cap();
		$query = array_map( 'sanitize_text_field', wp_unslash( $_GET ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- protected by the OAuth state value
		$error = EMG_GDrive::handle_callback( $query );
		if ( '' !== $error ) {
			$this->back_to_settings( array( 'emg_err' => rawurlencode( $error ) ) );
		}
		$this->back_to_settings( array( 'emg_msg' => 'connected' ) );
	}

	public function post_gdrive_disconnect(): void {
		$this->require_cap();
		check_admin_referer( 'emg_gdrive_disconnect' );
		EMG_GDrive::disconnect();
		$this->back_to_settings( array( 'emg_msg' => 'disconnected' ) );
	}
}
