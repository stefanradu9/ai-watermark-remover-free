<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Plugin-owned persistence schema installer.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Installs the Free plugin's custom tables.
 */
final class RepositorySchema {
	/**
	 * Install or upgrade the plugin-owned tables.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$runs    = $wpdb->prefix . 'aiwmr_runs';
		$results = $wpdb->prefix . 'aiwmr_results';
		$ops     = $wpdb->prefix . 'aiwmr_operations';

		dbDelta(
			"CREATE TABLE {$runs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			kind varchar(20) NOT NULL,
			cursor_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'queued',
			processed int(11) unsigned NOT NULL DEFAULT 0,
			findings int(11) unsigned NOT NULL DEFAULT 0,
			errors int(11) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			locked_until datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status_cursor (status,cursor_id),
			KEY created_by (created_by)
		) {$charset}"
		);

		dbDelta(
			"CREATE TABLE {$results} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			run_id bigint(20) unsigned NOT NULL DEFAULT 0,
			object_type varchar(20) NOT NULL,
			object_id bigint(20) unsigned NOT NULL,
			content_hash char(64) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'clean',
			findings longtext NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY object_lookup (object_type,object_id),
			KEY run_lookup (run_id),
			KEY content_hash (content_hash)
		) {$charset}"
		);

		dbDelta(
			"CREATE TABLE {$ops} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			object_type varchar(20) NOT NULL,
			object_id bigint(20) unsigned NOT NULL,
			mode varchar(20) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'started',
			before_hash char(64) NOT NULL,
			after_hash char(64) NULL,
			revision_id bigint(20) unsigned NOT NULL DEFAULT 0,
			backup_manifest longtext NULL,
			actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
			expires_at datetime NULL,
			error_code varchar(80) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY object_lookup (object_type,object_id),
			KEY status_expiry (status,expires_at)
		) {$charset}"
		);
	}
}
