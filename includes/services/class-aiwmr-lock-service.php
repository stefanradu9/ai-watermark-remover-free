<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Atomic short-lived option locks for destructive object operations.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Coordinates object locks without a stale-delete race.
 */
final class LockService {
	/**
	 * Lock lifetime in seconds.
	 *
	 * @var int
	 */
	const TTL = 120;

	/**
	 * Acquire a lock, reclaiming an expired value in one conditional update.
	 *
	 * @param string $key Option name.
	 * @param int    $ttl Lock lifetime in seconds; long operations pass a larger value.
	 * @return string|false Owner token, or false when a live owner holds it.
	 */
	public static function acquire( $key, $ttl = self::TTL ) {
		if ( ! is_string( $key ) || '' === $key ) {
			return false;
		}

		$now     = time();
		$expires = $now + max( 1, absint( $ttl ) );
		$token   = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : hash( 'sha256', uniqid( 'aiwmr-lock-', true ) );
		$value   = $expires . '|' . $token;
		if ( add_option( $key, $value, '', false ) ) {
			return $token;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic conditional reclaim against the WordPress options table; values are prepared and the table is supplied by core.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) < %d",
				$value,
				$key,
				$now
			)
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table is supplied by core and all values are prepared.

		if ( 1 === $updated ) {
			wp_cache_delete( $key, 'options' );
			return $token;
		}

		return false;
	}

	/**
	 * Release a lock owned by the current operation.
	 *
	 * @param string $key Option name.
	 * @param string $token Owner token returned by acquire().
	 * @return bool Whether the lock row owned by this operation was deleted.
	 */
	public static function release( $key, $token ) {
		if ( ! is_string( $key ) || '' === $key || ! is_string( $token ) || '' === $token ) {
			return false;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Owner-bound deletion is atomic; values are prepared and the table is supplied by core.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name = %s AND SUBSTRING_INDEX(option_value, '|', -1) = %s",
				$key,
				$token
			)
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table is supplied by core and all values are prepared.

		if ( 1 === $deleted ) {
			wp_cache_delete( $key, 'options' );
		}

		return 1 === $deleted;
	}
}
