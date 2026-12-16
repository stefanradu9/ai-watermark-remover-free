<?php
/**
 * Plugin Name: WTA – AI Watermark Remover
 * Description: Inspect and clean verified AI-provenance markers from WordPress posts and common image attachments.
 * Version: 1.0.0
 * Requires at least: 6.7
 * Requires PHP: 7.4
 * Author: Stefan Radu
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wta-ai-watermark-remover
 * Domain Path: /languages
 *
 * @package AIWatermarkRemover
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The GitHub edition uses a different plugin basename but owns the same runtime.
if ( function_exists( 'aiwmr_plugin' ) ) {
	if ( defined( 'WP_SANDBOX_SCRAPING' ) && WP_SANDBOX_SCRAPING ) {
		wp_die( esc_html__( 'Deactivate the previous AI Watermark Remover plugin before activating WTA – AI Watermark Remover.', 'wta-ai-watermark-remover' ) );
	}
	return;
}

define( 'AIWMR_VERSION', '1.0.0' );
define( 'AIWMR_FILE', __FILE__ );
define( 'AIWMR_PATH', plugin_dir_path( __FILE__ ) );
define( 'AIWMR_URL', plugin_dir_url( __FILE__ ) );

require_once AIWMR_PATH . 'includes/class-aiwmr-activator.php';
require_once AIWMR_PATH . 'includes/repositories/class-aiwmr-repository-schema.php';
require_once AIWMR_PATH . 'includes/repositories/class-aiwmr-run-lease.php';
require_once AIWMR_PATH . 'includes/repositories/class-aiwmr-repository.php';
require_once AIWMR_PATH . 'includes/class-aiwmr-error-result.php';
require_once AIWMR_PATH . 'includes/scanners/class-aiwmr-text-scanner.php';
require_once AIWMR_PATH . 'includes/scanners/class-aiwmr-jpeg-parser.php';
require_once AIWMR_PATH . 'includes/scanners/class-aiwmr-image-scanner.php';
require_once AIWMR_PATH . 'includes/cleaners/class-aiwmr-text-cleaner.php';
require_once AIWMR_PATH . 'includes/cleaners/class-aiwmr-image-cleaner.php';
require_once AIWMR_PATH . 'includes/services/class-aiwmr-backup-service.php';
require_once AIWMR_PATH . 'includes/services/class-aiwmr-lock-service.php';
require_once AIWMR_PATH . 'includes/services/class-aiwmr-image-file-resolver.php';
require_once AIWMR_PATH . 'includes/services/class-aiwmr-image-operation-guard.php';
require_once AIWMR_PATH . 'includes/services/class-aiwmr-image-service-support.php';
require_once AIWMR_PATH . 'includes/services/class-aiwmr-elementor-text.php';
require_once AIWMR_PATH . 'includes/services/class-aiwmr-text-service.php';
require_once AIWMR_PATH . 'includes/services/class-aiwmr-image-service.php';
require_once AIWMR_PATH . 'includes/services/class-aiwmr-batch-service.php';
require_once AIWMR_PATH . 'includes/services/class-aiwmr-retention-service.php';
require_once AIWMR_PATH . 'includes/services/class-aiwmr-status-service.php';
require_once AIWMR_PATH . 'includes/services/class-aiwmr-object-lookup.php';
require_once AIWMR_PATH . 'includes/validators/class-aiwmr-validator.php';
require_once AIWMR_PATH . 'includes/rest/class-aiwmr-rest-response.php';
require_once AIWMR_PATH . 'includes/rest/class-aiwmr-rest-batch-routes.php';
require_once AIWMR_PATH . 'includes/rest/class-aiwmr-rest-lookup-routes.php';
require_once AIWMR_PATH . 'includes/rest/class-aiwmr-rest.php';
require_once AIWMR_PATH . 'includes/admin/class-aiwmr-admin.php';
require_once AIWMR_PATH . 'includes/admin/class-aiwmr-context-ui.php';
require_once AIWMR_PATH . 'includes/cron/class-aiwmr-cron.php';
require_once AIWMR_PATH . 'includes/class-aiwmr-plugin.php';

register_activation_hook( AIWMR_FILE, array( 'AIWatermarkRemover\\Activator', 'activate' ) );
register_deactivation_hook( AIWMR_FILE, array( 'AIWatermarkRemover\\Activator', 'deactivate' ) );

if ( ! function_exists( 'aiwmr_plugin' ) ) {
	/**
	 * Return the plugin coordinator.
	 *
	 * @return AIWatermarkRemover\Plugin
	 */
	function aiwmr_plugin() {
		return AIWatermarkRemover\Plugin::instance();
	}
}

aiwmr_plugin()->register_hooks();
