<?php
/**
 * Import page.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="emg-grid">
	<div class="emg-card emg-main">
		<h2><?php esc_html_e( 'Import site', 'ehowme-migrate' ); ?></h2>
		<p class="emg-lead"><?php esc_html_e( 'Restore an archive made with eHowMe Migrate. Old addresses inside the database are changed to this site\'s address automatically.', 'ehowme-migrate' ); ?></p>

		<label id="emg-drop" class="emg-drop" for="emg-file">
			<span class="emg-drop-icon" aria-hidden="true"></span>
			<strong><?php esc_html_e( 'Drag a backup here', 'ehowme-migrate' ); ?></strong>
			<span><?php esc_html_e( 'or click to choose a .zip or .tar file', 'ehowme-migrate' ); ?></span>
			<input type="file" id="emg-file" accept=".zip,.tar" hidden>
		</label>
		<p class="emg-meta">
			<?php
			/* translators: %s: piece size, e.g. 8 MB */
			echo esc_html( sprintf( __( 'No size limit: the file is sent in %s pieces.', 'ehowme-migrate' ), size_format( EMG_Importer::upload_chunk_size() ) ) );
			?>
		</p>
	</div>
	<aside class="emg-card emg-side">
		<h3><?php esc_html_e( 'Before you import', 'ehowme-migrate' ); ?></h3>
		<ul>
			<li><?php esc_html_e( 'Everything on this site will be replaced.', 'ehowme-migrate' ); ?></li>
			<li><?php esc_html_e( 'You will be signed out and log in with the imported site\'s users.', 'ehowme-migrate' ); ?></li>
			<li>
				<?php esc_html_e( 'Already uploaded backups can be restored from', 'ehowme-migrate' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=emg-backups' ) ); ?>"><?php esc_html_e( 'Backups', 'ehowme-migrate' ); ?></a>.
			</li>
		</ul>
	</aside>
</div>
