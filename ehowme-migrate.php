<?php
/**
 * Plugin Name:       EHM WP Migrate
 * Plugin URI:        https://www.ehowme.com/ehm-wp-migrate/
 * Description:       Export your whole WordPress site (database + wp-content) into one archive, download it or send it to Google Drive, and import it on any host with safe address replacement.
 * Version:           1.0.1
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            eHowMe
 * Author URI:        https://www.ehowme.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ehowme-migrate
 * Domain Path:       /languages
 *
 * @package EHowMe_Migrate
 */

defined( 'ABSPATH' ) || exit;

define( 'EMG_VERSION', '1.0.1' );
define( 'EMG_FILE', __FILE__ );
define( 'EMG_DIR', plugin_dir_path( __FILE__ ) );
define( 'EMG_URL', plugin_dir_url( __FILE__ ) );
define( 'EMG_BASENAME', plugin_basename( __FILE__ ) );
define( 'EMG_SLUG', 'ehowme-migrate' );
define( 'EMG_DOCS_URL', 'https://www.ehowme.com/ehm-wp-migrate/docs/' );
// Identifies our archives in manifest.json. Kept from 1.0.0 (old plugin name) so backups work across versions.
define( 'EMG_GENERATOR', 'eHowMe Migrate' );

// Auto-update from GitHub releases (uses the ehowme-migrate.zip asset attached to each release).
$emg_puc = EMG_DIR . 'lib/plugin-update-checker/plugin-update-checker.php';
if ( file_exists( $emg_puc ) ) {
	require_once $emg_puc;
	$emg_updater = YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/Angkul/ehowme-migrate/',
		__FILE__,
		EMG_SLUG
	);
	$emg_updater->getVcsApi()->enableReleaseAssets();
	// Show "tested up to" as the site's own WordPress version in the update popup.
	add_filter(
		'puc_request_info_result-' . EMG_SLUG,
		static function ( $info ) {
			if ( $info ) {
				$info->tested = get_bloginfo( 'version' );
			}
			return $info;
		}
	);
}
unset( $emg_puc );

if ( PHP_VERSION_ID < 80100 ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'EHM WP Migrate needs PHP 8.1 or newer. Please ask your host to upgrade PHP.', 'ehowme-migrate' );
			echo '</p></div>';
		}
	);
	return;
}

require_once EMG_DIR . 'includes/class-emg-crypto.php';
require_once EMG_DIR . 'includes/class-emg-storage.php';
require_once EMG_DIR . 'includes/class-emg-job.php';
require_once EMG_DIR . 'includes/class-emg-replacer.php';
require_once EMG_DIR . 'includes/class-emg-tar.php';
require_once EMG_DIR . 'includes/class-emg-archive.php';
require_once EMG_DIR . 'includes/class-emg-database.php';
require_once EMG_DIR . 'includes/class-emg-settings.php';
require_once EMG_DIR . 'includes/class-emg-env.php';
require_once EMG_DIR . 'includes/class-emg-gdrive.php';
require_once EMG_DIR . 'includes/class-emg-exporter.php';
require_once EMG_DIR . 'includes/class-emg-importer.php';
require_once EMG_DIR . 'includes/class-emg-plugin.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once EMG_DIR . 'includes/class-emg-cli.php';
}

register_activation_hook( __FILE__, array( 'EMG_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'EMG_Plugin', 'deactivate' ) );

EMG_Plugin::instance();
