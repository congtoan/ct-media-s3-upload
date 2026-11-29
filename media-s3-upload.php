<?php
/**
 * Plugin Name: CT Media S3 Upload
 * Plugin URI:  https://github.com/congtoan/ct-media-s3-upload
 * Description: Mirrors every WordPress media upload (original + all thumbnail sizes) to one or more S3-compatible buckets (e.g. Linode Object Storage) and deletes it there when the attachment is deleted. Buckets are managed in the dashboard. Works alongside Media Cloud or on its own. Does not change attachment data.
 * Version:     2.0.0
 * Author:      Cong Toan
 * Author URI:  https://github.com/congtoan
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires PHP: 7.4
 * Requires at least: 5.6
 * Text Domain: ct-media-s3-upload
 * Domain Path: /languages
 *
 * Buckets are managed in Network Admin → Settings → Media S3 Buckets (multisite)
 * or Settings → Media S3 Buckets (single site). Secrets are stored encrypted.
 *
 * Upgrade from 1.x: the bucket defined with CT_MEDIA_S3_* constants in wp-config.php
 * or in config-s3.php is imported into the bucket list automatically, once.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CT_MEDIA_S3_VERSION', '2.0.0' );
define( 'CT_MEDIA_S3_FILE', __FILE__ );
define( 'CT_MEDIA_S3_DIR', __DIR__ );

add_action( 'init', function () {
	load_plugin_textdomain( 'ct-media-s3-upload', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

/**
 * Show a notice in wp-admin instead of breaking the site when something is missing.
 * Strings are translated when the notice is displayed (after init), not at load time.
 *
 * @param string $problem 'vendor'
 */
function ct_media_s3_upload_admin_notice( $problem ) {
	$cb = function () use ( $problem ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( $problem === 'vendor' ) {
			$message = __( 'vendor/autoload.php not found. Run "composer install" in the plugin folder, or install the release zip that includes vendor/.', 'ct-media-s3-upload' );
		} else {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>CT Media S3 Upload:</strong> ' . esc_html( $message ) . '</p></div>';
	};
	add_action( 'admin_notices', $cb );
	add_action( 'network_admin_notices', $cb );
}

$ct_media_s3_autoload = __DIR__ . '/vendor/autoload.php';
if ( ! file_exists( $ct_media_s3_autoload ) ) {
	ct_media_s3_upload_admin_notice( 'vendor' );
	return;
}
require_once $ct_media_s3_autoload;

require_once __DIR__ . '/includes/class-ct-media-s3-crypto.php';
require_once __DIR__ . '/includes/class-ct-media-s3-buckets.php';
require_once __DIR__ . '/includes/class-ct-media-s3-sync.php';

// Import the 1.x bucket (wp-config constants / config-s3.php) once.
// Must wait for plugins_loaded: encryption uses wp_salt() from pluggable.php,
// which WordPress loads only after all plugin files are included.
add_action( 'plugins_loaded', [ 'CT_Media_S3_Buckets', 'maybe_import_legacy' ], 1 );

new CT_Media_S3_Sync();

if ( is_admin() ) {
	require_once __DIR__ . '/includes/class-ct-media-s3-admin.php';
	new CT_Media_S3_Admin();
}
