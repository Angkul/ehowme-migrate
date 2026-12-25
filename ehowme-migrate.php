<?php
/**
 * Plugin Name:       EHM WP Migrate
 * Plugin URI:        https://www.ehowme.com/ehm-wp-migrate/
 * Description:       Export your whole WordPress site (database + wp-content) into one archive, download it or send it to Google Drive, and import it on any host with safe address replacement.
 * Version:           1.0.2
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

define( 'EMG_VERSION', '1.0.2' );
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
	// Icon, banner and screenshots of the details window; "tested up to" is the site's own WordPress version.
	add_filter(
		'puc_request_info_result-' . EMG_SLUG,
		static function ( $info ) {
			if ( $info ) {
				$info->tested  = get_bloginfo( 'version' );
				$info->icons   = array(
					'1x' => EMG_URL . 'assets/icon-128x128.png?v=' . EMG_VERSION,
					'2x' => EMG_URL . 'assets/icon-256x256.png?v=' . EMG_VERSION,
				);
				$info->banners = array(
					'low'  => EMG_URL . 'assets/banner-772x250.jpg?v=' . EMG_VERSION,
					'high' => EMG_URL . 'assets/banner-1544x500.jpg?v=' . EMG_VERSION,
				);
				if ( is_array( $info->sections ) ) {
					$shots = array(
						1 => 'Export: choose what to leave out and where to keep the file',
						2 => 'Import: check the source and target site before you confirm',
						3 => 'Done: the site address was updated',
					);
					$html  = '';
					foreach ( $shots as $n => $caption ) {
						$url   = esc_url( EMG_URL . 'assets/screenshot-' . $n . '.jpg?v=' . EMG_VERSION );
						$html .= '<li><a href="' . $url . '"><img src="' . $url . '" alt="' . esc_attr( $caption ) . '"></a><p>' . esc_html( $caption ) . '</p></li>';
					}
					$changelog = $info->sections['changelog'] ?? null;
					unset( $info->sections['changelog'] );
					$info->sections['screenshots'] = '<ol>' . $html . '</ol>';
					if ( null !== $changelog ) {
						$info->sections['changelog'] = $changelog; // Keep it the last tab.
					}
				}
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
