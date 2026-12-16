<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Per-object persistence and attempt accounting for batch steps.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Helpers used by BatchService::step(): compare-and-swap progress saves and
 * per-object attempt counters, so a stuck object cannot stall a run forever.
 */
trait BatchStepSupport {

	/**
	 * Record that an inspection of this object is starting and return prior attempts.
	 *
	 * @param int $run_id Run ID.
	 * @param int $id     Object ID.
	 * @return int Attempts already made on this object before this one.
	 */
	private function begin_object_attempt( $run_id, $id ) {
		$key   = self::ATTEMPT_OPTION_PREFIX . absint( $run_id );
		$state = get_option( $key, array() );
		$prior = is_array( $state ) && absint( $state['object_id'] ?? 0 ) === absint( $id ) ? absint( $state['attempts'] ?? 0 ) : 0;
		update_option(
			$key,
			array(
				'object_id' => absint( $id ),
				'attempts'  => $prior + 1,
			),
			false
		);
		return $prior;
	}

	/**
	 * Forget the attempt counter once the current object reached a terminal result.
	 *
	 * @param int $run_id Run ID.
	 * @return void
	 */
	private function clear_object_attempt( $run_id ) {
		delete_option( self::ATTEMPT_OPTION_PREFIX . absint( $run_id ) );
	}

	/**
	 * Persist progress with a compare-and-swap against the caller's expected state.
	 *
	 * @param int   $run_id   Run ID.
	 * @param array $expected Expected state; advanced to the saved values on success.
	 * @param array $progress Progress columns to write.
	 * @return true|WP_Error
	 */
	private function save_progress( $run_id, &$expected, $progress ) {
		$saved = method_exists( $this->repository, 'update_run_if' )
			? $this->repository->update_run_if( $run_id, $progress, $expected )
			: $this->repository->update_run( $run_id, $progress );
		if ( is_wp_error( $saved ) ) {
			return new \WP_Error(
				'aiwmr_run_persist_failed',
				__( 'The batch progress could not be saved; retry this step.', 'wta-ai-watermark-remover' ),
				array(
					'status'    => 500,
					'retryable' => true,
				)
			);
		}
		if ( ! $saved ) {
			return $this->state_conflict_error();
		}
		$expected = array_merge( (array) $expected, $progress );
		return true;
	}

	/**
	 * Lease expiry timestamp for a saved object.
	 *
	 * @return string
	 */
	private function lease_until() {
		return gmdate( 'Y-m-d H:i:s', time() + self::LEASE_SECONDS );
	}
}
