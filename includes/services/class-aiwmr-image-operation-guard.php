<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Short-lived clean locks, in-flight operation detection, and partial rollback recording.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages per-object clean locks and in-flight operation detection.
 */
final class ImageOperationGuard {

	/**
	 * Repository dependency.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Backup service dependency.
	 *
	 * @var BackupService
	 */
	private $backup;

	/**
	 * Wire dependencies.
	 *
	 * @param Repository    $repository Repository.
	 * @param BackupService $backup Backup service.
	 */
	public function __construct( $repository, $backup ) {
		$this->repository = $repository;
		$this->backup     = $backup;
	}

	/**
	 * Find a non-expired in-flight operation for the same attachment and input files.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $before_hash Combined hash of the current input files.
	 * @return array|null
	 */
	public function find_in_flight( $attachment_id, $before_hash ) {
		global $wpdb;
		$table = $wpdb->prefix . 'aiwmr_operations';
		$sql   = $wpdb->prepare(
			"SELECT id, object_type, object_id, mode, status, before_hash, after_hash, revision_id, backup_manifest, actor_id, expires_at, error_code, created_at, updated_at FROM {$table} WHERE object_type = 'image' AND object_id = %d AND before_hash = %s AND status = 'started' AND ( expires_at IS NULL OR expires_at > %s ) ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the validated WordPress prefix and status is fixed.
			absint( $attachment_id ),
			$before_hash,
			current_time( 'mysql', true )
		);

		$row = $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SQL is prepared immediately above; idempotency must read fresh state.

		return $row ? $row : null;
	}

	/**
	 * Reuse an in-flight operation instead of creating a duplicate.
	 *
	 * @param array $operation Operation row.
	 * @return array
	 */
	public function in_flight_response( $operation ) {
		return array(
			'operation_id' => absint( $operation['id'] ),
			'in_flight'    => true,
			'status'       => sanitize_key( $operation['status'] ),
			'changed'      => true,
			'kind'         => 'image-set',
		);
	}

	/**
	 * Take a short-lived per-object clean lock.
	 *
	 * @param string $key Option name.
	 * @param int    $ttl Lock lifetime in seconds.
	 * @return string|false Owner token, or false when a live owner holds it.
	 */
	public function acquire_clean_lock( $key, $ttl = LockService::TTL ) {
		return LockService::acquire( $key, $ttl );
	}

	/**
	 * Release a lock only when this operation still owns it.
	 *
	 * @param string $key Option name.
	 * @param string $token Owner token returned by acquire_clean_lock().
	 * @return bool
	 */
	public function release_clean_lock( $key, $token ) {
		return LockService::release( $key, $token );
	}

	/**
	 * Restore every backup after a partial write failure.
	 *
	 * @param int   $operation_id Operation ID.
	 * @param array $manifest Backup manifest.
	 * @return array{failed:string[],restored:string[],state_persisted:bool}
	 */
	public function fail_and_restore( $operation_id, $manifest ) {
		$failed_names   = array();
		$restored_names = array();
		foreach ( $manifest as $index => $entry ) {
			$result   = $this->backup->restore_file( $entry );
			$verified = ! is_wp_error( $result ) && ! empty( $entry['source'] ) && is_file( $entry['source'] ) && ! empty( $entry['hash'] ) && hash_file( 'sha256', $entry['source'] ) === $entry['hash'];
			if ( ! $verified ) {
				$failed_names[] = $entry['name'];
				continue;
			}
			$restored_names[]                          = $entry['name'];
			$manifest[ $index ]['restored_on_failure'] = true;
		}
		$state_persisted = $this->repository->update_operation(
			$operation_id,
			array(
				'status'          => 'failed',
				'error_code'      => empty( $failed_names ) ? 'restore_after_failure' : 'restore_incomplete',
				'backup_manifest' => $manifest,
			)
		);
		return array(
			'failed'          => $failed_names,
			'restored'        => $restored_names,
			'state_persisted' => $state_persisted,
		);
	}

	/**
	 * Record a partially completed rollback on the operation and report it truthfully.
	 *
	 * @param int      $operation_id Operation ID.
	 * @param array    $manifest Backup manifest.
	 * @param string[] $restored_names Names restored before the failure.
	 * @param int[]    $restored_indexes Manifest indexes restored before the failure.
	 * @param int      $failed_index Manifest index that failed.
	 * @param array    $failed_entry Failed manifest entry.
	 * @param WP_Error $error Restore error.
	 * @return WP_Error
	 */
	public function record_partial_rollback( $operation_id, $manifest, $restored_names, $restored_indexes, $failed_index, $failed_entry, $error ) {
		foreach ( $manifest as $index => $entry ) {
			$manifest[ $index ]['rollback_restored'] = in_array( $index, $restored_indexes, true );
		}
		$state_persisted = $this->repository->update_operation(
			$operation_id,
			array(
				'status'          => 'failed',
				'error_code'      => 'rollback_partial',
				'backup_manifest' => $manifest,
			)
		);

		return new \WP_Error(
			'aiwmr_rollback_partial',
			sprintf( /* translators: 1: restored count, 2: total count, 3: failed file name, 4: error message. */ __( 'Restored %1$d of %2$d files; %3$s failed: %4$s.', 'wta-ai-watermark-remover' ), count( $restored_names ), count( $manifest ), $failed_entry['name'], $error->get_error_message() ),
			array(
				'status'          => 500,
				'operation_id'    => absint( $operation_id ),
				'state_persisted' => $state_persisted,
			)
		);
	}
}
