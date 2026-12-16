<?php
/**
 * Backups page: archives stored on this server.
 *
 * @package EHowMe_Migrate
 * @var array $emg_backups
 */

defined( 'ABSPATH' ) || exit;

$emg_connected = EMG_GDrive::is_connected();
?>
<div class="emg-card">
	<div class="emg-card-head">
		<h2><?php esc_html_e( 'Backups on this server', 'ehowme-migrate' ); ?></h2>
		<a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=emg-export' ) ); ?>"><?php esc_html_e( 'Create backup', 'ehowme-migrate' ); ?></a>
	</div>
	<?php if ( empty( $emg_backups ) ) : ?>
		<p class="emg-empty"><?php esc_html_e( 'No backups yet. Create one from the Export page.', 'ehowme-migrate' ); ?></p>
	<?php else : ?>
		<table class="widefat striped emg-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Backup', 'ehowme-migrate' ); ?></th>
					<th><?php esc_html_e( 'Made', 'ehowme-migrate' ); ?></th>
					<th><?php esc_html_e( 'Size', 'ehowme-migrate' ); ?></th>
					<th class="emg-actions-col"><?php esc_html_e( 'Actions', 'ehowme-migrate' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $emg_backups as $emg_b ) : ?>
				<tr data-name="<?php echo esc_attr( $emg_b['name'] ); ?>">
					<td>
						<strong class="emg-file"><?php echo esc_html( $emg_b['name'] ); ?></strong>
						<?php if ( ! empty( $emg_b['meta']['site'] ) ) : ?>
							<br><small><?php echo esc_html( (string) $emg_b['meta']['site'] ); ?></small>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $emg_b['mtime'] ) ); ?></td>
					<td><?php echo esc_html( size_format( $emg_b['size'], 1 ) ); ?></td>
					<td class="emg-actions">
						<a class="button" href="<?php echo esc_url( EMG_Plugin::download_url( $emg_b['name'] ) ); ?>"><?php esc_html_e( 'Download', 'ehowme-migrate' ); ?></a>
						<button type="button" class="button emg-act" data-act="drive" <?php disabled( ! $emg_connected ); ?> title="<?php echo $emg_connected ? '' : esc_attr__( 'Connect Google Drive in Settings first', 'ehowme-migrate' ); ?>"><?php esc_html_e( 'Send to Drive', 'ehowme-migrate' ); ?></button>
						<button type="button" class="button emg-act" data-act="restore"><?php esc_html_e( 'Restore', 'ehowme-migrate' ); ?></button>
						<button type="button" class="button-link emg-act emg-delete" data-act="delete"><?php esc_html_e( 'Delete', 'ehowme-migrate' ); ?></button>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
	<p class="emg-meta">
		<?php
		/* translators: %s: folder path */
		echo esc_html( sprintf( __( 'Stored in %s (blocked from web visitors).', 'ehowme-migrate' ), str_replace( ABSPATH, '/', EMG_Storage::backups_dir() ) ) );
		?>
	</p>
</div>
