<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Recovery and persistence helpers for the image service.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ImageServiceRecoverySupport {

	/**
	 * Restore the manifest after a write or revalidation failure.
	 *
	 * @param int    $operation_id Operation ID.
	 * @param array  $manifest Backup manifest.
	 * @param string $code Error code.
	 * @param string $message Error message.
	 * @param int    $status HTTP status.
	 * @return WP_Error
	 */
	private function recover_after_write_failure( $operation_id, $manifest, $code, $message, $status ) {
		if ( ! $this->manifest_is_plugin_state( $manifest ) ) {
			$state = $this->repository->update_operation(
				$operation_id,
				array(
					'status'     => 'failed',
					'error_code' => 'recovery_conflict',
				)
			);
			return new \WP_Error(
				'aiwmr_recovery_conflict',
				__( 'The clean operation could not be finalized and a file changed before recovery; the files were left untouched.', 'wta-ai-watermark-remover' ),
				array(
					'status'          => 409,
					'operation_id'    => absint( $operation_id ),
					'reverted'        => false,
					'state_persisted' => $state,
				)
			);
		}
		$recovery = $this->guard->fail_and_restore( $operation_id, $manifest );
		if ( ! empty( $recovery['failed'] ) ) {
			return new \WP_Error(
				'aiwmr_restore_incomplete',
				sprintf( /* translators: %s: comma-separated file names. */ __( 'The clean operation failed and these backups could not be restored automatically: %s.', 'wta-ai-watermark-remover' ), implode( ', ', $recovery['failed'] ) ),
				array(
					'status'          => 500,
					'operation_id'    => $operation_id,
					'state_persisted' => $recovery['state_persisted'],
				)
			);
		}
		if ( ! $recovery['state_persisted'] ) {
			return new \WP_Error(
				'aiwmr_recovery_state_failed',
				__( 'The clean operation failed and the original files were restored, but the recovery state could not be recorded.', 'wta-ai-watermark-remover' ),
				array(
					'status'       => 500,
					'operation_id' => $operation_id,
				)
			);
		}
		return new \WP_Error(
			$code,
			$message,
			array(
				'status'       => $status,
				'operation_id' => $operation_id,
				'reverted'     => true,
			)
		);
	}

	/**
	 * Persist one report and fail closed when its row cannot be written.
	 *
	 * @param int    $run_id Run ID.
	 * @param string $type Object type.
	 * @param int    $object_id Object ID.
	 * @param string $hash Result hash.
	 * @param array  $report Report data.
	 * @param string $status Result status.
	 * @return true|WP_Error
	 */
	private function persist_result( $run_id, $type, $object_id, $hash, $report, $status ) {
		$result_id = $this->repository->save_result( $run_id, $type, $object_id, $hash, $report, $status );
		if ( is_wp_error( $result_id ) ) {
			return $result_id;
		}
		return absint( $result_id ) > 0 ? true : new \WP_Error( 'aiwmr_result_save_failed', __( 'The scan result could not be recorded.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
	}

	/**
	 * Ensure recovery can only replace plugin-produced bytes.
	 *
	 * @param array $manifest Backup manifest.
	 * @return bool
	 */
	private function manifest_is_plugin_state( $manifest ) {
		if ( ! is_array( $manifest ) || empty( $manifest ) ) {
			return false;
		}
		$uploads = wp_upload_dir();
		$base    = ! empty( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
		if ( ! $base ) {
			return false;
		}
		foreach ( $manifest as $entry ) {
			$source = $entry['source'] ?? '';
			$real   = is_string( $source ) ? realpath( $source ) : false;
			$before = (string) ( $entry['hash'] ?? '' );
			$after  = (string) ( $entry['after_hash'] ?? '' );
			if ( ! $real || is_link( $source ) || ! is_file( $real ) || 0 !== strpos( $real, trailingslashit( $base ) ) || ! preg_match( '/^[a-f0-9]{64}$/', $before ) || ! preg_match( '/^[a-f0-9]{64}$/', $after ) ) {
				return false;
			}
			$current = hash_file( 'sha256', $real );
			if ( false === $current || ( ! hash_equals( $before, $current ) && ! hash_equals( $after, $current ) ) ) {
				return false;
			}
		}
		return true;
	}
}
