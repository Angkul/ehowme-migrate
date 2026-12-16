<?php
/**
 * Removes the plugin's settings when it is deleted from the Plugins screen.
 * Backup archives in wp-content/ehowme-migrate-storage are kept on purpose,
 * so deleting the plugin never deletes someone's backups.
 *
 * @package EHowMe_Migrate
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'emg_settings' );
delete_option( 'emg_gdrive' );
wp_clear_scheduled_hook( 'emg_daily_cleanup' );
