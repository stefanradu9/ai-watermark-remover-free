<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Recovery, idempotency, and revision helpers for the text service.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait TextServiceSupport {

	/**
	 * Revert a content change when its success state cannot be persisted.
	 *
	 * @param int    $operation_id Operation ID.
	 * @param int    $post_id Post ID.
	 * @param int    $revision_id Revision ID.
	 * @param string $before_hash Original content hash.
	 * @param string $after_hash Cleaned content hash.
	 * @return WP_Error
	 */
	private function recover_after_completion_failure( $operation_id, $post_id, $revision_id, $before_hash, $after_hash ) {
		$post = get_post( absint( $post_id ) );
		if ( ! $post || ! hash_equals( (string) $after_hash, hash( 'sha256', (string) $post->post_content ) ) ) {
			$state = $this->repository->update_operation(
				$operation_id,
				array(
					'status'     => 'failed',
					'error_code' => 'completion_recovery_conflict',
				)
			);
			return new \WP_Error(
				'aiwmr_completion_recovery_conflict',
				__( 'The clean result could not be finalized and the post changed before recovery; it was left untouched.', 'wta-ai-watermark-remover' ),
				array(
					'status'          => 409,
					'operation_id'    => absint( $operation_id ),
					'reverted'        => false,
					'state_persisted' => $state,
				)
			);
		}
		$revision = function_exists( 'wp_get_post_revision' ) ? wp_get_post_revision( absint( $revision_id ) ) : false;
		$restored = $revision ? $this->restore_content_from_revision( $post, $revision ) : false;
		$post     = get_post( absint( $post_id ) );
		$verified = ! is_wp_error( $restored ) && $restored && $post && hash_equals( (string) $before_hash, hash( 'sha256', (string) $post->post_content ) );
		$state    = $this->repository->update_operation(
			$operation_id,
			array(
				'status'     => 'failed',
				'error_code' => $verified ? 'completion_write_failed_reverted' : 'completion_write_failed_restore_failed',
			)
		);

		if ( $verified ) {
			$code    = $state ? 'aiwmr_completion_failed_reverted' : 'aiwmr_completion_recovery_unrecorded';
			$message = $state ? __( 'The clean result could not be finalized, so the original post was restored.', 'wta-ai-watermark-remover' ) : __( 'The clean result could not be finalized. The original post was restored, but the recovery state could not be recorded.', 'wta-ai-watermark-remover' );
		} else {
			$code    = $state ? 'aiwmr_completion_recovery_failed' : 'aiwmr_completion_recovery_unrecorded';
			$message = $state ? __( 'The clean result could not be finalized or automatically reverted; use the operation revision to recover it.', 'wta-ai-watermark-remover' ) : __( 'The clean result could not be finalized and its recovery state could not be recorded; use the operation revision to recover it.', 'wta-ai-watermark-remover' );
		}

		return new \WP_Error(
			$code,
			$message,
			array(
				'status'          => 500,
				'operation_id'    => absint( $operation_id ),
				'reverted'        => $verified,
				'state_persisted' => $state,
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
	 * Revert a clean whose result row could not be persisted.
	 *
	 * @param int      $operation_id Operation ID.
	 * @param int      $post_id Post ID.
	 * @param int      $revision_id Revision ID.
	 * @param string   $before_hash Original hash.
	 * @param string   $after_hash Cleaned hash.
	 * @param WP_Error $error Persistence error.
	 * @return WP_Error
	 */
	private function recover_after_result_failure( $operation_id, $post_id, $revision_id, $before_hash, $after_hash, $error ) {
		$recovered = $this->recover_after_completion_failure( $operation_id, $post_id, $revision_id, $before_hash, $after_hash );
		if ( ! is_wp_error( $recovered ) || 'aiwmr_completion_recovery_conflict' === $recovered->get_error_code() ) {
			return $error;
		}
		$data = $recovered->get_error_data();
		$data = is_array( $data ) ? $data : array();
		if ( empty( $data['reverted'] ) ) {
			return new \WP_Error(
				'aiwmr_result_save_failed_unreverted',
				__( 'The clean result could not be recorded and the original post could not be verified as restored.', 'wta-ai-watermark-remover' ),
				array(
					'status'          => 500,
					'operation_id'    => absint( $operation_id ),
					'reverted'        => false,
					'state_persisted' => $data['state_persisted'] ?? false,
				)
			);
		}
		return new \WP_Error(
			'aiwmr_result_save_failed_reverted',
			__( 'The clean result could not be recorded, so the original post was restored.', 'wta-ai-watermark-remover' ),
			array(
				'status'          => 500,
				'operation_id'    => absint( $operation_id ),
				'reverted'        => true,
				'state_persisted' => $data['state_persisted'] ?? false,
			)
		);
	}

	/**
	 * Restore only the content owned by this operation.
	 *
	 * WordPress' blanket revision restore also restores title and excerpt. Those
	 * fields may have been edited after the clean, so keep the rollback boundary
	 * limited to post_content and the Elementor text, and verify the resulting value at the caller.
	 *
	 * @param WP_Post $post     Current post.
	 * @param WP_Post $revision Revision anchor.
	 * @return int|false|WP_Error
	 */
	private function restore_content_from_revision( $post, $revision ) {
		if ( ! is_object( $post ) || ! is_object( $revision ) || absint( $post->ID ) !== absint( $revision->post_parent ) ) {
			return false;
		}
		if ( ! $this->elementor->restore( absint( $post->ID ), absint( $revision->ID ) ) ) {
			return false;
		}
		return wp_update_post(
			wp_slash(
				array(
					'ID'           => absint( $post->ID ),
					'post_content' => (string) $revision->post_content,
				)
			),
			true
		);
	}

	/**
	 * Return the scanner for batch workers.
	 *
	 * @return TextScanner
	 */
	public function scanner() {
		return $this->scanner;
	}

	/**
	 * Return the injected cleaner for trusted PRO composition.
	 *
	 * @return TextCleaner
	 */
	public function cleaner() {
		return $this->cleaner;
	}

	/**
	 * Find a non-expired in-flight operation for the same object and input content.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id Object ID.
	 * @param string $before_hash Hash of the input content being cleaned.
	 * @return array|null
	 */
	private function find_in_flight_operation( $object_type, $object_id, $before_hash ) {
		global $wpdb;
		$table = $wpdb->prefix . 'aiwmr_operations';
		$sql   = $wpdb->prepare(
			"SELECT id, object_type, object_id, mode, status, before_hash, after_hash, revision_id, backup_manifest, actor_id, expires_at, error_code, created_at, updated_at FROM {$table} WHERE object_type = %s AND object_id = %d AND before_hash = %s AND status = 'started' AND ( expires_at IS NULL OR expires_at > %s ) ORDER BY id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is built from the validated WordPress prefix and status is fixed.
			sanitize_key( $object_type ),
			absint( $object_id ),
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
	 * @param array $cleaned Cleaner result.
	 * @return array
	 */
	private function in_flight_response( $operation, $cleaned ) {
		return array(
			'operation_id' => absint( $operation['id'] ),
			'revision_id'  => absint( $operation['revision_id'] ),
			'before_hash'  => $cleaned['before_hash'],
			'after_hash'   => (string) $operation['after_hash'],
			'changed'      => true,
			'in_flight'    => true,
			'status'       => sanitize_key( $operation['status'] ),
			'report'       => $cleaned['report'],
		);
	}

	/**
	 * Take a short-lived per-object clean lock.
	 *
	 * @param string $key Option name.
	 * @return string|false Owner token, or false when a live owner holds it.
	 */
	private function acquire_clean_lock( $key ) {
		return LockService::acquire( $key );
	}

	/**
	 * Create a revision anchor even when WP would deduplicate it.
	 *
	 * @param WP_Post $post Parent post.
	 * @return int
	 */
	private function force_revision( $post ) {
		$revision_id = wp_insert_post(
			array(
				'post_type'      => 'revision',
				'post_parent'    => $post->ID,
				'post_status'    => 'inherit',
				'post_author'    => get_current_user_id(),
				'post_content'   => wp_slash( $post->post_content ),
				'post_title'     => wp_slash( $post->post_title ),
				'post_excerpt'   => wp_slash( $post->post_excerpt ),
				'post_date'      => current_time( 'mysql' ),
				'post_date_gmt'  => current_time( 'mysql', true ),
				'ping_status'    => $post->ping_status,
				'comment_status' => $post->comment_status,
			),
			true
		);

		return is_wp_error( $revision_id ) ? 0 : absint( $revision_id );
	}
}
