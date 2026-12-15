<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Activation and deactivation lifecycle.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles plugin lifecycle transitions.
 */
final class Activator {
	/**
	 * Current plugin-owned schema version; bump when Repository::install() changes.
	 *
	 * @var int
	 */
	const SCHEMA_VERSION = 1;

	/**
	 * Install or upgrade the schema on activation.
	 *
	 * @return void
	 */
	public static function activate() {
		self::upgrade();
	}

	/**
	 * Run the schema install when the stored version is behind (cheap check on admin requests).
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( (int) get_option( 'aiwmr_schema_version', 0 ) < self::SCHEMA_VERSION ) {
			self::upgrade();
		}
	}

	/**
	 * Install the schema and record its version without autoloading the option.
	 *
	 * @return void
	 */
	private static function upgrade() {
		Repository::install();
		update_option( 'aiwmr_schema_version', self::SCHEMA_VERSION, false );
	}

	/**
	 * Stop only plugin-owned scheduled work.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( Cron::DAILY_HOOK );
		wp_clear_scheduled_hook( Cron::CONTINUATION_HOOK );
	}
}
