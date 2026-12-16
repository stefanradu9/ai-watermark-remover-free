<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Post/page scan and clean workflows.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-aiwmr-elementor-text.php';
require_once __DIR__ . '/class-aiwmr-text-service-support.php';

/**
 * Scans and cleans post and page content.
 */
final class TextService {
	use TextServiceSupport;

	/**
	 * Repository dependency.
	 *
	 * @var Repository
	 */
	private $repository;

	/**
	 * Scanner dependency.
	 *
	 * @var TextScanner
	 */
	private $scanner;

	/**
	 * Cleaner dependency.
	 *
	 * @var TextCleaner
	 */
	private $cleaner;

	/**
	 * Elementor document of the same post.
	 *
	 * @var ElementorText
	 */
	private $elementor;

	/**
	 * Wire dependencies.
	 *
	 * @param Repository       $repository Repository.
	 * @param TextScanner|null $scanner Optional scanner dependency.
	 * @param TextCleaner|null $cleaner Optional cleaner dependency.
	 */
	public function __construct( $repository, $scanner = null, $cleaner = null ) {
		$this->repository = $repository;
		$this->scanner    = $scanner instanceof TextScanner ? $scanner : new TextScanner();
		$this->cleaner    = $cleaner instanceof TextCleaner ? $cleaner : new TextCleaner( $this->scanner );
		$this->elementor  = new ElementorText( $this->cleaner );
	}

	/**
	 * Inspect one post or page.
	 *
	 * @param int $post_id Post ID.
	 * @param int $run_id Optional run ID.
	 * @return array|WP_Error
	 */
	public function inspect( $post_id, $run_id = 0 ) {
		$post = Validator::object( get_post_type( $post_id ), $post_id );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$report    = $this->scanner->inspect( (string) $post->post_content );
		$elementor = $this->elementor->clean( $post_id );
		if ( is_wp_error( $elementor ) ) {
			return $elementor;
		}
		if ( $elementor['count'] ) {
			$report['findings'][]    = array(
				'codepoint'  => 'U+200B/U+FEFF',
				'label'      => 'ZERO WIDTH RUN',
				'count'      => $elementor['count'],
				'confidence' => 'confirmed',
				'source'     => 'elementor',
			);
			$report['finding_count'] = count( $report['findings'] );
			$report['suspicious']    = true;
		}
		$stored = $this->persist_result( $run_id, $post->post_type, $post_id, $report['input_hash'], $report, $report['suspicious'] ? 'finding' : 'clean' );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$this->mirror_meta( $post_id, '_aiwmr_latest_hash', $report['input_hash'] );
		$this->mirror_meta( $post_id, '_aiwmr_latest_findings', absint( $report['finding_count'] ) );

		return $report;
	}

	/**
	 * Write a post-meta mirror only when its stored value differs.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Latest value.
	 * @return void
	 */
	private function mirror_meta( $post_id, $key, $value ) {
		if ( (string) get_post_meta( $post_id, $key, true ) !== (string) $value ) {
			update_post_meta( $post_id, $key, $value );
		}
	}

	/**
	 * Clean one supported post type using a WordPress revision as rollback anchor.
	 *
	 * @param int        $post_id Post ID.
	 * @param int        $actor_id Actor ID.
	 * @param array|null $allowed_types Optional additional post types for a trusted caller.
	 * @return array|WP_Error
	 */
	public function clean( $post_id, $actor_id, $allowed_types = null ) {
		return $this->clean_if_unchanged( $post_id, $actor_id, null, $allowed_types );
	}

	/**
	 * Bind a clean to an optional previously inspected text fingerprint.
	 *
	 * @param int         $post_id Post ID.
	 * @param int         $actor_id Actor ID.
	 * @param string|null $expected_hash Expected content hash, or null for a manual clean.
	 * @param array|null  $allowed_types Permitted post types.
	 * @return array|WP_Error
	 */
	public function clean_if_unchanged( $post_id, $actor_id, $expected_hash, $allowed_types = null ) {
		$allowed_types = is_array( $allowed_types ) ? array_values( array_unique( array_map( 'sanitize_key', $allowed_types ) ) ) : array( 'post', 'page' );
		$post          = get_post( absint( $post_id ) );
		if ( ! $post || ! in_array( $post->post_type, $allowed_types, true ) ) {
			return new \WP_Error( 'aiwmr_not_found', __( 'The supported text object was not found.', 'wta-ai-watermark-remover' ), array( 'status' => 404 ) );
		}
		$before  = (string) $post->post_content;
		$cleaned = $this->cleaner->clean( $before );
		if ( null !== $expected_hash && $expected_hash !== $cleaned['before_hash'] ) {
			return new \WP_Error( 'aiwmr_clean_conflict', __( 'The post changed since inspection.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
		}
		// Hashes stay those of post_content: PRO compares them with the post it reviewed.
		$elementor = $this->elementor->clean( $post->ID );
		if ( is_wp_error( $elementor ) ) {
			return $elementor;
		}
		$cleaned['changed'] = $cleaned['changed'] || $elementor['changed'];
		if ( ! $cleaned['changed'] ) {
			$stored = $this->persist_result( 0, $post->post_type, $post_id, $cleaned['after_hash'], $cleaned['report'], 'clean' );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}
			return array(
				'operation_id' => 0,
				'changed'      => false,
				'before_hash'  => $cleaned['before_hash'],
				'after_hash'   => $cleaned['after_hash'],
				'report'       => $cleaned['report'],
			);
		}

		$existing = $this->find_in_flight_operation( $post->post_type, $post_id, $cleaned['before_hash'] );
		if ( $existing ) {
			return $this->in_flight_response( $existing, $cleaned );
		}

		$lock_key   = 'aiwmr_clean_lock_' . md5( $post->post_type . '|' . $post_id . '|' . $cleaned['before_hash'] );
		$lock_token = $this->acquire_clean_lock( $lock_key );
		if ( ! $lock_token ) {
			return new \WP_Error( 'aiwmr_clean_busy', __( 'A clean operation is already running for this object.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
		}
		try {
			$existing = $this->find_in_flight_operation( $post->post_type, $post_id, $cleaned['before_hash'] );
			if ( $existing ) {
				return $this->in_flight_response( $existing, $cleaned );
			}

			// Re-read the stored version, including edits made by a different request.
			wp_cache_delete( absint( $post_id ), 'posts' );
			$current_post = get_post( absint( $post_id ) );
			if ( ! $current_post || $current_post->post_type !== $post->post_type ) {
				return new \WP_Error( 'aiwmr_clean_conflict', __( 'The post changed while the clean operation was starting; nothing was changed.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
			}
			$current_before = (string) $current_post->post_content;
			if ( ! hash_equals( $cleaned['before_hash'], hash( 'sha256', $current_before ) ) || ( $elementor['changed'] && $this->elementor->read( $post->ID ) !== $elementor['before'] ) ) {
				return new \WP_Error( 'aiwmr_clean_conflict', __( 'The post changed while the clean operation was starting; nothing was changed.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
			}
			$post = $current_post;

			$revision_id = wp_save_post_revision( $post_id );
			if ( is_wp_error( $revision_id ) ) {
				return new \WP_Error( 'aiwmr_revision_failed', __( 'A rollback revision could not be created.', 'wta-ai-watermark-remover' ) );
			}
			if ( ! $revision_id ) {
				// WP skips saving a revision whose content matches the newest revision,
				// which happens when cleaning right after a rollback; force an anchor.
				$revision_id = $this->force_revision( $post );
			}
			if ( ! $revision_id ) {
				return new \WP_Error( 'aiwmr_revision_failed', __( 'A rollback revision could not be created.', 'wta-ai-watermark-remover' ) );
			}
			$revision = wp_get_post_revision( $revision_id );
			if ( ! $revision || absint( $revision->post_parent ) !== absint( $post_id ) || ! hash_equals( $cleaned['before_hash'], hash( 'sha256', (string) $revision->post_content ) ) ) {
				return new \WP_Error( 'aiwmr_revision_unverified', __( 'The rollback revision does not match the original content; nothing was changed.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
			}
			if ( $elementor['changed'] && ! $this->elementor->backup( $revision_id, $elementor ) ) {
				return new \WP_Error( 'aiwmr_revision_failed', __( 'The Elementor content could not be backed up, so nothing was changed.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
			}
			$operation_id = $this->repository->create_operation(
				array(
					'object_type' => $post->post_type,
					'object_id'   => $post_id,
					'mode'        => 'ai-only',
					'before_hash' => $cleaned['before_hash'],
					'after_hash'  => $cleaned['after_hash'],
					'revision_id' => $revision_id,
					'actor_id'    => $actor_id,
				)
			);
			if ( is_wp_error( $operation_id ) || 0 === absint( $operation_id ) ) {
				if ( function_exists( 'wp_delete_post_revision' ) ) {
					wp_delete_post_revision( $revision_id );
				}
				return is_wp_error( $operation_id ) ? $operation_id : new \WP_Error( 'aiwmr_operation_create_failed', __( 'The clean operation could not be recorded, so no content was changed.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
			}
			// Elementor first, so the post update that purges page caches comes after both changes.
			$written = ! $elementor['changed'] || $this->elementor->write( $post->ID, $elementor['after'] );
			$updated = ! $written ? new \WP_Error( 'aiwmr_elementor_write_failed', __( 'The Elementor content could not be updated, so the original was kept.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) ) : wp_update_post(
				wp_slash(
					array(
						'ID'           => $post_id,
						'post_content' => $cleaned['cleaned'],
					)
				),
				true
			);
			if ( is_wp_error( $updated ) ) {
				$this->elementor->restore( $post->ID, $revision_id );
				$state_persisted = $this->repository->update_operation(
					$operation_id,
					array(
						'status'     => 'failed',
						'error_code' => 'update_failed',
					)
				);
				if ( ! $state_persisted ) {
					return new \WP_Error(
						'aiwmr_operation_failure_unrecorded',
						__( 'The post was not changed, but the operation failure could not be recorded.', 'wta-ai-watermark-remover' ),
						array(
							'status'       => 500,
							'operation_id' => $operation_id,
						)
					);
				}
				return $updated;
			}
			$completed = $this->repository->update_operation(
				$operation_id,
				array(
					'status'     => 'success',
					'after_hash' => $cleaned['after_hash'],
				)
			);
			if ( ! $completed ) {
				return $this->recover_after_completion_failure( $operation_id, $post_id, $revision_id, $cleaned['before_hash'], $cleaned['after_hash'] );
			}
			$stored = $this->persist_result( 0, $post->post_type, $post_id, $cleaned['after_hash'], $cleaned['report'], 'cleaned' );
			if ( is_wp_error( $stored ) ) {
				return $this->recover_after_result_failure( $operation_id, $post_id, $revision_id, $cleaned['before_hash'], $cleaned['after_hash'], $stored );
			}

			return array(
				'operation_id' => $operation_id,
				'revision_id'  => $revision_id,
				'before_hash'  => $cleaned['before_hash'],
				'after_hash'   => $cleaned['after_hash'],
				'changed'      => $cleaned['changed'],
				'report'       => $cleaned['report'],
			);
		} finally {
			LockService::release( $lock_key, $lock_token );
		}
	}

	/**
	 * Restore a post revision.
	 *
	 * @param int  $operation_id Operation ID.
	 * @param bool $force Skip the content-changed conflict check when true.
	 * @return array|WP_Error
	 */
	public function rollback( $operation_id, $force = false ) {
		$operation = $this->repository->get_operation( $operation_id );
		if ( ! $operation || empty( $operation['object_type'] ) || 'image' === $operation['object_type'] || empty( $operation['revision_id'] ) ) {
			return new \WP_Error( 'aiwmr_operation_missing', __( 'The rollback operation was not found.', 'wta-ai-watermark-remover' ), array( 'status' => 404 ) );
		}
		$post = get_post( absint( $operation['object_id'] ) );
		if ( ! $post || $post->post_type !== $operation['object_type'] ) {
			return new \WP_Error( 'aiwmr_operation_object_mismatch', __( 'The rollback operation does not belong to this post type.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
		}
		$revision = function_exists( 'wp_get_post_revision' ) ? wp_get_post_revision( absint( $operation['revision_id'] ) ) : false;
		if ( ! $revision || 'revision' !== $revision->post_type || absint( $revision->post_parent ) !== absint( $post->ID ) ) {
			return new \WP_Error( 'aiwmr_revision_mismatch', __( 'The rollback revision does not belong to this post.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
		}
		if ( ! preg_match( '/^[a-f0-9]{64}$/', (string) $operation['after_hash'] ) ) {
			return new \WP_Error( 'aiwmr_operation_incomplete', __( 'The clean operation was not finalized and cannot be rolled back automatically.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
		}
		if ( ! empty( $operation['after_hash'] ) && ! $force ) {
			$current_hash = $post ? hash( 'sha256', (string) $post->post_content ) : '';
			if ( ! hash_equals( (string) $operation['after_hash'], (string) $current_hash ) || $this->elementor->changed_since( $post->ID, $revision->ID ) ) {
				return new \WP_Error( 'aiwmr_rollback_conflict', __( 'The content changed after cleaning; pass force to roll back anyway.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
			}
		}
		if ( ! preg_match( '/^[a-f0-9]{64}$/', (string) ( $operation['before_hash'] ?? '' ) ) || ! hash_equals( (string) $operation['before_hash'], hash( 'sha256', (string) $revision->post_content ) ) ) {
			return new \WP_Error( 'aiwmr_revision_unverified', __( 'The rollback revision does not match the original content; nothing was changed.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
		}
		$restored = $this->restore_content_from_revision( $post, $revision );
		if ( is_wp_error( $restored ) || ! $restored ) {
			return new \WP_Error( 'aiwmr_restore_failed', __( 'The post revision could not be restored.', 'wta-ai-watermark-remover' ) );
		}
		$post = get_post( absint( $operation['object_id'] ) );
		if ( ! $post || ! hash_equals( (string) $operation['before_hash'], hash( 'sha256', (string) $post->post_content ) ) ) {
			return new \WP_Error( 'aiwmr_restore_unverified', __( 'The post revision was restored but the original content could not be verified.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
		}
		if ( ! $this->repository->update_operation(
			$operation_id,
			array(
				'status'     => 'rolled_back',
				'error_code' => '',
			)
		) ) {
			return new \WP_Error(
				'aiwmr_rollback_state_failed',
				__( 'The post was restored, but the rollback state could not be recorded.', 'wta-ai-watermark-remover' ),
				array(
					'status'       => 500,
					'operation_id' => absint( $operation_id ),
				)
			);
		}
		return array(
			'operation_id' => absint( $operation_id ),
			'status'       => 'rolled_back',
		);
	}
}
