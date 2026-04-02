<?php
/**
 * Plugin Name: Woodmak B2B Specifications Download
 * Description: Adds a B2B-only product specifications zip download on single product pages.
 * Version: 1.0.0
 * Author: Oninova
 * Text Domain: woodmak-b2b-spec-download
 *
 * @package WoodmakB2BSpecDownload
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WM_B2B_SPEC_DOWNLOAD_VERSION', '1.0.0' );
define( 'WM_B2B_SPEC_DOWNLOAD_PATH', plugin_dir_path( __FILE__ ) );
define( 'WM_B2B_SPEC_DOWNLOAD_URL', plugin_dir_url( __FILE__ ) );

require_once WM_B2B_SPEC_DOWNLOAD_PATH . 'includes/class-wm-b2b-spec-download.php';

add_action(
	'plugins_loaded',
	static function () {
		WM_B2B_Spec_Download::init();
	},
	20
);
