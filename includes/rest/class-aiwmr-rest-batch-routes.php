<?php
/**
 * Manual Free batch REST callbacks and ownership checks.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps batch route behavior separate from object scan/clean endpoints.
 */
trait RestBatchRoutes {
	/** Validate a Free batch kind.
	 *
	 * @param string $kind Run kind.
	 * @return true|WP_Error
	 */
	public function validate_free_kind( $kind ) {
		if ( BatchService::is_free_kind( sanitize_key( $kind ) ) ) {
			return true;
		}
		return new \WP_Error( 'aiwmr_invalid_batch', __( 'Choose posts or images for a batch scan.', 'wta-ai-watermark-remover' ), array( 'status' => 400 ) );
	}

	/** Validate that a run belongs to Free.
	 *
	 * @param int $run_id Run ID.
	 * @return true|WP_Error
	 */
	public function validate_free_run( $run_id ) {
		$run = $this->repository->get_run( $run_id );
		if ( ! $run || BatchService::is_free_kind( $run['kind'] ) ) {
			return true;
		}
		return new \WP_Error( 'aiwmr_invalid_run_kind', __( 'This run does not belong to the Free plugin.', 'wta-ai-watermark-remover' ), array( 'status' => 400 ) );
	}

	/** Start a manual run.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function batch_start( WP_REST_Request $request ) {
		$valid = $this->validate_free_kind( $request['kind'] );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		return rest_ensure_response( $this->batch->start( $request['kind'], get_current_user_id() ) );
	}

	/** Return current operator's recent runs.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function batch_recent() {
		$runs = $this->repository->recent_runs_for_actor( get_current_user_id(), 20 );
		if ( is_wp_error( $runs ) ) {
			return $runs;
		}
		$runs = array_filter(
			(array) $runs,
			static function ( $run ) {
				return is_array( $run ) && BatchService::is_free_kind( $run['kind'] ?? '' );
			}
		);
		return rest_ensure_response( array_values( array_map( array( $this->response, 'run' ), $runs ) ) );
	}

	/** Process one owned batch page.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function batch_step( WP_REST_Request $request ) {
		return rest_ensure_response( $this->batch->step( $request['run_id'], $request['limit'], get_current_user_id() ) );
	}

	/** Return one owned run status.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function batch_status( WP_REST_Request $request ) {
		return rest_ensure_response( $this->batch->status( $request['run_id'], get_current_user_id() ) );
	}

	/** Return a run's progress, its object total and the objects that need review.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function batch_report( WP_REST_Request $request ) {
		$status = $this->batch->status( $request['run_id'], get_current_user_id() );
		if ( is_wp_error( $status ) ) {
			return $status;
		}
		$rows = $this->repository->run_findings( $status['run_id'], 200 );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		// shortcut: only the 100 newest cleans are matched, so an older one shows its scan status; query per object if that limit is felt.
		$operations = $this->repository->recent_operations( 100 );
		if ( is_wp_error( $operations ) ) {
			return $operations;
		}
		$cleans = array();
		foreach ( $operations as $operation ) {
			$key = sanitize_key( $operation['object_type'] ?? '' ) . ':' . absint( $operation['object_id'] ?? 0 );
			// Newest first: keep the latest clean of each object.
			$cleans += array( $key => $operation );
		}
		$items = array();
		foreach ( $rows as $row ) {
			$type = sanitize_key( $row['object_type'] ?? '' );
			$id   = absint( $row['object_id'] ?? 0 );
			$key  = $type . ':' . $id;
			// Only a clean made after this scan answers its findings.
			$cleaned = isset( $cleans[ $key ] ) && (string) $cleans[ $key ]['created_at'] >= (string) ( $row['created_at'] ?? '' );
			// A retried object can be stored twice; the latest status wins.
			$items[ $key ] = array(
				'type'         => $type,
				'id'           => $id,
				'title'        => ObjectLookup::title( $id ),
				'status'       => $cleaned ? 'cleaned' : sanitize_key( $row['status'] ?? '' ),
				'operation_id' => $cleaned ? absint( $cleans[ $key ]['id'] ) : 0,
			);
		}
		return rest_ensure_response(
			$status + array(
				'total' => $this->batch->total( $status['kind'] ),
				'items' => array_values( $items ),
			)
		);
	}

	/** Require the current operator to own a manual Free run.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function batch_run_permission( WP_REST_Request $request ) {
		$administrator = Validator::administrator();
		if ( is_wp_error( $administrator ) ) {
			return $administrator;
		}
		$actor  = absint( get_current_user_id() );
		$run_id = absint( $this->request_param( $request, 'run_id' ) );
		if ( ! $actor || ! $run_id ) {
			return new \WP_Error( 'aiwmr_run_forbidden', __( 'A signed-in operator is required for batch run access.', 'wta-ai-watermark-remover' ), array( 'status' => 403 ) );
		}
		$run = $this->repository->get_run( $run_id );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		if ( ! $run ) {
			return true;
		}
		if ( ! BatchService::is_free_kind( $run['kind'] ?? '' ) ) {
			return new \WP_Error( 'aiwmr_invalid_run_kind', __( 'This run does not belong to the Free plugin.', 'wta-ai-watermark-remover' ), array( 'status' => 400 ) );
		}
		if ( ! array_key_exists( 'created_by', $run ) || absint( $run['created_by'] ) !== $actor ) {
			return new \WP_Error( 'aiwmr_run_forbidden', __( 'This batch run belongs to another operator.', 'wta-ai-watermark-remover' ), array( 'status' => 403 ) );
		}
		return true;
	}
}
