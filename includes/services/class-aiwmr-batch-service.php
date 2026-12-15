<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Manual, resumable batch scans for Free.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-aiwmr-batch-step-support.php';

/**
 * Runs bounded, resumable batch scans.
 */
final class BatchService {
	use BatchStepSupport;

	const FREE_KINDS = array( 'posts', 'images' );

	/** Seconds one step may spend on objects before it saves progress and returns. */
	const STEP_TIME_BUDGET = 10;

	/** Inspection attempts per object (including fatal-interrupted ones) before it is recorded as an error and skipped. */
	const MAX_OBJECT_ATTEMPTS = 3;

	/** Lease length renewed with each saved object. */
	const LEASE_SECONDS = 300;

	/** Option prefix holding the attempt counter for a run's current object. */
	const ATTEMPT_OPTION_PREFIX = 'aiwmr_batch_attempt_';

	/**
	 * Repository dependency.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Text service dependency.
	 *
	 * @var TextService
	 */
	private $text;

	/**
	 * Image service dependency.
	 *
	 * @var ImageService
	 */
	private $image;

	/**
	 * Wire dependencies.
	 *
	 * @param Repository   $repository Repository.
	 * @param TextService  $text Text service.
	 * @param ImageService $image Image service.
	 */
	public function __construct( $repository, $text, $image ) {
		$this->repository = $repository;
		$this->text       = $text;
		$this->image      = $image;
	}

	/**
	 * Start a manual batch run.
	 *
	 * @param string $kind posts or images.
	 * @param int    $actor_id User ID.
	 * @return array|WP_Error
	 */
	public function start( $kind, $actor_id ) {
		$kind = sanitize_key( $kind );
		if ( ! self::is_free_kind( $kind ) ) {
			return new \WP_Error( 'aiwmr_invalid_batch', __( 'Choose posts or images for a batch scan.', 'ai-watermark-remover' ), array( 'status' => 400 ) );
		}
		$run_id = $this->repository->create_run( $kind, $actor_id );
		if ( is_wp_error( $run_id ) || 0 === absint( $run_id ) ) {
			return is_wp_error( $run_id ) ? $run_id : new \WP_Error( 'aiwmr_run_create_failed', __( 'The batch run could not be recorded.', 'ai-watermark-remover' ), array( 'status' => 500 ) );
		}
		return $this->status( $run_id, absint( $actor_id ) );
	}

	/**
	 * Process a bounded page of a run.
	 *
	 * @param int $run_id   Run ID.
	 * @param int $limit    Page size.
	 * @param int $actor_id Current actor; zero is reserved for trusted internal callers.
	 * @return array|WP_Error
	 */
	public function step( $run_id, $limit = 10, $actor_id = 0 ) {
		$actor_id = absint( $actor_id );
		$run      = $this->run_for_actor( $run_id, $actor_id );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		if ( ! self::is_free_kind( $run['kind'] ) ) {
			return new \WP_Error( 'aiwmr_invalid_run_kind', __( 'This run does not belong to the Free plugin.', 'ai-watermark-remover' ), array( 'status' => 403 ) );
		}
		if ( 'complete' === $run['status'] ) {
			return $this->status( $run_id, $actor_id );
		}
		if ( ! $this->repository->claim_run( $run_id, $actor_id ) ) {
			return new \WP_Error( 'aiwmr_run_locked', __( 'The batch run is locked by another worker.', 'ai-watermark-remover' ), array( 'status' => 409 ) );
		}
		$expected = array(
			'id'        => absint( $run_id ),
			'cursor_id' => absint( $run['cursor_id'] ),
			'status'    => 'running',
		);
		$limit    = max( 1, min( 25, absint( $limit ) ) );
		$ids      = $this->next_ids( $run['kind'], absint( $run['cursor_id'] ), $limit );
		if ( is_wp_error( $ids ) ) {
			return $this->release_retryable( $run_id, $expected, $this->progress( $run ), $ids );
		}
		$started   = microtime( true );
		$budget    = max( 0.0, (float) apply_filters( 'aiwmr_batch_step_time_budget', self::STEP_TIME_BUDGET ) );
		$processed = absint( $run['processed'] );
		$findings  = absint( $run['findings'] );
		$errors    = absint( $run['errors'] );
		$cursor    = absint( $run['cursor_id'] );
		foreach ( $ids as $id ) {
			// Recorded before inspection, so a fatal error mid-object still counts as an attempt.
			$prior  = $this->begin_object_attempt( $run_id, $id );
			$result = $prior >= self::MAX_OBJECT_ATTEMPTS
				? new \WP_Error( 'aiwmr_object_attempts_exhausted', __( 'This object failed repeatedly and was recorded as an error.', 'ai-watermark-remover' ), array( 'status' => 500 ) )
				: ( 'posts' === $run['kind'] ? $this->text->inspect( $id, $run_id ) : $this->image->inspect( $id, $run_id ) );
			if ( is_wp_error( $result ) ) {
				$exhausted = $prior + 1 >= self::MAX_OBJECT_ATTEMPTS;
				if ( ! $exhausted && ! $this->is_permanent_object_error( $result ) ) {
					return $this->release_retryable(
						$run_id,
						$expected,
						$this->progress( $run, $cursor, $processed, $findings, $errors ),
						$result
					);
				}
				$stored = $this->persist_object_error( $run_id, $run['kind'], $id, $result );
				if ( is_wp_error( $stored ) ) {
					return $this->release_retryable(
						$run_id,
						$expected,
						$this->progress( $run, $cursor, $processed, $findings, $errors ),
						$stored
					);
				}
				++$errors;
			} else {
				if ( 'images' === $run['kind'] && isset( $result['status'] ) && 'supported' !== $result['status'] ) {
					// A partial image set was processed, but at least one registered file was not safely inspected.
					++$errors;
				}
				$findings += absint( $result['finding_count'] ?? 0 );
			}
			$this->clear_object_attempt( $run_id );
			$cursor = absint( $id );
			++$processed;

			// Save after every object: a later failure resumes after this one, and the lease is renewed.
			$saved = $this->save_progress(
				$run_id,
				$expected,
				$this->progress( $run, $cursor, $processed, $findings, $errors ) + array( 'locked_until' => $this->lease_until() )
			);
			if ( true !== $saved ) {
				return $saved;
			}
			if ( microtime( true ) - $started >= $budget ) {
				break;
			}
		}

		$progress                 = $this->progress( $run, $cursor, $processed, $findings, $errors );
		$progress['status']       = empty( $ids ) ? 'complete' : 'running';
		$progress['locked_until'] = null;
		$saved                    = $this->save_progress( $run_id, $expected, $progress );
		if ( true !== $saved ) {
			return $saved;
		}
		return $this->status( $run_id, $actor_id );
	}

	/**
	 * Build a safe progress update from the current counters.
	 *
	 * @param array $run       Run snapshot.
	 * @param int   $cursor    Cursor ID.
	 * @param int   $processed Processed count.
	 * @param int   $findings  Finding count.
	 * @param int   $errors    Error count.
	 * @return array
	 */
	private function progress( $run, $cursor = null, $processed = null, $findings = null, $errors = null ) {
		return array(
			'cursor_id' => null === $cursor ? absint( $run['cursor_id'] ) : absint( $cursor ),
			'processed' => null === $processed ? absint( $run['processed'] ) : absint( $processed ),
			'findings'  => null === $findings ? absint( $run['findings'] ) : absint( $findings ),
			'errors'    => null === $errors ? absint( $run['errors'] ) : absint( $errors ),
		);
	}

	/**
	 * Release a run lease and preserve any progress completed before an error.
	 *
	 * @param int      $run_id   Run ID.
	 * @param array    $expected Expected current state.
	 * @param array    $progress Progress to persist.
	 * @param WP_Error $error    Original retryable error.
	 * @return WP_Error
	 */
	private function release_retryable( $run_id, $expected, $progress, $error ) {
		$released = method_exists( $this->repository, 'unlock_run' )
			? $this->repository->unlock_run( $run_id, $expected, $progress )
			: $this->repository->update_run(
				$run_id,
				array_merge(
					$progress,
					array(
						'status'       => 'queued',
						'locked_until' => null,
					)
				)
			);
		if ( ! $released ) {
			return $this->state_conflict_error();
		}

		return $this->retryable_error( $error );
	}

	/**
	 * Return a retryable conflict when another worker changed the run state.
	 *
	 * @return WP_Error
	 */
	private function state_conflict_error() {
		return new \WP_Error(
			'aiwmr_run_state_conflict',
			__( 'The batch run changed in another worker; retry this step.', 'ai-watermark-remover' ),
			array(
				'status'    => 409,
				'retryable' => true,
			)
		);
	}

	/**
	 * Return the current run status.
	 *
	 * @param int $run_id   Run ID.
	 * @param int $actor_id Current actor; zero is reserved for trusted internal callers.
	 * @return array
	 */
	public function status( $run_id, $actor_id = 0 ) {
		$run = $this->run_for_actor( $run_id, absint( $actor_id ) );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		return array(
			'run_id'    => absint( $run['id'] ),
			'kind'      => sanitize_key( $run['kind'] ),
			'status'    => sanitize_key( $run['status'] ),
			'processed' => absint( $run['processed'] ),
			'findings'  => absint( $run['findings'] ),
			'errors'    => absint( $run['errors'] ),
			'cursor_id' => absint( $run['cursor_id'] ),
		);
	}

	/**
	 * Resolve a run and enforce its creator boundary.
	 *
	 * A zero actor is intentionally accepted only for trusted internal callers
	 * such as future site-owned maintenance work. REST always supplies a real
	 * current user ID and therefore cannot use this bypass.
	 *
	 * @param int $run_id   Run ID.
	 * @param int $actor_id Current actor.
	 * @return array|WP_Error
	 */
	private function run_for_actor( $run_id, $actor_id ) {
		$run = $this->repository->get_run( $run_id );
		if ( is_wp_error( $run ) ) {
			return $run;
		}
		if ( ! is_array( $run ) ) {
			return new \WP_Error( 'aiwmr_run_missing', __( 'The batch run was not found.', 'ai-watermark-remover' ), array( 'status' => 404 ) );
		}
		if ( 0 < $actor_id && ( ! array_key_exists( 'created_by', $run ) || absint( $run['created_by'] ) !== $actor_id ) ) {
			return new \WP_Error( 'aiwmr_run_forbidden', __( 'This batch run belongs to another operator.', 'ai-watermark-remover' ), array( 'status' => 403 ) );
		}
		return $run;
	}

	/**
	 * Determine whether an inspection failure is a permanent object problem.
	 *
	 * @param WP_Error $error Inspection failure.
	 * @return bool
	 */
	private function is_permanent_object_error( $error ) {
		return in_array(
			$error->get_error_code(),
			array(
				'aiwmr_invalid_object',
				'aiwmr_not_found',
				'aiwmr_type_mismatch',
				'aiwmr_unsupported_status',
				'aiwmr_unsupported_object',
				'aiwmr_attachment_file',
				'aiwmr_no_supported_files',
				'aiwmr_image_file_too_large',
				'aiwmr_image_set_too_large',
				'aiwmr_image_memory_limit',
			),
			true
		);
	}

	/**
	 * Persist a safe error result for an object that cannot be inspected.
	 *
	 * @param int      $run_id Run ID.
	 * @param string   $kind Run kind.
	 * @param int      $id Object ID.
	 * @param WP_Error $error Inspection failure.
	 * @return true|WP_Error
	 */
	private function persist_object_error( $run_id, $kind, $id, $error ) {
		if ( ! method_exists( $this->repository, 'save_result' ) ) {
			return $this->retryable_error( new \WP_Error( 'aiwmr_batch_result_save_failed', __( 'The permanent object failure could not be recorded; retry this step.', 'ai-watermark-remover' ) ) );
		}
		$report = array(
			'kind'       => 'images' === $kind ? 'image' : 'text',
			'status'     => 'error',
			'error_code' => sanitize_key( $error->get_error_code() ),
			'message'    => sanitize_text_field( $error->get_error_message() ),
		);
		$data   = $error->get_error_data();
		if ( is_array( $data ) && ! empty( $data['issues'] ) && is_array( $data['issues'] ) ) {
			$report['issues'] = array();
			foreach ( $data['issues'] as $issue ) {
				if ( ! is_array( $issue ) ) {
					continue;
				}
				$report['issues'][] = array(
					'name'   => sanitize_text_field( $issue['name'] ?? '' ),
					'reason' => sanitize_key( $issue['reason'] ?? '' ),
				);
			}
		}
		$object_type = 'images' === $kind ? 'image' : $this->text_object_type( $id );
		$saved       = $this->repository->save_result( $run_id, $object_type, $id, str_repeat( '0', 64 ), $report, 'error' );
		if ( is_wp_error( $saved ) || absint( $saved ) <= 0 ) {
			return $this->retryable_error( new \WP_Error( 'aiwmr_batch_result_save_failed', __( 'The permanent object failure could not be recorded; retry this step.', 'ai-watermark-remover' ) ) );
		}
		return true;
	}

	/**
	 * Convert an inspection failure into a retryable service error.
	 *
	 * @param WP_Error $error Original failure.
	 * @return WP_Error
	 */
	private function retryable_error( $error ) {
		$data              = $error->get_error_data();
		$data              = is_array( $data ) ? $data : array();
		$data['status']    = isset( $data['status'] ) ? absint( $data['status'] ) : 500;
		$data['retryable'] = true;
		return new \WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
	}

	/**
	 * Resolve a supported post type for an error result without trusting input.
	 *
	 * @param int $id Object ID.
	 * @return string
	 */
	private function text_object_type( $id ) {
		$type = function_exists( 'get_post_type' ) ? sanitize_key( get_post_type( $id ) ) : '';
		return in_array( $type, array( 'post', 'page' ), true ) ? $type : 'post';
	}

	/**
	 * Whether a run kind belongs to the Free plugin.
	 *
	 * @param string $kind Run kind.
	 * @return bool
	 */
	public static function is_free_kind( $kind ) {
		return in_array( (string) $kind, self::FREE_KINDS, true );
	}

	/**
	 * Fixed WHERE clause for the objects a run kind covers.
	 *
	 * @param string $kind Run kind.
	 * @return string
	 */
	private static function scope_where( $kind ) {
		return 'posts' === $kind
			? "post_type IN ('post','page') AND post_status NOT IN ('trash','auto-draft')"
			: "post_type = 'attachment' AND post_mime_type IN ('image/jpeg','image/png','image/webp')";
	}

	/**
	 * Count the objects a run kind covers, for the progress display.
	 *
	 * @param string $kind Run kind.
	 * @return int
	 */
	public function total( $kind ) {
		global $wpdb;
		$table = $wpdb->posts;
		$where = self::scope_where( $kind );
		return absint( $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery -- Core table name and a fixed WHERE clause; no user input.
	}

	/**
	 * Fetch the next page of object IDs for a run.
	 *
	 * @param string $kind Run kind.
	 * @param int    $cursor Cursor position.
	 * @param int    $limit Page size.
	 * @return int[]|WP_Error
	 */
	private function next_ids( $kind, $cursor, $limit ) {
		global $wpdb;
		$table = $wpdb->posts;
		$where = self::scope_where( $kind );
		$sql   = $wpdb->prepare( "SELECT ID FROM {$table} WHERE ID > %d AND {$where} ORDER BY ID ASC LIMIT %d", $cursor, $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name and a fixed WHERE clause, not user input.
		$ids   = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above; batch cursor state must be read fresh.
		return false === $ids || ( property_exists( $wpdb, 'last_error' ) && ! empty( $wpdb->last_error ) ) ? new \WP_Error(
			'aiwmr_batch_query_failed',
			__( 'The next batch page could not be read; retry this step.', 'ai-watermark-remover' ),
			array(
				'status'    => 500,
				'retryable' => true,
			)
		) : array_map( 'absint', (array) $ids );
	}
}
