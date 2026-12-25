<?php
/**
 * Settings page: Google Drive client, folder, archive format.
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

$emg_s         = EMG_Settings::all();
$emg_connected = EMG_GDrive::is_connected();
$emg_has_secret = '' !== EMG_Settings::client_secret();
$emg_msg       = isset( $_GET['emg_msg'] ) ? sanitize_key( wp_unslash( $_GET['emg_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$emg_err       = isset( $_GET['emg_err'] ) ? sanitize_text_field( rawurldecode( wp_unslash( (string) $_GET['emg_err'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$emg_messages  = array(
	'saved'        => __( 'Settings saved.', 'ehowme-migrate' ),
	'connected'    => __( 'Google Drive is connected.', 'ehowme-migrate' ),
	'disconnected' => __( 'Google Drive was disconnected.', 'ehowme-migrate' ),
);
?>
<?php if ( isset( $emg_messages[ $emg_msg ] ) ) : ?>
	<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $emg_messages[ $emg_msg ] ); ?></p></div>
<?php endif; ?>
<?php if ( '' !== $emg_err ) : ?>
	<div class="notice notice-error"><p><?php echo esc_html( $emg_err ); ?></p></div>
<?php endif; ?>
<?php if ( EMG_Env::opened_by_private_address() ) : ?>
	<div class="notice notice-warning"><p>
		<?php
		/* translators: %s: public site address */
		echo esc_html( sprintf( __( 'You opened this page through a local address. Google always returns to the public address, so open %s to connect Google Drive (for example through your Cloudflare Tunnel domain).', 'ehowme-migrate' ), (string) get_option( 'home' ) ) );
		?>
	</p></div>
<?php endif; ?>
<?php if ( EMG_Env::https_mismatch() ) : ?>
	<div class="notice notice-warning"><p>
		<?php esc_html_e( 'Your site is reached over HTTPS through a proxy or tunnel, but WordPress does not know it. Google sign-in still uses the https address below; to fix links everywhere see', 'ehowme-migrate' ); ?>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=emg-help' ) ); ?>">วิธีใช้ / Help</a>.
	</p></div>
<?php endif; ?>

<div class="emg-grid">
	<div class="emg-main">
		<div class="emg-card">
			<div class="emg-card-head">
				<h2><?php esc_html_e( 'Google Drive', 'ehowme-migrate' ); ?></h2>
				<span class="emg-status <?php echo $emg_connected ? 'is-on' : 'is-off'; ?>">
					<?php
					echo esc_html(
						$emg_connected
							/* translators: %s: Google account */
							? sprintf( __( 'Connected as %s', 'ehowme-migrate' ), EMG_GDrive::account_label() ? EMG_GDrive::account_label() : __( 'your Google account', 'ehowme-migrate' ) )
							: __( 'Not connected', 'ehowme-migrate' )
					);
					?>
				</span>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="emg_save_settings">
				<?php wp_nonce_field( 'emg_save_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="emg-client-id"><?php esc_html_e( 'Client ID', 'ehowme-migrate' ); ?></label></th>
						<td><input type="text" id="emg-client-id" class="large-text code" name="emg[client_id]" value="<?php echo esc_attr( (string) $emg_s['client_id'] ); ?>" autocomplete="off" placeholder="1234567890-abc.apps.googleusercontent.com"></td>
					</tr>
					<tr>
						<th scope="row"><label for="emg-client-secret"><?php esc_html_e( 'Client secret', 'ehowme-migrate' ); ?></label></th>
						<td>
							<input type="password" id="emg-client-secret" class="regular-text code" name="emg[client_secret]" value="" autocomplete="new-password" placeholder="<?php echo $emg_has_secret ? esc_attr__( 'Saved (leave empty to keep)', 'ehowme-migrate' ) : 'GOCSPX-…'; ?>">
							<p class="description"><?php esc_html_e( 'Stored encrypted with this site\'s security keys.', 'ehowme-migrate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="emg-redirect"><?php esc_html_e( 'Authorized redirect URI', 'ehowme-migrate' ); ?></label></th>
						<td>
							<div class="emg-copy">
								<input type="text" id="emg-redirect" class="large-text code" readonly value="<?php echo esc_attr( EMG_GDrive::redirect_uri() ); ?>">
								<button type="button" class="button emg-copy-btn" data-copy="#emg-redirect"><?php esc_html_e( 'Copy', 'ehowme-migrate' ); ?></button>
							</div>
							<p class="description"><?php esc_html_e( 'Paste this exactly into your Google Cloud OAuth client.', 'ehowme-migrate' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="emg-folder"><?php esc_html_e( 'Drive folder name', 'ehowme-migrate' ); ?></label></th>
						<td><input type="text" id="emg-folder" class="regular-text" name="emg[folder_name]" value="<?php echo esc_attr( (string) $emg_s['folder_name'] ); ?>" placeholder="<?php echo esc_attr( EMG_Settings::DEFAULT_FOLDER ); ?>">
							<p class="description"><?php esc_html_e( 'Created in My Drive if it does not exist.', 'ehowme-migrate' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'After uploading', 'ehowme-migrate' ); ?></th>
						<td><label><input type="checkbox" name="emg[keep_local]" value="1" <?php checked( ! empty( $emg_s['keep_local'] ) ); ?>> <?php esc_html_e( 'Keep a copy on this server too', 'ehowme-migrate' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Archive format', 'ehowme-migrate' ); ?></th>
						<td>
							<fieldset>
								<label><input type="radio" name="emg[archive_format]" value="zip" <?php checked( 'tar' !== $emg_s['archive_format'] ); ?> <?php disabled( ! EMG_Archive::zip_available() ); ?>> <?php esc_html_e( 'Zip, compressed (recommended)', 'ehowme-migrate' ); ?></label><br>
								<label><input type="radio" name="emg[archive_format]" value="tar" <?php checked( 'tar' === $emg_s['archive_format'] ); ?>> <?php esc_html_e( 'Tar, uncompressed (faster for very large sites)', 'ehowme-migrate' ); ?></label>
								<?php if ( ! EMG_Archive::zip_available() ) : ?>
									<p class="description"><?php esc_html_e( 'ZipArchive is not installed on this server, so tar is used.', 'ehowme-migrate' ); ?></p>
								<?php endif; ?>
							</fieldset>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'ehowme-migrate' ) ); ?>
			</form>

			<div class="emg-connect">
				<?php if ( $emg_connected ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="emg_gdrive_disconnect">
						<?php wp_nonce_field( 'emg_gdrive_disconnect' ); ?>
						<button class="button"><?php esc_html_e( 'Disconnect Google Drive', 'ehowme-migrate' ); ?></button>
					</form>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="emg_gdrive_connect">
						<?php wp_nonce_field( 'emg_gdrive_connect' ); ?>
						<button class="button button-primary emg-google-btn" <?php disabled( ! EMG_GDrive::has_client() ); ?>><?php esc_html_e( 'Connect Google Drive', 'ehowme-migrate' ); ?></button>
						<?php if ( ! EMG_GDrive::has_client() ) : ?>
							<span class="description"><?php esc_html_e( 'Save a Client ID and secret first.', 'ehowme-migrate' ); ?></span>
						<?php endif; ?>
					</form>
				<?php endif; ?>
			</div>
		</div>
	</div>

	<aside class="emg-card emg-side">
		<h3><?php esc_html_e( 'Set up your Google client (once)', 'ehowme-migrate' ); ?></h3>
		<ol class="emg-steps">
			<li><?php esc_html_e( 'Open console.cloud.google.com and create (or pick) a project.', 'ehowme-migrate' ); ?></li>
			<li><?php esc_html_e( 'APIs & Services → Library → enable "Google Drive API".', 'ehowme-migrate' ); ?></li>
			<li><?php esc_html_e( 'Google Auth Platform: choose External, fill in the app name and your email, then open Audience and click Publish app. While the app is in Testing, Google disconnects it every 7 days.', 'ehowme-migrate' ); ?></li>
			<li><?php esc_html_e( 'Credentials → Create credentials → OAuth client ID → Web application.', 'ehowme-migrate' ); ?></li>
			<li><?php esc_html_e( 'Add the redirect URI shown on the left under "Authorized redirect URIs".', 'ehowme-migrate' ); ?></li>
			<li><?php esc_html_e( 'Copy the Client ID and Client secret here, save, then click Connect Google Drive.', 'ehowme-migrate' ); ?></li>
		</ol>
		<p class="emg-meta"><?php esc_html_e( 'Access is limited to files this plugin creates in your Drive (drive.file).', 'ehowme-migrate' ); ?></p>
	</aside>
</div>
