<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Project convention: class files carry the aiwmr- prefix.
/**
 * Attachment scan and clean workflows.
 *
 * @package AIWatermarkRemover
 */

namespace AIWatermarkRemover;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-aiwmr-image-service-recovery.php';

/**
 * Scans and cleans attachment files with verified backups.
 *
 * Coordinates file resolution, scanning, cleaning, backup, and rollback.
 */
final class ImageService {
	use ImageServiceRecoverySupport;

	/**
	 * Image cleans hold one lock across every registered size, so the lease must outlast a large set.
	 * shortcut: no lease renewal between files; upgrade to per-file renewal if sets routinely exceed this.
	 *
	 * @var int
	 */
	const CLEAN_LOCK_TTL = 900;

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
	 * Scanner dependency.
	 *
	 * @var ImageScanner
	 */
	private $scanner;

	/**
	 * Cleaner dependency.
	 *
	 * @var ImageCleaner
	 */
	private $cleaner;

	/**
	 * File resolver dependency.
	 *
	 * @var ImageFileResolver
	 */
	private $file_resolver;

	/**
	 * Operation guard dependency.
	 *
	 * @var ImageOperationGuard
	 */
	private $guard;

	/**
	 * Wire dependencies.
	 *
	 * @param Repository             $repository    Repository.
	 * @param BackupService          $backup        Backup service.
	 * @param ImageScanner|null      $scanner       Optional scanner dependency.
	 * @param ImageCleaner|null      $cleaner       Optional cleaner dependency.
	 * @param ImageFileResolver|null $file_resolver Optional resolver, intended for controlled tests.
	 */
	public function __construct( $repository, $backup, $scanner = null, $cleaner = null, $file_resolver = null ) {
		$this->repository    = $repository;
		$this->backup        = $backup;
		$this->scanner       = $scanner instanceof ImageScanner ? $scanner : new ImageScanner();
		$this->cleaner       = $cleaner instanceof ImageCleaner ? $cleaner : new ImageCleaner( $this->scanner );
		$this->file_resolver = $file_resolver instanceof ImageFileResolver ? $file_resolver : new ImageFileResolver( $this->scanner );
		$this->guard         = new ImageOperationGuard( $repository, $backup );
	}

	/**
	 * Inspect the original and every currently registered size.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $run_id Optional run ID.
	 * @return array|WP_Error
	 */
	public function inspect( $attachment_id, $run_id = 0 ) {
		$attachment = Validator::object( 'image', $attachment_id );
		if ( is_wp_error( $attachment ) ) {
			return $attachment;
		}
		$resolved = $this->file_resolver->resolve_attachment_files( $attachment_id );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$files  = $resolved['files'];
		$issues = $resolved['issues'];
		$limits = ImageServiceSupport::validate_file_limits( $files );
		if ( is_wp_error( $limits ) ) {
			return $limits;
		}
		$reports = array();
		foreach ( $files as $file ) {
			$limits = ImageServiceSupport::validate_file_limits( array( $file ) );
			if ( is_wp_error( $limits ) ) {
				return $limits;
			}
			$bytes = file_get_contents( $file['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local uploads file; an HTTP fetch helper would add no safety for local reads.
			if ( false === $bytes ) {
				return new \WP_Error( 'aiwmr_read_failed', __( 'An attachment file could not be read.', 'wta-ai-watermark-remover' ) );
			}
			$report              = $this->scanner->inspect( $bytes, $file['name'] );
			$report['size_name'] = $file['name'];
			$reports[]           = $report;
		}
		$aggregate = ImageServiceSupport::aggregate( $reports, $issues );
		$status    = 'supported' === $aggregate['status'] ? ( $aggregate['suspicious'] ? 'finding' : 'clean' ) : $aggregate['status'];
		$stored    = $this->persist_result( $run_id, 'image', $attachment_id, $aggregate['input_hash'], $aggregate, $status );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		update_post_meta( $attachment_id, '_aiwmr_latest_hash', $aggregate['input_hash'] );
		update_post_meta( $attachment_id, '_aiwmr_latest_findings', absint( $aggregate['finding_count'] ) );
		return $aggregate;
	}

	/**
	 * Compare against a prior inspection without recording another scan.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|WP_Error
	 */
	public function inspection_hash( $attachment_id ) {
		$attachment = Validator::object( 'image', $attachment_id );
		if ( is_wp_error( $attachment ) ) {
			return $attachment;
		}
		$resolved = $this->file_resolver->resolve_attachment_files( $attachment_id );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$snapshot = ImageServiceSupport::snapshot_files( $resolved['files'] );
		return is_wp_error( $snapshot ) ? $snapshot : $snapshot['inspection_hash'];
	}

	/**
	 * Clean every existing registered image size with verified backups.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param int    $actor_id Actor ID.
	 * @param string $mode Cleaning mode.
	 * @return array|WP_Error
	 */
	public function clean( $attachment_id, $actor_id, $mode = 'ai-only' ) {
		return $this->clean_if_unchanged( $attachment_id, $actor_id, null, $mode );
	}

	/**
	 * Bind a clean to the ordered set of inspected file hashes.
	 *
	 * @param int         $attachment_id Attachment ID.
	 * @param int         $actor_id Actor ID.
	 * @param string|null $expected_hash Inspection hash, or null for a manual clean.
	 * @param string      $mode Cleaning mode.
	 * @return array|WP_Error
	 */
	public function clean_if_unchanged( $attachment_id, $actor_id, $expected_hash, $mode = 'ai-only' ) {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'image' );
		}
		$mode = Validator::mode( $mode );
		if ( is_wp_error( $mode ) ) {
			return $mode;
		}
		$attachment = Validator::object( 'image', $attachment_id );
		if ( is_wp_error( $attachment ) ) {
			return $attachment;
		}
		$resolved = $this->file_resolver->resolve_attachment_files( $attachment_id );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$files  = $resolved['files'];
		$issues = $resolved['issues'];

		$snapshot = ImageServiceSupport::snapshot_files( $files );
		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}
		if ( null !== $expected_hash && $expected_hash !== $snapshot['inspection_hash'] ) {
			return new \WP_Error( 'aiwmr_clean_conflict', __( 'The image changed since inspection.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
		}
		$input_hash = $snapshot['input_hash'];

		$existing = $this->guard->find_in_flight( $attachment_id, $input_hash );
		if ( $existing ) {
			return $this->guard->in_flight_response( $existing );
		}

		$lock_key   = 'aiwmr_clean_lock_' . md5( 'image|' . $attachment_id . '|' . $input_hash );
		$lock_token = $this->guard->acquire_clean_lock( $lock_key, self::CLEAN_LOCK_TTL );
		if ( ! $lock_token ) {
			return new \WP_Error( 'aiwmr_clean_busy', __( 'A clean operation is already running for this object.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
		}
		try {
			$existing = $this->guard->find_in_flight( $attachment_id, $input_hash );
			if ( $existing ) {
				return $this->guard->in_flight_response( $existing );
			}

			$current_resolved = $this->file_resolver->resolve_attachment_files( $attachment_id );
			if ( is_wp_error( $current_resolved ) ) {
				return new \WP_Error( 'aiwmr_clean_conflict', __( 'The attachment changed while the clean operation was starting; nothing was changed.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
			}
			$current_files    = $current_resolved['files'];
			$current_snapshot = ImageServiceSupport::snapshot_files( $current_files );
			if ( is_wp_error( $current_snapshot ) || $current_snapshot['input_hash'] !== $input_hash || count( $current_files ) !== count( $files ) || wp_json_encode( $current_resolved['issues'] ) !== wp_json_encode( $issues ) ) {
				return new \WP_Error( 'aiwmr_clean_conflict', __( 'The attachment changed while the clean operation was starting; nothing was changed.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
			}
			foreach ( $files as $index => $file ) {
				if ( empty( $current_files[ $index ]['path'] ) || $current_files[ $index ]['path'] !== $file['path'] ) {
					return new \WP_Error( 'aiwmr_clean_conflict', __( 'The attachment sizes changed while the clean operation was starting; nothing was changed.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
				}
			}
			$files         = $current_files;
			$issues        = $current_resolved['issues'];
			$before_hashes = $current_snapshot['hashes'];

			$results = array();
			foreach ( $files as $file ) {
				$limits = ImageServiceSupport::validate_file_limits( array( $file ) );
				if ( is_wp_error( $limits ) ) {
					return $limits;
				}
				$bytes = file_get_contents( $file['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local uploads file; an HTTP fetch helper would add no safety for local reads.
				if ( false === $bytes ) {
					return new \WP_Error( 'aiwmr_read_failed', __( 'An attachment file could not be read.', 'wta-ai-watermark-remover' ) );
				}
				$result = $this->cleaner->clean( $bytes, $file['name'], $mode );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$result['path']      = $file['path'];
				$result['size_name'] = $file['name'];
				unset( $result['bytes'], $bytes );
				$results[] = $result;
			}

			if ( implode( '', array_column( $results, 'before_hash' ) ) !== $before_hashes ) {
				return new \WP_Error( 'aiwmr_clean_conflict', __( 'The image changed while preparing the clean.', 'wta-ai-watermark-remover' ), array( 'status' => 409 ) );
			}

			$changed_any = false;
			foreach ( $results as $result ) {
				if ( $result['changed'] ) {
					$changed_any = true;
					break;
				}
			}
			if ( ! $changed_any ) {
				$aggregate_clean = ImageServiceSupport::aggregate_cleaned( $results, $issues );
				$status          = 'supported' === $aggregate_clean['status'] ? 'clean' : $aggregate_clean['status'];
				$stored          = $this->persist_result( 0, 'image', $attachment_id, $aggregate_clean['input_hash'], $aggregate_clean, $status );
				if ( is_wp_error( $stored ) ) {
					return $stored;
				}
				update_post_meta( $attachment_id, '_aiwmr_latest_hash', $aggregate_clean['input_hash'] );
				update_post_meta( $attachment_id, '_aiwmr_latest_findings', absint( $aggregate_clean['finding_count'] ) );
				return array( 'operation_id' => 0 ) + $aggregate_clean;
			}

			$manifest     = array();
			$after_hashes = array();
			foreach ( $results as $result ) {
				$limits = ImageServiceSupport::validate_file_limits(
					array(
						array(
							'path' => $result['path'],
							'name' => $result['size_name'],
						),
					)
				);
				if ( is_wp_error( $limits ) ) {
					$cleanup_failed = $this->file_resolver->delete_manifest_list( $manifest );
					if ( ! empty( $cleanup_failed ) ) {
						return new \WP_Error( 'aiwmr_backup_cleanup_failed', sprintf( /* translators: %s: comma-separated file names. */ __( 'A backup could not be created and these temporary backups could not be deleted: %s.', 'wta-ai-watermark-remover' ), implode( ', ', $cleanup_failed ) ), array( 'status' => 500 ) );
					}
					return $limits;
				}
				$backup = $this->backup->backup_file( $result['path'] );
				if ( is_wp_error( $backup ) ) {
					$cleanup_failed = $this->file_resolver->delete_manifest_list( $manifest );
					if ( ! empty( $cleanup_failed ) ) {
						return new \WP_Error( 'aiwmr_backup_cleanup_failed', sprintf( /* translators: %s: comma-separated file names. */ __( 'A backup could not be created and these temporary backups could not be deleted: %s.', 'wta-ai-watermark-remover' ), implode( ', ', $cleanup_failed ) ), array( 'status' => 500 ) );
					}
					return $backup;
				}
				$manifest[]     = $backup + array(
					'name'       => wp_basename( $result['path'] ),
					'after_hash' => $result['after_hash'],
				);
				$after_hashes[] = $result['after_hash'];
			}

			$operation_id = $this->repository->create_operation(
				array(
					'object_type'     => 'image',
					'object_id'       => $attachment_id,
					'mode'            => $mode,
					'before_hash'     => hash( 'sha256', $before_hashes ),
					'after_hash'      => hash( 'sha256', wp_json_encode( $after_hashes ) ),
					'actor_id'        => $actor_id,
					'backup_manifest' => $manifest,
				)
			);
			if ( is_wp_error( $operation_id ) || 0 === absint( $operation_id ) ) {
				$cleanup_failed = $this->file_resolver->delete_manifest_list( $manifest );
				if ( ! empty( $cleanup_failed ) ) {
					return new \WP_Error( 'aiwmr_operation_create_cleanup_failed', sprintf( /* translators: %s: comma-separated file names. */ __( 'The clean operation was not recorded and these temporary backups could not be deleted: %s.', 'wta-ai-watermark-remover' ), implode( ', ', $cleanup_failed ) ), array( 'status' => 500 ) );
				}
				return is_wp_error( $operation_id ) ? $operation_id : new \WP_Error( 'aiwmr_operation_create_failed', __( 'The clean operation could not be recorded, so no files were changed.', 'wta-ai-watermark-remover' ), array( 'status' => 500 ) );
			}

			$reports = array();
			foreach ( $results as $result ) {
				if ( ! $result['changed'] ) {
					unset( $result['path'] );
					$reports[] = $result;
					continue;
				}
				$limits = ImageServiceSupport::validate_file_limits(
					array(
						array(
							'path' => $result['path'],
							'name' => $result['size_name'],
						),
					)
				);
				if ( is_wp_error( $limits ) ) {
					return $this->recover_after_write_failure( $operation_id, $manifest, $limits->get_error_code(), $limits->get_error_message(), 413 );
				}
				$bytes = file_get_contents( $result['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Local uploads file; an HTTP fetch helper would add no safety for local reads.
				if ( false === $bytes ) {
					return $this->recover_after_write_failure( $operation_id, $manifest, 'aiwmr_read_failed', __( 'An attachment file could not be re-read before its atomic update.', 'wta-ai-watermark-remover' ), 500 );
				}
				$fresh = $this->cleaner->clean( $bytes, $result['size_name'], $mode );
				unset( $bytes );
				if ( is_wp_error( $fresh ) ) {
					return $this->recover_after_write_failure( $operation_id, $manifest, 'aiwmr_revalidation_failed', __( 'An attachment file changed while its clean result was being prepared.', 'wta-ai-watermark-remover' ), 409 );
				}
				if ( $fresh['before_hash'] !== $result['before_hash'] || $fresh['after_hash'] !== $result['after_hash'] ) {
					return $this->recover_after_write_failure( $operation_id, $manifest, 'aiwmr_clean_conflict', __( 'An attachment file changed while its clean result was being prepared; the original files were restored.', 'wta-ai-watermark-remover' ), 409 );
				}
				if ( ! $this->file_resolver->atomic_write( $result['path'], $fresh['bytes'] ) ) {
					unset( $fresh['bytes'] );
					return $this->recover_after_write_failure( $operation_id, $manifest, 'aiwmr_write_failed', __( 'An attachment file could not be updated atomically.', 'wta-ai-watermark-remover' ), 500 );
				}
				$result['before'] = $fresh['before'];
				$result['after']  = $fresh['after'];
				unset( $fresh['bytes'] );
				unset( $result['bytes'], $result['path'] );
				$reports[] = $result;
			}

			$aggregate = ImageServiceSupport::aggregate_cleaned( $reports, $issues );
			$completed = $this->repository->update_operation(
				$operation_id,
				array(
					'status'     => 'success',
					'after_hash' => $aggregate['input_hash'],
				)
			);
			if ( ! $completed ) {
				return $this->recover_after_write_failure( $operation_id, $manifest, 'aiwmr_completion_failed_reverted', __( 'The clean result could not be finalized, so the original files were restored.', 'wta-ai-watermark-remover' ), 500 );
			}
			$persist_status = 'supported' === $aggregate['status'] ? ( $aggregate['changed'] ? 'cleaned' : 'clean' ) : $aggregate['status'];
			$stored         = $this->persist_result( 0, 'image', $attachment_id, $aggregate['input_hash'], $aggregate, $persist_status );
			if ( is_wp_error( $stored ) ) {
				return $this->recover_after_write_failure( $operation_id, $manifest, 'aiwmr_result_save_failed', __( 'The clean result could not be recorded, so the original files were restored.', 'wta-ai-watermark-remover' ), 500 );
			}
			update_post_meta( $attachment_id, '_aiwmr_latest_hash', $aggregate['input_hash'] );
			update_post_meta( $attachment_id, '_aiwmr_latest_findings', absint( $aggregate['finding_count'] ) );

			return array( 'operation_id' => $operation_id ) + $aggregate;
		} finally {
			$this->guard->release_clean_lock( $lock_key, $lock_token );
		}
	}

	/**
	 * Roll back all files in an image operation.
	 *
	 * @param int  $operation_id Operation ID.
	 * @param bool $force Skip the files-changed pre-flight check when true.
	 * @return array|WP_Error
	 */
	public function rollback( $operation_id, $force = false ) {
		$operation = $this->repository->get_operation( $operation_id );
		$manifest  = $operation ? json_decode( (string) $operation['backup_manifest'], true ) : array();
		if ( ! $operation || 'image' !== $operation['object_type'] || ! is_array( $manifest ) || empty( $manifest ) ) {
			return new \WP_Error( 'aiwmr_operation_missing', __( 'The image rollback operation was not found.', 'wta-ai-watermark-remover' ), array( 'status' => 404 ) );
		}
		if ( ! $force ) {
			$mismatched = array();
			foreach ( $manifest as $entry ) {
				if ( empty( $entry['after_hash'] ) || empty( $entry['source'] ) || ! is_file( $entry['source'] ) ) {
					continue;
				}
				$current = hash_file( 'sha256', $entry['source'] );
				if ( false === $current || ! hash_equals( (string) $entry['after_hash'], $current ) ) {
					$mismatched[] = $entry['name'];
				}
			}
			if ( ! empty( $mismatched ) ) {
				return new \WP_Error( 'aiwmr_rollback_conflict', sprintf( /* translators: %s: comma-separated file names. */ __( 'These files changed after cleaning: %s. Pass force to roll back anyway.', 'wta-ai-watermark-remover' ), implode( ', ', $mismatched ) ), array( 'status' => 409 ) );
			}
		}

		$restored_names   = array();
		$restored_indexes = array();
		foreach ( $manifest as $index => $entry ) {
			$result = $this->backup->restore_file( $entry );
			if ( is_wp_error( $result ) ) {
				return $this->guard->record_partial_rollback( $operation_id, $manifest, $restored_names, $restored_indexes, $index, $entry, $result );
			}
			$restored_names[]   = $entry['name'];
			$restored_indexes[] = $index;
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
				__( 'The files were restored, but the rollback state could not be recorded.', 'wta-ai-watermark-remover' ),
				array(
					'status'       => 500,
					'operation_id' => absint( $operation_id ),
				)
			);
		}
		return array(
			'operation_id' => absint( $operation_id ),
			'status'       => 'rolled_back',
			'restored'     => $restored_names,
		);
	}

	/**
	 * Return the scanner for batch workers.
	 *
	 * @return ImageScanner
	 */
	public function scanner() {
		return $this->scanner;
	}
}
