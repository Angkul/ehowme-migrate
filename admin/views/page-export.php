<?php
/**
 * Export page.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

$emg_connected = EMG_GDrive::is_connected();
$emg_format    = EMG_Archive::choose_format();
?>
<div class="emg-grid">
	<form id="emg-export-form" class="emg-card emg-main" onsubmit="return false;">
		<h2><?php esc_html_e( 'Export site', 'ehowme-migrate' ); ?></h2>
		<p class="emg-lead">
			<?php esc_html_e( 'Packs your database and everything in wp-content (media, themes, plugins) into one archive file.', 'ehowme-migrate' ); ?>
		</p>

		<details class="emg-advanced">
			<summary><?php esc_html_e( 'Advanced options', 'ehowme-migrate' ); ?> <span><?php esc_html_e( '(what to leave out)', 'ehowme-migrate' ); ?></span></summary>
			<div class="emg-options">
				<fieldset>
					<legend><?php esc_html_e( 'Database', 'ehowme-migrate' ); ?></legend>
					<label><input type="checkbox" name="no_spam_comments" value="1"> <?php esc_html_e( 'Leave out spam comments', 'ehowme-migrate' ); ?></label>
					<label><input type="checkbox" name="no_post_revisions" value="1"> <?php esc_html_e( 'Leave out post revisions', 'ehowme-migrate' ); ?></label>
					<label><input type="checkbox" name="no_database" value="1"> <?php esc_html_e( 'Leave out the whole database', 'ehowme-migrate' ); ?></label>
				</fieldset>
				<fieldset>
					<legend><?php esc_html_e( 'Files', 'ehowme-migrate' ); ?></legend>
					<label><input type="checkbox" name="no_media" value="1"> <?php esc_html_e( 'Leave out the media library', 'ehowme-migrate' ); ?></label>
					<label><input type="checkbox" name="no_themes" value="1"> <?php esc_html_e( 'Leave out themes', 'ehowme-migrate' ); ?></label>
					<label><input type="checkbox" name="no_plugins" value="1"> <?php esc_html_e( 'Leave out plugins', 'ehowme-migrate' ); ?></label>
					<label><input type="checkbox" name="no_muplugins" value="1"> <?php esc_html_e( 'Leave out must-use plugins', 'ehowme-migrate' ); ?></label>
					<label><input type="checkbox" name="no_cache" value="1" checked> <?php esc_html_e( 'Leave out cache folders', 'ehowme-migrate' ); ?></label>
				</fieldset>
			</div>
		</details>

		<div class="emg-destinations">
			<button type="button" class="emg-dest" data-destination="download">
				<span class="emg-dest-icon emg-icon-download" aria-hidden="true"></span>
				<span class="emg-dest-text">
					<strong><?php esc_html_e( 'Download to computer', 'ehowme-migrate' ); ?></strong>
					<small><?php esc_html_e( 'Save the archive through your browser.', 'ehowme-migrate' ); ?></small>
				</span>
			</button>
			<button type="button" class="emg-dest" data-destination="gdrive" <?php disabled( ! $emg_connected ); ?>>
				<span class="emg-dest-icon emg-icon-drive" aria-hidden="true"></span>
				<span class="emg-dest-text">
					<strong><?php esc_html_e( 'Upload to Google Drive', 'ehowme-migrate' ); ?></strong>
					<?php if ( $emg_connected ) : ?>
						<small>
							<?php
							/* translators: 1: folder name, 2: Google account */
							echo esc_html( sprintf( __( 'Folder "%1$s" · %2$s', 'ehowme-migrate' ), EMG_Settings::folder_name(), EMG_GDrive::account_label() ) );
							?>
						</small>
					<?php else : ?>
						<small><?php esc_html_e( 'Not connected yet.', 'ehowme-migrate' ); ?></small>
					<?php endif; ?>
				</span>
			</button>
		</div>
		<?php if ( ! $emg_connected ) : ?>
			<p class="emg-hint"><a href="<?php echo esc_url( admin_url( 'admin.php?page=emg-settings' ) ); ?>"><?php esc_html_e( 'Connect Google Drive in Settings', 'ehowme-migrate' ); ?> →</a></p>
		<?php endif; ?>
	</form>

	<aside class="emg-card emg-side">
		<h3><?php esc_html_e( 'How it works', 'ehowme-migrate' ); ?></h3>
		<ol>
			<li><?php esc_html_e( 'Export here and keep the archive file.', 'ehowme-migrate' ); ?></li>
			<li><?php esc_html_e( 'Install eHowMe Migrate on the new site.', 'ehowme-migrate' ); ?></li>
			<li><?php esc_html_e( 'Open Import there and choose the archive.', 'ehowme-migrate' ); ?></li>
		</ol>
		<p class="emg-meta">
			<?php
			echo esc_html(
				'zip' === $emg_format
					? __( 'Format: zip (compressed).', 'ehowme-migrate' )
					: ( EMG_Archive::zip_available() ? __( 'Format: tar (uncompressed, chosen in Settings).', 'ehowme-migrate' ) : __( 'Format: tar (uncompressed), because ZipArchive is not available on this server.', 'ehowme-migrate' ) )
			);
			?>
		</p>
		<p class="emg-meta"><?php esc_html_e( 'Large sites are processed in small steps, so it works on shared hosting. Keep this tab open until it finishes.', 'ehowme-migrate' ); ?></p>
	</aside>
</div>
