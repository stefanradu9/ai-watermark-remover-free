<?php
/**
 * Preserve plugin data unconditionally when the plugin is uninstalled.
 *
 * @package AIWatermarkRemover
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Intentionally no cleanup. Runs, results, operations, summaries, schedules,
// and encrypted rollback backups remain available for a future reinstall.
return;
