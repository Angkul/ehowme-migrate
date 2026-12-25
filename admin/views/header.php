<?php
/**
 * Page header with tabs.
 *
 * @package EHowMe_Migrate
 * @var string $emg_tab
 */

defined( 'ABSPATH' ) || exit;

$emg_tabs = array(
	'export'   => array( __( 'Export', 'ehowme-migrate' ), 'emg-export' ),
	'import'   => array( __( 'Import', 'ehowme-migrate' ), 'emg-import' ),
	'backups'  => array( __( 'Backups', 'ehowme-migrate' ), 'emg-backups' ),
	'settings' => array( __( 'Settings', 'ehowme-migrate' ), 'emg-settings' ),
	'help'     => array( 'วิธีใช้', 'emg-help' ),
);
?>
<div class="emg-header">
	<div class="emg-brand">
		<span class="emg-logo" aria-hidden="true"></span>
		<div>
			<h1><?php esc_html_e( 'EHM WP Migrate', 'ehowme-migrate' ); ?></h1>
			<p><?php esc_html_e( 'Back up, move and restore your whole site.', 'ehowme-migrate' ); ?></p>
		</div>
	</div>
	<nav class="emg-tabs" aria-label="<?php esc_attr_e( 'EHM WP Migrate sections', 'ehowme-migrate' ); ?>">
		<?php foreach ( $emg_tabs as $emg_key => $emg_t ) : ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $emg_t[1] ) ); ?>" class="emg-tab<?php echo $emg_key === $emg_tab ? ' is-active' : ''; ?>"<?php echo $emg_key === $emg_tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $emg_t[0] ); ?></a>
		<?php endforeach; ?>
	</nav>
</div>
<hr class="wp-header-end">
